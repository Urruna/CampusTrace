<?php

declare(strict_types=1);

// R08 手工取证夹具：模拟“图片元数据已写入、但文件移动失败”的故障。
// 只在本地 Baseline 数据库使用；创建一条临时帖子后保留现场，供浏览器截图。
// 用法：
//   php r08-trigger.php <CampusTrace项目根目录> <一张有效PNG>
//   php r08-trigger.php cleanup <CampusTrace项目根目录> <帖子ID>

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

function r08_fail(string $message): void
{
    fwrite(STDERR, 'R08 fixture: ' . $message . PHP_EOL);
    exit(1);
}

function r08_prepare_session(): void
{
    // The CLI php.ini used by the course environment may point at a session
    // directory the web process owns. The CLI fixture does not use a login
    // session, so point it at a private temporary directory before bootstrap.
    $dir = rtrim(sys_get_temp_dir(), '/\\') . DIRECTORY_SEPARATOR . 'campustrace-r08-sessions';
    if (!is_dir($dir)) {
        @mkdir($dir, 0700, true);
    }
    if (is_dir($dir)) {
        session_save_path($dir);
    }
}

$mode = $argv[1] ?? '';
if ($mode === 'cleanup') {
    $appRoot = $argv[2] ?? '';
    $postId = (int) ($argv[3] ?? 0);
    if ($appRoot === '' || $postId <= 0 || !is_file($appRoot . '/app/bootstrap.php')) {
        r08_fail('usage: php r08-trigger.php cleanup <app-root> <post-id>');
    }

    r08_prepare_session();
    require_once $appRoot . '/app/bootstrap.php';
    session_write_close();
    if (app_config('db_name') !== 'campustrace_baseline') {
        r08_fail('refuse to clean a non-baseline database');
    }

    $rows = db()->prepare('SELECT storage_name FROM post_images WHERE post_id = ?');
    $rows->bind_param('i', $postId);
    $rows->execute();
    $result = $rows->get_result();
    $storageDir = rtrim((string) app_config('storage_dir'), '/\\');
    while ($row = $result->fetch_assoc()) {
        $path = $storageDir . DIRECTORY_SEPARATOR . basename((string) $row['storage_name']);
        if (is_file($path)) {
            @unlink($path);
        }
    }
    $rows->close();

    foreach (['DELETE FROM audit_events WHERE target_type = \'post\' AND target_id = ?',
              'DELETE FROM post_images WHERE post_id = ?',
              'DELETE FROM posts WHERE id = ?'] as $sql) {
        $stmt = db()->prepare($sql);
        $stmt->bind_param('i', $postId);
        $stmt->execute();
        $stmt->close();
    }

    echo 'cleanup_post_id=' . $postId . PHP_EOL;
    exit(0);
}

$appRoot = $argv[1] ?? '';
$pngPath = $argv[2] ?? '';
if ($appRoot === '' || $pngPath === '' || !is_file($appRoot . '/app/bootstrap.php') || !is_file($pngPath)) {
    r08_fail('usage: php r08-trigger.php <app-root> <valid-png>');
}

r08_prepare_session();
require_once $appRoot . '/app/bootstrap.php';
require_once CAMPUS_APP . '/services/ImageService.php';
session_write_close();

if (app_config('db_name') !== 'campustrace_baseline') {
    r08_fail('refuse to run outside the campustrace_baseline database');
}

$owner = db()->query("SELECT id FROM users WHERE username = 'alice'")->fetch_assoc();
if (!$owner) {
    r08_fail('seed user alice is missing');
}

$title = 'R08 图片写入失败测试 ' . date('Ymd-His');
$description = '故障注入：文件移动失败后，Baseline 仍保留了图片记录和封面引用。';
$category = 'R08测试';
$location = '实验环境';
$ownerId = (int) $owner['id'];

$postInsert = db()->prepare(
    "INSERT INTO posts (owner_id, post_type, title, description, category, location)
     VALUES (?, 'found', ?, ?, ?, ?)"
);
$postInsert->bind_param('issss', $ownerId, $title, $description, $category, $location);
$postInsert->execute();
$postId = (int) $postInsert->insert_id;
$postInsert->close();

// 注入两个夹具：is_uploaded_file 恒为真，move_uploaded_file 恒为假。
// 这与自动测试 FILE-01 的故障注入方式一致，但保留现场供页面截图。
$service = new ImageService(
    db(),
    (string) app_config('storage_dir'),
    function (string $from, string $to): bool {
        return false;
    },
    function (string $path): bool {
        return true;
    }
);

$result = $service->uploadBatchForPost($postId, [[
    'name' => 'r08-failure.png',
    'error' => UPLOAD_ERR_OK,
    'tmp_name' => $pngPath,
    'size' => filesize($pngPath),
]]);

$post = db()->query('SELECT id, current_image_id, status FROM posts WHERE id = ' . $postId)->fetch_assoc();
$image = db()->query('SELECT id, storage_name, width, height FROM post_images WHERE post_id = ' . $postId . ' ORDER BY id LIMIT 1')->fetch_assoc();
if (!$post || !$image) {
    r08_fail('fixture did not leave a post image row; check the application version');
}

$storagePath = rtrim((string) app_config('storage_dir'), '/\\') . DIRECTORY_SEPARATOR . basename((string) $image['storage_name']);

echo 'R08 fixture created' . PHP_EOL;
echo 'post_id=' . $postId . PHP_EOL;
echo 'post_url=' . rtrim((string) app_config('app_url'), '/') . '/posts/' . $postId . PHP_EOL;
echo 'post_title=' . $title . PHP_EOL;
echo 'current_image_id=' . (string) $post['current_image_id'] . PHP_EOL;
echo 'image_id=' . (int) $image['id'] . PHP_EOL;
echo 'storage_name=' . (string) $image['storage_name'] . PHP_EOL;
echo 'image_file_exists=' . (is_file($storagePath) ? 'YES' : 'NO') . PHP_EOL;
echo 'upload_successes=' . count($result['successes']) . PHP_EOL;
echo 'upload_failures=' . count($result['failures']) . PHP_EOL;
echo 'cleanup_command=php r08-trigger.php cleanup "' . $appRoot . '" ' . $postId . PHP_EOL;
