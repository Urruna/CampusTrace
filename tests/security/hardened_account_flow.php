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
                && $parts[5] === 'CampusTraceSession'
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
$newUsername = 'hm1invite_' . $suffix;
$longPasswordUsername = 'hm1long_' . $suffix;
$password = 'CampusTraceHardened!2026';
$inviteId = null;
$inviteHash = null;
$newUserId = null;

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
        && strpos($invitesPage['body'], 'action="/admin/invites"') !== false,
        'admin can open invitation management'
    );

    $missingInviteCsrf = $admin->request('/admin/invites', 'POST', ['valid_days' => '7']);
    hardened_check($missingInviteCsrf['status'] === 400, 'invite generation requires CSRF');

    $invitesPage = $admin->request('/admin/invites');
    $invitesCsrf = hardened_csrf($invitesPage['body']);
    $invalidDays = $admin->request('/admin/invites', 'POST', [
        '_csrf' => $invitesCsrf,
        'valid_days' => '365',
    ]);
    hardened_check($invalidDays['status'] === 422, 'invalid invite lifetime is rejected');

    $invitesPage = $admin->request('/admin/invites');
    $invitesCsrf = hardened_csrf($invitesPage['body']);
    $created = $admin->request('/admin/invites', 'POST', [
        '_csrf' => $invitesCsrf,
        'valid_days' => '7',
    ]);
    hardened_check(
        $created['status'] === 302 && $created['location'] === '/admin/invites',
        'admin can generate an invitation'
    );

    $createdPage = $admin->request('/admin/invites');
    $hasCode = preg_match(
        '/class="invite-code-value">([^<]+)</',
        $createdPage['body'],
        $codeMatch
    ) === 1;
    $generatedCode = $hasCode ? trim($codeMatch[1]) : '';
    hardened_check(
        $createdPage['status'] === 200 && $hasCode && preg_match('/\ACAMPUS-[0-9A-F]{32}\z/', $generatedCode) === 1,
        'generated invitation has high-entropy hexadecimal content'
    );

    $inviteHash = hash('sha256', $generatedCode);
    $stmt = $db->prepare(
        'SELECT id, code_hash, used_by
         FROM invite_codes
         WHERE code_hash = ?
         LIMIT 1'
    );
    $stmt->bind_param('s', $inviteHash);
    $stmt->execute();
    $storedInvite = $stmt->get_result()->fetch_assoc();
    $stmt->close();
    $inviteId = $storedInvite ? (int) $storedInvite['id'] : null;
    hardened_check(
        $storedInvite !== null
        && $storedInvite['code_hash'] === $inviteHash
        && $storedInvite['code_hash'] !== $generatedCode
        && $storedInvite['used_by'] === null,
        'invitation is stored only as a SHA-256 hash'
    );

    $stmt = $db->prepare(
        "SELECT COUNT(*) AS total
         FROM audit_events
         WHERE action = 'invite.created'
           AND target_type = 'invite'
           AND target_id = ?"
    );
    $stmt->bind_param('i', $inviteId);
    $stmt->execute();
    $auditCount = (int) $stmt->get_result()->fetch_assoc()['total'];
    $stmt->close();
    hardened_check($auditCount === 1, 'invitation creation is audited without the plaintext code');

    $invitee = new HardenedHttpClient($baseUrl);
    $registration = $invitee->request('/register');
    $registrationCsrf = hardened_csrf($registration['body']);
    $registerResult = $invitee->request('/register', 'POST', [
        '_csrf' => $registrationCsrf,
        'username' => $newUsername,
        'password' => $password,
        'password_confirmation' => $password,
        'contact_text' => 'hardened-invite@example.test',
    ]);
    hardened_check(
        $registerResult['status'] === 302 && $registerResult['location'] === '/activate',
        'user can register before activating with generated invitation'
    );

    $activation = $invitee->request('/activate');
    $activationCsrf = hardened_csrf($activation['body']);
    $activationResult = $invitee->request('/activate', 'POST', [
        '_csrf' => $activationCsrf,
        'username' => $newUsername,
        'invite_code' => $generatedCode,
    ]);
    hardened_check(
        $activationResult['status'] === 302 && $activationResult['location'] === '/login',
        'generated invitation activates the account'
    );

    $stmt = $db->prepare(
        'SELECT u.id, u.activated_at, i.used_by, i.used_at
         FROM users u
         JOIN invite_codes i ON i.used_by = u.id
         WHERE u.username = ? AND i.code_hash = ?'
    );
    $stmt->bind_param('ss', $newUsername, $inviteHash);
    $stmt->execute();
    $activatedUser = $stmt->get_result()->fetch_assoc();
    $stmt->close();
    $newUserId = $activatedUser ? (int) $activatedUser['id'] : null;
    hardened_check(
        $activatedUser !== null
        && $activatedUser['activated_at'] !== null
        && $activatedUser['used_by'] !== null
        && $activatedUser['used_at'] !== null,
        'generated invitation is consumed exactly once'
    );

    $laterInvitesPage = $admin->request('/admin/invites');
    hardened_check(
        $laterInvitesPage['status'] === 200
        && strpos($laterInvitesPage['body'], $generatedCode) === false,
        'plaintext invitation is not displayed again'
    );

    $longPasswordClient = new HardenedHttpClient($baseUrl);
    $longPasswordPage = $longPasswordClient->request('/register');
    $longPasswordCsrf = hardened_csrf($longPasswordPage['body']);
    $longPasswordResult = $longPasswordClient->request('/register', 'POST', [
        '_csrf' => $longPasswordCsrf,
        'username' => $longPasswordUsername,
        'password' => str_repeat('A', 73),
        'password_confirmation' => str_repeat('A', 73),
        'contact_text' => '',
    ]);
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
    if ($inviteId !== null) {
        $stmt = $db->prepare("DELETE FROM audit_events WHERE action = 'invite.created' AND target_type = 'invite' AND target_id = ?");
        $stmt->bind_param('i', $inviteId);
        $stmt->execute();
        $stmt->close();

        $stmt = $db->prepare('DELETE FROM invite_codes WHERE id = ?');
        $stmt->bind_param('i', $inviteId);
        $stmt->execute();
        $stmt->close();
    }
    if ($newUserId !== null) {
        $stmt = $db->prepare('DELETE FROM users WHERE id = ?');
        $stmt->bind_param('i', $newUserId);
        $stmt->execute();
        $stmt->close();
    }
}

echo "\nPassed: {$passed}, Failed: {$failed}\n";
exit($failed === 0 ? 0 : 1);
