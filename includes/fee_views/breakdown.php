<?php
declare(strict_types=1);
require_once __DIR__.'/../fee_breakdown.php';
$schoolSource=($_GET['source']??'')==='school' || !$cfLatest;
$through=$today;
$sourceUrl='?view=breakdown&source='.($schoolSource?'school':'history');
$shared=[];
if (!$schoolSource) {
    foreach ($families??[] as $family) foreach ($family['rows'] as $receipt) {
        if ($receipt['shared']) $shared[$receipt['tx']]=$receipt['shares'];
    }
}
$ledgerRows=fi_school_rows(db(),$children,$fy,$today);
$paymentHistory=fi_history($ledgerRows,$cfLatest,$children,$today);
$rows=$schoolSource?$ledgerRows:$paymentHistory['rows'];
$dates=[];
for ($i=0;$i<12;$i++) {
    $date=fa_date($fy)->modify("+$i months");
    $dates[$date->format('Y-m')]=$date;
}
$month=is_string($_GET['month']??null) && isset($dates[$_GET['month']])?$_GET['month']:'';
$result=fi_breakdown($rows,$cfStudents,$month);
$peak=max([1,...array_values(array_map('abs',$result['months']))]);
?>
<div class="fa-head">
<div><h1>Fee breakdown</h1><small><?= fa_short($fy) ?> – <?= fa_short(fa_day($fy,'+1 year -1 day')) ?> · <?= $schoolSource?'Enrolled children · school ledger':'Payment history' ?> through <?= fa_short($through) ?></small></div>
<nav class="fa-actions" aria-label="Payment source">
<?php if ($cfLatest): ?><a class="fa-btn <?= !$schoolSource?'primary':'' ?>" href="?view=breakdown&amp;source=history&amp;month=<?= $month ?>">Payment history</a><?php endif; ?>
<a class="fa-btn <?= $schoolSource?'primary':'' ?>" href="?view=breakdown&amp;source=school&amp;month=<?= $month ?>">School ledger</a>
</nav></div>
<div class="fa-stats">
<div>Financial year to date<strong><?= fa_rupees(array_sum($result['months'])) ?></strong><a href="<?= e($sourceUrl) ?>">Show full year</a></div>
<div><?= $month?$dates[$month]->format('F Y'):'All months' ?><strong class="green"><?= fa_rupees($result['total']) ?></strong><?= $result['count'] ?> <?= array_filter($rows,static fn($r)=>$r['amount']<0)?'payments and refunds':'payments' ?></div>
<div>Needs review<strong class="amber"><?= fa_rupees($result['categories']['Needs review']['total']??0) ?></strong>Included in selected total</div>
</div>
<section class="fa-card">
<h2>By payment month</h2>
<small>Payments appear in the month received, even if they cover a different term.
<?php if (!$schoolSource): ?>History through <?= fa_short($paymentHistory['through']) ?>. Later payments come from the school ledger.
<?php if ($paymentHistory['overlap']): ?><a href="?view=breakdown&amp;source=school">Compare <?= count($paymentHistory['overlap']) ?> ledger entries in the same period →</a><?php endif; endif; ?></small>
<nav class="fa-paid-months fi-months" aria-label="Filter payment month">
<?php foreach ($dates as $ym=>$date):
    $amount=$result['months'][$ym]??0; ?>
