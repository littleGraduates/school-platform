<?php
/** parents.php?view=families: every family's private page. Admins only. */
declare(strict_types=1);

$families = parent_pages_ensure($uid);
$ask = array_values(array_filter($families, static fn(array $f): bool => $f['link'] === null));
$made = array_values(array_filter($families, static fn(array $f): bool => $f['link'] !== null));
$groups = [
    'To send' => array_filter($made, static fn(array $f): bool => !$f['link']['sent_at'] && !$f['link']['last_opened_at']),
    'Sent, not opened yet' => array_filter($made, static fn(array $f): bool => $f['link']['sent_at'] && !$f['link']['last_opened_at']),
    'Opened' => array_filter($made, static fn(array $f): bool => (bool)$f['link']['last_opened_at']),
];
$number = (string)app_setting('parent_page_whatsapp', '');
$cabNumber = $number === '' ? parent_page_whatsapp() : '';
$csrf = '<input type="hidden" name="_csrf" value="' . e(csrf_token()) . '">';
?>
<p class="muted">Every child has a private page. Send each family their link once. They need no login.</p>

<?php if ($ask): ?>
<section class="card">
    <h2>Are they brothers and sisters?</h2>
    <p class="muted">These children have the same parent phone number. Your answer decides who can see whom.</p>
    <ul class="calendar-list">
        <?php foreach ($ask as $family): $sib = $family['sibling']; ?>
        <li>
            <form method="post" action="/parents.php" class="family-form">
                <?= $csrf ?><input type="hidden" name="joining" value="<?= (int)$family['children'][0]['id'] ?>">
                <div><?php foreach ($family['children'] as $c): ?><input type="hidden" name="child[]" value="<?= (int)$c['id'] ?>"><strong><?= e(trim($c['first_name'] . ' ' . $c['last_name'])) ?> · <?= e($c['grade']) ?></strong><?php endforeach; ?><?php if ($sib): ?><span>and <?= e(trim($sib['first_name'] . ' ' . $sib['last_name'])) ?>, who already has a page</span><?php endif; ?></div>
                <div class="calendar-actions"><button class="btn" type="submit" name="op" value="<?= $sib ? 'join' : 'family' ?>">Yes, one page</button><button class="btn btn-ghost" type="submit" name="op" value="separate">No, separate</button></div>
                <?php if ($sib): ?><input type="hidden" name="sibling" value="<?= (int)$sib['id'] ?>"><?php endif; ?>
            </form>
        </li>
        <?php endforeach; ?>
    </ul>
</section>
<?php endif; ?>

<?php foreach ($groups as $label => $group): if (!$group) continue; ?>
<details class="card calendar-add"<?= $label !== 'Opened' ? ' open' : '' ?>>
    <summary><?= e($label) ?> <span class="muted"><?= count($group) ?></span></summary>
    <ul class="calendar-list">
        <?php foreach ($group as $family): $link = $family['link']; $url = parent_page_url($link['token']);
            $wa = transport_wa_link($family['parent']['phone'] ?? '', parent_page_invite((string)($family['parent']['name'] ?? ''), array_column($family['children'], 'first_name'), $url));
            $state = $link['last_opened_at'] ? 'Last opened ' . date('j M', strtotime($link['last_opened_at'])) : ($link['sent_at'] ? 'Sent ' . date('j M', strtotime($link['sent_at'])) : implode(', ', array_unique(array_column($family['children'], 'grade')))); ?>
        <li>
            <div><strong><a href="/students/view.php?id=<?= (int)$family['children'][0]['id'] ?>#parent-page"><?= e($familyNames($family)) ?></a></strong><span data-state><?= e($state) ?></span></div>
            <?php if ($wa !== ''): ?><a class="btn" href="<?= e($wa) ?>" target="_blank" rel="noopener noreferrer" data-sent="<?= (int)$link['id'] ?>" aria-label="Send on WhatsApp to the family of <?= e($familyNames($family)) ?>">WhatsApp</a>
            <?php else: ?><button class="btn btn-ghost" type="button" data-copy="<?= e($url) ?>">Copy link</button><?php endif; ?>
        </li>
        <?php endforeach; ?>
    </ul>
</details>
<?php endforeach; ?>
<?php if (!$families): ?><div class="empty"><p>No enrolled children yet.</p></div><?php endif; ?>

<details class="card calendar-add"<?= parent_page_whatsapp() === '' ? ' open' : '' ?>>
    <summary>Settings</summary>
    <form method="post" action="/parents.php" class="calendar-form">
        <?= $csrf ?><input type="hidden" name="op" value="settings">
        <div class="field calendar-wide"><label for="pl-wa">WhatsApp number parents write to</label><input id="pl-wa" type="tel" name="whatsapp" value="<?= e($number) ?>" placeholder="98765 43210"><?php if ($number === ''): ?><small class="muted"><?= $cabNumber !== '' ? 'Empty, so parents reach the cab contact, ' . e($cabNumber) . '.' : 'Empty, so parents do not see a WhatsApp button.' ?></small><?php endif; ?></div>
        <label class="checkbox calendar-wide"><input type="checkbox" name="fees" value="1"<?= parent_page_shows_fees() ? ' checked' : '' ?>><span>Show fees and receipts to parents. Tick this only when the fee amounts in this app are up to date.</span></label>
        <div class="actions calendar-wide"><button class="btn btn-primary" type="submit">Save</button></div>
    </form>
</details>
<script src="/assets/js/copy-link.js?v=<?= e(asset_version()) ?>" defer></script>
<script src="/assets/js/parents.js?v=<?= (int)@filemtime(__DIR__ . '/../../assets/js/parents.js') ?>" data-csrf="<?= e(csrf_token()) ?>" defer></script>
