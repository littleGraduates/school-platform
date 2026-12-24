<?php
/**
 * notices.php — notices from the school to parents.
 *
 * Everyone signed in can read what parents were told. Admins write, correct
 * and remove notices, and see which families have not opened one yet.
 */
declare(strict_types=1);

require_once __DIR__ . '/includes/auth.php';
require_once __DIR__ . '/includes/functions.php';
require_once __DIR__ . '/includes/parent_notices.php';

$user = require_login();
$isAdmin = ($user['role'] ?? '') === 'admin';
$form = null;
$error = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    require_admin();
    csrf_check();
    $id = (int)($_POST['id'] ?? 0);
    try {
        if (($_POST['op'] ?? '') === 'delete') {
            parent_notice_delete($id);
            flash_set('ok', 'Notice removed. Parents no longer see it.');
            redirect('/notices.php');
        }
        $saved = parent_notice_save($_POST, (int)$user['id'], $id);
        flash_set('ok', $id ? 'Notice changed.' : 'Posted. It is on the parent pages now. Share it on WhatsApp so parents know to look.');
        redirect('/notices.php?id=' . $saved);
    } catch (InvalidArgumentException $e) {
        $error = $e->getMessage();
        $form = array_filter($_POST, 'is_string');
    }
}

$one = isset($_GET['id']) ? parent_notice_get((int)$_GET['id']) : null;
$editing = $isAdmin && (int)($form['id'] ?? 0) > 0 ? (int)$form['id'] : 0;
if ($isAdmin && $one && isset($_GET['edit']) && !$form) {
    $form = $one;
    $editing = (int)$one['id'];
}
$formOpen = $form !== null;
$form = ($form ?? []) + ['title' => '', 'body' => '', 'grade' => ''];
$forWhom = static fn(array $n): string => $n['grade'] ? (string)$n['grade'] : 'Whole school';
$when = static fn(array $n): string => date('D j M Y, g:i a', strtotime((string)$n['created_at']));

$families = $isAdmin ? parent_page_families() : [];
$reach = $isAdmin && $one ? parent_notice_reach($one, $families) : null;
$list = $one ? [] : parent_notices_list();

$pageTitle = 'Notices to parents';
$bodyClass = 'page-notices';
require __DIR__ . '/includes/header.php';
?>
<div class="page-head">
    <div><h1>Notices to parents</h1><p class="muted">Parents read these on their private page for <?= PARENT_NOTICE_DAYS ?> days.</p></div>
    <?php if ($one): ?><a class="btn" href="/notices.php">All notices</a><?php endif; ?>
</div>
<?php if ($error !== ''): ?><div class="flash flash-error" role="alert"><?= e($error) ?></div><?php endif; ?>

<?php if ($isAdmin && ($formOpen || !$one)): ?>
<details class="card calendar-add"<?= $formOpen || !$list ? ' open' : '' ?>>
    <summary><?= $editing ? 'Change this notice' : 'Write a notice' ?></summary>
    <form method="post" action="/notices.php" class="calendar-form">
        <input type="hidden" name="_csrf" value="<?= e(csrf_token()) ?>"><input type="hidden" name="id" value="<?= $editing ?>">
        <div class="field"><label for="n-title">Heading</label><input id="n-title" type="text" name="title" maxlength="120" required value="<?= e((string)$form['title']) ?>" placeholder="Sports day on Saturday"></div>
        <div class="field"><label for="n-grade">For</label><select id="n-grade" name="grade"><option value="">The whole school</option><?php foreach (array_unique(array_merge(grade_names(), array_filter([(string)$form['grade']]))) as $g): ?><option value="<?= e($g) ?>"<?= (string)$form['grade'] === $g ? ' selected' : '' ?>><?= e($g) ?></option><?php endforeach; ?></select></div>
        <div class="field calendar-wide"><label for="n-body">Notice</label><textarea id="n-body" name="body" rows="6" maxlength="3000" required placeholder="What parents need to know, and what they should do."><?= e((string)$form['body']) ?></textarea></div>
        <div class="actions calendar-wide"><button class="btn btn-primary" type="submit"><?= $editing ? 'Save changes' : 'Post to parent pages' ?></button><?php if ($editing): ?><a class="btn btn-ghost" href="/notices.php?id=<?= $editing ?>">Cancel</a><?php endif; ?></div>
    </form>
