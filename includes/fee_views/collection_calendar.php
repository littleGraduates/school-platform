<?php
declare(strict_types=1);

// Money is aggregated by verified receipt date. A service period can cover
// many months and a request can be unpaid, so neither adds to collections.
function fa_calendar_totals(array $rows,array $requests,string $first,string $last): array {
    $days=$months=$weeks=[];
    $total=$count=$upcoming=0;
    foreach ($rows as $row) {
        $date=$row['paid'];
        if ($date<$first || $date>$last) continue;
        $days[$date]['rows'][]=$row;
        $days[$date]['received']=($days[$date]['received']??0)+$row['amount'];
    }
    foreach ($requests as $date=>$amounts) {
        if ($date<$first || $date>$last) continue;
        $days[$date]['requests']=$amounts;
    }
    ksort($days);
    foreach ($days as $date=>$values) {
        $month=substr($date,0,7);
        $week=max($month.'-01',fa_day($date,'monday this week'));
        $received=$values['received']??0;
        $next=array_sum($values['requests']??[]);
        $total+=$received;
        $count+=count($values['rows']??[]);
        $upcoming+=$next;
        $months[$month]['received']=($months[$month]['received']??0)+$received;
        $months[$month]['next']=($months[$month]['next']??0)+$next;
        $weeks[$week]['received']=($weeks[$week]['received']??0)+$received;
        $weeks[$week]['next']=($weeks[$week]['next']??0)+$next;
    }
    return compact('days','months','weeks','total','count','upcoming');
}

function fa_calendar_range(array $report,?string $term,string $today): array {
    // Daycare-only children may have no term in their individual schedule.
    if (!$term) {
        $month=(int)app_setting('fee_academic_start_month','6');
        if ($month<1 || $month>12) $month=6;
        $asOf=min($today,$report['end']??$today);
        $year=(int)substr($asOf,0,4)-((int)substr($asOf,5,2)<$month?1:0);
        $term=sprintf('%04d-%02d-01',$year,$month);
    }
    $ranges=['school'=>substr($term,0,7).'-01','fy'=>$report['start'],'year'=>substr($today,0,4).'-01-01'];
    if (($_GET['range']??'')==='rolling') $ranges['rolling']=fa_day($report['start'],'+6 months');
    $range=$_GET['range']??'school';
    if (!is_string($range) || !isset($ranges[$range])) $range='school';
    $first=$ranges[$range];
    $last=fa_day($first,'+1 year -1 day');
    return compact('range','first','last','ranges');
}

