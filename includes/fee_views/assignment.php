<?php
$history=fp_history();
$isDraft=!$active && isset($a['versionId']);
$next=fa_day(substr(max($today,$a['start']??$today),0,7).'-01','+1 month');
if ($active) {
    foreach ($bill['rows'] as $row) {
        if ($row['on']<$next && $row['through']>=$next) $next=fa_day($row['through'],'+1 day');
    }
}
$start=$_GET['start']??($active?$next:($a['start']??$student['joining_date']?:$today));
try { fa_date($start); } catch (Throwable $e) { $start=$today; }
if ($active && $start<=$today) $start=$next;
if (!$active && ($start<fa_day($today,'-1 year') || $start>fa_day($today,'+1 year'))) $start=$today;
$available=fp_available($history,$start);
$defaults=fp_defaults($available,$start);
$programmes=array_values(array_unique(array_column($available,'programme')));
$preferred=strtolower($student['grade'])==='daycare'?'External daycare':'Montessori school';
$pid=(int)($_GET['planId']??($isDraft?$a['planId']:0));
$programme=$_GET['programme']??($available[$pid]['programme']??($a['definition']['programme']??$preferred));
if (!in_array($programme,$programmes,true)) $programme=$programmes[0]??'';
$options=array_filter($available,fn($v)=>$v['programme']===$programme);
$v=$options[$pid]??$options[$defaults[$programme]??0]??reset($options);
$reuse=$v && $isDraft && $a['versionId']===$v['id'];
$siblings=[];
if (!$active && !empty($student['parent_phone'])) {
    foreach ($children as $otherId=>$other) {
        if ($otherId===$sid || $other['parent_phone']!==$student['parent_phone']) continue;
        $raw=fa_query('SELECT arrangement FROM fee_accounts WHERE student_id=? AND active=1',[$otherId])->fetchColumn();
        if (!$raw) continue;
        $prior=fp_at(fa_decode($raw),$start);
        $source='legacy-'.$prior['planId'].'-'.$prior['pack'];
        $match=isset($prior['versionId'])?($available[$prior['planId']]??null):null;
        if (!$match) foreach ($history as $otherPlan=>$revisions) {
            if (in_array($source,array_column($revisions,'source_key'),true)) $match=$available[$otherPlan]??null;
        }
        if ($match) $siblings[$otherId]=[$match['plan_id'],$prior];
    }
}
$copyId=(int)($_GET['copy']??0);
$copy=isset($siblings[$copyId]) && $v && $siblings[$copyId][0]===$v['plan_id']?$siblings[$copyId][1]:null;
if ($copy) $reuse=false;
$copyCurrent=$active && $v && $v['pack']===$a['pack'];
$selectedCare=$reuse?$a['care']:($copyCurrent?fa_care_at($a,$start):'none');
$selectedFrequency=($reuse || $copyCurrent)?$a['frequency']:'';
if (!$active && !$reuse && isset($_GET['invoice']) && $v && $pid===$v['plan_id']) {
    $selectedFrequency=$_GET['frequency']??'';
    $selectedCare=$_GET['care']??'none';
}
if ($copy) {
    $selectedCare=fa_care_at($copy,$start);
    $selectedFrequency=$copy['frequency'];
}
?>
<div class="fa-head"><h2><?= $active?'Schedule a plan change':'Set up fees' ?></h2><a href="?view=plans">View fee plans</a></div>
<?php if (!empty($cfAccount) && !$active): ?>
<p class="fa-note">Check the first unpaid period before confirming a plan. Past payments appear in the history. They do not automatically reduce new bills.</p>
<?php endif; ?>
<?php if ($pid && !isset($options[$pid])): ?><p class="fa-note">The requested plan is unavailable on this date. Review the alternative below.</p><?php endif; ?>
<?php if ($active): ?>
<p class="fa-note">Current agreement · <?= e(fp_at($a,$today)['plan']) ?>. Choose a future unbilled month. Joining charges will not repeat. Existing payments and concessions stay on their original charges.</p>
<?php elseif ($a && !$reuse): ?><p class="fa-note">The saved setup differs from this selection. Review every item and any individual concession before confirming.</p><?php endif; ?>
<div class="fa-columns">
<section class="fa-card">
<?php foreach ($siblings as $otherId=>[$otherPlan]): ?>
<a class="fa-btn" href="?view=setup&amp;student_id=<?= $sid ?>&amp;planId=<?= $otherPlan ?>&amp;start=<?= $start ?>&amp;copy=<?= $otherId ?>">Use <?= e(fa_name($children[$otherId])) ?>’s plan</a>
<?php endforeach; if ($copy): ?><small>Review current published rates. Sibling discounts and payment history are excluded.</small><?php endif; ?>
<form method="get" data-choices>
<input type="hidden" name="view" value="setup"><input type="hidden" name="student_id" value="<?= $sid ?>">
<label>Billing start<input required name="start" type="date" value="<?= e($start) ?>" <?= $active?'min="'.$next.'"':'' ?>></label>
<label>Programme<select name="programme"><?php foreach ($programmes as $label): ?><option <?= $label===$programme?'selected':'' ?>><?= e($label) ?></option><?php endforeach; ?></select></label>
<label>Published plan<select name="planId"><?php foreach ($options as $id=>$plan): ?><option value="<?= $id ?>" <?= $v['plan_id']===$id?'selected':'' ?>><?= e($plan['name']) ?> · v<?= $plan['id'] ?><?= ($defaults[$programme]??null)===$id?' · Default':'' ?></option><?php endforeach; ?></select></label>
<noscript><button>Load choices</button></noscript>
</form>
<?php if (!$v): ?><p>No published plan on this date.</p></section></div><?php return; endif;
$rates=$v['items'];
$tuition=array_filter($rates,fn($r)=>$r['type']==='tuition');
$days=array_filter($rates,fn($r)=>in_array($r['binding'],FP_DAYS,true));
$slots=array_filter($rates,fn($r)=>in_array($r['binding'],FP_SLOTS,true));
$joining=$reuse?$a['joining']:(!isset($_GET['invoice']) && empty($cfAccount) && !$legacy['n'] && $start>=$today);
?>
<form id="fp-assignment" method="post" data-assignment>
<?php fa_hidden($sid,$revision); ?>
<input type="hidden" name="process" value="assignment">
<input type="hidden" name="version" value="<?= $v['id'] ?>">
<input type="hidden" name="planId" value="<?= $v['plan_id'] ?>">
<input type="hidden" name="start" value="<?= e($start) ?>">
<?php if ($tuition): ?>
<label>Tuition<select name="frequency">
<?php foreach ($tuition as $i): ?><option value="<?= $i['cycle'] ?>" <?= $selectedFrequency===$i['cycle']?'selected':'' ?>><?= FP_CYCLES[$i['cycle']].' · '.fp_price($i) ?></option><?php endforeach; ?></select></label>
<?php endif; if ($slots): ?>
<label>Weekday care<select name="care"><option value="none">No weekday care</option>
<?php foreach ($slots as $i): ?><option value="<?= $i['binding'] ?>" <?= $selectedCare===$i['binding']?'selected':'' ?>><?= e($i['label']).' · '.fp_price($i) ?></option><?php endforeach; ?></select></label>
<?php endif; if ($days): ?>
<label><input type="checkbox" name="allowDays" <?= ($copy?$copy['allowDays']:((!$reuse && !$copyCurrent) || $a['allowDays']))?'checked':'' ?>>Allow on-demand days</label>
<?php foreach ($days as $i): ?><small><?= e($i['label']).' · '.fp_price($i) ?></small><?php endforeach; endif;
$admission=null;
foreach ($rates as $i):
    if ($i['type']==='admission' && $i['cycle']==='once') $admission=$i;
    if ($i['type']==='tuition' || $i['binding'] || !$i['optional'] || ($active && $i['cycle']==='once')) continue; ?>
