<?php
declare(strict_types=1);
require_once __DIR__.'/../fee_breakdown.php';
require_once __DIR__.'/financial_year.php';

require_once __DIR__.'/family_helpers.php';
$anchor=(int)($_GET['family']??0);
$current=$familyState['keys'][$anchor]??null;
$period=fa_year_label(['start'=>$fy],fa_school_start($cfStudents));
$source=$cfLatest?'Payments through '.fa_short($cfLatest['end']):'No payment history imported this year';
if (!$current):
    $siblings=array_filter($families,static fn($g)=>count($g['ids'])>1);
?>
<div class="fa-head"><div><h1>Families</h1><small><?= e($period) ?></small></div><a href="?view=breakdown">Fee breakdown →</a></div>
<div class="fa-stats">
<div>Family accounts<strong><?= count($families) ?></strong><?= count($children) ?> enrolled children</div>
<div>Multiple children<strong><?= count($siblings) ?></strong>Grouped for reporting</div>
<div>Shared care to split<strong class="amber"><?= fa_rupees(array_sum(array_column($families,'pending'))) ?></strong>Included once per family</div>
</div>
<section class="fa-card">
<h2>Find a family</h2><small><?= e($source) ?> · Open a statement to see siblings, school balances and individual receipts.</small>
<div class="fa-fields">
<label>Parent, child or phone<input type="search" data-find placeholder="Search families" autocomplete="off"></label>
<label>Show<select data-filter><option value="">All families</option><option value="unpaid">Raised and unpaid</option><option value="multiple">Multiple children</option><option value="shared">Awaiting allocation</option><option value="next">Upcoming request</option><option value="due">School balance due</option></select></label>
</div>
<?php foreach ($siblings+array_diff_key($families,$siblings) as $key=>$family):
    $ids=$family['ids'];
    $names=$contacts=[];
    foreach ($ids as $id) {
        if (!empty($children[$id]['parent_name'])) $names[]=$children[$id]['parent_name'];
        $contacts[]=$children[$id]['parent_phone']??'';
        array_push($contacts,...($cfStudents[$id]['labels']??[]));
    }
    $next=array_key_first($family['requests']);
    $raised=cf_raised_summary(array_intersect_key($cfStudents,array_flip($ids)));
    $flags=[$raised['count']?'unpaid':'',count($ids)>1?'multiple':'',$family['pending']?'shared':'',$next?'next':'',$family['due']?'due':''];
?>
<a class="fa-child fi-family" href="?view=families&amp;family=<?= $ids[0] ?>" data-filter-values="<?= implode(' ',$flags) ?>" data-search="<?= e(implode(' ',$contacts)) ?>">
<span><?= e(implode(' / ',array_unique($names))?:fi_names($children,$ids)) ?>
<small><?= $names?e(fi_names($children,$ids)):'Parent name unavailable' ?></small>
<?php if ($raised['count']): ?><small class="amber">Pending · <?= e(fa_raised_amount($raised)) ?></small><?php endif; ?>
<?php if ($family['pending']): ?><small class="amber"><?= fa_rupees($family['pending']) ?> to split</small><?php endif; ?></span>
<span><small>Received</small><?= $family['rows']?fa_rupees($family['paid']):'—' ?></span>
<span><small><?= $next?'Request · '.fa_short($next):'Next request' ?></small><?= $next?fa_rupees($family['requests'][$next]):'—' ?></span>
<span><small>School due</small><?= $family['due']===null?'—':fa_rupees($family['due']) ?></span>
</a>
<?php endforeach; ?>
<p data-empty hidden>No matching families. Try a different name or filter.</p></section>
<?php return; endif;
$family=$families[$current];
$ids=$family['ids'];
$next=array_key_first($family['requests']);
$schoolRows=fi_school_rows(db(),array_intersect_key($children,array_flip($ids)),$fy,$today);
$basis=match(explode(':',$current)[0]) {
    'shared'=>'Shared Aftercare receipts',
    'admission'=>'Linked through admissions',
    'manual'=>'Grouped by an administrator',
    'payer'=>'Shared payer on confirmed profiles',
    default=>'Individual profile'
};
?>
<div class="fa-actions"><a href="?view=families">← All families</a><button type="button" data-print>Print statement</button></div>
<div class="fa-head"><div><h1><?= e(fi_names($children,$ids)) ?></h1>
<small><?= e($period) ?></small><small><?= e($source) ?> · <?= count($ids)>1?$basis:'Individual profile' ?></small></div></div>
<div class="fa-stats">
<div>Received<strong class="green"><?= $family['rows']?fa_rupees($family['paid']):'—' ?></strong><?= count($family['rows']) ?> <?= count($family['rows'])===1?'payment':'payments' ?></div>
<div>Next request<strong><?= $next?fa_rupees($family['requests'][$next]):'—' ?></strong><?= $next?fa_short($next):'No upcoming date reported' ?></div>
<div>School due now<strong><?= $family['due']===null?'—':fa_rupees($family['due']) ?></strong><?= $family['due']===null?'No active balance data':'Separate school ledger' ?></div>
</div>
<?php if ($family['pending']): ?>
<p class="fa-note"><?= fa_rupees($family['pending']) ?> in shared daycare payments is included once in the family total. <a href="#shared">Assign each child’s share →</a></p>
<?php endif; ?>
<div class="fi-members">
<?php foreach ($ids as $id):
    $child=$children[$id]; $position=$positions[$id]??null; $schedules=$cfStudents[$id]['schedules']??[]; ?>
