<?php
/**
 * includes/school_posts.php — posts as messages: who sees them, who has seen
 * them, and the text to share. Saving is in includes/school_calendar.php.
 *
 * MTT sends nothing by itself. An admin shares a post on WhatsApp by hand.
 */
declare(strict_types=1);

require_once __DIR__ . '/parent_page.php';

const SCHOOL_POST_DAYS = 90; // How long a message stays on the parent page.

/** Posts with text, newest first. For the staff screen. */
function school_posts_messages(int $limit): array
{
    if (!school_calendar_ready()) return [];
    return db()->query("SELECT * FROM school_calendar WHERE notes <> '' ORDER BY created_at DESC, id DESC LIMIT " . $limit)->fetchAll();
}

/** Messages for one child's page, newest first, with `seen` for this family. */
function school_posts_for(string $grade, int $linkId, string $today): array
{
    if (!school_calendar_ready()) return [];
    $stmt = db()->prepare("SELECT p.*, s.seen_at IS NOT NULL AS seen
        FROM school_calendar p LEFT JOIN school_post_seen s ON s.post_id = p.id AND s.link_id = :l
        WHERE p.for_parents = 1 AND p.notes <> '' AND (p.grade IS NULL OR p.grade = :g)
          AND (p.ends_on IS NULL OR p.ends_on >= :today) AND p.created_at >= NOW() - INTERVAL " . SCHOOL_POST_DAYS . ' DAY
        ORDER BY p.created_at DESC, p.id DESC LIMIT 30');
    $stmt->execute([':l' => $linkId, ':g' => $grade, ':today' => $today]);
    return $stmt->fetchAll();
}

function school_posts_mark_seen(array $posts, int $linkId): void
{
    $new = array_filter($posts, static fn(array $p): bool => !$p['seen']);
    if (!$new) return;
    $stmt = db()->prepare('INSERT IGNORE INTO school_post_seen (post_id, link_id) VALUES (:p, :l)');
    foreach ($new as $p) $stmt->execute([':p' => (int)$p['id'], ':l' => $linkId]);
}

/**
 * Families with a page that a post is for, split by whether they have seen it.
 * @param array $families parent_page_families()
 * @return array{seen: array, waiting: array}
 */
function school_post_reach(array $post, array $families): array
{
    $stmt = db()->prepare('SELECT link_id FROM school_post_seen WHERE post_id = :p');
    $stmt->execute([':p' => (int)$post['id']]);
    $seen = array_flip(array_map('intval', $stmt->fetchAll(PDO::FETCH_COLUMN)));
    $out = ['seen' => [], 'waiting' => []];
    foreach ($families as $family) {
        if (!$family['link'] || ($post['grade'] !== null && !in_array($post['grade'], array_column($family['children'], 'grade'), true))) continue;
        $out[isset($seen[(int)$family['link']['id']]) ? 'seen' : 'waiting'][] = $family;
    }
    return $out;
}

/** WhatsApp text. $url is a family's private link: never put one in a group message. */
function school_post_text(array $post, string $url = ''): string
{
    return implode("\n\n", array_filter([
        '*' . str_replace('*', '', (string)$post['title']) . '*',
        school_calendar_when($post),
        (string)$post['notes'],
        $url !== '' ? 'Your family page: ' . $url : app_name(),
    ], static fn(string $part): bool => $part !== ''));
}

/** Safe HTML: line breaks kept, web addresses made into links. */
function school_post_html(string $body): string
{
    $html = '';
    foreach (preg_split('~(https?://[^\s<>"]+)~i', $body, -1, PREG_SPLIT_DELIM_CAPTURE) as $i => $part) {
        if ($i % 2 === 0) { $html .= nl2br(e($part), false); continue; }
        $url = rtrim($part, '.,;:!?)');
        $html .= '<a href="' . e($url) . '" target="_blank" rel="noopener noreferrer">' . e($url) . '</a>' . e(substr($part, strlen($url)));
    }
    return $html;
}
