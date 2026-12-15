<?php
declare(strict_types=1);

require_once __DIR__.'/cofee_reports.php';

// A collections export has payment lines, no reliable bill totals or due dates.
// Keep it on its own history so a shorter report cannot replace a full comparison.
function cf_collection_scope(string $branch): string {
    return "collections-only\0".$branch;
}

function cf_collections(string $path,string $start,string $end): array {
    [$headers,$rows]=cf_sheet($path);
    $headers=array_map('cf_header',$headers);
    $required=['name','group name','fee head','amount paid','utr','invoice id','paid on','settled on',
        'status','paid via','type','quick collect notes','transaction id'];
    fa_check(!array_diff($required,$headers) && count($headers)===count(array_unique($headers)),
        'Use the CoFee Collection Report with all 13 payment columns.');
    fa_check(count($rows)<=15000,'Too many payment lines.');
    $payments=$unpaid=$outside=[];
    $copies=0;
    foreach ($rows as $i=>$cells) {
        if (array_map('cf_header',$cells)===$headers) continue;
        try {
            $r=array_combine($headers,array_map('cf_blank',$cells));
            fa_check(mb_check_encoding($r,'UTF-8'),'Use UTF-8.');
            $group=cf_group($r['group name']);
            $type=cf_normal($r['type']);
            $tx=$r['transaction id'];
            if (!$group || !in_array($type,['quick collect','group'],true)) {
                $outside[$tx?:'row-'.$i]=true;
                continue;
            }
            $amount=cf_amount($r['amount paid']);
            $status=cf_normal($r['status']);
            fa_check($tx!=='' && $r['name']!=='','Missing transaction ID or member name.');
            if ($status==='not paid' && $amount===0 && !$r['paid on']) {
                $notice=['name'=>$r['name'],'group'=>$group,'notes'=>$r['quick collect notes'],'tx'=>$tx];
                fa_check(!isset($unpaid[$tx]) || $unpaid[$tx]===$notice,'Conflicting unpaid request details.');
                $unpaid[$tx]=$notice;
                continue;
            }
            $paid=cf_date($r['paid on']);
            $settled=cf_date($r['settled on']);
            fa_check($status==='paid' && $amount>0 && $r['invoice id']!=='','Check amount, payment status and invoice ID.');
            fa_check($paid && $paid>=$start && $paid<=$end && (!$settled || $settled>=$paid),'Check paid and settled dates.');
            $base=['name'=>$r['name'],'group'=>$group,'phone'=>'','admission'=>'','invoice'=>$r['invoice id'],
                'paid'=>$paid,'settled'=>$settled,'generated'=>null,'due'=>null,'tx'=>$tx,'status'=>'Paid',
                'method'=>$r['paid via'],'type'=>$r['type'],'utr'=>$r['utr'],'balance'=>null,'total'=>null,
                'paid_to_date'=>null,'settlement'=>null,'notes'=>$r['quick collect notes']];
            $payments[$tx]??=['base'=>$base,'items'=>[]];
            fa_check($payments[$tx]['base']===$base,'Conflicting details for the same transaction.');
            $head=$r['fee head'];
            $key=cf_normal($head);
            if (isset($payments[$tx]['items'][$key])) {
                fa_check($payments[$tx]['items'][$key]['amount']===$amount,'Conflicting amounts for the same fee item.');
                $copies++;
                continue;
            }
            $payments[$tx]['items'][$key]=['label'=>$head,'amount'=>$amount];
        } catch (DomainException $e) {
            throw new DomainException('Line '.($i+2).' · '.$e->getMessage());
        }
    }
    fa_check(!array_intersect_key($payments,$unpaid+$outside) && !array_intersect_key($unpaid,$outside),'Transaction appears in conflicting statuses or groups.');
    $paid=[];
    foreach ($payments as $p) {
        $items=$p['items'];
        fa_check(count($items)===1 || !isset($items['']),'An unlabelled amount overlaps a split payment.');
        ksort($items);
        $paid[]=$p['base']+['items'=>array_values($items),'head'=>implode(' · ',array_filter(array_column($items,'label'))),
            'amount'=>array_sum(array_column($items,'amount'))];
    }
    fa_check((bool)$paid,'No payments in the three selected groups.');
    ksort($unpaid);
    return ['paid'=>$paid,'unpaidRequests'=>array_values($unpaid),'collections'=>['unpaid'=>count($unpaid),'outside'=>count($outside),'copies'=>$copies]];
}
