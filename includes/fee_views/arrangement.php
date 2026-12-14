<?php
$setup=!$active;
if ($setup && !$a) {
    $start=$student['joining_date']?:$today;
    if ($start<fa_day($today,'-1 year') || $start>fa_day($today,'+1 year')) $start=$today;
    $a=fa_setup(['planId'=>-1,'start'=>$start,'pack'=>strtolower($student['grade'])==='daycare'?'external':'school','frequency'=>'quarter','care'=>'none','allowDays'=>1]
        + (!$legacy['n'] && $start>=$today?['joining'=>1]:[]),$today,$plans);
}
if ($setup && $a['planId']===-1) $a['rates']=$plans[-1]['rates'];
$rates=$a['rates'];
?>
<form method="post" class="fa-columns" data-arrangement="<?= $setup?'setup':'change' ?>">
<div class="fa-card">
<h2><?= $setup?'Set up fees':'Change care' ?></h2>
<?php fa_hidden($sid,$revision); ?>
<?php if ($setup): ?>
<?php if ($student['parent_phone']): ?>
<?php foreach ($children as $otherId=>$other):
    if ($otherId===$sid || $other['parent_phone']!==$student['parent_phone']) continue;
    $sibling=fa_query('SELECT arrangement FROM fee_accounts WHERE student_id=? AND active=1',[$otherId])->fetchColumn();
    if (!$sibling) continue;
    $copy=fa_decode($sibling); ?>
<button type="button" data-copy="<?= e(fa_json(array_intersect_key($copy,array_flip(['planId','pack','frequency','allowDays']))+['care'=>fa_care_at($copy,$today)])) ?>">Copy plan from <?= e(fa_name($other)) ?></button>
<?php endforeach; endif; ?>
<div class="fa-fields">
<label>Billing start<input required name="start" type="date" value="<?= e($a['start']) ?>"></label>
<label>Programme<select name="pack"><option value="school">Montessori school</option><option value="external" <?= $a['pack']==='external'?'selected':'' ?>>External daycare</option></select></label>
</div>
<input type="hidden" name="schoolHash" value="<?= hash('sha256',fa_json($plans[-1]['rates'])) ?>">
<label>Rate card<select name="planId"><?php foreach ($plans as $pid=>$plan): ?>
<option value="<?= $pid ?>" data-rates="<?= e(fa_json($plan['rates'])) ?>" <?= $pid===$a['planId']?'selected':'' ?>><?= e($plan['name']) ?></option>
<?php endforeach; ?></select></label>
<label data-school>School fee<select name="frequency"><?php foreach (['quarter','monthly'] as $code): ?><option value="<?= $code ?>" data-rate="<?= $code ?>" <?= $a['frequency']===$code?'selected':'' ?>><?= FA_LABELS[$code] ?></option><?php endforeach; ?></select></label>
<?php else: ?>
<p>Current plan · <?= FA_LABELS[fa_care_at($a,$today)] ?></p>
<label>Starting<input type="date" name="on" value="<?= max($a['start'],$today) ?>" min="<?= max($a['start'],$today) ?>" max="<?= fa_day($today,'+3 months') ?>" required></label>
<?php endif; ?>
<label><?= $setup?'Weekday care':'New care plan' ?><select name="care" required>
<?php if (!$setup): ?><option value="">Select a plan</option><?php endif; ?>
<?php foreach (array_unique(array_merge(fa_care_options('school'),fa_care_options('external'))) as $code):
    if (!$setup && !in_array($code,fa_care_options($a['pack']),true)) continue; ?>
<option data-rate="<?= $code ?>" value="<?= $code ?>" <?= $setup && $a['care']===$code?'selected':'' ?>><?= FA_LABELS[$code] ?><?= !$setup && $code!=='none'?' · '.fa_rupees($rates[$code]*100):'' ?></option>
<?php endforeach; ?></select></label>
<?php if ($setup): ?>
<label data-school><input type="checkbox" name="ukg" <?= $a['ukg']?'checked':'' ?>> UKG readiness <span data-price="ukg"></span> / month</label>
<label><input type="checkbox" name="allowDays" <?= $a['allowDays']?'checked':'' ?>> Allow Saturday and on-demand days</label>
<small>Half day <span data-price="halfDay"></span> · Full day <span data-price="fullDay"></span> · Billed when booked</small>
<label><input type="checkbox" name="joining" <?= $a['joining']?'checked':'' ?>> Include joining fees</label>
<small>Leave off for existing children. Annual renewal starts on the next anniversary.</small>
<div data-exception>
<label><input type="checkbox" name="exception" <?= $a['reason']?'checked':'' ?>> Change or waive admission · standard <span data-price="admission"></span></label>
<label data-waive>Admission amount (₹) · enter 0 to waive<input type="number" name="admission" min="0" step=".01" value="<?= fa_decimal($a['admission']) ?>"></label>
</div>
<?php endif; ?>
<label <?= $setup?'data-waive':'' ?>>Reason for change<textarea maxlength="250" name="reason" required><?= $setup?e($a['reason']):'' ?></textarea></label>
<?php if (!$setup): ?>
<p>Mid-month changes split the charge by calendar day. Any credit rolls forward.</p>
<div data-refund hidden><label><input type="checkbox" name="refund"> I have already refunded this credit. Record a refund instead.</label>
<div data-refund-fields hidden><?php fa_payment_fields($today); ?></div></div>
<?php endif; ?>
</div>
<div class="fa-card">
<div data-preview aria-live="polite"><?php if ($setup) fa_preview($a,$today); else echo '<p>Choose a plan to compare monthly charges.</p>'; ?></div>
<?php if ($setup): ?>
<?php if ($legacy['n']): ?><label><input type="checkbox" name="legacy" required> I checked the separate invoices for overlap.</label><?php endif; ?>
<label><input type="checkbox" name="reviewed" required> I checked the rates and billing start.</label>
<div class="fa-actions"><button name="op" value="draft" formnovalidate>Save draft</button>
<button name="op" value="activate" class="primary">Confirm and collect</button></div>
<?php else: ?><button class="primary" name="op" value="change">Apply change</button><?php endif; ?>
</div></form>
