<?php
declare(strict_types=1);
// Run only in the local school development container. All tables here are
// connection-local, and neither transport can reach the network.
if (PHP_SAPI!=='cli') exit;
chdir(dirname(__DIR__,2));
if ((require 'includes/config.php')['db']['host']!=='lg-dev-db') throw new RuntimeException('Local dev database only');
date_default_timezone_set('Asia/Kolkata');
require_once 'includes/fee_automation.php';
require_once 'includes/db.php';

require_once 'tests/fee_batches_test.php';
set_error_handler(static function($no,$message,$file,$line){throw new ErrorException($message,0,$no,$file,$line);});

$pdo=db();
$pdo->exec("CREATE TEMPORARY TABLE app_settings(setting_key varchar(60),setting_value text)");
$pdo->exec("INSERT INTO app_settings VALUES ('wacrm_url','https://example.invalid'),('wacrm_sso_secret','test')");
foreach(['students','student_parents','fee_accounts','fee_account_items','fee_account_events','fee_invoices','fee_invoice_adjustments','fee_payments','fee_cofee_runs','fee_plan_versions','fee_plan_defaults','users'] as $table) $pdo->exec("CREATE TEMPORARY TABLE $table AS SELECT * FROM $table WHERE 1=0");
$sql=file_get_contents('sql/migrate_087_fee_invoice_drafts.sql');
$sql=preg_replace('/,\s*FOREIGN KEY.*?\) ENGINE/s',') ENGINE',$sql);
$pdo->exec(str_replace('CREATE TABLE','CREATE TEMPORARY TABLE',$sql));
$sql=file_get_contents('sql/migrate_088_fee_invoice_jobs.sql');
$sql=preg_replace('/,\s*FOREIGN KEY.*?\) ENGINE/s',') ENGINE',$sql);
$pdo->exec(str_replace('CREATE TABLE','CREATE TEMPORARY TABLE',$sql));

foreach (["fee_invoices","fee_account_events"] as $table) $pdo->exec("ALTER TABLE $table MODIFY id int unsigned auto_increment PRIMARY KEY");
$pdo->exec("SET SESSION sql_mode=''");
$pdo->exec("INSERT INTO students(id,first_name,last_name,grade,is_active,enrollment_status) VALUES (1,'Demo','Quarterly','One',1,'enrolled'),(2,'Demo','Monthly','Two',1,'enrolled'),(3,'Demo','Unassigned','Three',1,'enrolled')");
$children=array_column(fa_query('SELECT * FROM students')->fetchAll(),null,'id');
fa_query("INSERT INTO fee_plan_versions (id,plan_id,state,effective,definition) VALUES(4,1,'published','2026-06-01',?)",[$version['definition']]);
foreach ([1=>$quarter,2=>$monthly] as $id=>$a) fa_query('INSERT INTO fee_accounts(student_id,active,arrangement) VALUES(?,1,?)',[$id,fa_json($a)]);
$user=['role'=>'admin','id'=>1];
$opts['template']='4-quarter';
$_SESSION['invoice_review']='secret';
function applyBatch($o,$selected,$action,$fail=false){
    global $today,$user;
    db()->beginTransaction();
    try{
      $n=fb_apply($o+['reviewed'=>1,'selection'=>json_encode($selected),'batch_action'=>$action],$user,$today,'secret');
      if($fail)throw new Exception('Unexpected write');
      db()->commit();
      echo "$action $n OK\n";
    }catch(DomainException $e){
      db()->rollBack();if(!$fail) throw $e;
      echo "Blocked $action OK\n";
    }
}
$pv=fb_preview($opts,$today,$children,'secret');
$selected=array_map('array_keys',$pv['lines']);
fb_assert(array_map('count',$selected)===[1=>2,2=>4,3=>2],'Expected child groups');
$pdo->exec("INSERT INTO users(id,role,active) VALUES(1,'admin',1)");
$contacts=['personal'=>1,'test_phone'=>'+1 202 555 0100','test_email'=>'test@example.test'];
fd_save($contacts+['settings_version'=>0],$user);
foreach ([['role'=>'admin','id'=>2],['role'=>'teacher','id'=>1]] as $other) {
    try {
        fd_save($contacts+['settings_version'=>1],$other);
        throw new RuntimeException('Another user changed the settings');
    } catch (DomainException $e) {}
}
$sent=[];
$fake=function($channel,$revision,$message) use (&$sent) {
    $sent[]=[$channel,$revision,$message['vars']];
    if ($channel==='whatsapp') throw new RuntimeException('Simulated timeout');
    return true;
};
$plan=[1=>$selected[1],2=>[$selected[2][0],$selected[2][1],$selected[2][2]]];
$test=['notify_whatsapp'=>1,'notify_email'=>1,'settings_version'=>1];
applyBatch($test+$opts,$plan,'schedule',true); // No heartbeat
fj_run($today,$fake);
applyBatch($test+$opts,$selected,'schedule',true); // Unconfirmed plan rolls back the batch
applyBatch(['settings_version'=>0]+$test+$opts,$plan,'schedule',true);
applyBatch($test+$opts,$plan,'schedule');
applyBatch($opts,[2=>[$selected[2][3]]],'generate');
$saved=fb_options(['mode'=>'saved'],$today);
$pv=fb_preview($saved,$today,$children,'secret');
$second=[2=>[array_keys($pv['lines'][2])[1]]];
applyBatch($saved,$second,'pause');
applyBatch($saved,$second,'schedule',true); // Stale selection
fj_run('2027-01-04',$fake);
fb_assert(!fa_ledger() && !$sent,'No early charges');
fj_run('2027-01-05',$fake);
fj_run('2027-01-05',$fake);
fb_assert(count($sent)===4 && count(fa_ledger())===2,'No duplicate invoices or attempts');
fb_assert($sent[0][2]['amount']==='₹23,700' && $sent[2][2]['amount']==='₹8,200','Agreed amounts');
fb_assert((int)fa_query("SELECT COUNT(*) FROM fee_invoice_jobs WHERE state='issued' AND whatsapp='check' AND email='accepted'")->fetchColumn()===2,'Independent channels');
fj_run('2027-02-05',$fake);
fb_assert(count(fa_ledger(2))===1,'Paused invoice');
$today='2027-02-06';
$saved=fb_options(['mode'=>'saved'],$today);
$pv=fb_preview($saved,$today,$children,'secret');
applyBatch($saved,[2=>[array_key_first($pv['lines'][2])]],'schedule');
fj_run($today,$fake);
fb_assert(count(fa_ledger(2))===2 && count($sent)===4,'Catch up approved draft without tests');
fd_save(['settings_version'=>1,'test_email'=>'new@example.test']+$contacts,$user);
$quarter['adjustments']=['school-2027-04'=>['discount'=>10000]];
fa_query('UPDATE fee_accounts SET arrangement=? WHERE student_id=1',[fa_json($quarter)]);
fj_run('2027-05-10',$fake);
fb_assert(count(fa_ledger(1))===1 && count(fa_ledger(2))===3,'Change held, manual draft untouched');
fb_assert(count($sent)===4 && fa_query("SELECT state FROM fee_invoice_jobs j JOIN fee_invoice_drafts d ON d.id=j.draft_id WHERE d.student_id=1 AND d.bill_on='2027-04-05'")->fetchColumn()==='held','Old approval cannot redirect messages');
fb_assert((int)fa_query('SELECT COUNT(*) FROM fee_payments')->fetchColumn()===0,'No collection');
echo "Isolated automatic invoicing and test outbox OK\n";
