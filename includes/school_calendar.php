<?php
/**
 * includes/school_calendar.php — holidays, events and parent meetings.
 *
 * One list for staff (/calendar.php), parents (/parent.php) and the class
 * register, which offers "Holiday" by itself on a day the school is closed.
 * An entry is for the whole school, or for one class when `grade` is set.
 */
declare(strict_types=1);

require_once __DIR__ . '/db.php';
require_once __DIR__ . '/functions.php';

const SCHOOL_CALENDAR_KINDS = ['holiday' => 'Holiday', 'event' => 'Event', 'meeting' => 'Parent meeting'];
const SCHOOL_CALENDAR_MAX_DAYS = 100; // Long enough for the summer break.

function school_date_ok(string $date): bool
{
    $d = DateTimeImmutable::createFromFormat('!Y-m-d', $date);
    return $d !== false && $d->format('Y-m-d') === $date;
}

/** False only while the code is newer than the database. */
function school_calendar_ready(): bool
{
    static $ready = null;
    if ($ready === null) {
        try {
            db()->query('SELECT 1 FROM school_calendar LIMIT 1');
            db()->query('SELECT 1 FROM child_leave_requests LIMIT 1');
            $ready = true;
        } catch (Throwable $e) {
            log_caught($e);
            $ready = false;
        }
    }
    return $ready;
}

/**
 * Entries that touch the days $from to $to, soonest first.
 * $grade: only entries for the whole school or this class. null = all classes.
 */
function school_calendar_between(string $from, string $to, ?string $grade = null, bool $parentsOnly = false): array
{
    if (!school_calendar_ready()) return [];
    $sql = 'SELECT * FROM school_calendar WHERE starts_on <= :to AND ends_on >= :from';
    $args = [':to' => $to, ':from' => $from];
    if ($grade !== null) {
        $sql .= ' AND (grade IS NULL OR grade = :grade)';
        $args[':grade'] = $grade;
    }
    if ($parentsOnly) $sql .= ' AND for_parents = 1';
    $stmt = db()->prepare($sql . ' ORDER BY starts_on, starts_at IS NOT NULL, starts_at, id');
    $stmt->execute($args);
    return $stmt->fetchAll();
}

function school_calendar_get(int $id): ?array
{
    if (!school_calendar_ready()) return null;
    $stmt = db()->prepare('SELECT * FROM school_calendar WHERE id = :id');
    $stmt->execute([':id' => $id]);
    return $stmt->fetch() ?: null;
}

/** Holidays on one day: the title for the whole school under '', then per class. */
function school_holidays_on(string $date): array
{
    $out = [];
    foreach (school_calendar_between($date, $date) as $row) {
        if ($row['kind'] === 'holiday') $out[(string)($row['grade'] ?? '')] ??= (string)$row['title'];
    }
    return $out;
}

/** The holiday's name when this class is closed on this day, or null. */
function school_holiday_for(array $holidays, string $grade): ?string
{
    return $holidays[''] ?? $holidays[$grade] ?? null;
}

/**
 * Add an entry, or change entry $id.
 * @throws InvalidArgumentException with a message for the person at the form.
 */
function school_calendar_save(array $in, int $userId, int $id = 0): int
{
    $kind = (string)($in['kind'] ?? '');
    $title = trim((string)($in['title'] ?? ''));
    $from = trim((string)($in['starts_on'] ?? ''));
    $to = trim((string)($in['ends_on'] ?? '')) ?: $from;
    $time = trim((string)($in['starts_at'] ?? ''));
    $grade = trim((string)($in['grade'] ?? ''));
    if (!isset(SCHOOL_CALENDAR_KINDS[$kind])) throw new InvalidArgumentException('Choose holiday, event or parent meeting.');
    if ($title === '') throw new InvalidArgumentException('Give it a name, such as Christmas or Sports day.');
    if (!school_date_ok($from) || !school_date_ok($to)) throw new InvalidArgumentException('Choose the date.');
    if ($to < $from) throw new InvalidArgumentException('The last day is before the first day.');
    if ((new DateTimeImmutable($from))->diff(new DateTimeImmutable($to))->days >= SCHOOL_CALENDAR_MAX_DAYS) {
        throw new InvalidArgumentException('That is more than ' . SCHOOL_CALENDAR_MAX_DAYS . ' days. Check the year.');
    }
    if ($kind === 'holiday') $time = '';
    if ($time !== '' && !preg_match('/^([01]\d|2[0-3]):[0-5]\d$/D', $time)) throw new InvalidArgumentException('Choose a valid time.');
    $before = $id > 0 ? school_calendar_get($id) : null;
    if ($id > 0 && !$before) throw new InvalidArgumentException('That entry has already been removed.');
    // A class that was switched off later can stay on the entry it was given.
    if ($grade !== '' && !in_array($grade, grade_names(), true) && $grade !== (string)($before['grade'] ?? '')) {
        throw new InvalidArgumentException('Choose a class from the list.');
    }
    $row = [
        ':kind' => $kind, ':title' => mb_substr($title, 0, 120), ':from' => $from, ':to' => $to,
        ':time' => $time === '' ? null : $time . ':00', ':grade' => $grade === '' ? null : $grade,
        ':notes' => mb_substr(trim((string)($in['notes'] ?? '')), 0, 500), ':parents' => empty($in['for_parents']) ? 0 : 1,
    ];
    if ($id > 0) {
        db()->prepare('UPDATE school_calendar SET kind = :kind, title = :title, starts_on = :from, ends_on = :to,
            starts_at = :time, grade = :grade, notes = :notes, for_parents = :parents WHERE id = :id')
            ->execute($row + [':id' => $id]);
        return $id;
    }
    db()->prepare('INSERT INTO school_calendar (kind, title, starts_on, ends_on, starts_at, grade, notes, for_parents, created_by_user_id)
        VALUES (:kind, :title, :from, :to, :time, :grade, :notes, :parents, :by)')->execute($row + [':by' => $userId]);
    return (int)db()->lastInsertId();
}

function school_calendar_delete(int $id): void
{
    db()->prepare('DELETE FROM school_calendar WHERE id = :id')->execute([':id' => $id]);
}

/** "Fri 1 Jan", "Fri 1 Jan to Tue 5 Jan". Adds the year when it is not this year. */
function school_dates_label(string $from, string $to): string
{
    $label = static fn(string $d): string => date(substr($d, 0, 4) === date('Y') ? 'D j M' : 'D j M Y', strtotime($d));
    return $from === $to ? $label($from) : $label($from) . ' to ' . $label($to);
}

/** The dates, then the time when there is one. */
function school_calendar_when(array $row): string
{
    return school_dates_label((string)$row['starts_on'], (string)$row['ends_on'])
        . ($row['starts_at'] ? ', ' . date('g:i a', strtotime((string)$row['starts_at'])) : '');
}
