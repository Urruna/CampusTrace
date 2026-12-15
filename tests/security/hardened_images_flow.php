<?php

declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

require_once dirname(__DIR__, 2) . '/app/bootstrap.php';
require_once CAMPUS_APP . '/services/ImageService.php';
session_write_close();

$base = rtrim($argv[1] ?? 'http://127.0.0.1:8081', '/');
$host = parse_url($base, PHP_URL_HOST);
$privateV4 = is_string($host) && preg_match('/\A(?:10\.|127\.|192\.168\.|172\.(?:1[6-9]|2\d|3[01])\.)/', $host)
    && filter_var($host, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4);
if (!in_array(app_config('db_name'), ['campustrace_baseline', 'campustrace_hardened'], true)
    || parse_url($base, PHP_URL_SCHEME) !== 'http'
    || ($host !== 'localhost' && !$privateV4)) {
    fwrite(STDERR, "Use a local Hardened instance and its simulated database.\n");
    exit(1);
}

function hardened_image_expect(bool $condition, string $label): void
{
    if (!$condition) {
        throw new RuntimeException($label);
    }
    echo "[PASS] " . $label . "\n";
}

function hardened_image_client()
{
    $client = curl_init();
    curl_setopt_array($client, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_HEADER => true,
        CURLOPT_COOKIEFILE => '',
        CURLOPT_CONNECTTIMEOUT => 3,
        CURLOPT_TIMEOUT => 20,
        CURLOPT_PROXY => '',
    ]);
    return $client;
}

function hardened_image_request(
    $client,
    string $base,
    string $path,
    string $method = 'GET',
    ?array $body = null
): array {
    curl_setopt($client, CURLOPT_URL, $base . $path);
    if ($method === 'GET') {
        curl_setopt($client, CURLOPT_HTTPGET, true);
    } else {
        curl_setopt($client, CURLOPT_POST, true);
        curl_setopt($client, CURLOPT_POSTFIELDS, $body ?? []);
    }

    $raw = curl_exec($client);
    if ($raw === false) {
        throw new RuntimeException('Local HTTP request failed: ' . curl_error($client));
    }
    $headerSize = (int) curl_getinfo($client, CURLINFO_HEADER_SIZE);

    return [
        'code' => (int) curl_getinfo($client, CURLINFO_HTTP_CODE),
        'path' => parse_url((string) curl_getinfo($client, CURLINFO_REDIRECT_URL), PHP_URL_PATH),
        'type' => (string) curl_getinfo($client, CURLINFO_CONTENT_TYPE),
        'headers' => strtolower(substr($raw, 0, $headerSize)),
        'body' => substr($raw, $headerSize),
    ];
}

function hardened_image_token(array $response): string
{
    if ($response['code'] !== 200
        || preg_match('/name="_csrf" value="([^"]+)"/', $response['body'], $parts) !== 1) {
        throw new RuntimeException('Expected a working form with a CSRF token.');
    }
    return $parts[1];
}

function hardened_image_login($client, string $base, string $username): string
{
    $token = hardened_image_token(hardened_image_request($client, $base, '/login'));
    $login = hardened_image_request($client, $base, '/login', 'POST', [
        '_csrf' => $token,
        'username' => $username,
        'password' => 'CampusTrace!Demo2026',
    ]);
    if ($login['code'] !== 302 || $login['path'] !== '/') {
        throw new RuntimeException('Could not log in with the seeded user ' . $username);
    }
    return hardened_image_token(hardened_image_request($client, $base, '/account'));
}

function hardened_image_upload(
    $client,
    string $base,
    int $postId,
    array $files,
    ?string $csrfToken
): array {
    $body = [];
    if ($csrfToken !== null) {
        $body['_csrf'] = $csrfToken;
    }
    foreach (array_values($files) as $index => $file) {
        $extension = strtolower(pathinfo($file['name'], PATHINFO_EXTENSION));
        $mime = $extension === 'png' ? 'image/png' : 'image/jpeg';
        $body['images[' . $index . ']'] = new CURLFile(
            $file['path'],
            $mime,
            $file['name']
        );
    }

    return hardened_image_request(
        $client,
        $base,
        '/posts/' . $postId . '/image',
        'POST',
        $body
    );
}

function hardened_image_delete(
    $client,
    string $base,
    int $postId,
    int $imageId,
    ?string $csrfToken
): array {
    $body = $csrfToken === null ? [] : ['_csrf' => $csrfToken];
    return hardened_image_request(
        $client,
        $base,
        '/posts/' . $postId . '/images/' . $imageId . '/delete',
        'POST',
        $body
    );
}

