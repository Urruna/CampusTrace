<?php

declare(strict_types=1);

final class AccountService
{
    private $db;

    public function __construct(mysqli $db)
    {
        $this->db = $db;
    }

    public function register(
        string $username,
        string $password,
        string $passwordConfirmation,
        string $contactText
    ): int {
        $username = trim($username);
        $contactText = trim($contactText);

        if (!preg_match('/\A[A-Za-z0-9_]{3,30}\z/', $username)) {
            throw new InvalidArgumentException('用户名需为 3—30 位字母、数字或下划线。');
        }
        if (strlen($password) < 10) {
            throw new InvalidArgumentException('密码至少需要 10 个字符。');
        }
        if (strlen($password) > 72) {
            throw new InvalidArgumentException('密码不能超过 72 字节。');
        }
        if ($password !== $passwordConfirmation) {
            throw new InvalidArgumentException('两次输入的密码不一致。');
        }
        if (mb_strlen($contactText, 'UTF-8') > 120) {
            throw new InvalidArgumentException('联系方式不能超过 120 个字符。');
        }

        $stmt = $this->db->prepare('SELECT id FROM users WHERE username = ? LIMIT 1');
        $stmt->bind_param('s', $username);
        $stmt->execute();
        if ($stmt->get_result()->fetch_assoc()) {
            $stmt->close();
            throw new InvalidArgumentException('该用户名已经被使用。');
        }
        $stmt->close();

        $passwordHash = password_hash($password, PASSWORD_DEFAULT);
        if (!is_string($passwordHash) || $passwordHash === '') {
            throw new RuntimeException('无法生成密码哈希。');
        }

        $contactValue = $contactText === '' ? null : $contactText;
        $role = 'user';
        $stmt = $this->db->prepare(
            'INSERT INTO users (username, password_hash, role, contact_text, activated_at)
             VALUES (?, ?, ?, ?, NULL)'
        );
        $stmt->bind_param('ssss', $username, $passwordHash, $role, $contactValue);

        try {
            $stmt->execute();
        } catch (mysqli_sql_exception $e) {
            $stmt->close();
            if ((int) $e->getCode() === 1062) {
                throw new InvalidArgumentException('该用户名已经被使用。');
            }
            throw $e;
        }

        $id = (int) $stmt->insert_id;
        $stmt->close();

        return $id;
    }

    public function activate(string $username, string $inviteCode): void
    {
        $username = trim($username);
        $inviteCode = trim($inviteCode);
        $userId = null;
        $inviteId = null;
        if ($username === '' || $inviteCode === '') {
            throw new InvalidArgumentException('邀请码无效、已过期或已经使用。');
        }

        $codeHash = hash('sha256', strtoupper($inviteCode));
        $this->db->begin_transaction();

        try {
            $stmt = $this->db->prepare(
                'SELECT id, activated_at
                 FROM users
                 WHERE username = ?
                 LIMIT 1
                 FOR UPDATE'
            );
            $stmt->bind_param('s', $username);
            $stmt->execute();
            $user = $stmt->get_result()->fetch_assoc();
            $stmt->close();

            if (!$user || $user['activated_at'] !== null) {
                throw new InvalidArgumentException('邀请码无效、已过期或已经使用。');
            }
            $userId = (int) $user['id'];

            $stmt = $this->db->prepare(
                'SELECT id, issued_for_user_id
                 FROM invite_codes
                 WHERE code_hash = ?
                   AND used_by IS NULL
                   AND used_at IS NULL
                   AND revoked_at IS NULL
                   AND expires_at > NOW()
                 LIMIT 1
                 FOR UPDATE'
            );
            $stmt->bind_param('s', $codeHash);
            $stmt->execute();
            $invite = $stmt->get_result()->fetch_assoc();
            $stmt->close();

            if (!$invite) {
                throw new InvalidArgumentException('邀请码无效、已过期或已经使用。');
            }

            $inviteId = (int) $invite['id'];
            if ($invite['issued_for_user_id'] !== null
                && (int) $invite['issued_for_user_id'] !== $userId) {
                throw new InvalidArgumentException('邀请码无效、已过期或已经使用。');
            }

            $stmt = $this->db->prepare(
                'UPDATE invite_codes
                 SET used_by = ?, used_at = NOW()
                 WHERE id = ?
                   AND used_by IS NULL
                   AND used_at IS NULL
                   AND revoked_at IS NULL'
            );
            $stmt->bind_param('ii', $userId, $inviteId);
            $stmt->execute();
            if ($stmt->affected_rows !== 1) {
                $stmt->close();
                throw new InvalidArgumentException('邀请码无效、已过期或已经使用。');
            }
            $stmt->close();

            $stmt = $this->db->prepare(
                'UPDATE users
                 SET activated_at = NOW()
                 WHERE id = ? AND activated_at IS NULL'
            );
            $stmt->bind_param('i', $userId);
            $stmt->execute();
            if ($stmt->affected_rows !== 1) {
                $stmt->close();
                throw new InvalidArgumentException('邀请码无效、已过期或已经使用。');
            }
            $stmt->close();

            $this->recordAudit(
                $userId,
                'invite.activation_succeeded',
                'invite',
                $inviteId,
                'success'
            );
            $this->db->commit();
        } catch (Throwable $e) {
            $this->db->rollback();
            if ($e instanceof InvalidArgumentException) {
                $this->recordAudit(
                    $userId,
                    'invite.activation_failed',
                    'invite',
                    $inviteId,
                    'failure'
                );
            }
            throw $e;
        }
    }

