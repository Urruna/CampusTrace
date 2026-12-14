<?php

declare(strict_types=1);

$requestPath = parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH);
$currentPath = is_string($requestPath) ? rtrim($requestPath, '/') : '/';
$currentPath = $currentPath === '' ? '/' : $currentPath;
$lostHallActive = $currentPath === '/'
    || preg_match('#^/posts/\d+$#', $currentPath) === 1;
$publishActive = $currentPath === '/posts/new';
$loginActive = in_array($currentPath, ['/login', '/register', '/activate'], true);
$personalPageActive = in_array($currentPath, ['/account', '/account/contact', '/health'], true);
?>
<!doctype html>
<html lang="zh-CN">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title><?= h($title) ?> - 校园失物招领</title>
    <link rel="stylesheet" href="/assets/app.css">
</head>
<body>
<header class="site-header">
    <div class="header-inner">
        <a class="brand" href="/">
            <span class="brand-title">
                <strong>校园失物招领</strong>
                <span class="brand-en">CAMPUS LOST AND FOUND</span>
            </span>
        </a>
        <nav class="site-nav" aria-label="主导航">
            <a href="/posts/new" class="<?= $publishActive ? 'is-active' : '' ?>"
               <?= $publishActive ? 'aria-current="page"' : '' ?>>发布信息</a>
            <a href="/" class="<?= $lostHallActive ? 'is-active' : '' ?>"
               <?= $lostHallActive ? 'aria-current="page"' : '' ?>>失物大厅</a>
            <?php if ($currentUser): ?>
                <a href="/posts/mine" class="<?= $currentPath === '/posts/mine' ? 'is-active' : '' ?>"
                   <?= $currentPath === '/posts/mine' ? 'aria-current="page"' : '' ?>>我的帖子</a>
                <a href="/account"
                   class="personal-link<?= $personalPageActive ? ' is-active' : '' ?>"
                   <?= $personalPageActive ? 'aria-current="page"' : '' ?>>
                    <?= h($currentUser['username']) ?>
                </a>
            <?php else: ?>
                <a href="/login" class="<?= $loginActive ? 'is-active' : '' ?>"
                   <?= $loginActive ? 'aria-current="page"' : '' ?>>登录</a>
            <?php endif; ?>
        </nav>
    </div>
</header>

<main class="page">
    <?php if ($backUrl !== null): ?>
        <nav class="page-back" aria-label="返回导航">
            <a class="back-link" href="<?= h($backUrl) ?>">
                <span aria-hidden="true">&larr;</span>
                <?= h($backLabel) ?>
            </a>
        </nav>
    <?php endif; ?>
    <?php foreach ($flashes as $flash): ?>
        <div class="notice notice-<?= h($flash['type']) ?>"><?= h($flash['message']) ?></div>
    <?php endforeach; ?>
    <?= $content ?>
</main>

<footer class="site-footer">
    <div class="footer-inner">
        校园失物招领课程项目 · 仅使用模拟数据和本地环境
    </div>
</footer>
</body>
</html>

