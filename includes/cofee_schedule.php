<?php
declare(strict_types=1);

// Per-membership information from the group roster. It must not enter
// fa_bill, the ledger, reminder jobs or a child's contractual arrangement.
function cf_schedule_fields(array $row): ?array {
    $values=array_intersect_key($row,array_flip(['fee cycle','reference fee','fee basis','coverage from',
        'coverage transaction','coverage through','next installment amount','next request date','total pending','total due',
        'school start','review month','estimated fee','raised unpaid']));
    return array_filter($values,static fn($v)=>$v!=='' && $v!=='--')?$values:null;
}

function cf_schedule_row(array $v,string $group,string $start,string $end): array {
    $date=static fn($key)=>($v[$key]??'')==='--'?null:cf_date($v[$key]??'');
    $cycle=cf_normal($v['fee cycle']??'');
    $basis=cf_normal($v['fee basis']??'');
    fa_check(in_array($cycle,['','monthly','quarterly','annual','occasional','per use'],true),'Check fee cycle.');
    fa_check(in_array($basis,['','observed','confirmed','cofee'],true),'Check fee basis.');
    $fee=cf_amount($v['reference fee']??'');
    $next=cf_amount($v['next installment amount']??'');
    $pending=cf_amount($v['total pending']??'')??cf_amount($v['total due']??'');
    $raised=cf_amount($v['raised unpaid']??'')??cf_amount($v['total due']??'');
    fa_check($raised===null || ($raised>=0 && ($pending===null || $raised<=$pending)),'Check the raised unpaid balance.');
    $estimate=cf_amount($v['estimated fee']??'');
    foreach ([$fee,$next,$pending,$estimate] as $value) fa_check($value===null || $value>=0,'Negative group fee.');
    $request=$date('next request date');
    $from=$date('coverage from');
    $through=$date('coverage through');
    $term=$date('school start');
    $review=$date('review month');
    $limit=fa_day($start,'+1 year');
    fa_check(!$term || ($term>=$start && $term<$limit),'School start outside the financial year.');
    fa_check((!$from && !$through) || ($from && $through && $from<=$through && $through>=$start && $from<$limit),'Check the coverage period.');
    fa_check(!$next || $request,'A positive next instalment requires a request date.');
    fa_check(!$estimate || $review,'An estimated fee requires a review month.');
    fa_check(!$review || ($review>=$start && $review<$limit && (!$through || $review>$through)),'Check review month.');
    $tx=trim($v['coverage transaction']??'');
    fa_check(!$tx || $through,'Specify both dates for the covered transaction.');
    $asOf=$end;
    return compact('group','cycle','basis','fee','next','pending','raised','request','from','through','term','review','estimate','asOf','tx');
}

function cf_add_schedules(array &$report,array $members,?array $previous): void {
    $paid=[];
    foreach (cf_payment_rows($report) as $payment) $paid[$payment['tx']]=[$payment['person'],$payment['group']];
    foreach ($members as $row) {
        if (!$row['active']) continue;
        $key=cf_key($row);
        $group=cf_group($row['group']);
        $person=$report['people'][$key]??null;
        if (!$person || !$person['student'] || !in_array($group,$person['groups'],true)) continue;
        $old=$previous['people'][$key]??null;
        $schedule=$old && $old['student']===$person['student']?($old['schedules'][$group]??null):null;
        if (!empty($row['fee_fields'])) {
            $schedule=cf_schedule_row($row['fee_fields'],$group,$report['start'],$report['end']);
        }
        if (!empty($schedule['tx'])) fa_check(($paid[$schedule['tx']]??null)===[$key,$group],
            'Coverage must refer to a verified payment for this member and group.');
        if ($schedule) $report['people'][$key]['schedules'][$group]=$schedule;
    }
    foreach ($report['people'] as &$person) if (isset($person['schedules'])) ksort($person['schedules']);
    unset($person);
}

// Past requests and older roster data must never appear as new amounts due.
function cf_next_requests(array $students,string $today,string $asOf): array {
    $requests=[];
    foreach ($students as $id=>$child) foreach ($child['schedules']??[] as $s) {
        if ($s['asOf']!==$asOf || !$s['next'] || $s['request']<$today) continue;
        $requests[$s['request']][$id]=($requests[$s['request']][$id]??0)+$s['next'];
    }
    ksort($requests);
    return $requests;
}

