<?php
/**
 * calendar.php — the school calendar: holidays, events and parent meetings.
 *
 * Everyone signed in can read it. Admins add, change and remove dates here.
 * Staff who can mark attendance also see which children will be away soon,
 * limited to the children they already see on the register.
 */
declare(strict_types=1);

require_once __DIR__ . '/includes/auth.php';
require_once __DIR__ . '/includes/functions.php';
require_once __DIR__ . '/includes/class_attendance.php';

$user = require_login();
$isAdmin = ($user['role'] ?? '') === 'admin';
$today = date('Y-m-d');
$form = null;
$error = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    require_admin();
    csrf_check();
    $id = (int)($_POST['id'] ?? 0);
    try {
        if (($_POST['op'] ?? '') === 'delete') {
            school_calendar_delete($id);
            flash_set('ok', 'Removed from the calendar.');
        } else {
            school_calendar_save($_POST, (int)$user['id'], $id);
            flash_set('ok', $id ? 'Date changed.' : 'Added to the calendar.');
        }
        redirect('/calendar.php');
    } catch (InvalidArgumentException $e) {
        $error = $e->getMessage();
        $form = array_filter($_POST, 'is_string') + ['for_parents' => 0];
    }
}

$editId = (int)($form['id'] ?? $_GET['edit'] ?? 0);
if ($isAdmin && !$form && $editId) {
    $form = school_calendar_get($editId);
    if (!$form) $editId = 0;
}
$formOpen = $form !== null;
$form = ($form ?? []) + ['kind' => 'holiday', 'title' => '', 'starts_on' => '', 'ends_on' => '', 'starts_at' => '', 'grade' => '', 'notes' => '', 'for_parents' => 1];

$showPast = isset($_GET['past']);
$rows = $showPast
    ? array_reverse(school_calendar_between(date('Y-m-d', strtotime('-1 year')), date('Y-m-d', strtotime('-1 day'))))
    : school_calendar_between($today, date('Y-m-d', strtotime('+18 months')));
$months = [];
// A long holiday that has already started belongs to this month.
foreach ($rows as $row) $months[date('F Y', strtotime($showPast ? $row['starts_on'] : max($today, $row['starts_on'])))][] = $row;

$canSeeChildren = ($user['role'] ?? '') !== 'non_teaching' && class_attendance_can_open($user);
$away = [];
if ($canSeeChildren) {
    $mine = null; // Admins and Students users cover every class.
    if (!class_attendance_can_mark_any($user)) {
        $stmt = db()->prepare('SELECT id FROM students WHERE teacher_id = :u AND COALESCE(is_active, 1) = 1');
        $stmt->execute([':u' => (int)$user['id']]);
        $mine = $stmt->fetchAll(PDO::FETCH_COLUMN);
    }
    $away = child_leave_upcoming($mine, $today, date('Y-m-d', strtotime('+30 days')));
}

$pageTitle = 'School calendar';
$bodyClass = 'page-calendar';
require __DIR__ . '/includes/header.php';
?>
<div class="page-head">
    <div><h1>School calendar</h1><p class="muted">Holidays, events and parent meetings. On a holiday the class register fills itself.</p></div>
    <a class="btn" href="/calendar.php<?= $showPast ? '' : '?past=1' ?>"><?= $showPast ? 'Coming up' : 'Past dates' ?></a>
</div>
<?php if ($error !== ''): ?><div class="flash flash-error" role="alert"><?= e($error) ?></div><?php endif; ?>

