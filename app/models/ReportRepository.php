<?php

declare(strict_types=1);

final class ReportProblem extends RuntimeException
{
    private $retryAfter;

    public function __construct(string $message, int $status, ?int $retryAfter = null)
    {
        parent::__construct($message, $status);
        $this->retryAfter = $retryAfter;
    }

    public function retryAfter(): ?int
    {
        return $this->retryAfter;
    }
}

final class ReportRepository
{
    private const WINDOW_SECONDS = 600;
    private const MAX_REPORTS_PER_WINDOW = 5;

    private $db;
    private $maxReportsPerWindow;
    private $windowSeconds;

    public function __construct(
        mysqli $db,
        int $maxReportsPerWindow = self::MAX_REPORTS_PER_WINDOW,
        int $windowSeconds = self::WINDOW_SECONDS
    )
    {
        $this->db = $db;
        $this->maxReportsPerWindow = $maxReportsPerWindow > 0
            ? $maxReportsPerWindow
            : self::MAX_REPORTS_PER_WINDOW;
        $this->windowSeconds = $windowSeconds > 0
            ? $windowSeconds
            : self::WINDOW_SECONDS;
    }

    public function create(int $postId, int $reporterId, string $reason): int
    {
        $this->db->begin_transaction();

        try {
            // Lock the target first, then the reporter. This serializes duplicate
            // and frequency checks for one account without adding a schema table.
            $post = $this->lockPost($postId);
            if ($post === null || $post['status'] === 'removed') {
                throw new ReportProblem('该帖子不存在或已经下架。', 404);
            }
            if ((int) $post['owner_id'] === $reporterId) {
                throw new ReportProblem('帖子发布者不能举报自己发布的内容。', 403);
            }

            $reporter = $this->lockReporter($reporterId);
            if ($reporter === null || $reporter['activated_at'] === null) {
                throw new ReportProblem('当前账号不能提交举报。', 403);
            }

            $duplicate = $this->findPendingDuplicate($postId, $reporterId);
            if ($duplicate !== null) {
                throw new ReportProblem('你已举报过该帖子，请等待管理员处理。', 409);
            }

            $retryAfter = $this->rateLimitRetryAfter($reporterId);
            if ($retryAfter !== null) {
                throw new ReportProblem('提交举报过于频繁，请稍后再试。', 429, $retryAfter);
            }

            $stmt = $this->db->prepare(
                'INSERT INTO reports (post_id, reporter_id, reason, status)
                 VALUES (?, ?, ?, "pending")'
            );
            $stmt->bind_param('iis', $postId, $reporterId, $reason);
            $stmt->execute();
            $reportId = (int) $this->db->insert_id;
            $stmt->close();

            $this->recordAudit($reporterId, 'report.create', 'report', $reportId, 'success');
            $this->db->commit();

            return $reportId;
        } catch (Throwable $e) {
            $this->db->rollback();
            throw $e;
        }
    }

    private function lockPost(int $postId): ?array
    {
        $stmt = $this->db->prepare(
            'SELECT id, owner_id, status
             FROM posts
             WHERE id = ?
             LIMIT 1
             FOR UPDATE'
        );
        $stmt->bind_param('i', $postId);
        $stmt->execute();
        $post = $stmt->get_result()->fetch_assoc();
        $stmt->close();

        return $post ?: null;
    }

    private function lockReporter(int $reporterId): ?array
    {
        $stmt = $this->db->prepare(
            'SELECT id, activated_at
             FROM users
             WHERE id = ?
             LIMIT 1
             FOR UPDATE'
        );
        $stmt->bind_param('i', $reporterId);
        $stmt->execute();
        $reporter = $stmt->get_result()->fetch_assoc();
        $stmt->close();

        return $reporter ?: null;
    }

    private function findPendingDuplicate(int $postId, int $reporterId): ?array
    {
        $stmt = $this->db->prepare(
            'SELECT id
             FROM reports
             WHERE post_id = ? AND reporter_id = ? AND status = "pending"
             ORDER BY id DESC
             LIMIT 1
             FOR UPDATE'
        );
        $stmt->bind_param('ii', $postId, $reporterId);
        $stmt->execute();
        $report = $stmt->get_result()->fetch_assoc();
        $stmt->close();

        return $report ?: null;
    }

    private function rateLimitRetryAfter(int $reporterId): ?int
    {
        $stmt = $this->db->prepare(
            'SELECT created_at
             FROM reports
             WHERE reporter_id = ?
               AND created_at >= DATE_SUB(CURRENT_TIMESTAMP, INTERVAL '
                . (int) $this->windowSeconds . ' SECOND)
             ORDER BY created_at ASC, id ASC
             FOR UPDATE'
        );
        $stmt->bind_param('i', $reporterId);
        $stmt->execute();
        $result = $stmt->get_result();
        $count = $result->num_rows;
        $oldest = $result->fetch_assoc();
        $stmt->close();

        if ($count < $this->maxReportsPerWindow) {
            return null;
        }

        $retryAfter = $this->windowSeconds;
        if (is_array($oldest) && isset($oldest['created_at'])) {
            $oldestTimestamp = strtotime((string) $oldest['created_at']);
            if ($oldestTimestamp !== false) {
                $retryAfter = $this->windowSeconds - (time() - $oldestTimestamp);
            }
        }

        return max(1, min($this->windowSeconds, $retryAfter));
    }

    public function listAll(?string $status = null): array
    {
        $sql = 'SELECT r.id, r.post_id, r.reason, r.status, r.created_at,
                       r.handled_at, p.title, p.status AS post_status,
                       reporter.username AS reporter_username,
                       handler.username AS handler_username
                FROM reports r
                JOIN posts p ON p.id = r.post_id
                JOIN users reporter ON reporter.id = r.reporter_id
                LEFT JOIN users handler ON handler.id = r.handled_by';
        $types = '';
        $params = [];

        if (in_array($status, ['pending', 'resolved', 'dismissed'], true)) {
            $sql .= ' WHERE r.status = ?';
            $types = 's';
            $params[] = $status;
        }

        $sql .= ' ORDER BY r.created_at DESC, r.id DESC LIMIT 200';
        $stmt = $this->db->prepare($sql);
        if ($types !== '') {
            $stmt->bind_param($types, ...$params);
        }
        $stmt->execute();
        $result = $stmt->get_result();
        $reports = [];
        while ($row = $result->fetch_assoc()) {
            $reports[] = $row;
        }
        $stmt->close();

        return $reports;
    }

    private function recordAudit(
        int $actorId,
        string $action,
        string $targetType,
        int $targetId,
        string $result
    ): void {
        $stmt = $this->db->prepare(
            'INSERT INTO audit_events (actor_id, action, target_type, target_id, result)
             VALUES (?, ?, ?, ?, ?)'
        );
        $stmt->bind_param('issis', $actorId, $action, $targetType, $targetId, $result);
        $stmt->execute();
        $stmt->close();
    }
}
