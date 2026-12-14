<?php
$history=fp_history();
$available=fp_available($history,$today);
$defaults=fp_defaults($available,$today);
function fp_options(array $options,string $value): void {
    foreach ($options as $key=>$text) echo '<option value="'.e((string)$key).'" '.($value===$key?'selected':'').'>'.e($text).'</option>';
}
function fp_item_editor(array $i): void {
    $key='items['.$i['id'].']';
    $bindings=[''=>'No calendar slot'];
    foreach (array_merge(FP_SLOTS,FP_DAYS) as $slot) $bindings[$slot]=FA_LABELS[$slot];
?>
<div class="fp-item">
<input type="hidden" name="<?= $key ?>[id]" value="<?= $i['id'] ?>">
<div class="fp-fields">
<label>Item name<input name="<?= $key ?>[label]" maxlength="70" value="<?= e($i['label']) ?>" required></label>
<label>Type<select data-type name="<?= $key ?>[type]"><?php fp_options(FP_TYPES,$i['type']); ?></select></label>
<label>Frequency<select data-cycle name="<?= $key ?>[cycle]"><?php fp_options(FP_CYCLES,$i['cycle']); ?></select></label>
<label>Amount (₹)<input type="number" data-amount name="<?= $key ?>[amount]" min="0" max="999999" value="<?= $i['amount'] ?>" required></label>
<button type="button" data-remove aria-label="Remove item">×</button>
</div>
<div class="fa-actions">
<label data-optional><input type="checkbox" name="<?= $key ?>[optional]" <?= $i['optional']?'checked':'' ?>>Optional</label>
<label data-prorate><input type="checkbox" name="<?= $key ?>[prorate]" <?= $i['prorate']?'checked':'' ?>>Prorate first month</label>
<label data-derived><input type="checkbox" name="<?= $key ?>[derived]" <?= ($i['derived']??($i['base']!==null))?'checked':'' ?>>Calculate from base × 3</label>
<label data-base>Base per month (₹)<input type="number" name="<?= $key ?>[base]" min="0" max="333333" value="<?= $i['base'] ?>"></label>
<label data-binding>Calendar slot<select name="<?= $key ?>[binding]"><?php fp_options($bindings,$i['binding']); ?></select></label>
</div></div>
<?php
}
function fp_table(array $d): void { ?>
<div class="fp-table">
<div class="fp-heading"><b>Fee item</b><b>Rate</b><b>When charged</b><b>First period</b></div>
<?php foreach ($d['items'] as $i): ?>
<div><span><?= e($i['label']) ?><?= $i['optional']?'<small>Optional</small>':'' ?></span><strong><?= fp_price($i) ?></strong><span><?= FP_CYCLES[$i['cycle']] ?></span><span><?= $i['prorate']?'By calendar day':($i['cycle']==='use'?'When recorded':'Full rate') ?></span></div>
<?php endforeach; ?></div>
<small>Prepaid · Monthly and quarterly charges on day <?= $d['dueDay'] ?> · <?= $d['grace'] ?> days’ grace · <?= fa_rupees($d['late']*100) ?> monthly late fee · Bookings due <?= $d['lead'] ?> day(s) ahead</small>
<?php }
$edit=(int)($_GET['edit']??0);
$duplicate=(int)($_GET['duplicate']??0);
$source=$history[$edit?:$duplicate][0]??null;
if ($admin && (isset($_GET['new']) || $source)):
    $template=($_GET['template']??'')==='external'?'external':'school';
    $d=$source?:fp_seed(fa_plans()[-1],$template);
    if (!$source && $template==='school') {
        $d['items'][0]['base']=fee_int('school_fee_monthly',7900);
        $d['items'][0]['derived']=false;
    }
    if (!$source) $d['name']='';
    if ($duplicate) $d['name']=mb_substr($d['name'],0,82).' copy';