function fa_cash_calendar(array $report,array $rows,array $students,array $children,?int $sid,string $today,?string $term): void {
    ['range'=>$range,'first'=>$first,'last'=>$last,'ranges'=>$ranges]=fa_calendar_range($report,$term,$today);
    $base=$sid?'?view=account&amp;student_id='.$sid:'?view=today';
    $url=$base.'&amp;range='.$range;
    $requests=cf_next_requests($students,$today,$report['end']);
    $data=fa_calendar_totals($rows,$requests,$first,$last);
    $month=$_GET['cal_month']??'';
    $renewal=$sid && $range==='school' && $month===substr(fa_day($first,'+1 year'),0,7);
    if (!$renewal && (!is_string($month) || !preg_match('/^\d{4}-(0[1-9]|1[012])$/D',$month) ||
        $month.'-01'<$first || $month.'-01'>$last)) $month='';
    $peak=max([1,...array_column($data['months'],'received')]);
    $from=max($first,$report['start']);
    $through=min($last,$report['end']);
?>
<section class="fa-card fy-cash" id="collections-calendar">
<div class="fa-head">
<div><h2><?= $sid?'Payments by month':'School collections' ?></h2>
<small><?= fa_date($first)->format('M Y') ?> – <?= fa_date($last)->format('M Y') ?></small></div>
<nav aria-label="Year to display">
<?php foreach ($ranges as $key=>$date): ?>
<a href="<?= $base ?>&amp;range=<?= $key ?>#collections-calendar" <?= $key===$range?'aria-current="true"':'' ?>><?= ['fy'=>'Financial year','year'=>substr($today,0,4),'school'=>'School year','rolling'=>'Later months'][$key] ?></a>
<?php endforeach; ?>
</nav></div>
<div class="fy-total"><span><strong><?= fa_rupees($data['total']) ?></strong> received · <?= $data['count'] ?> payments</span>
<?php if ($data['upcoming']): ?><span><?= fa_rupees($data['upcoming']) ?> requested ahead</span><?php endif; ?></div>
<small><?= $from<=$through?'Receipts from '.fa_short($from).' through '.fa_short($through):'No receipt data for this range' ?> · A dash means no report for that month.</small>
<div class="fy-months">
<?php for ($i=0;$i<12;$i++):
    $d=fa_date($first)->modify("+$i months");
    $key=$d->format('Y-m');
    $known=$key>=substr($report['start'],0,7) && $key<=substr($report['end'],0,7);
    $value=$data['months'][$key]['received']??0;
    $next=$data['months'][$key]['next']??0;
?>
<a href="<?= $url ?>&amp;cal_month=<?= $key ?>#collections-calendar" <?= $key===$month?'aria-current="true"':'' ?>>
<span><?= $d->format('M y') ?></span>
<b><?= $known?fa_rupees($value):'—' ?></b>
<span class="fy-bar"><i style="width:<?= round(100*$value/$peak,1) ?>%"></i></span>
<?php if ($next): ?><small>Request <?= fa_rupees($next) ?></small><?php endif; ?>
</a>
<?php endfor; ?>
</div>
<?php if (!$month): ?><small>Choose a month to see weekly totals and daily payments.</small>
<?php else:
    $monthStart=$month.'-01';
    $monthEnd=fa_day($monthStart,'last day of this month');
    // Only the drilldown includes the next June. Annual totals stay at 12 months.
    if ($renewal) $data=fa_calendar_totals($rows,$requests,$monthStart,$monthEnd);
    $monthUrl=$url.'&amp;cal_month='.$month;
    $selected=$_GET['cal_day']??'';
    if (!is_string($selected) || !isset($data['days'][$selected]) || substr($selected,0,7)!==$month) $selected='';
    $weekSelected=$_GET['cal_week']??'';
    if (!is_string($weekSelected) || !isset($data['weeks'][$weekSelected]) || substr($weekSelected,0,7)!==$month) $weekSelected='';
    $covered=$monthStart<=$report['end'] && $monthEnd>=$report['start'];
?>
<?php if ($renewal): ?><small>Next school year · excluded from the totals above</small><?php endif; ?>
<div class="fa-head"><h3><?= fa_date($monthStart)->format('F Y') ?> · <?= $covered?fa_rupees($data['months'][$month]['received']??0).' received':'No receipts reported' ?></h3>
<?php if (!$sid && $covered): ?><a href="?view=breakdown&amp;month=<?= $month ?>">View fee categories →</a><?php endif; ?>
<a href="<?= $url ?>#collections-calendar">Close month ×</a></div>
<?php if ($data['months'][$month]['next']??0): ?><small>Upcoming requests · <?= fa_rupees($data['months'][$month]['next']) ?></small><?php endif; ?>
<div class="fy-days">
<?php foreach (['Mon','Tue','Wed','Thu','Fri','Sat','Sun','Week'] as $label): ?><b><?= $label ?></b><?php endforeach; ?>
<?php for ($cursor=fa_day($monthStart,'monday this week');$cursor<=$monthEnd;$cursor=fa_day($cursor,'+7 days')):
    $week=max($cursor,$monthStart);
    $weekEnd=min(fa_day($cursor,'+6 days'),$monthEnd);
    for ($i=0;$i<7;$i++):
        $date=fa_day($cursor,"+$i days");
        if ($date<$monthStart || $date>$monthEnd): ?><span></span><?php continue; endif;
        $day=$data['days'][$date]??null;
        $number=(int)substr($date,-2);
        if (!$day): ?><span class="<?= $date>$report['end'] || $date<$report['start']?'fy-unknown':'' ?>"><?= $number ?></span>
        <?php else: ?>
<a href="<?= $monthUrl ?>&amp;cal_day=<?= $date ?>#calendar-detail" <?= $date===$selected?'aria-current="date"':'' ?>>
<?= $number ?>
<?php if ($day['received']??0): ?><strong><?= fa_rupees($day['received']) ?></strong><?php endif; ?>
<?php if (isset($day['requests'])): ?><em>→ <?= fa_rupees(array_sum($day['requests'])) ?></em><?php endif; ?>
</a>
<?php endif; endfor;
    $w=$data['weeks'][$week]??null;
    if ($w): ?>
<a class="fy-week" href="<?= $monthUrl ?>&amp;cal_week=<?= $week ?>#calendar-detail" <?= $weekSelected===$week?'aria-current="true"':'' ?>>
<?= (int)substr($week,-2) ?>–<?= (int)substr($weekEnd,-2) ?>
<?php if ($w['received']): ?><strong><?= fa_rupees($w['received']) ?></strong><?php endif; ?>
<?php if ($w['next']): ?><em>→ <?= fa_rupees($w['next']) ?></em><?php endif; ?>
</a>
<?php else: ?><span>—</span><?php endif; endfor; ?>
</div>
<small>Green shows receipts. Blue arrows show requests. Select a highlighted day or week to see the details.</small>
<?php if ($selected || $weekSelected):
    $left=$selected?:$weekSelected;
    $right=$selected?:min(fa_day($weekSelected,'sunday this week'),$monthEnd);
    $sum=$selected?($data['days'][$selected]['received']??0):$data['weeks'][$weekSelected]['received'];
    $scheduled=$selected?array_sum($data['days'][$selected]['requests']??[]):$data['weeks'][$weekSelected]['next'];
?>
<div id="calendar-detail">
<div class="fa-head"><h3><?= fa_short($left) ?><?= $left!==$right?' – '.fa_short($right):'' ?> · <?= fa_rupees($sum) ?> received</h3>
<a href="<?= $monthUrl ?>#collections-calendar">Back to month</a></div>
<?php if ($scheduled): ?><p>Scheduled requests · <?= fa_rupees($scheduled) ?>. Excluded from receipts and raised balances.</p><?php endif; ?>
<?php foreach ($data['days'] as $date=>$day):
    if ($date<$left || $date>$right) continue;
    foreach ($day['rows']??[] as $row):
        $id=$row['childId'];
        $target=$id?'?view=payments&amp;student_id='.$id:'?view=collect&amp;unlinked=1';
?>
<a class="fa-line" href="<?= $target ?>#receipt-<?= hash('sha256',$row['tx']) ?>">
<span><?= e($sid?$row['group']:($id?fa_name($children[$id]):$row['payer'])) ?>
<small><?= fa_short($date) ?> · <?= e(fa_payment_method($row['method']??'Unspecified')) ?></small>
<small><?= e(fa_service_label($row)) ?></small></span>
<b class="green"><?= fa_rupees($row['amount']) ?> ›</b></a>
<?php endforeach; foreach ($day['requests']??[] as $id=>$value): ?>
<a class="fa-line" href="?view=account&amp;student_id=<?= (int)$id ?>"><span><?= e(fa_name($children[$id])) ?><small>Scheduled request · <?= fa_short($date) ?></small></span><b><?= fa_rupees($value) ?> ›</b></a>
<?php endforeach; endforeach; ?>
</div>
<?php endif; endif; ?>
</section>
<?php }
