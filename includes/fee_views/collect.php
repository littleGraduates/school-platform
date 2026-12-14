<form method="post" data-collect data-end="<?= $bill['end'] ?>" class="fa-columns fa-collection">
<section class="fa-card">
<h2>Record a payment</h2>
<?php fa_hidden($sid,$revision); ?>
<label>Amount received (₹)<input type="number" name="total" step=".01" min=".01" inputmode="decimal" required value="<?= $bill['due']?fa_decimal($bill['due']):'' ?>"></label>
<?php fa_payment_fields($today); ?>
<input type="hidden" name="allocation" value="oldest">
<small data-allocation>Oldest first · includes upcoming charges only after current dues are covered.</small>
<details data-split><summary>Change allocation</summary>
<button type="button" data-fill>Reset to oldest first</button>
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
<?php endforeach; ?></details>
</section>
<section class="fa-card fa-sticky"><h2>After this payment</h2>
<div aria-live="polite">
<div class="fa-line">Applied <b data-applied></b></div>
<div class="fa-line">Remaining due <b data-balance></b></div>
<div class="fa-line">Upcoming <b data-soon></b></div>
<p data-remaining></p></div>
<button class="primary" name="op" value="pay">Record &amp; create receipt</button>
<small>Records money already received. Review the amount and method. The receipt is final.</small>
</section>
</form>
