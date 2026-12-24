<?php
/**
 * includes/parent_notices.php — notices from the school to parents.
 *
 * Written at /notices.php, read on the family's private page (/parent.php).
 * MTT sends nothing by itself: an admin shares a notice on WhatsApp by hand.
 */
declare(strict_types=1);

require_once __DIR__ . '/parent_page.php';

const PARENT_NOTICE_DAYS = 90; // How long a notice stays on the parent page.

/** False only while the code is newer than the database. */
function parent_notices_ready(): bool
{
    static $ready = null;
    if ($ready === null) {
        try {
            db()->query('SELECT 1 FROM parent_notice_seen LIMIT 1');
            $ready = school_calendar_ready();
        } catch (Throwable $e) {
            log_caught($e);
            $ready = false;
        }
    }
    return $ready;
}

/**
 * Write a notice, or correct notice $id. A correction does not become unread
 * again: write a new notice when parents must look a second time.
 * @throws InvalidArgumentException with a message for the person at the form.
 */
function parent_notice_save(array $in, int $userId, int $id = 0): int
{
    $title = trim((string)($in['title'] ?? ''));
    $body = trim(str_replace("\r\n", "\n", (string)($in['body'] ?? '')));
    $grade = trim((string)($in['grade'] ?? ''));
    if ($title === '') throw new InvalidArgumentException('Give the notice a heading.');
    if ($body === '') throw new InvalidArgumentException('Write the notice.');
    if (mb_strlen($title) > 120) throw new InvalidArgumentException('Keep the heading under 120 characters.');
    if (mb_strlen($body) > 3000) throw new InvalidArgumentException('Keep the notice under 3,000 characters.');
    $before = $id > 0 ? parent_notice_get($id) : null;
    if ($id > 0 && !$before) throw new InvalidArgumentException('That notice has already been removed.');
    if ($grade !== '' && !in_array($grade, grade_names(), true) && $grade !== (string)($before['grade'] ?? '')) {
        throw new InvalidArgumentException('Choose a class from the list.');
    }
    $row = [':t' => $title, ':b' => $body, ':g' => $grade === '' ? null : $grade];
    if ($id > 0) {
        db()->prepare('UPDATE parent_notices SET title = :t, body = :b, grade = :g, updated_at = NOW() WHERE id = :id')->execute($row + [':id' => $id]);
        return $id;
    }
    // A double tap on Post must not post twice.
    $stmt = db()->prepare('SELECT id FROM parent_notices WHERE title = :t AND body = :b AND grade <=> :g AND created_at > NOW() - INTERVAL 2 MINUTE LIMIT 1');
    $stmt->execute($row);
    if ($same = $stmt->fetchColumn()) return (int)$same;
    db()->prepare('INSERT INTO parent_notices (title, body, grade, created_by_user_id) VALUES (:t, :b, :g, :u)')->execute($row + [':u' => $userId]);
    return (int)db()->lastInsertId();
}

function parent_notice_get(int $id): ?array
{
    if (!parent_notices_ready()) return null;
    $stmt = db()->prepare('SELECT n.*, u.name AS author FROM parent_notices n LEFT JOIN users u ON u.id = n.created_by_user_id WHERE n.id = :id');
    $stmt->execute([':id' => $id]);
    return $stmt->fetch() ?: null;
}

function parent_notice_delete(int $id): void
{
    db()->prepare('DELETE FROM parent_notices WHERE id = :id')->execute([':id' => $id]);
}

/** Newest first, for the staff screen. */
function parent_notices_list(int $limit = 100): array
{
    if (!parent_notices_ready()) return [];
    return db()->query('SELECT n.*, u.name AS author FROM parent_notices n LEFT JOIN users u ON u.id = n.created_by_user_id
        ORDER BY n.created_at DESC, n.id DESC LIMIT ' . $limit)->fetchAll();
}

/** Notices for one child's page, newest first, with `seen` for this family. */
function parent_notices_for(string $grade, int $linkId): array
{
    if (!parent_notices_ready()) return [];
    $stmt = db()->prepare('SELECT n.id, n.title, n.body, n.created_at, s.seen_at IS NOT NULL AS seen
        FROM parent_notices n LEFT JOIN parent_notice_seen s ON s.notice_id = n.id AND s.link_id = :l
        WHERE (n.grade IS NULL OR n.grade = :g) AND n.created_at >= NOW() - INTERVAL ' . PARENT_NOTICE_DAYS . ' DAY
        ORDER BY n.created_at DESC, n.id DESC LIMIT 30');
    $stmt->execute([':l' => $linkId, ':g' => $grade]);
    return $stmt->fetchAll();
}

function parent_notices_mark_seen(array $notices, int $linkId): void
{
    $new = array_filter($notices, static fn(array $n): bool => !$n['seen']);
    if (!$new) return;
    $stmt = db()->prepare('INSERT IGNORE INTO parent_notice_seen (notice_id, link_id) VALUES (:n, :l)');
    foreach ($new as $n) $stmt->execute([':n' => (int)$n['id'], ':l' => $linkId]);
}

/**
 * Families with a working page that a notice is for.
 * @param array $families parent_page_families()
 * @return array{seen: array, waiting: array, no_page: int}
 */
function parent_notice_reach(array $notice, array $families): array
{
    $stmt = db()->prepare('SELECT link_id FROM parent_notice_seen WHERE notice_id = :n');
    $stmt->execute([':n' => (int)$notice['id']]);
    $seen = array_flip(array_map('intval', $stmt->fetchAll(PDO::FETCH_COLUMN)));
    $out = ['seen' => [], 'waiting' => [], 'no_page' => 0];
    foreach ($families as $family) {
        if ($notice['grade'] !== null && !in_array($notice['grade'], array_column($family['children'], 'grade'), true)) continue;
        if (!$family['link']) $out['no_page']++;
        else $out[isset($seen[(int)$family['link']['id']]) ? 'seen' : 'waiting'][] = $family;
    }
    return $out;
}

/** WhatsApp text. $url is a family's private link: never put one in a group message. */
function parent_notice_text(array $notice, string $url = ''): string
{
    return '*' . str_replace('*', '', (string)$notice['title']) . "*\n\n" . $notice['body'] . "\n\n"
        . ($url !== '' ? 'Your family page: ' . $url : app_name());
}

/** Safe HTML: line breaks kept, web addresses made into links. */
function parent_notice_html(string $body): string
{
    $html = '';
    foreach (preg_split('~(https?://[^\s<>"]+)~i', $body, -1, PREG_SPLIT_DELIM_CAPTURE) as $i => $part) {
        if ($i % 2 === 0) { $html .= nl2br(e($part), false); continue; }
        $url = rtrim($part, '.,;:!?)');
        $html .= '<a href="' . e($url) . '" target="_blank" rel="noopener noreferrer">' . e($url) . '</a>' . e(substr($part, strlen($url)));
    }
    return $html;
}
