<form method="post" data-collect data-end="<?= $bill['end'] ?>" class="fa-columns">
<section class="fa-card">
<h2>Record a payment</h2>
<?php fa_hidden($sid,$revision); ?>
<label>Amount received (₹)<input type="number" name="total" step=".01" min=".01" required value="<?= $bill['due']?fa_decimal($bill['due']):'' ?>"></label>
<?php fa_payment_fields($today); ?>
<div class="fa-head"><h3>Put it toward</h3><button type="button" data-fill>Fill oldest first</button></div>
<?php $future=false;
foreach ($bill['rows'] as $key=>$row):
    if (!$row['left']) continue;
    if (!$future && $row['on']>$today): $future=true; ?>
<p class="fa-note">Pay ahead only if the parent requests it.</p>
<?php endif; ?>
<div class="fa-line">
<div><?= e($row['label']) ?><small><?= fa_rupees($row['left']) ?> outstanding · due <?= fa_short($row['on']) ?><?= $row['until']!==$row['on']?' · grace to '.fa_short($row['until']):'' ?></small>
<small data-left></small></div>
<input aria-label="<?= e($row['label']) ?>" name="split[<?= e($key) ?>]" data-due="<?= $future?0:1 ?>" data-max="<?= $row['left'] ?>" data-on="<?= $row['on'] ?>" type="number" min="0" step=".01" max="<?= fa_decimal($row['left']) ?>" value="<?= $future?'':fa_decimal($row['left']) ?>">
</div>
<?php endforeach; ?>
</section>
<section class="fa-card fa-sticky"><h2>After this payment</h2>
<div aria-live="polite">
<div class="fa-line">Applied <b data-applied></b></div>
<div class="fa-line">Due now <b data-balance></b></div>
<div class="fa-line">Upcoming <b data-soon></b></div>
<p data-remaining></p></div>
<button class="primary" name="op" value="pay">Record and create receipt</button>
<small>Records money already received. Review the split carefully. The receipt is final.</small>
</section>
</form>
