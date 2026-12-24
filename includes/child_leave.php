<?php
/**
 * includes/child_leave.php — "my child will be away", told by a parent on
 * their private page (/parent.php).
 *
 * Leave never writes to the `attendance` table. The register reads it and
 * offers Excused, with the reason as the note, until the teacher saves the
 * day. What the teacher saves always wins, because the child may turn up.
 */
declare(strict_types=1);

require_once __DIR__ . '/school_calendar.php';

const CHILD_LEAVE_MAX_DAYS = 60;
const CHILD_LEAVE_PER_DAY = 10;            // Requests for one child in one day.
const CHILD_LEAVE_CAB_NOTE = 'On leave';   // Starts the reason on cab days we switch off.

/** Children away on a day: [student id => reason]. The reason can be ''. */
function child_leave_on(array $studentIds, string $date): array
{
    $ids = array_values(array_unique(array_map('intval', $studentIds)));
    if (!$ids || !school_calendar_ready()) return [];
    $stmt = db()->prepare('SELECT student_id, reason FROM child_leave_requests
        WHERE cancelled_at IS NULL AND starts_on <= ? AND ends_on >= ?
          AND student_id IN (' . implode(',', array_fill(0, count($ids), '?')) . ') ORDER BY id');
    $stmt->execute(array_merge([$date, $date], $ids));
    $out = [];
    foreach ($stmt->fetchAll() as $row) $out[(int)$row['student_id']] = (string)$row['reason'];
    return $out;
}

/**
 * What the register should offer for each child before a teacher saves the day.
 * Needs `id` and `grade` on every row. Adds `holiday` (name or null),
 * `leave_reason` (text or null), `default_status` and `default_note`.
 */
function attendance_with_defaults(array $rows, string $date): array
{
    if (!$rows) return [];
    $holidays = school_holidays_on($date);
    $away = child_leave_on(array_column($rows, 'id'), $date);
    foreach ($rows as &$row) {
        $row['holiday'] = school_holiday_for($holidays, (string)$row['grade']);
        $row['leave_reason'] = $away[(int)$row['id']] ?? null;
        $row['default_status'] = 'present';
        $row['default_note'] = '';
        if ($row['holiday'] !== null) {
            $row['default_status'] = 'holiday';
            $row['default_note'] = $row['holiday'];
        } elseif ($row['leave_reason'] !== null) {
            $row['default_status'] = 'excused';
            $row['default_note'] = child_leave_note($row['leave_reason']);
        }
    }
    unset($row);
    return $rows;
}

function child_leave_note(string $reason): string
{
    return $reason === '' ? 'Parent told us' : 'Parent told us: ' . $reason;
}

/** Leave that has not ended yet, soonest first. $studentIds null = every child. */
function child_leave_upcoming(?array $studentIds, string $from, ?string $to = null): array
{
    if ($studentIds === [] || !school_calendar_ready()) return [];
    $sql = 'SELECT l.*, s.first_name, s.last_name, s.grade FROM child_leave_requests l
        JOIN students s ON s.id = l.student_id
        WHERE l.cancelled_at IS NULL AND l.ends_on >= ? AND COALESCE(s.is_active, 1) = 1';
    $args = [$from];
    if ($to !== null) {
        $sql .= ' AND l.starts_on <= ?';
        $args[] = $to;
    }
    if ($studentIds !== null) {
        $sql .= ' AND l.student_id IN (' . implode(',', array_fill(0, count($studentIds), '?')) . ')';
        $args = array_merge($args, array_map('intval', array_values($studentIds)));
    }
    $stmt = db()->prepare($sql . ' ORDER BY l.starts_on, s.first_name, l.id');
    $stmt->execute($args);
    return $stmt->fetchAll();
}

/**
 * Save leave a parent sent, take the child off the cab for those days, and
 * tell the class teacher and the admins.
 * @throws InvalidArgumentException with a message for the parent.
 */
function child_leave_create(int $studentId, string $from, string $to, string $reason, ?int $linkId, ?string $today = null): int
{
    $today ??= date('Y-m-d');
    $to = $to === '' ? $from : $to;
    $reason = mb_substr(trim((string)preg_replace('/\s+/u', ' ', $reason)), 0, 200);
    if (!school_date_ok($from) || !school_date_ok($to)) throw new InvalidArgumentException('Please choose the dates.');
    if ($from < $today) throw new InvalidArgumentException('The first day is in the past. Please message the school about earlier days.');
    if ($to < $from) throw new InvalidArgumentException('The last day is before the first day.');
    if ((new DateTimeImmutable($from))->diff(new DateTimeImmutable($to))->days >= CHILD_LEAVE_MAX_DAYS) {
        throw new InvalidArgumentException('For more than ' . CHILD_LEAVE_MAX_DAYS . ' days, please message the school.');
    }
    if ($from > (new DateTimeImmutable($today))->modify('+1 year')->format('Y-m-d')) throw new InvalidArgumentException('That date is too far away. Check the year.');

    $pdo = db();
    $own = !$pdo->inTransaction();
    if ($own) $pdo->beginTransaction();
    try {
        // Lock the child, so that a double tap cannot save the same days twice.
        $stmt = $pdo->prepare('SELECT id, first_name, grade, teacher_id FROM students WHERE id = :id FOR UPDATE');
        $stmt->execute([':id' => $studentId]);
        $child = $stmt->fetch();
        if (!$child) throw new InvalidArgumentException('This page is not active any more.');
        $stmt = $pdo->prepare('SELECT starts_on, ends_on FROM child_leave_requests
            WHERE student_id = :s AND cancelled_at IS NULL AND starts_on <= :to AND ends_on >= :from ORDER BY starts_on LIMIT 1');
        $stmt->execute([':s' => $studentId, ':to' => $to, ':from' => $from]);
        if ($same = $stmt->fetch()) {
            throw new InvalidArgumentException('You have already told us about ' . school_dates_label($same['starts_on'], $same['ends_on'])
                . '. Cancel that first if the dates have changed.');
        }
        $stmt = $pdo->prepare('SELECT COUNT(*) FROM child_leave_requests WHERE student_id = :s AND created_at >= :day');
        $stmt->execute([':s' => $studentId, ':day' => $today . ' 00:00:00']);
        if ((int)$stmt->fetchColumn() >= CHILD_LEAVE_PER_DAY) throw new InvalidArgumentException('That is a lot of changes for one day. Please message the school.');
        $pdo->prepare('INSERT INTO child_leave_requests (student_id, link_id, starts_on, ends_on, reason) VALUES (:s, :l, :f, :t, :r)')
            ->execute([':s' => $studentId, ':l' => $linkId, ':f' => $from, ':t' => $to, ':r' => $reason]);
        $id = (int)$pdo->lastInsertId();
        if ($own) $pdo->commit();
    } catch (Throwable $e) {
        if ($own) $pdo->rollBack();
        throw $e;
    }
    child_leave_cab_off($studentId, $from, $to, $reason, $today);
    child_leave_tell_staff($child, $child['first_name'] . ' will be away ' . school_dates_label($from, $to), $reason, $from === $today);
    return $id;
}

/** Cancel leave. Days that have already passed stay as they were. */
function child_leave_cancel(int $leaveId, int $studentId, ?string $today = null): void
{
    $today ??= date('Y-m-d');
    $stmt = db()->prepare('SELECT l.*, s.first_name, s.teacher_id FROM child_leave_requests l JOIN students s ON s.id = l.student_id
        WHERE l.id = :id AND l.student_id = :s AND l.cancelled_at IS NULL AND l.ends_on >= :today');
    $stmt->execute([':id' => $leaveId, ':s' => $studentId, ':today' => $today]);
    $leave = $stmt->fetch();
    if (!$leave) throw new InvalidArgumentException('That leave has already ended or was cancelled.');
    if ($leave['starts_on'] < $today) {
        db()->prepare('UPDATE child_leave_requests SET ends_on = :d WHERE id = :id')
            ->execute([':d' => date('Y-m-d', strtotime($today . ' -1 day')), ':id' => $leaveId]);
    } else {
        db()->prepare('UPDATE child_leave_requests SET cancelled_at = NOW() WHERE id = :id')->execute([':id' => $leaveId]);
    }
    child_leave_cab_on($studentId, max($today, (string)$leave['starts_on']), (string)$leave['ends_on'], $today);
    child_leave_tell_staff($leave, $leave['first_name'] . ' is coming after all',
        'Leave for ' . school_dates_label($leave['starts_on'], $leave['ends_on']) . ' was cancelled.', $leave['starts_on'] <= $today);
}

function child_leave_tell_staff(array $child, string $title, string $body, bool $forToday): void
{
    try {
        require_once __DIR__ . '/notify.php';
        $link = $forToday ? '/students/attendance.php' : '/calendar.php#children-away';
        $teacher = (int)($child['teacher_id'] ?? 0);
        $stmt = db()->prepare("SELECT id FROM users WHERE active = 1 AND (role = 'admin' OR id = :t)");
        $stmt->execute([':t' => $teacher]);
        notify(array_map('intval', $stmt->fetchAll(PDO::FETCH_COLUMN)), 'attendance', 'child_leave', $title, $body, $link, false);
    } catch (Throwable $e) { log_caught($e); /* The leave itself is saved. */ }
}

/** Does the child have a stop on a cab route that is running? */
function child_leave_rides_cab(int $studentId): bool
{
    $stmt = db()->prepare('SELECT 1 FROM transport_stops ts JOIN transport_routes r ON r.id = ts.route_id AND r.is_active = 1
        WHERE ts.student_id = :s LIMIT 1');
    $stmt->execute([':s' => $studentId]);
    return (bool)$stmt->fetchColumn();
}

/** The cab does not wait for a child on leave. */
function child_leave_cab_off(int $studentId, string $from, string $to, string $reason, string $today): void
{
    try {
        require_once __DIR__ . '/transport.php';
        if (!child_leave_rides_cab($studentId)) return;
        // A day the parent had already changed on the cab page is left alone,
        // except that the whole day is now off.
        $stmt = db()->prepare("INSERT INTO transport_absences (student_id, absence_date, scope, reason) VALUES (:s, :d, 'both', :r)
            ON DUPLICATE KEY UPDATE scope = 'both'");
        $note = mb_substr(CHILD_LEAVE_CAB_NOTE . ($reason === '' ? '' : ': ' . $reason), 0, 200);
        for ($day = $from; $day <= $to; $day = date('Y-m-d', strtotime($day . ' +1 day'))) {
            $stmt->execute([':s' => $studentId, ':d' => $day, ':r' => $note]);
        }
        if ($from <= $today && $today <= $to) transport_mark_absent_today($studentId, $today, 'both');
    } catch (Throwable $e) { log_caught($e); }
}

/** Put the child back on the cab, unless the trip has already finished. */
function child_leave_cab_on(int $studentId, string $from, string $to, string $today): void
{
    try {
        $gone = db()->prepare("DELETE FROM transport_absences WHERE student_id = :s AND absence_date BETWEEN :f AND :t
            AND reason LIKE '" . CHILD_LEAVE_CAB_NOTE . "%'");
        $gone->execute([':s' => $studentId, ':f' => $from, ':t' => $to]);
        if ($gone->rowCount() === 0 || $from > $today) return;
        // marked_by_user_id is empty when a parent, not the driver, said "not riding".
        db()->prepare("UPDATE transport_trip_stops ts JOIN transport_trips t ON t.id = ts.trip_id
            SET ts.status = 'pending', ts.done_at = NULL
            WHERE ts.student_id = :s AND t.trip_date = :d AND t.status IN ('scheduled', 'running')
              AND ts.status = 'absent' AND ts.marked_by_user_id IS NULL")->execute([':s' => $studentId, ':d' => $today]);
    } catch (Throwable $e) { log_caught($e); }
}