// Display an allocation reminder on both enrolled profiles. This does not
// give the sibling a second copy of any CoFee receipt or parent access.
function cf_family_notes(array &$report,array $members,array $school,?array $previous,bool $allow): void {
    $names=[];
    foreach ($school as $id=>$child) if ($child['active']) $names[cf_normal($child['name'])][]=$id;
    foreach ($members as $row) {
        if (!$row['active']) continue;
        $key=cf_key($row);
        $id=$report['people'][$key]['student']??null;
        $name=cf_normal($row['family_review']??'');
        if ($name!=='') {
            fa_check($allow && $id && cf_group($row['group'])===CF_GROUPS['aftercare'] && count($names[$name]??[])===1,
                'Family allocation review needs an enrolled Aftercare match and a unique school sibling name.');
            $other=$names[$name][0];
            fa_check($other!==$id,'Choose a different child for family allocation review.');
        } elseif ($id && cf_group($row['group'])===CF_GROUPS['aftercare'] &&
            ($previous['people'][$key]['student']??null)===$id) {
            $other=$previous['people'][$key]['familyReview']??null;
        } else continue;
        if ($other && !empty($school[$other]['active'])) $report['people'][$key]['familyReview']=$other;
    }
}

function cf_family_review(array $report,array $children): array {
    $family=[];
    foreach ($report['people'] as $person) {
        $id=$person['student'];
        $other=$person['familyReview']??null;
        if (!$other || !isset($children[$id],$children[$other])) continue;
        $family[$id]=['other'=>$other,'owner'=>$id];
        $family[$other]=['other'=>$id,'owner'=>$id];
    }
    return $family;
}

// Carry human corrections only while the same verified receipt belongs to
// the same member, group and enrolled child. Never infer dates from payment order.
function cf_restore_periods(array &$report,?array $before): void {
    if (empty($before['periods'])) return;
    foreach (cf_payment_rows($report) as $row) {
        $period=$before['periods'][$row['tx']]??null;
        if ($period && $period['person']===$row['person'] && $period['group']===$row['group'] &&
            $period['student']===$report['people'][$row['person']]['student']) {
            $report['periods'][$row['tx']]=$period;
        }
    }
    if (isset($report['periods'])) ksort($report['periods']);
}

function cf_set_payment_period(PDO $db,string $branch,string $today,int $actor,int $sid,array $input): int {
    $scope=cf_collection_scope($branch);
    $start=cf_start($today);
    $tx=trim($input['tx']??'');
    $from=trim($input['from']??'');
    $through=trim($input['through']??'');
    fa_check($actor>0 && $sid>0 && $tx!=='','Choose a receipt.');
    if ($from!=='' || $through!=='') {
        fa_check(fa_date($from)<=fa_date($through),'Coverage must end on or after its start date.');
    }
    $saved=cf_run_transaction($db,$scope,true,static function() use ($db,$scope,$start,$input,$tx,$from,$through,$actor,$sid) {
        $report=cf_previous($db,$scope,$start);
        fa_check($report && $report['id']===(int)($input['revision']??0),'History has changed. Reload the child and try again.');
        $period=null;
        foreach (cf_payment_rows($report) as $row) {
            if ($row['tx']!==$tx || $report['people'][$row['person']]['student']!==$sid) continue;
            $period=['student'=>$sid,'person'=>$row['person'],'group'=>$row['group'],
                'from'=>$from?:null,'through'=>$through?:null,'revision'=>$report['id']];
            break;
        }
        fa_check($period!==null,'Choose a verified receipt for this child.');
        unset($report['id'],$report['digest'],$report['created']);
        $report['periods'][$tx]=$period;
        ksort($report['periods']);
        $json=cf_json($report);
        fa_check(strlen($json)<12000000,'Report exceeds the snapshot limit.');
        $insert=$db->prepare('INSERT INTO fee_cofee_runs(branch_key,fy_start,as_of,digest,actor_id,summary,snapshot) VALUES (?,?,?,?,?,?,?)');
        $insert->execute([cf_scope($scope),$start,$report['end'],hash('sha256',$json),$actor,cf_json($report['stats']),$json]);
        return ['id'=>(int)$db->lastInsertId()];
    });
    return $saved['id'];
}
