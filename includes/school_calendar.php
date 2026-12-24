<?php
/**
 * includes/school_calendar.php — what the school tells parents: messages,
 * holidays, events and parent meetings, written once at /parents.php.
 *
 * A post with a date is in the calendar, and on a holiday the class register
 * offers "Holiday" by itself. A post with text (`notes`) is a message at the
 * top of the parent page. One post can be both. It is for the whole school,
 * or for one class when `grade` is set.
 */
declare(strict_types=1);

require_once __DIR__ . '/db.php';
require_once __DIR__ . '/functions.php';

const SCHOOL_CALENDAR_KINDS = ['holiday' => 'Holiday', 'event' => 'Event', 'meeting' => 'Parent meeting'];
const SCHOOL_POST_KINDS = ['message' => 'Message'] + SCHOOL_CALENDAR_KINDS;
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
            db()->query('SELECT 1 FROM school_post_seen LIMIT 1');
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
    $stmt = db()->prepare('SELECT p.*, u.name AS author FROM school_calendar p LEFT JOIN users u ON u.id = p.created_by_user_id WHERE p.id = :id');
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
 * Write a post, or correct post $id. A correction does not become unread
 * again: write a new post when parents must look a second time.
 * @throws InvalidArgumentException with a message for the person at the form.
 */
function school_calendar_save(array $in, int $userId, int $id = 0): int
{
    $kind = (string)($in['kind'] ?? '');
    $title = trim((string)($in['title'] ?? ''));
    $notes = trim(str_replace("\r\n", "\n", (string)($in['notes'] ?? '')));
    $from = trim((string)($in['starts_on'] ?? ''));
    $to = trim((string)($in['ends_on'] ?? '')) ?: $from;
    $time = trim((string)($in['starts_at'] ?? ''));
    $grade = trim((string)($in['grade'] ?? ''));
    $staffOnly = $kind !== 'message' && !empty($in['staff_only']);
    if (!isset(SCHOOL_POST_KINDS[$kind])) throw new InvalidArgumentException('Choose message, holiday, event or parent meeting.');
    if ($title === '') throw new InvalidArgumentException('Give it a heading, such as Christmas or Sports day.');
    if (mb_strlen($title) > 120) throw new InvalidArgumentException('Keep the heading under 120 characters.');
    if (mb_strlen($notes) > 3000) throw new InvalidArgumentException('Keep the message under 3,000 characters.');
    if ($kind === 'message') {
        if ($notes === '') throw new InvalidArgumentException('Write the message.');
        $from = $to = $time = '';
    } else {
        if (!school_date_ok($from) || !school_date_ok($to)) throw new InvalidArgumentException('Choose the date.');
        if ($to < $from) throw new InvalidArgumentException('The last day is before the first day.');
        if ((new DateTimeImmutable($from))->diff(new DateTimeImmutable($to))->days >= SCHOOL_CALENDAR_MAX_DAYS) {
            throw new InvalidArgumentException('That is more than ' . SCHOOL_CALENDAR_MAX_DAYS . ' days. Check the year.');
        }
        if ($kind === 'holiday') $time = '';
        if ($time !== '' && !preg_match('/^([01]\d|2[0-3]):[0-5]\d$/D', $time)) throw new InvalidArgumentException('Choose a valid time.');
    }
    $before = $id > 0 ? school_calendar_get($id) : null;
    if ($id > 0 && !$before) throw new InvalidArgumentException('That post has already been removed.');
    // A class that was switched off later can stay on the post it was given.
    if ($grade !== '' && !in_array($grade, grade_names(), true) && $grade !== (string)($before['grade'] ?? '')) {
        throw new InvalidArgumentException('Choose a class from the list.');
    }
    $row = [
        ':kind' => $kind, ':title' => $title, ':from' => $from ?: null, ':to' => $to ?: null,
        ':time' => $time === '' ? null : $time . ':00', ':grade' => $grade === '' ? null : $grade,
        ':notes' => $notes, ':parents' => $staffOnly ? 0 : 1,
    ];
    if ($id > 0) {
        db()->prepare('UPDATE school_calendar SET kind = :kind, title = :title, starts_on = :from, ends_on = :to,
            starts_at = :time, grade = :grade, notes = :notes, for_parents = :parents, updated_at = NOW() WHERE id = :id')
            ->execute($row + [':id' => $id]);
        return $id;
    }
    // A double tap on Post must not post twice.
    $stmt = db()->prepare('SELECT id FROM school_calendar WHERE kind = :kind AND title = :title AND starts_on <=> :from AND ends_on <=> :to
        AND starts_at <=> :time AND grade <=> :grade AND notes = :notes AND for_parents = :parents AND created_at > NOW() - INTERVAL 2 MINUTE LIMIT 1');
    $stmt->execute($row);
    if ($same = $stmt->fetchColumn()) return (int)$same;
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

/** The dates, then the time when there is one. '' for a message without a date. */
function school_calendar_when(array $row): string
{
    if (!$row['starts_on']) return '';
    return school_dates_label((string)$row['starts_on'], (string)$row['ends_on'])
        . ($row['starts_at'] ? ', ' . date('g:i a', strtotime((string)$row['starts_at'])) : '');
}
