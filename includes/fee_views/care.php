<?php
$closures=fa_closures();
$month=$_GET['month']??substr($today,0,7);
if (!is_string($month) || !preg_match('/^20\d\d-(0[1-9]|1[012])$/D',$month)) $month=substr($today,0,7);
$first=fa_date($month.'-01');
$limit=fa_day($today,'+3 months');
$open=[];
$marks=fa_query('SELECT attendance_date,check_in FROM attendance WHERE student_id=? AND attendance_date BETWEEN ? AND ?',
    [$sid,$first->format('Y-m-d'),$first->format('Y-m-t')])->fetchAll(PDO::FETCH_KEY_PAIR);
?>
<div class="fa-columns">
<section class="fa-card">
<div class="fa-head">
<a class="fa-btn" aria-label="Previous month" href="?view=care&amp;student_id=<?= $sid ?>&amp;month=<?= $first->modify('-1 month')->format('Y-m') ?>">‹</a>
<h2><?= $first->format('F Y') ?></h2>
<a class="fa-btn" aria-label="Next month" href="?view=care&amp;student_id=<?= $sid ?>&amp;month=<?= $first->modify('+1 month')->format('Y-m') ?>">›</a>
</div>
<div class="fa-calendar">
<?php foreach (['Mon','Tue','Wed','Thu','Fri','Sat','Sun'] as $dow) echo '<b>'.$dow.'</b>';
for ($i=1;$i<=(int)$first->format('t');$i++):
    $day=$month.'-'.sprintf('%02d',$i);
    $closed=fa_closed($day,$closures);
    $book=$a['days'][$day]??null;
    $code=fa_care_at($a,$day);
    $included=fa_date($day)->format('N')<6 && $code!=='none';
    $label='—';
    $style='';
    if ($closed) { $label=$closed; $style='closed'; }
    elseif ($book) {
        $left=$bill['rows']['day-'.$day]['left'];
        $label=($book['kind']==='fullDay'?'Full':'Half').' · '.($left?fa_rupees($left):'Paid').(!empty($marks[$day])?' ✓':'');
        $style=$left?'owed':'settled';
    } elseif ($included) {
        $label=['early'=>'1:30','mid'=>'3:30','full'=>'6 pm','after'=>'1–6','evening'=>'3–6'][$code].(!empty($marks[$day])?' ✓':'');
        $style='included';
    } elseif ($a['allowDays'] && $day>=max($today,$a['start']) && $day<=$limit && ($day>$today || $canArrive)) {
        $open[]=$day;
        $label=$day===$today?'Walk-in':'Book';
    }
    $tag=$style==='' && in_array($day,$open,true)?'button':'div'; ?>
<<?= $tag ?> class="<?= $style ?> <?= $day===$today?'current':'' ?>" data-day="<?= $day ?>" <?= $i===1?'style="grid-column:'.$first->format('N').'"':'' ?>><b><?= $i ?></b><span><?= e($label) ?></span></<?= $tag ?>>
<?php endfor; ?></div>
<small>Blue · weekday plan &nbsp; Green · paid &nbsp; Amber · balance left &nbsp; Grey · closed</small>
<?php foreach ($bill['rows'] as $key=>$row) if ($key==='care-'.$month || str_starts_with($key,'day-'.$month)) fa_line($row['label'],fa_rupees($row['amount']),$row['detail']); ?>
</section>
<aside class="fa-card">
<h2>Book or check in</h2>
<?php if ($canArrive && $month===substr($today,0,7) && isset($a['days'][$today]) && empty($marks[$today])): ?>
<form method="post"><?php fa_hidden($sid,$revision); ?><input type="hidden" name="day" value="<?= $today ?>"><button name="op" value="arrive">Check in today’s booking</button></form>
<?php endif; ?>
<?php if ($open): ?>
<form method="post" data-book>
<?php fa_hidden($sid,$revision); ?>
<label>Available date<select name="day"><?php foreach ($open as $day): ?><option value="<?= $day ?>" data-today="<?= $day===$today?1:0 ?>"><?= fa_date($day)->format('D j M Y') ?></option><?php endforeach; ?></select></label>
<label>Day rate<select name="kind"><?php foreach (['halfDay','fullDay'] as $code): ?><option value="<?= $code ?>"><?= FA_LABELS[$code].' · '.fa_rupees(100*$a['rates'][$code]) ?></option><?php endforeach; ?></select></label>
<p>Bookings are due the day before care. Walk-ins record attendance and a charge today, with <?= $a['rates']['grace'] ?> days of grace.</p>
<button name="op" value="book" class="primary">Book and charge</button>
<button name="op" value="arrive" class="primary">Check in and charge</button>
</form>
<?php else: ?><p><?= $a['allowDays']?'No available days this month.':'Day bookings are off for this account.' ?></p><?php endif; ?>
<p><a href="?view=care">View care register →</a></p>
<?php if ($canArrive): ?><a href="/daycare/index.php">Daycare attendance →</a><?php endif; ?>
</aside></div>
