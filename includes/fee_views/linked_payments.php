<?php
declare(strict_types=1);
require_once __DIR__.'/financial_year.php';
require_once __DIR__.'/collection_calendar.php';

// Admin-only views of the latest Collection Report. Do not sum these totals
// with local receipts, which may already include some of the same payments.
function fa_linked_overview(array $report,array $children,array $students): void {
    $activity=cf_fee_activity($report,$children);
    $unlinked=$activity['received']-$activity['linked'];
    $requests=cf_next_requests($students,date('Y-m-d'),$report['end']);
    $next=array_key_first($requests);
?>
<div class="fa-head">
<small>CoFee payments · <?= fa_short($report['start']) ?> – <?= fa_short($report['end']) ?></small>
<a href="/fees/cofee_sync.php?run=<?= (int)$report['id'] ?>">Review import →</a>
</div>
<div class="fa-stats">
<div><small>Received this financial year</small><strong class="green"><?= fa_rupees($activity['received']) ?></strong>
<a href="?view=collect"><?= count($activity['rows']) ?> payments →</a></div>
<div><small>Linked to children</small><strong><?= fa_rupees($activity['linked']) ?></strong>
<a href="?view=children&amp;source=cofee"><?= count($students) ?> children →</a></div>
<?php if ($next): ?>
<div><small>Next CoFee request · <?= fa_short($next) ?></small><strong><?= fa_rupees(array_sum($requests[$next])) ?></strong>
<a href="?view=children&amp;filter=upcoming"><?= count($requests[$next]) ?> children →</a></div>
<?php endif; if (!$next || $unlinked): ?>
<div><small>Awaiting a match</small><strong class="amber"><?= fa_rupees($unlinked) ?></strong>
<a href="?view=collect&amp;unlinked=1"><?= count($activity['rows'])-$activity['count'] ?> payments →</a></div>
<?php endif; ?>
</div>
<?php fa_cash_calendar($report,$activity['rows'],$students,$children,null,date('Y-m-d'),fa_school_start($students)); ?>
<?php fa_payment_patterns($activity,$children,$students); }

function fa_payment_months(array $report,array $months,?int $id,string $selected): void {
    $start=fa_date($report['start']);
    $url=$id?'?view=payments&amp;student_id='.$id:'?view=collect';
    $max=max([1,...array_values($months)]);
?>
<nav class="fa-paid-months" aria-label="Payments by month">
<?php for ($date=$start;$date->format('Y-m-d')<=$report['end'];$date=$date->modify('+1 month')):
    $month=$date->format('Y-m');
    $amount=$months[$month]??0;
?>
<a href="<?= $url ?>&amp;paid_month=<?= $month ?>" <?= $selected===$month?'aria-current="true"':'' ?>>
<span><?= $date->format('M y') ?></span><b><?= fa_rupees($amount) ?></b>
<span aria-hidden="true"><i style="width:<?= round(100*$amount/$max,1) ?>%"></i></span>
</a>
<?php endfor; ?>
</nav>
<?php }

