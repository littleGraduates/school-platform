<?php
declare(strict_types=1);

// A named service month in a care note is useful even when the money came
// in a different month. Leave mixed periods, day visits and adjustments alone.
function fa_care_note_month(string $note,string $fy): ?string {
    $note=preg_replace('/^full day care - /','',cf_normal($note));
    $note=preg_replace('/^(\w+ \d{2} daycare) \d{3,4} (am|pm) plan$/D','$1',$note);
    if (!preg_match('/^(?:(?:lg |full )?(?:after ?care|day ?care|afrercare)(?: payment)?[ -]+)?(jan(?:uary)?|feb(?:ruary)?|mar(?:ch)?|apr(?:il)?|may|jun(?:e)?|jul(?:y)?|aug(?:ust)?|sep(?:tember)?|oct(?:ober)?|ocober|nov(?:ember)?|dec(?:ember)?) *(\d{2}|\d{4})?(?: (?:after ?care|noon care|daycare))?$/D',$note,$m)) return null;
    $index=array_search($m[1]==='ocober'?'oct':substr($m[1],0,3),explode(' ','jan feb mar apr may jun jul aug sep oct nov dec'),true);
    $year=(int)substr($fy,0,4)+($index<3?1:0);
    if (isset($m[2]) && $m[2]!==substr((string)$year,-strlen($m[2]))) return null;
    return sprintf('%04d-%02d',$year,$index+1);
}

// The fee head identifies the service, even when the payer is a guardian,
// the charge was prorated, or the child subsequently changed billing cycle.
function fa_tuition_months(string $label): int {
    $head=cf_normal($label);
    if (preg_match('/^(?:quarterly fees?|term fees? *\( *3 months? *\))$/D',$head)) return 3;
    return in_array($head,['one month fee','monthly fee'],true)?1:0;
}

function fa_joining_tuition(array $row): ?array {
    if ($row['group']!==CF_GROUPS['joining'] || empty($row['items'])
        || array_sum(array_column($row['items'],'amount'))!==$row['amount']) return null;
    $parts=[];
    foreach ($row['items'] as $item) {
        $months=fa_tuition_months($item['label']);
        if ($months && $item['amount']>0) $parts[]=[$months,$item['amount']];
    }
    return count($parts)===1?$parts[0]:null;
}

// The receipt still contributes to collections once. Calendar rows show
// their own portion, including instalments paid under the same fee head.
function fa_joining_parts(array $row,bool $annual): array {
    $items=$row['items']??[];
    if (!$items || array_sum(array_column($items,'amount'))!==$row['amount']) return [];
    $parts=[];
    foreach ($items as $item) {
        $kind=match(cf_normal($item['label'])) {
            'admission charge','yearly starter kit','registration'=>'Joining',
            'annual resource renewal'=>'Renewal',
            'annual fee'=>$annual?'School fee':'Other',
            default=>fa_tuition_months($item['label'])?'School fee':'Other'
        };
        $parts[$kind]=($parts[$kind]??0)+$item['amount'];
    }
    return $parts;
}

// An older joining rate can differ from the current rate. Look for independent
// examples of the same labelled tuition item at the start of this school year.
function fa_joining_rates(array $report,array $students): array {
    $rates=[];
    foreach (cf_payment_rows($report) as $row) {
        if ($row['group']!==CF_GROUPS['joining'] || !($part=fa_joining_tuition($row))) continue;
        $id=$report['people'][$row['person']]['student'];
        $term=$students[$id]['schedules'][CF_GROUPS['yearly']]['term']??null;
        if ($term && substr($row['paid'],0,7)===substr($term,0,7) && $row['paid']<=fa_day($term,'+14 days')) {
            $rates[$term][$part[0]][$part[1]][$id]=true;
        }
    }
    return $rates;
}

