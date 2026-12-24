<?php
/**
 * parent.php — PUBLIC, NO LOGIN. A family's private page.
 *
 *   GET  ?t=TOKEN[&c=2][&m=2026-11]  one child, by place in the family
 *   POST op=leave   t, child, starts_on, ends_on, why, more
 *   POST op=cancel  t, child, leave
 *
 * The token is the only key (see includes/parent_page.php). An unknown or
 * switched-off link always gets the same page, so links cannot be guessed at.
 */
declare(strict_types=1);

require_once __DIR__ . '/includes/auth.php';
require_once __DIR__ . '/includes/functions.php';
require_once __DIR__ . '/includes/parent_page.php';
require_once __DIR__ . '/includes/school_posts.php';

header('Cache-Control: no-store, private');
header('Referrer-Policy: no-referrer');
header('X-Robots-Tag: noindex, nofollow');
header('X-Content-Type-Options: nosniff');

const LEAVE_REASONS = ['Not well', 'Travelling', 'Family function', 'Doctor visit', 'Other'];

$isPost = ($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST';
$text = static function (string $key) use ($isPost): string {
    $value = ($isPost ? $_POST : $_GET)[$key] ?? '';
    return is_string($value) ? trim($value) : '';
};
$token = $text('t');
$children = parent_page_open($token);
// Links use the child's place in the family. Forms send the child itself, so
// that leave cannot land on a sibling if the family changed in between.
$pick = $isPost ? (int)array_search((int)$text('child'), array_column($children, 'id')) + 1 : max(1, (int)$text('c'));
if (!isset($children[$pick - 1])) $pick = 1;
$child = $children[$pick - 1] ?? null;
if ($isPost && $child && (int)$child['id'] !== (int)$text('child')) $child = null;
$school = app_name();
$today = date('Y-m-d');
$error = '';
$form = ['starts_on' => $today, 'ends_on' => '', 'why' => '', 'more' => ''];

if (!$child) http_response_code(404);
elseif ($isPost) {
    $sid = (int)$child['id'];
    $back = '/parent.php?t=' . $token . ($pick > 1 ? '&c=' . $pick : '');
    try {
        if ($text('op') === 'cancel') {
            child_leave_cancel((int)$text('leave'), $sid);
            redirect($back . '&done=cancelled#away');
        }
        foreach ($form as $key => $_) $form[$key] = $text($key);
        $why = in_array($form['why'], LEAVE_REASONS, true) && $form['why'] !== 'Other' ? $form['why'] : '';
        child_leave_create($sid, $form['starts_on'], $form['ends_on'],
            implode('. ', array_filter([$why, $form['more']], static fn(string $s): bool => $s !== '')), (int)$child['link_id']);
        redirect($back . '&done=sent#away');
    } catch (InvalidArgumentException $e) {
        $error = $e->getMessage();
    } catch (Throwable $e) {
        log_caught($e);
        $error = 'Sorry, that was not saved. Please try again, or message the school.';
    }
}

if ($child) {
    $sid = (int)$child['id'];
    $grade = (string)$child['grade'];
    $name = (string)$child['first_name'];
    $thisMonth = date('Y-m');
    $month = $text('m');
    if (!preg_match('/^20\d{2}-(0[1-9]|1[0-2])$/D', $month) || $month > $thisMonth) $month = $thisMonth;
    $link = static fn(array $more = []): string => '/parent.php?' . http_build_query(['t' => $token] + ($pick > 1 ? ['c' => $pick] : []) + $more);

    $attendance = parent_page_attendance($sid, $month);
    $todayMark = $month === $thisMonth ? ($attendance['days'][$today] ?? null) : (parent_page_attendance($sid, $thisMonth)['days'][$today] ?? null);
    [$tone, $sentence] = parent_page_today($child, school_holidays_on($today), child_leave_on([$sid], $today)[$sid] ?? null, $todayMark, $today);
    $leaves = child_leave_upcoming([$sid], $today);
    $coming = school_calendar_between($today, date('Y-m-d', strtotime($today . ' +90 days')), $grade, true);
    $cab = parent_page_cab($sid);
    $report = parent_page_report($sid);
    // Marked as seen now, but still shown as new this once.
    $notices = school_posts_for($grade, (int)$child['link_id'], $today);
    if (parent_page_is_parent()) school_posts_mark_seen($notices, (int)$child['link_id']);
    $fees = parent_page_fees($sid, $today);
    $whatsapp = transport_wa_link(parent_page_whatsapp(), 'Hello, this is about ' . trim($name . ' ' . $child['last_name']) . ' (' . $grade . '). ');

    // Days of the month shown: what was marked, then school holidays.
    $first = $month . '-01';
    $last = date('Y-m-t', strtotime($first));
    $dayKinds = [];
    foreach (school_calendar_between($first, $last, $grade, true) as $row) {
        if ($row['kind'] !== 'holiday') continue;
        for ($d = max($first, (string)$row['starts_on']); $d <= min($last, (string)$row['ends_on']); $d = date('Y-m-d', strtotime($d . ' +1 day'))) $dayKinds[$d] = 'holiday';
    }
    $dayKinds = $attendance['days'] + $dayKinds;
    $dayWords = ['present' => 'Present', 'late' => 'Late', 'absent' => 'Absent', 'excused' => 'On leave', 'holiday' => 'Holiday'];
    $rupees = static fn(int $paise): string => fa_rupees($paise);
    $done = ['sent' => 'Thank you. The school knows, and ' . $name . "'s teacher has been told.",
        'cancelled' => 'That leave is cancelled. We look forward to seeing ' . $name . '.'][$text('done')] ?? '';
}
?>
<!doctype html>
<html lang="en">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1, viewport-fit=cover">
<meta name="robots" content="noindex, nofollow">
<meta name="referrer" content="no-referrer">
<meta name="format-detection" content="telephone=no">
<title><?= $child ? e($name) . ' · ' : '' ?><?= e($school) ?></title>
<link rel="icon" href="/assets/img/logo.png">
<link rel="stylesheet" href="/assets/css/parent.css?v=<?= (int)@filemtime(__DIR__ . '/assets/css/parent.css') ?>">
</head>
<body>
<main>
<header class="pp-school"><img src="/assets/img/logo.png" alt="" width="36" height="36"><span><?= e($school) ?></span></header>
<?php if (!$child): ?>
<section class="pp-card pp-off">
    <h1>This link isn't active</h1>
    <p>It may have been replaced by a newer one. Please ask the school to send you your family's link again.</p>
</section>
<?php else: ?>
<?php if (count($children) > 1): ?>
<nav class="pp-children" aria-label="Your children">
    <?php foreach ($children as $i => $c): ?><a href="/parent.php?t=<?= e($token) ?><?= $i ? '&amp;c=' . ($i + 1) : '' ?>"<?= $i === $pick - 1 ? ' aria-current="page"' : '' ?>><?= e($c['first_name']) ?></a><?php endforeach; ?>
</nav>
<?php endif; ?>

<section class="pp-hero">
    <p><?= e(date('l, j F')) ?></p>
    <h1><?= e($name) ?></h1>
    <p class="pp-class"><?= e(trim($grade . ' ' . (string)$child['section'])) ?></p>
    <p class="pp-today pp-tone-<?= e($tone) ?>"><?= e($sentence) ?></p>
</section>

<?php if ($notices): ?>
<section class="pp-card" id="notices">
    <h2>From the school</h2>
    <?php $showNotice = static function (array $n): void { ?>
    <article class="pp-notice"><h3><?= e($n['title']) ?><?php if (!$n['seen']): ?> <em class="pp-tag pp-tag-new">New</em><?php endif; ?></h3><small><?= $n['starts_on'] ? e(SCHOOL_POST_KINDS[$n['kind']] . ', ' . school_calendar_when($n)) : e(date('D j M', strtotime($n['created_at']))) ?></small><div><?= school_post_html((string)$n['notes']) ?></div></article>
    <?php };
    // Everything new is open. Otherwise the latest one is, and the rest fold away.
    $fresh = max(1, count(array_filter($notices, static fn(array $n): bool => !$n['seen'])));
    usort($notices, static fn(array $a, array $b): int => $a['seen'] <=> $b['seen']);
    foreach (array_slice($notices, 0, $fresh) as $n) $showNotice($n);
    if ($older = array_slice($notices, $fresh)): ?>
    <details><summary class="pp-more">Older notices (<?= count($older) ?>)</summary><?php foreach ($older as $n) $showNotice($n); ?></details>
    <?php endif; ?>
</section>
<?php endif; ?>

<section class="<?= $leaves || $done !== '' ? 'pp-card' : 'pp-away' ?>" id="away">
    <?php if ($leaves || $done !== ''): ?><h2>Days away</h2><?php endif; ?>
    <?php if ($done !== ''): ?><p class="pp-note pp-tone-good" role="status"><?= e($done) ?></p><?php endif; ?>
    <?php if ($leaves): ?>
    <ul class="pp-list">
        <?php foreach ($leaves as $leave): ?>
        <li>
            <div><strong><?= e(school_dates_label((string)$leave['starts_on'], (string)$leave['ends_on'])) ?></strong><span><?= e($leave['reason'] !== '' ? $leave['reason'] : 'The school has been told') ?></span></div>
            <form method="post" action="/parent.php">
                <input type="hidden" name="t" value="<?= e($token) ?>"><input type="hidden" name="child" value="<?= $sid ?>">
                <input type="hidden" name="op" value="cancel"><input type="hidden" name="leave" value="<?= (int)$leave['id'] ?>">
                <button class="pp-quiet" type="submit" aria-label="Cancel leave for <?= e(school_dates_label((string)$leave['starts_on'], (string)$leave['ends_on'])) ?>">Cancel</button>
            </form>
        </li>
        <?php endforeach; ?>
    </ul>
    <?php endif; ?>
    <details<?= $error !== '' ? ' open' : '' ?>>
        <summary class="pp-button<?= $leaves ? ' pp-second' : '' ?>"><?= $leaves ? 'Add more days' : e($name) . ' will be away' ?></summary>
        <form method="post" action="/parent.php#away" class="pp-form">
            <?php if ($error !== ''): ?><p class="pp-note pp-tone-warn" role="alert"><?= e($error) ?></p><?php endif; ?>
            <input type="hidden" name="t" value="<?= e($token) ?>"><input type="hidden" name="child" value="<?= $sid ?>"><input type="hidden" name="op" value="leave">
            <div class="pp-two">
                <label>First day away<input type="date" name="starts_on" required min="<?= e($today) ?>" value="<?= e($form['starts_on']) ?>"></label>
                <label>Last day away<input type="date" name="ends_on" min="<?= e($today) ?>" value="<?= e($form['ends_on']) ?>"></label>
            </div>
            <p class="pp-hint">Leave the last day empty if it is only one day.</p>
            <fieldset><legend>Why?</legend><div class="pp-chips">
                <?php foreach (LEAVE_REASONS as $why): ?><label><input type="radio" name="why" value="<?= e($why) ?>"<?= $form['why'] === $why ? ' checked' : '' ?>><span><?= e($why) ?></span></label><?php endforeach; ?>
            </div></fieldset>
            <label>Anything else we should know? (optional)<input type="text" name="more" maxlength="160" value="<?= e($form['more']) ?>"></label>
            <?php if ($cab): ?><p class="pp-hint">We will also tell the cab.</p><?php endif; ?>
            <button class="pp-button" type="submit">Send to the school</button>
        </form>
    </details>
</section>

<?php if ($cab): $row = '<h2>School cab</h2><span>' . e($cab['phrase']) . '</span>'; ?>
<?= $cab['url'] ? '<a class="pp-card pp-row pp-wrap" href="' . e($cab['url']) . '">' . $row . '</a>' : '<div class="pp-card pp-row pp-wrap pp-still">' . $row . '</div>' ?>

<?php endif; ?>
<details class="pp-card pp-fold" id="attendance"<?= $text('m') !== '' ? ' open' : '' ?>>
    <summary><h2>Attendance</h2><span><?= $attendance['recorded'] ? $attendance['attended'] . ' of ' . $attendance['recorded'] . ' days' : 'Nothing marked yet' ?></span></summary>
    <div class="pp-head">
        <nav aria-label="Month">
            <a href="<?= e($link(['m' => date('Y-m', strtotime($first . ' -1 month'))])) ?>#attendance" aria-label="Month before">‹</a>
            <span><?= e(date('F Y', strtotime($first))) ?></span>
            <?php if ($month < $thisMonth): ?><a href="<?= e($link(['m' => date('Y-m', strtotime($first . ' +1 month'))])) ?>#attendance" aria-label="Month after">›</a><?php else: ?><i></i><?php endif; ?>
        </nav>
    </div>
    <p><?= $attendance['recorded'] ? 'At school on ' . $attendance['attended'] . ' of ' . $attendance['recorded'] . ' school ' . ($attendance['recorded'] === 1 ? 'day' : 'days') . ' marked.' : 'Nothing has been marked for this month.' ?></p>
    <table class="pp-month">
        <thead><tr><?php foreach (['Mon', 'Tue', 'Wed', 'Thu', 'Fri', 'Sat', 'Sun'] as $w): ?><th scope="col"><?= $w ?></th><?php endforeach; ?></tr></thead>
        <tbody>
        <?php $day = 2 - (int)date('N', strtotime($first)); $count = (int)date('t', strtotime($first));
        while ($day <= $count): ?><tr><?php for ($w = 1; $w <= 7; $w++, $day++): $d = $month . '-' . sprintf('%02d', $day); $kind = $dayKinds[$d] ?? ''; ?>
            <?php if ($day < 1 || $day > $count): ?><td></td><?php else: ?><td><span class="<?= $kind !== '' ? 'pp-day-' . e($kind) : '' ?><?= $d === $today ? ' pp-is-today' : '' ?>"<?= $kind !== '' ? ' title="' . e($dayWords[$kind]) . '"' : '' ?>><?= $day ?><?php if ($kind !== ''): ?><b class="pp-sr"> <?= e($dayWords[$kind]) ?></b><?php endif; ?></span></td><?php endif; ?>
        <?php endfor; ?></tr><?php endwhile; ?>
        </tbody>
    </table>
    <ul class="pp-key" aria-hidden="true"><?php foreach ($dayWords as $kind => $word): if (!in_array($kind, $dayKinds, true)) continue; ?><li><i class="pp-day-<?= e($kind) ?>"></i><?= e($word) ?></li><?php endforeach; ?></ul>
</details>
<details class="pp-card pp-fold">
    <summary><h2>School dates</h2><span><?= $coming ? e($coming[0]['title'] . ', ' . school_calendar_when($coming[0])) : 'Nothing planned yet' ?></span></summary>
    <?php if ($coming): ?>
    <ul class="pp-list">
        <?php foreach ($coming as $row): ?><li><div><strong><?= e($row['title']) ?></strong><span><?= e(school_calendar_when($row)) ?></span></div><em class="pp-tag pp-tag-<?= e($row['kind']) ?>"><?= e(SCHOOL_CALENDAR_KINDS[$row['kind']]) ?></em></li><?php endforeach; ?>
    </ul>
    <?php else: ?><p>No holidays or events in the next three months yet.</p><?php endif; ?>
</details>
<?php if ($report): ?><a class="pp-card pp-row" href="<?= e($report) ?>"><h2>Progress report</h2><span>Open</span></a><?php endif; ?>
<?php if ($fees): ?>
<details class="pp-card pp-fold">
    <summary><h2>Fees</h2><span><?= $fees['due'] > 0 ? e($rupees($fees['due'])) . ' to pay' : 'Nothing to pay' ?></span></summary>
    <?php if ($fees['due'] > 0): ?>
    <p class="pp-amount"><?= e($rupees($fees['due'])) ?> <small>to pay</small></p>
    <?php if ($fees['overdue'] > 0): ?><p class="pp-note pp-tone-warn"><?= e($rupees($fees['overdue'])) ?> of this is past its due date.</p><?php endif; ?>
    <?php else: ?><p>Nothing to pay right now. Thank you.</p><?php endif; ?>
    <?php if ($fees['receipts']): ?>
    <h3>Receipts</h3>
    <ul class="pp-list">
        <?php foreach ($fees['receipts'] as $r): ?><li><div><strong><?= e($rupees(abs($r['amount']))) ?><?= $r['amount'] < 0 ? ' refunded' : '' ?></strong><span><?= e(date('j M Y', strtotime($r['date']))) ?></span></div><a class="pp-link" href="<?= e($r['url']) ?>" target="_blank" rel="noopener noreferrer" aria-label="Receipt for <?= e(date('j M Y', strtotime($r['date']))) ?>">Receipt</a></li><?php endforeach; ?>
    </ul>
    <?php endif; ?>
</details>
<?php endif; ?>

<?php if ($whatsapp !== ''): ?>
<a class="pp-button pp-whatsapp" href="<?= e($whatsapp) ?>" target="_blank" rel="noopener noreferrer">Message the school on WhatsApp</a>
<?php endif; ?>

<p class="pp-foot">This page is only for your family. Please do not forward the link.</p>
<?php endif; ?>
</main>
</body>
</html>