?>
<a href="?view=plans">← All fee plans</a>
<?php if (!$source): ?><div class="fa-actions">Start with <a href="?view=plans&amp;new=1" class="fa-btn <?= $template==='school'?'fp-picked':'' ?>">School</a><a href="?view=plans&amp;new=1&amp;template=external" class="fa-btn <?= $template==='external'?'fp-picked':'' ?>">External daycare</a></div><?php endif; ?>
<form method="post" data-editor>
<?php fa_hidden(); ?>
<input type="hidden" name="plan" value="<?= $edit ?>">
<input type="hidden" name="last" value="<?= $source['id']??0 ?>">
<input type="hidden" name="process" value="editor">
<section class="fa-card">
<div class="fa-head"><h1><?= $edit?'Edit plan':'Create plan' ?></h1><strong data-state class="amber"><?= $edit?ucfirst($source['state']).' · v'.$source['id']:'Unsaved preview' ?></strong></div>
<div class="fa-fields">
<label>Plan name<input name="name" value="<?= e($d['name']) ?>" required maxlength="90"></label>
<label>Programme<input list="programmes" name="programme" value="<?= e($d['programme']) ?>" maxlength="70" required></label>
<datalist id="programmes"><?php foreach (array_unique(array_column($available,'programme')) as $programme): ?><option value="<?= e($programme) ?>"><?php endforeach; ?></datalist>
<label>Schedule<select name="pack"><?php fp_options(['school'=>'School','external'=>'External daycare'],$d['pack']); ?></select></label>
<label>Effective from<input type="date" name="effective" required min="<?= $today ?>" value="<?= max($today,$source['effective']??'') ?>"></label>
</div>
<label><input type="checkbox" name="default">Make this the programme default for new children on publication</label>
<small>Publishing preserves existing child agreements. Duplicate a published plan to change programme.</small>
</section>
<div class="fp-grid">
<div class="fa-card"><div class="fa-head"><h2>Fee items</h2><button type="button" data-add>+ Add item</button></div>
<div data-items><?php foreach ($d['items'] as $item) fp_item_editor($item); ?></div>
<template data-template><?php fp_item_editor(['id'=>'NEWKEY','label'=>'','type'=>'service','cycle'=>'monthly','amount'=>0,'binding'=>'','prorate'=>true,'optional'=>true,'base'=>null]); ?></template>
<button type="button" data-add>+ Add item</button>
<h3>Billing rules</h3>
<div class="fa-fields"><?php foreach (['dueDay'=>['Billing day',28],'grace'=>['Grace days',60],'late'=>['Monthly late fee (₹)',999999],'lead'=>['Booking lead days',30]] as $key=>[$label,$max]): ?>
<label><?= $label ?><input type="number" name="<?= $key ?>" min="<?= $key==='dueDay'?1:0 ?>" max="<?= $max ?>" required value="<?= $d[$key] ?>"></label>
<?php endforeach; ?></div>
<small>Annual items follow the joining anniversary. Weekday calendar slots are optional and prorated. Per-use items require a booking or staff entry.</small>
</div>
<aside class="fa-card fp-preview"><h2>Rate preview</h2><small data-preview-status class="amber">Unsaved preview</small><div data-rate-preview aria-live="polite"><?php fp_preview_rates($d); ?></div>
<button name="op" value="draft">Save draft</button>
<label><input type="checkbox" name="confirm">I reviewed the rates and effective date</label>
<button name="op" value="published" class="primary" disabled>Publish plan</button>
<small>Publishing never invoices or collects money.</small></aside>
</div></form>
<?php return; endif; ?>
<div class="fa-head"><div><h1>Fee plans</h1><small>Choose a programme, compare rates and review the billing schedule.</small></div>
<?php if ($admin): ?><div class="fa-actions"><a class="fa-btn" href="/fees/cofee_sync.php">CoFee sync</a><a class="fa-btn primary" href="?view=plans&amp;new=1">+ Create plan</a></div><?php endif; ?></div>
<?php if ($admin && !fa_query("SELECT id FROM fee_plan_versions WHERE source_key='legacy--1-school'")->fetchColumn()): ?>
<section class="fa-card"><h2>Bring in existing rates</h2>
<p>Import School rates, the Parent Fee Guide and custom cards as separate school and daycare plans. School rates become the initial defaults. Existing accounts and invoices stay unchanged.</p>
<form method="post"><?php fa_hidden(); ?><input type="hidden" name="process" value="import">
<label><input type="checkbox" name="confirm" required>I reviewed the existing rate cards.</label>
<button class="primary">Import rate cards</button></form></section>
<?php endif; ?>
<div class="fa-actions">
<?php $filter=$_GET['status']??'all'; foreach (['all'=>'All plans','published'=>'Published','draft'=>'Drafts','archived'=>'Archived'] as $key=>$label):
if (!$admin && $key!=='published') continue; ?>
<a class="fa-btn <?= $filter===$key?'fp-picked':'' ?>" href="?view=plans&amp;status=<?= $key ?>"><?= $label ?></a>
<?php endforeach; ?>
</div>
<?php
$shown=0;
foreach ($history as $pid=>$versions):
    $v=$admin?$versions[0]:($available[$pid]??null);
    if (!$v) continue;
    $live=$available[$pid]??null;
    if ($filter==='published' && $live) $v=$live;
    if ($filter==='all'?$v['state']==='archived':$filter!==$v['state']) continue;
    $shown++;
    $isDefault=($defaults[$v['programme']]??null)===$pid && ($live['id']??null)===$v['id'];
    $status=$v['state']==='published' && $v['effective']>$today?'Scheduled':ucfirst($v['state']);