<label><input type="checkbox" name="selected[]" value="<?= $i['id'] ?>" <?= ($reuse || $copyCurrent || $copy) && in_array($i['id'],$copy['selected']??$a['selected']??[],true)?'checked':'' ?>><?= e($i['label']).' · '.fp_price($i).' · '.FP_CYCLES[$i['cycle']] ?></label>
<?php endforeach; if (!$active): ?>
<label><input type="checkbox" name="joining" <?= $joining?'checked':'' ?>>Include one-time joining items and first resource renewal</label>
<?php if ($admin && $admission): ?>
<label><input type="checkbox" name="exception" <?= $reuse && $a['reason']?'checked':'' ?>>Individual admission concession</label>
<div data-concession><label>Agreed amount (₹)<input type="number" name="admission" min="0" step=".01" value="<?= $reuse && $a['reason']?fa_decimal($a['admission']):$admission['amount'] ?>"></label>
<label>Private reason<input name="reason" value="<?= $reuse?e($a['reason']):'' ?>" maxlength="250"></label></div>
<?php endif; endif; ?>
</form></section>
<section class="fa-card">
<small class="amber">Unsaved preview · <?= e($v['name']) ?> · v<?= $v['id'] ?></small>
<div data-bill-preview aria-live="polite">Calculating…</div>
<?php if ($admin): ?>
<?php if ($legacy['n']): ?><label><input form="fp-assignment" type="checkbox" name="legacy">I checked separate invoices for overlap</label><?php endif; ?>
<label><input form="fp-assignment" type="checkbox" name="reviewed">I reviewed the dates, rates and total</label>
<?php endif; ?>
<div class="fa-actions">
<?php if (!$active): ?><button form="fp-assignment" name="op" value="selection" disabled>Save draft</button><?php endif; ?>
<?php if ($admin): ?><button form="fp-assignment" name="op" value="assign" class="primary" disabled><?= $active?'Schedule change':'Confirm plan' ?></button><?php endif; ?>
</div>
<small><?= !$admin?'An administrator confirms this selection. ':'' ?>Invoices and payments are separate actions.</small>
</section></div>
