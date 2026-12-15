<?php
if ($view==='plans'):
    require __DIR__."/plans.php"; return; endif;
$records=array_column(fa_query('SELECT * FROM fee_accounts')->fetchAll(),null,'student_id');
require_once __DIR__.'/../fee_summary.php';
$positions=fa_positions(db(),$today,array_keys($children),true);
$balances=array_map(static fn($pos)=>$pos['due'],$positions);
$sums=[];
$bookings=$agreements=[];
foreach ($children as $childId=>$child) {
    if (empty($records[$childId]['active'])) continue;
    $arr=fa_decode($records[$childId]['arrangement']);
    $agreements[$childId]=$arr;
    $sums[$childId]=$positions[$childId]['planDue'];
    foreach ($arr['days'] as $day=>$booking) if ($view==='care' || $day>=$today) {
        $bookings[$day][$childId]=[$booking,$positions[$childId]['days'][$day]];
    }
}
ksort($bookings);
if (isset($bookings[$today])) {
    $arrivals=fa_query('SELECT student_id,check_in FROM attendance WHERE attendance_date=?',[$today])->fetchAll(PDO::FETCH_KEY_PAIR);
    foreach ($bookings[$today] as $childId=>$item) $bookings[$today][$childId][0]['here']=!empty($arrivals[$childId]);
}
if ($view==='today'):
    $received=fa_collections($today,fa_day($today,'+1 day'))['collected'];
?>
<div class="fa-head"><div><h1>Fee overview</h1><small><?= date('l, j F Y') ?> · <?= $cfLatest?count($cfStudents+$sums).' children with history or plans':count($sums).' active plans' ?></small></div><div class="fa-actions"><a class="fa-btn" href="?view=plans">Fee settings</a><a class="fa-btn primary" href="?view=<?= $cfLatest?'children&amp;source=history':($sums?'collect':'children') ?>"><?= $cfLatest?'Linked children':($sums?'Collect payment':'Choose a child') ?> →</a></div></div>
<?php if ($cfLatest):
    fa_linked_overview($cfLatest,$children,$cfStudents);
    if ($sums || array_sum($balances) || $received!=0): ?>