    public function activationThrottleKey(string $username, string $ipAddress): string
    {
        return hash(
            'sha256',
            'activation|' . strtolower(trim($username)) . '|' . trim($ipAddress)
        );
    }

    public function activationLockedUntil(string $throttleKey): ?string
    {
        $stmt = $this->db->prepare(
            'SELECT locked_until
             FROM invite_activation_throttles
             WHERE throttle_key = ?
             LIMIT 1'
        );
        $stmt->bind_param('s', $throttleKey);
        $stmt->execute();
        $row = $stmt->get_result()->fetch_assoc();
        $stmt->close();

        if (!$row || $row['locked_until'] === null) {
            return null;
        }
        if (strtotime((string) $row['locked_until']) <= time()) {
            return null;
        }

        return (string) $row['locked_until'];
    }

    public function recordActivationFailure(string $throttleKey): ?string
    {
        $limit = max(1, (int) (app_config('invite_attempt_limit') ?? 5));
        $windowSeconds = max(60, (int) (app_config('invite_attempt_window') ?? 900));
        $lockSeconds = max(60, (int) (app_config('invite_lock_seconds') ?? 900));
        $now = time();
        $nowSql = date('Y-m-d H:i:s', $now);

        $this->db->begin_transaction();
        try {
            $stmt = $this->db->prepare(
                'SELECT failed_attempts, window_started_at, locked_until
                 FROM invite_activation_throttles
                 WHERE throttle_key = ?
                 LIMIT 1
                 FOR UPDATE'
            );
            $stmt->bind_param('s', $throttleKey);
            $stmt->execute();
            $row = $stmt->get_result()->fetch_assoc();
            $stmt->close();

            $attempts = 1;
            $windowStartedAt = $nowSql;
            $lockedUntil = null;

            if ($row) {
                $lockedTimestamp = $row['locked_until'] !== null
                    ? strtotime((string) $row['locked_until'])
                    : false;
                if ($lockedTimestamp !== false && $lockedTimestamp > $now) {
                    $this->db->commit();
                    return (string) $row['locked_until'];
                }

                $windowTimestamp = strtotime((string) $row['window_started_at']);
                $windowExpired = $windowTimestamp === false
                    || $windowTimestamp <= $now - $windowSeconds;
                if (!$windowExpired) {
                    $attempts = (int) $row['failed_attempts'] + 1;
                    $windowStartedAt = (string) $row['window_started_at'];
                }

                if ($attempts >= $limit) {
                    $lockedUntil = date('Y-m-d H:i:s', $now + $lockSeconds);
                }

                $stmt = $this->db->prepare(
                    'UPDATE invite_activation_throttles
                     SET failed_attempts = ?,
                         window_started_at = ?,
                         locked_until = ?
                     WHERE throttle_key = ?'
                );
                $stmt->bind_param('isss', $attempts, $windowStartedAt, $lockedUntil, $throttleKey);
                $stmt->execute();
                $stmt->close();
            } else {
                if ($attempts >= $limit) {
                    $lockedUntil = date('Y-m-d H:i:s', $now + $lockSeconds);
                }
                $stmt = $this->db->prepare(
                    'INSERT INTO invite_activation_throttles
                        (throttle_key, failed_attempts, window_started_at, locked_until)
                     VALUES (?, ?, ?, ?)'
                );
                $stmt->bind_param('siss', $throttleKey, $attempts, $windowStartedAt, $lockedUntil);
                $stmt->execute();
                $stmt->close();
            }

            $this->db->commit();
            return $lockedUntil;
        } catch (Throwable $e) {
            $this->db->rollback();
            throw $e;
        }
    }

