<?php
/** Bugs that reached the live site, kept from coming back.
 * Run: php tests/page_regressions_test.php
 * Database checks (rolled back): php tests/page_regressions_test.php --local-db
 */
declare(strict_types=1);

$root = dirname(__DIR__);
function regression_check(bool $ok, string $name): void { if (!$ok) throw new RuntimeException($name); echo "ok $name\n"; }

// header.php runs in the page's own scope. When its menu loop reused $links,
// the Share with Kreedo page lost its list and crashed.
$tokens = token_get_all((string)file_get_contents($root . '/includes/header.php'));
$leaks = [];
$depth = 0;                 // inside a function body, whose variables stay local
$pending = false;
foreach ($tokens as $i => $t) {
    if (is_array($t) && $t[0] === T_FUNCTION) $pending = true;
    if ($t === '{' && ($pending || $depth > 0)) { $depth++; $pending = false; }
    if ($t === '}' && $depth > 0) $depth--;
    if ($depth > 0 || $pending || !is_array($t) || $t[0] !== T_VARIABLE) continue;
    $next = $tokens[$i + 1] ?? '';
    if (is_array($next) && $next[0] === T_WHITESPACE) $next = $tokens[$i + 2] ?? '';
    $prev = $tokens[$i - 1] ?? '';
    if (is_array($prev) && $prev[0] === T_WHITESPACE) $prev = $tokens[$i - 2] ?? '';
    $assigned = $next === '=' || (is_array($prev) && in_array($prev[0], [T_AS, T_DOUBLE_ARROW], true));
    if ($assigned && !preg_match('/^\$(nav[A-Z]\w*|cfg|user|v|unreadCount)$/', $t[1])) $leaks[$t[1]] = $t[2];
}
regression_check($leaks === [], 'header.php assigns only its own names: ' . implode(', ', array_keys($leaks)));

// "“$name”" is read as a variable called name”, so the word never printed.
$curly = [];
$files = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root, FilesystemIterator::SKIP_DOTS));
foreach ($files as $file) {
    if ($file->getExtension() !== 'php') continue;
    foreach (token_get_all((string)file_get_contents($file->getPathname())) as $t) {
        if (is_array($t) && $t[0] === T_VARIABLE && preg_match('/[\x80-\xff]/', $t[1])) $curly[] = $file->getFilename() . ':' . $t[2];
    }
}
regression_check($curly === [], 'no variable name swallows a curly quote: ' . implode(', ', $curly));

// The public fee calculator never loaded the database, so it always showed the
// built-in fees and ignored the ones the office had set.
foreach (['fees_calculator.php', 'materials/shared.php'] as $page) {
    regression_check(str_contains((string)file_get_contents("$root/$page"), "/includes/auth.php'"), "$page loads the settings and the school's timezone");
}

// "None" typed in the allergies box must not raise an alarm, and a real note must.
require_once $root . '/includes/child_care.php';
foreach (['', null, ' None ', 'nil', 'N/A', 'No.', 'No known allergies', '-'] as $blank) {
    regression_check(child_allergy_text($blank) === '', 'no allergy warning for ' . json_encode($blank));
}
foreach (['Peanuts', 'No nuts', 'നിലക്കടല'] as $real) {
    regression_check(child_allergy_text($real) === $real, 'allergy shown: ' . $real);
}

if (!in_array('--local-db', $argv, true)) { echo "Page regression checks passed\n"; exit; }

require_once $root . '/includes/class_attendance.php';
regression_check(date_default_timezone_get() === (app_config()['app']['timezone'] ?? 'Asia/Kolkata'), 'school timezone applies without a session');
$pdo = db();
$pdo->beginTransaction();
try {
    $user = $pdo->query("SELECT u.id, u.role, 'montessori' AS modules FROM users u JOIN students s ON s.teacher_id = u.id
        WHERE COALESCE(s.is_active, 1) = 1 AND COALESCE(s.enrollment_status, 'enrolled') = 'enrolled' LIMIT 1")->fetch();
    regression_check((bool)$user, 'the local database has a class teacher');
    $user['modules'] = ['montessori'];
    $uid = (int)$user['id'];
    $day = date('N') === '7' ? new DateTimeImmutable('yesterday 12:00') : new DateTimeImmutable('today 12:00');
    $pdo->exec("DELETE FROM notifications WHERE user_id = $uid AND event_type = 'attendance_reminder'");
    $pdo->exec("DELETE a FROM attendance a JOIN students s ON s.id = a.student_id WHERE s.teacher_id = $uid AND a.attendance_date = '" . $day->format('Y-m-d') . "'");
    regression_check(!class_attendance_remind($user, $day->setTime(10, 59)), 'no reminder before 11:00');
    regression_check(!class_attendance_remind($user, new DateTimeImmutable('sunday 12:00')), 'no reminder on Sunday');
    regression_check(class_attendance_remind($user, $day), 'unmarked class gets a reminder');
    $pdo->exec("UPDATE notifications SET created_at = '" . $day->format('Y-m-d H:i:s') . "' WHERE user_id = $uid AND event_type = 'attendance_reminder'");
    regression_check(!class_attendance_remind($user, $day->setTime(15, 0)), 'only one reminder a day');

    $_SERVER['REMOTE_ADDR'] = '192.0.2.10';
    pin_failures_clear($uid);
    for ($i = 1; $i < PIN_MAX_FAILURES; $i++) pin_failure_record($uid);
    regression_check(pin_locked_for($uid) === 0, 'four wrong PINs do not lock');
    pin_failure_record($uid);
    regression_check(pin_locked_for($uid) > 0, 'the fifth wrong PIN locks without relying on cookies');
    $_SERVER['REMOTE_ADDR'] = '192.0.2.11';
    regression_check(pin_locked_for($uid) === 0, 'someone else guessing cannot lock the person out elsewhere');
    pin_failures_clear($uid);
    $_SERVER['REMOTE_ADDR'] = '192.0.2.10';
    regression_check(pin_locked_for($uid) === 0, 'a correct PIN clears the count');
    echo "Page regression checks passed, database included\n";
} finally {
    $pdo->rollBack();
}
