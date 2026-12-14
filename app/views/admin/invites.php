<?php

declare(strict_types=1);
?>
<section class="panel admin-invites-panel">
    <p class="eyebrow">Invitation management</p>
    <h1>邀请码管理</h1>
    <p class="hint">邀请码明文只在生成后显示一次，数据库仅保存 SHA-256 哈希。</p>

    <?php if (!empty($error)): ?>
        <div class="notice notice-error"><?= h($error) ?></div>
    <?php endif; ?>

    <?php if ($createdInvite): ?>
        <div class="invite-created-box" aria-label="新生成的邀请码">
            <p>新邀请码</p>
            <code class="invite-code-value"><?= h($createdInvite['code']) ?></code>
            <small>有效期至：<?= h($createdInvite['expires_at']) ?></small>
        </div>
    <?php endif; ?>

    <form class="invite-create-form" method="post" action="/admin/invites">
        <?= csrf_field() ?>
        <label class="form-field grow">
            <span>有效期</span>
            <select name="valid_days" required>
                <option value="1">1 天</option>
                <option value="7" selected>7 天</option>
                <option value="30">30 天</option>
            </select>
        </label>
        <button type="submit" class="button button-primary">生成邀请码</button>
    </form>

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
                    <th>状态</th>
                    <th>创建时间</th>
                    <th>过期时间</th>
                    <th>使用者</th>
                </tr>
                </thead>
                <tbody>
                <?php foreach ($invites as $invite): ?>
                    <?php
                    $isUsed = $invite['used_at'] !== null;
                    $isExpired = strtotime((string) $invite['expires_at']) <= time();
                    $status = $isUsed ? '已使用' : ($isExpired ? '已过期' : '有效');
                    $statusClass = $isUsed ? 'resolved' : ($isExpired ? 'dismissed' : 'pending');
                    ?>
                    <tr>
                        <td>#<?= (int) $invite['id'] ?></td>
                        <td>
                            <span class="badge report-status-<?= h($statusClass) ?>">
                                <?= h($status) ?>
                            </span>
                        </td>
                        <td><?= h($invite['created_at']) ?></td>
                        <td><?= h($invite['expires_at']) ?></td>
                        <td>
                            <?= $invite['used_by_username'] !== null
                                ? h($invite['used_by_username'])
                                : '—' ?>
                        </td>
                    </tr>
                <?php endforeach; ?>
                </tbody>
            </table>
        </div>
    <?php endif; ?>
</section>