<?php if ($isAdmin): ?>
<details class="card calendar-add"<?= $formOpen ? ' open' : '' ?>>
    <summary><?= $editId ? 'Change this date' : 'Add a date' ?></summary>
    <form method="post" class="calendar-form">
        <input type="hidden" name="_csrf" value="<?= e(csrf_token()) ?>"><input type="hidden" name="id" value="<?= $editId ?>">
        <div class="field"><label for="cal-kind">What is it?</label><select id="cal-kind" name="kind"><?php foreach (SCHOOL_CALENDAR_KINDS as $key => $label): ?><option value="<?= e($key) ?>"<?= $form['kind'] === $key ? ' selected' : '' ?>><?= e($label) ?></option><?php endforeach; ?></select></div>
        <div class="field"><label for="cal-title">Name</label><input id="cal-title" type="text" name="title" maxlength="120" required value="<?= e((string)$form['title']) ?>" placeholder="Christmas, Sports day"></div>
        <div class="field"><label for="cal-from">First day</label><input id="cal-from" type="date" name="starts_on" required value="<?= e((string)$form['starts_on']) ?>"></div>
        <div class="field"><label for="cal-to">Last day <span class="muted">(if longer than a day)</span></label><input id="cal-to" type="date" name="ends_on" value="<?= e($form['ends_on'] === $form['starts_on'] ? '' : (string)$form['ends_on']) ?>"></div>
        <div class="field"><label for="cal-time">Time <span class="muted">(events and meetings)</span></label><input id="cal-time" type="time" name="starts_at" value="<?= e(substr((string)$form['starts_at'], 0, 5)) ?>"></div>
        <div class="field"><label for="cal-grade">For</label><select id="cal-grade" name="grade"><option value="">The whole school</option><?php foreach (array_unique(array_merge(grade_names(), array_filter([(string)$form['grade']]))) as $g): ?><option value="<?= e($g) ?>"<?= (string)$form['grade'] === $g ? ' selected' : '' ?>><?= e($g) ?></option><?php endforeach; ?></select></div>
        <div class="field calendar-wide"><label for="cal-notes">Note <span class="muted">(optional)</span></label><input id="cal-notes" type="text" name="notes" maxlength="500" value="<?= e((string)$form['notes']) ?>" placeholder="Come in white. Pickup is at 12."></div>
        <label class="checkbox calendar-wide"><input type="checkbox" name="for_parents" value="1"<?= !empty($form['for_parents']) ? ' checked' : '' ?>><span>Show this to parents on their page</span></label>
        <div class="actions calendar-wide"><button class="btn btn-primary" type="submit"><?= $editId ? 'Save changes' : 'Add to calendar' ?></button><?php if ($editId): ?><a class="btn btn-ghost" href="/calendar.php">Cancel</a><?php endif; ?></div>
    </form>
</details>
<?php endif; ?>

<?php if ($canSeeChildren && !$showPast): ?>
<section class="card" id="children-away">
    <h2>Children away</h2>
    <?php if ($away): ?>
    <ul class="calendar-list"><?php foreach ($away as $leave): ?><li><div><strong><a href="/students/view.php?id=<?= (int)$leave['student_id'] ?>"><?= e(trim($leave['first_name'] . ' ' . $leave['last_name'])) ?></a></strong><span><?= e(school_dates_label((string)$leave['starts_on'], (string)$leave['ends_on'])) ?> · <?= e($leave['grade']) ?><?= $leave['reason'] !== '' ? ' · ' . e($leave['reason']) : '' ?></span></div></li><?php endforeach; ?></ul>
    <?php else: ?><p class="muted">No parent has told us about leave in the next 30 days.</p><?php endif; ?>
</section>
<?php endif; ?>

<?php foreach ($months as $month => $entries): ?>
<section class="card">
    <h2><?= e($month) ?></h2>
    <ul class="calendar-list">
        <?php foreach ($entries as $row): ?>
        <li>
            <div><strong><?= e($row['title']) ?></strong><span><?= e(school_calendar_when($row)) ?> · <?= e($row['grade'] ?: 'Whole school') ?><?= $row['for_parents'] ? '' : ' · Staff only' ?></span><?php if ($row['notes'] !== ''): ?><span><?= e($row['notes']) ?></span><?php endif; ?></div>
            <em class="calendar-kind calendar-<?= e($row['kind']) ?>"><?= e(SCHOOL_CALENDAR_KINDS[$row['kind']]) ?></em>
            <?php if ($isAdmin): ?>
            <div class="calendar-actions">
                <a class="btn btn-ghost" href="/calendar.php?edit=<?= (int)$row['id'] ?>" aria-label="Change <?= e($row['title']) ?>">Change</a>
                <form method="post" onsubmit="return confirm('Remove this date from the calendar?');"><input type="hidden" name="_csrf" value="<?= e(csrf_token()) ?>"><input type="hidden" name="op" value="delete"><input type="hidden" name="id" value="<?= (int)$row['id'] ?>"><button class="btn btn-ghost" type="submit" aria-label="Remove <?= e($row['title']) ?>">Remove</button></form>
            </div>
            <?php endif; ?>
        </li>
        <?php endforeach; ?>
    </ul>
</section>
<?php endforeach; ?>
<?php if (!$rows): ?><div class="empty"><p><?= $showPast ? 'No past dates in the last year.' : 'No dates yet.' ?><?= $isAdmin && !$showPast ? ' Add the first holiday above.' : '' ?></p></div><?php endif; ?>
<?php require __DIR__ . '/includes/footer.php'; ?>