<h3>School ledger · <?= count($sums) ?> active billing plans</h3>
<?php endif; endif; ?>
<?php if (!$cfLatest || $sums || array_sum($balances) || $received!=0): ?>
<div class="fa-stats">
<div><small>Due now</small><strong class="amber"><?= fa_rupees(array_sum($balances)) ?></strong><?= count(array_filter($balances)) ?> children with dues</div>
<div><small>Received today</small><strong class="green"><?= fa_rupees((int)round(100*(float)$received)) ?></strong>Net of refunds</div>
<div><small>Care bookings today</small><strong><?= count($bookings[$today]??[]) ?></strong><a href="?view=care">Open register →</a></div>
</div>
<p>Dues include enrolled children’s plans and separate open invoices. <a href="/students/fees_report.php">Fees report →</a> · <a href="/money.php">Money overview →</a> · <a href="?view=care">Care register →</a></p>
<?php else: ?>
<p>Billing plans have not started. Open a child to review payments or set up future billing. <a href="/students/fees_report.php">School ledger report →</a></p>
<?php endif; ?>
<?php if (!$sums && !$cfLatest): ?>
<section class="fa-card fa-start"><h2>Set up your first fee account</h2>
<p>Choose an enrolled child, review the start date and rates, then save a draft or confirm the charges. Existing invoices stay in the ledger.</p>
<div class="fa-actions"><a class="fa-btn primary" href="?view=children">Browse children</a><a href="tools.php">Calculator and parent guides →</a></div></section>
<?php endif; ?>
<?php elseif ($view==='care'): ?>
<?php require __DIR__.'/register.php'; ?>
<?php if ($admin): ?><details class="fa-card"><summary>Centre closures</summary>
<p>Sundays and second Saturdays are closed. Closures prevent new bookings.</p>
<?php foreach (fa_closures() as $date=>$reason) if ($date>=$today) fa_line($reason,fa_short($date)); ?>
<form method="post" class="fa-actions"><?php fa_hidden(); ?><label>Day<input type="date" name="day" min="<?= $today ?>" required></label><label>Reason<input name="reason" required maxlength="100"></label><button name="op" value="close">Mark closed</button></form></details><?php endif; ?>
<?php elseif ($view==='collect'): ?>
<div class="fa-head"><h1>Collections</h1><a href="/money.php">Money overview →</a></div>
<?php if ($cfLatest) fa_linked_history($cfLatest,$children); ?>
<details class="fa-card"><summary>School ledger · Recent payments and refunds</summary>
<?php
$recent=fa_query("SELECT e.id,e.student_id,e.description,e.created_at,s.first_name,s.last_name FROM fee_account_events e
    JOIN students s ON s.id=e.student_id WHERE e.receipt_key IS NOT NULL AND s.is_active=1 AND s.enrollment_status='enrolled'
    ORDER BY e.id DESC LIMIT 20")->fetchAll();
if (!$recent) echo '<p>No receipts yet.</p>';
foreach ($recent as $r): ?>
<a class="fa-line" href="?view=payments&amp;student_id=<?= (int)$r['student_id'] ?>&amp;receipt=<?= (int)$r['id'] ?>"><span><?= e(fa_name($r)) ?><small><?= e($r['created_at']) ?></small></span><b><?= e(fa_event_label($r['description'])) ?></b></a>
<?php endforeach; ?></details>
<?php else: ?>
<div class="fa-head"><h1><?= $cfOnly?'Linked children · '.count($cfStudents):'Children' ?></h1>
<div class="fa-actions">
<?php if ($cfLatest): ?>
<?php if ($cfOnly): ?><a class="fa-btn" href="?view=children">All school children</a>
<?php else: ?><a class="fa-btn" href="?view=children&amp;source=history">Linked children · <?= count($cfStudents) ?></a><?php endif; ?>
<a href="?view=collect">Payments →</a>
<?php endif; ?>
<a href="?view=care">Care register →</a></div></div>
<?php endif; ?>
<?php
$yearList=$cfLatest && in_array($view,['today','children'],true);
$upcomingOnly=$yearList && !$cfOnly && ($_GET['filter']??'')==='upcoming';
if ($yearList) $term=fa_school_start($cfStudents);
 ?>
<section class="fa-card">
<?php if ($yearList): ?><small><?= e(fa_year_label($cfLatest,$term)) ?> · Report through <?= fa_short($cfLatest['end']) ?></small><?php endif; ?>
<div class="fa-head"><h2><?= $view==='today'?($cfLatest?'Child accounts':'Children by balance'):'Find a child' ?></h2>
<input type="search" placeholder="Name, parent, phone or admission no." aria-label="Search children" data-find>
<?php if ($cfOnly): ?>
<select data-filter aria-label="Filter fee groups"><option value="">All linked children</option>
<?php foreach (CF_GROUPS as $code=>$group): ?><option value="<?= e($code) ?>"><?= e($group) ?></option><?php endforeach; ?>
</select>
<?php else: ?><select data-filter aria-label="Filter children"><option value="">All children</option>
<?php if ($yearList): ?><option value="pending" <?= ($_GET['filter']??'')==='pending'?'selected':'' ?>>Raised and unpaid</option><option value="upcoming" <?= $upcomingOnly?'selected':'' ?>>Upcoming requests</option><option value="quarterly">Quarterly</option><option value="monthly">Monthly</option><option value="annual">Annual</option><option value="occasional">Occasional care</option><?php endif; ?>
<option value="due">Due now</option><option value="late">Overdue</option><option value="setup">Needs setup</option><option value="credit">Credit available</option></select><?php endif; ?></div>
<?php
if ($yearList): ?>
<small>Choose a child to open their fee calendar.</small>
<div class="fa-year-row fa-year-head"><span>Child</span><span>Fee pattern</span><span>Received</span><span>Pending and upcoming</span></div>
<?php endif;
if ($view==='today') uksort($children,static fn($l,$r)=>
    [$balances[$r]??0,isset($cfStudents[$r])]<=>[$balances[$l]??0,isset($cfStudents[$l])]);
$allChildren=$children;
if ($cfOnly) $children=array_intersect_key($children,$cfStudents);
foreach ($children as $childId=>$child):
    $cfChild=$cfStudents[$childId]??null;
    $ready=isset($sums[$childId]);
    $target=$ready && in_array($view,['collect','care'],true)?$view:'account';
    $owing=$balances[$childId]??0;
    $hasLegacy=!empty($positions[$childId]['legacy']);
    $destination=$hasLegacy && empty($sums[$childId]) && $view!=='care'?'/students/fees.php?student_id='.$childId:'?view='.$target.'&student_id='.$childId;
    $prepaid=$cfCarried[$childId]??null;
    if ($cfOnly || (($cfChild || $prepaid) && !$ready && $view!=='care')) $destination='?view=account&student_id='.$childId;
    if ($yearList) {
        $flags=$cfOnly?array_keys(array_intersect(CF_GROUPS,array_keys($cfChild['groups']))):
            [$owing?'due':'',!empty($positions[$childId]['overdue'])?'late':'',$ready?'':'setup',!empty($positions[$childId]['credit'])?'credit':''];
        $familyName=isset($cfFamily[$childId])?fa_name($allChildren[$cfFamily[$childId]['other']]):null;
        $allocation=$familyName?($families[$familyState['keys'][$childId]??'']??null):null;
        fa_year_row($child,$cfChild,$cfLatest,$positions[$childId]??[],$today,$destination,implode(' ',$flags),$familyName,$prepaid,$allocation);
        continue;
    }
    $showReceived=$cfOnly || ($cfChild && !$ready && !$owing);
    $info=implode(' · ',array_filter([$child['grade'],$child['admission_number'],$child['parent_name'],$child['parent_phone']]));
?>
<a class="fa-child" data-filter-values="<?= e(implode(' ',$cfOnly?array_keys(array_intersect(CF_GROUPS,array_keys($cfChild['groups']))):[$owing?'due':'',!empty($positions[$childId]['overdue'])?'late':'',$ready?'':'setup',!empty($positions[$childId]['credit'])?'credit':''])) ?>" href="<?= e($destination) ?>">
<span class="fa-avatar"><?= e(mb_substr($child['first_name'],0,1).mb_substr($child['last_name'],0,1)) ?></span>
<span><?= e(fa_name($child)) ?><small><?= e($info) ?><?= $hasLegacy?' · '.fa_rupees($positions[$childId]['legacy']).' separate invoice balance':'' ?></small>
<?php if ($cfChild): ?><small>Payer · <?= e(implode(' / ',$cfChild['labels'])) ?> · <?= $cfChild['payments'] ?> payments<?= $showReceived?'':' · '.fa_rupees($cfChild['received']).' received' ?><?= $cfChild['latest']?' · Last paid '.fa_short($cfChild['latest']):'' ?></small><?php endif; ?></span>
<?php if ($prepaid && !$owing): ?><b class="green">Tuition paid through <?= fa_short($prepaid['through']) ?></b>
<?php elseif ($showReceived): ?><b class="green"><?= fa_rupees($cfChild['received']) ?> received</b>
<?php else: ?><b class="<?= $owing?'amber':($ready?'green':'') ?>"><?= $owing?fa_rupees($owing).' due':($ready?'All clear':(isset($records[$childId])?'Draft':'Set up')) ?></b><?php endif; ?><span>›</span></a>
<?php endforeach; ?>
<p data-empty <?= $children?'hidden':'' ?>>No matching enrolled children.</p>
</section>
