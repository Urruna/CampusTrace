<?php

declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

require_once dirname(__DIR__, 2) . '/app/bootstrap.php';
require_once CAMPUS_APP . '/models/Claim.php';

if (app_config('db_name') !== 'campustrace_claims_test') {
    fwrite(STDERR, "Use the dedicated campustrace_claims_test database from the CLI.\n");
    exit(1);
}

function writeClaimFixture(mysqli $connection, string $sql, string $types, ...$params): int
{
    $statement = $connection->prepare($sql);
    $statement->bind_param($types, ...$params);
    $statement->execute();
    $id = (int) $statement->insert_id;
    $statement->close();
    return $id;
}

function expectContact(?string $expected, ?string $actual, string $label): void
{
    if ($actual !== $expected) {
        throw new RuntimeException('Contact policy failed: ' . $label);
    }
    echo "PASS $label\n";
}

$connection = db();
$claims = new Claim($connection);
$suffix = bin2hex(random_bytes(6));
$address = 'claim-policy@example.test';
$userSql = "INSERT INTO users (username, password_hash, role, contact_text, activated_at)
            VALUES (?, 'fixture-without-login', ?, ?, NOW())";
$connection->begin_transaction();

try {
    $publisher = writeClaimFixture($connection, $userSql, 'sss', 'owner_' . $suffix, 'user', $address);
    $requester = writeClaimFixture($connection, $userSql, 'sss', 'requester_' . $suffix, 'user', '');
    $other = writeClaimFixture($connection, $userSql, 'sss', 'other_' . $suffix, 'user', '');
    $admin = writeClaimFixture($connection, $userSql, 'sss', 'admin_' . $suffix, 'admin', '');
    $post = writeClaimFixture(
        $connection,
        "INSERT INTO posts (owner_id, post_type, title, description, category, location, status)
         VALUES (?, 'found', 'Contact policy fixture', 'Fixture', 'Fixture', 'Fixture', 'open')",
        'i',
        $publisher
    );
    $claim = writeClaimFixture(
        $connection,
        "INSERT INTO claims (post_id, requester_id, reason, clue) VALUES (?, ?, 'Fixture', 'Fixture')",
        'ii',
        $post,
        $requester
    );

    expectContact(null, $claims->authorizedContact($claim, $requester), 'pending request');
    $claimStateSql = 'UPDATE claims SET status = ? WHERE id = ?';
    writeClaimFixture($connection, $claimStateSql, 'si', 'approved', $claim);
    expectContact($address, $claims->authorizedContact($claim, $requester), 'active approved applicant on open post');
    expectContact(null, $claims->authorizedContact($claim, $other), 'unrelated account');
    expectContact(null, $claims->authorizedContact($claim, $publisher), 'post publisher');
    expectContact(null, $claims->authorizedContact($claim, $admin), 'admin is not the approved applicant');
    expectContact(null, $claims->authorizedContact(0, $requester), 'missing claim');

    writeClaimFixture($connection, 'UPDATE users SET activated_at = NULL WHERE id = ?', 'i', $requester);
    expectContact(null, $claims->authorizedContact($claim, $requester), 'account deactivation');
    writeClaimFixture($connection, 'UPDATE users SET activated_at = NOW() WHERE id = ?', 'i', $requester);

    foreach (['rejected', 'revoked'] as $state) {
        writeClaimFixture($connection, $claimStateSql, 'si', $state, $claim);
        expectContact(null, $claims->authorizedContact($claim, $requester), $state . ' claim');
    }
    writeClaimFixture($connection, $claimStateSql, 'si', 'approved', $claim);

    $postStateSql = 'UPDATE posts SET status = ? WHERE id = ?';
    foreach (['resolved', 'removed'] as $state) {
        writeClaimFixture($connection, $postStateSql, 'si', $state, $post);
        expectContact(null, $claims->authorizedContact($claim, $requester), $state . ' post');
    }
    writeClaimFixture($connection, $postStateSql, 'si', 'open', $post);

    $contactSql = 'UPDATE users SET contact_text = ? WHERE id = ?';
    writeClaimFixture($connection, $contactSql, 'si', 'fixture outside the allowed address format', $publisher);
    expectContact(null, $claims->authorizedContact($claim, $requester), 'publisher contact format is outside the course allowlist');
    writeClaimFixture($connection, $contactSql, 'si', '模拟联系方式：' . $address, $publisher);
    expectContact('模拟联系方式：' . $address, $claims->authorizedContact($claim, $requester), 'seed contact format');
} finally {
    $connection->rollback();
}
