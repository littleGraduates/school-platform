<?php
/**
 * School calendar, parent pages and leave told by a parent.
 *
 * tests/sweep/run.sh runs this on its made-up school. Everything happens in
 * one transaction that is rolled back.
 */
declare(strict_types=1);

require_once __DIR__ . '/../includes/parent_page.php';
require_once __DIR__ . '/../includes/school_posts.php';
require_once __DIR__ . '/../includes/api_today.php';

$cfg = app_config()['db'];
if (!in_array($cfg['host'], ['127.0.0.1', 'localhost'], true) || !preg_match('/(_dev|_test|_sweep)$/', (string)$cfg['name'])) {
    fwrite(STDERR, "Runs only on a local *_dev, *_test or *_sweep database.\n");
    exit(1);
}

function check(bool $ok, string $name): void { if (!$ok) throw new RuntimeException('FAILED: ' . $name); echo "ok $name\n"; }
function refused(callable $do, string $part, string $name): void
{
    try { $do(); } catch (InvalidArgumentException $e) { check(str_contains($e->getMessage(), $part), $name); return; }
    throw new RuntimeException('FAILED: ' . $name . ' (nothing was refused)');
}

$pdo = db();
$pdo->beginTransaction();
try {
    $today = date('Y-m-d');
    $day = static fn(int $n): string => date('Y-m-d', strtotime($today . sprintf(' %+d day', $n)));
    $pdo->exec('DELETE FROM school_calendar');
    $pdo->exec('DELETE FROM child_leave_requests');
    $pdo->exec('DELETE FROM parent_page_links');
    $pdo->exec('DELETE FROM transport_trip_stops');
    $pdo->prepare('DELETE FROM attendance WHERE attendance_date >= ?')->execute([$today]);

    $teacher = $pdo->query("SELECT u.* FROM users u JOIN students s ON s.teacher_id = u.id WHERE u.role = 'teacher' LIMIT 1")->fetch();
    $teacher['modules'] = explode(',', (string)$teacher['modules']);
    $admin = $pdo->query("SELECT * FROM users WHERE role = 'admin' LIMIT 1")->fetch();
    $class = class_attendance_my_class((int)$teacher['id'], $today);
    [$a, $b, $c] = array_map(static fn(array $r): int => (int)$r['id'], array_slice($class, 0, 3));
    $grade = (string)$class[0]['grade'];
    $row = static function (int $id, string $date) use ($teacher): array {
        return array_column(class_attendance_my_class((int)$teacher['id'], $date), null, 'id')[$id];
    };

    // ---- Calendar ----
    $save = static fn(array $in, int $id = 0): int => school_calendar_save($in + ['kind' => 'holiday', 'title' => 'Closed', 'starts_on' => $day(10)], (int)$admin['id'], $id);
    refused(static fn() => $save(['title' => ' ']), 'heading', 'a date needs a heading');
    refused(static fn() => $save(['starts_on' => '2026-02-30']), 'date', 'an impossible date is refused');
    refused(static fn() => $save(['ends_on' => $day(9)]), 'before', 'the last day cannot come first');
    refused(static fn() => $save(['grade' => 'No such class']), 'class', 'an unknown class is refused');
    $whole = $save(['ends_on' => $day(12)]);
    $other = $grade === 'Nursery' ? 'UKG' : 'Nursery';
    $save(['title' => 'Other class only', 'starts_on' => $day(20), 'grade' => $other]);
    $save(['kind' => 'event', 'title' => 'Staff training', 'starts_on' => $day(11), 'staff_only' => '1']);
    check($row($a, $day(11))['default_status'] === 'holiday' && $row($a, $day(11))['default_note'] === 'Closed', 'the register offers Holiday during a holiday');
    check($row($a, $day(13))['default_status'] === 'present', 'and not the day after');
    check($row($a, $day(20))['default_status'] === 'present', "another class's holiday changes nothing");
    check(count(school_calendar_between($day(0), $day(30), $grade, true)) === 1, 'parents see their own class and no staff dates');
    check(class_attendance_counts(class_attendance_my_class((int)$teacher['id'], $day(11)))['unsaved'] === 0, 'no reminder is due on a holiday');
    $save(['starts_on' => $day(14)], $whole);
    check($row($a, $day(11))['default_status'] === 'present' && $row($a, $day(14))['default_status'] === 'holiday', 'moving a holiday moves the register');

    // ---- Links ----
    $link = parent_page_save([$a], (int)$admin['id']);
    check(array_column(parent_page_open($link['token']), 'id') == [$a], 'a link shows its child');
    check(parent_page_open(str_repeat('0', 64)) === [] && parent_page_open('') === [], 'an unknown link shows nothing');
    $joined = parent_page_save([$b, $a], (int)$admin['id'], $b);
    $joined = parent_page_save([$c, $a], (int)$admin['id'], $c);
    check($joined['token'] === $link['token'] && count(parent_page_open($link['token'])) === 3, 'a sibling joins the page and nobody drops off');
    parent_page_save([$a, $b], (int)$admin['id'], $a);
    check(count(parent_page_open($link['token'])) === 2, 'unticking a child removes them');
    $second = parent_page_save([$c], (int)$admin['id']);
    $pdo->prepare('UPDATE parent_page_links SET last_opened_at = IF(id = ?, NOW(), NULL)')->execute([(int)$second['id']]);
    $pdo->exec('SAVEPOINT before_merge');
    $one = parent_page_save([$a, $c], (int)$admin['id'], $a);
    $shown = array_map('intval', array_column(parent_page_open($one['token']), 'id'));
    check($one['token'] === $second['token'] && count($shown) === 2 && array_diff([$a, $c], $shown) === [], 'two pages become one, at the address a parent already opened');
    check(parent_page_open($link['token']) === [] , 'the other address stops, and an unticked child is not carried over');
    $pdo->exec('ROLLBACK TO before_merge');
    $one = parent_page_save([$c, $a], (int)$admin['id'], $c);
    check(count(parent_page_open($one['token'])) === 3, "everyone on the sibling's page comes along");
    $pdo->exec('ROLLBACK TO before_merge');
    parent_page_mark_sent((int)$second['id']);
    parent_page_replace((int)$second['id'], (int)$admin['id']);
    $new = parent_page_links_by_child()[$c];
    check(parent_page_open($second['token']) === [], 'a replaced link shows nothing');
    check(array_column(parent_page_open($new['token']), 'id') == [$c] && $new['sent_at'] === null, 'and the family gets a new one, not sent yet');
    $pdo->prepare("UPDATE students SET enrollment_status = 'withdrawn' WHERE id = ?")->execute([$b]);
    check(array_column(parent_page_open($link['token']), 'id') == [$a], 'a child who has left drops off the page');
    refused(static fn() => parent_page_save([$b], (int)$admin['id']), 'enrolled', 'a child who has left cannot get a page');
    $pdo->prepare("UPDATE students SET enrollment_status = 'enrolled' WHERE id = ?")->execute([$b]);

    $pdo->prepare("UPDATE student_parents SET phone = '98-111 22333' WHERE student_id = ?")->execute([$a]);
    $pdo->prepare("UPDATE student_parents SET phone = '+91 9811122333' WHERE student_id = ?")->execute([$c]);

    $all = parent_pages_ensure((int)$admin['id']);
    $kid = static function (int $id) use (&$all): array { return array_values(array_filter($all, static fn(array $f): bool => in_array($id, array_column($f['children'], 'id'), true)))[0]; };
    $waiting = array_filter($all, static fn(array $f): bool => $f['link'] === null && !$f['sibling'] && count($f['children']) === 1);
    check($waiting === [], 'every enrolled child gets a page by themselves');
    $pdo->exec('DELETE FROM parent_page_links');
    $all = parent_pages_ensure((int)$admin['id']);
    check($kid($a)['link'] === null && $kid($a) === $kid($c) && $kid($b)['link'] !== null, 'likely siblings wait for an answer');
    check(parent_page_likely_siblings($c) === [$a], 'the same phone number suggests a sibling');
    parent_page_save([$a], (int)$admin['id']);
    $all = parent_pages_ensure((int)$admin['id']);
    check($kid($c)['link'] === null && $kid($c)['sibling']['id'] === $a, 'and are asked about again when one has a page');
    parent_page_save([$c], (int)$admin['id']);
    $all = parent_pages_ensure((int)$admin['id']);
    check($kid($a)['link'] !== null && $kid($c)['link'] !== null && $kid($a) !== $kid($c), 'after "No, separate" nobody asks again');
    $link = $kid($a)['link'];

    // ---- Leave ----
    refused(static fn() => child_leave_create($a, $day(-1), '', 'x', null), 'past', 'leave cannot start in the past');
    refused(static fn() => child_leave_create($a, $day(1), $day(90), '', null), 'message the school', 'very long leave is refused');
    refused(static fn() => child_leave_create($a, 'soon', '', '', null), 'dates', 'a bad date is refused');
    $leave = child_leave_create($a, $today, $day(2), "  Fever \n and cold ", (int)$link['id']);
    refused(static fn() => child_leave_create($a, $day(2), $day(3), '', null), 'already told us', 'the same day cannot be sent twice');
    $r = $row($a, $today);
    check($r['status'] === null && $r['default_status'] === 'excused' && $r['default_note'] === 'Parent told us: Fever and cold', 'the register offers Excused with the reason');
    $told = $pdo->prepare("SELECT COUNT(*) FROM notifications WHERE user_id = ? AND event_type = 'child_leave'");
    $told->execute([(int)$teacher['id']]);
    check((int)$told->fetchColumn() === 1, 'the class teacher is told');

    $api = api_today_class($teacher, $today);
    $kids = array_column($api['students'], null, 'id');
    check($kids[$a]['status'] === 'excused' && $kids[$b]['status'] === null, 'the app shows the child as excused and the rest to mark');
    check($api['counts']['unsaved'] === count($class) - 1, 'the app counts only children a teacher must mark');
    class_attendance_save($teacher, $today, [$b => ['status' => 'present']]);
    class_attendance_rest_present($teacher, $today, true);
    check($row($a, $today)['status'] === 'excused' && $row($c, $today)['status'] === null, 'one tap in the app also saves the leave, and nobody else');
    class_attendance_save($teacher, $today, [$a => ['status' => 'present']]);
    check($row($a, $today)['status'] === 'present', 'the teacher has the last word when the child turns up');
    check(class_attendance_rest_present($teacher, $day(1)) === count($class) && $row($a, $day(1))['status'] === 'excused' && $row($b, $day(1))['status'] === 'present', '"rest are present" keeps the leave');

    refused(static fn() => child_leave_cancel($leave, $b), 'already ended', "another child's leave cannot be cancelled");
    child_leave_cancel($leave, $a);
    check(child_leave_on([$a], $day(2)) === [], 'cancelled leave leaves the register alone');

    // ---- Cab ----
    $route = (int)$pdo->query('SELECT id FROM transport_routes WHERE is_active = 1 LIMIT 1')->fetchColumn();
    $trip = (int)$pdo->query("SELECT id FROM transport_trips WHERE trip_date = '$today' LIMIT 1")->fetchColumn();
    $pdo->prepare('INSERT IGNORE INTO transport_stops (route_id, student_id, stop_order) VALUES (?, ?, 1), (?, ?, 2)')->execute([$route, $a, $route, $b]);
    $pdo->prepare('INSERT INTO transport_trip_stops (trip_id, student_id, stop_order) VALUES (?, ?, 1), (?, ?, 2)')->execute([$trip, $a, $trip, $b]);
    $stop = static fn(): string => (string)$pdo->query("SELECT status FROM transport_trip_stops WHERE trip_id = $trip AND student_id = $a")->fetchColumn();
    $off = static fn(): int => (int)$pdo->query("SELECT COUNT(*) FROM transport_absences WHERE student_id = $a AND absence_date >= '$today'")->fetchColumn();
    $pdo->exec("DELETE FROM transport_absences WHERE student_id = $a");
    $leave = child_leave_create($a, $today, $day(2), '', null);
    check($stop() === 'absent' && $off() === 3, 'the cab skips the child on every day away');
    child_leave_cancel($leave, $a);
    check($stop() === 'pending' && $off() === 0, 'cancelling puts the child back on the cab');

    // ---- Messages ----
    $pdo->exec('DELETE FROM school_calendar');
    $write = static fn(array $in, int $id = 0): int => school_calendar_save($in + ['kind' => 'message', 'title' => 'Picnic', 'notes' => 'Bring a hat.'], (int)$admin['id'], $id);
    refused(static fn() => $write(['notes' => " \n "]), 'Write the message', 'an empty message is refused');
    $n = $write(['staff_only' => '1', 'starts_on' => $day(3)]);
    check($write([]) === $n, 'a double tap posts once, and a message has no date and no staff-only');
    $write(['title' => 'Other class', 'grade' => $other]);
    $write(['kind' => 'holiday', 'title' => 'Only a date', 'notes' => '', 'starts_on' => $day(4)]);
    $lid = (int)$link['id'];
    $shown = school_posts_for($grade, $lid, $today);
    check(array_column($shown, 'title') === ['Picnic'] && !$shown[0]['seen'], 'a family sees its own class, and dates without text are not messages');
    $both = $write(['kind' => 'holiday', 'title' => 'Closed', 'notes' => 'Water repair.', 'starts_on' => $day(5)]);
    check(count(school_posts_for($grade, $lid, $today)) === 2 && $row($a, $day(5))['default_status'] === 'holiday', 'one post is both a message and a holiday in the register');
    check(count(school_posts_for($grade, $lid, $day(6))) === 1, 'the message goes when its date has passed');
    school_calendar_delete($both);
    $families = parent_page_families();
    $before = school_post_reach(school_calendar_get($n), $families);
    school_posts_mark_seen($shown, $lid);
    school_posts_mark_seen($shown, $lid);
    $after = school_post_reach(school_calendar_get($n), $families);
    check(count($before['seen']) === 0 && count($after['seen']) === 1 && count($after['waiting']) === count($before['waiting']) - 1, 'opening the page counts as seen, once');
    $write(['title' => 'Picnic moved'], $n);
    check(school_posts_for($grade, $lid, $today)[0]['title'] === 'Picnic moved', 'a correction reaches the page');
    check(!str_contains(school_post_text(school_calendar_get($n)), 'parent.php'), 'the group message never carries a private link');
    $pdo->prepare('UPDATE school_calendar SET created_at = NOW() - INTERVAL 91 DAY WHERE id = ?')->execute([$n]);
    check(school_posts_for($grade, $lid, $today) === [], 'old messages leave the page');
    check(school_post_html("<b>Hi</b>\nSee https://a.in/x?p=1&q=2.") === '&lt;b&gt;Hi&lt;/b&gt;<br>' . "\n" . 'See <a href="https://a.in/x?p=1&amp;q=2" target="_blank" rel="noopener noreferrer">https://a.in/x?p=1&amp;q=2</a>.', 'message text is escaped and links work');

    // ---- What a parent reads ----
    $child = ['first_name' => 'Asha', 'grade' => $grade];
    $says = static fn(array $h, ?string $l, ?string $s, string $d = '2026-12-24'): string => parent_page_today($child, $h, $l, $s, $d)[1];
    check($says([], 'Fever', null) === 'Asha is on leave today. You told us: Fever.', 'leave is repeated back');
    check(str_contains($says(['' => 'Christmas'], null, null), 'closed today for Christmas'), 'a holiday is named');
    check($says(['' => 'Christmas'], null, 'present') === 'Asha is at school today.', 'the saved mark wins');
    check(str_contains($says([], null, null, '2026-12-27'), 'Sunday'), 'Sunday is explained');
    echo "Parent page tests passed\n";
} catch (Throwable $e) {
    // The site's own error handler would end with success, and CI would pass.
    fwrite(STDERR, $e->getMessage() . ' at ' . $e->getFile() . ':' . $e->getLine() . "\n");
    exit(1);
} finally {
    if ($pdo->inTransaction()) $pdo->rollBack();
}
