<?php
/**
 * parents.php — everything between the school and parents, on one screen.
 *
 *   GET                 write a post, what is coming up, recent messages
 *   GET ?past=1         older posts
 *   GET ?id=N[&edit=1]  one post, and which families have not seen it
 *   GET ?view=families  every family's private page, to send on WhatsApp
 *
 *   POST op=post      kind, title, notes, starts_on, ends_on, starts_at, grade, staff_only [, id]
 *   POST op=delete    id
 *   POST op=family    child[], joining   children who share one page
 *   POST op=join      child[], sibling   add children to a sibling's page
 *   POST op=separate  child[]            not brothers and sisters: a page each
 *   POST op=sent      link_id            an admin pressed WhatsApp (sent by the browser)
 *   POST op=replace   link_id            stop a link and make a new one
 *   POST op=settings  whatsapp, fees
 *
 * Everyone signed in can read the posts. Only admins write, and only admins
 * see families. Staff who take attendance also see which children will be away.
 */
declare(strict_types=1);

require_once __DIR__ . '/includes/auth.php';
require_once __DIR__ . '/includes/functions.php';
require_once __DIR__ . '/includes/class_attendance.php';
require_once __DIR__ . '/includes/school_posts.php';

$user = require_login();
$uid = (int)$user['id'];
$isAdmin = ($user['role'] ?? '') === 'admin';
$today = date('Y-m-d');
$form = null;
$error = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    require_admin();
    csrf_check();
    $op = (string)($_POST['op'] ?? '');
    $id = (int)($_POST['id'] ?? 0);
    $ids = is_array($_POST['child'] ?? null) ? array_filter($_POST['child'], 'is_string') : [];
    // The child profile uses the same family actions.
    $child = (int)($_POST['back_to'] ?? 0);
    $families = $child > 0 ? '/students/view.php?id=' . $child . '#parent-page' : '/parents.php?view=families';
    try {
        switch ($op) {
            case 'post':
                $saved = school_calendar_save($_POST, $uid, $id);
                $post = school_calendar_get($saved);
                $forParents = $post['for_parents'] && $post['notes'] !== '';
                flash_set('ok', $id ? 'Post changed.' : ($forParents ? 'Posted. Parents see it on their page. Share it on WhatsApp so they know to look.' : 'Added to the calendar.'));
                redirect($forParents ? '/parents.php?id=' . $saved : '/parents.php');
            case 'delete':
                school_calendar_delete($id);
                flash_set('ok', 'Removed. Parents no longer see it.');
                redirect('/parents.php');
            case 'family':
                $before = parent_page_links_by_child();
                $page = parent_page_save($ids, $uid, (int)($_POST['joining'] ?? 0));
                $stopped = array_filter($ids, static fn($sid): bool => isset($before[$sid]) && (int)$before[$sid]['id'] !== (int)$page['id']);
                flash_set('ok', $stopped ? 'Saved. The family has one page, and their other link has stopped. Send them this one.' : 'Saved. The family has one page.');
                redirect($families);
            case 'join': // Same as family, with the brother or sister who already has a page.
                parent_page_save(array_merge($ids, [(int)($_POST['sibling'] ?? 0)]), $uid, (int)($_POST['joining'] ?? 0));
                flash_set('ok', 'Added to the family page. Their link stays the same.');
                redirect($families);
            case 'separate':
                foreach ($ids as $sid) parent_page_save([$sid], $uid);
                flash_set('ok', 'Each child has their own page.');
                redirect($families);
            case 'sent':
                parent_page_mark_sent((int)($_POST['link_id'] ?? 0));
                http_response_code(204);
                exit;
            case 'replace':
                parent_page_replace((int)($_POST['link_id'] ?? 0), $uid);
                flash_set('ok', 'The old link has stopped. Send the family their new one.');
                redirect($families);
            case 'settings':
                $phone = trim((string)($_POST['whatsapp'] ?? ''));
                if ($phone !== '' && transport_phone_digits($phone) === '') throw new InvalidArgumentException('Check the WhatsApp number. It needs at least 10 digits.');
                transport_save_setting('parent_page_whatsapp', $phone);
                transport_save_setting('parent_page_fees', empty($_POST['fees']) ? '0' : '1');
                flash_set('ok', 'Saved. Every parent page uses this now.');
                redirect($families);
            default:
                throw new InvalidArgumentException('That button is out of date. Please try again.');
        }
    } catch (InvalidArgumentException $e) {
        if ($op !== 'post') {
            flash_set('error', $e->getMessage());
            redirect($op === 'delete' ? '/parents.php' : $families);
        }
        $error = $e->getMessage();
        $form = array_filter($_POST, 'is_string');
    }
}

$post = isset($_GET['id']) && !$form ? school_calendar_get((int)$_GET['id']) : null;
$view = $isAdmin && ($_GET['view'] ?? '') === 'families' ? 'families' : ($post && !($isAdmin && isset($_GET['edit'])) ? 'post' : 'posts');
if ($view === 'posts' && $post) $form = $post + ['staff_only' => $post['for_parents'] ? '' : '1'];
$ready = school_calendar_ready();

$postFor = static fn(array $p): string => ($p['grade'] ?: 'Whole school') . ($p['for_parents'] ? '' : ' · Staff only');
$familyNames = static fn(array $f): string => implode(' and ', array_map(static fn(array $c): string => trim($c['first_name'] . ' ' . $c['last_name']), $f['children']));

$pageTitle = $isAdmin ? 'Parents' : 'School calendar';
$bodyClass = 'page-parents';
require __DIR__ . '/includes/header.php';
?>
<div class="page-head">
    <div><h1><?= $isAdmin ? 'Parents' : 'School calendar' ?></h1><?php if (!$isAdmin): ?><p class="muted">School dates, and what parents have been told.</p><?php endif; ?></div>
    <?php if ($view === 'post' && !$isAdmin): ?><a class="btn" href="/parents.php">Back</a><?php endif; ?>
</div>
<?php if ($isAdmin): ?>
<nav class="student-tabs" aria-label="Parents">
    <a href="/parents.php"<?= $view !== 'families' ? ' class="is-active" aria-current="page"' : '' ?>>Tell parents</a>
    <a href="/parents.php?view=families"<?= $view === 'families' ? ' class="is-active" aria-current="page"' : '' ?>>Families</a>
</nav>
<?php endif; ?>
<?php if ($error !== ''): ?><div class="flash flash-error" role="alert"><?= e($error) ?></div><?php endif; ?>
<?php if (!$ready): ?><div class="empty"><p>The database is still being updated. Please try again in a few minutes.</p></div>
<?php else: require __DIR__ . '/includes/parent_views/' . $view . '.php'; endif; ?>
<?php require __DIR__ . '/includes/footer.php'; ?>
