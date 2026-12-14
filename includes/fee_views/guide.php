<?php
declare(strict_types=1);
require_once __DIR__.'/helpers.php';
header('Cache-Control: private, no-store');
$student=fee_student_lookup($studentId);
$bill=$context['bill'];
$a=$context['plan'];
$today=date('Y-m-d');
$a=fp_at($a,$today);
?>
<!doctype html><html lang="en"><head>
<meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1">
<title>Parent fee guide · <?= e(app_name()) ?></title>
<link rel="stylesheet" href="/assets/css/fee-accounts.css?v=<?= e(asset_version()) ?>">
<script src="/assets/js/fee-accounts.js?v=<?= e(asset_version()) ?>" defer></script>
</head><body class="fa-paper"><main class="fa" style="max-width:850px">
<div class="fa-actions"><a href="/fees/?view=account&amp;student_id=<?= $studentId ?>">← Fee account</a><button class="primary" data-print>Print / PDF</button></div>
<section class="fa-card">
<div class="fa-head"><b><?= e(app_name()) ?></b><small>Fee statement · <?= fa_short($today) ?></small></div>
<h1><?= e(fa_name($student)) ?></h1>
<p><?= e($student['grade']) ?> · <?= e($a['plan']) ?> · From <?= fa_short($a['start']) ?></p>
<?php fa_metrics($bill); ?>
<h2>What’s due</h2>
<?php if (!$bill['due']) echo '<p>All clear.</p>';
foreach (['Today','Upcoming','Paid and waived'] as $i=>$title) {
    if ($i) echo '<h3>'.$title.'</h3>';
    foreach ($bill['rows'] as $key=>$row) {
        if (($row['left']?($row['on']<=$today?0:1):2)!==$i) continue;
        $detail=fa_short($row['on']);
        if (str_starts_with($key,'care-')) $detail.=' · '.$row['detail'];
        if (!empty($row['discount']) && !str_starts_with($key,'care-')) $detail.=' · less '.fa_rupees($row['discount']).' approved adjustment';
        if ($row['left']) $detail.=' · pay by '.fa_short($row['until']);
        if ($row['paid'] && $row['left']) $detail.=' · '.fa_rupees($row['paid']).' already covered';
        if ($row['credit']) $detail.=' · less '.fa_rupees($row['credit']).' care credit';
        fa_line($row['label'],fa_rupees($row['left']?:$row['amount']),$detail);
    }
}
foreach ($bill['moves'] as [$from,$to,$amt]) fa_line('Care credit toward '.$bill['rows'][$to]['label'],fa_rupees($amt),'From '.$bill['rows'][$from]['label'],'green');
foreach (fa_query("SELECT description FROM fee_account_events WHERE student_id=? AND event_type='credit' ORDER BY id DESC",[$studentId]) as $credit): ?>
<p class="green"><?= e($credit['description']) ?></p>
<?php endforeach; ?>
<p>Fees are prepaid and non-refundable. Recurring charges have <?= $a['rates']['grace'] ?> days of grace. A <?= fa_rupees($a['rates']['late']*100) ?> late fee applies once per overdue month. Day bookings are due <?= (int)($a['definition']['lead']??1) ?> day(s) before care.</p>
<small>Amounts cover this fee plan. Separate invoices are excluded.</small>
</section></main></body></html>
