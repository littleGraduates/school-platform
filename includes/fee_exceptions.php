<?php
declare(strict_types=1);

// A concession changes one charge only. Attendance never changes a charge.
// The private explanation lives in the audit event, not in parent documents.
function fa_apply_exceptions(array $a,array &$rows): void {
    foreach ($a['extras']??[] as $key=>$extra) {
        $rows[$key]=fa_charge($extra['label'],$extra['on'],$extra['amount'],'Additional service',0);
    }
    foreach ($a['adjustments']??[] as $key=>$adjustment) {
        if (str_starts_with($key,'late-')) {
            // Unlike scheduled charges, a posted late fee only has its net value in the ledger.
            $rows[$key]=$adjustment['original'];
        }
        if (!isset($rows[$key])) continue;
        $row=&$rows[$key];
        $discount=min($row['amount'],$adjustment['discount']);
        $row['amount']-=$discount;
        $row['discount']=$discount;
        $row['detail']=($row['detail']!==''?$row['detail'].' · ':'').'Less '.fa_rupees($discount).' approved adjustment';
        unset($row);
    }
}

function fa_adjust(array $a,array $in,string $today,array $ledger): array {
    $action=$in['action']??'';
    $names=['reduce'=>'Reduced','waive'=>'Waived','pause'=>'Paused for one billing period',
        'credit'=>'Credited','refund'=>'Refund recorded','extra'=>'Added'];
    fa_check(isset($names[$action]),'Choose an adjustment type.');
    $reason=fa_text($in,'reason',250);
    if (!empty($in['dates'])) {
        $dates=array_unique(explode(',',$in['dates']));
        fa_check(count($dates)<=31,'Review one month at a time.');
        foreach ($dates as $date) fa_date($date);
        $reason.=' · Dates reviewed '.implode(', ',$dates);
    }
    $refund=[];
    $bill=fa_bill($a,$today,$ledger);
    if ($action==='extra') {
        $label=fa_text($in,'label',80);
        $amount=fa_money_input($in,'amount');
        fa_check($amount>0,'Enter the additional charge.');
        $a['extras']['extra-'.bin2hex(random_bytes(8))]=['label'=>$label,'amount'=>$amount,'on'=>$today];
        $desc='Added '.$label.' · '.fa_rupees($amount);
    } else {
        $key=$in['charge']??'';
        $row=$bill['rows'][$key]??null;
        fa_check($row && $row['amount']>0,'Select a charge with a positive amount.');
        $old=$row['amount'];
        if ($action==='pause') {
            fa_check(fa_recurring($key,$row),'Choose a recurring charge to pause.');
        }
        $amount=in_array($action,['waive','pause'],true)?$old:fa_money_input($in,'amount');
        fa_check($amount>0 && $amount<=$old,'The adjustment must be positive and cannot exceed the charge.');
        $new=$old-$amount;
        $excess=max(0,min($row['paid'],$old)-$new);
        if (in_array($action,['refund','credit'],true)) {
            fa_check($excess===$amount,'Select a fully paid charge. Use Reduce fee for partial payments.');
        }
        if ($action==='refund') {
            fa_check(isset($in['confirmed']) && !empty($ledger[$key]['id']),'Confirm the refund was already paid to the family.');
            $cash=fa_query("SELECT COALESCE(SUM(amount),0) FROM fee_payments WHERE invoice_id=? AND method<>'other'",
                [$ledger[$key]['id']])->fetchColumn();
            fa_check($amount<=(int)round(100*(float)$cash),'Cannot refund a transferred credit as cash.');
            $refund=[$key=>-$amount];
        }
        if (str_starts_with($key,'late-') && !isset($a['adjustments'][$key])) {
            $a['adjustments'][$key]['original']=fa_charge($row['label'],$row['on'],$old,$row['detail'],0);
        }
        $a['adjustments'][$key]['discount']=($a['adjustments'][$key]['discount']??0)+$amount;
        $desc=$names[$action].' · '.$row['label'].' · '.fa_short($row['on']).' · '.fa_rupees($old).' → '.fa_rupees($new);
        if ($excess && !$refund) $desc.=' · '.fa_rupees($excess).' carried forward';
    }
    return [$a,$desc.' · '.$reason,$refund];
}
