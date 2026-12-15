<?php
require_once __DIR__.'/../fee_summary.php';
$positions=fa_positions(db(),$today,array_keys($children));
$readyIds=fa_query('SELECT student_id,active FROM fee_accounts')->fetchAll(PDO::FETCH_KEY_PAIR);
uasort($children,static fn($l,$r)=>($positions[$r['id']]['due']??0)<=>($positions[$l['id']]['due']??0));
?>
<aside class="fa-rail fa-card">
<details open data-picker>
<summary>Children <small><?= count($children) ?></small></summary>
<input type="search" data-find placeholder="Name, parent, phone or ID" aria-label="Find another child">
<select data-filter aria-label="Filter children"><option value="">All children</option><option value="due">Due now</option><option value="late">Overdue</option><option value="setup">Needs setup</option><option value="credit">Credit available</option></select>
<div class="fa-scroll">
<?php foreach ($children as $id=>$child):
    $linkedChild=$cfStudents[$id]??null;
    $pos=$positions[$id]??[];
    $due=$pos['due']??0;
    $isActive=!empty($readyIds[$id]);
    $to=in_array($view,['collect','care'],true) && $isActive?$view:'account';
    $filters=implode(' ',[$due?'due':'',!empty($pos['overdue'])?'late':'',$isActive?'':'setup',!empty($pos['credit'])?'credit':'']);
?>
<a data-desk class="fa-child" data-filter-values="<?= e($filters) ?>" data-search="<?= e(implode(' ',[$child['parent_phone'],$child['admission_number'],$child['parent_name'],...($linkedChild['labels']??[])])) ?>" href="?view=<?= $to ?>&amp;student_id=<?= $id ?>" <?= $sid===$id?'aria-current="true"':'' ?>>
<span><?= e(fa_name($child)) ?><small><?= e($child['grade']) ?><?= isset($readyIds[$id]) && !$isActive?' · Draft':'' ?></small></span>
<b class="<?= $due?'amber':($isActive?'green':'') ?>"><?= $due?fa_rupees($due):($isActive?'Clear':(isset($cfFamily[$id])?'Shared':($linkedChild?fa_rupees($linkedChild['received']).' paid':(isset($cfCarried[$id])?'Prepaid':'Set up')))) ?></b></a>
<?php endforeach; ?>
<p data-empty hidden>No matches</p>
</div></details>
</aside>
