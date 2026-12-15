<?php
if (!$active) { echo '<p>An administrator needs to set up this account.</p>'; return; }
$events=fa_query('SELECT e.*,u.name FROM fee_account_events e JOIN users u ON u.id=e.actor_id WHERE student_id=? ORDER BY e.id DESC',[$sid])->fetchAll();
$explanation=['Fees for '.fa_name($student).' · '.fa_short($today)];
foreach ($bill['rows'] as $row) {
    if ($row['on']<=$today && $row['left']) {
        $explanation[]=$row['label'].' · '.fa_rupees($row['left']).' by '.fa_short($row['until']);
    }
}
$explanation[]='Due now · '.fa_rupees($bill['due']);
if ($bill['through']) $explanation[]='School paid to '.fa_short($bill['through']);
foreach ($bill['moves'] as [$source,$target,$value]) {
    if ($bill['rows'][$target]['on']<=$today) $explanation[]='Includes '.fa_rupees($value).' credit from '.$bill['rows'][$source]['label'];
}
foreach ($events as $event) if ($event['event_type']==='credit' && substr($event['created_at'],0,7)===substr($today,0,7)) {
    $explanation[]=fa_event_label($event['description']);
}
foreach ($events as $event) if ((int)($_GET['receipt']??0)===(int)$event['id'] && $event['receipt_key']): ?>
<section class="fa-card fa-success"><h2><?= e(fa_event_label($event['description'])) ?></h2><?php fa_receipt_link($event,$student); ?></section>
<?php endif; ?>
<?php if ($view==='account') require __DIR__.'/timeline.php'; ?>
<div class="fa-columns">
<div>
<?php if ($view==='account') require __DIR__.'/calendar.php'; ?>
<section class="fa-card">
<nav class="fa-nav" aria-label="Account details"><?php foreach (['account'=>'Charges','payments'=>'Payments','history'=>'History'] as $key=>$label): ?>
<a data-desk href="?view=<?= $key ?>&amp;student_id=<?= $sid ?>" <?= $view===$key?'aria-current="page"':'' ?>><?= $label ?></a>
<?php endforeach; ?></nav>
<?php if ($view==='account'): ?>
<h2>Due now · <?= fa_rupees($bill['due']) ?></h2>
<?php if (!$bill['due']): ?><p class="green">Nothing due today.</p><?php endif; ?>
<?php foreach (['Due now','Upcoming','Settled & waived'] as $group=>$heading):
    if ($group===2) echo '<details><summary>Settled &amp; waived</summary>';
    elseif ($group) echo '<h3>'.$heading.'</h3>';
    foreach ($bill['rows'] as $key=>$row):
        if (($row['left']?($row['on']<=$today?0:1):2)!==$group) continue;
        $detail=[fa_short($row['on']),$row['detail']];
        if ($row['paid'] && $row['amount']) $detail[]=fa_rupees($row['paid']).' paid or credited';
        if ($row['credit']) $detail[]=fa_rupees($row['credit']).' credit';
        if ($row['left']) $detail[]='pay by '.fa_short($row['until']);
        fa_line($row['label'],fa_rupees($row['left']?:$row['amount']),implode(' · ',array_filter($detail)),$group===2?'green':'');
    endforeach;
    if (!$group && $bill['pending'] && $admin): ?>
    <form method="post" class="fa-actions"><?php fa_hidden($sid,$revision); ?><button name="op" value="issue">Issue <?= $bill['pending'] ?> due charge(s)</button><small>Collection also posts dues to the ledger.</small></form>
    <?php endif; endforeach; ?></details>
<?php else: ?>
<?php $seen=false; foreach ($events as $event):
    if ($view==='payments' && !$event['receipt_key']) continue;
    $seen=true; ?>
<article class="fa-event"><small><?= e($event['name'].' · '.date('j M Y, g:i a',strtotime($event['created_at']))) ?></small>
<strong><?= e(fa_event_label($event['description'])) ?></strong>
<?php if ($event['receipt_key']):
    foreach (fa_decode($event['snapshot'])['lines'] as $line) fa_line($line['label'],fa_rupees($line['value']),fa_charge_dates($line));
    fa_receipt_link($event,$student);
endif; ?></article>
<?php endforeach; if (!$seen): ?><p>No payments recorded yet.</p><?php endif; endif; ?>
</section></div>
<aside>
<?php $current=fp_at($a,$today); ?>
<section class="fa-card">
<h2>Fee arrangement</h2>
<p><?= e($current['plan']) ?> · from <?= fa_short($current['start']) ?></p>
<?php if (isset($current['definition'])):
foreach ($current['definition']['items'] as $item):
    if (!in_array($item['id'],$current['selected'],true)) continue;
    fa_line($item['label'],fa_rupees($item['amount']*100),FP_CYCLES[$item['cycle']]);
    if ($admin && $item['cycle']==='use'): ?>
<form method="post"><?php fa_hidden($sid,$revision); ?><input type="hidden" name="item" value="<?= $item['id'] ?>"><button name="op" value="usage">Record one use</button></form>
<?php endif; endforeach;
elseif ($current['pack']==='school'):
    fa_line(FA_LABELS[$current['frequency']],fa_rupees(100*$current['rates'][$current['frequency']]));
    if ($current['ukg']) fa_line(FA_LABELS['ukg'],fa_rupees(100*$current['rates']['ukg']));
endif;
$care=fa_care_at($a,max($today,$current['start']));
fa_line(FA_LABELS[$care],fa_rupees(100*($current['rates'][$care]??0)),'Weekdays');
foreach ($current['changes'] as $when=>$code) if ($when>$today) fa_line(FA_LABELS[$code],fa_short($when),'Scheduled change');
foreach (array_merge($a['past']??[],[$a]) as $part) if ($part['start']>$today) fa_line($part['plan'],fa_short($part['start']),'Scheduled plan');
foreach ($bill['moves'] as [$source,$target,$value]) fa_line('Credit toward '.$bill['rows'][$target]['label'],fa_rupees($value),'From '.$bill['rows'][$source]['label'],'green');
if (array_sum($bill['credits'])) fa_line('Unused credit',fa_rupees(array_sum($bill['credits'])));
?>
<small>Prepaid · non-refundable · <?= $current['rates']['grace'] ?> days of grace · <?= fa_rupees($current['rates']['late']*100) ?> late fee once per overdue month</small>
</section>
<section class="fa-card"><h2>Explain this bill</h2>
<p class="fa-message" data-message><?= e(implode("\n",$explanation)) ?></p>
<div class="fa-actions"><a class="fa-btn" href="/fees/guide.php?student_id=<?= $sid ?>">Parent guide / PDF</a><button type="button" data-copy-message>Copy summary</button>
<?php $phone=preg_replace('/\D/','',$student['parent_phone']??''); if ($phone): ?>
<button type="button" data-copy-message data-phone="<?= e(strlen($phone)===10?'91'.$phone:$phone) ?>">WhatsApp</button>
<?php endif; ?></div>
</section>
<section class="fa-card"><h2>Collections</h2>
<a data-desk href="?view=payments&amp;student_id=<?= $sid ?>">Payment history →</a>
<p><a href="/money.php">Money overview →</a></p></section>
</aside></div>

<?php if ($admin) require __DIR__.'/adjust.php'; ?>