?>
<section class="fa-card fp-card">
<div class="fa-head"><div><small><?= e($v['programme']) ?> · <?= $status ?> · v<?= $v['id'] ?> <?= $isDefault?'· Default':'' ?><?= $v['source_key']?' · Imported':' · From '.fa_short($v['effective']) ?></small>
<h2><?= e($v['name']) ?></h2></div><strong class="fp-rate"><?= e(fp_rate($v)) ?></strong></div>
<?php if ($live && $live['id']!==$v['id']): ?><p>Currently published · v<?= $live['id'] ?> · <?= e(fp_rate($live)) ?></p><?php endif; ?>
<details <?= ($isDefault && $shown===1) || (int)($_GET['focus']??0)===$pid?'open':'' ?>><summary>Preview <?= count($v['items']) ?> items and billing rules</summary><?php fp_table($v); ?></details>
<div class="fa-actions">
<?php if ($v['state']==='published'): ?>
<details><summary>Assign to child</summary><form method="get" class="fa-actions">
<input type="hidden" name="view" value="setup"><input type="hidden" name="planId" value="<?= $pid ?>">
<input type="hidden" name="start" value="<?= max($today,$v['effective']) ?>">
<select name="student_id" aria-label="Child" required><option value="">Choose a child</option><?php foreach ($children as $child): ?><option value="<?= $child['id'] ?>"><?= e(fa_name($child).' · '.$child['grade'].' · '.$child['admission_number']) ?></option><?php endforeach; ?></select>
<button>Review first bill →</button></form></details>
<?php endif; if ($admin): ?>
<?php if ($v['state']!=='archived'): ?><a href="?view=plans&amp;edit=<?= $pid ?>">Edit</a><?php endif; ?>
<a href="?view=plans&amp;duplicate=<?= $pid ?>">Duplicate</a>
<details><summary>Version history</summary>
<?php foreach ($versions as $idx=>$entry): ?>
<details><summary>v<?= $entry['id'] ?> · <?= ucfirst($entry['state']) ?> · <?= e($entry['actor']) ?> · <?= e($entry['created_at']) ?></summary>
<b><?= e($entry['name'].' · '.$entry['programme']) ?></b> · <?= $entry['source_key']?'Imported':fa_short($entry['effective']) ?><?= $entry['made_default']?' · Made default':'' ?>
<?php if (isset($versions[$idx+1])): ?><small><?= e(fp_changes($versions[$idx+1],$entry)) ?></small><?php endif; ?>
<?php fp_table($entry); ?></details>
<?php endforeach; ?></details>
<?php if ($v['state']!=='archived'): ?><details><summary>Archive</summary>
<form method="post"><?php fa_hidden(); ?><input type="hidden" name="process" value="editor"><input type="hidden" name="plan" value="<?= $pid ?>"><input type="hidden" name="last" value="<?= $versions[0]['id'] ?>"><input type="hidden" name="effective" value="<?= $today ?>">
<label><input type="checkbox" name="confirm" required>Remove this plan from new setups. Existing agreements continue.</label><button name="op" value="archived">Archive plan</button></form></details><?php endif; endif; ?>
</div></section>
<?php endforeach; if (!$shown): ?><p>No matching plans.</p><?php endif; ?>
<section class="fa-card"><h2>Other settings</h2><div class="fa-actions">
<a href="?view=care">Care register &amp; closures</a><a href="/fees/tools.php">Parent tools</a>
<?php if ($admin): ?><a href="/fees/config.php">Public calculator rates &amp; CoFee settings</a><?php endif; ?></div>
<small>Prepaid and non-refundable. Attendance never changes a bill automatically. Public calculator rates are managed separately.</small></section>
