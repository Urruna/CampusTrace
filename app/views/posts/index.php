<?php

declare(strict_types=1);
?>
<section class="hall-hero">
    <div class="hall-hero-visual">
        <img src="/assets/campus-notice.png" alt="校园失物招领">
    </div>
    <div class="hall-notice-card">
        <h1>用户使用须知</h1>
        <ul class="hall-guidelines">
            <li>发布信息时请提供清晰、真实且有助于核对物品归属的线索。</li>
            <li>不要在公开描述中填写手机号、身份证号、学号或其他敏感信息。</li>
            <li>申请认领前请确认物品特征；联系方式仅在获得授权后开放。</li>
            <li>请尊重其他用户，发现不当内容时使用举报功能交由管理员复核。</li>
        </ul>
    </div>
</section>

<form class="panel filter-bar" method="get" action="/">
    <label class="form-field grow">
        <span>关键词</span>
        <input type="search" name="q" value="<?= h($filters['q']) ?>" placeholder="标题、描述或地点">
    </label>
    <label class="form-field">
        <span>类型</span>
        <select name="type">
            <option value="">全部</option>
            <option value="lost" <?= $filters['type'] === 'lost' ? 'selected' : '' ?>>寻物</option>
            <option value="found" <?= $filters['type'] === 'found' ? 'selected' : '' ?>>招领</option>
        </select>
    </label>
    <label class="form-field">
        <span>状态</span>
        <select name="status">
            <option value="">全部</option>
            <option value="open" <?= $filters['status'] === 'open' ? 'selected' : '' ?>>未解决</option>
            <option value="resolved" <?= $filters['status'] === 'resolved' ? 'selected' : '' ?>>已解决</option>
        </select>
    </label>
    <button class="button button-secondary" type="submit">筛选</button>
</form>

<?php if (!$posts): ?>
    <div class="panel empty-state">
        <h2>没有符合条件的记录</h2>
        <p>可以修改关键词或筛选条件后再试。</p>
    </div>
<?php else: ?>
    <div class="post-grid">
        <?php foreach ($posts as $post): ?>
            <?php $isResolved = $post['status'] === 'resolved'; ?>
            <article class="post-card panel<?= $isResolved ? ' post-card-resolved' : '' ?>">
                <?php if ($isResolved): ?>
                    <span class="resolved-stamp" aria-label="该帖子已解决">已解决</span>
                <?php endif; ?>

                <div class="post-card-primary">
                    <span class="post-owner"><?= h($post['username']) ?></span>
                    <span class="post-type-tag post-type-<?= h($post['post_type']) ?>">
                        <?= h(post_type_label($post['post_type'])) ?>
                    </span>
                    <span class="post-category"><?= h($post['category']) ?></span>
                </div>

                <div class="post-card-secondary">
                    <span class="post-meta-item">
                        <svg class="meta-icon" viewBox="0 0 24 24" aria-hidden="true">
                            <path d="M12 21s7-6.1 7-12a7 7 0 1 0-14 0c0 5.9 7 12 7 12Z"/>
                            <circle cx="12" cy="9" r="2.5"/>
                        </svg>
                        <?= h($post['location']) ?>
                    </span>
                    <time class="post-meta-item" datetime="<?= h($post['created_at']) ?>">
                        <svg class="meta-icon" viewBox="0 0 24 24" aria-hidden="true">
                            <circle cx="12" cy="12" r="8.5"/>
                            <path d="M12 7v5l3.5 2"/>
                        </svg>
                        <?= h(date('Y-m-d H:i', strtotime((string) $post['created_at']))) ?>
                    </time>
                </div>

                <?php if (!empty($post['image_id'])): ?>
                    <a class="post-card-image" href="/posts/<?= (int) $post['id'] ?>">
                        <img
                            src="/images/<?= (int) $post['image_id'] ?>"
                            alt="<?= h($post['title'] . '的封面图片') ?>"
                            loading="lazy">
                    </a>
                <?php endif; ?>
                <h2><a href="/posts/<?= (int) $post['id'] ?>"><?= h($post['title']) ?></a></h2>
                <p class="post-summary"><?= h($post['description']) ?></p>
            </article>
        <?php endforeach; ?>
    </div>
<?php endif; ?>

