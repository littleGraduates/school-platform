<div class="fa-columns">
<?php require __DIR__.'/calendar.php'; ?>
<aside class="fa-card" id="book">
<h2>Book or check in</h2>
<?php if ($canArrive && $month===substr($today,0,7) && isset($a['days'][$today]) && empty($marks[$today]['check_in'])): ?>
<form method="post"><?php fa_hidden($sid,$revision); ?><input type="hidden" name="day" value="<?= $today ?>"><button name="op" value="arrive">Check in today’s booking</button></form>
<?php endif; ?>
<?php if ($open): ?>
<form method="post" data-book>
<?php fa_hidden($sid,$revision); ?>
<label>Available date<select name="day"><?php foreach ($open as $day): ?><option value="<?= $day ?>" <?= ($_GET["day"]??"")===$day?"selected":"" ?> data-lead="<?= fp_at($a,$day)['definition']['lead']??1 ?>" data-grace="<?= fp_at($a,$day)['rates']['grace'] ?>" data-rates="<?= e(fa_json($dayRates[$day])) ?>" data-today="<?= $day===$today?1:0 ?>"><?= fa_date($day)->format('D j M Y') ?></option><?php endforeach; ?></select></label>
<label>Day rate<select name="kind" required></select></label>
<p data-book-info></p>
<button name="op" value="book" class="primary">Book and charge</button>
<button name="op" value="arrive" class="primary">Check in and charge</button>
</form>
<?php else: ?><p><?= $a['allowDays']?'No available days this month.':'Day bookings are off for this account.' ?></p><?php endif; ?>
<h3>Today’s register</h3>
<?php foreach (fa_positions(db(),$today,array_keys($children),true) as $childId=>$pos):
if (!isset($pos['days'][$today])) continue; ?>
<a class="fa-line" href="?view=care&amp;student_id=<?= (int)$childId ?>"><?= e(fa_name($children[$childId])) ?><b><?= $pos['days'][$today]?fa_rupees($pos['days'][$today]).' left':'Paid' ?></b></a>
<?php endforeach; ?>
<p><a href="?view=care">View care register →</a></p>
<?php if ($canArrive): ?><a href="/daycare/index.php">Daycare attendance →</a><?php endif; ?>
</aside></div>
