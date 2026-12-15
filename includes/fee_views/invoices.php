<?php
try {
    $opts=fb_options($_GET,$today);
    $preview=fb_preview($opts,$today,$children,$_SESSION['invoice_review']);
} catch (Throwable $ex) {
    if (!$ex instanceof DomainException) error_log('Invoice preview: '.$ex->getMessage());
    echo '<p class="fa-note">'.e($ex instanceof DomainException?$ex->getMessage():'Invoice planner unavailable. Check the database update.').' <a href="?view=invoices">Reset planner</a></p>';
    return;
}
$saved=$opts['mode']==='saved';
$focus=(int)($_GET['child']??0);
$childParam=$focus?'&amp;child='.$focus:'';
$months=$statuses=[];
if (!$saved) {
    for ($m=substr($opts['from'],0,7).'-01';$m<=$opts['through'];$m=fa_day($m,'+1 month')) $months[substr($m,0,7)]=true;
}
foreach ($preview['lines'] as $items) foreach ($items as $item) {
    $months[substr($item['line']['on'],0,7)]=true;
    $statuses[$item['state']]=true;
}
ksort($months);
?>
<script defer src="/assets/js/fee-invoices.js?v=<?= filemtime(__DIR__.'/../../assets/js/fee-invoices.js') ?>"></script>
<div class="fb" data-batch>
<div class="fa-head"><div><h1>Invoice planner</h1><small>Choose dates, select invoices and review once. Auto-issue follows each agreed billing cycle.</small></div>
<nav class="fa-actions" aria-label="Invoice planner">
<a class="fa-btn <?= !$saved?'primary':'' ?>" href="?view=invoices<?= $childParam ?>">Plan invoices</a>
<a class="fa-btn <?= $saved?'primary':'' ?>" href="?view=invoices&amp;mode=saved<?= $childParam ?>">Saved drafts · <?= $preview['count'] ?></a>
</nav></div>
<?php require __DIR__.'/delivery.php'; ?>
<?php if (!$saved): ?>
<form class="fa-card fb-options" method="get" data-options>
<input type="hidden" name="view" value="invoices">
<?php if ($focus): ?><input type="hidden" name="child" value="<?= $focus ?>"><?php endif; ?>
<div class="fa-fields">
<label>First billing date<input required type="date" min="<?= $today ?>" name="from" value="<?= $opts['from'] ?>"></label>
<label>Last billing date<input required type="date" min="<?= $today ?>" name="through" value="<?= $opts['through'] ?>"></label>
<label>For children without plans<select name="template">
<option value="match" <?= $opts['template']==='match'?'selected':'' ?>>Match rate and cycle · preview only</option>
<option value="" <?= !$opts['template']?'selected':'' ?>>Use agreed plans only</option>
<?php foreach ($preview['templates'] as $key=>$choice): ?>
<option value="<?= e($key) ?>" <?= $opts['template']===$key?'selected':'' ?>><?= e($choice['label']) ?></option>
<?php endforeach; ?></select></label>
<button type="submit" class="primary">Update preview</button>
</div>
<div class="fa-actions">
<button type="button" data-horizon="school">Through May</button>
<button type="button" data-horizon="12">12 months</button>
<small>Existing plans keep their own rates and billing cycles. <a href="?view=plans">Manage plans →</a></small></div>
</form>
<?php endif; ?>
<?php if ($preview['lines']): ?>
<form method="post" data-invoices>
<?php fa_hidden(); foreach ($opts as $k=>$v): ?><input type="hidden" name="<?= $k ?>" value="<?= e($v) ?>"><?php endforeach; ?>
<input type="hidden" name="process" value="invoices">
<input type="hidden" name="selection">
<section class="fa-card fd-action">
<label>What should happen?<select name="batch_action">
<?php if ($saved): ?><option value="issue">Issue due invoices now</option>
<?php else: ?><option value="generate">Save drafts for review</option><?php endif; ?>
<option value="schedule" <?= $running?'':'disabled' ?>>Auto-issue on billing dates<?= $running?'':' · scheduler offline' ?></option>
<?php if ($saved): ?><option value="pause">Pause auto-issue</option><option value="cancel">Cancel drafts</option><?php endif; ?>
</select></label>
<small data-help></small>
<div data-delivery hidden>
<input type="hidden" name="settings_version" value="<?= (int)$delivery['revision'] ?>">
<div class="fa-actions"><b>Send me a test copy</b>
<?php foreach ($available as $channel=>$ready): ?>
<label><input type="checkbox" name="notify_<?= $channel ?>" <?= $ready?'':'disabled' ?>> <?= $channel==='email'?'Email':'WhatsApp' ?></label>
<?php endforeach; ?>
<button type="button" data-config>Test settings ↑</button></div>
<small>Optional · One message per issued invoice to your saved test contacts only.</small></div>
</section>
<section class="fa-card fb-summary">
<div class="fa-head"><div><h2><?= $saved?'Saved schedule':'Unsaved preview' ?></h2>
<small data-count aria-live="polite"></small></div><strong data-total>₹0</strong></div>
<div class="fb-months" aria-label="Select or clear invoices by billing month">
<?php foreach ($months as $ym=>$_): ?>
<button type="button" data-month="<?= $ym ?>" aria-pressed="false"><span><?= fa_date($ym.'-01')->format('M y') ?></span><b></b><i></i><small></small></button>
<?php endforeach; ?>
</div>
<small>Choose any combination of months. Periods can run beyond the last billing date.</small>
</section>
<section class="fa-card">
<div class="fa-head">
<h2><?= $saved?'Scheduled invoices':'Choose invoices' ?></h2>
</div>
<div class="fa-fields">
<label>Find a child<input data-search-child type="search" placeholder="Name or class" value="<?= e(isset($children[$focus])?fa_name($children[$focus]):'') ?>"></label>
<label>Filter by billing cycle<select data-cycle><option value="">All cycles</option><option value="monthly">Monthly</option><option value="quarter">Quarterly</option><option value="annual">Annual</option><option value="once">One-time</option></select></label>
<label>Status<select data-status><option value="">All statuses</option><?php foreach ($statuses as $st=>$_): ?><option><?= e($st) ?></option><?php endforeach; ?></select></label>
</div>
<div class="fa-actions"><button type="button" data-all>Select visible</button><button type="button" data-clear>Clear all</button><small data-visible></small></div>
<?php foreach ($preview['lines'] as $id=>$items):
    $kid=$children[$id]; $name=fa_name($kid); $first=reset($items)['line'];
    $url='?'.http_build_query(['view'=>'setup','student_id'=>$id,'invoice'=>1,'planId'=>$first['planId'],'start'=>$first['start'],'frequency'=>$first['frequency'],'care'=>$first['care']]);
