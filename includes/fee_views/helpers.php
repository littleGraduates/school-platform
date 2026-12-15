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
<label>Method<select name="method"><?php foreach (FA_METHODS as $key=>$label): ?><option value="<?= $key ?>" <?= ($_GET['method']??'')===$key?'selected':'' ?>><?= $key==='cofee'?'Legacy payment link':e($label) ?></option><?php endforeach; ?></select></label>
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

function fp_preview_rates(array $d): void {
    echo '<strong class="fp-rate">'.e(fp_rate($d)).'</strong>';
    foreach ($d['items'] as $i) fa_line($i['label'],fa_rupees(100*$i['amount']),FP_CYCLES[$i['cycle']].($i['optional']?' · Optional':''));
}

function fp_bill_preview(array $new,?array $old,string $token): void {
    $start=$new['start'];
    $end=fa_day(substr($start,0,7).'-01','+4 months -1 day');
    $first=$next=[];
    $schedule=fa_schedule($new,$end);
    foreach ($schedule as $row) {
        if ($row['on']<$start) continue;
        if ($row['on']===$start) $first[]=$row;
        else $next[]=$row;
    }
    usort($next,fn($l,$r)=>strcmp($l['on'],$r['on']));
    $total=array_sum(array_column($first,'amount'));
    $sum=$total+array_sum(array_column($next,'amount'));
    if ($old) {
        $prior=fa_schedule($old,$end);
        fa_apply_exceptions($old,$prior);
        $prior=array_filter($prior,fn($r)=>$r['on']>=$start);
        $was=array_sum(array_column($prior,'amount'));
        echo '<h3>Impact through '.fa_short($end).'</h3>';
        fa_line('Scheduled charges',fa_rupees($was).' → '.fa_rupees($sum),'Change of '.fa_rupees($sum-$was));
    }
    echo '<h3>First bill · '.fa_short($start).'</h3>';
    foreach ($first as $row) fa_line($row['label'],fa_rupees($row['amount']),$row['detail']);
    fa_line('On start date',fa_rupees($total),'','fa-total');
    echo '<h3>Upcoming charges</h3>';
    foreach ($next as $row) fa_line($row['label'],fa_rupees($row['amount']),fa_short($row['on']).' · Pay by '.fa_short($row['until']).' '.$row['detail']);
    fa_line('Through '.fa_short($end),fa_rupees($sum),'Includes the first bill. Future bookings and late fees excluded.');
    echo '<input type="hidden" form="fp-assignment" name="token" value="'.$token.'">';
}