<a href="<?= e($sourceUrl.'&month='.$ym) ?>" <?= $ym===$month?'aria-current="true"':'' ?>>
<?= $date->format('M Y') ?><b><?= $ym>substr($through,0,7)?'—':fa_rupees($amount) ?></b>
<span><i style="width:<?= round(abs($amount)*100/$peak,2) ?>%"></i></span></a>
<?php endforeach; ?>
</nav>
</section>
<section class="fa-card">
<div class="fa-head"><h2><?= $month?$dates[$month]->format('F Y'):'Full year' ?> · Categories</h2>
<?php if (!$schoolSource && $month && $month<=substr($cfLatest['end'],0,7)): ?><a href="?view=today&amp;range=fy&amp;cal_month=<?= $month ?>#collections-calendar">Weekly and daily totals →</a><?php endif; ?></div>
<?php if (!$result['categories']): ?>
<p><?= $month>substr($through,0,7)?'This month is beyond the report date.':'No payments recorded in this period.' ?></p>
<?php else: ?>
<?php if ($atEntry=$result['categories']['Tuition']['sub']['Quarterly at joining']??null): ?>
<a class="fa-line" href="<?= e($sourceUrl) ?>&amp;month=<?= $month ?>&amp;focus=joining#joining-quarter">
<span>Quarterly tuition at joining<small>Included in tuition · <?= count($atEntry['lines']) ?> payments</small></span>
<b><?= fa_rupees($atEntry['total']) ?> →</b></a>
<?php endif; ?>
<small>Expand a category and fee item to see each child’s payment. A receipt with several items contributes only its relevant share to each line.</small>
<?php $joiningFocus=($_GET['focus']??'')==='joining'; ?>
<?php foreach ($result['categories'] as $category=>$group): ?>
<details class="fi-category" <?= $joiningFocus && $category==='Tuition'?'open':'' ?>><summary><?= e($category) ?><b><?= fa_rupees($group['total']) ?></b>
<span class="fi-bar"><i style="width:<?= min(100,round(abs($group['total'])*100/max(1,abs($result['total'])),2)) ?>%"></i></span></summary>
<?php foreach ($group['sub'] as $label=>$sub):
    $atJoining=$category==='Tuition' && $label==='Quarterly at joining';
    $linkedIds=array_filter(array_unique(array_column(array_column($sub['lines'],'row'),'childId')));
?>
<details <?= $atJoining?'id="joining-quarter"'.($joiningFocus?' open':''):'' ?>><summary><?= e((string)$label) ?> <small>· <?= $linkedIds?count($linkedIds).(count($linkedIds)===1?' child · ':' children · '):'' ?><?= count($sub['lines']) ?> <?= count($sub['lines'])===1?'item':'items' ?></small><b><?= fa_rupees($sub['total']) ?></b></summary>
<?php foreach ($sub['lines'] as $line):
    $r=$line['row']; $id=$r['childId']; ?>
<div class="fa-line"><div>
<?php if (isset($shared[$r['tx']])): ?>
<a href="?view=families&amp;family=<?= $id ?>#shared">Shared daycare · <?= $shared[$r['tx']]?'View split':'Awaiting split' ?></a>
<small>Receipt under <?= e(fa_name($children[$id])) ?></small>
<?php foreach ($shared[$r['tx']] as $childId=>$amount): ?><small><?= e(fa_name($children[$childId])) ?> · <?= fa_rupees($amount) ?></small><?php endforeach; ?>
<?php elseif ($id): ?><a href="?view=account&amp;student_id=<?= $id ?>"><?= e(fa_name($children[$id])) ?></a> · <a href="?view=families&amp;family=<?= $id ?>">Family</a>
<?php else: ?><?= e($r['payer']) ?> · Awaiting a match<?php endif; ?>
<small><?= fa_short($r['paid']) ?> · <?= e(fa_payment_method($r['method'])) ?> · <?= e($line['label']?:($r['notes']??'')?:($r['group']??'')) ?></small>
<?php if (empty($r['school']) && ($datesLabel=fa_service_label($r,$category))!==''): ?><small><?= e($datesLabel) ?></small><?php endif; ?>
<a href="<?= e(fi_receipt_url($r)) ?>"><?= !empty($r['school'])?'Invoice ledger':e($r['invoice']?:'Open receipt') ?> →</a>
</div><b><?= fa_rupees($line['amount']) ?></b></div>
<?php endforeach; ?></details>
<?php endforeach; ?></details>
<?php endforeach; ?>
<?php fa_line('Total',fa_rupees($result['total']),'','fa-total'); endif; ?>
</section>
