<?php
declare(strict_types=1);
if (PHP_SAPI!=='cli') { http_response_code(404); exit; }
require_once __DIR__.'/../includes/db.php';
require_once __DIR__.'/../includes/functions.php';
require_once __DIR__.'/../includes/fees.php';
require_once __DIR__.'/../includes/fee_automation.php';
date_default_timezone_set('Asia/Kolkata');
db();
if (($argv[1]??'')==='--check') {
    fd_settings();
    fa_query('SELECT draft_id FROM fee_invoice_jobs LIMIT 0');
    exit;
}
if ($argc!==1) exit(1);
fj_run(date('Y-m-d'),'fd_send');
