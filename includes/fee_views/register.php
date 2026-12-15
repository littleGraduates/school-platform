<?php
$day=$_GET['day']??$today;
try { fa_date($day); } catch (Throwable $ex) { $day=$today; }
$first=fa_date(substr($day,0,7).'-01');
$closed=fa_closures();
$roster=$bookings[$day]??[];
$requestDays=$cfLatest?cf_next_requests($cfStudents,$today,$cfLatest['end']):[];
$paidDays=$cfLatest?cf_fee_activity($cfLatest,$children)['days']:[];
?>
<div class="fa-head"><h1>Care calendar</h1><?php if ($canArrive): ?><a href="/daycare/index.php">Weekday attendance →</a><?php endif; ?></div>
<div class="fa-columns">
<section class="fa-card fp-calendar">
<div class="fa-head">
<h2><?= $first->format('F Y') ?></h2>
<div class="fa-actions">
<a class="fa-btn" aria-label="Previous month" href="?view=care&amp;day=<?= $first->modify('-1 month')->format('Y-m-d') ?>">‹</a>
<a class="fa-btn" href="?view=care">Today</a>
<a class="fa-btn" aria-label="Next month" href="?view=care&amp;day=<?= $first->modify('+1 month')->format('Y-m-d') ?>">›</a>
</div></div>
<div class="fp-legend"><span class="included">Weekday care</span><span class="settled">Bookings paid</span><span class="owed">Balance left</span><span class="closed">Closed</span></div>
<?php if ($paidDays): ?><small>CoFee amounts show all payments received that day. Select a date for details.</small><?php endif; ?>
<div class="fa-calendar">
<?php foreach (['Mon','Tue','Wed','Thu','Fri','Sat','Sun'] as $dow) echo '<b>'.$dow.'</b>';
for ($i=1;$i<=(int)$first->format('t');$i++):
    $date=$first->format('Y-m-').sprintf('%02d',$i);
    $reason=fa_closed($date,$closed);
    $list=$bookings[$date]??[];
    $n=count($list);
    $left=array_sum(array_column($list,1));
    $class=$reason?'closed':($n?($left?'owed':'settled'):'');
    $count=0;
    if (!$reason && fa_date($date)->format('N')<6) {
        foreach ($agreements as $agreement) if (fa_care_at($agreement,$date)!=='none') $count++;
        if ($count && !$class) $class='included';
    }
?>
<a class="<?= $class ?> <?= $date===$day?'current':'' ?>" href="?view=care&amp;day=<?= $date ?>" <?= $i===1?'style="grid-column:'.$first->format('N').'"':'' ?>>
<b><?= $i ?></b>
<?= $reason?'Closed':($count?$count.' care':'') ?><?= $n?'<span>'.$n.' booked</span>':'' ?>
<?php if (isset($requestDays[$date])): ?><span class="amber"><?= count($requestDays[$date]) ?> requests</span><?php endif; ?>
<?php if (isset($paidDays[$date])): ?><span class="green"><?= fa_rupees($paidDays[$date]) ?></span><?php endif; ?>
</a>
<?php endfor; ?></div>
<small>Choose a date to review the register. Weekday counts reflect agreed schedules. Attendance is recorded separately.</small>
</section>
<section class="fa-card"><h2>Register · <?= fa_date($day)->format('D j M') ?></h2>
<?php if (isset($requestDays[$day])): ?>
<a class="fa-line" href="?view=children&amp;filter=upcoming"><span>Upcoming CoFee requests · <?= count($requestDays[$day]) ?></span><b><?= fa_rupees(array_sum($requestDays[$day])) ?> →</b></a>
<?php endif; ?>
<?php if (isset($paidDays[$day])): ?>
<a class="fa-line" href="?view=collect&amp;paid_day=<?= e($day) ?>"><span>CoFee payments received</span><b><?= fa_rupees($paidDays[$day]) ?> →</b></a>
<?php endif; ?>
<?php if ($closure=fa_closed($day,$closed)): ?><p><?= e($closure) ?> · Closed</p>
<?php else: ?>
<h3>Day bookings</h3>
<?php if (!$roster): ?><small>No bookings for this date.</small><?php endif; ?>
<?php foreach ($roster as $childId=>[$booking,$left]): ?>
<div class="fa-line"><div><a href="?view=care&amp;month=<?= substr($day,0,7) ?>&amp;student_id=<?= $childId ?>"><?= e(fa_name($children[$childId])) ?></a>
<small><?= ($booking['walkin']?'Walk-in · ':'').FA_LABELS[$booking['kind']].' · '.($left?fa_rupees($left).' left':'Paid') ?></small></div>
<?php if ($booking['here']): ?><b class="green">Here</b>
<?php elseif ($canArrive && $day===$today): ?><form method="post"><?php fa_hidden($childId,(int)$records[$childId]['revision']); ?><input type="hidden" name="day" value="<?= $today ?>"><button name="op" value="arrive">Check in</button></form><?php endif; ?></div>
<?php endforeach; ?>
<?php if ($day>=$today && $day<=fa_day($today,'+3 months') && ($day!==$today || $canArrive)): ?>
<form method="get"><input type="hidden" name="view" value="care"><input type="hidden" name="month" value="<?= substr($day,0,7) ?>"><input type="hidden" name="day" value="<?= $day ?>">
<label><?= $day===$today?'Arrived without a booking':'Book a day' ?><select name="student_id" required><option value="">Choose a child</option>
<?php foreach ($agreements as $id=>$agreement):
    $on=fp_at($agreement,$day);
    if (!$on['allowDays'] || $day<$on['start'] || isset($roster[$id]) || (fa_date($day)->format('N')<6 && fa_care_at($agreement,$day)!=='none')) continue; ?>
<option value="<?= $id ?>"><?= e(fa_name($children[$id])) ?></option><?php endforeach; ?></select></label>
<button>Review day rate →</button></form>
<?php endif; ?>
<?php if (fa_date($day)->format('N')<6): ?>
<h3>Weekday plans</h3>
<?php foreach ($agreements as $id=>$agreement):
    $code=fa_care_at($agreement,$day);
    if ($code==='none') continue; ?>
<a class="fa-line" href="?view=account&amp;month=<?= substr($day,0,7) ?>&amp;student_id=<?= $id ?>"><?= e(fa_name($children[$id])) ?><small><?= FA_LABELS[$code] ?></small></a>
<?php endforeach; endif; endif; ?>
</section></div>