    public function clearActivationFailures(string $throttleKey): void
    {
        $stmt = $this->db->prepare(
            'DELETE FROM invite_activation_throttles WHERE throttle_key = ?'
        );
        $stmt->bind_param('s', $throttleKey);
        $stmt->execute();
        $stmt->close();
    }

    public function updateContact(int $userId, string $contactText): void
    {
        $contactText = trim($contactText);
        if (mb_strlen($contactText, 'UTF-8') > 120) {
            throw new InvalidArgumentException('联系方式不能超过 120 个字符。');
        }

        $contactValue = $contactText === '' ? null : $contactText;
        $stmt = $this->db->prepare(
            'UPDATE users
             SET contact_text = ?
             WHERE id = ?'
        );
        $stmt->bind_param('si', $contactValue, $userId);
        $stmt->execute();
        $stmt->close();
    }

    public function createInvite(int $adminId, int $targetUserId, int $validDays): array
    {
        if (!in_array($validDays, [1, 7, 30], true)) {
            throw new InvalidArgumentException('邀请码有效期只能选择 1、7 或 30 天。');
        }

        $plainCode = 'CAMPUS-' . strtoupper(bin2hex(random_bytes(16)));
        $codeHash = hash('sha256', $plainCode);
        $expiresAt = date('Y-m-d H:i:s', time() + $validDays * 86400);

        $this->db->begin_transaction();
        try {
            $stmt = $this->db->prepare(
                'SELECT id, username, activated_at
                 FROM users
                 WHERE id = ?
                 LIMIT 1
                 FOR UPDATE'
            );
            $stmt->bind_param('i', $targetUserId);
            $stmt->execute();
            $targetUser = $stmt->get_result()->fetch_assoc();
            $stmt->close();

            if (!$targetUser || $targetUser['activated_at'] !== null) {
                throw new InvalidArgumentException('只能为尚未激活的用户生成邀请码。');
            }

            $now = date('Y-m-d H:i:s', time());
            $stmt = $this->db->prepare(
                'SELECT id
                 FROM invite_codes
                 WHERE issued_for_user_id = ?
                   AND used_at IS NULL
                   AND revoked_at IS NULL
                   AND expires_at > ?
                 FOR UPDATE'
            );
            $stmt->bind_param('is', $targetUserId, $now);
            $stmt->execute();
            $activeInvites = $stmt->get_result()->fetch_all(MYSQLI_ASSOC);
            $stmt->close();

            foreach ($activeInvites as $activeInvite) {
                $oldInviteId = (int) $activeInvite['id'];
                $stmt = $this->db->prepare(
                    'UPDATE invite_codes
                     SET revoked_by = ?, revoked_at = ?
                     WHERE id = ? AND used_at IS NULL AND revoked_at IS NULL'
                );
                $stmt->bind_param('isi', $adminId, $now, $oldInviteId);
                $stmt->execute();
                $stmt->close();
                $this->recordAudit(
                    $adminId,
                    'invite.revoked',
                    'invite',
                    $oldInviteId,
                    'replaced'
                );
            }

            $stmt = $this->db->prepare(
                'INSERT INTO invite_codes
                    (issued_for_user_id, code_hash, expires_at, created_by)
                 VALUES (?, ?, ?, ?)'
            );
            $stmt->bind_param('issi', $targetUserId, $codeHash, $expiresAt, $adminId);
            $stmt->execute();
            $inviteId = (int) $stmt->insert_id;
            $stmt->close();

            $this->recordAudit($adminId, 'invite.created', 'invite', $inviteId, 'success');
            $this->db->commit();
        } catch (Throwable $e) {
            $this->db->rollback();
            throw $e;
        }

        return [
            'id' => $inviteId,
            'code' => $plainCode,
            'expires_at' => $expiresAt,
            'target_user_id' => (int) $targetUser['id'],
            'target_username' => (string) $targetUser['username'],
        ];
    }