<section class="fa-card">
<h2><a href="?view=account&amp;student_id=<?= $id ?>"><?= e(fa_name($child)) ?> →</a></h2>
<small><?= e(implode(' · ',array_filter([$child['grade'],$child['parent_name'],$child['parent_phone']]))) ?></small>
<?php fa_line('Assigned to child',$family['shares'][$id] || ($family['rows'] && !$family['pending'])?fa_rupees($family['shares'][$id]):($family['pending']?'Split pending':'—'),'','green'); ?>
<?php if (!empty($cfStudents[$id]['raised'])) fa_raised_lines($cfStudents[$id],$cfLatest['end']); ?>
<?php if (!$schedules): ?><small>Schedule unconfirmed</small><?php endif; ?>
<?php foreach ($schedules as $group=>$schedule): ?>
<h3><?= e($group) ?></h3><?= e(fa_rate_label($schedule)) ?>
<?php if ($schedule['through']): ?><small>Covered <?= fa_short($schedule['from']) ?> – <?= fa_short($schedule['through']) ?></small><?php endif; ?>
<small><?= e(fa_request_label($schedule,$today,$cfLatest['end'])) ?></small>
<?php endforeach; ?>
<?php if (isset($cfCarried[$id])): ?><small>Prepaid through <?= fa_short($cfCarried[$id]['through']) ?></small><?php endif; ?>
<?php if ($position) fa_line('School due',fa_rupees($position['due']),$position['account']?'Upcoming · '.fa_rupees($position['soon']):'Separate invoices'); ?>
</section>
<?php endforeach; ?>
</div>
<?php if (count($family['requests'])>1): ?><section class="fa-card"><h2>Upcoming requests</h2>
<?php foreach ($family['requests'] as $date=>$amount) fa_line(fa_short($date),fa_rupees($amount)); ?></section><?php endif; ?>
<section class="fa-card" id="shared">
<h2>Payment history</h2>
<small>Each receipt is counted once on its payment date. A split changes reporting only. It leaves the original receipt, invoices and fees intact.</small>
<?php if (!$family['rows']): ?><p>No linked receipts in this financial year.</p><?php endif; ?>
<?php foreach ($family['rows'] as $r):
    $allocations=[];
    foreach ($r['shares'] as $id=>$share) $allocations[]=fa_name($children[$id]).' · '.fa_rupees($share);
?>
<div class="fa-line"><div>
<a href="<?= e(fi_receipt_url($r)) ?>"><?= fa_short($r['paid']) ?> · <?= e($r['invoice']?:'Receipt') ?> →</a>
<small><?= e($r['group'].' · '.fa_payment_method($r['method']).' · '.$r['payer']) ?></small>
<small><?= e(fa_service_label($r)) ?></small>
<?php if ($r['notes']): ?><small><?= e($r['notes']) ?></small><?php endif; ?>
<?php if ($r['shared']): ?><small class="<?= $allocations?'green':'amber' ?>"><?= e(implode(' / ',$allocations)?:'Awaiting split') ?></small>
<?php else: ?><small><?= e(fa_name($children[$r['childId']])) ?></small><?php endif; ?>
</div><b><?= fa_rupees($r['amount']) ?></b></div>
<?php if ($r['shared']): ?>
<details class="fi-edit"><summary><?= $allocations?'Edit split':'Split payment' ?></summary>
<form method="post" data-split="<?= $r['amount'] ?>">
<?php fi_form($familyState,$anchor,'split'); ?><input type="hidden" name="stamp" value="<?= fi_stamp($r) ?>">
<div class="fa-fields">
<?php foreach ($ids as $id): ?><label><?= e(fa_name($children[$id])) ?> · ₹
<input required type="number" step="0.01" min="0" max="<?= fa_decimal($r['amount']) ?>" name="shares[<?= $id ?>]" value="<?= isset($r['shares'][$id])?fa_decimal($r['shares'][$id]):'' ?>"></label><?php endforeach; ?>
</div><div class="fa-actions"><button type="submit">Save split</button><output aria-live="polite"></output></div>
</form></details>
<?php endif; endforeach; ?>
</section>
<?php if ($schoolRows): ?>
<section class="fa-card"><h2>School ledger · <?= fa_rupees(array_sum(array_column($schoolRows,'amount'))) ?> net</h2>
<small>These entries can overlap with the payment history above.</small>
<?php foreach ($schoolRows as $r): ?><div class="fa-line"><div><a href="<?= e(fi_receipt_url($r)) ?>"><?= e(fa_name($children[$r['childId']])) ?></a>
<small><?= fa_short($r['paid']) ?> · <?= e(fa_payment_method($r['method'])) ?></small></div><b><?= fa_rupees($r['amount']) ?></b></div><?php endforeach; ?>
</section><?php endif; ?>
<?php if (!isset($familyState['review'][$anchor])): ?>
<details class="fa-card fi-edit"><summary>Manage family</summary>
<p>Verify the guardian before grouping children. These links are for admin reporting only and grant no account access.</p>
<form method="post"><?php fi_form($familyState,$anchor,'join'); ?>
<label>Add one child<select name="other" required><option value="">Select an enrolled child</option>
<?php foreach ($children as $id=>$child):
    if (in_array($id,$ids,true) || count($families[$familyState['keys'][$id]]['ids'])>1) continue; ?>
<option value="<?= $id ?>"><?= e(implode(' · ',array_filter([fa_name($child),$child['parent_name'],$child['admission_number']]))) ?></option>
<?php endforeach; ?></select></label><button type="submit">Add to family</button></form>
<?php if (count($ids)>1): ?>
<form method="post"><?php fi_form($familyState,$anchor,'detach'); ?>
<label>Separate one child<select name="other" required><option value="">Select a member</option>
<?php foreach ($ids as $id): ?><option value="<?= $id ?>"><?= e(fa_name($children[$id])) ?></option><?php endforeach; ?>
</select></label><button type="submit">Separate from family</button></form>
<?php endif; ?></details>
<?php endif; ?>
