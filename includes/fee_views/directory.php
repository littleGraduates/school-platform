<?php
if ($view==='plans'): ?>
<div class="fa-head"><div><h1>Fee plans</h1><small>Reusable rate cards for new accounts. Each child keeps their agreed rates.</small></div>
<a href="/fees/tools.php">Calculator rates →</a></div>
<p class="fa-note">The 2026–27 card comes from the uploaded guide. Check it against your calculator before use. Saving a card leaves calculator rates and existing accounts unchanged.
<?php if ($admin): ?><a href="?view=plans&amp;source=calculator">Start with school settings →</a><?php endif; ?></p>
<?php
if ($admin) {
    $configured=fee_structure();
    $plans[-1]=['name'=>'New card from calculator settings','rates'=>[
        'quarter'=>$configured['quarterlyRate'],'monthly'=>$configured['schoolFeeMonthly']+$configured['monthlyBilling'],
        'ukg'=>$configured['ukgReadiness'],'grace'=>$configured['graceDays'],'late'=>$configured['lateFee'],
        'admission'=>$configured['admission'][0]['amount'],'kit'=>$configured['admission'][1]['amount'],
        'renewal'=>$configured['admission'][2]['amount'],'mid'=>$configured['carePlans']['enrichment']['monthly']
    ]+FA_GUIDE];
}
foreach ($plans as $pid=>$card): ?>
<details class="fa-card" <?= $pid===((($_GET['source']??'')==='calculator' && $admin)?-1:0)?'open':'' ?>><summary><?= e($card['name']) ?> · <?= fa_rupees(100*$card['rates']['quarter']) ?> per quarter</summary>
<?php if ($pid===-1): ?><p class="fa-note">School, joining, renewal, UKG, grace, late and 3:30 pm rates come from school settings. Other care hours differ. Review the remaining guide rates before saving.</p><?php endif; ?>
<form method="post">
<?php fa_hidden();
foreach (['School & readiness'=>['quarter','monthly','ukg'],'Weekday care'=>['early','mid','full'],'Saturday and on demand'=>['halfDay','fullDay'],'Joining & yearly fees'=>['admission','kit','renewal'],'External daycare'=>['registration','after','evening'],'Prepaid billing'=>['grace','late']] as $group=>$codes): ?>
<h3><?= $group ?></h3><div class="fa-fields">
<?php foreach ($codes as $code): ?>
<label><?= FA_LABELS[$code] ?><?= $code==='grace'?'':' (₹)' ?>
<input type="number" name="rates[<?= $code ?>]" required min="0" max="<?= $code==='grace'?60:999999 ?>" value="<?= (int)$card['rates'][$code] ?>" <?= $admin?'':'readonly' ?>></label>
<?php endforeach; ?></div><?php endforeach; ?>
<p>Quarterly billing starts in the joining month. School and weekday care are prorated by calendar day. Renewal repeats on the anniversary. Day bookings are due the day before attendance.</p>
<?php if ($admin): ?><div class="fa-actions"><label>New card name<input name="name" required maxlength="90"></label><button class="primary" name="op" value="plan">Save as new plan</button></div><?php endif; ?>
</form></details>
<?php endforeach; return; endif;
$records=array_column(fa_query('SELECT * FROM fee_accounts')->fetchAll(),null,'student_id');
require_once __DIR__.'/../fee_summary.php';
$positions=fa_positions(db(),$today,array_keys($children),true);
$balances=array_map(static fn($pos)=>$pos['due'],$positions);
$sums=[];
$bookings=[];
foreach ($children as $childId=>$child) {
    if (empty($records[$childId]['active'])) continue;
    $arr=fa_decode($records[$childId]['arrangement']);
    $sums[$childId]=$positions[$childId]['planDue'];
    foreach ($arr['days'] as $day=>$booking) if ($day>=$today) {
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
<div class="fa-head"><div><h1>Fee accounts</h1><small><?= date('l, j F Y') ?> · <?= count($sums) ?> active</small></div><div class="fa-actions"><a class="fa-btn" href="?view=plans">Review fee plans</a><a class="fa-btn primary" href="?view=<?= $sums?'collect':'children' ?>"><?= $sums?'Collect payment':'Choose a child' ?> →</a></div></div>
<div class="fa-stats">
<div><small>Due now</small><strong class="amber"><?= fa_rupees(array_sum($balances)) ?></strong><?= count(array_filter($balances)) ?> children with dues</div>
<div><small>Received today</small><strong class="green"><?= fa_rupees((int)round(100*(float)$received)) ?></strong>Net of refunds</div>
<div><small>Care bookings today</small><strong><?= count($bookings[$today]??[]) ?></strong><a href="?view=care">Open register →</a></div>
</div>
<p>Dues include enrolled children’s plans and separate open invoices. <a href="/students/fees_report.php">Fees report →</a> · <a href="/money.php">Money overview →</a></p>
<?php if (!$sums): ?>
<section class="fa-card fa-start"><h2>Set up your first fee account</h2>
<p>Choose an enrolled child, review the start date and rates, then save a draft or confirm the charges. Existing invoices stay in the ledger.</p>
<div class="fa-actions"><a class="fa-btn primary" href="?view=children">Browse children</a><a href="tools.php">Calculator, parent guides and CoFee →</a></div></section>
<?php endif; ?>
<?php elseif ($view==='care'): ?>
<div class="fa-head"><h1>Care register</h1><?php if ($canArrive): ?><a href="/daycare/index.php">Weekday plans &amp; daycare attendance →</a><?php endif; ?></div>
<section class="fa-card"><h2>Today and upcoming</h2>
<?php if (!$bookings): ?><p>No bookings yet. Choose a child below to book a day or record a walk-in.</p><?php endif; ?>
<?php foreach ($bookings as $day=>$list): foreach ($list as $childId=>[$booking,$left]): ?>
<div class="fa-line"><div><a href="?view=care&amp;student_id=<?= $childId ?>"><?= e(fa_name($children[$childId])) ?></a><small><?= fa_short($day).' · '.FA_LABELS[$booking['kind']].' · '.($left?fa_rupees($left).' left':'Paid') ?></small></div>
<?php if ($booking['here']): ?><b class="green">Here</b>
<?php elseif ($canArrive && $day===$today): ?><form method="post"><?php fa_hidden($childId,(int)$records[$childId]['revision']); ?><input type="hidden" name="day" value="<?= $today ?>"><button name="op" value="arrive">Check in</button></form><?php endif; ?></div>
<?php endforeach; endforeach; ?></section>
<?php if ($admin): ?><details class="fa-card"><summary>Centre closures</summary>
<p>Sundays and second Saturdays are closed. Closures prevent new bookings.</p>
<?php foreach (fa_closures() as $date=>$reason) if ($date>=$today) fa_line($reason,fa_short($date)); ?>
<form method="post" class="fa-actions"><?php fa_hidden(); ?><label>Day<input type="date" name="day" min="<?= $today ?>" required></label><label>Reason<input name="reason" required maxlength="100"></label><button name="op" value="close">Mark closed</button></form></details><?php endif; ?>
<?php else: ?><h1><?= $view==='collect'?'Collect a payment':'Children' ?></h1><?php endif; ?>
<section class="fa-card">
<div class="fa-head"><h2><?= $view==='today'?'Children by balance':'Find a child' ?></h2>
<input type="search" placeholder="Name, parent, phone or admission no." aria-label="Search children" data-find></div>
<?php
if ($view==='today') uksort($children,static fn($l,$r)=>($balances[$r]??-1)<=>($balances[$l]??-1));
foreach ($children as $childId=>$child):
    $ready=isset($sums[$childId]);
    $target=$ready && in_array($view,['collect','care'],true)?$view:'account';
    $owing=$balances[$childId]??0;
    $hasLegacy=!empty($positions[$childId]['legacy']);
    $destination=$hasLegacy && empty($sums[$childId]) && $view!=='care'?'/students/fees.php?student_id='.$childId:'?view='.$target.'&student_id='.$childId;
    $info=implode(' · ',array_filter([$child['grade'],$child['admission_number'],$child['parent_name'],$child['parent_phone']]));
?>
<a class="fa-child" href="<?= e($destination) ?>">
<span class="fa-avatar"><?= e(mb_substr($child['first_name'],0,1).mb_substr($child['last_name'],0,1)) ?></span>
<span><?= e(fa_name($child)) ?><small><?= e($info) ?><?= $hasLegacy?' · '.fa_rupees($positions[$childId]['legacy']).' separate invoice balance':'' ?></small></span>
<b class="<?= $owing?'amber':($ready?'green':'') ?>"><?= $owing?fa_rupees($owing).' due':($ready?'All clear':(isset($records[$childId])?'Draft':($admin?'Set up':'Ledger'))) ?></b><span>›</span></a>
<?php endforeach; ?>
<p data-empty <?= $children?'hidden':'' ?>>No matching enrolled children.</p>
</section>
