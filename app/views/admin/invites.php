<?php

declare(strict_types=1);
?>
<section class="panel admin-invites-panel">
    <p class="eyebrow">Invitation management</p>
    <h1>邀请码管理</h1>
    <p class="hint">邀请码绑定指定未激活用户；明文只在生成后显示一次，数据库仅保存 SHA-256 哈希。</p>

    <?php if (!empty($error)): ?>
        <div class="notice notice-error"><?= h($error) ?></div>
    <?php endif; ?>

    <?php if ($createdInvite): ?>
        <div class="invite-created-box" aria-label="新生成的邀请码">
            <p>新邀请码：绑定用户 <?= h($createdInvite['target_username']) ?></p>
            <code class="invite-code-value"><?= h($createdInvite['code']) ?></code>
            <small>有效期至：<?= h($createdInvite['expires_at']) ?></small>
        </div>
    <?php endif; ?>

    <?php if (!$pendingUsers): ?>
        <div class="empty-state">
            <p>当前没有等待激活的用户。</p>
        </div>
    <?php else: ?>
        <form class="invite-create-form" method="post" action="/admin/invites">
            <?= csrf_field() ?>
            <label class="form-field grow">
                <span>待激活用户</span>
                <select name="user_id" required>
                    <?php foreach ($pendingUsers as $pendingUser): ?>
                        <option value="<?= (int) $pendingUser['id'] ?>">
                            <?= h($pendingUser['username']) ?>
                            <?= $pendingUser['active_expires_at'] !== null
                                ? '（已有有效邀请码，重新生成会撤销旧码）'
                                : '' ?>
                        </option>
                    <?php endforeach; ?>
                </select>
            </label>
            <label class="form-field">
                <span>有效期</span>
                <select name="valid_days" required>
                    <option value="1">1 天</option>
                    <option value="7" selected>7 天</option>
                    <option value="30">30 天</option>
                </select>
            </label>
            <button type="submit" class="button button-primary">生成邀请码</button>
        </form>
    <?php endif; ?>

    <h2>最近邀请码</h2>
    <?php if (!$invites): ?>
        <div class="empty-state">
            <p>暂无邀请码记录。</p>
        </div>
    <?php else: ?>
        <div class="table-wrap">
            <table>
                <thead>
                <tr>
                    <th>编号</th>
                    <th>绑定用户</th>
                    <th>状态</th>
                    <th>签发管理员</th>
                    <th>创建时间</th>
                    <th>过期时间</th>
                    <th>使用者</th>
                    <th>操作</th>
                </tr>
                </thead>
                <tbody>
                <?php foreach ($invites as $invite): ?>
                    <?php
                    $isUsed = $invite['used_at'] !== null;
                    $isRevoked = $invite['revoked_at'] !== null;
                    $isExpired = strtotime((string) $invite['expires_at']) <= time();
                    if ($isUsed) {
                        $status = '已使用';
                        $statusClass = 'resolved';
                    } elseif ($isRevoked) {
                        $status = '已撤销';
                        $statusClass = 'removed';
                    } elseif ($isExpired) {
                        $status = '已过期';
                        $statusClass = 'dismissed';
                    } else {
                        $status = '有效';
                        $statusClass = 'pending';
                    }
                    $isActive = !$isUsed && !$isRevoked && !$isExpired;
                    ?>
                    <tr>
                        <td>#<?= (int) $invite['id'] ?></td>
                        <td>
                            <?= $invite['issued_for_username'] !== null
                                ? h($invite['issued_for_username'])
                                : '通用' ?>
                        </td>
                        <td>
                            <span class="badge report-status-<?= h($statusClass) ?>">
                                <?= h($status) ?>
                            </span>
                            <?php if ($isRevoked && $invite['revoked_by_username'] !== null): ?>
                                <small><?= h($invite['revoked_by_username']) ?></small>
                            <?php endif; ?>
                        </td>
                        <td>
                            <?= $invite['created_by_username'] !== null
                                ? h($invite['created_by_username'])
                                : '—' ?>
                        </td>
                        <td><?= h($invite['created_at']) ?></td>
                        <td><?= h($invite['expires_at']) ?></td>
                        <td>
                            <?= $invite['used_by_username'] !== null
                                ? h($invite['used_by_username'])
                                : '—' ?>
                        </td>
                        <td>
                            <?php if ($isActive): ?>
                                <form method="post"
                                      action="/admin/invites/<?= (int) $invite['id'] ?>/revoke">
                                    <?= csrf_field() ?>
                                    <button type="submit"
                                            class="button button-danger button-small">
                                        撤销
                                    </button>
                                </form>
                            <?php else: ?>
                                <span class="hint">—</span>
                            <?php endif; ?>
                        </td>
                    </tr>
                <?php endforeach; ?>
                </tbody>
            </table>
        </div>
    <?php endif; ?>
</section>