</details>
<?php endif; ?>

<?php if ($one && !$formOpen): ?>
<section class="card notice-full">
    <h2><?= e($one['title']) ?></h2>
    <p class="muted small"><?= e($forWhom($one)) ?> · <?= e($when($one)) ?><?= $one['author'] ? ' · ' . e($one['author']) : '' ?><?= $one['updated_at'] ? ' · changed ' . e(date('j M, g:i a', strtotime($one['updated_at']))) : '' ?></p>
    <div class="notice-body"><?= parent_notice_html((string)$one['body']) ?></div>
    <?php if ($isAdmin): ?>
    <div class="calendar-actions">
        <a class="btn btn-primary" href="https://wa.me/?text=<?= e(rawurlencode(parent_notice_text($one))) ?>" target="_blank" rel="noopener noreferrer">Share in a WhatsApp group</a>
        <a class="btn" href="/notices.php?id=<?= (int)$one['id'] ?>&amp;edit=1">Change</a>
        <form method="post" action="/notices.php" onsubmit="return confirm('Remove this notice from every parent page?');"><input type="hidden" name="_csrf" value="<?= e(csrf_token()) ?>"><input type="hidden" name="op" value="delete"><input type="hidden" name="id" value="<?= (int)$one['id'] ?>"><button class="btn btn-ghost" type="submit">Remove</button></form>
    </div>
    <?php endif; ?>
</section>
<?php endif; ?>

<?php if ($reach): $total = count($reach['seen']) + count($reach['waiting']);
    $names = static fn(array $f): string => implode(' and ', array_map(static fn(array $c): string => trim($c['first_name'] . ' ' . $c['last_name']), $f['children'])); ?>
<section class="card">
    <h2>Seen by <?= count($reach['seen']) ?> of <?= $total ?> <?= $total === 1 ? 'family' : 'families' ?></h2>
    <?php if ($reach['no_page']): ?><p class="muted"><?= $reach['no_page'] ?> more <?= $reach['no_page'] === 1 ? 'family has' : 'families have' ?> no parent page yet. <a href="/students/parent_links.php">Make parent pages</a></p><?php endif; ?>
    <?php if ($reach['waiting']): ?>
    <h3>Not seen yet</h3>
    <ul class="calendar-list">
        <?php foreach ($reach['waiting'] as $family): $wa = transport_wa_link($family['parent']['phone'] ?? '', parent_notice_text($one, parent_page_url($family['link']['token']))); ?>
        <li><div><strong><?= e($names($family)) ?></strong><span><?= e((string)($family['parent']['name'] ?? 'No parent phone')) ?></span></div><?php if ($wa !== ''): ?><a class="btn" href="<?= e($wa) ?>" target="_blank" rel="noopener noreferrer" aria-label="Send this notice on WhatsApp to the family of <?= e($names($family)) ?>">WhatsApp</a><?php endif; ?></li>
        <?php endforeach; ?>
    </ul>
    <?php elseif ($total): ?><p>Every family with a page has seen it.</p><?php endif; ?>
</section>
<?php endif; ?>

<?php if ($list): ?>
<section class="card">
    <ul class="calendar-list">
        <?php foreach ($list as $n): $r = $isAdmin ? parent_notice_reach($n, $families) : null; ?>
        <li><div><strong><a href="/notices.php?id=<?= (int)$n['id'] ?>"><?= e($n['title']) ?></a></strong><span><?= e($forWhom($n)) ?> · <?= e($when($n)) ?></span></div><?php if ($r): ?><span class="muted small">Seen by <?= count($r['seen']) ?> of <?= count($r['seen']) + count($r['waiting']) ?></span><?php endif; ?></li>
        <?php endforeach; ?>
    </ul>
</section>
<?php elseif (!$one): ?><div class="empty"><p>No notices yet.<?= $isAdmin ? ' Write the first one above.' : '' ?></p></div><?php endif; ?>
<?php require __DIR__ . '/includes/footer.php'; ?>