    public function listPendingUsers(): array
    {
        $result = $this->db->query(
            'SELECT u.id, u.username, u.created_at,
                    MAX(i.expires_at) AS active_expires_at
             FROM users u
             LEFT JOIN invite_codes i
               ON i.issued_for_user_id = u.id
              AND i.used_at IS NULL
              AND i.revoked_at IS NULL
              AND i.expires_at > NOW()
             WHERE u.activated_at IS NULL
             GROUP BY u.id, u.username, u.created_at
             ORDER BY u.created_at DESC, u.id DESC
             LIMIT 100'
        );

        $users = [];
        while ($row = $result->fetch_assoc()) {
            $users[] = $row;
        }

        return $users;
    }

    public function listInvites(): array
    {
        $result = $this->db->query(
            'SELECT i.id, i.issued_for_user_id, i.expires_at, i.used_by, i.used_at,
                    i.created_by, i.revoked_by, i.revoked_at, i.created_at,
                    issued.username AS issued_for_username,
                    used.username AS used_by_username,
                    creator.username AS created_by_username,
                    revoker.username AS revoked_by_username
             FROM invite_codes i
             LEFT JOIN users issued ON issued.id = i.issued_for_user_id
             LEFT JOIN users used ON used.id = i.used_by
             LEFT JOIN users creator ON creator.id = i.created_by
             LEFT JOIN users revoker ON revoker.id = i.revoked_by
             ORDER BY i.created_at DESC, i.id DESC
             LIMIT 100'
        );

        $invites = [];
        while ($row = $result->fetch_assoc()) {
            $invites[] = $row;
        }

        return $invites;
    }

    public function revokeInvite(int $inviteId, int $adminId): void
    {
        $this->db->begin_transaction();
        try {
            $stmt = $this->db->prepare(
                'SELECT id, expires_at, used_at, revoked_at
                 FROM invite_codes
                 WHERE id = ?
                 LIMIT 1
                 FOR UPDATE'
            );
            $stmt->bind_param('i', $inviteId);
            $stmt->execute();
            $invite = $stmt->get_result()->fetch_assoc();
            $stmt->close();

            if (!$invite) {
                throw new InvalidArgumentException('邀请码不存在。');
            }
            if ($invite['used_at'] !== null) {
                throw new InvalidArgumentException('已使用的邀请码不能撤销。');
            }
            if ($invite['revoked_at'] !== null) {
                throw new InvalidArgumentException('该邀请码已经撤销。');
            }
            if (strtotime((string) $invite['expires_at']) <= time()) {
                throw new InvalidArgumentException('已过期的邀请码无需撤销。');
            }

            $now = date('Y-m-d H:i:s');
            $stmt = $this->db->prepare(
                'UPDATE invite_codes
                 SET revoked_by = ?, revoked_at = ?
                 WHERE id = ?
                   AND used_at IS NULL
                   AND revoked_at IS NULL'
            );
            $stmt->bind_param('isi', $adminId, $now, $inviteId);
            $stmt->execute();
            if ($stmt->affected_rows !== 1) {
                $stmt->close();
                throw new InvalidArgumentException('邀请码状态已变化，请刷新后重试。');
            }
            $stmt->close();

            $this->recordAudit($adminId, 'invite.revoked', 'invite', $inviteId, 'success');
            $this->db->commit();
        } catch (Throwable $e) {
            $this->db->rollback();
            throw $e;
        }
    }

    private function recordAudit(
        ?int $actorId,
        string $action,
        string $targetType,
        ?int $targetId,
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