function fa_service_note(array $r,string $fy): ?array {
    $note=cf_normal($r['notes']??'');
    if ($r['group']===CF_GROUPS['aftercare']) {
        if ($month=fa_care_note_month($note,$fy)) {
            $from=$month.'-01';
            return ['from'=>$from,'through'=>fa_day($from,'+1 month -1 day')];
        }
        // An explicit visit day, including a late payment with the weekday noted.
        if (preg_match('/^holiday daycare - *(?<day>\d{1,2}) *(?<month>[a-z]+)$/D',$note,$m)
            || preg_match('/^(?<month>[a-z]+) (?<day>\d{1,2}) (?<weekday>[a-z]+)$/D',$note,$m)) {
            $month=fa_care_note_month($m['month'],$fy);
            $day=(int)$m['day'];
            if (!$month || $day<1 || $day>(int)fa_date($month.'-01')->format('t')) return null;
            $from=sprintf('%s-%02d',$month,$day);
            if (isset($m['weekday']) && strtolower(fa_date($from)->format('l'))!==$m['weekday']) return null;
            return ['from'=>$from,'through'=>$from];
        }
    } elseif ($r['group']===CF_GROUPS['yearly']
        && preg_match('/^([a-z]+ \d{4}) (?:tuition )?fees?$/D',$note,$m) && ($month=fa_care_note_month($m[1],$fy))) {
        $from=$month.'-01';
        return ['from'=>$from,'through'=>fa_day($from,'+1 month -1 day')];
    }
    return null;
}

// A tentative month is only used if the rate and an adjacent period support it.
// Never shift a whole series to fill a missing payment.
function fa_candidate_month(string $paid): ?string {
    $day=(int)substr($paid,-2);
    $first=substr($paid,0,7).'-01';
    if ($day>=26) return fa_day($first,'+1 month');
    return $day<=15?$first:null;
}

// Read-only display projection. No suggestions enter the import, ledger, paid
// through date or upcoming charges. An explicit clear is also a human decision.
function fa_project_periods(array &$rows,array $report,array $students): void {
    $rates=fa_joining_rates($report,$students);
    $known=$streams=[];
    foreach ($rows as $i=>&$r) {
        if (!$r['childId']) continue;
        $id=$r['childId'];
        $care=$r['group']===CF_GROUPS['aftercare'];
        $joining=$r['group']===CF_GROUPS['joining'];
        $group=$care?CF_GROUPS['aftercare']:CF_GROUPS['yearly'];
        $s=$students[$id]['schedules'][$group]??[];
        $part=$joining?fa_joining_tuition($r):null;
        $annual=isset($s['annualReceipts'][$r['tx']]);
        if ($joining) {
            $r['joiningParts']=fa_joining_parts($r,$annual);
            if ($part || $annual) $r['tuitionMonths']=$annual?12:$part[0];
        }
        $oneOff=$joining?(!$part && !$annual && !cf_annual_item($r)):
            preg_match('/\b(?:late (?:fine|fee)|uniform)\b/i',$r['notes']??'');
        $r['serviceKind']=$oneOff?'One-time fee':($care?'Care':($joining?'Tuition':'School fee'));
        if ($annual) $r['period']??=['from'=>$s['from'],'through'=>$s['through']];
        if (!$r['period'] && !$oneOff && ($note=fa_service_note($r,$report['start']))) {
            $r['period']=$note+['suggested'=>true,'reason'=>'Receipt note'];
        }
        if ($r['period']!==null || isset($report['periods'][$r['tx']])) {
            if (!empty($r['period']['from']) && !$oneOff) $known[$id][$group][]=$r['period'];
            continue;
        }
        if ($oneOff || empty($s['term']) || empty($s['fee']) || !in_array($s['cycle'],['monthly','quarterly'],true)) continue;
        if ($joining && !$part) continue;
        if (!$joining && trim($r['notes']??'')!=='') continue;
        $step=$s['cycle']==='quarterly'?3:1;
        [$length,$amount]=$part??[$step,$r['amount']];
        if ($length!==$step || $amount<=0) continue;
        $streams[$id][$group][]=['index'=>$i,'amount'=>$amount,'joining'=>$joining];
    }
    unset($r);
    foreach ($streams as $id=>$groups) foreach ($groups as $group=>$stream) {
        $s=$students[$id]['schedules'][$group];
        $step=$s['cycle']==='quarterly'?3:1;
        $term=$s['term'];
        $stream=array_reverse($stream); // activity is newest first
        $candidates=[];
        for ($k=0;$k<count($stream);$k++) {
            $entry=$stream[$k];
            $row=$rows[$entry['index']];
            $from=fa_candidate_month($row['paid']);
            $amount=$entry['amount'];
            $other=$stream[$k+1]??null;
            // Instalments may straddle months. Both must fit in one quarter
            // and reconcile exactly to an observed or agreed tuition rate.
            if (!$from && $step===3 && $other && $amount<$s['fee']) $from=substr($row['paid'],0,7).'-01';
            if (!$from && $entry['joining'] && $amount===$s['fee']) $from=fa_day(substr($row['paid'],0,7).'-01','+1 month');
            if (!$from || $from<$term) continue;
            $through=fa_day($from,"+$step months -1 day");
            $indexes=[$entry['index']];
            $matches=static fn($value)=>$value===$s['fee'] ||
                ($entry['joining'] && $from===$term && count($rates[$term][$step][$value]??[])>=2);
            if (!$matches($amount)) {
                if (!$other || $other['joining']!==$entry['joining'] || !$matches($amount+$other['amount'])
                    || $rows[$other['index']]['paid']>$through) continue;
                $indexes[]=$other['index'];
                $k++;
            }
            $atStart=$from===$term && $entry['joining'] && count($rates[$term][$step][$amount]??[])>=2;
            $candidates[]=compact('from','through','indexes','atStart');
        }
        $anchors=$known[$id][$group]??[];
        foreach ($candidates as $k=>$candidate) {
            ['from'=>$from,'through'=>$through,'indexes'=>$indexes]=$candidate;
            $supported=$candidate['atStart'];
            foreach (array_merge($anchors,array_diff_key($candidates,[$k=>true])) as $other) {
                if ($from<=$other['through'] && $through>=$other['from']) continue 2;
                if (fa_day($through,'+1 day')===$other['from'] || fa_day($other['through'],'+1 day')===$from) $supported=true;
            }
            if (!$supported) continue;
            $reason=ucfirst($s['cycle']).' payment pattern'.(count($indexes)>1?' · Split payment':'');
            foreach ($indexes as $i) $rows[$i]['period']=compact('from','through','reason')+['suggested'=>true];
        }
    }
}

