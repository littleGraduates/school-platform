<?php
/**
 * students/attendance.php — daily attendance marker.
 *
 *   GET ?date=YYYY-MM-DD&grade=XYZ  → grid of active students for that grade
 *                                     pre-filled with today's marks (if any).
 *   POST                            → bulk upsert per-student status + notes.
 *
 * Default: today's date and a teacher's own class. An explicit grade or All
 * scope still lets admins/Students-module users cover another class.
 */
declare(strict_types=1);

require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/functions.php';
require_once __DIR__ . '/../includes/child_care.php';
require_once __DIR__ . '/../includes/child_leave.php';

$user = require_login();
if ($user['role'] !== 'admin' && !user_has_module($user, 'students') && !user_has_module($user, 'montessori')) {
    http_response_code(403);
    echo 'Forbidden — no access to attendance.';
    exit;
}

$VALID_GRADES   = grade_names();
$VALID_STATUSES = ['present', 'absent', 'late', 'excused', 'holiday'];

// ---------- POST: save day's marks ---------------------------------------
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_check();
    $date  = $_POST['date']  ?? date('Y-m-d');
    $grade = $_POST['grade'] ?? '';

    $rows = $_POST['mark'] ?? [];
    if (!is_array($rows)) $rows = [];

    $pdo = db();
    // Apply the same class restriction to writes as the grid below. Validate
    // the whole batch before saving so a mixed-class request saves nothing.
    $canMarkAll = $user['role'] === 'admin' || user_has_module($user, 'students');
    $allowed = $pdo->prepare('SELECT id FROM students WHERE id = :sid AND COALESCE(is_active, 1) = 1'
        . ($canMarkAll ? '' : ' AND teacher_id = :uid'));
    foreach ($rows as $sid => $row) {
        $params = [':sid' => (int)$sid];
        if (!$canMarkAll) $params[':uid'] = (int)$user['id'];
        $allowed->execute($params);
        if (!is_array($row) || !$allowed->fetchColumn()) {
            http_response_code(403);
            exit('Forbidden — attendance can only be marked for children in your class.');
        }
    }
    $pdo->beginTransaction();
    try {
        $ins = $pdo->prepare("
            INSERT INTO attendance (student_id, attendance_date, status, notes, marked_by_user_id)
            VALUES (:sid, :d, :s, :n, :u)
            ON DUPLICATE KEY UPDATE
                status            = VALUES(status),
                notes             = VALUES(notes),
                marked_by_user_id = VALUES(marked_by_user_id)
        ");
        $unmarked = 0;
        foreach ($rows as $sid => $r) {
            $sid = (int)$sid;
            if ($sid <= 0) continue;
            $status = $r['status'] ?? '';
            // Nobody said where this child is, so nothing is recorded.
            if ($status === '') { $unmarked++; continue; }
            if (!in_array($status, $VALID_STATUSES, true)) continue;
            $notes  = trim($r['notes'] ?? '');
            if ($notes === '') $notes = null;
            $ins->execute([
                ':sid' => $sid, ':d' => $date, ':s' => $status,
                ':n'   => $notes, ':u' => $user['id'],
            ]);
        }
        $pdo->commit();
        flash_set('ok', 'Attendance saved for ' . htmlspecialchars($date) . '.');
        if ($unmarked) flash_set('error', $unmarked . ' ' . ($unmarked === 1 ? 'child is' : 'children are') . ' still to mark.');
    } catch (Throwable $e) {
        $pdo->rollBack();
        flash_set('error', 'Save failed: ' . $e->getMessage());
    }
    $qs = http_build_query(array_filter(['date' => $date, 'grade' => $grade]));
    // Pages that embed this form (e.g. /today.php) pass return_to so the
    // teacher lands back where they were. Same-site paths only.
    $returnTo = (string)($_POST['return_to'] ?? '');
    if ($returnTo !== '' && $returnTo[0] === '/' && !str_starts_with($returnTo, '//')) {
        redirect($returnTo);
    }
    redirect('/students/attendance.php' . ($qs ? '?' . $qs : ''));
}

// ---------- GET: render grid ---------------------------------------------
$today = (new DateTime('today'))->format('Y-m-d');
$date  = $_GET['date'] ?? $today;
if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $date)) $date = $today;

