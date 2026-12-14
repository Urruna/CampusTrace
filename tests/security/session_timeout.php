<?php

declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

require_once dirname(__DIR__, 2) . '/app/bootstrap.php';

$beforeId = session_id();
$_SESSION['user_id'] = 1;
$_SESSION['_last_activity'] = time() - 3600;
$expired = session_idle_timeout_reached();
$afterId = session_id();

$passed = 0;
$failed = 0;
function session_test_check(bool $condition, string $name): void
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

session_test_check($expired === true, 'stale session is detected');
session_test_check(!isset($_SESSION['user_id']), 'stale session removes authenticated user data');
session_test_check(is_string($beforeId) && is_string($afterId) && $beforeId !== $afterId, 'stale session is rotated');

echo "\nPassed: {$passed}, Failed: {$failed}\n";
exit($failed === 0 ? 0 : 1);
