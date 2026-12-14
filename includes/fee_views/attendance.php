<?php
$period=$_GET['month']??substr($today,0,7);
if (!is_string($period) || !preg_match('/^20\d\d-(0[1-9]|1[012])$/D',$period)) $period=substr($today,0,7);
$first=fa_date($period.'-01');
$attendance=fa_query('SELECT attendance_date,status FROM attendance WHERE student_id=? AND attendance_date BETWEEN ? AND ?',
    [$sid,$first->format('Y-m-d'),$first->format('Y-m-t')])->fetchAll(PDO::FETCH_KEY_PAIR);
$counts=array_count_values($attendance);
?>
<section class="fa-card fa-attendance">
<div class="fa-head"><strong>Attendance</strong>
<div class="fa-actions">
<?php foreach ([-1,1] as $offset):
    if ($offset===1) echo '<b>'.$first->format('M Y').'</b>'; ?>
<a data-desk href="?view=account&amp;student_id=<?= $sid ?>&amp;month=<?= $first->modify("$offset month")->format('Y-m') ?>" aria-label="<?= $offset===1?'Next':'Previous' ?> attendance month"><?= $offset===1?'›':'‹' ?></a>
<?php endforeach; ?></div></div>
<div class="fa-days">
<?php for ($i=1;$i<=(int)$first->format('t');$i++):
    $day=$period.'-'.sprintf('%02d',$i);
    $status=$attendance[$day]??'unmarked'; ?>
<span class="<?= e($status) ?>" title="<?= e(fa_short($day).' · '.$status) ?>" aria-label="<?= e(fa_short($day).' · '.$status) ?>"><?= $i ?></span>
<?php endfor; ?>
</div>
<small><b class="green"><?= ($counts['present']??0)+($counts['late']??0) ?> present</b> · <b class="amber"><?= $counts['absent']??0 ?> absent</b> · <?= $counts['excused']??0 ?> excused · Unmarked days are neutral</small>
<a href="/students/attendance_history.php?student_id=<?= $sid ?>">Attendance history →</a>
</section>
