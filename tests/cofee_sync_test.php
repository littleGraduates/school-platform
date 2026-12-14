<?php
declare(strict_types=1);
require_once __DIR__.'/../includes/cofee_roster.php';
if (PHP_SAPI!=='cli') exit;
function cf_test(bool $ok,string $why): void {
    if (!$ok) throw new RuntimeException($why);
    echo "PASS $why\n";
}
function cf_reject(callable $fn,string $why): void {
    try { $fn(); } catch (DomainException $e) { cf_test(true,$why); return; }
    throw new RuntimeException($why);
}
function cf_csv(string $path,array $headers,array $rows): void {
    $f=fopen($path,'w');
    foreach (array_merge([$headers],$rows) as $r) fputcsv($f,$r,',','"','');
    fclose($f);
}
$db=new PDO('sqlite::memory:',null,null,[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION,PDO::ATTR_DEFAULT_FETCH_MODE=>PDO::FETCH_ASSOC]);
$db->exec("CREATE TABLE students(id,first_name,last_name,admission_number,is_active,enrollment_status);
INSERT INTO students VALUES (1,'Asha','Shah','001',1,'enrolled'),(2,'Ravi','Shah','002',1,'enrolled'),
(3,'Reena','Test','003',0,'withdrawn'),(4,'Alex','Smith','004',1,'enrolled'),(5,'Alex','Smith','005',1,'enrolled');
CREATE TABLE student_parents(id,student_id,phone);
INSERT INTO student_parents VALUES (1,1,'+91 9000000001'),(2,2,'9000000001'),(3,4,'9000000004'),(4,5,'9000000004');
CREATE TABLE fee_invoices(id,student_id);
INSERT INTO fee_invoices VALUES (10,1),(11,1);
CREATE TABLE fee_payments(invoice_id,method,reference_no,amount,paid_on);
INSERT INTO fee_payments VALUES (10,'cofee','T1','900.00','2025-04-03'),(11,'cofee','T1','100.50','2025-04-03');
CREATE TABLE fee_cofee_runs(id INTEGER PRIMARY KEY,branch_key,fy_start,as_of,digest,actor_id,summary,snapshot,created_at DEFAULT CURRENT_TIMESTAMP,UNIQUE(branch_key,fy_start,as_of,digest));");
$dir=sys_get_temp_dir().'/cf-'.bin2hex(random_bytes(8));
mkdir($dir,0700);
try {
    $sample=['id'=>'A','name'=>'Asha Shah','mobile'=>'+91 9000000001','admission_number'=>'001',
        'branch_id'=>'school','groups'=>[['name'=>'Termly'],['name'=>'Joining']]];
    $page=static fn($rows)=>['ok'=>true,'data'=>['data'=>$rows,'total'=>2]];
    $live=cf_live_members('school',fn($n)=>$page([$n?array_replace($sample,['id'=>'B','groups'=>[]]):$sample]));
    cf_test(count($live)===2 && $live[0]['group']==='Termly|Joining' && $live[0]['phone']==='9000000001','Read all member pages and groups');
    [$school]=cf_local($db);
    $current=cf_collect(['members'=>$live],$school,[],'2025-04-01','2025-04-05');
    cf_test($current['stats']['matched']===0 && $current['stats']['review']===1,'Distinct CoFee IDs with identical details require review');
    cf_reject(fn()=>cf_live_members('school',fn($n)=>$page([$sample])),'Reject repeated CoFee page');
    cf_reject(fn()=>cf_live_members('other',fn($n)=>$page([$sample])),'Reject membership from another branch');
    cf_reject(fn()=>cf_live_members('school',fn($n)=>$page($n?[]:[$sample])),'Reject truncated roster');
    cf_reject(fn()=>cf_live_members('school',fn($n)=>['ok'=>false,'status'=>401]),'Expired integration cannot be mistaken for an empty roster');
    $paths=[];
    foreach (CF_FILES as $k=>$_) $paths[$k]=$dir.'/'.$k.'.csv';
    $mh=['Name','Primary Number','Group','Admission Number','Total Due','Total Collected'];
    $members=[
        ['Asha Shah - Parent','9000000001',"Joining, Aftercare",'001','500','2000'],
        ['Ravi Shah','919000000001','Termly','','0','0'],
        ['Unknown','9000000001','Termly','','0','0'],
        ['Reena Test','','','003','',''],
        ['Alex Smith','9000000004','Aftercare','','0','0'],
    ];
    $h=['Name','Phone Number','Admission Number','Group Name','Currency','Total Amount','Amount Paid','Status','Invoice ID',
        'Transaction ID','Remaining Amount','Branch Name','Paid On','Due On','Payment Link Generated Date','Settled On','Amount Paid Till Date','Type'];
    $a=['Asha Shah - Parent','9000000001','001','Joining','INR','2,000','1,000.50','Partially Paid','I1','T1','500','School',
        '03/04/2025','01 Apr 2025','1 Apr 2025','04-04-2025','1500','Group'];
    $b=array_replace($a,[6=>'499.50',9=>'T2',12=>'2025-04-04']);
    $c=array_replace($a,[6=>'100',7=>'Paid',8=>'I0',9=>'T3',10=>'0',13=>'2025-03-31',14=>'2025-03-31',15=>'']);
    $d=array_replace($a,[0=>'Extra',1=>'9000000099',2=>'',3=>'',5=>'50',6=>'50',7=>'Paid',8=>'',9=>'T4',10=>'0',13=>'',14=>'',15=>'',16=>'50',17=>'Quick Collect']);
    $e=array_replace($a,[3=>'Aftercare',5=>'25',6=>'',7=>'Pending',8=>'I2',9=>'',10=>'25',12=>'',15=>'',16=>'']);
    cf_csv($paths['members'],$mh,$members);
    cf_csv($paths['paid'],$h,[$a,$b,$c,$d]);
    cf_csv($paths['generated'],$h,[$a,$b,$e]);
    cf_csv($paths['due'],$h,[$a,$b,$e]);
    cf_csv($paths['settled'],$h,[$a,$b]);
    $run=static fn(bool $apply=false)=>cf_sync($db,$paths,'School','2025-04-05',$apply);
    $count=static fn()=>(int)$db->query('SELECT COUNT(*) FROM fee_cofee_runs')->fetchColumn();
    $preview=$run();
    cf_test($count()===0,'Dry run saves nothing');
    cf_test(cf_start('2026-03-31')==='2025-04-01' && cf_start('2026-04-01')==='2026-04-01','April rollover');
    cf_test(cf_amount('₹36,54,098.15')===365409815 && cf_date('45748')==='2025-04-01','Paise and Excel dates');
    cf_reject(fn()=>cf_date('31/04/2025'),'Invalid date');
    cf_reject(fn()=>cf_amount('1,2.99'),'Malformed rupees');
    $s=$preview['stats'];
    cf_test($s['rows']===5 && $s['received']===165000 && $s['due']===52500,'Four reports, split payment, Quick Collect, prior-year invoice, one balance per invoice');
    cf_test($s['local_confirmed']===1 && $s['unrecorded']===3,'Split local receipt matched once');
    cf_test($s['review']===4 && $s['matched']===2 && $s['school_only']===2,'Shared parent number, extra, inactive, absent, and ambiguous children');
    $asha=array_values(array_filter($preview['people'],fn($p)=>$p['student']===1))[0];
    cf_test(count($asha['groups'])===2 && $asha['received']===160000 && $asha['due']===52500,'Multiple groups for one child');
    cf_test(!str_contains(cf_json($preview),'9000000001'),'No raw phone number stored');
    $bad=cf_sync($db,$paths,'School','2025-04-05',true,null,['received'=>123]);
    cf_test(count($bad['blocks'])===1 && !$count(),'Block failed dashboard check');
    cf_test($s['by_link']===150000 && $s['missing_views']===0,'Link date and paid date measured independently');
    cf_csv($paths['settled'],$h,[]);
    cf_test((bool)$run(true)['blocks'] && !$count(),'Incomplete date coverage stops the first import');
    cf_csv($paths['settled'],$h,[$a,$b]);
    $saved=$run(true);
    cf_test($saved['action']==='Saved' && $count()===1,'Saved one comparison');
    cf_csv($paths['paid'],$h,[$b,$c,$a,$d]);
    cf_test($run(true)['action']==='Already synced' && $count()===1,'Reordered daily retry is idempotent');
    cf_csv($paths['paid'],$h,[$a,$b,$d]);
    cf_test((bool)$run(true)['blocks'] && $count()===1,'Missing transaction stops replacement');
    cf_csv($paths['paid'],$h,[$a,$a,$b,$d,$c]);
    $duplicate=$run()['stats'];
    cf_test($duplicate['received']===165000 && $duplicate['flagged_rows']===1,'Duplicate payment reported and counted once');
    cf_csv($paths['paid'],$h,[$a,$b,$c,$d,array_replace($c,[6=>'101'])]);
    $conflict=$run()['stats'];
    cf_test($conflict['received']===155000 && $conflict['flagged_rows']===2,'Conflicting transaction ID excluded');
    cf_csv($paths['paid'],$h,[$a,$b,$c,array_replace($d,[7=>'Refunded'])]);
    $refund=$run()['stats'];
    cf_test($refund['received']===160000 && $refund['flagged_rows']===1,'Refunds routed for review');
    cf_csv($paths['paid'],$h,[array_replace($a,[11=>'Different'])]);
    cf_reject(fn()=>$run(true),'Wrong branch');
    cf_csv($paths['paid'],$h,[array_replace($a,[12=>'2025-03-31'])]);
    cf_reject(fn()=>$run(true),'Prior financial year rejected on wrong filter');
    cf_csv($paths['paid'],$h,[array_replace($a,[4=>'USD'])]);
    cf_reject(fn()=>$run(true),'Unexpected currency rejected');
    cf_csv($paths['paid'],['Name'],[['Incomplete']]);
    cf_reject(fn()=>$run(true),'Missing headers');
    cf_test($count()===1 && !$db->inTransaction(),'Failures preserve last comparison');
    cf_csv($paths['paid'],$h,[$a,$b,$c,$d]);
    if (class_exists('ZipArchive')) {
        xlsx_write($dir.'/members.xlsx',$mh,$members);
        $excel=cf_sync($db,['members'=>$dir.'/members.xlsx']+$paths,'School','2025-04-05',true);
        cf_test($excel['action']==='Already synced','CSV/XLSX parity');
    }
    $db->exec("UPDATE fee_payments SET amount='999.50' WHERE invoice_id=11");
    cf_test($run(true)['stats']['flagged_rows']===1 && $count()===2,'Changed local receipt flagged with old snapshot preserved');
    cf_test($db->query('SELECT COUNT(*) FROM students')->fetchColumn()===5 && $db->query('SELECT COUNT(*) FROM fee_invoices')->fetchColumn()===2 && $db->query('SELECT COUNT(*) FROM fee_payments')->fetchColumn()===2,'No student or ledger inserts');
} finally {
    foreach (glob($dir.'/*') as $path) unlink($path);
    rmdir($dir);
}
