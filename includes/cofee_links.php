<?php
declare(strict_types=1);
require_once __DIR__.'/fee_service_periods.php';

// A review belongs to one CoFee identity (full label, phone and admission
// number) in the current branch, report type and financial year. Never link
// siblings by a shared number, or use a contact as the child identifier.
function cf_reviews(array $members,array $school,array $prior,bool $allow): array {
    $byName=$byPhone=$reviews=$specified=[];
    foreach ($school as $id=>$child) {
        if (!$child['active']) continue;
        $byName[cf_normal($child['name'])][]=$id;
        foreach ($child['phones'] as $phone) $byPhone[$phone][$id]=true;
    }
    foreach ($members as $row) {
        if (!$row['active']) continue;
        $key=cf_key($row);
        $name=cf_normal($row['review_child']??'');
        $basis=cf_normal($row['review_basis']??'');
        $old=$prior[$key]??null;
        if ($name!=='' || $basis!=='') {
            fa_check($allow,'Enable reviewed links to import the review columns.');
            fa_check(in_array($basis,['phone','confirmed'],true) && count($byName[$name]??[])===1,
                'Use phone or confirmed and a unique, enrolled school name for '.$row['name'].'.');
            $link=['student'=>$byName[$name][0],'basis'=>$basis];
            fa_check(!$old || $old['student']===$link['student'],'A previous link points to another child. Review '.$row['name'].'.');
        } else $link=$old;
        if (array_key_exists($key,$specified)) {
            fa_check($specified[$key]===$link,'Use the same review on all memberships for '.$row['name'].'.');
        }
        $specified[$key]=$link;
        if (!$link) continue;
        $id=$link['student'];
        $child=$school[$id]??null;
        fa_check($child && $child['active'],'The reviewed child is no longer enrolled. Check '.$row['name'].'.');
        $phoneIds=array_keys($byPhone[$row['phone']]??[]);
        if ($link['basis']==='phone') {
            fa_check(strlen($row['phone'])===10 && $phoneIds===[$id],
                'The parent phone must match only the selected child. Check '.$row['name'].'.');
        }
        fa_check(!$phoneIds || in_array($id,$phoneIds,true),'Phone points to another child for '.$row['name'].'.');
        fa_check(!$row['admission'] || cf_normal($row['admission'])===cf_normal($child['admission']),
            'Admission number conflicts for '.$row['name'].'.');
        $same=$byName[cf_child($row['name'])]??[];
        fa_check(!$same || in_array($id,$same,true),'Child name conflicts for '.$row['name'].'.');
        $reviews[$key]=$link;
    }
    ksort($reviews);
    return $reviews;
}

// A parent may use different labels for different groups. One child must
// never acquire two members in the same group through a reviewed link.
function cf_check_aliases(array $keys,array $people,array $reviews): bool {
    if (!array_intersect_key($reviews,array_flip($keys))) return false;
    $seen=[];
    foreach ($keys as $key) {
        $person=$people[$key];
        fa_check(!$person['issues'] && $person['roster'],'Resolve repeated or conflicting members before linking.');
        foreach ($person['groups'] as $group=>$_) {
            fa_check(!isset($seen[$group]),'Two members would link to one child in '.$group.'. Check the roster.');
            $seen[$group]=true;
        }
    }
    return true;
}

// Annual tuition can be collected in instalments under a different payer
// label in Joining. A resource renewal or the whole receipt is not tuition.
function cf_annual_item(array $row): int {
    if ($row['group']!==CF_GROUPS['joining']) return 0;
    foreach ($row['items']??[] as $item) {
        if (cf_normal($item['label'])==='annual fee') return $item['amount'];
    }
    return 0;
}

// Aggregate labels within one snapshot only. Never add the same receipts
// across imports, or combine these amounts with the school ledger.
function cf_by_student(array $report): array {
    $out=$annual=[];
    foreach ($report['people'] as $key=>$p) {
        $id=$p['student'];
        if (!$id) continue;
        $out[$id]??=['received'=>0,'labels'=>[],'groups'=>[],'payments'=>0,'latest'=>null,'reviewed'=>false];
        $out[$id]['received']+=$p['received']??0;
        $out[$id]['labels'][]=$p['name'];
        foreach ($p['schedules']??[] as $group=>$schedule) {
            $period=$report['periods'][$schedule['tx']??'']??null;
            if ($period && ($schedule['from']!==$period['from'] || $schedule['through']!==$period['through'])) {
                $schedule['from']=$period['from'];
                $schedule['through']=$period['through'];
                $schedule['estimate']=$schedule['review']=null;
            }
            $out[$id]['schedules'][$group]=$schedule;
        }
        $out[$id]['reviewed']=$out[$id]['reviewed'] || isset($report['reviews'][$key]);
        foreach ($p['groups']??[] as $g) $out[$id]['groups'][$g]=0;
    }
    foreach (cf_payment_rows($report) as $row) {
        $id=$report['people'][$row['person']]['student'];
        if (!$id) continue;
        $portion=cf_annual_item($row);
        if ($portion>0) $annual[$id][$row['tx']]=$portion;
        if ($part=fa_joining_tuition($row)) {
            [$months,$paid]=$part;
            $out[$id]['joiningTuition'][$months]=($out[$id]['joiningTuition'][$months]??0)+$paid;
        }
        $out[$id]['payments']++;
        $method=trim($row['method']??'')?:'Unspecified';
        $out[$id]['methods'][$method]=($out[$id]['methods'][$method]??0)+$row['amount'];
        $out[$id]['latest']=max($out[$id]['latest'],$row['paid']);
        $out[$id]['groups'][$row['group']]=($out[$id]['groups'][$row['group']]??0)+$row['amount'];
    }
    $year=CF_GROUPS['yearly'];
    foreach ($annual as $id=>$receipts) {
        $s=$out[$id]['schedules'][$year]??null;
        if (!$s || $s['cycle']!=='annual' || !$s['term'] || !$s['fee'] || $s['fee']!==array_sum($receipts)
            || $s['pending']!==0 || $s['next'] || $s['review'] || $s['from'] || $s['tx']) continue;
        $dates=fa_annual_tuition_dates($s['term']);
        foreach (array_intersect_key($report['periods']??[],$receipts) as $manual) {
            if ($manual['from']!==$dates['from'] || $manual['through']!==$dates['through']) continue 2;
        }
        $s=$dates+$s;
        $s['annualReceipts']=$receipts;
        $out[$id]['joiningTuition'][12]=array_sum($receipts);
        $out[$id]['schedules'][$year]=$s;
    }
    foreach (cf_raised_fees($report) as $id=>$raised) $out[$id]['raised']=$raised;
    return $out;
}

