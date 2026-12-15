<?php
declare(strict_types=1);
require_once __DIR__.'/../includes/auth.php';
require_once __DIR__.'/../includes/functions.php';
require_once __DIR__.'/../includes/fee_accounts.php';
header('Cache-Control: private, no-store');
header('Referrer-Policy: no-referrer');
header('X-Robots-Tag: noindex, nofollow');
$key=(string)($_GET['t']??'');
$event=preg_match('/^[a-f0-9]{64}$/D',$key)?fa_query('SELECT id,snapshot FROM fee_account_events WHERE receipt_key=?',[$key])->fetch():null;
if (!$event) { http_response_code(404); exit('Receipt not found.'); }
$r=fa_decode($event['snapshot']);
$number='R-'.str_pad((string)$event['id'],4,'0',STR_PAD_LEFT);
?>
<!doctype html><html lang="en"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1">
<title>Receipt <?= $number ?></title><link rel="stylesheet" href="/assets/css/fee-accounts.css">
<script src="/assets/js/fee-accounts.js" defer></script></head>
<body class="fa-paper"><main class="fa"><article class="fa-card">
<div class="fa-head"><strong><?= e($r['school']) ?></strong><button data-print>Print / PDF</button></div>
<small><?= e($r['kind']) ?> receipt <?= $number ?> · issued <?= e($r['issued']) ?></small>
<h1><?= fa_rupees(abs($r['total'])) ?></h1>
<p><?= $r['total']<0?'Refunded to':'Received from' ?> <?= e($r['parent']?:'parent') ?> for <strong><?= e($r['child']) ?></strong> · <?= e($r['grade']) ?></p>
<small><?= fa_short($r['date']) ?> · <?= e(fa_payment_method($r['method'])) ?><?= $r['ref']?' · Ref '.e($r['ref']):'' ?></small>
<h3>Breakdown</h3>
<?php foreach ($r['lines'] as $line): ?>
<div class="fa-line"><div><?= e($line['label']) ?><?php if (isset($line['from'])): ?><small><?= e(fa_charge_dates($line)) ?></small><?php endif; ?><small><?= $line['left']?fa_rupees($line['left']).' left by '.fa_short($line['by']):'Settled' ?></small></div><b><?= fa_rupees($line['value']) ?></b></div>
<?php endforeach; ?>
<div class="fa-line fa-total">Due at issue <b><?= fa_rupees($r['due']) ?></b></div>
<?php if ($r['through']): ?><p>School paid through <?= fa_short($r['through']) ?></p><?php endif; ?>
<h3>Outstanding and upcoming</h3>
<?php foreach ($r['upcoming'] as [$label,$date,$value]): ?>
<div class="fa-line"><div><?= e($label) ?><small><?= fa_short($date) ?></small></div><b><?= fa_rupees($value) ?></b></div>
<?php endforeach; ?>
<div class="fa-line">Upcoming total <b><?= fa_rupees($r['soon']) ?></b></div>
<small>Recorded by <?= e($r['staff']) ?>. This receipt shows the fee account at issue. Separate invoices are excluded.</small>
</article></main></body></html>
