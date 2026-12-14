<?php
$month=$_GET['month']??substr($today,0,7);
if (!is_string($month) || !preg_match('/^20\d\d-(0[1-9]|1[012])$/D',$month)) $month=substr($today,0,7);
$origin=$a['anchor']??$a['start'];
$startMonth=substr($origin,0,7).'-01';
$axis=max($startMonth,fa_day($month.'-01','-2 months'));
$last=fa_day($axis,'+6 months -1 day');
$projection=fa_schedule($a,$last);
fa_apply_exceptions($a,$projection);
$tracks=[];
foreach ($bill['rows']+$projection as $key=>$row) {
    $day=str_starts_with($key,'day-')?substr($key,4):$row['on'];
    $through=$row['through']?:$day;
    if ($through<$axis || $day>$last) continue;
    $track=match(true) {
        str_starts_with($key,'school-')=>'Tuition',str_starts_with($key,'care-')=>'Care',
        str_starts_with($key,'day-')=>'Bookings',default=>'Other'
    };
    $ym=substr(max($axis,$day),0,7);
    $cell=$tracks[$track][$ym]??['total'=>0,'left'=>0,'due'=>0,'end'=>substr($through,0,7),'labels'=>[]];
    $cell['total']+=$row['amount'];
    $cell['left']+=$row['left']??$row['amount'];
    if ($row['on']<=$today) $cell['due']+=$row['left']??$row['amount'];
    $cell['labels'][]=$row['label'];
    $tracks[$track][$ym]=$cell;
}
?>
<section class="fa-card fp-timeline">
<div class="fa-head"><h2>Fees since <?= fa_short($origin) ?></h2><small><span class="green">● Covered</span>　<span class="amber">● Due</span>　<span class="fp-blue">● Upcoming</span></small></div>
<div class="fp-scroll"><div class="fp-axis">
<span></span>
<?php $dates=[]; for ($i=0;$i<6;$i++):
    $tick=fa_date($axis)->modify("+$i months");
    $dates[]=$tick->format('Y-m'); ?>
<a data-desk class="<?= $tick->format('Y-m')===$month?'fp-focus':'' ?>" href="?view=account&amp;student_id=<?= $sid ?>&amp;month=<?= $tick->format('Y-m') ?>"><?= $tick->format('M y') ?></a>
<?php endfor;
foreach (['Tuition','Care','Bookings','Other'] as $track):
    if (empty($tracks[$track])) continue; ?>
<strong><?= $track ?></strong>
<?php for ($i=0;$i<6;$i++):
$cell=$tracks[$track][$dates[$i]]??null;
if (!$cell) { echo '<span></span>'; continue; }
$j=$i;
while ($j<5 && $dates[$j]<$cell['end']) $j++;
$paid=$cell['total']-$cell['left'];
$state=!$cell['left']?'settled':($cell['due']?'owed':'included');
?>
<a data-desk class="<?= $state ?>" style="grid-column:span <?= $j-$i+1 ?>" title="<?= e(implode(', ',$cell['labels'])) ?>" href="?view=account&amp;student_id=<?= $sid ?>&amp;month=<?= $dates[$i] ?>">
<?= fa_rupees($cell['total']) ?> <small><?= !$cell['left']?($cell['total']?'Covered':'Waived'):($paid?fa_rupees($cell['left']).' left':($state==='owed'?'Due':'Upcoming')) ?></small></a>
<?php $i=$j; endfor; endforeach; ?>
</div></div></section>
