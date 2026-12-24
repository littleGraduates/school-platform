<?php
/** parents.php: write a post, what is coming up, and recent messages. */
declare(strict_types=1);

$showPast = isset($_GET['past']);
$editing = $isAdmin ? (int)($form['id'] ?? 0) : 0;
$f = ($form ?? []) + ['kind' => 'message', 'title' => '', 'notes' => '', 'starts_on' => '', 'ends_on' => '', 'starts_at' => '', 'grade' => '', 'staff_only' => ''];
$yesterday = date('Y-m-d', strtotime('-1 day'));
$dates = $showPast
    ? array_values(array_filter(array_reverse(school_calendar_between(date('Y-m-d', strtotime('-1 year')), $yesterday)), static fn(array $p): bool => $p['ends_on'] < $today))
    : school_calendar_between($today, date('Y-m-d', strtotime('+18 months')));
$messages = array_values(array_filter(school_posts_messages($showPast ? 200 : 8), static fn(array $p): bool => !$p['starts_on'] || $p['ends_on'] >= $today));
$families = $isAdmin ? parent_page_families() : [];

$away = [];
if (!$showPast && ($user['role'] ?? '') !== 'non_teaching' && class_attendance_can_open($user)) {
    $mine = null; // Admins and Students users cover every class.
    if (!class_attendance_can_mark_any($user)) {
        $stmt = db()->prepare('SELECT id FROM students WHERE teacher_id = :u AND COALESCE(is_active, 1) = 1');
        $stmt->execute([':u' => $uid]);
        $mine = $stmt->fetchAll(PDO::FETCH_COLUMN);
    }
    $away = child_leave_upcoming($mine, $today, date('Y-m-d', strtotime('+30 days')));
}
?>
<?php if ($isAdmin && !$showPast): ?>
<section class="card">
    <h2><?= $editing ? 'Change this post' : 'Tell parents something' ?></h2>
    <form method="post" action="/parents.php" class="calendar-form post-form">
        <input type="hidden" name="_csrf" value="<?= e(csrf_token()) ?>"><input type="hidden" name="op" value="post"><input type="hidden" name="id" value="<?= $editing ?>">
        <fieldset class="calendar-wide post-kinds"><legend class="sr-only">What is it?</legend><?php foreach (SCHOOL_POST_KINDS as $key => $label): ?><label><input type="radio" name="kind" value="<?= e($key) ?>"<?= $f['kind'] === $key ? ' checked' : '' ?>><span><?= e($label) ?></span></label><?php endforeach; ?></fieldset>
        <div class="field calendar-wide"><label for="p-title">Heading</label><input id="p-title" type="text" name="title" maxlength="120" required value="<?= e((string)$f['title']) ?>"></div>
        <div class="field" data-dated><label for="p-from">First day</label><input id="p-from" type="date" name="starts_on" value="<?= e((string)$f['starts_on']) ?>"></div>
        <div class="field" data-dated><label for="p-to">Last day <span class="muted">(if longer than a day)</span></label><input id="p-to" type="date" name="ends_on" value="<?= e($f['ends_on'] === $f['starts_on'] ? '' : (string)$f['ends_on']) ?>"></div>
        <div class="field calendar-wide"><label for="p-notes">Message <span class="muted" data-dated>(leave empty to only add the date)</span></label><textarea id="p-notes" name="notes" rows="4" maxlength="3000"><?= e((string)$f['notes']) ?></textarea></div>
        <div class="field"><label for="p-grade">For</label><select id="p-grade" name="grade"><option value="">The whole school</option><?php foreach (array_unique(array_merge(grade_names(), array_filter([(string)$f['grade']]))) as $g): ?><option value="<?= e($g) ?>"<?= (string)$f['grade'] === $g ? ' selected' : '' ?>><?= e($g) ?></option><?php endforeach; ?></select></div>
        <div class="field" data-timed><label for="p-time">Time <span class="muted">(optional)</span></label><input id="p-time" type="time" name="starts_at" value="<?= e(substr((string)$f['starts_at'], 0, 5)) ?>"></div>
        <label class="checkbox calendar-wide" data-dated><input type="checkbox" name="staff_only" value="1"<?= $f['staff_only'] ? ' checked' : '' ?>><span>Only staff see this</span></label>
        <div class="actions calendar-wide"><button class="btn btn-primary" type="submit"><?= $editing ? 'Save changes' : 'Post' ?></button><?php if ($editing): ?><a class="btn btn-ghost" href="/parents.php">Cancel</a><?php endif; ?></div>
    </form>
</section>
<script src="/assets/js/parents.js?v=<?= (int)@filemtime(__DIR__ . '/../../assets/js/parents.js') ?>" defer></script>
<?php endif; ?>

<?php if ($away): ?>
<section class="card" id="children-away">
    <h2>Children away</h2>
    <ul class="calendar-list"><?php foreach ($away as $leave): ?><li><div><strong><a href="/students/view.php?id=<?= (int)$leave['student_id'] ?>"><?= e(trim($leave['first_name'] . ' ' . $leave['last_name'])) ?></a></strong><span><?= e(school_dates_label((string)$leave['starts_on'], (string)$leave['ends_on'])) ?> · <?= e($leave['grade']) ?><?= $leave['reason'] !== '' ? ' · ' . e($leave['reason']) : '' ?></span></div></li><?php endforeach; ?></ul>
</section>
<?php endif; ?>

<section class="card">
    <h2><?= $showPast ? 'Past dates' : 'Coming up' ?></h2>
    <?php if ($dates): ?>
    <ul class="calendar-list">
        <?php foreach ($dates as $p): ?><li><div><strong><a href="/parents.php?id=<?= (int)$p['id'] ?>"><?= e($p['title']) ?></a></strong><span><?= e(school_calendar_when($p)) ?> · <?= e($postFor($p)) ?></span></div><em class="calendar-kind calendar-<?= e($p['kind']) ?>"><?= e(SCHOOL_POST_KINDS[$p['kind']]) ?></em></li><?php endforeach; ?>
    </ul>
    <?php else: ?><p class="muted">No dates<?= $showPast ? ' in the last year' : ' yet' ?>.<?= $isAdmin && !$showPast ? ' Add your holidays above. The class register then fills itself on those days.' : '' ?></p><?php endif; ?>
</section>

<?php if ($messages): ?>
<section class="card">
    <h2>Messages</h2>
    <ul class="calendar-list">
        <?php foreach ($messages as $p): $r = $isAdmin && $p['for_parents'] ? school_post_reach($p, $families) : null; ?>
        <li><div><strong><a href="/parents.php?id=<?= (int)$p['id'] ?>"><?= e($p['title']) ?></a></strong><span><?= e(date('D j M', strtotime($p['created_at']))) ?> · <?= e($postFor($p)) ?></span></div><?php if ($r): ?><span class="muted small">Seen by <?= count($r['seen']) ?> of <?= count($r['seen']) + count($r['waiting']) ?></span><?php endif; ?></li>
        <?php endforeach; ?>
    </ul>
</section>
<?php endif; ?>
<p><a href="/parents.php<?= $showPast ? '' : '?past=1' ?>"><?= $showPast ? 'Back to what is coming up' : 'Older posts' ?></a></p>
