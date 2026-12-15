<?php
declare(strict_types=1);
if (PHP_SAPI!=='cli') {http_response_code(404);exit;}
require_once __DIR__.'/../includes/db.php';
require_once __DIR__.'/../includes/lg_si/access.php';
$days=si_settings()['retention_days'];
do {
    $n=si_query('DELETE FROM lg_si_media WHERE created_at<=NOW()-INTERVAL ? DAY LIMIT 50',[$days])->rowCount();
    if ($n) si_log(0,'admin','expired media',null,(string)$n);
} while ($n===50);