$grade = $_GET['grade'] ?? '';
if (!in_array($grade, $VALID_GRADES, true)) $grade = '';

// The default is a view choice, never a new permission. Explicit covering
// links (?grade=...) retain the existing Students/admin scope. Restricted
// teachers stay within their own class even if they request scope=all.
$canSeeAll = $user['role'] === 'admin' || user_has_module($user, 'students');
$requestedScope = (string)($_GET['scope'] ?? '');
$ownClass = !$canSeeAll || $requestedScope === 'own'
    || ($user['role'] === 'teacher' && $requestedScope !== 'all' && !array_key_exists('grade', $_GET));
$scope = $ownClass ? 'own' : 'all';
$where  = ['COALESCE(s.is_active, 1) = 1'];
$params = [];
if ($grade !== '') {
    $where[] = 's.grade = :grade';
    $params[':grade'] = $grade;
}
if ($ownClass) {
    $where[] = 's.teacher_id = :uid';
    $params[':uid'] = $user['id'];
}

$stmt = db()->prepare("
    SELECT s.id, s.first_name, s.last_name, s.grade,
           u.name AS teacher_name,
           a.status, a.notes,
           a.marked_by_user_id, a.marked_at
    FROM students s
    LEFT JOIN users u      ON u.id = s.teacher_id
    LEFT JOIN attendance a ON a.student_id = s.id AND a.attendance_date = :d
    WHERE " . implode(' AND ', $where) . "
    ORDER BY " . grade_sql_order('s.grade') . ", s.first_name, s.last_name
");
$params[':d'] = $date;
$stmt->execute($params);
$students = attendance_with_defaults($stmt->fetchAll(), $date);
$careNotes = child_care_notes(array_column($students, 'id'));
$allergies = array_filter($students, static fn(array $child): bool => ($careNotes[(int)$child['id']]['allergies'] ?? '') !== '');
$holidayNames = array_values(array_unique(array_filter(array_column($students, 'holiday'), 'is_string')));
$awayChildren = array_filter($students, static fn(array $child): bool => $child['leave_reason'] !== null && $child['holiday'] === null);
// Offered, but not saved until the teacher presses Save.
$offeredCount = count(array_filter($students, static fn(array $child): bool => !$child['status'] && $child['default_status'] !== 'present'));

// Quick day-summary counts.
$counts = ['present' => 0, 'absent' => 0, 'late' => 0, 'excused' => 0, 'holiday' => 0, 'unmarked' => 0];
foreach ($students as $row) {
    $s = $row['status'] ?: ($row['default_status'] !== 'present' ? $row['default_status'] : null);
    if ($s && isset($counts[$s])) $counts[$s]++;
    else                          $counts['unmarked']++;
}

// Previous / next day links.
$d  = new DateTime($date);
$prevDate = (clone $d)->modify('-1 day')->format('Y-m-d');
$nextDate = (clone $d)->modify('+1 day')->format('Y-m-d');
$niceDate = $d->format('l, j M Y');
$scopeTitle = $ownClass ? 'My class' : ($grade !== '' ? $grade : 'All classes');
$attendanceUrl = static fn(string $day): string => '/students/attendance.php?' . http_build_query(['date' => $day, 'scope' => $scope, 'grade' => $grade]);
$noteCount = count(array_filter($students, static fn(array $child): bool => trim((string)($child['notes'] ?? '')) !== ''));

$pageTitle = 'Attendance — ' . $niceDate;
$bodyClass = 'page-attendance';
require __DIR__ . '/../includes/header.php';
?>

<div class="attendance-workspace">
    <div class="classroom-page-heading">
        <a class="classroom-back" href="/today.php" aria-label="Back to Today">‹</a>
        <div><h1><?= e($scopeTitle) ?></h1><p><?= e($d->format('l, j M')) ?> · <span class="attendance-tap-hint">Class attendance</span></p></div>
        <a class="btn attendance-filter-link" href="#attendance-filters" data-att-filter-open><?= $canSeeAll ? 'Covering?' : 'Date / grade' ?></a>
    </div>

    <details class="attendance-filters" id="attendance-filters">
        <summary>Class and date <span><?= e($date) ?> · <?= count($students) ?> children</span></summary>
        <form method="get" class="attendance-filter-form">
            <div class="field"><label for="date">Date</label><input id="date" type="date" name="date" value="<?= e($date) ?>" max="<?= e($today) ?>"></div>
            <?php if ($canSeeAll): ?><div class="field"><label for="attendance-scope">Children</label><select name="scope" id="attendance-scope"><option value="own"<?= $ownClass ? ' selected' : '' ?>>My assigned class</option><option value="all"<?= !$ownClass ? ' selected' : '' ?>>All permitted classes</option></select></div><?php else: ?><input type="hidden" name="scope" value="own"><?php endif; ?>
            <div class="field"><label for="grade">Grade</label><select id="grade" name="grade"><option value="">All grades</option><?php foreach ($VALID_GRADES as $g): ?><option value="<?= e($g) ?>"<?= $grade === $g ? ' selected' : '' ?>><?= e($g) ?></option><?php endforeach; ?></select></div>
            <button class="btn" type="submit">Show class</button>
            <div class="attendance-date-links"><a class="btn btn-ghost" href="<?= e($attendanceUrl($prevDate)) ?>">‹ Previous day</a><a class="btn btn-ghost" href="<?= e($attendanceUrl($today)) ?>">Today</a><a class="btn btn-ghost" href="<?= e($attendanceUrl($nextDate)) ?>">Next day ›</a></div>
        </form>
    </details>

    <?php if (!$students): ?>
    <div class="classroom-empty"><img class="school-spot" src="/assets/img/school-day.svg" alt=""><h2>No children in this view</h2><p><?= $ownClass ? 'No active students match your assigned class and grade.' : 'No active students match this class and grade.' ?></p><?php if ($canSeeAll && $ownClass): ?><a class="btn" href="/students/attendance.php?scope=all">Choose another class</a><?php endif; ?></div>
    <?php else: ?>
    <form method="post" id="attendanceForm">
        <input type="hidden" name="_csrf" value="<?= e(csrf_token()) ?>"><input type="hidden" name="date" value="<?= e($date) ?>"><input type="hidden" name="grade" value="<?= e($grade) ?>"><input type="hidden" name="return_to" value="<?= e($attendanceUrl($date)) ?>">
        <?php if ($holidayNames): ?><p class="school-day-note is-holiday"><strong><?= e(implode(', ', $holidayNames)) ?></strong> is a holiday in the school calendar, so these children start as Holiday.</p><?php endif; ?>
        <?php if ($awayChildren): ?>
        <div class="school-day-note"><strong><?= count($awayChildren) === 1 ? 'A parent told us 1 child is away' : 'Parents told us ' . count($awayChildren) . ' children are away' ?></strong>
            <ul><?php foreach ($awayChildren as $child): ?><li><?= e(trim($child['first_name'] . ' ' . $child['last_name'])) ?><?= $child['leave_reason'] !== '' ? ': ' . e($child['leave_reason']) : '' ?><?= $child['status'] && $child['status'] !== 'excused' ? ' (saved as ' . e($child['status']) . ')' : '' ?></li><?php endforeach; ?></ul>
        </div>
        <?php endif; ?>
        <?php if ($allergies): ?>
        <div class="school-day-note is-allergy"><strong><?= count($allergies) === 1 ? '1 child has an allergy' : count($allergies) . ' children have allergies' ?></strong>
            <ul><?php foreach ($allergies as $child): ?><li><?= e(trim($child['first_name'] . ' ' . $child['last_name'])) ?>: <?= e($careNotes[(int)$child['id']]['allergies']) ?></li><?php endforeach; ?></ul>
        </div>
        <?php endif; ?>
        <div class="attendance-summary" aria-label="Attendance counts" aria-live="polite">
            <?php foreach (['present' => 'Present', 'absent' => 'Absent', 'late' => 'Late', 'unmarked' => 'To mark'] as $statusKey => $label): ?><div class="attendance-count attendance-state-<?= e($statusKey) ?>"><strong data-att-count="<?= e($statusKey) ?>"><?= $counts[$statusKey] ?></strong><span><?= e($label) ?></span></div><?php endforeach; ?>
        </div>
        <p class="attendance-other-counts"><span data-att-count="excused"><?= $counts['excused'] ?></span> excused · <span data-att-count="holiday"><?= $counts['holiday'] ?></span> holiday</p>
        <div class="attendance-bulk" hidden><button class="btn" type="button" data-att-remaining="present">Everyone else is present</button><button class="btn" type="button" data-att-all="holiday">Holiday</button></div>
        <p class="attendance-save-help" id="attendance-save-help">Marks are saved together. You are asked about any child still to mark.<?= $offeredCount ? ' ' . $offeredCount . ' filled in for you ' . ($offeredCount === 1 ? 'is' : 'are') . ' not saved until you press Save.' : '' ?></p>
        <ul class="attendance-tiles">
            <?php foreach ($students as $child): $sid = (int)$child['id']; $full = trim($child['first_name'] . ' ' . $child['last_name']); $savedStatus = $child['status'] ?: ($child['default_status'] !== 'present' ? $child['default_status'] : 'unmarked'); ?>
            <li class="attendance-tile attendance-state-<?= e($savedStatus) ?>" data-child-id="<?= $sid ?>" data-child-name="<?= e($full) ?>" data-status="<?= e($savedStatus) ?>" style="--card:<?= e(user_color($sid)) ?>">
                <button type="button" class="attendance-cycle" data-att-cycle hidden aria-label="<?= e($full . ', ' . ($savedStatus === 'unmarked' ? 'To mark' : ucfirst($savedStatus)) . '. Change attendance status.') ?>"><span class="student-avatar"><?= e(user_initials($full)) ?></span><strong><?= e($full) ?></strong><span class="attendance-status-word" data-att-word><?= e($savedStatus === 'unmarked' ? 'To mark' : ucfirst($savedStatus)) ?></span></button>
                <div class="attendance-static"><span class="student-avatar"><?= e(user_initials($full)) ?></span><strong><?= e($full) ?></strong><span class="attendance-status-word"><?= e($savedStatus === 'unmarked' ? 'To mark' : ucfirst($savedStatus)) ?></span></div>
            </li>
            <?php endforeach; ?>
        </ul>
        <details class="attendance-notes" id="attendance-notes" open>
            <summary>Individual status and notes <span><?= $noteCount ?> <?= $noteCount === 1 ? 'note' : 'notes' ?></span></summary>
            <div class="attendance-note-list">
                <?php foreach ($students as $child): $sid = (int)$child['id']; $full = trim($child['first_name'] . ' ' . $child['last_name']); $pickedStatus = $child['status'] ?: ($child['default_status'] !== 'present' ? $child['default_status'] : ''); $note = $child['status'] ? (string)$child['notes'] : $child['default_note']; ?>
                <div class="attendance-note-row">
                    <div><a href="/students/view.php?id=<?= $sid ?>"><?= e($full) ?></a><small><?= e($child['grade']) ?><?= !empty($child['teacher_name']) ? ' · ' . e($child['teacher_name']) : '' ?><?php if (!empty($child['marked_at'])): ?> · last saved <?= e(substr((string)$child['marked_at'], 0, 16)) ?><?php endif; ?></small></div>
                    <label for="attendance-status-<?= $sid ?>">Status<select id="attendance-status-<?= $sid ?>" name="mark[<?= $sid ?>][status]" data-att-select="<?= $sid ?>"><?php if ($pickedStatus === ''): ?><option value="" selected>To mark</option><?php endif; ?><?php foreach ($VALID_STATUSES as $st): ?><option value="<?= e($st) ?>"<?= $pickedStatus === $st ? ' selected' : '' ?>><?= e(ucfirst($st)) ?></option><?php endforeach; ?></select></label>
                    <label for="attendance-note-<?= $sid ?>">Note (optional)<input id="attendance-note-<?= $sid ?>" type="text" name="mark[<?= $sid ?>][notes]" maxlength="255" placeholder="Note for <?= e($child['first_name']) ?>" value="<?= e($note) ?>"></label>
                </div>
                <?php endforeach; ?>
            </div>
        </details>
        <div class="attendance-savebar"><button class="btn btn-primary" type="submit" aria-describedby="attendance-save-help">Save attendance <span data-att-save-count><?= $counts['unmarked'] ? '· ' . $counts['unmarked'] . ' to mark' : '' ?></span></button></div>
    </form>
    <dialog class="attendance-confirm" id="attendance-confirm" aria-labelledby="attendance-confirm-title">
        <h2 id="attendance-confirm-title"></h2>
        <p data-att-confirm-names></p>
        <p>Are they in school today?</p>
        <div class="attendance-confirm-actions"><button class="btn btn-primary" type="button" data-att-confirm-back>Go back and mark</button><button class="btn" type="button" data-att-confirm-present>Yes, save as Present</button></div>
    </dialog>
    <?php endif; ?>
</div>
<script>
(() => {
    const filters = document.getElementById('attendance-filters');
    document.querySelectorAll('[data-att-filter-open]').forEach(link => link.addEventListener('click', () => { filters.open = true; }));
    if (location.hash === '#attendance-filters') filters.open = true;
    const form = document.getElementById('attendanceForm');
    if (!form) return;
    const states = ['present', 'absent', 'late', 'excused', 'holiday'];
    const tiles = Array.from(form.querySelectorAll('[data-child-id]'));
    const labels = {present:'Present', absent:'Absent', late:'Late', excused:'Excused', holiday:'Holiday', unmarked:'To mark'};
    function refreshCounts() {
        const counts = {present:0, absent:0, late:0, excused:0, holiday:0, unmarked:0};
        tiles.forEach(tile => counts[tile.dataset.status]++);
        Object.entries(counts).forEach(([key, value]) => { form.querySelector('[data-att-count="' + key + '"]').textContent = value; });
        form.querySelector('[data-att-save-count]').textContent = counts.unmarked ? '· ' + counts.unmarked + ' to mark' : '';
    }
    function setStatus(tile, status) {
        const field = document.getElementById('attendance-status-' + tile.dataset.childId);
        field.value = status === 'unmarked' ? '' : status;
        tile.classList.remove('attendance-state-' + tile.dataset.status);
        tile.dataset.status = status;
        tile.classList.add('attendance-state-' + status);
        tile.querySelector('[data-att-word]').textContent = labels[status];
        tile.querySelector('[data-att-cycle]').setAttribute('aria-label', tile.dataset.childName + ', ' + labels[status] + '. Change attendance status.');
        refreshCounts();
    }
    tiles.forEach(tile => {
        const button = tile.querySelector('[data-att-cycle]');
        button.hidden = false;
        tile.querySelector('.attendance-static').hidden = true;
        button.addEventListener('click', () => setStatus(tile, states[(states.indexOf(tile.dataset.status) + 1) % states.length]));
        document.getElementById('attendance-status-' + tile.dataset.childId).addEventListener('change', event => setStatus(tile, event.target.value || 'unmarked'));
    });
    form.querySelector('.attendance-bulk').hidden = false;
    form.querySelector('[data-att-remaining]').addEventListener('click', () => tiles.filter(tile => tile.dataset.status === 'unmarked').forEach(tile => setStatus(tile, 'present')));
    form.querySelector('[data-att-all]').addEventListener('click', () => tiles.forEach(tile => setStatus(tile, 'holiday')));
    // Nobody is recorded as in school until someone says so.
    const confirmBox = document.getElementById('attendance-confirm');
    const toMark = () => tiles.filter(tile => tile.dataset.status === 'unmarked');
    form.addEventListener('submit', event => {
        const waiting = toMark();
        if (!waiting.length || typeof confirmBox.showModal !== 'function') return;
        event.preventDefault();
        document.getElementById('attendance-confirm-title').textContent = waiting.length === 1 ? '1 child is not marked' : waiting.length + ' children are not marked';
        confirmBox.querySelector('[data-att-confirm-names]').textContent = waiting.map(tile => tile.dataset.childName).join(', ');
        confirmBox.showModal();
    });
    confirmBox.querySelector('[data-att-confirm-back]').addEventListener('click', () => {
        confirmBox.close();
        toMark()[0].scrollIntoView({block: 'center'});
        toMark()[0].querySelector('[data-att-cycle]').focus({preventScroll: true});
    });
    confirmBox.querySelector('[data-att-confirm-present]').addEventListener('click', () => {
        toMark().forEach(tile => setStatus(tile, 'present'));
        confirmBox.close();
        form.requestSubmit();
    });
    document.getElementById('attendance-notes').open = false;
    document.querySelector('.attendance-tap-hint').textContent = 'Tap a child to change';
})();
</script>
<?php require __DIR__ . '/../includes/footer.php'; ?>