?>
<article data-child="<?= $id ?>" data-name="<?= e($name.' '.$kid['grade']) ?>">
<div class="fa-head">
<label><input type="checkbox" data-whole> <?= e($name) ?> <small><?= e($kid['grade'].' · '.$first['plan']) ?></small></label>
<div><a href="?view=account&amp;student_id=<?= $id ?>">History</a> · <a href="<?= e(reset($items)['state']==='Needs plan'?$url:'?view=setup&student_id='.$id) ?>">Review plan →</a></div>
</div>
<?php $warnings=[];
foreach ($items as $item) foreach ($item['warnings'] as $warning) $warnings[$warning['tx']]=$warning;
foreach ($warnings as $warning): ?>
<small class="amber"><?= e($warning['description']) ?> on <?= fa_short($warning['paid']) ?>.
<?php if ($warning['current']): ?><a href="?view=payments&amp;student_id=<?= $id ?>#receipt-<?= hash('sha256',$warning['tx']) ?>">Check service dates before billing →</a>
<?php else: ?>Check prior service dates before billing.<?php endif; ?></small>
<?php endforeach; ?>
<details <?= $focus===$id || count($preview['lines'])===1?'open':'' ?>><summary><span data-subtotal></span> · View dates</summary>
<?php foreach ($items as $token=>$item):
    ['line'=>$line,'state'=>$state,'key'=>$charge]=$item;
    $cycle=$line['cycle'];
?>
<label class="fb-line" data-row data-auto="<?= (int)$item['automatic'] ?>" data-job="<?= e($item['automation']) ?>" data-state="<?= e($state) ?>" data-cycle-name="<?= e($cycle) ?>">
<input type="checkbox" data-pick value="<?= $token ?>" data-value="<?= $line['amount'] ?>" data-on="<?= $line['on'] ?>">
<span><?= e($line['label']) ?> <small><?= e(fa_charge_dates($line)?:'One-time charge') ?></small>
<?php if ($item['pending']): ?><small class="amber">Check earlier unpaid requests</small><?php endif; ?>
<?php if ($item['reason']): ?><small class="amber"><?= e($item['reason']) ?></small><?php endif; ?>
<?php if ($item['channels']): ?><small>Test · <?= e(implode(' + ',$item['channels'])) ?></small><?php endif; ?>
<?php if ($item['warnings']): ?><small class="amber">Check tuition received at joining</small><?php endif; ?>
<?php if ($line['detail']): ?><small><?= e($line['detail']) ?></small><?php endif; ?></span>
<span>Bill <?= fa_short($line['on']) ?> <small>Due <?= fa_short($line['until']) ?></small></span>
<span class="fb-tag <?= in_array($state,['Needs plan','Already covered','Plan changed'],true)?'amber':'green' ?>"><?= e($state==='Scheduled'?'Saved draft':$state) ?>
<?php if ($item['automation']): ?><small><?= e($item['automation']==='armed'?'Auto-issue on':ucfirst($item['automation'])) ?></small><?php endif; ?></span>
<b><?= fa_rupees($line['amount']) ?></b>
</label>
<?php endforeach; ?></details>
</article>
<?php endforeach; ?>
<p hidden data-none>No invoices match these filters.</p>
</section>
<div class="fb-footer"><span data-footer></span><button class="primary" type="button" data-review disabled>Review selection →</button></div>
<dialog data-confirm><div class="fa-head"><h2 data-question></h2><button type="button" data-close>Back</button></div>
<div data-review-lines></div>
<p data-impact></p>
<label><input required type="checkbox" name="reviewed"> I reviewed the service dates, amounts and prior payments.</label>
<button class="primary" type="submit" data-commit></button></dialog>
<noscript>Enable JavaScript to select and confirm invoices.</noscript>
</form>
<?php elseif ($saved): ?><section class="fa-card"><h2>No outstanding drafts</h2><a href="?view=invoices">Build a schedule →</a></section>
<?php else: ?><p class="fa-note">No new invoices in this range. Choose a published rate above to preview for children without plans, or change the dates.</p><?php endif; ?>
<?php if ($preview['empty']): ?>
<details class="fa-card"><summary>Children without new invoices · <?= count($preview['empty']) ?></summary>
<?php foreach ($preview['empty'] as $id=>$why): ?>
<a class="fa-line" href="?view=setup&amp;student_id=<?= $id ?>"><span><?= e(fa_name($children[$id])) ?><small><?= e($why) ?></small></span>Review plan →</a>
<?php endforeach; ?></details>
<?php endif; ?>
</div>
