<?php
declare(strict_types=1);

// CLI only, executed from the private checkout. No fee data goes into deploy-status.json.
if (PHP_SAPI!=='cli' || $argc!==3) exit(1);
$site=realpath($argv[1]);
$dir=realpath($argv[2]);
if (!$site || !$dir || str_starts_with($dir.'/', $site.'/') || (fileperms($dir)&0077)) exit(1);
umask(0077);
// Take only the settings from the live site. Loading its code as well as this
// checkout's declares the same functions twice, which stops the deployment.
$config=(require $site.'/includes/config.php')['db'];
function db(): PDO {
    global $config;
    static $pdo=null;
    return $pdo ??= new PDO("mysql:host={$config['host']};dbname={$config['name']};charset={$config['charset']}",$config['user'],$config['password'],[
        PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_DEFAULT_FETCH_MODE=>PDO::FETCH_ASSOC,
        PDO::ATTR_EMULATE_PREPARES=>false,
        PDO::MYSQL_ATTR_INIT_COMMAND=>"SET time_zone = '".date('P')."'",
    ]);
}
$source=dirname(__DIR__,2);
require_once $source.'/includes/functions.php';
require_once $source.'/includes/fees.php';
require_once $source.'/includes/fee_accounts.php';

function fee_release_snapshot(PDO $db, $stream=null): array {
    $tables=['fee_invoices','fee_payments','fee_accounts','fee_account_items','fee_account_events',
        'fee_account_entries','fee_care_closures'];
    if ($stream) $tables[]='fee_plans';
    $stats=[];
    $write=static function(string $sql) use ($stream): void {
        if (fwrite($stream,$sql)!==strlen($sql)) throw new RuntimeException('Backup write failed');
    };
    if ($stream) $write("SET NAMES utf8mb4;\nSET FOREIGN_KEY_CHECKS=0;\n");
    foreach ($tables as $table) {
        if ($stream) $write($db->query("SHOW CREATE TABLE $table")->fetchColumn(1).";\n");
        $hash=hash_init('sha256');
        $count=0;
        $order=$table==='fee_account_items'?'student_id,item_key':'1';
        foreach ($db->query("SELECT * FROM $table ORDER BY $order") as $row) {
            hash_update($hash,serialize($row));
            $count++;
            if ($stream) {
                $values=array_map(static fn($value)=>$value===null?'NULL':"X'".bin2hex((string)$value)."'",$row);
                $write("INSERT INTO $table VALUES (".implode(',',$values).");\n");
            }
        }
        $stats[$table]=[$count,hash_final($hash)];
    }
    if ($stream) $write("SET FOREIGN_KEY_CHECKS=1;\n");
    foreach (['fee_invoices','fee_payments'] as $table) {
        $stats[$table][]= $db->query("SELECT COALESCE(SUM(amount),0) FROM $table")->fetchColumn();
    }
    return $stats;
}

$db=db();
$exists=static fn(string $table)=>(bool)fa_query('SELECT 1 FROM information_schema.tables WHERE table_schema=DATABASE() AND table_name=?',[$table])->fetchColumn();
if (!$exists('fee_plans') || ($exists('fee_plan_versions') && fa_query('SELECT 1 FROM fee_plan_versions LIMIT 1')->fetchColumn())) {
    // New installations use the regular migrator. Never re-seed a managed catalogue.
    echo "Fee plans ready\n";
    exit;
}
$db->exec('SET SESSION TRANSACTION ISOLATION LEVEL REPEATABLE READ');
$db->beginTransaction();
$stream=fopen($dir.'/before-fee-plans.sql','xb');
if (!$stream) throw new RuntimeException('Could not open fee backup');
$baseline=fee_release_snapshot($db,$stream);
if (!fflush($stream) || !fclose($stream)) throw new RuntimeException('Could not complete fee backup');
$db->commit();
unset($baseline['fee_plans']);
$db->exec(file_get_contents($source.'/sql/migrate_084_fee_plan_versions.sql'));
$db->beginTransaction();
try {
    $before=fee_release_snapshot($db);
    // Null identifies a system migration. No administrator action is fabricated.
    fp_import(null);
    $today=date('Y-m-d');
    $live=fp_available(fp_history(),$today);
    $defaults=fp_defaults($live,$today);
    foreach (['Montessori school'=>'school','External daycare'=>'external'] as $programme=>$pack) {
        $v=$live[$defaults[$programme]??0]??null;
        fa_check($v && fa_decode($v['definition'])===fp_seed(fa_plans()[-1],$pack),'Default plan verification failed.');
    }
    fa_check(count($live)===2*count(fa_plans()),'Incomplete fee plan import.');
    fa_check($before===fee_release_snapshot($db),'Existing fee records changed during import.');
    $db->commit();
    echo ($baseline===$before?'Backup matches import baseline':'Concurrent changes before import')."\n";
    echo "Fee plans ready\n";
} catch (Throwable $e) {
    if ($db->inTransaction()) $db->rollBack();
    throw $e;
}
