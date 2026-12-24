<?php
/** parents.php?id=N: one post, and for admins which families have not seen it. */
declare(strict_types=1);

$isMessage = $post['for_parents'] && $post['notes'] !== '';
$over = $post['ends_on'] && $post['ends_on'] < $today;
$reach = $isAdmin && $isMessage ? school_post_reach($post, parent_page_families()) : null;
?>
<section class="card notice-full">
    <h2><?= e($post['title']) ?></h2>
    <?php if ($post['starts_on']): ?><p><strong><?= e(school_calendar_when($post)) ?></strong> <em class="calendar-kind calendar-<?= e($post['kind']) ?>"><?= e(SCHOOL_POST_KINDS[$post['kind']]) ?></em></p><?php endif; ?>
    <?php if ($post['notes'] !== ''): ?><div class="notice-body"><?= school_post_html((string)$post['notes']) ?></div><?php endif; ?>
    <p class="muted small"><?= e($postFor($post)) ?> · posted <?= e(date('j M Y, g:i a', strtotime($post['created_at']))) ?><?= $post['author'] ? ' by ' . e($post['author']) : '' ?><?= $post['updated_at'] ? ' · changed ' . e(date('j M, g:i a', strtotime($post['updated_at']))) : '' ?></p>
    <?php if ($isAdmin): ?>
    <div class="calendar-actions">
        <?php if ($post['for_parents'] && !$over): ?><a class="btn btn-primary" href="https://wa.me/?text=<?= e(rawurlencode(school_post_text($post))) ?>" target="_blank" rel="noopener noreferrer">Share in a WhatsApp group</a><?php endif; ?>
        <a class="btn" href="/parents.php?id=<?= (int)$post['id'] ?>&amp;edit=1">Change</a>
        <form method="post" action="/parents.php" onsubmit="return confirm('Remove this post? It also leaves the parent pages.');"><input type="hidden" name="_csrf" value="<?= e(csrf_token()) ?>"><input type="hidden" name="op" value="delete"><input type="hidden" name="id" value="<?= (int)$post['id'] ?>"><button class="btn btn-ghost" type="submit">Remove</button></form>
    </div>
    <?php endif; ?>
</section>
<?php if ($reach): $total = count($reach['seen']) + count($reach['waiting']); ?>
<details class="card calendar-add">
    <summary>Seen by <?= count($reach['seen']) ?> of <?= $total ?> <?= $total === 1 ? 'family' : 'families' ?></summary>
    <?php if (!$reach['waiting']): ?><p class="muted"><?= $total ? 'Every family has seen it.' : 'No family has a page for this yet.' ?></p><?php else: ?>
    <p class="muted">These families have not seen it yet.</p>
    <ul class="calendar-list">
        <?php foreach ($reach['waiting'] as $family): $wa = $over ? '' : transport_wa_link($family['parent']['phone'] ?? '', school_post_text($post, parent_page_url($family['link']['token']))); ?>
        <li><div><strong><?= e($familyNames($family)) ?></strong><span><?= e((string)($family['parent']['name'] ?? 'No parent phone')) ?></span></div><?php if ($wa !== ''): ?><a class="btn" href="<?= e($wa) ?>" target="_blank" rel="noopener noreferrer" data-sent="<?= (int)$family['link']['id'] ?>" aria-label="Send this on WhatsApp to the family of <?= e($familyNames($family)) ?>">WhatsApp</a><?php endif; ?></li>
        <?php endforeach; ?>
    </ul>
    <?php endif; ?>
</details>
<script src="/assets/js/parents.js?v=<?= (int)@filemtime(__DIR__ . '/../../assets/js/parents.js') ?>" data-csrf="<?= e(csrf_token()) ?>" defer></script>
<?php endif; ?>
