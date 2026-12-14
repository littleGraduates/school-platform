<?php
$rates=$a['rates'];
if (count(fp_slots($a))<2) {
    echo '<p>This agreement has no weekday slots. Choose Change fee plan to review alternatives.</p>';
    return;
}
?>
<form method="post" class="fa-columns" data-arrangement="change">
<section class="fa-card">
<h2>Change weekday care</h2>
<?php fa_hidden($sid,$revision); ?>
<p>Current plan · <?= FA_LABELS[fa_care_at($a,$today)] ?></p>
<label>Starting<input type="date" name="on" required value="<?= max($today,$a['start']) ?>" min="<?= max($today,$a['start']) ?>" max="<?= fa_day($today,'+3 months') ?>"></label>
<label>New care plan<select name="care" required>
<option value="">Select a plan</option>
<?php foreach (fp_slots($a) as $code): ?>
<option value="<?= $code ?>"><?= FA_LABELS[$code] ?><?= $code!=='none'?' · '.fa_rupees($rates[$code]*100):'' ?></option>
<?php endforeach; ?></select></label>
<label>Reason for change<textarea maxlength="250" name="reason" required></textarea></label>
<p>Mid-month changes split the charge by calendar day. Approving a reduction carries the excess forward as credit.</p>
<div data-refund hidden><label><input type="checkbox" name="refund"> I have already refunded this credit. Record a refund instead.</label>
<div data-refund-fields hidden><?php fa_payment_fields($today); ?></div></div>
</section>
<section class="fa-card">
<div data-preview aria-live="polite"><p>Choose a plan to compare monthly charges.</p></div>
<button class="primary" name="op" value="change" disabled>Approve care change</button>
</section></form>