function hardened_image_sql(string $sql, string $types, ...$values): mysqli_stmt
{
    $stmt = db()->prepare($sql);
    $stmt->bind_param($types, ...$values);
    $stmt->execute();
    return $stmt;
}

function hardened_image_gallery(int $postId): array
{
    $stmt = hardened_image_sql(
        'SELECT id, post_id, storage_name, mime_type, file_size, width, height
         FROM post_images
         WHERE post_id = ?
         ORDER BY created_at ASC, id ASC',
        'i',
        $postId
    );
    $rows = $stmt->get_result()->fetch_all(MYSQLI_ASSOC);
    $stmt->close();
    return $rows;
}

function hardened_image_post(int $postId): ?array
{
    $stmt = hardened_image_sql(
        'SELECT id, owner_id, status, current_image_id FROM posts WHERE id = ? LIMIT 1',
        'i',
        $postId
    );
    $row = $stmt->get_result()->fetch_assoc();
    $stmt->close();
    return $row ?: null;
}

function hardened_image_write(string $path, string $format, int $width = 32, int $height = 24): void
{
    $image = imagecreatetruecolor($width, $height);
    $background = imagecolorallocate($image, 25, 54, 103);
    imagefill($image, 0, 0, $background);
    $written = $format === 'png'
        ? imagepng($image, $path)
        : imagejpeg($image, $path, 90);
    imagedestroy($image);
    if (!$written) {
        throw new RuntimeException('Could not create local image fixture.');
    }
}

function hardened_image_create_post(int $ownerId, string $tag): int
{
    $stmt = hardened_image_sql(
        "INSERT INTO posts (owner_id, post_type, title, description, category, location)
         VALUES (?, 'found', ?, 'Hardened image test fixture', '测试', '测试地点')",
        'is',
        $ownerId,
        'Hardened 图片测试 ' . $tag
    );
    $postId = (int) $stmt->insert_id;
    $stmt->close();
    return $postId;
}

function hardened_image_storage_files(): array
{
    $files = [];
    $dir = (string) app_config('storage_dir');
    foreach (scandir($dir) ?: [] as $name) {
        if ($name !== '.' && $name !== '..' && $name !== '.gitkeep'
            && is_file($dir . DIRECTORY_SEPARATOR . $name)) {
            $files[] = $name;
        }
    }
    sort($files);
    return $files;
}

function hardened_image_cleanup_post(int $postId): void
{
    foreach (hardened_image_gallery($postId) as $image) {
        $path = rtrim((string) app_config('storage_dir'), '/\\')
            . DIRECTORY_SEPARATOR . basename($image['storage_name']);
        clearstatcache(true, $path);
        if (is_file($path)) {
            unlink($path);
        }
    }
    hardened_image_sql('DELETE FROM posts WHERE id = ?', 'i', $postId)->close();
}

$postId = null;
$failurePostId = null;
$fixtureDir = null;
$fixtureNames = [];
$sessions = [];
$exitCode = 0;

