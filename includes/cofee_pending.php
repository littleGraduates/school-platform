<?php
declare(strict_types=1);

// The original export saved paid receipts only. Restore the nine separately
// verified open requests for that snapshot without storing names, contact
// details, student IDs or transaction IDs in source. Match a complete set of
// receipts per membership and its exact roster amounts. Fail closed on drift.
function cf_initial_requests(array $report): array {
    if (($report['end']??'')!=='2026-12-15' || ($report['start']??'')!=='2026-04-01') return [];
    $matched=[];
    $evidence=[
        '2b109a571dbdc049cbd88099fb4e50150f437110c65dae51bbf1151d8eb7e7ed'=>[2,''],
        '5443f764dec0fda29c5cb44345058ae31989db936c4b4dd3dedcd86f60f1e55f'=>[1,'November · 7 days'],
        '671423b6d2ff9e073bb1f0e39ddbf2c8c35daec80821ed9650282fc57f276e5d'=>[1,''],
        '6f4a7f163856cc9bbfb96fe324fd263804d98a166c1c561890443d2bc5632a36'=>[1,'December'],
        'b288329e601997397ebb02281f9b854583634cff1b2fa232c9b74f268fb7ca1e'=>[1,'December'],
        'd47ff8b8fe8ac3e393eec5fff6cdb0bf5064e1aa7980a1e0e7024423b09e5e72'=>[1,'December'],
        'd577981914d0807643c0c971d0c57b49ba17933fa9130d8576d21b1179b8b887'=>[1,''],
        'f004b4ea919a87c129e7dac088d54b7f1d36204644c739d8ddb5539ee0a42842'=>[1,''],
    ];
    $receipts=[];
    foreach (cf_payment_rows($report) as $r) $receipts[$r['person']][$r['group']][]=$r['tx'];
    foreach ($receipts as $person=>$groups) foreach ($groups as $group=>$ids) {
        $s=$report['people'][$person]['schedules'][$group]??null;
        if (!$s || !$s['pending'] || $s['asOf']!==$report['end']) continue;
        sort($ids,SORT_STRING);
        $key=hash('sha256',cf_json([$group,$person,$ids,$s['fee'],$s['pending'],$s['next']]));
        if (!isset($evidence[$key])) continue;
        [$count,$month]=$evidence[$key];
        $matched[$person][$group]=array_fill(0,$count,['notes'=>$month]);
        unset($evidence[$key]);
    }
    return $evidence?[]:$matched;
}

// A zero paid amount confirms status only. Do not use a future instalment,
// an estimated rate or the entire tuition contract as today's balance.
function cf_raised_fees(array $report): array {
    $initial=cf_initial_requests($report);
    $requests=$report['unpaidRequests']??$initial;
    $raised=[];
    foreach ($requests as $key=>$groups) foreach ($groups as $group=>$entries) {
        $member=$report['people'][$key]??null;
        $id=$member['student']??null;
        if (!$id || !in_array($group,$member['groups'],true) || !$entries) continue;
        $s=$member['schedules'][$group]??null;
        $count=count($entries);
        $amount=null;
        if ($s && $s['asOf']===$report['end']) {
            if (isset($s['raised'])) $amount=$s['raised']?:null;
            elseif (count($initial[$key][$group]??[])===$count) {
                // The verified group controls reconcile each tuition request
                // at the agreed rate, and each care balance at Total due.
                $amount=$group===CF_GROUPS['yearly']?$count*$s['fee']:$s['pending'];
            }
        }
        $notes=array_values(array_unique(array_filter(array_column($entries,'notes'))));
        $raised[$id][$group]=compact('count','amount','notes');
    }
    return $raised;
}

function cf_raised_summary(array $students): array {
    $count=$total=$unknown=$children=0;
    foreach ($students as $student) {
        if (empty($student['raised'])) continue;
        $children++;
        foreach ($student['raised'] as $item) {
            $count+=$item['count'];
            if ($item['amount']===null) $unknown+=$item['count'];
            else $total+=$item['amount'];
        }
    }
    return compact('count','total','unknown','children');
}
