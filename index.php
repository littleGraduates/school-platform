<?php
/**
 * index.php — unified home / module picker.
 *
 * Admins see school operations; teachers and support staff see Today.
 * The original module picker remains available at ?all=1.
 */
require_once __DIR__ . '/includes/auth.php';
require_once __DIR__ . '/includes/functions.php';
require_once __DIR__ . '/includes/notify.php';
require_once __DIR__ . '/includes/staff.php';

$user = require_login();

// ---- Lazy attendance reminder ----
// After 11:00 local time, if the teacher hasn't marked attendance for any of
// their students today, fire one notification per day. Cheap query + dedup
// guard so we don't spam.
try {
    $hour = (int)(new DateTime('now'))->format('H');
    if ($hour >= 11 && ($user['role'] === 'teacher' || user_has_module($user, 'students') || user_has_module($user, 'montessori'))) {
        $today = (new DateTime('today'))->format('Y-m-d');

        // Has this user already received an attendance reminder today?
        $alreadySent = (bool)db()->prepare("
            SELECT 1 FROM notifications
            WHERE user_id = :uid AND event_type = 'attendance_reminder'
              AND DATE(created_at) = :today
            LIMIT 1
        ");
        $alreadySent->execute([':uid' => $user['id'], ':today' => $today]);
        if (!$alreadySent->fetchColumn()) {
            // How many of this user's active students still have no attendance row today?
            $missing = db()->prepare("
                SELECT COUNT(*) FROM students s
                LEFT JOIN attendance a
                  ON a.student_id = s.id AND a.attendance_date = :today
                WHERE COALESCE(s.is_active, 1) = 1
                  AND COALESCE(s.enrollment_status, 'enrolled') = 'enrolled'
                  AND s.teacher_id = :uid
                  AND a.id IS NULL
            ");
            $missing->execute([':today' => $today, ':uid' => $user['id']]);
            $missingCount = (int)$missing->fetchColumn();
            if ($missingCount > 0) {
                notify(
                    (int)$user['id'], 'attendance', 'attendance_reminder',
                    "$missingCount student" . ($missingCount === 1 ? '' : 's') . " still need attendance for today",
                    "It's after 11am and " . $missingCount . " of your students are unmarked for $today. Tap below to mark them now.",
                    '/students/attendance.php',
                    false  // don't email this — it's a soft nudge; bell only.
                );
            }
        }
    }
} catch (Throwable $e) { /* attendance reminder is best-effort */ }

$hasTasks    = user_has_module($user, 'tasks');
$hasMontess  = user_has_module($user, 'montessori');
$hasStudents = user_has_module($user, 'students');
$hasCrm      = user_has_module($user, 'crm');
$hasRecruit  = user_has_module($user, 'recruitment');
$hasStaff    = user_has_module($user, 'staff');
$hasExpenses = user_has_module($user, 'expenses');
$hasFees     = user_has_module($user, 'fees');
$hasLogbook  = user_has_module($user, 'logbook');
$hasInventory = user_has_module($user, 'inventory');
$hasMaterials = user_has_module($user, 'materials');
$hasWacrm     = user_has_module($user, 'wacrm');
$hasN8n       = user_has_module($user, 'n8n');
$hasPostiz    = user_has_module($user, 'postiz');
$hasDaycare   = user_has_module($user, 'daycare');
$hasPlans     = user_has_module($user, 'plans');
$hasTransport = user_has_module($user, 'transport');
try {
    require_once __DIR__ . '/includes/plans.php';
    if (plan_tables_ready() && plan_can_access($user)) $hasPlans = true;
} catch (Throwable $e) { /* plans helpers may lag migration */ }

// Quick-checkin: anyone on the staff roster (Admin → role teacher /
// non-teaching / admin, or the Staff module).
$inStaffRoster = staff_is_on_roster($user);
$todayAttendance = null;
if ($inStaffRoster) {
    try {
        $stmt = db()->prepare("SELECT * FROM staff_attendance WHERE user_id = :u AND att_date = :d");
        $stmt->execute([':u' => (int)$user['id'], ':d' => date('Y-m-d')]);
        $todayAttendance = $stmt->fetch() ?: null;
    } catch (Throwable $e) {}
}

// Persona homes take precedence over single-module shortcuts. All apps remains
// available to every signed-in user, including people with just one module.
$showAllApps = isset($_GET['all']);
$schoolHome = true;
$bodyClass = 'school-home';
if (!$showAllApps && in_array($user['role'], ['teacher', 'non_teaching'], true)) {
    redirect('/today.php');
}

if ($user['role'] === 'admin' && !$showAllApps) {
    $homeDate = date('Y-m-d');
    $homeMonthStart = date('Y-m-01');
    $homeNextMonth = date('Y-m-01', strtotime('first day of next month'));
    // Optional modules can be awaiting a migration. A failed query is unknown,
    // not a zero; keep the remaining dashboard available in that case.
    $homeRows = static function (string $sql, array $params = []): ?array {
        try {
            $q = db()->prepare($sql);
            $q->execute($params);
            return $q->fetchAll();
        } catch (Throwable $e) {
            return null;
        }
    };
    $homeOne = static function (string $sql, array $params = []) use ($homeRows): ?array {
        $rows = $homeRows($sql, $params);
        return $rows === null ? null : ($rows[0] ?? []);
    };
    $homeMoney = static fn($amount): string => '₹' . number_format((float)$amount, 0);
    $homeClasses = $homeRows("SELECT s.grade, s.section, s.teacher_id, u.name AS teacher_name,
            COUNT(*) AS total,
            SUM(a.status = 'present') AS present_count,
            SUM(a.status = 'late') AS late_count,
            SUM(a.status = 'absent') AS absent_count,
            SUM(a.status IN ('excused', 'holiday')) AS other_count,
            COUNT(a.id) AS marked
        FROM students s
        LEFT JOIN users u ON u.id = s.teacher_id
        LEFT JOIN attendance a ON a.student_id = s.id AND a.attendance_date = :day
        WHERE COALESCE(s.is_active, 1) = 1
          AND COALESCE(s.enrollment_status, 'enrolled') = 'enrolled'
        GROUP BY s.grade, s.section, s.teacher_id, u.name ORDER BY s.grade, s.section, u.name", [':day' => $homeDate]);
    $homeChildrenIn = $homeChildrenTotal = $homeUnmarkedClasses = 0;
    foreach ($homeClasses ?? [] as $class) {
        $homeChildrenIn += (int)$class['present_count'] + (int)$class['late_count'];
        $homeChildrenTotal += (int)$class['total'];
        if ((int)$class['marked'] < (int)$class['total']) $homeUnmarkedClasses++;
    }
    require_once __DIR__.'/includes/fee_summary.php';
    $homeFees=$homeDues=null;
    try {
        $homeFees=fa_collections($homeMonthStart,$homeNextMonth);
        $overdue=array_filter(array_column(fa_positions(db(),$homeDate),'overdue'));
        $homeDues=['children'=>count($overdue),'amount'=>array_sum($overdue)/100];
    } catch (Throwable $ex) { error_log('Home fee summary unavailable: '.$ex->getMessage()); }
    $homeAdmissions = $homeFollowups = null;
    try {
        require_once __DIR__ . '/includes/crm.php';
        $homeOpenStatuses = crm_open_statuses();
        $homeOpenParams = implode(',', array_fill(0, count($homeOpenStatuses), '?'));
        $homeAdmissions = $homeOne("SELECT COUNT(*) AS total FROM inquiry_families WHERE status IN ($homeOpenParams)", $homeOpenStatuses);
        $homeFollowups = $homeOne("SELECT COUNT(*) AS total FROM inquiry_touchpoints t
            JOIN inquiry_families f ON f.id = t.family_id
            WHERE t.follow_up_at IS NOT NULL AND t.follow_up_at <= NOW()
              AND f.status IN ($homeOpenParams)", $homeOpenStatuses);
    } catch (Throwable $e) { /* Admissions summary remains unavailable. */ }
    $homeStaff = $homeOne("SELECT COUNT(*) AS total,
            SUM(a.check_in IS NOT NULL) AS checked_in,
            SUM(a.status = 'leave') AS on_leave
        FROM users u LEFT JOIN staff_attendance a ON a.user_id = u.id AND a.att_date = :day
        WHERE u.active = 1 AND (u.role IN ('admin','teacher','non_teaching') OR FIND_IN_SET('staff', u.modules) > 0)", [':day' => $homeDate]);
    $homeLeave = $homeOne("SELECT COUNT(*) AS total FROM staff_leave_requests WHERE status = 'pending'");
    $homePlans = $homeOne("SELECT COUNT(*) AS total FROM weekly_plans WHERE status = 'submitted'");
    $homeExpenses = $homeOne("SELECT COUNT(*) AS total, COALESCE(SUM(amount), 0) AS amount FROM expenses WHERE status = 'submitted'");
    $homeInbox = $homeOne('SELECT COUNT(*) AS total FROM notifications WHERE user_id = :uid AND read_at IS NULL', [':uid' => (int)$user['id']]);
    $homeTrips = $homeOne("SELECT COUNT(*) AS total, SUM(status = 'running') AS running,
        SUM(status = 'completed') AS completed, SUM(status = 'scheduled') AS scheduled
        FROM transport_trips WHERE trip_date = :day", [':day' => $homeDate]);
    $homeTasks = $homeRows("SELECT t.id, t.title, t.due_date FROM tasks t
        JOIN task_columns c ON c.id = t.column_id
        WHERE c.is_done = 0 AND t.deleted_at IS NULL AND t.due_date >= :day
        ORDER BY t.due_date, t.id LIMIT 3", [':day' => $homeDate]);
    $homeQueues = [
        ['icon' => 'calendar', 'tone' => 'info', 'count' => $homeLeave['total'] ?? null, 'title' => 'Leave requests', 'meta' => 'Pending your decision', 'href' => '/staff/leave.php', 'action' => 'Review'],
        ['icon' => 'book', 'tone' => 'ok', 'count' => $homePlans['total'] ?? null, 'title' => 'Weekly plans', 'meta' => 'Submitted for review', 'href' => '/plans/index.php', 'action' => 'Review'],
        ['icon' => 'chat', 'tone' => 'info', 'count' => $homeFollowups['total'] ?? null, 'title' => 'Admissions follow-ups', 'meta' => 'Due now or earlier', 'href' => '/crm/today.php', 'action' => 'Open'],
        ['icon' => 'money', 'tone' => 'warn', 'count' => $homeDues['children'] ?? null, 'title' => 'Children with overdue fees', 'meta' => $homeDues === null ? 'Summary unavailable' : $homeMoney($homeDues['amount']) . ' outstanding past its due date', 'href' => '/money.php', 'action' => 'View'],
        ['icon' => 'list', 'tone' => 'warn', 'count' => $homeExpenses['total'] ?? null, 'title' => 'Expense claims', 'meta' => $homeExpenses === null ? 'Summary unavailable' : $homeMoney($homeExpenses['amount']) . ' submitted for review', 'href' => '/expenses/index.php?status=submitted', 'action' => 'Review'],
    ];
    $homeWaiting = array_values(array_filter($homeQueues, static fn(array $queue): bool => $queue['count'] === null || (int)$queue['count'] > 0));
    $homeHour = (int)date('G');
    $homeGreeting = $homeHour < 12 ? 'Good morning' : ($homeHour < 17 ? 'Good afternoon' : 'Good evening');
    $pageTitle = 'School today — ' . app_name();
    require __DIR__ . '/includes/header.php';
    ?>
    <div class="home-admin">
        <header class="school-welcome">
            <p><?= $navIcon('calendar') ?> <?= e(date('l, j F')) ?></p>
            <h1><?= e($homeGreeting) ?>, <?= e(first_name($user['name'])) ?>!</h1>
            <?php require __DIR__ . '/includes/home_checkin.php'; ?>
        </header>
        <nav class="home-shortcuts" aria-label="Quick actions">
            <a href="/students/attendance.php"><?= $navIcon('check') ?><span><span class="action-verb">Mark </span>attendance</span></a>
            <a href="/students/edit.php"><?= $navIcon('add') ?><span>Add child</span></a>
            <a href="/crm/edit.php"><?= $navIcon('write') ?><span>New inquiry</span></a>
            <a href="/index.php?all=1"><?= $navIcon('grid') ?><span>All apps</span></a>
        </nav>
        <div class="home-admin-kpis" aria-label="School summary">
            <a class="home-admin-kpi" href="/students/attendance.php">
                <span class="home-admin-label"><span class="home-symbol"><?= $navIcon('users') ?></span>Children present</span>
                <strong class="home-admin-value"><?= $homeClasses === null ? '—' : $homeChildrenIn ?><small><?= $homeClasses === null ? '' : ' / ' . $homeChildrenTotal ?></small></strong>
                <span class="home-admin-note <?= $homeUnmarkedClasses > 0 ? 'home-admin-warn' : '' ?>"><?= $homeClasses === null ? 'Summary unavailable' : ($homeUnmarkedClasses > 0 ? $homeUnmarkedClasses . ' class' . ($homeUnmarkedClasses === 1 ? '' : 'es') . ' not fully marked' : ($homeChildrenTotal > 0 ? 'All classes marked' : 'No enrolled children')) ?></span>
            </a>
            <a class="home-admin-kpi" href="/money.php" title="Fees collected this month">
                <span class="home-admin-label"><span class="home-symbol"><?= $navIcon('money') ?></span>Fees collected</span>
                <strong class="home-admin-value home-admin-money"><?= $homeFees === null ? '—' : e($homeMoney($homeFees['collected'])) ?> <small><?= e(date('M')) ?></small></strong>
                <span class="home-admin-note <?= (float)($homeDues['amount'] ?? 0) > 0 ? 'home-admin-danger' : '' ?>"><?= $homeDues === null ? 'Overdue summary unavailable' : e($homeMoney($homeDues['amount'])) . ' overdue' ?></span>
            </a>
            <a class="home-admin-kpi" href="/crm/home.php">
                <span class="home-admin-label"><span class="home-symbol"><?= $navIcon('chat') ?></span>Open inquiries</span>
                <strong class="home-admin-value"><?= $homeAdmissions === null ? '—' : (int)$homeAdmissions['total'] ?></strong>
                <span class="home-admin-note"><?= $homeFollowups === null ? 'Follow-ups unavailable' : (int)$homeFollowups['total'] . ' follow-up' . ((int)$homeFollowups['total'] === 1 ? '' : 's') . ' due' ?></span>
            </a>
            <a class="home-admin-kpi" href="/staff/attendance.php">
                <span class="home-admin-label"><span class="home-symbol"><?= $navIcon('person') ?></span>Staff present</span>
                <strong class="home-admin-value"><?= $homeStaff === null ? '—' : (int)$homeStaff['checked_in'] ?><small><?= $homeStaff === null ? '' : ' / ' . (int)$homeStaff['total'] ?></small></strong>
                <span class="home-admin-note"><?= $homeStaff === null ? 'Summary unavailable' : (int)$homeStaff['on_leave'] . ' on leave' ?></span>
            </a>
        </div>
        <div class="home-admin-main-grid">
            <section class="home-admin-panel" aria-labelledby="home-waiting-title">
                <div class="home-admin-section-head"><h2 id="home-waiting-title">Needs your attention</h2></div>
                <?php if (!$homeWaiting): ?><p class="home-admin-empty"><?= $navIcon('check') ?> All caught up for now.</p><?php endif; ?>
                <ul class="home-admin-queue">
                    <?php foreach ($homeWaiting as $queue): ?>
                        <li>
                            <span class="home-admin-tag home-admin-tag-<?= e($queue['tone']) ?>" aria-hidden="true"><?= $navIcon($queue['icon']) ?></span>
                            <div class="home-admin-queue-copy"><strong><?= e($queue['title']) ?><?= $queue['count'] === null ? '' : ' (' . (int)$queue['count'] . ')' ?></strong><span><?= e($queue['count'] === null ? 'Summary unavailable' : $queue['meta']) ?></span></div>
                            <a class="btn" href="<?= e($queue['href']) ?>" aria-label="<?= e($queue['action'] . ' ' . strtolower($queue['title'])) ?>"><?= e($queue['action']) ?></a>
                        </li>
                    <?php endforeach; ?>
                </ul>
            </section>
            <section class="home-admin-panel" aria-labelledby="home-attendance-title">
                <div class="home-admin-section-head"><h2 id="home-attendance-title">Attendance by class</h2><a href="/students/attendance.php">Open register</a></div>
                <?php if ($homeClasses === null): ?><p class="home-admin-empty">Attendance summary is unavailable. Open the register to check the latest records.</p>
                <?php elseif (!$homeClasses): ?><p class="home-admin-empty">No enrolled children yet. <a href="/students/edit.php">Add a child</a></p>
                <?php else: ?>
                    <div class="home-admin-classes">
                        <?php foreach ($homeClasses as $class):
                            $classTotal = (int)$class['total'];
                            $classPresent = (int)$class['present_count'];
                            $classLate = (int)$class['late_count'];
                            $classAbsent = (int)$class['absent_count'];
                            $classOther = (int)$class['other_count'];
                            $classUnmarked = max(0, $classTotal - (int)$class['marked']);
                        ?>
                            <div class="home-admin-class">
                                <div class="home-admin-class-head"><strong><?= e(($class['grade'] ?: 'Unassigned grade') . (!empty($class['section']) ? ' · ' . $class['section'] : '')) ?> <span>· <?= e($class['teacher_name'] ?: 'Unassigned teacher') ?></span></strong><span class="home-admin-note<?= $classUnmarked ? ' home-admin-warn' : '' ?>"><?= $classUnmarked ? $classUnmarked . ' unmarked' : 'All marked' ?></span></div>
                                <div class="home-admin-attendance-bar" aria-hidden="true">
                                    <span class="home-admin-bar-present" style="width:<?= round($classPresent / $classTotal * 100, 2) ?>%"></span><span class="home-admin-bar-late" style="width:<?= round($classLate / $classTotal * 100, 2) ?>%"></span><span class="home-admin-bar-absent" style="width:<?= round($classAbsent / $classTotal * 100, 2) ?>%"></span><span class="home-admin-bar-other" style="width:<?= round($classOther / $classTotal * 100, 2) ?>%"></span>
                                </div>
                                <p class="home-admin-note"><?= $classPresent ?> present · <?= $classLate ?> late · <?= $classAbsent ?> absent<?php if ($classOther): ?> · <?= $classOther ?> excused / holiday<?php endif; ?> · <?= $classTotal ?> total</p>
                            </div>
                        <?php endforeach; ?>
                    </div>
                <?php endif; ?>
            </section>
        </div>
        <div class="home-admin-operations">
            <a href="/notifications.php">
                <?= $navIcon('inbox') ?>
                <span><strong>Inbox</strong><?= $homeInbox === null ? 'Summary unavailable' : ((int)$homeInbox['total'] ? (int)$homeInbox['total'] . ' unread' : 'No unread messages') ?></span>
                <?= $navIcon('arrow') ?>
            </a>
            <a href="/transport/index.php">
                <?= $navIcon('bus') ?>
                <span><strong>Transport today</strong>
                <?php if ($homeTrips === null): ?>Summary unavailable
                <?php elseif (!(int)$homeTrips['total']): ?>No trips today
                <?php else: ?><?= (int)$homeTrips['running'] ?> running · <?= (int)$homeTrips['scheduled'] ?> scheduled · <?= (int)$homeTrips['completed'] ?> done · <?= (int)$homeTrips['total'] ?> total<?php endif; ?>
                </span><?= $navIcon('arrow') ?>
            </a>
            <div>
                <a href="/tasks/tasks.php">
                    <?= $navIcon('list') ?>
                    <span><strong>Upcoming tasks</strong><?= $homeTasks === null ? 'Summary unavailable' : (!$homeTasks ? 'No upcoming deadlines' : 'View all tasks') ?></span>
                    <?= $navIcon('arrow') ?>
                </a>
                <?php foreach ($homeTasks ?? [] as $task): ?>
                    <a class="home-task" href="/tasks/tasks.php?edit=<?= (int)$task['id'] ?>">
                        <time datetime="<?= e($task['due_date']) ?>"><?= e(date('D j M', strtotime($task['due_date']))) ?></time>
                        <span><?= e($task['title']) ?></span>
                    </a>
                <?php endforeach; ?>
            </div>
        </div>
    </div>
    <?php
    require __DIR__ . '/includes/footer.php';
    return;
}

// Single-module users go straight in.
$moduleCount = (int)$hasTasks + (int)$hasMontess + (int)$hasStudents + (int)$hasCrm + (int)$hasRecruit + (int)$hasStaff + (int)$hasExpenses + (int)$hasFees + (int)$hasLogbook + (int)$hasInventory + (int)$hasMaterials + (int)$hasWacrm + (int)$hasN8n + (int)$hasPostiz + (int)$hasDaycare + (int)$hasPlans + (int)$hasTransport;
if ($moduleCount === 1 && !$showAllApps) {
    if ($hasTasks)     redirect('/tasks/index.php');
    if ($hasMontess)   redirect('/assessment/index.php');
    if ($hasStudents)  redirect('/students/index.php');
    if ($hasCrm)       redirect('/crm/home.php');
    if ($hasRecruit)   redirect('/recruitment/index.php');
    if ($hasStaff)     redirect('/staff/index.php');
    if ($hasExpenses)  redirect('/expenses/index.php');
    if ($hasFees)      redirect('/fees/index.php');
    if ($hasLogbook)   redirect('/logbook/index.php');
    if ($hasInventory) redirect('/inventory/index.php');
    if ($hasMaterials) redirect('/materials/daily.php');
    if ($hasPlans)     redirect('/plans/index.php');
    if ($hasWacrm)     redirect('/wacrm/index.php');
    if ($hasN8n)       redirect('/n8n/index.php');
    if ($hasPostiz)    redirect('/postiz/index.php');
    if ($hasDaycare)   redirect('/daycare/index.php');
    if ($hasTransport) redirect('/transport/index.php');
}
// 0 or 2+ modules → render the picker below.

// ---------- Stats for the picker tiles ------------------------------------
$tasksStats = ['todo' => 0, 'today' => 0, 'overdue' => 0];
if ($hasTasks) {
    try {
        $today = (new DateTime('today'))->format('Y-m-d');
        $row = db()->prepare("
            SELECT
              SUM(CASE WHEN c.is_done = 0 THEN 1 ELSE 0 END)                                AS open_tasks,
              SUM(CASE WHEN c.is_done = 0 AND t.due_date = :t1                THEN 1 ELSE 0 END) AS due_today,
              SUM(CASE WHEN c.is_done = 0 AND t.due_date IS NOT NULL AND t.due_date < :t2 THEN 1 ELSE 0 END) AS overdue
            FROM tasks t
            LEFT JOIN task_columns c ON c.id = t.column_id
        ");
        $row->execute([':t1' => $today, ':t2' => $today]);
        $r = $row->fetch();
        $tasksStats = [
            'todo'    => (int)($r['open_tasks'] ?? 0),
            'today'   => (int)($r['due_today']  ?? 0),
            'overdue' => (int)($r['overdue']    ?? 0),
        ];
    } catch (Throwable $e) { /* table may not exist yet — leave zeros */ }
}

$studentsStats = ['total' => 0, 'active' => 0];
if ($hasStudents) {
    try {
        $studentsStats['total']  = (int)db()->query("SELECT COUNT(*) FROM students")->fetchColumn();
        // is_active was added by migrate_002 — if it's missing the COALESCE keeps the count correct.
        $studentsStats['active'] = (int)db()->query("SELECT COUNT(*) FROM students WHERE COALESCE(is_active, 1) = 1")->fetchColumn();
    } catch (Throwable $e) { /* table may be in mid-migration */ }
}

$crmStats = ['open' => 0, 'weighted' => 0.0];
if ($hasCrm) {
    try {
        require_once __DIR__ . '/includes/crm.php';
        $open = "'" . implode("','", crm_open_statuses()) . "'";
        $crmStats['open'] = (int)db()->query(
            "SELECT COUNT(*) FROM inquiry_families WHERE status IN ($open)"
        )->fetchColumn();
        $proj = crm_revenue_projection();
        $crmStats['weighted'] = $proj['weighted'];
    } catch (Throwable $e) { /* tables may not exist yet */ }
}

$recruitStats = ['open' => 0, 'interviews_7d' => 0];
if ($hasRecruit) {
    try {
        require_once __DIR__ . '/includes/recruitment.php';
        $open = "'" . implode("','", recruit_open_statuses()) . "'";
        $recruitStats['open'] = (int)db()->query(
            "SELECT COUNT(*) FROM recruit_candidates WHERE status IN ($open)"
        )->fetchColumn();
        $recruitStats['interviews_7d'] = (int)db()->query("
            SELECT COUNT(*) FROM recruit_interviews
            WHERE occurred_at >= NOW() AND occurred_at <= DATE_ADD(NOW(), INTERVAL 7 DAY)
        ")->fetchColumn();
    } catch (Throwable $e) { /* tables may not exist yet */ }
}

$admTotal = 19000; $monthlyTotal = 8200;
if ($hasFees) {
    try {
        require_once __DIR__ . '/includes/fees.php';
        $fs = fee_structure();
        $admTotal     = array_sum(array_column($fs['admission'], 'amount'));
        $monthlyTotal = $fs['schoolFeeMonthly'] + $fs['monthlyBilling'];
    } catch (Throwable $e) {}
}

$expensesStats = ['this_month' => 0, 'pending' => 0, 'total' => 0.0];
if ($hasExpenses) {
    try {
        $monthStart = (new DateTime('first day of this month'))->format('Y-m-d');
        if ($user['role'] === 'admin') {
            $stmt = db()->prepare("
                SELECT
                  COUNT(*)                                                              AS n_month,
                  SUM(CASE WHEN status = 'submitted' THEN 1 ELSE 0 END)                 AS n_pending,
                  COALESCE(SUM(CASE WHEN expense_date >= :ms THEN amount ELSE 0 END), 0) AS total_month
                FROM expenses
            ");
            $stmt->execute([':ms' => $monthStart]);
        } else {
            $stmt = db()->prepare("
                SELECT
                  COUNT(*)                                                              AS n_month,
                  SUM(CASE WHEN status = 'submitted' THEN 1 ELSE 0 END)                 AS n_pending,
                  COALESCE(SUM(CASE WHEN expense_date >= :ms THEN amount ELSE 0 END), 0) AS total_month
                FROM expenses
                WHERE user_id = :u
            ");
            $stmt->execute([':ms' => $monthStart, ':u' => $user['id']]);
        }
        $r = $stmt->fetch();
        $expensesStats = [
            'this_month' => (int)($r['n_month']     ?? 0),
            'pending'    => (int)($r['n_pending']   ?? 0),
            'total'      => (float)($r['total_month'] ?? 0),
        ];
    } catch (Throwable $e) { /* table may not exist yet — leave zeros */ }
}

$mttStats = ['students' => 0, 'pending_this_month' => 0];
if ($hasMontess) {
    try {
        $month = current_month_year();
        if ($user['role'] === 'admin') {
            $mttStats['students'] = (int) db()->query("SELECT COUNT(*) FROM students")->fetchColumn();
            $stmt = db()->prepare("
                SELECT COUNT(*) FROM students s
                WHERE NOT EXISTS (
                    SELECT 1 FROM evaluation_cards e
                    WHERE e.student_id = s.id AND e.month_year = :m
                )
            ");
            $stmt->execute([':m' => $month]);
        } else {
            $stmt = db()->prepare("SELECT COUNT(*) FROM students WHERE teacher_id = :u");
            $stmt->execute([':u' => $user['id']]);
            $mttStats['students'] = (int)$stmt->fetchColumn();

            $stmt = db()->prepare("
                SELECT COUNT(*) FROM students s
                WHERE s.teacher_id = :u
                AND NOT EXISTS (
                    SELECT 1 FROM evaluation_cards e
                    WHERE e.student_id = s.id AND e.month_year = :m AND e.teacher_id = :u2
                )
            ");
            $stmt->execute([':u' => $user['id'], ':m' => $month, ':u2' => $user['id']]);
        }
        $mttStats['pending_this_month'] = (int)$stmt->fetchColumn();
    } catch (Throwable $e) { /* tables may not exist yet */ }
}

$pageTitle = 'All apps — ' . app_name();
require __DIR__ . '/includes/header.php';
?>
<div class="school-directory">
    <header class="directory-head">
        <div>
            <h1>All apps</h1>
            <?php if ($hasMontess): ?><p class="muted">Assessment month · <?= e(month_year_label(current_month_year())) ?></p><?php endif; ?>
        </div>
        <?php require __DIR__ . '/includes/home_checkin.php'; ?>
    </header>
<?php
$staffStats = ['pending_leave' => 0, 'open_msgs' => 0];
if ($hasStaff) {
    try {
        $staffStats['pending_leave'] = (int)db()->query("SELECT COUNT(*) FROM staff_leave_requests WHERE status='pending'")->fetchColumn();
        $staffStats['open_msgs']     = (int)db()->query("SELECT COUNT(*) FROM staff_messages WHERE status IN ('open','acknowledged')")->fetchColumn();
    } catch (Throwable $e) {}
}

// App catalog — each entry: icon SVG, gradient class, subtitle, stats builder.
$apps = [];
if ($user['role'] === 'admin') {
    $apps[] = ['key' => 'id_cards', 'name' => 'ID cards', 'subtitle' => 'Student and teacher photo IDs', 'href' => '/id_cards/index.php', 'stats' => []];
}
if ($hasStudents) {
    $stats = [['label' => $studentsStats['active'] . ' active', 'tone' => '']];
    if ($studentsStats['total'] !== $studentsStats['active']) $stats[] = ['label' => $studentsStats['total'] . ' total', 'tone' => ''];
    $apps[] = ['key' => 'students', 'name' => 'Students', 'subtitle' => 'Roster · Parents · Class details', 'href' => '/students/index.php', 'stats' => $stats];
}
if ($hasStudents || $hasMontess) {
    $apps[] = ['key' => 'attendance', 'name' => 'Attendance', 'subtitle' => 'Mark class attendance', 'href' => '/students/attendance.php', 'stats' => []];
}
if ($hasMontess) {
    $stats = [['label' => $mttStats['students'] . ' student' . ($mttStats['students'] === 1 ? '' : 's'), 'tone' => '']];
    if ($mttStats['pending_this_month'] > 0) $stats[] = ['label' => $mttStats['pending_this_month'] . ' pending', 'tone' => 'warn'];
    $apps[] = ['key' => 'assessment', 'name' => 'Assessment', 'subtitle' => 'Observations · Student progress', 'href' => '/assessment/index.php', 'stats' => $stats];
}
if ($hasTasks) {
    $stats = [['label' => $tasksStats['todo'] . ' open', 'tone' => '']];
    if ($tasksStats['today']   > 0) $stats[] = ['label' => $tasksStats['today'] . ' today',   'tone' => ''];
    if ($tasksStats['overdue'] > 0) $stats[] = ['label' => $tasksStats['overdue'] . ' overdue', 'tone' => 'warn'];
    $apps[] = ['key' => 'tasks', 'name' => 'Tasks', 'subtitle' => 'Team board · Routines', 'href' => '/tasks/index.php', 'stats' => $stats];
}
if ($hasCrm) {
    $stats = [['label' => $crmStats['open'] . ' inquiries', 'tone' => '']];
    if ($crmStats['weighted'] > 0) $stats[] = ['label' => '₹' . number_format($crmStats['weighted'], 0) . '/mo', 'tone' => ''];
    $apps[] = ['key' => 'admissions', 'name' => 'Admissions', 'subtitle' => 'Pipeline · Tours · Follow-ups', 'href' => '/crm/home.php', 'stats' => $stats];
}
if ($hasRecruit) {
    $stats = [['label' => $recruitStats['open'] . ' candidates', 'tone' => '']];
    if ($recruitStats['interviews_7d'] > 0) $stats[] = ['label' => $recruitStats['interviews_7d'] . ' interviews 7d', 'tone' => 'warn'];
    $apps[] = ['key' => 'recruitment', 'name' => 'Recruitment', 'subtitle' => 'Candidates · Demo days', 'href' => '/recruitment/index.php', 'stats' => $stats];
}
if ($hasStaff) {
    $stats = [];
    if ($staffStats['pending_leave'] > 0) $stats[] = ['label' => $staffStats['pending_leave'] . ' leave', 'tone' => 'warn'];
    if ($staffStats['open_msgs']     > 0) $stats[] = ['label' => $staffStats['open_msgs'] . ' messages', 'tone' => ''];
    $apps[] = ['key' => 'staff', 'name' => 'Staff', 'subtitle' => 'Attendance · Leave · HR', 'href' => '/staff/index.php', 'stats' => $stats];
} else {
    // No module gates this one: everybody is entitled to leave, so everybody
    // gets a card for it. Those with the staff module reach the same page
    // through Staff, above, and do not need it listed twice.
    $myPendingLeave = 0;
    try {
        $st = db()->prepare("SELECT COUNT(*) FROM staff_leave_requests
                              WHERE user_id = :u AND status = 'pending'");
        $st->execute([':u' => (int)$user['id']]);
        $myPendingLeave = (int)$st->fetchColumn();
    } catch (Throwable $e) { /* pre-migration */ }
    $apps[] = ['key' => 'staff', 'name' => 'My leave', 'subtitle' => 'Balance · Apply · History',
               'href' => '/staff/leave.php',
               'stats' => $myPendingLeave > 0
                   ? [['label' => $myPendingLeave . ' awaiting approval', 'tone' => 'warn']] : []];
}

$dutyPendingHome = 0;
try {
    require_once __DIR__ . '/includes/duties.php';
    $dutyPendingHome = duty_pending_count((int)$user['id']);
} catch (Throwable $e) { $dutyPendingHome = 0; }
$apps[] = ['key' => 'duties', 'name' => 'My duties', 'subtitle' => 'Today’s checklist',
           'href' => '/duties/index.php',
           'stats' => $dutyPendingHome > 0
               ? [['label' => $dutyPendingHome . ' to tick', 'tone' => 'warn']] : []];
if ($user['role'] === 'admin') {
    $apps[] = ['key' => 'duties_admin', 'name' => 'Duty lists', 'subtitle' => 'Set up · Who’s done',
               'href' => '/duties/admin.php', 'stats' => []];
}
if ($hasFees || $hasExpenses) {
    $apps[] = ['key' => 'money', 'name' => 'Money overview', 'subtitle' => 'Collections · Dues · Spend', 'href' => '/money.php', 'stats' => []];
}
if ($hasExpenses) {
    $stats = [['label' => '₹' . number_format((float)$expensesStats['total'], 0), 'tone' => '']];
    if ($expensesStats['pending'] > 0) $stats[] = ['label' => $expensesStats['pending'] . ' to review', 'tone' => 'warn'];
    $apps[] = ['key' => 'expenses', 'name' => 'Expenses', 'subtitle' => 'Receipts · OCR · Reimburse', 'href' => '/expenses/index.php', 'stats' => $stats];
}
if ($hasFees) {
    $apps[] = ['key' => 'fees', 'name' => 'Fees', 'subtitle' => 'Accounts · Payments · Care · Tools', 'href' => '/fees/index.php',
               'stats' => [
                   ['label' => 'Admission ' . fee_inr($admTotal ?? 19000), 'tone' => ''],
                   ['label' => 'Monthly ' . fee_inr($monthlyTotal ?? 8200), 'tone' => ''],
               ]];
}
if ($hasLogbook) {
    $logToday = 0;
    try { $logToday = (int)db()->query("SELECT COUNT(*) FROM logbook_entries WHERE occurred_at >= CURDATE()")->fetchColumn(); } catch (Throwable $e) {}
    $stats = [];
    if ($logToday > 0) $stats[] = ['label' => $logToday . ' today', 'tone' => ''];
    $apps[] = ['key' => 'logbook', 'name' => 'Logbook', 'subtitle' => 'Visitors · Incidents · Observations', 'href' => '/logbook/index.php', 'stats' => $stats];
}
if ($hasInventory) {
    require_once __DIR__ . '/includes/inventory.php';
    $invStats = inventory_stats();
    $stats = [['label' => $invStats['items'] . ' items', 'tone' => '']];
    if ($invStats['low'] > 0) $stats[] = ['label' => $invStats['low'] . ' low', 'tone' => 'warn'];
    $apps[] = ['key' => 'inventory', 'name' => 'Inventory', 'subtitle' => 'Stock · Supplies · Reorder', 'href' => '/inventory/index.php', 'stats' => $stats];
}
if ($hasMaterials) {
    require_once __DIR__ . '/includes/materials.php';
    $mmTotal = (int)db()->query("SELECT COUNT(*) FROM mm_materials WHERE is_active = 1")->fetchColumn();
    $mmStmt  = db()->prepare("SELECT COUNT(*) FROM mm_condition_checks WHERE period = :p AND needs_replacement = 1");
    $mmStmt->execute([':p' => date('Y-m')]);
    $mmReplace = (int)$mmStmt->fetchColumn();
    $stats = [['label' => $mmTotal . ' materials', 'tone' => '']];
    if ($mmReplace > 0) $stats[] = ['label' => $mmReplace . ' to replace', 'tone' => 'warn'];
    $apps[] = ['key' => 'materials', 'name' => 'Materials', 'subtitle' => 'Daily check · photos · Kreedo', 'href' => '/materials/daily.php', 'stats' => $stats];
}
if ($hasPlans) {
    $planPending = 0;
    try {
        require_once __DIR__ . '/includes/plans.php';
        $openKeys = plan_teacher_open_week_keys();
        if (($user['role'] ?? '') === 'admin') {
            $ph = implode(',', array_fill(0, count($openKeys), '?'));
            $st = db()->prepare("SELECT COUNT(*) FROM weekly_plans WHERE week_key IN ($ph) AND status = 'submitted'");
            $st->execute($openKeys);
            $planPending = (int)$st->fetchColumn();
        } else {
            foreach ($openKeys as $wk) {
                $mine = plan_get_by_teacher_week((int)$user['id'], $wk);
                if ($mine === null || in_array((string)$mine['status'], ['draft', 'changes_requested'], true)) {
                    $planPending = 1;
                    break;
                }
            }
        }
    } catch (Throwable $e) { $planPending = 0; }
    $stats = $planPending > 0
        ? [['label' => ($user['role'] ?? '') === 'admin' ? ($planPending . ' to review') : 'Needs submit', 'tone' => 'warn']]
        : [];
    $apps[] = ['key' => 'plans', 'name' => 'Weekly plans', 'subtitle' => 'Mon–Sat · Materials · Principal note', 'href' => '/plans/index.php', 'stats' => $stats];
}
if ($hasTransport) {
    $stats = [];
    try {
        $st = db()->prepare("SELECT COUNT(*) FROM transport_trips WHERE trip_date = CURDATE() AND status = 'running'");
        $st->execute();
        $onRoad = (int)$st->fetchColumn();
        if ($onRoad > 0) $stats[] = ['label' => $onRoad . ' on the road', 'tone' => 'warn'];
    } catch (Throwable $e) { /* transport tables may lag migration */ }
    $apps[] = ['key' => 'transport', 'name' => 'Transport', 'subtitle' => 'Daily cab · Pickup order · Parent alerts', 'href' => '/transport/index.php', 'stats' => $stats];
}
if ($hasDaycare) {
    $apps[] = ['key' => 'daycare', 'name' => 'Daycare', 'subtitle' => 'Child and staff attendance', 'href' => '/daycare/index.php', 'stats' => []];
}
// External apps (wacrm, n8n, postiz) — driven by external_apps_registry() in
// includes/functions.php. Keep server names out of the app directory.
foreach (external_apps_registry() as $appKey => $appMeta) {
    if (!user_has_module($user, $appKey)) continue;
    $configured = external_app_url($appKey) !== '';
    if ($appKey === 'postiz') {
        require_once __DIR__ . '/includes/postiz.php';
        $configured = postiz_configured();
    }
    $stats = $configured ? [] : [['label' => 'Setup needed', 'tone' => 'warn']];
    $apps[] = [
        'key'      => $appKey,
        'name'     => $appMeta['name'],
        'subtitle' => $appMeta['subtitle'],
        'href'     => $appMeta['route'],
        'stats'    => $stats,
    ];
}

// SVG glyphs — simple line icons (24x24, 1.8 stroke). Each module key maps here.
$icons = [
    'id_cards' => '<path d="' . $navIcons['id-card'] . '"/>',
    'attendance' => '<path d="M9 11l3 3L22 4M21 12v7a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2V5a2 2 0 0 1 2-2h11"/>',
    'daycare' => '<path d="M3 11 12 3l9 8v10H3z"/><path d="M8 14q4 6 8 0"/>',
    'students'    => '<path d="M12 13a4 4 0 1 0 0-8 4 4 0 0 0 0 8Z"/><path d="M4 21a8 8 0 0 1 16 0"/>',
    'assessment'  => '<rect x="5" y="3" width="14" height="18" rx="2"/><path d="M9 8h6M9 12h6M9 16h4"/>',
    'tasks'       => '<rect x="3" y="4" width="18" height="16" rx="2"/><path d="M8 10l2 2 4-4M8 16l2 2 4-4"/>',
    'admissions'  => '<path d="M4 4h16l-6 8v6l-4 2v-8L4 4Z"/>',
    'recruitment' => '<circle cx="9" cy="8" r="3"/><circle cx="17" cy="9" r="2.5"/><path d="M3 20a6 6 0 0 1 12 0M15 20a4 4 0 0 1 6 0"/>',
    'staff'       => '<path d="M12 12a4 4 0 1 0 0-8 4 4 0 0 0 0 8Z"/><rect x="6" y="14" width="12" height="7" rx="2"/><path d="M10 17h4"/>',
    'duties'      => '<rect x="4" y="4" width="16" height="16" rx="2"/><path d="M8 10l2 2 4-4M8 16h8"/>',
    'duties_admin'=> '<rect x="4" y="4" width="16" height="16" rx="2"/><path d="M8 10l2 2 4-4M8 16h8"/>',
    'expenses'    => '<rect x="4" y="5" width="16" height="14" rx="2"/><path d="M8 9h8M8 13h5M8 17h4"/><path d="M16 17l2 2 3-3"/>',
    'fees'        => '<rect x="5" y="3" width="14" height="18" rx="2"/><path d="M8 7h8M8 11h8M8 15h4"/><circle cx="16" cy="16" r="2"/>',
    'money'       => '<circle cx="12" cy="12" r="9"/><path d="M9 8h6M9 12h6M10 8c3 0 4 1.5 4 3s-1 3-4 3l4 4"/>',
    'logbook'     => '<path d="M4 5a2 2 0 0 1 2-2h13v18H6a2 2 0 0 1-2-2Z"/><path d="M9 3v18M13 8h4M13 12h4"/>',
    'inventory'   => '<path d="M3 7l9-4 9 4-9 4-9-4Z"/><path d="M3 7v10l9 4 9-4V7"/><path d="M12 11v10"/>',
    'materials'   => '<rect x="3" y="4" width="18" height="16" rx="2"/><path d="M3 9h18M8 4v16"/><path d="M15 13l2 2 3-3"/>',
    'plans'       => '<rect x="5" y="3" width="14" height="18" rx="2"/><path d="M9 8h6M9 12h6M9 16h4"/>',
    'transport'   => '<path d="M5 17V8a3 3 0 0 1 3-3h8a3 3 0 0 1 3 3v9"/><path d="M3 17h18M5 12h14"/><circle cx="8" cy="18.5" r="1.5"/><circle cx="16" cy="18.5" r="1.5"/>',
];
// External-app SVGs are owned by the registry so they ship in one place.
foreach (external_apps_registry() as $extKey => $extMeta) {
    $icons[$extKey] = $extMeta['svg'];
}
// Only group entries that passed their existing module gates.
$GROUPS = [
    'children' => ['label' => 'Children', 'keys' => ['students', 'attendance', 'assessment', 'daycare', 'logbook', 'plans']],
    'communications' => ['label' => 'Admissions & communication', 'keys' => ['admissions', 'wacrm', 'postiz']],
    'people' => ['label' => 'People & tasks', 'keys' => ['id_cards', 'staff', 'duties', 'duties_admin', 'tasks', 'recruitment']],
    'ops' => ['label' => 'Operations', 'keys' => ['inventory', 'materials', 'transport', 'n8n']],
    'money' => ['label' => 'Money', 'keys' => ['money', 'fees', 'expenses']],
];
$grouped = array_fill_keys(array_keys($GROUPS), []);
foreach ($apps as $app) {
    foreach ($GROUPS as $gk => $g) {
        if (in_array($app['key'], $g['keys'], true)) { $grouped[$gk][] = $app; continue 2; }
    }
    $grouped['ops'][] = $app;
}
?>

<?php if ($apps): ?>
    <div class="directory-search" hidden>
        <?= $navIcon('search') ?>
        <input id="app-filter" type="search" placeholder="Find an app or task" aria-label="Find an app or task" autocomplete="off">
        <button type="button" aria-label="Clear app search" hidden><?= $navIcon('close') ?></button>
    </div>
    <p role="status" class="directory-result"></p>
    <script src="/assets/js/app-filter.js?v=<?= e($v) ?>" defer></script>
<?php endif; ?>
<?php foreach ($GROUPS as $gk => $g): if (!$grouped[$gk]) continue; ?>
<details class="app-group" open>
    <summary><?= e($g['label']) ?> <span class="muted small"><?= count($grouped[$gk]) ?></span></summary>
    <ul class="app-grid" role="list">
        <?php foreach ($grouped[$gk] as $app): ?>
            <li>
                <a class="app-card" href="<?= e($app['href']) ?>">
                    <div class="app-icon app-icon-<?= e($app['key']) ?>">
                        <svg viewBox="0 0 24 24" width="34" height="34" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
                            <?= $icons[$app['key']] ?? '' ?>
                        </svg>
                    </div>
                    <div class="app-text">
                        <div class="app-name"><?= e($app['name']) ?></div>
                        <div class="app-subtitle"><?= e($app['subtitle']) ?></div>
                        <?php if (!empty($app['stats'])): ?>
                            <div class="app-stats">
                                <?php foreach ($app['stats'] as $s): ?>
                                    <span class="pill <?= $s['tone'] === 'warn' ? 'pill-warn' : '' ?>"><?= e($s['label']) ?></span>
                                <?php endforeach; ?>
                            </div>
                        <?php endif; ?>
                    </div>
                </a>
            </li>
        <?php endforeach; ?>
    </ul>
</details>
<?php endforeach; ?>

<?php if (!$apps): ?>
    <div class="empty">
        <p>No apps assigned yet. Ask an admin to grant you access from <a href="/admin.php">Admin → Users</a>.</p>
    </div>
<?php endif; ?>

</div>
<?php require __DIR__ . '/includes/footer.php'; ?>
