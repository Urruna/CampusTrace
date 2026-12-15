<?php

declare(strict_types=1);

/**
 * CampusTrace member 2 hardened HTTP regression test.
 *
 * Usage:
 *   php tests/security/hardened_posts_flow.php http://127.0.0.1:8081
 *
 * Reset the baseline seed before running. The test creates posts and reports,
 * removes its first test post as the administrator, and verifies R05/R08/R10.
 */

final class TestHttpClient
{
    private $baseUrl;
    private $cookies = [];

    public function __construct(string $baseUrl)
    {
        $this->baseUrl = rtrim($baseUrl, '/');
    }

    public function get(string $path): array
    {
        return $this->request('GET', $path);
    }

    public function post(string $path, array $fields): array
    {
        return $this->request('POST', $path, $fields);
    }

    private function request(string $method, string $path, ?array $fields = null): array
    {
        $headers = [
            'Accept: text/html',
            'User-Agent: CampusTrace-Hardened-Posts-Test',
            'Connection: close',
        ];
        if ($this->cookies) {
            $pairs = [];
            foreach ($this->cookies as $name => $value) {
                $pairs[] = $name . '=' . $value;
            }
            $headers[] = 'Cookie: ' . implode('; ', $pairs);
        }

        $options = [
            'http' => [
                'method' => $method,
                'header' => implode("\r\n", $headers),
                'ignore_errors' => true,
                'follow_location' => 0,
                'timeout' => 15,
            ],
        ];
        if ($fields !== null) {
            $options['http']['header'] .= "\r\nContent-Type: application/x-www-form-urlencoded";
            $options['http']['content'] = http_build_query($fields);
        }

        $http_response_header = [];
        $body = @file_get_contents(
            $this->baseUrl . $path,
            false,
            stream_context_create($options)
        );
        if ($body === false) {
            throw new RuntimeException('HTTP request failed: ' . $method . ' ' . $path);
        }

        $status = 0;
        $responseHeaders = [];
        foreach ($http_response_header as $line) {
            if (preg_match('#^HTTP/\S+\s+(\d{3})#', $line, $matches)) {
                $status = (int) $matches[1];
                $responseHeaders = [];
                continue;
            }

            $separator = strpos($line, ':');
            if ($separator !== false) {
                $name = strtolower(trim(substr($line, 0, $separator)));
                $value = trim(substr($line, $separator + 1));
                $responseHeaders[$name][] = $value;
                if ($name === 'set-cookie') {
                    $cookie = explode(';', $value, 2)[0];
                    $cookieParts = explode('=', $cookie, 2);
                    if (count($cookieParts) === 2) {
                        $this->cookies[$cookieParts[0]] = $cookieParts[1];
                    }
                }
            }
        }

        return [
            'status' => $status,
            'headers' => $responseHeaders,
            'body' => $body,
        ];
    }
}

$baseUrl = isset($argv[1]) ? $argv[1] : getenv('CAMPUS_BASE_URL');
if (!is_string($baseUrl) || $baseUrl === '') {
    $baseUrl = 'http://127.0.0.1:8081';
}
$password = 'CampusTrace!Demo2026';
$stamp = date('YmdHis') . '-' . substr(sha1(uniqid('', true)), 0, 8);
$passed = 0;
$failed = 0;

function check(bool $condition, string $name, string $detail = ''): void
{
    global $passed, $failed;

    if ($condition) {
        $passed++;
        echo '[PASS] ' . $name . PHP_EOL;
        return;
    }

    $failed++;
    echo '[FAIL] ' . $name;
    if ($detail !== '') {
        echo ' - ' . $detail;
    }
    echo PHP_EOL;
}

function response_header(array $response, string $name): string
{
    return $response['headers'][strtolower($name)][0] ?? '';
}

function csrf_from(array $response): string
{
    if (!preg_match('/name="_csrf" value="([^"]+)"/', $response['body'], $matches)) {
        throw new RuntimeException('Cannot find a CSRF token in the response.');
    }

    return html_entity_decode($matches[1], ENT_QUOTES, 'UTF-8');
}

function login(TestHttpClient $client, string $username, string $password): array
{
    $loginPage = $client->get('/login');

    return $client->post('/login', [
        '_csrf' => csrf_from($loginPage),
        'username' => $username,
        'password' => $password,
    ]);
}

function postFields(string $title, string $description, string $stamp, ?string $csrf = null): array
{
    $fields = [
        'post_type' => 'lost',
        'title' => $title,
        'description' => $description,
        'category' => '成员2加固测试',
        'location' => '测试地点-' . $stamp,
    ];
    if ($csrf !== null) {
        $fields['_csrf'] = $csrf;
    }

    return $fields;
}

function redirectPostId(array $response): ?int
{
    if (preg_match('#^/posts/(\d+)$#', response_header($response, 'Location'), $matches)) {
        return (int) $matches[1];
    }

    return null;
}

