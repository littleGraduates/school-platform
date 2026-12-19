<?php
declare(strict_types=1);
// A presenter should never project a real roster, dashboard, notifications or draft history.
require_once __DIR__.'/../includes/auth.php';
require_once __DIR__.'/../includes/functions.php';
require_once __DIR__.'/../includes/lg_si/access.php';
require_once __DIR__.'/../includes/lg_si/ai.php';
$me=require_login();
si_require(isset(si_rights($me)['message']));
header('Cache-Control: private, no-store');
header('Referrer-Policy: no-referrer');
header("Content-Security-Policy: default-src 'self'; img-src 'self' data:; script-src 'self' 'unsafe-inline'; style-src 'unsafe-inline'; base-uri 'none'; form-action 'none'; frame-ancestors 'none'");
$live=si_config('OPENAI_KEY')!=='' && function_exists('curl_init');
$brand=si_settings()['brand'];
require __DIR__.'/../includes/lg_si/demo.php';
