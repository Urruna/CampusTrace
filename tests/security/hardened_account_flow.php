<?php

declare(strict_types=1);

final class HardenedHttpClient
{
    private $baseUrl;
    private $cookieFile;

    public function __construct(string $baseUrl)
    {
        $this->baseUrl = rtrim($baseUrl, '/');
        $this->cookieFile = tempnam(sys_get_temp_dir(), 'campustrace_hardened_');
    }

    public function __destruct()
    {
        if (is_string($this->cookieFile) && is_file($this->cookieFile)) {
            unlink($this->cookieFile);
        }
    }

    public function request(string $path, string $method = 'GET', array $data = []): array
    {
        $headers = [];
        $ch = curl_init($this->baseUrl . $path);
        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_COOKIEJAR => $this->cookieFile,
            CURLOPT_COOKIEFILE => $this->cookieFile,
            CURLOPT_CONNECTTIMEOUT => 5,
            CURLOPT_TIMEOUT => 10,
            CURLOPT_CUSTOMREQUEST => $method,
            CURLOPT_HEADERFUNCTION => function ($curl, string $line) use (&$headers): int {
                $headers[] = trim($line);
                return strlen($line);
            },
        ]);
        if ($method === 'POST') {
            curl_setopt($ch, CURLOPT_POSTFIELDS, http_build_query($data));
        }

        $body = curl_exec($ch);
        if ($body === false) {
            throw new RuntimeException('HTTP request failed: ' . curl_error($ch));
        }
        $status = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
        curl_close($ch);

        $location = null;
        foreach ($headers as $header) {
            if (stripos($header, 'Location:') === 0) {
                $location = trim(substr($header, 9));
            }
        }

        return [
            'status' => $status,
            'body' => $body,
            'location' => $location,
        ];
    }

    public function sessionId(): ?string
    {
        if (!is_string($this->cookieFile) || !is_file($this->cookieFile)) {
            return null;
        }

        foreach (file($this->cookieFile, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) as $line) {
            $line = preg_replace('/^#HttpOnly_/', '', $line);
            if ($line === '' || $line[0] === '#') {
                continue;
            }
            $parts = explode("\t", $line);
            if (count($parts) >= 7
                && preg_match('/\ACampusTrace.*Session\z/', $parts[5]) === 1
                && $parts[6] !== '') {
                return $parts[6];
            }
        }

        return null;
    }
}

$passed = 0;
$failed = 0;

function hardened_check(bool $condition, string $name): void
{
    global $passed, $failed;
    if ($condition) {
        $passed++;
        echo "[PASS] {$name}\n";
        return;
    }

    $failed++;
    echo "[FAIL] {$name}\n";
}

function hardened_csrf(string $html): string
{
    if (!preg_match('/name="_csrf" value="([^"]+)"/', $html, $matches)) {
        throw new RuntimeException('CSRF token was not found.');
    }

    return $matches[1];
}

function hardened_login(
    HardenedHttpClient $client,
    string $username,
    string $password
): array {
    $page = $client->request('/login');
    if ($page['status'] !== 200) {
        throw new RuntimeException('Login page did not return 200.');
    }

    return $client->request('/login', 'POST', [
        '_csrf' => hardened_csrf($page['body']),
        'username' => $username,
        'password' => $password,
    ]);
}

function hardened_register(
    HardenedHttpClient $client,
    string $username,
    string $password,
    string $contactText
): array {
    $page = $client->request('/register');
    if ($page['status'] !== 200) {
        throw new RuntimeException('Registration page did not return 200.');
    }

    return $client->request('/register', 'POST', [
        '_csrf' => hardened_csrf($page['body']),
        'username' => $username,
        'password' => $password,
        'password_confirmation' => $password,
        'contact_text' => $contactText,
    ]);
}

function hardened_generated_code(array $page): string
{
    if ($page['status'] !== 200
        || !preg_match('/class="invite-code-value">([^<]+)</', $page['body'], $matches)) {
        throw new RuntimeException('Generated invitation code was not displayed.');
    }

    return trim($matches[1]);
}

