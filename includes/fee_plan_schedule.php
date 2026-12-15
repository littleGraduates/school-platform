<?php
declare(strict_types=1);

// The latest arrangement can be future-dated. Resolve each period against its agreement.
function fp_at(array $a,string $date): array {
    foreach ($a['past']??[] as $prior) {
        if ($date<$prior['end']) return $prior;
    }
    return $a;
}
function fp_slots(array $a): array {
    if (!isset($a['definition'])) return fa_care_options($a['pack']);
    return array_merge(['none'],array_intersect(FP_SLOTS,array_keys($a['rates'])));
}
function fp_day_codes(array $a): array {
    return array_intersect(FP_DAYS,array_keys($a['rates']));
}
function fa_schedule(array $a,string $through): array {
    $segments=$a['past']??[];
    unset($a['past']);
    $segments[]=$a;
    $rows=[];
    foreach ($segments as $s) {
        $end=min($through,isset($s['end'])?fa_day($s['end'],'-1 day'):$through);
        if ($end<$s['start']) continue;
        $s['days']=array_filter($a['days'],fn($day)=>$day>=$s['start'] && $day<($s['end']??'9999'),ARRAY_FILTER_USE_KEY);
        $rows+=isset($s['definition'])?fp_schedule($s,$end):fa_legacy_schedule($s,$end);
    }
    return $rows;
}

function fp_schedule(array $a,string $end): array {
    $d=$a['definition'];
    $start=$a['start'];
    $first=substr($start,0,7).'-01';
    $anchor=$a['anchor']??$start;
    $grace=$d['grace'];
    $rows=[];
    foreach ($d['items'] as $item) {
        if ($item['binding']!=='' || !in_array($item['id'],$a['selected'],true)) continue;
        $cycle=$item['cycle'];
        if ($cycle==='use') continue;
        $prefix=$item['type']==='tuition'?'school':'item-'.$item['id'];
        $rate=$item['amount'];
        if ($cycle==='once') {
            if (!$a['joining']) continue;
            $override=$item['type']==='admission' && $a['reason']!=='';
            $rows[$prefix.'-join']=fa_charge($item['label'],$start,$override?$a['admission']:$rate*100,$override?'Individual admission arrangement':'On joining',$grace);
            continue;
        }
        $step=['monthly'=>1,'quarter'=>3,'annual'=>12][$cycle];
        $annual=$step===12;
        $annualTuition=$annual && $prefix==='school' && isset($a['annualTuitionStart']);
        $anniversary=$annualTuition?$a['annualTuitionStart']:$anchor;
        $from=$annual?substr($anniversary,0,7).'-01':$first;
        for ($m=fa_date($from);$m->format('Y-m-d')<=$end;$m=$m->modify("+$step months")) {
            $ym=$m->format('Y-m');
            $days=(int)$m->format('t');
            if ($annual) {
                $on=$ym.'-'.sprintf('%02d',min((int)substr($anniversary,-2),$days));
                if ($on<$start || $on>$end || (!$annualTuition && $on===$anchor && !$a['joining'])) continue;
            } else $on=max($start,$ym.'-'.sprintf('%02d',$d['dueDay']));
            $count=$ym===substr($start,0,7) && $item['prorate']?$days-(int)substr($start,-2)+1:$days;
            $amount=(int)round($rate*(($step-1)*$days+$count)/($step*$days))*100;
            $detail=$item['base']!==null?fp_price($item):'';
            if ($count!==$days) $detail=trim($detail.' · '."$count of $days days in ".$m->format('M').($step===3?' + 2 full months':''),' ·');
            if ($annual) $detail='Yearly on joining anniversary';
            $last=$m->modify("+$step months -1 day");
            if ($annualTuition) {
                $next=$m->modify('+1 year');
                $nextStart=$next->format('Y-m-').sprintf('%02d',min((int)substr($anniversary,-2),(int)$next->format('t')));
                $last=fa_date($nextStart)->modify('-1 day');
                $detail='Annual tuition';
            }
            $label=$item['label'].' · '.$m->format('M Y').($step===3?' – '.$last->format('M Y'):'');
            $serviceFrom=$annual?$on:max($start,$ym.'-01');
            $serviceThrough=$annual && !$annualTuition?fa_day($on,'+1 year -1 day'):$last->format('Y-m-d');
            $rows[$prefix.'-'.$ym]=fa_charge($label,$on,$amount,$detail,$grace,$prefix==='school'?$last->format('Y-m-d'):'')
                +compact('serviceFrom','serviceThrough')+['recurring'=>true,'periodEnd'=>$annual?'':$last->format('Y-m-d')];
        }
    }
    for ($m=fa_date($first);$m->format('Y-m-d')<=$end;$m=$m->modify('+1 month')) {
        $row=fa_care_month($a,$m->format('Y-m-d'));
        if (!$row['amount'] && !str_contains($row['label'],'split month')) continue;
        $row['serviceFrom']=$row['on'];
        $row['serviceThrough']=$m->format('Y-m-t');
        $row['on']=max($row['on'],$m->format('Y-m-').sprintf('%02d',$d['dueDay']));
        $row['until']=fa_day($row['on'],"+$grace days");
        $rows['care-'.$m->format('Y-m')]=$row+['recurring'=>true];
    }
    foreach ($a['days'] as $day=>$booking) {
        $walk=$booking['walkin'];
        $on=$walk?$day:fa_day($day,'-'.$d['lead'].' days');
        $rows['day-'.$day]=fa_charge(fa_date($day)->format('D j M Y').' · '.FA_LABELS[$booking['kind']],$on,
            $a['rates'][$booking['kind']]*100,$walk?'Walk-in':'Booked in advance',$walk?$grace:0);
    }
    return $rows;
}
