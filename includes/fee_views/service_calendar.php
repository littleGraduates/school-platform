<?php
declare(strict_types=1);
require_once __DIR__.'/collection_calendar.php';

// A named service month in a care note is useful even when the money came
// in a different month. Leave mixed periods, day visits and adjustments alone.
function fa_care_note_month(string $note,string $fy): ?string {
    $note=cf_normal($note);
    if (!preg_match('/^(?:(?:lg |full )?(?:after ?care|day ?care|afrercare)(?: payment)?[ -]+)?(jan(?:uary)?|feb(?:ruary)?|mar(?:ch)?|apr(?:il)?|may|jun(?:e)?|jul(?:y)?|aug(?:ust)?|sep(?:tember)?|oct(?:ober)?|ocober|nov(?:ember)?|dec(?:ember)?) *(\d{2}|\d{4})?(?: (?:after ?care|noon care|daycare))?$/D',$note,$m)) return null;
    $index=array_search($m[1]==='ocober'?'oct':substr($m[1],0,3),explode(' ','jan feb mar apr may jun jul aug sep oct nov dec'),true);
    $year=(int)substr($fy,0,4)+($index<3?1:0);
    if (isset($m[2]) && $m[2]!==substr((string)$year,-strlen($m[2]))) return null;
    return sprintf('%04d-%02d',$year,$index+1);
}

function fa_service_events(array $report,array $rows,array $child,string $today): array {
    $events=[];
    $add=static function(string $kind,string $from,string $to,string $state,string $detail,?string $tx=null) use (&$events) {
        $events[]=['kind'=>$kind,'start'=>substr($from,0,7),'end'=>substr($to,0,7),
            'state'=>$state,'detail'=>$detail,'tx'=>$tx];
    };
    $annual=$child['schedules'][CF_GROUPS['yearly']]??null;
    if (isset($annual['annualReceipts'])) {
        $add('School fee',$annual['from'],$annual['through'],'paid',
            'Annual tuition · '.fa_rupees($annual['fee']).' paid in full · '.fa_short($annual['from']).' – '.fa_short($annual['through']));
        $events[0]['parts']=$annual['annualReceipts'];
        $add('School fee',$annual['renewal'],$annual['renewal'],'next','Annual renewal review · No invoice or amount set');
    }
    if (isset($child['prepaid'])) {
        $term=$child['prepaid'];
        $add('School fee',$term['from'],$term['through'],'paid','Annual tuition · '.fa_rupees($term['fee']).' received in the previous financial year');
        if (!$annual) $add('School fee',$term['renewal'],$term['renewal'],'next','Annual renewal review · No invoice or amount set');
    }
    foreach ($rows as $r) {
        $note=$r['notes']??'';
        $kind=match($r['group']) {
            CF_GROUPS['joining']=>'Joining',
            CF_GROUPS['aftercare']=>preg_match('/\bsat(?:urday)?\b/i',$note)?'Saturday':'Care',
            default=>'School fee'
        };
        $paid='Received '.fa_rupees($r['amount']).' on '.fa_short($r['paid']);
        $period=$r['period']??null;
        if ($kind==='Joining') {
            $add($kind,$r['paid'],$r['paid'],'paid',$paid.' · Joining group receipt',$r['tx']);
            if (!$period) continue;
            $kind='School fee';
        }
        if (!empty($period['from'])) {
            $range=fa_short($period['from']).' – '.fa_short($period['through']);
            $add($kind,$period['from'],$period['through'],'paid',$range.' · '.$paid,$r['tx']);
        } elseif (!$period && $kind==='Care' && ($month=fa_care_note_month($note,$report['start']))) {
            $add($kind,$month,$month,'paid',$paid.' · '.$note,$r['tx']);
        } elseif ($r['group']!==CF_GROUPS['joining']) {
            $add($kind,$r['paid'],$r['paid'],'check',$paid.' · Confirm service dates',$r['tx']);
        }
    }
    foreach ($child['schedules']??[] as $group=>$s) {
        if ($s['asOf']!==$report['end']) continue;
        $kind=$group===CF_GROUPS['aftercare']?'Care':($group===CF_GROUPS['joining']?'Joining':'School fee');
        if ($s['next'] && $s['request']>=$today) {
            $add($kind,$s['request'],$s['request'],'next','Payment request on '.fa_short($s['request']).' · '.fa_rupees($s['next']));
        } elseif (!$s['next'] && $s['review']) {
            $date=$s['review'];
            if ($s['estimate'] && substr($date,0,7)>=substr($today,0,7)) {
                $end=fa_day(substr($date,0,7).'-01',match($s['cycle']) {
                    'quarterly'=>'+3 months -1 day','annual'=>'+12 months -1 day',default=>'+1 month -1 day'
                });
                $add($kind,$date,$end,'estimate',fa_short($date).' – '.fa_short($end).' · '.fa_rupees($s['estimate']).' estimated · No invoice');
            } else {
                $add($kind,$date,$date,'check','Review the next period for '.fa_date($date)->format('M Y'));
            }
        }
    }
    return $events;
}

