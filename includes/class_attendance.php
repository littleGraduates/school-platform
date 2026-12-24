<?php
/**
 * includes/class_attendance.php — "my class" attendance, shared by My Day
 * (today.php) and the app's Today screen (api/v1/today.php,
 * api/v1/class/attendance.php), so the website and the app always agree.
 *
 * "My class" = active, enrolled students whose teacher_id is the user.
 * Writes follow the same rule as students/attendance.php: admins and Students
 * module users may mark any active child; everyone else only their own class.
 */
declare(strict_types=1);

require_once __DIR__ . '/auth.php';
require_once __DIR__ . '/functions.php';
require_once __DIR__ . '/child_leave.php';

const CLASS_ATTENDANCE_STATUSES = ['present', 'absent', 'late', 'excused', 'holiday'];

/** Can this user open the attendance page at all (My Day / students/attendance.php)? */
function class_attendance_can_open(array $user): bool
{
    return ($user['role'] ?? '') === 'admin'
        || user_has_module($user, 'students')
        || user_has_module($user, 'montessori');
}

/** May this user mark children outside their own class (e.g. a subteacher covering)? */
function class_attendance_can_mark_any(array $user): bool
{
    return ($user['role'] ?? '') === 'admin' || user_has_module($user, 'students');
}

/**
 * Students assigned to the user, with the day's mark (status null = not saved
 * yet) and what to offer until it is: see attendance_with_defaults().
 */