function fa_linked_history(array $report,array $children,?int $id=null,bool $compact=false,?string $termStart=null,bool $canEdit=false): void {
    $activity=cf_fee_activity($report,$children,$id);
    $url=$id?'?view=payments&amp;student_id='.$id:'?view=collect';
    $month=$_GET['paid_month']??'';
    if (!is_string($month) || !preg_match('/^\d{4}-(0[1-9]|1[012])$/D',$month)
        || $month<substr($report['start'],0,7) || $month>substr($report['end'],0,7)) $month='';
    $day=$_GET['paid_day']??'';
    if (!is_string($day) || !isset($activity['days'][$day])) $day='';
    if ($day) $month=substr($day,0,7);
    $unlinked=!$id && ($_GET['unlinked']??'')==='1';
    $rows=array_filter($activity['rows'],static fn($r)=>
        (!$day || $day===$r['paid']) && (!$unlinked || !$r['childId']) && (!$month || str_starts_with($r['paid'],$month)));
?>
<section class="fa-card">
<div class="fa-head">
<div><h2>CoFee payments · <?= fa_rupees($activity['received']) ?></h2>
<small><?= count($activity['rows']) ?> payments · <?= fa_short($report['start']) ?> – <?= fa_short($report['end']) ?></small></div>
<?php if ($compact): ?><a data-desk href="<?= $url ?>">Payment history →</a>
<?php else: ?><a href="/fees/cofee_sync.php?run=<?= (int)$report['id'] ?><?= $id?'&amp;student_id='.$id:'' ?>">Source report →</a><?php endif; ?>
</div>
<?php if (!$compact): ?>
<div class="fa-paid-groups"><?php foreach ($activity['groups'] as $name=>$sum): ?>
<div><small><?= e($name) ?></small><b><?= fa_rupees($sum) ?></b></div>
<?php endforeach; ?></div>
<?php if (!$id || $month) fa_payment_months($report,$activity['months'],$id,$month); ?>
<div class="fa-head">
<h3><?= $unlinked?'Awaiting a match':($day?fa_short($day):($month?fa_date($month.'-01')->format('F Y'):'Payment history')) ?> · <?= count($rows) ?> payments · <?= fa_rupees(array_sum(array_column($rows,'amount'))) ?></h3>
<?php if ($month || $unlinked): ?><a href="<?= $url ?>">All payments</a>
<?php elseif (!$id): ?><a href="<?= $url ?>&amp;unlinked=1">Awaiting a match</a><?php endif; ?>
</div>
<small><?= $id?'Open a receipt to record the period it covers. Late and early payments keep their original dates.':'Payment dates show when money was received. Open a child to check coverage.' ?></small>
<?php if (!$id): ?><label>Find a payment<input type="search" data-receipt-search placeholder="Child, parent, group, date or reference"></label><?php endif; ?>
<div <?= !$id?'class="fa-paid-list"':'' ?>>
<?php foreach ($rows as $r):
    $childId=$r['childId'];
    $name=$childId?fa_name($children[$childId]):$r['payer'];
?>
<details class="fa-paid-row" id="receipt-<?= hash('sha256',$r['tx']) ?>">
<summary><span><?= $id?e($r['group']):e($name) ?><?= $childId?'':' · Awaiting a match' ?>
<small><?= fa_short($r['paid']) ?> · <?= e($id?$r['method']:$r['group']) ?></small>
<?php if (!empty($r['period']['from'])): ?><small>For <?= fa_short($r['period']['from']) ?> – <?= fa_short($r['period']['through']) ?></small>
<?php elseif ($id && $r['paid']<($termStart??'') && $r['group']===CF_GROUPS['yearly']): ?><small>Before term · check which period this covers</small><?php endif; ?></span>
<b class="green"><?= fa_rupees($r['amount']) ?></b></summary>
<?php if (!$id && $childId): ?><a href="?view=account&amp;student_id=<?= (int)$childId ?>">Open child account →</a><?php endif; ?>
<small><?= e(implode(' · ',array_filter([$r['payer'],$r['method'],$r['invoice'],$r['tx']]))) ?></small>
<?php foreach ($r['items'] as $item) if ($item['label']!=='') fa_line($item['label'],fa_rupees($item['amount'])); ?>
<?php if ($r['notes']!==''): ?><small><?= e($r['notes']) ?></small><?php endif; ?>
<?php if ($id && $canEdit): ?>
<form method="post" action="<?= $url ?>">
<?php fa_hidden($id,(int)$report['id']); ?>
<input type="hidden" name="process" value="cofee_period">
<input type="hidden" name="tx" value="<?= e($r['tx']) ?>">
<div class="fa-actions">
<label>Service from<input type="date" name="from" value="<?= e($r['period']['from']??'') ?>"></label>
<label>Through<input type="date" name="through" value="<?= e($r['period']['through']??'') ?>"></label>
<button>Save period</button>
</div>
<small>Clear both dates for an unknown period. This leaves the receipt, invoices and next request unchanged.</small>
</form>
<?php endif; ?>
</details>
<?php endforeach; ?>
<p data-no-receipts <?= $rows?'hidden':'' ?>>No matching payments.</p>
</div>
<?php endif; ?>
</section>
<?php }

function fa_payment_patterns(array $activity,array $children,array $students): void {
    $patterns=cf_payment_patterns($activity,$students);
    if (!$patterns) return;
?>
<details class="fa-card" id="patterns"><summary>Payment patterns by child · Yearly and Aftercare</summary>
<p>Each child appears once per group, under their most frequent payment amount. The latest amount breaks ties. A repeated amount alone does not establish a billing cycle.</p>
<?php foreach ($patterns as $group=>$buckets): ?>
<h3><?= e($group) ?> · <?= array_sum(array_map(static fn($b)=>count($b['children']),$buckets)) ?> linked children</h3>
<?php foreach ($buckets as $key=>$bucket):
    $annual=str_starts_with($key,'annual-');
    $names=$bucket['children'];
    $repeat=count(array_filter($names,static fn($dates)=>count($dates)>1));
?>
<details class="fa-paid-row">
<summary><span><?= $bucket['amount']?fa_rupees($bucket['amount']):'No payment in this group' ?>
<small><?= $annual?'Annual Fee items in Joining':($bucket['amount']?$repeat.' repeated · '.(count($names)-$repeat).' seen once':'Check Joining items') ?></small></span>
<b><?= count($names) ?> <?= count($names)===1?'child':'children' ?></b></summary>
<?php foreach ($names as $id=>$dates): ?>
<a class="fa-line" href="?view=account&amp;student_id=<?= (int)$id ?>">
<span><?= e(fa_name($children[$id])) ?><small><?= e(implode(' · ',array_map('fa_short',$dates))) ?></small></span>
<b>View →</b></a>
<?php endforeach; ?>
</details>
<?php endforeach; endforeach; ?>
</details>
<?php }