function hardened_user_id(mysqli $db, string $username): ?int
{
    $stmt = $db->prepare('SELECT id FROM users WHERE username = ? LIMIT 1');
    $stmt->bind_param('s', $username);
    $stmt->execute();
    $row = $stmt->get_result()->fetch_assoc();
    $stmt->close();

    return $row ? (int) $row['id'] : null;
}

$baseUrl = $argv[1] ?? 'http://127.0.0.1:8080';
$config = require dirname(__DIR__, 2) . '/app/config.local.php';
mysqli_report(MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT);
$db = new mysqli(
    $config['db_host'],
    $config['db_user'],
    $config['db_password'],
    $config['db_name'],
    $config['db_port']
);
$db->set_charset('utf8mb4');

$suffix = bin2hex(random_bytes(5));
$targetUsername = 'hm1invite_' . $suffix;
$wrongUsername = 'hm1wrong_' . $suffix;
$revokedUsername = 'hm1revoke_' . $suffix;
$rateUsername = 'hm1rate_' . $suffix;
$longPasswordUsername = 'hm1long_' . $suffix;
$password = 'CampusTraceHardened!2026';
$testUsernames = [
    $targetUsername,
    $wrongUsername,
    $revokedUsername,
    $rateUsername,
];
$testThrottleKeys = [];
$testInviteIds = [];