// Joining validity is separate from tuition on a mixed receipt. It never
// determines a new payment request, entitlement to tuition or re-enrolment.
function fa_joining_validity(array &$r): void {
    if ($r['group']!==CF_GROUPS['joining'] || !$r['childId']) return;
    $labels=array_intersect_key($r['joiningParts']??[],['Joining'=>true,'Renewal'=>true]);
    if (!$labels || ($r['period']!==null && empty($r['period']['from']))) return;
    $standalone=$r['serviceKind']==='One-time fee';
    $from=$r['period']['from']??$r['paid'];
    $validity=['from'=>$from,'through'=>fa_day($from,'+1 year -1 day'),
        'suggested'=>true,'reason'=>isset($r['period']['from'])?'Tuition start':'Receipt date · check service start'];
    if ($standalone) $r['period']??=$validity;
    $r['validity']=['labels'=>array_keys($labels)]+($standalone?$r['period']:$validity);
}

function fa_validity_label(array $v): string {
    return (!empty($v['suggested'])?'Suggested · ':'').implode(' and ',$v['labels']).' valid from '.fa_short($v['from']).' through '.fa_short($v['through']);
}

function fa_joining_label(array $row): string {
    $cycle=match($row['tuitionMonths']??0) {1=>'Monthly',3=>'Quarterly',12=>'Annual',default=>null};
    return $cycle?$cycle.' tuition at joining · '.fa_rupees($row['joiningParts']['School fee']).' received':'';
}

function fa_service_label(array $row,?string $category=null): string {
    $p=$row['period']??null;
    $validity=isset($row['validity'])?fa_validity_label($row['validity']):'';
    if (isset($row['joiningParts'])) {
        if (in_array($category,['Joining','Resources'],true)) {
            $v=$row['validity']??null;
            if (!$v) return 'Validity dates needed';
            $v['labels']=[$category==='Resources'?'Renewal':'Joining'];
            return fa_validity_label($v);
        }
        if ($category==='Tuition') $validity='';
        elseif ($category!==null) return '';
        if ($category===null && ($description=fa_joining_label($row))) {
            return $description.' · '.fa_service_label($row,'Tuition').($validity?' · '.$validity:'');
        }
    }
    if (($row['serviceKind']??'')==='One-time fee' && $validity) return $validity;
    if (empty($p['from'])) return (($row['serviceKind']??'')==='One-time fee'?'One-time fee · No service period':'Service dates needed').($validity?' · '.$validity:'');
    $prefix=($row['serviceKind']??'')==='Tuition'?'Tuition':'Service';
    return (!empty($p['suggested'])?'Suggested · ':'').$prefix.' from '.fa_short($p['from']).' through '.fa_short($p['through']).($validity?' · '.$validity:'');
}
