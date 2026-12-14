<?php
declare(strict_types=1);
if (PHP_SAPI!=='cli') exit;
require_once __DIR__.'/../includes/fee_accounts.php';

function fees_expect($actual,$expected,string $name): void {
    if ($actual!==$expected) throw new RuntimeException($name.' failed: '.var_export($actual,true));
}
function fees_reject(callable $fn): void {
    try { $fn(); } catch (DomainException $e) { return; }
    throw new RuntimeException('Expected to reject invalid input');
}
$plans=[['name'=>'Guide','rates'=>FA_GUIDE]];
$input=['start'=>'2026-11-16','pack'=>'school','planId'=>0,'frequency'=>'quarter','care'=>'mid',
        'allowDays'=>1,'joining'=>1,'exception'=>1,'admission'=>'0','reason'=>'Sibling'];
$a=fa_setup($input,$input['start'],$plans);
$first=fa_bill($a,$a['start'],[]);
fees_expect($first['due'],3235000,'Prorated first bill');
fees_expect($first['due']+$first['soon'],6265000,'First quarter plus February');
fees_expect($first['rows']['school-2026-11']['through'],'2027-01-31','Rolling quarter');
fees_expect(fa_schedule($a,'2027-11-30')['renewal-2027-11']['on'],'2027-11-16','Anniversary');
fees_expect(fa_closed('2026-12-12',[]),'Second Saturday','Second Saturday');
fees_expect(fa_closed('2026-12-05',[]),'','First Saturday');
fees_expect(fa_bill($a,'2026-11-23',[])['due'],3235000,'Grace');
fees_expect(fa_bill($a,'2026-11-24',[])['due'],3285000,'One late fee per month');
fees_reject(fn()=>fa_date('2026-02-29'));
fees_reject(fn()=>fa_amount('1.001'));
fees_reject(fn()=>fa_setup(['reason'=>'']+$input,$input['start'],$plans));
fees_reject(fn()=>fa_split(['total'=>'1','split'=>['unknown'=>'1']],$first));
fees_reject(fn()=>fa_split(['total'=>'1','split'=>['kit'=>'2']],$first));
fees_reject(fn()=>fa_split(['total'=>'7000','split'=>['kit'=>'7000']],$first));
$external=fa_setup(['pack'=>'external','care'=>'after']+$input,$input['start'],$plans);
fees_expect(fa_bill($external,$input['start'],[])['due'],350000,'External daycare');
echo "Schedule and validation OK\n";

