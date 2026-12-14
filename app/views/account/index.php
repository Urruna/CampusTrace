<?php

declare(strict_types=1);

$contactText = trim((string) ($user['contact_text'] ?? ''));
?>
<section class="account-page">
    <header class="account-heading">
        <p class="eyebrow">Personal page</p>
        <h1><?= h($user['username']) ?> 的个人主页</h1>
        <p>集中查看联系方式，或继续管理账号和运行环境。</p>
    </header>

    <div class="account-rows">
        <section class="panel account-contact-card">
            <p class="account-card-label">联系方式</p>
            <?php if ($contactText !== ''): ?>
                <p class="account-contact-value"><?= h($contactText) ?></p>
            <?php else: ?>
                <p class="account-contact-empty">尚未设置模拟联系方式</p>
            <?php endif; ?>
            <a class="button button-primary" href="/account/contact">修改联系方式</a>
        </section>

        <a class="panel account-action-row" href="/health">
            <span>
                <span class="account-card-label">系统</span>
                <strong>环境检查</strong>
            </span>
            <span aria-hidden="true">&rarr;</span>
        </a>

        <?php if ($user['role'] === 'admin'): ?>
            <a class="panel account-action-row" href="/admin/invites">
                <span>
                    <span class="account-card-label">账号管理</span>
                    <strong>邀请码管理</strong>
                </span>
                <span aria-hidden="true">&rarr;</span>
            </a>
            <a class="panel account-action-row" href="/admin/reports">
                <span>
                    <span class="account-card-label">管理</span>
                    <strong>举报审核</strong>
                </span>
                <span aria-hidden="true">&rarr;</span>
            </a>
        <?php endif; ?>

        <div class="panel account-logout-row">
            <span>
                <span class="account-card-label">账号</span>
                <strong>退出登录</strong>
            </span>
            <form method="post" action="/logout">
                <?= csrf_field() ?>
                <button type="submit" class="button button-danger account-logout">退出登录</button>
            </form>
        </div>
    </div>
</section>