try {
    $alice = new HardenedHttpClient($baseUrl);
    $aliceLogin = $alice->request('/login');
    hardened_check($aliceLogin['status'] === 200, 'hardened GET /login returns 200');
    $beforeLoginSession = $alice->sessionId();
    $aliceCsrf = hardened_csrf($aliceLogin['body']);

    $missingLoginCsrf = $alice->request('/login', 'POST', [
        'username' => 'alice',
        'password' => 'CampusTrace!Demo2026',
    ]);
    hardened_check($missingLoginCsrf['status'] === 400, 'login without CSRF is rejected');

    $aliceLogin = $alice->request('/login', 'POST', [
        '_csrf' => $aliceCsrf,
        'username' => 'alice',
        'password' => 'CampusTrace!Demo2026',
    ]);
    $afterLoginSession = $alice->sessionId();
    hardened_check(
        $aliceLogin['status'] === 302
        && is_string($beforeLoginSession)
        && is_string($afterLoginSession)
        && $beforeLoginSession !== $afterLoginSession,
        'successful login rotates the session ID'
    );

    $forbiddenInvites = $alice->request('/admin/invites');
    hardened_check($forbiddenInvites['status'] === 403, 'normal user cannot manage invitations');

    $accountPage = $alice->request('/account');
    hardened_check(
        $accountPage['status'] === 200 && strpos($accountPage['body'], '/admin/invites') === false,
        'normal user account page has no invite-management link'
    );

    $accountCsrf = hardened_csrf($accountPage['body']);
    $missingLogoutCsrf = $alice->request('/logout', 'POST', []);
    hardened_check($missingLogoutCsrf['status'] === 400, 'logout without CSRF is rejected');

    $logout = $alice->request('/logout', 'POST', ['_csrf' => $accountCsrf]);
    $afterLogoutAccount = $alice->request('/account');
    hardened_check(
        $logout['status'] === 302
        && $logout['location'] === '/login'
        && $afterLogoutAccount['status'] === 302,
        'logout destroys authenticated access'
    );

    $targetClient = new HardenedHttpClient($baseUrl);
    $wrongClient = new HardenedHttpClient($baseUrl);
    $revokedClient = new HardenedHttpClient($baseUrl);
    $rateClient = new HardenedHttpClient($baseUrl);

    hardened_check(
        hardened_register($targetClient, $targetUsername, $password, 'target@example.test')['status'] === 302
        && hardened_register($wrongClient, $wrongUsername, $password, 'wrong@example.test')['status'] === 302
        && hardened_register($revokedClient, $revokedUsername, $password, 'revoked@example.test')['status'] === 302
        && hardened_register($rateClient, $rateUsername, $password, 'rate@example.test')['status'] === 302,
        'pending users can register before invitation issuance'
    );

    $targetUserId = hardened_user_id($db, $targetUsername);
    $wrongUserId = hardened_user_id($db, $wrongUsername);
    $revokedUserId = hardened_user_id($db, $revokedUsername);
    $rateUserId = hardened_user_id($db, $rateUsername);
    hardened_check(
        $targetUserId !== null
        && $wrongUserId !== null
        && $revokedUserId !== null
        && $rateUserId !== null,
        'pending user records are available for invitation binding'
    );

    $admin = new HardenedHttpClient($baseUrl);
    $adminLogin = hardened_login($admin, 'admin', 'CampusTrace!Demo2026');
    hardened_check($adminLogin['status'] === 302, 'admin can log in');

    $adminAccount = $admin->request('/account');
    hardened_check(
        $adminAccount['status'] === 200
        && strpos($adminAccount['body'], 'href="/admin/invites"') !== false,
        'admin account page links to invitation management'
    );

    $invitesPage = $admin->request('/admin/invites');
    hardened_check(
        $invitesPage['status'] === 200
        && strpos($invitesPage['body'], 'action="/admin/invites"') !== false
        && strpos($invitesPage['body'], h_value($targetUsername)) !== false,
        'admin invitation page lists pending users'
    );

    $missingInviteCsrf = $admin->request('/admin/invites', 'POST', [
        'user_id' => (string) $targetUserId,
        'valid_days' => '7',
    ]);
    hardened_check($missingInviteCsrf['status'] === 400, 'invite generation requires CSRF');

    $invitesPage = $admin->request('/admin/invites');
    $invitesCsrf = hardened_csrf($invitesPage['body']);
    $invalidDays = $admin->request('/admin/invites', 'POST', [
        '_csrf' => $invitesCsrf,
        'user_id' => (string) $targetUserId,
        'valid_days' => '365',
    ]);
    hardened_check($invalidDays['status'] === 422, 'invalid invite lifetime is rejected');

    $invitesPage = $admin->request('/admin/invites');
    $invitesCsrf = hardened_csrf($invitesPage['body']);
    $created = $admin->request('/admin/invites', 'POST', [
        '_csrf' => $invitesCsrf,
        'user_id' => (string) $targetUserId,
        'valid_days' => '7',
    ]);
    hardened_check(
        $created['status'] === 302 && $created['location'] === '/admin/invites',
        'admin can generate an invitation bound to a pending user'
    );

    $createdPage = $admin->request('/admin/invites');
    $generatedCode = hardened_generated_code($createdPage);
    hardened_check(
        preg_match('/\ACAMPUS-[0-9A-F]{32}\z/', $generatedCode) === 1
        && strpos($createdPage['body'], h_value($targetUsername)) !== false,
        'generated invitation has high entropy and shows its bound user'
    );

    $inviteHash = hash('sha256', $generatedCode);
    $stmt = $db->prepare(
        'SELECT id, code_hash, issued_for_user_id, created_by, used_by, revoked_at
         FROM invite_codes
         WHERE code_hash = ?
         LIMIT 1'
    );
    $stmt->bind_param('s', $inviteHash);
    $stmt->execute();
    $storedInvite = $stmt->get_result()->fetch_assoc();
    $stmt->close();
    if ($storedInvite) {
        $testInviteIds[] = (int) $storedInvite['id'];
    }
    hardened_check(
        $storedInvite !== null
        && $storedInvite['code_hash'] === $inviteHash
        && (int) $storedInvite['issued_for_user_id'] === $targetUserId
        && $storedInvite['created_by'] !== null
        && $storedInvite['used_by'] === null
        && $storedInvite['revoked_at'] === null,
        'invitation is stored as a hash and bound to the selected user'
    );

    $stmt = $db->prepare(
        "SELECT COUNT(*) AS total
         FROM audit_events
         WHERE action = 'invite.created'
           AND target_type = 'invite'
           AND target_id = ?"
    );
    $stmt->bind_param('i', $storedInvite['id']);
    $stmt->execute();
    $auditCount = (int) $stmt->get_result()->fetch_assoc()['total'];
    $stmt->close();
    hardened_check($auditCount === 1, 'invitation creation is audited without the plaintext code');

    $wrongActivationPage = $wrongClient->request('/activate');
    $wrongActivationCsrf = hardened_csrf($wrongActivationPage['body']);
    $wrongActivation = $wrongClient->request('/activate', 'POST', [
        '_csrf' => $wrongActivationCsrf,
        'username' => $wrongUsername,
        'invite_code' => $generatedCode,
    ]);
    $stmt = $db->prepare(
        'SELECT activated_at FROM users WHERE id = ?'
    );
    $stmt->bind_param('i', $wrongUserId);
    $stmt->execute();
    $wrongUserRow = $stmt->get_result()->fetch_assoc();
    $stmt->close();
    hardened_check(
        $wrongActivation['status'] === 422
        && $wrongUserRow['activated_at'] === null,
        'invitation bound to one user cannot activate another account'
    );

    $stmt = $db->prepare(
        "SELECT COUNT(*) AS total
         FROM audit_events
         WHERE actor_id = ?
           AND action = 'invite.activation_failed'
           AND result = 'failure'"
    );
    $stmt->bind_param('i', $wrongUserId);
    $stmt->execute();
    $failedAuditCount = (int) $stmt->get_result()->fetch_assoc()['total'];
    $stmt->close();
    hardened_check($failedAuditCount === 1, 'binding mismatch emits a failed activation audit event');

    $activation = $targetClient->request('/activate');
    $activationCsrf = hardened_csrf($activation['body']);
    $activationResult = $targetClient->request('/activate', 'POST', [
        '_csrf' => $activationCsrf,
        'username' => $targetUsername,
        'invite_code' => $generatedCode,
    ]);
    hardened_check(
        $activationResult['status'] === 302 && $activationResult['location'] === '/login',
        'bound invitation activates the selected account'
    );

    $stmt = $db->prepare(
        'SELECT u.id, u.activated_at, i.used_by, i.used_at
         FROM users u
         JOIN invite_codes i ON i.used_by = u.id
         WHERE u.username = ? AND i.code_hash = ?'
    );
    $stmt->bind_param('ss', $targetUsername, $inviteHash);
    $stmt->execute();
    $activatedUser = $stmt->get_result()->fetch_assoc();
    $stmt->close();
    hardened_check(
        $activatedUser !== null
        && $activatedUser['activated_at'] !== null
        && $activatedUser['used_by'] !== null
        && $activatedUser['used_at'] !== null,
        'bound invitation is consumed exactly once'
    );

    $stmt = $db->prepare(
        "SELECT COUNT(*) AS total
         FROM audit_events
         WHERE actor_id = ?
           AND action = 'invite.activation_succeeded'
           AND target_type = 'invite'
           AND target_id = ?"
    );
    $stmt->bind_param('ii', $targetUserId, $storedInvite['id']);
    $stmt->execute();
    $activationAuditCount = (int) $stmt->get_result()->fetch_assoc()['total'];
    $stmt->close();
    hardened_check($activationAuditCount === 1, 'successful activation emits an audit event');

    $reuse = $targetClient->request('/activate', 'POST', [
        '_csrf' => $activationCsrf,
        'username' => $targetUsername,
        'invite_code' => $generatedCode,
    ]);
    hardened_check($reuse['status'] === 422, 'used invitation cannot be reused');

    $laterInvitesPage = $admin->request('/admin/invites');
    hardened_check(
        $laterInvitesPage['status'] === 200
        && strpos($laterInvitesPage['body'], $generatedCode) === false,
        'plaintext invitation is not displayed again'
    );

    $invitesCsrf = hardened_csrf($laterInvitesPage['body']);
    $revokedCreate = $admin->request('/admin/invites', 'POST', [
        '_csrf' => $invitesCsrf,
        'user_id' => (string) $revokedUserId,
        'valid_days' => '1',
    ]);
    hardened_check($revokedCreate['status'] === 302, 'admin can issue a second bound invitation');

    $revokePage = $admin->request('/admin/invites');
    $revokedCode = hardened_generated_code($revokePage);
    $revokedHash = hash('sha256', $revokedCode);
    $stmt = $db->prepare(
        'SELECT id FROM invite_codes WHERE code_hash = ? LIMIT 1'
    );
    $stmt->bind_param('s', $revokedHash);
    $stmt->execute();
    $revokedInviteRow = $stmt->get_result()->fetch_assoc();
    $stmt->close();
    $revokedInviteId = $revokedInviteRow ? (int) $revokedInviteRow['id'] : null;
    if ($revokedInviteId !== null) {
        $testInviteIds[] = $revokedInviteId;
    }
    hardened_check(
        $revokedInviteId !== null
        && strpos($revokePage['body'], '/admin/invites/' . $revokedInviteId . '/revoke') !== false,
        'active invitation exposes a revoke action'
    );

    $missingRevokeCsrf = $admin->request(
        '/admin/invites/' . $revokedInviteId . '/revoke',
        'POST',
        []
    );
    hardened_check($missingRevokeCsrf['status'] === 400, 'invitation revoke requires CSRF');

    $revokeCsrf = hardened_csrf($revokePage['body']);
    $revoked = $admin->request(
        '/admin/invites/' . $revokedInviteId . '/revoke',
        'POST',
        ['_csrf' => $revokeCsrf]
    );
    hardened_check(
        $revoked['status'] === 302 && $revoked['location'] === '/admin/invites',
        'admin can revoke an unused invitation'
    );

    $stmt = $db->prepare(
        'SELECT revoked_by, revoked_at FROM invite_codes WHERE id = ? LIMIT 1'
    );
    $stmt->bind_param('i', $revokedInviteId);
    $stmt->execute();
    $revokedState = $stmt->get_result()->fetch_assoc();
    $stmt->close();
    hardened_check(
        $revokedState !== null
        && $revokedState['revoked_by'] !== null
        && $revokedState['revoked_at'] !== null,
        'revocation records the administrator and timestamp'
    );

    $stmt = $db->prepare(
        "SELECT COUNT(*) AS total
         FROM audit_events
         WHERE action = 'invite.revoked'
           AND target_type = 'invite'
           AND target_id = ?
           AND result = 'success'"
    );
    $stmt->bind_param('i', $revokedInviteId);
    $stmt->execute();
    $revokeAuditCount = (int) $stmt->get_result()->fetch_assoc()['total'];
    $stmt->close();
    hardened_check($revokeAuditCount === 1, 'invitation revocation emits an audit event');

    $revokedActivationPage = $revokedClient->request('/activate');
    $revokedActivationCsrf = hardened_csrf($revokedActivationPage['body']);
    $revokedActivation = $revokedClient->request('/activate', 'POST', [
        '_csrf' => $revokedActivationCsrf,
        'username' => $revokedUsername,
        'invite_code' => $revokedCode,
    ]);
    hardened_check(
        $revokedActivation['status'] === 422,
        'revoked invitation cannot activate an account'
    );

    $reissuePage = $admin->request('/admin/invites');
    $reissueCsrf = hardened_csrf($reissuePage['body']);
    $admin->request('/admin/invites', 'POST', [
        '_csrf' => $reissueCsrf,
        'user_id' => (string) $rateUserId,
        'valid_days' => '7',
    ]);
    $firstRatePage = $admin->request('/admin/invites');
    $firstRateCode = hardened_generated_code($firstRatePage);
    $firstRateHash = hash('sha256', $firstRateCode);

    $reissuePage = $admin->request('/admin/invites');
    $reissueCsrf = hardened_csrf($reissuePage['body']);
    $admin->request('/admin/invites', 'POST', [
        '_csrf' => $reissueCsrf,
        'user_id' => (string) $rateUserId,
        'valid_days' => '7',
    ]);
    $secondRatePage = $admin->request('/admin/invites');
    $secondRateCode = hardened_generated_code($secondRatePage);
    $secondRateHash = hash('sha256', $secondRateCode);

    $stmt = $db->prepare(
        'SELECT id, code_hash, revoked_at, revoked_by
         FROM invite_codes
         WHERE code_hash IN (?, ?)
         ORDER BY id ASC'
    );
    $stmt->bind_param('ss', $firstRateHash, $secondRateHash);
    $stmt->execute();
    $rateInvites = $stmt->get_result()->fetch_all(MYSQLI_ASSOC);
    $stmt->close();
    foreach ($rateInvites as $rateInvite) {
        $testInviteIds[] = (int) $rateInvite['id'];
    }
    hardened_check(
        count($rateInvites) === 2
        && $rateInvites[0]['revoked_at'] !== null
        && $rateInvites[0]['revoked_by'] !== null
        && $rateInvites[1]['revoked_at'] === null,
        'reissuing an invitation revokes the prior active code'
    );

    $ratePage = $rateClient->request('/activate');
    $rateCsrf = hardened_csrf($ratePage['body']);
    $statuses = [];
    for ($attempt = 1; $attempt <= 5; $attempt++) {
        $response = $rateClient->request('/activate', 'POST', [
            '_csrf' => $rateCsrf,
            'username' => $rateUsername,
            'invite_code' => 'CAMPUS-INVALID-' . $attempt,
        ]);
        $statuses[] = $response['status'];
    }
    hardened_check(
        $statuses === [422, 422, 422, 422, 429],
        'repeated activation failures reach the rate limit'
    );

    $blockedCorrectCode = $rateClient->request('/activate', 'POST', [
        '_csrf' => $rateCsrf,
        'username' => $rateUsername,
        'invite_code' => $secondRateCode,
    ]);
    hardened_check(
        $blockedCorrectCode['status'] === 429,
        'locked activation rejects even the correct invitation code'
    );

    $stmt = $db->prepare(
        "SELECT COUNT(*) AS total
         FROM audit_events
         WHERE actor_id = ?
           AND action = 'invite.activation_failed'
           AND result = 'failure'"
    );
    $stmt->bind_param('i', $rateUserId);
    $stmt->execute();
    $rateAuditCount = (int) $stmt->get_result()->fetch_assoc()['total'];
    $stmt->close();
    hardened_check($rateAuditCount === 5, 'rate-limited activation failures are audited');

    $longPasswordResult = hardened_register(
        new HardenedHttpClient($baseUrl),
        $longPasswordUsername,
        str_repeat('A', 73),
        ''
    );
    $stmt = $db->prepare('SELECT COUNT(*) AS total FROM users WHERE username = ?');
    $stmt->bind_param('s', $longPasswordUsername);
    $stmt->execute();
    $longPasswordRows = (int) $stmt->get_result()->fetch_assoc()['total'];
    $stmt->close();
    hardened_check(
        $longPasswordResult['status'] === 422 && $longPasswordRows === 0,
        'password longer than 72 bytes is rejected without database changes'
    );
} finally {
    $testUserIds = [];
    foreach ($testUsernames as $testUsername) {
        $id = hardened_user_id($db, $testUsername);
        if ($id !== null) {
            $testUserIds[] = $id;
        }
        $testThrottleKeys[] = hash(
            'sha256',
            'activation|' . strtolower($testUsername) . '|127.0.0.1'
        );
    }

    foreach ($testThrottleKeys as $throttleKey) {
        $stmt = $db->prepare('DELETE FROM invite_activation_throttles WHERE throttle_key = ?');
        $stmt->bind_param('s', $throttleKey);
        $stmt->execute();
        $stmt->close();
    }

    foreach ($testUserIds as $testUserId) {
        $stmt = $db->prepare(
            'SELECT id FROM invite_codes
             WHERE issued_for_user_id = ? OR used_by = ?'
        );
        $stmt->bind_param('ii', $testUserId, $testUserId);
        $stmt->execute();
        $rows = $stmt->get_result()->fetch_all(MYSQLI_ASSOC);
        $stmt->close();
        foreach ($rows as $row) {
            $testInviteIds[] = (int) $row['id'];
        }
    }

    foreach (array_unique($testInviteIds) as $testInviteId) {
        $stmt = $db->prepare(
            "DELETE FROM audit_events
             WHERE target_type = 'invite' AND target_id = ?"
        );
        $stmt->bind_param('i', $testInviteId);
        $stmt->execute();
        $stmt->close();

        $stmt = $db->prepare('DELETE FROM invite_codes WHERE id = ?');
        $stmt->bind_param('i', $testInviteId);
        $stmt->execute();
        $stmt->close();
    }

    foreach ($testUserIds as $testUserId) {
        $stmt = $db->prepare('DELETE FROM audit_events WHERE actor_id = ?');
        $stmt->bind_param('i', $testUserId);
        $stmt->execute();
        $stmt->close();

        $stmt = $db->prepare('DELETE FROM users WHERE id = ?');
        $stmt->bind_param('i', $testUserId);
        $stmt->execute();
        $stmt->close();
    }
}

echo "\nPassed: {$passed}, Failed: {$failed}\n";
exit($failed === 0 ? 0 : 1);

function h_value(string $value): string
{
    return htmlspecialchars($value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}
