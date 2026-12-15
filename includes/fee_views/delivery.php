<?php
$delivery=fd_settings();
$running=fd_running($delivery);
$owner=(int)$delivery['owner_id']===(int)$user['id'];
$available=[];
foreach (['whatsapp'=>'WhatsApp','email'=>'Email'] as $key=>$label) {
    $available[$key]=$owner && fd_ready($key,$delivery);
}
$history=fa_query("SELECT j.*,d.student_id,d.bill_on FROM fee_invoice_jobs j
    JOIN fee_invoice_drafts d ON d.id=j.draft_id WHERE j.state IN ('issued','held')
    ORDER BY j.changed_at DESC,j.draft_id DESC LIMIT 25")->fetchAll();
?>
<details class="fa-card fd-panel" id="delivery" <?= isset($_GET['delivery'])?'open':'' ?>>
<summary>WhatsApp &amp; email · Test only <small class="<?= $running?'green':'amber' ?>">Auto-issue <?= $running?'online':'waiting for scheduler' ?></small></summary>
<p>Only your saved test contacts can receive invoice messages. Family contacts are never used. Each channel is off by default.</p>
<?php if ($owner || !$delivery['owner_id']): ?>
<form method="post">
<?php fa_hidden(); ?>
<input type="hidden" name="process" value="fee_delivery">
<input type="hidden" name="settings_version" value="<?= (int)$delivery['revision'] ?>">
<div class="fa-fields">
<label>My personal WhatsApp<input type="tel" autocomplete="off" name="test_phone" placeholder="+91 …" value="<?= e($delivery['test_phone']?'+'.$delivery['test_phone']:'') ?>"></label>
<label>My test email<input type="email" autocomplete="off" name="test_email" placeholder="you@example.com" value="<?= e($delivery['test_email']) ?>"></label>
</div>
<small>Leave a field blank to disable it. Saving again stops queued messages for previously approved schedules. Only the administrator who sets this up can edit or send tests.</small>
<div class="fa-actions"><label><input type="checkbox" name="personal" required> These are my personal test contacts.</label>
<button name="save_contacts" value="1" class="primary">Save test contacts</button></div>
</form>
<?php if ($owner): ?>
<form method="post" class="fa-actions">
<?php fa_hidden(); ?>
<input type="hidden" name="process" value="fee_delivery">
<input type="hidden" name="settings_version" value="<?= (int)$delivery['revision'] ?>">
<?php foreach ($available as $channel=>$ready): ?>
<button name="sample" value="<?= $channel ?>" <?= $ready?'':'disabled' ?>>Test <?= $channel==='email'?'email':'WhatsApp' ?></button>
<?php endforeach; ?>
<small>Uses saved contacts only. No invoice will be created.</small>
</form>
<?php if ($delivery['test_phone'] && !$available['whatsapp']): ?><p class="amber">Check the secure WACRM URL and shared secret in Admin, and enable PHP cURL.</p><?php endif; ?>
<?php if ($delivery['test_email'] && !$available['email']): ?><p class="amber">PHP mail is unavailable on this server.</p><?php endif; ?>
<?php endif; ?>
<?php else: ?><p>Another administrator manages the test contacts. You can schedule invoices with messaging off.</p><?php endif; ?>
<details><summary>Test message &amp; WhatsApp template</summary>
<p><?= e(fd_message('DEMO-001',820000,fa_day($today,'+7 days'))['text']) ?></p>
<p>In WACRM, submit <b>lg_fee_invoice_test</b> for approval as a utility template in English (US), <b>en_US</b>. Use these three positional fields in the body and wait for Meta approval before testing.</p>
<blockquote>Little Graduates test only. Invoice {{1}} for {{2}} is due on {{3}}. No payment is requested.</blockquote>
<small>1 · Invoice number &nbsp; 2 · Amount &nbsp; 3 · Due date. Email uses the school mail service with the same content.</small>
</details>
<details <?= !$running?'open':'' ?>><summary>Scheduler · <?= $delivery['heartbeat']?'last completed '.e($delivery['heartbeat']).' IST':'no run yet' ?></summary>
<p>Approved invoices are issued on the billing date in India. Missed runs catch up automatically. Pause a schedule before changing the agreement.</p>
<?php if (!$running): ?><p>Check cPanel → Cron Jobs. If missing, add this command every 15 minutes. Scheduling becomes available after the first successful run.</p>
<code>php <?= e(escapeshellarg(dirname(__DIR__,2).'/scripts/fee_invoice_worker.php')) ?></code><?php endif; ?>
</details>
</details>
<?php if ($history): ?>
<details class="fa-card fd-panel"><summary>Recent automatic invoices · <?= count($history) ?> most recent</summary>
<small>Accepted means the service accepted the request. Check delivery in WACRM or your inbox. Check or sending means verify before retrying. Skipped means the invoice or test settings changed.</small>
<?php foreach ($history as $job): ?>
<a class="fa-line" href="?view=account&amp;student_id=<?= (int)$job['student_id'] ?>">
<span><?= e(isset($children[$job['student_id']])?fa_name($children[$job['student_id']]):'Former enrolment') ?> · <?= fa_short($job['bill_on']) ?>
<small><?= e($job['reason']?:'WhatsApp · '.$job['whatsapp'].' / Email · '.$job['email']) ?></small></span>
<b><?= $job['invoice_id']?'LG-'.(int)$job['invoice_id']:'Held' ?></b></a>
<?php endforeach; ?></details>
<?php endif; ?>
