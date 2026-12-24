<?php
/**
 * students/parent_links.php — make each family's private page and send it.
 *
 *   POST op=save      child[]=…, joining make a page, or change its children
 *   POST op=singles                      make pages for children with no likely sibling
 *   POST op=off       link_id            turn a page off
 *   POST op=settings  whatsapp, fees     what every parent page shows
 *
 * Admins only: a page shows a child's attendance, cab and, if switched on, fees.
 */
declare(strict_types=1);

require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/functions.php';
require_once __DIR__ . '/../includes/parent_page.php';

$user = require_admin();
$ready = school_calendar_ready();
$single = static fn(array $f): bool => $f['link'] === null && $f['sibling'] === null && count($f['children']) === 1;

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_check();
    $op = (string)($_POST['op'] ?? '');
    $back = '/students/parent_links.php';
    $viewing = (int)($_POST['back_to'] ?? 0); // The child profile uses the same actions.
    if ($viewing > 0) $back = '/students/view.php?id=' . $viewing . '#parent-page';
    try {
        if ($op === 'save') {
            $children = $_POST['child'] ?? [];
            parent_page_save(is_array($children) ? $children : [], (int)$user['id'], (int)($_POST['joining'] ?? 0));
            flash_set('ok', 'The parent page is ready. Send the link to the family.');
        } elseif ($op === 'singles') {
            $made = 0;
            foreach (parent_page_families() as $family) {
                if (!$single($family)) continue;
                parent_page_save([$family['children'][0]['id']], (int)$user['id']);
                $made++;
            }
            flash_set('ok', $made . ' parent ' . ($made === 1 ? 'page is' : 'pages are') . ' ready to send.');
        } elseif ($op === 'off') {
            parent_page_turn_off((int)($_POST['link_id'] ?? 0));
            flash_set('ok', 'That link no longer opens. Make a new page if the family still needs one.');
        } elseif ($op === 'settings') {
            $phone = trim((string)($_POST['whatsapp'] ?? ''));
            if ($phone !== '' && transport_phone_digits($phone) === '') throw new InvalidArgumentException('Check the WhatsApp number. It needs at least 10 digits.');
            transport_save_setting('parent_page_whatsapp', $phone);
            transport_save_setting('parent_page_fees', empty($_POST['fees']) ? '0' : '1');
            flash_set('ok', 'Saved. Every parent page uses this now.');
        }
    } catch (InvalidArgumentException $e) {
        flash_set('error', $e->getMessage());
    }
    redirect($back);
}

$families = $ready ? parent_page_families() : [];
$toMake = array_values(array_filter($families, static fn(array $f): bool => $f['link'] === null));
$made = array_values(array_filter($families, static fn(array $f): bool => $f['link'] !== null));
$singles = count(array_filter($toMake, $single));
$opened = count(array_filter($made, static fn(array $f): bool => $f['link']['last_opened_at'] !== null));
$names = static fn(array $f): string => implode(' and ', array_map(static fn(array $c): string => trim($c['first_name'] . ' ' . $c['last_name']), $f['children']));

$pageTitle = 'Parent pages';
$bodyClass = 'page-parent-links';
require __DIR__ . '/../includes/header.php';
?>
<div class="page-head"><div><h1>Parent pages</h1><p class="muted">One private link per family. Parents see attendance and school dates, and tell you when their child will be away. No login.</p></div></div>
<?php if (!$ready): ?><div class="empty"><p>The database is still being updated. Please try again in a few minutes.</p></div>
<?php else: ?>
<details class="card calendar-add"<?= parent_page_whatsapp() === '' ? ' open' : '' ?>>
    <summary>What every parent page shows</summary>
    <form method="post" class="calendar-form">
        <input type="hidden" name="_csrf" value="<?= e(csrf_token()) ?>"><input type="hidden" name="op" value="settings">
        <div class="field calendar-wide"><label for="pl-wa">School WhatsApp number</label><input id="pl-wa" type="tel" name="whatsapp" value="<?= e((string)app_setting('parent_page_whatsapp', '')) ?>" placeholder="98765 43210"><small class="muted"><?= app_setting('parent_page_whatsapp', '') ? 'Parents message this number from their page.' : (parent_page_whatsapp() !== '' ? 'Empty, so parents reach the cab contact, ' . e(parent_page_whatsapp()) . '.' : 'Empty, so parents do not see a WhatsApp button.') ?></small></div>
        <label class="checkbox calendar-wide"><input type="checkbox" name="fees" value="1"<?= parent_page_shows_fees() ? ' checked' : '' ?>><span>Show fees to pay and receipts. Tick this only when the fee amounts in this app are up to date.</span></label>
        <div class="actions calendar-wide"><button class="btn btn-primary" type="submit">Save</button></div>
    </form>
