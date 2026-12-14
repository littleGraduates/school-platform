<?php
declare(strict_types=1);

function fa_hidden(int $id=0,int $revision=0): void { ?>
<input type="hidden" name="_csrf" value="<?= e(csrf_token()) ?>">
<input type="hidden" name="student_id" value="<?= $id ?>">
<input type="hidden" name="revision" value="<?= $revision ?>">
<input type="hidden" name="asof" value="<?= date('Y-m-d') ?>">
<?php }
function fa_line(string $label,string $value,string $detail='',string $style=''): void { ?>
<div class="fa-line <?= e($style) ?>"><div><?= e($label) ?><?php if ($detail!==''): ?><small><?= e($detail) ?></small><?php endif; ?></div><b><?= e($value) ?></b></div>
<?php }
function fa_metrics(array $b): void { ?>
<div class="fa-stats fa-account-stats">
<div><small>Due now</small><strong class="<?= $b['due']?'amber':'green' ?>"><?= fa_rupees($b['due']) ?></strong><?= $b['due']?'Including charges in grace':'All clear' ?></div>
<div><small>Coming up</small><strong><?= fa_rupees($b['soon']) ?></strong>Through <?= fa_short($b['end']) ?></div>
<div><small>Paid since start</small><strong><?= fa_rupees($b['paid']) ?></strong><?= $b['through']?'School paid to '.fa_short($b['through']):'Net of refunds' ?></div>
<div><small>Credit</small><strong class="green"><?= fa_rupees(fa_balance_credit($b)) ?></strong>For future bills</div>
</div>
<?php }
function fa_preview(array $a,string $today): void {
    $b=fa_bill($a,$today,[]);
    $total=0;
    echo '<h2>First bill · '.fa_short($a['start']).'</h2>';
    foreach ($b['rows'] as $row) {
        if ($row['on']!==$a['start']) continue;
        fa_line($row['label'],fa_rupees($row['amount']),$row['detail']);
        $total+=$row['amount'];
    }
    fa_line('On the start date',fa_rupees($total),'','fa-total');
    if ($a['start']<$today) fa_line('Including all months through today',fa_rupees($b['due']),'Backdated charges will be issued.');
    echo '<h3>Coming up</h3>';
    foreach ($b['rows'] as $row) if ($row['on']>max($today,$a['start'])) fa_line($row['label'],fa_rupees($row['amount']),fa_short($row['on']));
    $firstQuarter = fa_schedule($a,fa_day(substr($a['start'],0,7).'-01','+3 months'));
    fa_line('Through '.fa_short(fa_day(substr($a['start'],0,7).'-01','+3 months')),fa_rupees(array_sum(array_column($firstQuarter,'amount'))),'Includes the first bill and the next three billing dates');
    if ($a['pack']==='school') echo '<small>Resource renewal repeats yearly on the billing anniversary.</small>';
    echo '<small>Pay in advance · '.$a['rates']['grace'].' days of grace · '.fa_rupees($a['rates']['late']*100).' once per late month on recurring fees.</small>';
}
function fa_change_preview(array $new,array $before,array $after,array $refund,string $on): void {
    echo '<h2>What changes</h2>';
    $first=substr($on,0,7).'-01';
    for ($i=0;$i<2;$i++) {
        $month=fa_day($first,"+$i months");
        $key='care-'.substr($month,0,7);
        $row=fa_care_month($new,$month);
        fa_line('Care · '.fa_date($month)->format('M Y'),fa_rupees($before['rows'][$key]['amount']??0).' → '.fa_rupees($row['amount']),$row['detail']);
    }
    fa_line('Total due now',fa_rupees($after['due']));
    if ($refund) echo '<input type="hidden" data-credit name="refundAmount" value="'.(-array_sum($refund)).'">';
    if ($refund) fa_line('Available credit',fa_rupees(-array_sum($refund)),'Carried to the next eligible bill unless refunded.','green');
    echo '<small>School fees and existing receipts stay the same.</small>';
}
function fa_payment_fields(string $today): void { ?>
<div class="fa-fields">
<label>Method<select name="method"><?php foreach (FA_METHODS as $key=>$label): ?><option value="<?= $key ?>" <?= ($_GET['method']??'')===$key?'selected':'' ?>><?= $label ?></option><?php endforeach; ?></select></label>
<label>Date<input type="date" name="date" max="<?= $today ?>" value="<?= $today ?>" required></label>
<label>Reference<input name="reference" maxlength="80" placeholder="Transaction reference"></label>
</div>
<?php }
function fa_receipt_link(array $event,array $student): void {
    $path='/fees/receipt.php?t='.$event['receipt_key'];
    $number='R-'.str_pad((string)$event['id'],4,'0',STR_PAD_LEFT);
    $phone=preg_replace('/\D/','',$student['parent_phone']??'');
    if (strlen($phone)===10) $phone='91'.$phone;
    ?>
    <div class="fa-actions"><a class="fa-btn" target="_blank" rel="noopener" href="<?= e($path) ?>"><?= $number ?> · Print / PDF</a>
    <button type="button" data-share="<?= e($path) ?>">Copy link</button>
    <?php if ($phone): ?><button type="button" data-phone="<?= e($phone) ?>" data-share="<?= e($path) ?>">WhatsApp</button><?php endif; ?>
    <?php if (filter_var($student['parent_email'],FILTER_VALIDATE_EMAIL)): ?><button type="button" data-email="<?= e($student['parent_email']) ?>" data-share="<?= e($path) ?>">Email</button><?php endif; ?></div>
<?php }
