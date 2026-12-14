<?php
declare(strict_types=1);
if (PHP_SAPI!=='cli') exit;
require_once __DIR__.'/../includes/auth.php';
require_once __DIR__.'/../includes/functions.php';
require_once __DIR__.'/../includes/fees.php';
require_once __DIR__.'/../includes/fee_accounts.php';
$admin=(int)($argv[1]??0);
fa_check((bool)fa_query("SELECT 1 FROM users WHERE id=? AND role='admin'",[$admin])->fetchColumn(),'Supply an administrator ID.');
db()->beginTransaction();
try {
    fp_import($admin);
    db()->commit();
    echo "Imported legacy rate cards. No child records changed.\n";
} catch (Throwable $e) {
    db()->rollBack();
    throw $e;
}
