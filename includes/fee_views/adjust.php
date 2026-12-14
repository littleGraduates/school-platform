<dialog class="fa-adjust" aria-labelledby="adjust-title">
<form method="post" data-adjust>
<?php fa_hidden($sid,$revision); ?>
<input type="hidden" name="op" value="adjust">
<div class="fa-head"><h2 id="adjust-title">Adjust fees</h2><button type="button" data-dismiss aria-label="Close">×</button></div>
<strong><?= e(fa_name($student)) ?></strong>
<small>Prepaid · non-refundable. Approve exceptions only on parent request. Attendance never changes the bill.</small>
<input type="hidden" name="dates"><small data-reviewed-days></small>
<label>Exception<select name="action">
<option value="reduce">Reduce a fee</option><option value="waive">Waive a fee</option>
<option value="extra">Add a charge</option><option value="pause">Pause one billing period</option>
<option value="credit">Give credit on a paid fee</option><option value="refund">Record an exceptional refund</option>
</select></label>
<label data-target>Charge<select name="charge">
<?php foreach (['Outstanding','Paid','Upcoming'] as $i=>$group): ?>
<optgroup label="<?= $group ?>">
<?php foreach ($bill['rows'] as $key=>$row):
    if (!$row['amount'] || ($row['left']?($row['on']>$today?2:0):1)!==$i) continue; ?>
<option value="<?= e($key) ?>" data-recurring="<?= fa_recurring($key,$row)?1:0 ?>" data-cost="<?= $row['amount'] ?>" data-paid="<?= $row['paid'] ?>"><?= e($row['label']) ?> · <?= fa_rupees($row['amount']) ?> · <?= fa_short($row['on']) ?></option>
<?php endforeach; ?></optgroup>
<?php endforeach; ?>
</select></label>
<label data-extra hidden>Charge name shown to parent<input name="label" maxlength="80"></label>
<label data-amount>Amount (₹)<input name="amount" type="number" min=".01" step=".01" required></label>
<div class="fa-note" data-adjust-preview aria-live="polite"></div>
<label>Reason for approval · internal only<textarea name="reason" maxlength="250" rows="2" required></textarea></label>
<fieldset data-refund-details disabled hidden>
<?php fa_payment_fields($today); ?>
<label><input type="checkbox" name="confirmed" required> I already returned the money. This creates a receipt and does not send funds.</label>
</fieldset>
<button class="primary" type="submit">Approve adjustment</button>
</form>
</dialog>