</details>

<?php if ($toMake): ?>
<section class="card">
    <div class="card-head"><h2>Not made yet <span class="muted"><?= count($toMake) ?></span></h2>
        <?php if ($singles > 1): ?><form method="post" onsubmit="return confirm('Make a page for each of these <?= $singles ?> children? Nothing is sent to parents.');"><input type="hidden" name="_csrf" value="<?= e(csrf_token()) ?>"><input type="hidden" name="op" value="singles"><button class="btn btn-primary" type="submit">Make all <?= $singles ?> single-child pages</button></form><?php endif; ?>
    </div>
    <ul class="calendar-list">
        <?php foreach ($toMake as $family): ?>
        <li>
            <form method="post" class="family-form">
                <input type="hidden" name="_csrf" value="<?= e(csrf_token()) ?>"><input type="hidden" name="op" value="save">
                <?php if (count($family['children']) === 1): $c = $family['children'][0]; ?>
                <input type="hidden" name="child[]" value="<?= (int)$c['id'] ?>"><div><strong><?= e(trim($c['first_name'] . ' ' . $c['last_name'])) ?></strong><span><?= e($c['grade']) ?></span></div>
                <?php else: ?>
                <fieldset><legend>Same parent phone number. Untick anyone who is not in this family.</legend><?php foreach ($family['children'] as $c): ?><label class="checkbox"><input type="checkbox" name="child[]" value="<?= (int)$c['id'] ?>" checked><span><?= e(trim($c['first_name'] . ' ' . $c['last_name'])) ?> · <?= e($c['grade']) ?></span></label><?php endforeach; ?></fieldset>
                <?php endif; ?>
                <?php if ($sib = $family['sibling']): ?>
                <input type="hidden" name="joining" value="<?= (int)$family['children'][0]['id'] ?>">
                <label class="checkbox"><input type="checkbox" name="child[]" value="<?= (int)$sib['id'] ?>" checked><span>Add to <?= e(trim($sib['first_name'] . ' ' . $sib['last_name'])) ?>'s page (same parent phone number)</span></label>
                <?php endif; ?>
                <button class="btn" type="submit"><?= $sib ? 'Save' : 'Make page' ?></button>
            </form>
        </li>
        <?php endforeach; ?>
    </ul>
</section>
<?php endif; ?>

<?php if ($made): ?>
<section class="card">
    <div class="card-head"><h2>Ready <span class="muted"><?= count($made) ?>, <?= $opened ?> opened</span></h2></div>
    <ul class="calendar-list">
        <?php foreach ($made as $family): $link = $family['link']; $url = parent_page_url($link['token']);
            $wa = transport_wa_link($family['parent']['phone'] ?? '', parent_page_invite((string)($family['parent']['name'] ?? ''), array_column($family['children'], 'first_name'), $url)); ?>
        <li>
            <div><strong><?= e($names($family)) ?></strong><span><?= $link['last_opened_at'] ? 'Last opened ' . e(date('j M, g:i a', strtotime($link['last_opened_at']))) : 'Not opened yet' ?></span></div>
            <div class="calendar-actions">
                <?php if ($wa !== ''): ?><a class="btn" href="<?= e($wa) ?>" target="_blank" rel="noopener noreferrer" aria-label="Send on WhatsApp to the family of <?= e($names($family)) ?>">WhatsApp</a><?php else: ?><span class="muted small">No parent phone</span><?php endif; ?>
                <button class="btn btn-ghost" type="button" data-copy="<?= e($url) ?>">Copy link</button>
                <a class="btn btn-ghost" href="/students/view.php?id=<?= (int)$family['children'][0]['id'] ?>#parent-page">Manage</a>
            </div>
        </li>
        <?php endforeach; ?>
    </ul>
</section>
<?php endif; ?>
<?php if (!$families): ?><div class="empty"><p>No enrolled children yet.</p></div><?php endif; ?>
<script src="/assets/js/copy-link.js?v=<?= e(asset_version()) ?>" defer></script>
<?php endif; ?>
<?php require __DIR__ . '/../includes/footer.php'; ?>
