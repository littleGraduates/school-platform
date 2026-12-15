<?php
declare(strict_types=1);
if (PHP_SAPI!=='cli') exit;
require_once __DIR__.'/../includes/functions.php';
require_once __DIR__.'/../includes/fee_batches.php';
function fd_expect(bool $ok): void {
    if (!$ok) throw new RuntimeException('Unexpected delivery behaviour');
}
fd_expect(fd_phone('98765 43210')==='919876543210');
fd_expect(fd_phone('+91 (98765) 43210')==='919876543210');
fd_expect(fd_email('me@example.test')==='me@example.test');
foreach (['fd_email'=>["me@example.test\r\nBcc:extra@example.test",'a@a.co,b@b.co','bad'],
          'fd_phone'=>['+' ,'12345','+91 9876543210, 9876543211','abc']] as $fn=>$bad) {
    foreach ($bad as $value) {
        try { $fn($value); throw new RuntimeException('Invalid contact accepted'); } catch (DomainException $e) {}
    }
}
foreach (['email','whatsapp','sms'] as $channel) fd_expect(!fd_ready($channel,[]));
fd_expect(!fd_running(['heartbeat'=>null]) && !fd_running(['heartbeat'=>'2020-01-01 10:00:00']));
$msg=fd_message('DEMO-001',2370000,'2027-01-12');
fd_expect(wacrm_template_params('lg_fee_invoice_test',$msg['vars'])===['DEMO-001','₹23,700','12 Jan 2027']);
fd_expect(str_contains($msg['text'],'No payment is requested.'));
echo "Fee test destinations and template OK\n";