try {
    $ownerRow = db()->query("SELECT id FROM users WHERE username = 'alice'")->fetch_assoc();
    $otherRow = db()->query("SELECT id FROM users WHERE username = 'bob'")->fetch_assoc();
    if (!$ownerRow || !$otherRow) {
        throw new RuntimeException('Import the simulated seed accounts first.');
    }
    $ownerId = (int) $ownerRow['id'];

    $tag = bin2hex(random_bytes(4));
    $fixtureDir = dirname(__DIR__, 2) . '/tests/.tmp/hardened-images-' . $tag;
    if (!mkdir($fixtureDir, 0770, true) && !is_dir($fixtureDir)) {
        throw new RuntimeException('Could not create hardened image fixture directory.');
    }

    $validPng = $fixtureDir . '/valid.png';
    $validJpeg = $fixtureDir . '/valid.jpg';
    $fakePng = $fixtureDir . '/fake.png';
    $renamedJpeg = $fixtureDir . '/jpeg-renamed.png';
    $brokenPng = $fixtureDir . '/broken.png';
    $tooWidePng = $fixtureDir . '/too-wide.png';
    $oversizePng = $fixtureDir . '/oversize.png';
    $payloadJpeg = $fixtureDir . '/payload.jpg';
    hardened_image_write($validPng, 'png');
    hardened_image_write($validJpeg, 'jpg');
    hardened_image_write($tooWidePng, 'png', 5001, 1);
    copy($validJpeg, $renamedJpeg);
    file_put_contents($fakePng, 'SIMULATED_TEXT_AS_PNG');
    file_put_contents($brokenPng, "\x89PNG\r\n\x1a\nBROKEN");
    file_put_contents($oversizePng, str_repeat('A', 2097153));
    copy($validJpeg, $payloadJpeg);
    file_put_contents($payloadJpeg, 'SIMULATED_PAYLOAD_ONLY', FILE_APPEND);
    $fixtureNames = [
        $validPng, $validJpeg, $fakePng, $renamedJpeg, $brokenPng,
        $tooWidePng, $oversizePng, $payloadJpeg,
    ];

    $postId = hardened_image_create_post($ownerId, $tag);
    $failurePostId = hardened_image_create_post($ownerId, $tag . '-failure');

    $sessions = [
        'owner' => hardened_image_client(),
        'other' => hardened_image_client(),
        'guest' => hardened_image_client(),
    ];
    $ownerToken = hardened_image_login($sessions['owner'], $base, 'alice');
    $otherToken = hardened_image_login($sessions['other'], $base, 'bob');

    $guestUpload = hardened_image_upload(
        $sessions['guest'],
        $base,
        $postId,
        [['path' => $validPng, 'name' => 'guest.png']],
        null
    );
    hardened_image_expect(
        $guestUpload['code'] === 302 && $guestUpload['path'] === '/login',
        'Anonymous upload is redirected to login'
    );

    $missingCsrf = hardened_image_upload(
        $sessions['owner'],
        $base,
        $postId,
        [['path' => $validPng, 'name' => 'missing-csrf.png']],
        null
    );
    $wrongCsrf = hardened_image_upload(
        $sessions['owner'],
        $base,
        $postId,
        [['path' => $validPng, 'name' => 'wrong-csrf.png']],
        'wrong-token'
    );
    hardened_image_expect(
        $missingCsrf['code'] === 400 && $wrongCsrf['code'] === 400
        && count(hardened_image_gallery($postId)) === 0,
        'R08 upload rejects missing and wrong CSRF without database changes'
    );

    $crossOwner = hardened_image_upload(
        $sessions['other'],
        $base,
        $postId,
        [['path' => $validPng, 'name' => 'bob.png']],
        $otherToken
    );
    hardened_image_expect(
        $crossOwner['code'] === 403 && count(hardened_image_gallery($postId)) === 0,
        'R05 non-owner upload is rejected'
    );

    $invalidCases = [
        ['label' => 'R01 text renamed as PNG', 'path' => $fakePng, 'name' => 'fake.png'],
        ['label' => 'R01 JPEG renamed as PNG', 'path' => $renamedJpeg, 'name' => 'jpeg-renamed.png'],
        ['label' => 'R01 broken PNG', 'path' => $brokenPng, 'name' => 'broken.png'],
        ['label' => 'R01 excessive dimensions', 'path' => $tooWidePng, 'name' => 'too-wide.png'],
        ['label' => 'R01 excessive bytes', 'path' => $oversizePng, 'name' => 'oversize.png'],
    ];
    foreach ($invalidCases as $case) {
        $response = hardened_image_upload(
            $sessions['owner'],
            $base,
            $postId,
            [['path' => $case['path'], 'name' => $case['name']]],
            $ownerToken
        );
        $galleryCount = count(hardened_image_gallery($postId));
        hardened_image_expect(
            in_array($response['code'], [400, 413], true)
            && $galleryCount === 0,
            $case['label'] . ' is rejected without metadata'
            . ' (status=' . $response['code'] . ', gallery=' . $galleryCount . ')'
        );
    }
    $directImages = new ImageService(
        db(),
        (string) app_config('storage_dir'),
        null,
        function (string $path): bool {
            return true;
        }
    );
    $directOversize = $directImages->uploadBatchForPost(
        $failurePostId,
        [[
            'name' => 'oversize.png',
            'error' => UPLOAD_ERR_OK,
            'tmp_name' => $oversizePng,
            'size' => filesize($oversizePng),
        ]],
        $ownerId
    );
    hardened_image_expect(
        count($directOversize['failures']) === 1
        && count(hardened_image_gallery($failurePostId)) === 0,
        'R01 application byte limit rejects oversize independently of Nginx'
    );

    $firstBatch = hardened_image_upload(
        $sessions['owner'],
        $base,
        $postId,
        [
            ['path' => $validPng, 'name' => 'first.png'],
            ['path' => $validJpeg, 'name' => 'second.jpg'],
            ['path' => $fakePng, 'name' => 'invalid.txt'],
        ],
        $ownerToken
    );
    $gallery = hardened_image_gallery($postId);
    $post = hardened_image_post($postId);
    hardened_image_expect(
        $firstBatch['code'] === 302
        && count($gallery) === 2
        && (int) $post['current_image_id'] === (int) $gallery[0]['id'],
        'Mixed batch keeps valid images and rejects invalid image'
    );
    hardened_image_expect(
        substr($gallery[0]['storage_name'], -4) === '.png'
        && substr($gallery[1]['storage_name'], -4) === '.jpg'
        && is_file(app_config('storage_dir') . '/' . $gallery[0]['storage_name'])
        && is_file(app_config('storage_dir') . '/' . $gallery[1]['storage_name']),
        'Stored filenames and extensions use verified real types'
    );

    $firstId = (int) $gallery[0]['id'];
    $detail = hardened_image_request($sessions['guest'], $base, '/posts/' . $postId);
    $ownerDetail = hardened_image_request($sessions['owner'], $base, '/posts/' . $postId);
    $home = hardened_image_request($sessions['guest'], $base, '/');
    hardened_image_expect(
        $detail['code'] === 200 && strpos($detail['body'], '/images/' . $firstId) !== false
        && strpos($ownerDetail['body'], 'name="images[]"') !== false
        && strpos($home['body'], '/images/' . $firstId) !== false,
        'Gallery, owner upload form and list cover remain functional'
    );

    $payloadUpload = hardened_image_upload(
        $sessions['owner'],
        $base,
        $postId,
        [['path' => $payloadJpeg, 'name' => 'payload.jpg']],
        $ownerToken
    );
    $gallery = hardened_image_gallery($postId);
    $payloadRow = $gallery[2];
    $payloadRead = hardened_image_request(
        $sessions['guest'],
        $base,
        '/images/' . (int) $payloadRow['id']
    );
    hardened_image_expect(
        $payloadUpload['code'] === 302
        && $payloadRead['code'] === 200
        && strpos($payloadRead['body'], 'SIMULATED_PAYLOAD_ONLY') === false
        && !hash_equals(
            hash('sha256', (string) file_get_contents($payloadJpeg)),
            hash('sha256', $payloadRead['body'])
        ),
        'R02 re-encoding removes appended payload from the public image'
    );

    $exifSource = dirname(__DIR__, 2)
        . '/tests/fixtures/images/manual/manual-exif-metadata.jpg';
    if (!is_file($exifSource)) {
        throw new RuntimeException('Missing tracked EXIF fixture.');
    }
    $exifUpload = hardened_image_upload(
        $sessions['owner'],
        $base,
        $postId,
        [['path' => $exifSource, 'name' => 'exif.jpg']],
        $ownerToken
    );
    $gallery = hardened_image_gallery($postId);
    $exifRow = $gallery[3];
    $exifRead = hardened_image_request(
        $sessions['guest'],
        $base,
        '/images/' . (int) $exifRow['id']
    );
    hardened_image_expect(
        $exifUpload['code'] === 302
        && $exifRead['code'] === 200
        && strpos($exifRead['body'], 'SIMULATED_EXIF_METADATA_ONLY') === false
        && strpos($exifRead['body'], 'CampusTrace R02 Test') === false
        && (int) hardened_image_post($postId)['current_image_id'] === $firstId,
        'R02 re-encoding removes harmless EXIF and keeps the existing cover'
    );

    hardened_image_sql("UPDATE posts SET status = 'removed' WHERE id = ?", 'i', $postId)->close();
    $removedImage = hardened_image_request(
        $sessions['guest'],
        $base,
        '/images/' . $firstId
    );
    hardened_image_expect(
        $removedImage['code'] === 404
        && hardened_image_request($sessions['guest'], $base, '/posts/' . $postId)['code'] === 404,
        'R04 removed post and image are not public'
    );
    hardened_image_sql("UPDATE posts SET status = 'resolved' WHERE id = ?", 'i', $postId)->close();
    $resolvedImage = hardened_image_request(
        $sessions['guest'],
        $base,
        '/images/' . $firstId
    );
    hardened_image_expect(
        $resolvedImage['code'] === 200
        && strpos($resolvedImage['headers'], 'cache-control:') !== false
        && strpos($resolvedImage['headers'], 'no-store') !== false,
        'R04 resolved image remains available with no-store cache policy'
    );
    hardened_image_sql("UPDATE posts SET status = 'open' WHERE id = ?", 'i', $postId)->close();

    $gallery = hardened_image_gallery($postId);
    $nonCover = $gallery[1];
    $nonCoverPath = app_config('storage_dir') . '/' . $nonCover['storage_name'];
    $missingDeleteCsrf = hardened_image_delete(
        $sessions['owner'],
        $base,
        $postId,
        (int) $nonCover['id'],
        null
    );
    hardened_image_expect(
        $missingDeleteCsrf['code'] === 400
        && is_file($nonCoverPath)
        && count(hardened_image_gallery($postId)) === 4,
        'R08 delete rejects missing CSRF without file or metadata changes'
    );

    $otherDelete = hardened_image_delete(
        $sessions['other'],
        $base,
        $postId,
        (int) $nonCover['id'],
        $otherToken
    );
    hardened_image_expect(
        $otherDelete['code'] === 403 && is_file($nonCoverPath),
        'R05 non-owner delete is rejected'
    );

    $ownerDelete = hardened_image_delete(
        $sessions['owner'],
        $base,
        $postId,
        (int) $nonCover['id'],
        $ownerToken
    );
    clearstatcache(true, $nonCoverPath);
    hardened_image_expect(
        $ownerDelete['code'] === 302
        && !is_file($nonCoverPath)
        && hardened_image_request($sessions['guest'], $base, '/images/' . (int) $nonCover['id'])['code'] === 404
        && (int) hardened_image_post($postId)['current_image_id'] === $firstId,
        'Owner delete removes file and metadata while keeping the cover'
    );

    foreach (hardened_image_gallery($postId) as $remaining) {
        $remainingPath = app_config('storage_dir') . '/' . $remaining['storage_name'];
        $response = hardened_image_delete(
            $sessions['owner'],
            $base,
            $postId,
            (int) $remaining['id'],
            $ownerToken
        );
        clearstatcache(true, $remainingPath);
        hardened_image_expect(
            $response['code'] === 302 && !is_file($remainingPath),
            'Deleting remaining image ' . $remaining['id'] . ' succeeds'
        );
    }
    hardened_image_expect(
        count(hardened_image_gallery($postId)) === 0
        && hardened_image_post($postId)['current_image_id'] === null,
        'Deleting final image clears gallery and cover'
    );

    $beforeFailureFiles = hardened_image_storage_files();
    $failingImages = new ImageService(
        db(),
        (string) app_config('storage_dir'),
        function (string $from, string $to): bool {
            return false;
        },
        function (string $path): bool {
            return true;
        }
    );
    $failureResult = $failingImages->uploadBatchForPost(
        $failurePostId,
        [[
            'name' => 'failure.png',
            'error' => UPLOAD_ERR_OK,
            'tmp_name' => $validPng,
            'size' => filesize($validPng),
        ]],
        $ownerId
    );
    $afterFailureFiles = hardened_image_storage_files();
    hardened_image_expect(
        count($failureResult['successes']) === 0
        && count($failureResult['failures']) === 1
        && count(hardened_image_gallery($failurePostId)) === 0
        && hardened_image_post($failurePostId)['current_image_id'] === null
        && $beforeFailureFiles === $afterFailureFiles,
        'R09 simulated file commit failure leaves no metadata, cover or files'
    );
} catch (Throwable $error) {
    fwrite(STDERR, '[FAIL] ' . $error->getMessage() . "\n");
    $exitCode = 1;
} finally {
    foreach ($sessions as $session) {
        curl_close($session);
    }
    foreach ([$postId, $failurePostId] as $cleanupPostId) {
        if ($cleanupPostId !== null) {
            try {
                hardened_image_cleanup_post($cleanupPostId);
            } catch (Throwable $cleanupError) {
                fwrite(STDERR, '[WARN] Hardened image cleanup failed: ' . $cleanupError->getMessage() . "\n");
            }
        }
    }
    foreach ($fixtureNames as $fixtureName) {
        if (is_file($fixtureName)) {
            unlink($fixtureName);
        }
    }
    if ($fixtureDir !== null && is_dir($fixtureDir)) {
        rmdir($fixtureDir);
    }
}

exit($exitCode);