try {
    $alice = new TestHttpClient($baseUrl);
    $bob = new TestHttpClient($baseUrl);
    $admin = new TestHttpClient($baseUrl);

    check(response_header(login($alice, 'alice', $password), 'Location') === '/', '登录 alice');
    check(response_header(login($bob, 'bob', $password), 'Location') === '/', '登录 bob');
    check(response_header(login($admin, 'admin', $password), 'Location') === '/', '登录 admin');

    $aliceToken = csrf_from($alice->get('/posts/new'));
    $missingTitle = 'M2-HARDEN-MISSING-CSRF-' . $stamp;
    $missingCsrf = $alice->post(
        '/posts/new',
        postFields($missingTitle, '缺少 CSRF 时不应保存', $stamp)
    );
    $missingCsrfSearch = $alice->get('/?q=' . rawurlencode($missingTitle));
    check(
        $missingCsrf['status'] === 400
        && strpos($missingCsrfSearch['body'], 'class="post-card') === false,
        'R08 缺少 CSRF 的发帖请求返回 400 且不写入数据',
        'status=' . $missingCsrf['status']
    );

    $title = 'M2-HARDEN-POST-' . $stamp;
    $description = '无害标记 <mark data-r08="' . $stamp . '">文本</mark>' . "\n" . '第二行';
    $create = $alice->post('/posts/new', postFields($title, $description, $stamp, $aliceToken));
    $postId = redirectPostId($create);
    check(
        $create['status'] === 302 && $postId !== null,
        '正常用户携带 CSRF 可以发布帖子',
        'status=' . $create['status']
    );
    if ($postId === null) {
        throw new RuntimeException('Create response did not redirect to a post id.');
    }

    $detail = $alice->get('/posts/' . $postId);
    check(
        strpos($detail['body'], '&lt;mark data-r08=') !== false
        && strpos($detail['body'], '<mark data-r08=') === false
        && strpos($detail['body'], '<br />') !== false,
        'R08 帖子描述按文本输出并保留换行',
        'status=' . $detail['status']
    );

    $bobToken = csrf_from($bob->get('/posts/' . $postId));
    $crossEditForm = $bob->get('/posts/' . $postId . '/edit');
    check(
        $crossEditForm['status'] === 403,
        'R05 非发布者不能打开帖子编辑页',
        'status=' . $crossEditForm['status']
    );

    $crossTitle = $title . '-BOB';
    $crossEdit = $bob->post(
        '/posts/' . $postId . '/edit',
        postFields($crossTitle, $description, $stamp, $bobToken)
    );
    $afterCrossEdit = $alice->get('/posts/' . $postId);
    check(
        $crossEdit['status'] === 403
        && strpos($afterCrossEdit['body'], $title) !== false
        && strpos($afterCrossEdit['body'], $crossTitle) === false,
        'R05 非发布者即使持有有效 CSRF 也不能修改帖子',
        'status=' . $crossEdit['status']
    );

    $ownerTitle = $title . '-OWNER';
    $ownerEdit = $alice->post(
        '/posts/' . $postId . '/edit',
        postFields($ownerTitle, $description, $stamp, $aliceToken)
    );
    $ownerDetail = $alice->get('/posts/' . $postId);
    check(
        $ownerEdit['status'] === 302 && strpos($ownerDetail['body'], $ownerTitle) !== false,
        '发布者可以正常编辑本人帖子',
        'status=' . $ownerEdit['status']
    );

    $resolveWithoutCsrf = $alice->post('/posts/' . $postId . '/resolve', []);
    check(
        $resolveWithoutCsrf['status'] === 400,
        'R08 结帖缺少 CSRF 时返回 400',
        'status=' . $resolveWithoutCsrf['status']
    );

    $crossResolve = $bob->post('/posts/' . $postId . '/resolve', ['_csrf' => $bobToken]);
    check(
        $crossResolve['status'] === 403,
        '非发布者仍不能结帖',
        'status=' . $crossResolve['status']
    );

    $ownerResolve = $alice->post('/posts/' . $postId . '/resolve', ['_csrf' => $aliceToken]);
    $resolvedDetail = $alice->get('/posts/' . $postId);
    check(
        $ownerResolve['status'] === 302
        && strpos($resolvedDetail['body'], 'status-resolved') !== false,
        '发布者携带 CSRF 可以正常结帖',
        'status=' . $ownerResolve['status']
    );

    $reportWithoutCsrf = $bob->post('/posts/' . $postId . '/reports', [
        'reason' => 'MISSING-CSRF-' . $stamp,
    ]);
    check(
        $reportWithoutCsrf['status'] === 400,
        'R08 举报缺少 CSRF 时返回 400',
        'status=' . $reportWithoutCsrf['status']
    );

    $reportReason = 'M2-HARDEN-REPORT-' . $stamp;
    $firstReport = $bob->post('/posts/' . $postId . '/reports', [
        '_csrf' => $bobToken,
        'reason' => $reportReason,
    ]);
    check(
        $firstReport['status'] === 302,
        '普通激活用户携带 CSRF 可以提交举报',
        'status=' . $firstReport['status']
    );

    $duplicateReport = $bob->post('/posts/' . $postId . '/reports', [
        '_csrf' => $bobToken,
        'reason' => $reportReason,
    ]);
    check(
        $duplicateReport['status'] === 409,
        'R10 同一用户对同一帖子的待处理重复举报被拒绝',
        'status=' . $duplicateReport['status']
    );

    $ratePostIds = [];
    $rateResults = [];
    for ($index = 1; $index <= 5; $index++) {
        $rateTitle = 'M2-HARDEN-RATE-' . $index . '-' . $stamp;
        $created = $alice->post(
            '/posts/new',
            postFields($rateTitle, '举报频率测试帖子 ' . $index, $stamp, $aliceToken)
        );
        $ratePostId = redirectPostId($created);
        if ($ratePostId === null) {
            throw new RuntimeException('Rate-limit fixture post creation failed.');
        }
        $ratePostIds[] = $ratePostId;
        $rateResults[] = $bob->post('/posts/' . $ratePostId . '/reports', [
            '_csrf' => $bobToken,
            'reason' => 'RATE-ALLOWED-' . $index . '-' . $stamp,
        ]);
    }
    check(
        count(array_filter($rateResults, function (array $response): bool {
            return $response['status'] === 302;
        })) === 4,
        'R10 同一账号在窗口内前 5 次举报正常受理',
        'statuses=' . implode(',', array_column($rateResults, 'status'))
    );

    $rateDeniedReason = 'RATE-DENIED-' . $stamp;
    $rateLimited = $bob->post('/posts/' . $ratePostIds[4] . '/reports', [
        '_csrf' => $bobToken,
        'reason' => $rateDeniedReason,
    ]);
    $retryAfter = response_header($rateLimited, 'Retry-After');
    check(
        $rateLimited['status'] === 429
        && ctype_digit($retryAfter)
        && (int) $retryAfter >= 1
        && (int) $retryAfter <= 600,
        'R10 超过举报频率时返回 429 和 Retry-After',
        'status=' . $rateLimited['status'] . ',retry=' . $retryAfter
    );

    $ordinaryReports = $bob->get('/admin/reports');
    check(
        $ordinaryReports['status'] === 403
        && stripos(response_header($ordinaryReports, 'Cache-Control'), 'no-store') !== false,
        'R10 普通用户不能访问举报审核列表且响应不可缓存',
        'status=' . $ordinaryReports['status']
    );

    $ordinaryRemove = $bob->post('/admin/posts/' . $postId . '/remove', [
        '_csrf' => $bobToken,
    ]);
    check(
        $ordinaryRemove['status'] === 403 && $alice->get('/posts/' . $postId)['status'] === 200,
        'R10 普通用户不能下架帖子',
        'status=' . $ordinaryRemove['status']
    );

    $adminReports = $admin->get('/admin/reports');
    $adminToken = csrf_from($adminReports);
    check(
        $adminReports['status'] === 200
        && substr_count($adminReports['body'], $reportReason) === 1
        && strpos($adminReports['body'], $rateDeniedReason) === false
        && stripos(response_header($adminReports, 'Cache-Control'), 'no-store') !== false,
        '管理员可查看举报；重复与超限请求没有产生新记录',
        'status=' . $adminReports['status']
    );

    $removeWithoutCsrf = $admin->post('/admin/posts/' . $postId . '/remove', []);
    check(
        $removeWithoutCsrf['status'] === 400 && $alice->get('/posts/' . $postId)['status'] === 200,
        'R08 管理员下架帖子时同样校验 CSRF',
        'status=' . $removeWithoutCsrf['status']
    );

    $remove = $admin->post('/admin/posts/' . $postId . '/remove', [
        '_csrf' => $adminToken,
    ]);
    check(
        $remove['status'] === 302 && $alice->get('/posts/' . $postId)['status'] === 404,
        '管理员携带 CSRF 可以正常下架帖子',
        'status=' . $remove['status']
    );

    echo PHP_EOL;
    echo 'Result: ' . $passed . ' passed, ' . $failed . ' failed.' . PHP_EOL;
    echo 'Base URL: ' . $baseUrl . PHP_EOL;
    echo 'Primary test post id: ' . (int) $postId . PHP_EOL;
    exit($failed === 0 ? 0 : 1);
} catch (Throwable $e) {
    fwrite(STDERR, 'Test aborted: ' . $e->getMessage() . PHP_EOL);
    exit(2);
}
