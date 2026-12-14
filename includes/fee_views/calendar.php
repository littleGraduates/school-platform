<?php
$closures=fa_closures();
$month=$_GET['month']??substr($today,0,7);
if (!is_string($month) || !preg_match('/^20\d\d-(0[1-9]|1[012])$/D',$month)) $month=substr($today,0,7);
$first=fa_date($month.'-01');
$limit=fa_day($today,'+3 months');
$open=[];
$marks=fa_query('SELECT attendance_date,status,check_in FROM attendance WHERE student_id=? AND attendance_date BETWEEN ? AND ?',
    [$sid,$first->format('Y-m-d'),$first->format('Y-m-t')])->fetchAll(PDO::FETCH_UNIQUE|PDO::FETCH_ASSOC);
$counts=array_count_values(array_column($marks,'status'));
$calendarUrl='?view='.$view.'&amp;student_id='.$sid.'&amp;month=';
$dayRates=[];
?>
<section class="fa-card fp-calendar">
<div class="fa-head">
<div><h2><?= $first->format('F Y') ?></h2><small>Care schedule and attendance</small></div>
<div class="fa-actions">
<a data-desk class="fa-btn" aria-label="Previous month" href="<?= $calendarUrl.$first->modify('-1 month')->format('Y-m') ?>">‹</a>
<a data-desk class="fa-btn" href="<?= $calendarUrl.substr($today,0,7) ?>">Today</a>
<a data-desk class="fa-btn" aria-label="Next month" href="<?= $calendarUrl.$first->modify('+1 month')->format('Y-m') ?>">›</a>
</div></div>
<?php if ($admin && $view==='account'): ?>
<div class="fa-actions"><button type="button" data-select-dates aria-pressed="false">Select dates for review</button>
<button type="button" data-review-dates hidden>Review adjustment</button></div>
<?php endif; ?>
<div class="fp-legend"><span class="included">Weekday care</span><span class="settled">Paid</span><span class="owed">Balance</span><span class="closed">Closed</span></div>
<div class="fa-calendar">
<?php foreach (['Mon','Tue','Wed','Thu','Fri','Sat','Sun'] as $dow) echo '<b>'.$dow.'</b>';
for ($i=1;$i<=(int)$first->format('t');$i++):
    $day=$month.'-'.sprintf('%02d',$i);
    $agreement=fp_at($a,$day);
    $closed=fa_closed($day,$closures);
    $book=$a['days'][$day]??null;
    $code=fa_care_at($a,$day);
    $included=fa_date($day)->format('N')<6 && $code!=='none';
    $label='—'; $style=''; $tag='div';
    $mark=$marks[$day]['status']??'';
    if ($closed) { $label=$closed==='Second Saturday'?'2nd Sat':($closed==='Sunday'?'Closed':$closed); $style='closed'; }
    elseif ($book) {
        $left=$bill['rows']['day-'.$day]['left'];
        $label=($book['kind']==='fullDay'?'Full':'Half').' · '.($left?fa_rupees($left):'Paid').($book['walkin']?' · Walk-in':'');
        $style=$left?'owed':'settled';
    } elseif ($included) {
        $label=['early'=>'1:30','mid'=>'3:30','full'=>'6 pm','after'=>'1–6','evening'=>'3–6'][$code];
        if (isset($agreement['changes'][$day]) || $day===$agreement['start']) $label.=' · New';
        $style='included';
    } elseif ($agreement['allowDays'] && $day>=max($today,$agreement['start']) && $day<=$limit && ($day>$today || $canArrive)) {
        $open[]=$day;
        $label=$day===$today?'Walk-in':'Book';
        $tag=$view==='care'?'button':'a';
        foreach (fp_day_codes($agreement) as $kind) $dayRates[$day][$kind]=FA_LABELS[$kind].' · '.fa_rupees($agreement['rates'][$kind]*100);
    }
?>
<<?= $tag ?> class="<?= $style ?> <?= $day===$today?'current':'' ?>" data-day="<?= $day ?>" data-mark="<?= e($mark?:'Unmarked') ?>" <?= $tag==='a'?'href="?view=care&amp;student_id='.$sid.'&amp;month='.$month.'&amp;day='.$day.'#book"':'' ?> <?= $i===1?'style="grid-column:'.$first->format('N').'"':'' ?>>
<b><?= $i ?></b><span><?= e($label) ?></span>
<?php if ($mark): ?><em class="<?= $mark==='absent'?'amber':'green' ?>"><?= e(match($mark){'present'=>'✓','absent'=>'Absent',default=>ucfirst($mark)}) ?></em><?php endif; ?>
</<?= $tag ?>>
<?php endfor; ?></div>
<small><?= ($counts['present']??0)+($counts['late']??0) ?> present · <?= $counts['absent']??0 ?> absent · <?= $counts['excused']??0 ?> excused · Absence never changes a fee.</small>
<?php
$monthly=$bill['rows']['care-'.$month]??null;
if (!$monthly && $month.'-01'>$bill['end']) $monthly=fa_schedule($a,$first->format('Y-m-t'))['care-'.$month]??null;
if ($monthly) fa_line('Weekday care',fa_rupees($monthly['amount']),$monthly['detail']);
foreach ($a['days'] as $date=>$booking) if (substr($date,0,7)===$month) {
    $r=$bill['rows']['day-'.$date];
    fa_line($r['label'],fa_rupees($r['amount']),$r['detail'].' · '.($r['left']?fa_rupees($r['left']).' left':'Paid'));
}
?>
<div class="fa-actions"><a href="/students/attendance_history.php?student_id=<?= $sid ?>">Attendance history</a>
<?php if ($view!=='care'): ?><a data-desk href="?view=care&amp;student_id=<?= $sid ?>&amp;month=<?= $month ?>">Book or check in →</a><?php endif; ?></div></section>