// April resets collection totals. Only the overlapping service dates and
// tuition amount follow an enrolled child into the next financial year.
function cf_prepaid_terms(array $previous,array $children,string $today): array {
    $terms=[];
    foreach (cf_by_student($previous) as $id=>$child) {
        $s=$child['schedules'][CF_GROUPS['yearly']]??null;
        if (!isset($children[$id],$s['annualReceipts']) || $s['from']>=cf_start($today) ||
            $s['through']<cf_start($today) || substr($s['renewal'],0,7)<substr($today,0,7)) continue;
        $terms[$id]=array_intersect_key($s,array_flip(['from','through','renewal','fee']));
    }
    return $terms;
}

// Only verified paid transactions from the selected snapshot belong in Fees.
// Keep one row per transaction, including split fee heads and family aliases.
function cf_payment_rows(array $report): Generator {
    foreach ($report['rows'] as $row) {
        if (!isset($row['sources']['paid']) || $row['amount']<=0 ||
            in_array('Unverified payment or conflicting transaction ID',$row['issues'],true)) continue;
        yield $row;
    }
}

// The account and directory use the same receipt dates. A payment date never
// implies a coverage period, booking, outstanding amount or next charge.
function cf_fee_activity(array $report,array $enrolled,?int $studentId=null): array {
    $rows=$months=$days=$groups=[];
    $linked=$received=$count=0;
    foreach (cf_payment_rows($report) as $row) {
        $person=$report['people'][$row['person']];
        $id=isset($enrolled[$person['student']])?(int)$person['student']:null;
        if ($studentId!==null && $id!==$studentId) continue;
        $row['childId']=$id;
        $row['payer']=$person['name'];
        $schedule=$person['schedules'][$row['group']]??null;
        $row['period']=$report['periods'][$row['tx']]??(($schedule['tx']??null)===$row['tx']?$schedule:null);
        $rows[]=$row;
        $date=$row['paid'];
        $month=substr($date,0,7);
        $group=$row['group'];
        $amount=$row['amount'];
        $months[$month]=($months[$month]??0)+$amount;
        $days[$date]=($days[$date]??0)+$amount;
        $groups[$group]=($groups[$group]??0)+$amount;
        $received+=$amount;
        if ($id!==null) {
            $linked+=$amount;
            $count++;
        }
    }
    krsort($months);
    ksort($groups);
    usort($rows,static fn($a,$b)=>[$b['paid'],$b['tx']]<=>[$a['paid'],$a['tx']]);
    if ($rows) fa_project_periods($rows,$report,cf_by_student($report));
    foreach ($rows as &$receipt) fa_joining_validity($receipt);
    unset($receipt);
    return compact('received','linked','count','rows','days','months','groups');
}

// Compare amounts within groups. Keep different children, fee heads and
// payment dates distinct. These observations never select a plan or rate.
function cf_payment_patterns(array $activity,array $students): array {
    $history=$annual=$patterns=[];
    foreach ($activity['rows'] as $row) {
        $id=$row['childId'];
        if (!$id) continue;
        if ($row['group']===CF_GROUPS['joining']) {
            $year=CF_GROUPS['yearly'];
            $s=$students[$id]['schedules'][$year]??[];
            if (isset($s['annualReceipts'][$row['tx']])) $annual[$id]=$s['fee'];
            // Do not promote a partial instalment or an older cycle to a recurring rate.
            if (($part=fa_joining_tuition($row)) && $part[1]===($s['fee']??null)
                && $s['cycle']===($part[0]===3?'quarterly':'monthly')) {
                $history[$year][$id][$part[1]][$row['paid']]=true;
            }
            continue;
        }
        $history[$row['group']][$id][$row['amount']][$row['paid']]=true;
    }
    foreach ([CF_GROUPS['yearly'],CF_GROUPS['aftercare']] as $group) {
        foreach ($students as $id=>$student) {
            if (!isset($student['groups'][$group])) continue;
            $amounts=$history[$group][$id]??[];
            // Rows are newest first. Stable sorting picks the most recent tie.
            uasort($amounts,static fn($a,$b)=>count($b)<=>count($a));
            $amount=array_key_first($amounts);
            $dates=array_keys($amounts[$amount]??[]);
            $key=$amount?'amount-'.$amount:'other';
            if (!$amount && $group===CF_GROUPS['yearly'] && isset($annual[$id])) {
                $amount=$annual[$id];
                $key='annual-'.$amount;
            }
            $patterns[$group][$key]['amount']=$amount;
            $patterns[$group][$key]['children'][$id]=$dates;
        }
        if (isset($patterns[$group])) uasort($patterns[$group],static fn($a,$b)=>count($b['children'])<=>count($a['children']));
    }
    return $patterns;
}
