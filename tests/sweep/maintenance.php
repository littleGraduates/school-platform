<?php
/** Exercise the workflow with the fictional staff from tests/sweep/seed.php. */
declare(strict_types=1);
if (PHP_SAPI !== 'cli') exit(1);
require_once __DIR__.'/../../includes/auth.php';
require_once __DIR__.'/../../includes/functions.php';
require_once __DIR__.'/../../includes/maintenance.php';
require_once __DIR__.'/../../includes/maintenance_queue.php';
require_once __DIR__.'/../../includes/maintenance_media.php';

$cfg = app_config()['db'];
if (!in_array($cfg['host'], ['127.0.0.1','localhost'], true) || !str_ends_with($cfg['name'],'_sweep')) exit(1);
$db = db();
function verify(bool $ok, string $message): void
{
    if (!$ok) throw new RuntimeException($message);
}
function denied(callable $operation): void
{
    try { $operation(); }
    catch (InvalidArgumentException $error) { return; }
    throw new RuntimeException('Unexpectedly allowed a maintenance action');
}
$staff = $db->query("SELECT name,id,role FROM users WHERE name LIKE 'Sweep %'")->fetchAll(PDO::FETCH_UNIQUE);
$admin = $staff['Sweep Admin'];
$reporter = $staff['Sweep Teacher'];
$worker = $staff['Sweep Aya'];
$other = $staff['Sweep Driver'];
$data = ['area'=>'Playground','description'=>'Rust on the swing','category'=>'play','branch_id'=>'1',
    'priority'=>'urgent','request_key'=>bin2hex(random_bytes(16))];
denied(fn()=>md_create($db,$reporter,['description'=>' ']+$data,[]));
$id = md_create($db,$reporter,$data,[]);
verify($id === md_create($db,$reporter,$data,[]),'Duplicate submission');
$get = fn()=>$db->query("SELECT * FROM maintenance_reports WHERE id=$id")->fetch();
verify($get()['due_on']===date('Y-m-d'),'Urgent reports are due today');
verify(!maintenance_can_view($get(),$worker),'Unassigned worker can see media');
verify(md_stats($db,$other,[])['total']===0,'Private reports included in counts');
verify(md_list($db,$other,['view'=>'all','q'=>'Rust'])[0]===0,'Search leaked a report');
$change = function ($actor,$action,$note='',$fields=[]) use ($id,$db,$get) {
    md_update($db,$actor,$fields+['action'=>$action,'id'=>(string)$id,'version'=>(string)$get()['version'],'note'=>$note]);
};
$assign = ['assignee_id'=>(string)$worker['id'],'priority'=>'urgent','summary'=>$data['description'],'due_on'=>date('Y-m-d')];
denied(fn()=>$change($reporter,'assign','',$assign));
$change($admin,'assign','',$assign);
verify(maintenance_can_view($get(),$worker),'Worker access after assignment');
denied(fn()=>$change($other,'note','Not involved'));
denied(fn()=>$change($worker,'start','',['version'=>'1']));
$change($worker,'start');
denied(fn()=>$change($worker,'wait'));
$change($worker,'wait','Part ordered');
$db->exec("UPDATE maintenance_reports SET created_at=NOW()-INTERVAL 14 DAY,due_on=CURDATE()-INTERVAL 1 DAY WHERE id=$id");
verify(md_list($db,$admin,['view'=>'late','age'=>'stale','q'=>'Part ordered'])[0]===1,'Waiting should age');
verify(md_aging($db,$admin,[])[0]['stale']==1,'Aging report should include this repair');
$change($worker,'resolve','Replaced part');
denied(fn()=>$change($worker,'close'));
$change($reporter,'return','Still sharp');
$change($worker,'resolve','Sanded edge');
$change($admin,'close');
verify(md_stats($db,$admin,[])['total']===0,'Closed report still open');
verify(md_list($db,$admin,['view'=>'closed','q'=>md_reference($id)])[3]->fetch()['age_days']==14,'Closed report age');
$change($reporter,'reopen','Rust returned');
verify(md_stats($db,$admin,[])['late']===1,'Reopening reset the deadline');
verify((int)$db->query("SELECT COUNT(*) FROM notifications WHERE event_type='maintenance' AND user_id=".$other['id'])->fetchColumn()===0,'Notification privacy');
verify((int)$db->query("SELECT COUNT(*) FROM notifications WHERE event_type='maintenance' AND user_id=".$worker['id'])->fetchColumn()>0,'Missing assignment alert');

// A WebM seek index references Cluster before the Tracks element.
$box = static fn($id,$body)=>hex2bin($id).chr(128+strlen($body)).$body;
$webm = fn($type)=>$box('18538067',$box('114d9b74',hex2bin('1f43b675')) .
    $box('1654ae6b',$box('ae',$box('83',chr($type)).$box('86','A_OPUS'))) . $box('1f43b675','test data'));
verify(maintenance_audio_webm($webm(2)) && !maintenance_audio_webm($webm(1)), 'WebM track validation');
verify(maintenance_media_path('photo','../issue.jpg')===null,'Path outside maintenance storage');
echo "Maintenance checks passed\n";