function class_attendance_my_class(int $userId, string $date): array
{
    $stmt = db()->prepare("
        SELECT s.id, s.first_name, s.last_name, s.grade, s.dob,
               a.status, a.notes
        FROM students s
        LEFT JOIN attendance a ON a.student_id = s.id AND a.attendance_date = :d
        WHERE COALESCE(s.is_active, 1) = 1
          AND COALESCE(s.enrollment_status, 'enrolled') = 'enrolled'
          AND s.teacher_id = :uid
        ORDER BY " . grade_sql_order('s.grade') . ", s.first_name, s.last_name
    ");
    $stmt->execute([':d' => $date, ':uid' => $userId]);
    return attendance_with_defaults($stmt->fetchAll(), $date);
}

/** The saved mark, or Holiday or Excused when the school already knows. Null = a teacher must say. */
function class_attendance_known_status(array $row): ?string
{
    if (($row['status'] ?? '') !== '') return (string)$row['status'];
    $default = $row['default_status'] ?? 'present';
    return $default === 'present' ? null : $default;
}

/** Counts for a class list from class_attendance_my_class(). */
function class_attendance_counts(array $rows): array
{
    $c = ['total' => count($rows), 'unsaved' => 0, 'present' => 0, 'absent' => 0, 'other' => 0];
    foreach ($rows as $r) {
        $st = class_attendance_known_status($r);
        if ($st === null) $c['unsaved']++;
        elseif ($st === 'present' || $st === 'late') $c['present']++;
        elseif ($st === 'absent') $c['absent']++;
        else $c['other']++;
    }
    return $c;
}

/** Children in the user's class not yet assessed this month (montessori module). */
function class_attendance_pending_assessments(array $user): int
{
    if (!user_has_module($user, 'montessori')) return 0;
    try {
        $stmt = db()->prepare("
            SELECT COUNT(*) FROM students s
            WHERE s.teacher_id = :u
              AND COALESCE(s.is_active, 1) = 1
              AND COALESCE(s.enrollment_status, 'enrolled') = 'enrolled'
              AND NOT EXISTS (
                  SELECT 1 FROM evaluation_cards e
                  WHERE e.student_id = s.id AND e.month_year = :m AND e.teacher_id = :u2
              )
        ");
        $stmt->execute([':u' => (int)$user['id'], ':m' => current_month_year(), ':u2' => (int)$user['id']]);
        return (int)$stmt->fetchColumn();
    } catch (Throwable $e) {
        return 0;
    }
}

/**
 * Save marks. $marks = [student_id => ['status' => ..., 'notes' => ?string]].
 * A notes key that is absent keeps the saved note. Validates the whole batch
 * first, so a request that includes a child the user may not mark saves nothing.
 *
 * @throws InvalidArgumentException on a bad status or a child outside the user's reach.
 */
function class_attendance_save(array $user, string $date, array $marks): int
{
    if (!preg_match('/^\d{4}-\d{2}-\d{2}$/D', $date)) throw new InvalidArgumentException('Invalid date.');
    $pdo = db();
    $any = class_attendance_can_mark_any($user);
    $allowed = $pdo->prepare('SELECT id FROM students WHERE id = :sid AND COALESCE(is_active, 1) = 1'
        . ($any ? '' : ' AND teacher_id = :uid'));
    $clean = [];
    foreach ($marks as $sid => $m) {
        $sid = (int)$sid;
        $status = is_array($m) ? (string)($m['status'] ?? '') : '';
        if ($sid <= 0 || !in_array($status, CLASS_ATTENDANCE_STATUSES, true)) {
            throw new InvalidArgumentException('Pick present, absent, late, excused or holiday.');
        }
        $params = [':sid' => $sid];
        if (!$any) $params[':uid'] = (int)$user['id'];
        $allowed->execute($params);
        if (!$allowed->fetchColumn()) {
            throw new InvalidArgumentException('Attendance can only be marked for children in your class.');
        }
        $notes = array_key_exists('notes', $m) ? trim((string)$m['notes']) : null;
        $clean[$sid] = ['status' => $status, 'notes' => $notes, 'keep_notes' => !array_key_exists('notes', $m)];
    }
    if (!$clean) return 0;
    $own = !$pdo->inTransaction();
    if ($own) $pdo->beginTransaction();
    try {
        $ins = $pdo->prepare("
            INSERT INTO attendance (student_id, attendance_date, status, notes, marked_by_user_id)
            VALUES (:sid, :d, :s, :n, :u)
            ON DUPLICATE KEY UPDATE
                status            = VALUES(status),
                notes             = IF(:keep = 1, notes, VALUES(notes)),
                marked_by_user_id = VALUES(marked_by_user_id)
        ");
        foreach ($clean as $sid => $m) {
            $ins->execute([
                ':sid' => $sid, ':d' => $date, ':s' => $m['status'],
                ':n' => ($m['notes'] === null || $m['notes'] === '') ? null : mb_substr($m['notes'], 0, 255),
                ':u' => (int)$user['id'], ':keep' => $m['keep_notes'] ? 1 : 0,
            ]);
        }
        if ($own) $pdo->commit();
    } catch (Throwable $e) {
        if ($own) $pdo->rollBack();
        throw $e;
    }
    return count($clean);
}

/**
 * Mark every child in my class who has no mark yet as present, or as excused
 * or on holiday when the school already knows. Existing marks are left alone.
 */
function class_attendance_rest_present(array $user, string $date, bool $onlyKnown = false): int
{
    $marks = [];
    foreach (class_attendance_my_class((int)$user['id'], $date) as $r) {
        if (($r['status'] ?? '') !== '' || ($onlyKnown && $r['default_status'] === 'present')) continue;
        $marks[(int)$r['id']] = ['status' => $r['default_status'], 'notes' => $r['default_note']];
    }
    return class_attendance_save($user, $date, $marks);
}

/**
 * One bell notification a day when a class teacher still has unmarked children
 * after 11:00. Sundays and school holidays are skipped. Best effort:
 * a failure is logged and never blocks the page that called it.
 *
 * @return bool Whether a reminder was created.
 */
function class_attendance_remind(array $user, DateTimeImmutable $now): bool
{
    if ((int)$now->format('G') < 11 || $now->format('N') === '7' || !class_attendance_can_open($user)) return false;
    try {
        $uid = (int)$user['id'];
        $today = $now->format('Y-m-d');
        $sent = db()->prepare("SELECT 1 FROM notifications
            WHERE user_id = :uid AND event_type = 'attendance_reminder'
              AND created_at >= :today AND created_at < :tomorrow
            LIMIT 1");
        $sent->execute([':uid' => $uid, ':today' => $today, ':tomorrow' => $now->modify('+1 day')->format('Y-m-d')]);
        if ($sent->fetchColumn()) return false;

        $missing = class_attendance_counts(class_attendance_my_class($uid, $today))['unsaved'];
        if ($missing === 0) return false;
        require_once __DIR__ . '/notify.php';
        notify(
            $uid, 'attendance', 'attendance_reminder',
            $missing . ' ' . ($missing === 1 ? 'child still needs' : 'children still need') . ' attendance for today',
            'Tap to mark them now.',
            '/students/attendance.php',
            false  // a soft nudge: bell only, no email
        );
        return true;
    } catch (Throwable $e) {
        error_log('Attendance reminder failed: ' . $e->getMessage());
        return false;
    }
}