function fa_service_calendar(array $report,array $children,int $sid,array $child,string $today): void {
    $rows=cf_fee_activity($report,$children,$sid)['rows'];
    $events=fa_service_events($report,$rows,$child,$today);
    $term=$child['schedules'][CF_GROUPS['yearly']]['term']??$child['schedules'][CF_GROUPS['aftercare']]['term']??$child['prepaid']['from']??null;
    ['range'=>$range,'first'=>$rangeStart,'last'=>$rangeEnd]=fa_calendar_range($report,$term,$today);
    $last=fa_day($rangeStart,$range==='school'?'+7 months':'+6 months');
    $current=max($rangeStart,min($last,fa_day(substr($today,0,7).'-01','-1 month')));
    $window=$_GET['window']??'';
    $zoom=is_string($window) && preg_match('/^\d{4}-(0[1-9]|1[012])$/D',$window);
    $first=$zoom?max($rangeStart,min($last,$window.'-01')):$rangeStart;
    $length=$zoom?6:($range==='school'?13:12);
    $base='?view=account&amp;student_id='.$sid.'&amp;range='.$range;
    $url=$base.'&amp;window=';
    $months=[];
    for ($i=0;$i<$length;$i++) $months[]=fa_date($first)->modify("+$i months");
    $labels=['paid'=>'Paid','next'=>'Upcoming','estimate'=>'Estimate','check'=>'Check'];
    $marks=['paid'=>'✓','next'=>'→','estimate'=>'≈','check'=>'?'];
?>
<section class="fa-card fc" id="fee-calendar">
<div class="fa-head">
<div><h2>Fee calendar</h2><small><?= $range==='school'?'School year · ':'' ?><?= $months[0]->format('M Y') ?> – <?= $months[min(11,$length-1)]->format('M Y') ?><?= $length===13?' · Renewal '. $months[12]->format('M Y'):'' ?></small></div>
<nav aria-label="Fee months">
<?php if ($zoom): ?><a class="fa-btn" href="<?= $base ?>#fee-calendar">Full year</a><?php endif; ?>
<?php foreach (($zoom?['Year start'=>$rangeStart,'‹'=>max($rangeStart,fa_day($first,'-3 months')),'Today'=>$current,'›'=>min($last,fa_day($first,'+3 months'))]:['Six months'=>$current]) as $text=>$target): ?>
<a class="fa-btn" href="<?= $url.substr($target,0,7) ?>#fee-calendar" aria-label="<?= ['‹'=>'Earlier months','›'=>'Later months'][$text]??$text ?>" <?= $zoom && $first===$target?'aria-disabled="true" tabindex="-1"':'' ?>><?= $text ?></a>
<?php endforeach; ?>
</nav></div>
<?php $annual=$child['schedules'][CF_GROUPS['yearly']]??null;
if (isset($annual['annualReceipts'])): ?>
<small class="green"><strong>Annual tuition paid in full</strong> · <?= fa_short($annual['from']) ?> – <?= fa_short($annual['through']) ?></small>
<?php endif; if (isset($child['prepaid'])): ?>
<small class="green">Prepaid last financial year · Tuition covered through <?= fa_short($child['prepaid']['through']) ?></small>
<?php endif; ?>
<div class="fc-scroll"><div class="fc-grid <?= $zoom?'':'fc-full' ?><?= $length===13?' fc-school':'' ?>">
<span></span>
<?php foreach ($months as $month):
    $key=$month->format('Y-m');
    $renewal=$range==='school' && $key.'-01'>$rangeEnd;
?>
<a href="<?= $base ?>&amp;cal_month=<?= $key ?>#collections-calendar" aria-label="<?= $month->format('F Y').($renewal?' · Renewal':'') ?>" <?= $renewal?'class="fc-renewal"':'' ?> <?= $key===substr($today,0,7)?'aria-current="date"':'' ?>><?= $month->format('M') ?><?php if ($renewal): ?><small><?= $month->format('Y') ?></small><?php endif; ?></a>
<?php endforeach; ?>
<?php foreach (['School fee','Care','Saturday','Joining'] as $kind):
    $cells=[];
    foreach ($months as $month) {
        $key=$month->format('Y-m');
        $cells[]=array_keys(array_filter($events,static fn($event)=>$event['kind']===$kind && $event['start']<=$key && $event['end']>=$key));
    }
?>
<strong><?= $kind ?></strong>
<?php for ($i=0;$i<$length;$i+=$span):
    $span=1;
    $ids=$cells[$i];
    if (!$ids): ?><span class="fc-empty" aria-hidden="true">·</span><?php continue; endif;
    while ($i+$span<$length && $cells[$i+$span]===$ids) $span++;
    $begin=$months[$i];
    $finish=$months[$i+$span-1];
    if (count($ids)===1) {
        $begin=fa_date($events[$ids[0]]['start'].'-01');
        $finish=fa_date($events[$ids[0]]['end'].'-01');
    }
    $title=$kind.' · '.$begin->format('M Y').($begin!=$finish?' – '.$finish->format('M Y'):'');
    $states=array_unique(array_map(static fn($id)=>$events[$id]['state'],$ids));
?>
<button type="button" style="grid-column:span <?= $span ?>" data-fee-cell="<?= e($title) ?>" aria-pressed="false" aria-label="<?= e($title.' · '.implode(', ',array_map(static fn($state)=>$labels[$state],$states))) ?>">
<?php foreach ($states as $state): ?>
<span class="fc-<?= $state ?>"><?= $marks[$state] ?><?php if ($span>1): ?> <em><?= $labels[$state] ?></em><?php endif; ?></span>
<?php endforeach; ?>
</button>
<template><?php foreach ($ids as $id): $event=$events[$id]; ?>
<div><?= e($event['detail']) ?>
<?php foreach ($event['parts']??[] as $tx=>$portion): ?>
<a href="?view=payments&amp;student_id=<?= $sid ?>#receipt-<?= hash('sha256',(string)$tx) ?>"><?= fa_rupees($portion) ?> tuition · Receipt →</a>
<?php endforeach; ?>
<?php if ($event['tx']!==null): ?><a href="?view=payments&amp;student_id=<?= $sid ?>#receipt-<?= hash('sha256',$event['tx']) ?>">Open receipt →</a><?php endif; ?></div>
<?php endforeach; ?></template>
<?php endfor; endforeach; ?>
</div></div>
<div class="fc-key"><?php foreach ($labels as $state=>$label): ?><span><b class="fc-<?= $state ?>"><?= $marks[$state] ?></b> <?= $label ?></span><?php endforeach; ?></div>
<div class="fc-detail" aria-live="polite" hidden></div>
<small>Select a month for daily payments or a coloured period for coverage. Orange marks a review or a receipt with unknown dates. Blank months don’t imply dues.</small>
</section>
<?php
    if (isset($report['id'])) fa_cash_calendar($report,$rows,[$sid=>$child],$children,$sid,$today,$term);
}