// Optional transaction test only runs on the isolated developer database.
if (!in_array('--local-db',$argv,true)) exit;
require_once __DIR__.'/../includes/auth.php';
require_once __DIR__.'/../includes/functions.php';
require_once __DIR__.'/../includes/fees.php';
require_once __DIR__.'/../includes/fee_summary.php';
require_once __DIR__.'/../includes/daycare.php';
if (app_config()['db']['host']!=='lg-dev-db') throw new RuntimeException('Local DB only');
$user=['id'=>1,'name'=>'Demo','role'=>'admin'];
db()->beginTransaction();
try {
    fa_query("INSERT INTO students(first_name,grade,teacher_id) VALUES ('Test','Grade 1',1)");
    $sid=(int)db()->lastInsertId();
    $save=static function(string $today,string $op,array $fields=[]) use($sid,$user,$plans) {
        $rev=(int)fa_query('SELECT revision FROM fee_accounts WHERE student_id=?',[$sid])->fetchColumn();
        return fa_post($fields+['student_id'=>$sid,'op'=>$op,'revision'=>$rev,'asof'=>$today,'date'=>$today,'method'=>'upi'],$user,$today,$plans);
    };
    $bill=static function(string $date) use ($sid) {
        $arr=fa_decode(fa_query('SELECT arrangement FROM fee_accounts WHERE student_id=?',[$sid])->fetchColumn());
        return fa_bill($arr,$date,fa_ledger($sid));
    };
    $save($a['start'],'activate',$input+['reviewed'=>1]);
    fees_reject(fn()=>$save($a['start'],'issue',['revision'=>0]));
    $save($a['start'],'pay',['total'=>'32350','split'=>['kit'=>'6500','school-2026-11'=>'19750','renewal-2026-11'=>'5000','care-2026-11'=>'1100']]);
    $save('2026-12-02','book',['day'=>'2026-12-05','kind'=>'halfDay']);
    $save('2026-12-02','book',['day'=>'2026-12-19','kind'=>'fullDay']);
    fees_reject(fn()=>$save('2026-12-02','book',['day'=>'2026-12-19','kind'=>'fullDay']));
    fees_reject(fn()=>$save('2026-12-02','book',['day'=>'2026-12-12','kind'=>'fullDay']));
    fees_expect($bill('2026-12-04')['due'],245000,'December dues');
    $baseline=fa_collections('2026-12-04','2026-12-05');
    fees_expect(isset(array_column(daycare_children('2026-12-05'),null,'id')[$sid]),true,'Daycare shows booked schoolchild');
    $save('2026-12-04','pay',['total'=>'2650','split'=>['care-2026-12'=>'2200','day-2026-12-05'=>'250','day-2026-12-19'=>'200']]);
    $received=fa_collections('2026-12-04','2026-12-05');
    fees_expect($received['payments']-$baseline['payments'],1,'One split receipt counted once');
    fees_expect((float)$received['collected']-(float)$baseline['collected'],2650.0,'Full amount collected');
    fees_expect(fa_positions(db(),'2026-12-04',[$sid])[$sid]['due'],0,'Calendar excludes future charges');
    fees_expect($bill('2026-12-04')['soon'],3050000,'Upcoming after split');
    fees_expect($bill('2026-12-04')['due'],0,'Due after split');
    $save('2026-12-18','pay',['total'=>'200','split'=>['day-2026-12-19'=>'200']]);
    $save('2027-01-01','pay',['total'=>'2200','split'=>['care-2027-01'=>'2200']]);
    foreach (['2027-01-16','2027-02-06'] as $saturday) {
        $save('2027-01-03','book',['day'=>$saturday,'kind'=>'halfDay']);
        $save('2027-01-03','pay',['total'=>'250','split'=>['day-'.$saturday=>'250']]);
    }
    $save('2027-01-28','pay',['total'=>'25900','split'=>['school-2027-02'=>'23700','care-2027-02'=>'2200']]);
    $event=(int)fa_query("SELECT MAX(id) FROM fee_account_events WHERE student_id=?",[$sid])->fetchColumn();
    $receipt=fn()=>fa_query('SELECT snapshot FROM fee_account_events WHERE id=?',[$event])->fetchColumn();
    $frozen=$receipt();
    $change=['on'=>'2027-02-15','care'=>'early','reason'=>'Pickup time'];
    fa_query('SAVEPOINT refund_test');
    $save('2027-02-10','change',$change+['refund'=>1,'refundAmount'=>60000]);
    fees_expect($bill('2027-03-01')['due'],100000,'Refund instead of credit');
    fees_expect($bill('2027-03-01')['paid'],6320000,'Refund reduces net paid');
    fa_query('ROLLBACK TO SAVEPOINT refund_test');
    $save('2027-02-10','change',$change);
    fees_expect($bill('2027-02-10')['rows']['care-2027-02']['amount'],160000,'February split');
    $save('2027-02-27','arrive',['day'=>'2027-02-27','kind'=>'fullDay']);
    fees_expect($bill('2027-03-01')['due'],80000,'Walk-in plus March less credit');
    fees_expect(fa_positions(db(),'2027-03-01',[$sid])[$sid]['due'],80000,'Scheduled and issued dues agree');
    $save('2027-03-01','issue');
    $save('2027-03-01','issue');
    fees_expect($bill('2027-03-01')['paid'],6380000,'Credit transfer net zero');
    fees_expect($bill('2027-03-01')['due'],80000,'No duplicate issuance');
    fees_expect($receipt(),$frozen,'Receipt unchanged');
    fa_query("INSERT INTO fee_invoices(student_id,title,amount,issue_date,due_date,created_by_user_id)
        VALUES(?,'Other invoice',125,'2027-02-01','2027-02-20',1)",[$sid]);
    $pos=fa_positions(db(),'2027-03-01',[$sid])[$sid];
    fees_expect($pos['due'],92500,'No double counting separate and plan dues');
    fees_expect($pos['overdue'],12500,'Grace excludes current charges from overdue total');
    $cofee=['method'=>'cofee','total'=>'50','split'=>['care-2027-03'=>'50'],'reference'=>'demo-123'];
    $save('2027-03-01','pay',$cofee);
    fees_reject(fn()=>$save('2027-03-01','pay',$cofee));
    fees_expect(fa_positions(db(),'2027-03-01',[$sid])[$sid]['due'],87500,'CoFee applied only once');
    echo "Ledger, receipts, credits, refunds and attendance OK\n";
    // Second fixture exercises the front desk and the admin-only exception paths.
    fa_query("INSERT INTO students(first_name,grade,teacher_id) VALUES ('Desk','Grade 1',1)");
    $deskId=(int)db()->lastInsertId();
    $deskDate='2027-01-01';
    $deskSave=static function(string $op,array $data=[],string $role='admin') use ($deskId,$deskDate,$plans,$user) {
        $revision=(int)fa_query('SELECT revision FROM fee_accounts WHERE student_id=?',[$deskId])->fetchColumn();
        return fa_post($data+['student_id'=>$deskId,'asof'=>$deskDate,'revision'=>$revision,'op'=>$op,
            'date'=>$deskDate,'method'=>'upi','reason'=>'Parent requested review'],['role'=>$role]+$user,$deskDate,$plans);
    };
    $deskBill=static function() use ($deskId,$deskDate) {
        return fa_bill(fa_decode(fa_query('SELECT arrangement FROM fee_accounts WHERE student_id=?',[$deskId])->fetchColumn()),$deskDate,fa_ledger($deskId));
    };
    $deskSave('activate',['planId'=>0,'pack'=>'school','start'=>$deskDate,'care'=>'mid','frequency'=>'monthly','reviewed'=>1]);
    fa_query("INSERT INTO attendance(student_id,attendance_date,status,marked_by_user_id) VALUES(?,?,'absent',1)",[$deskId,$deskDate]);
    fees_expect($deskBill()['due'],1040000,'Absence never changes the bill');
    $cut=['action'=>'reduce','charge'=>'care-2027-01','amount'=>'1000'];
    fees_reject(fn()=>$deskSave('adjust',$cut,'teacher'));
    fees_reject(fn()=>$deskSave('adjust',['reason'=>'']+$cut));
    fees_reject(fn()=>$deskSave('adjust',['amount'=>'2200.01']+$cut));
    $deskSave('adjust',$cut);
    fees_expect($deskBill()['due'],940000,'One-off reduction applied');
    $deskSave('pay',['total'=>'8400.05','allocation'=>'oldest'],'teacher');
    fees_expect($deskBill()['rows']['school-2027-01']['left'],0,'Automatic allocation pays oldest first');
    fees_expect($deskBill()['due'],99995,'Automatic partial with paise');
    $deskSave('pay',['total'=>'999.95','allocation'=>'oldest']);
    $previous=fa_query("SELECT snapshot FROM fee_account_events WHERE student_id=? AND event_type='payment' ORDER BY id DESC LIMIT 1",[$deskId])->fetchColumn();
    $deskSave('adjust',['action'=>'credit','amount'=>'200']+$cut);
    fees_expect(fa_balance_credit($deskBill()),20000,'Credit on a paid charge');
    fees_expect($deskBill()['rows']['school-2027-02']['left'],800000,'Carried credit reserved once');
    $deskSave('adjust',['action'=>'pause','charge'=>'care-2027-02']);
    fees_expect($deskBill()['rows']['care-2027-02']['amount'],0,'Pause chosen billing cycle');
    fees_expect($deskBill()['rows']['care-2027-03']['amount'],220000,'Resume after pause');
    $deskSave('adjust',['action'=>'extra','label'=>'Materials','amount'=>'450']);
    fees_expect($deskBill()['due'],45000,'Extra charge');
    $extra=array_key_first(array_filter($deskBill()['rows'],fn($row)=>$row['label']==='Materials'));
    $deskSave('adjust',['action'=>'waive','charge'=>$extra]);
    fees_expect($deskBill()['due'],0,'Waived extra');
    fees_reject(fn()=>$deskSave('adjust',['action'=>'refund','amount'=>'100']+$cut));
    $deskSave('adjust',['action'=>'refund','amount'=>'100','confirmed'=>1]+$cut);
    fees_expect($deskBill()['paid'],930000,'Exceptional refund net');
    fees_expect(fa_balance_credit($deskBill()),20000,'Refund leaves earlier credit unchanged');
    fees_expect(fa_query("SELECT snapshot FROM fee_account_events WHERE student_id=? AND event_type='payment' ORDER BY id DESC LIMIT 1",[$deskId])->fetchColumn(),$previous,'Old receipt frozen after reduction');
    fees_expect(fa_positions(db(),$deskDate,[$deskId])[$deskId]['credit'],20000,'Credit matches summary');
    fees_reject(fn()=>fa_split(['allocation'=>'oldest','total'=>'9999999'],$deskBill()));
    echo "Automatic allocation, absence policy and six adjustment paths OK\n";
} finally { db()->rollBack(); }
