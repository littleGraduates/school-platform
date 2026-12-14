<?php
declare(strict_types=1);
if (PHP_SAPI!=='cli') exit;
require_once __DIR__.'/../includes/auth.php';
require_once __DIR__.'/../includes/functions.php';
require_once __DIR__.'/../includes/fees.php';
require_once __DIR__.'/../includes/fee_accounts.php';
require_once __DIR__.'/../includes/fee_summary.php';
require_once __DIR__.'/../includes/fee_views/helpers.php';

function fp_assert($condition,string $message): void {
    if (!$condition) throw new RuntimeException($message);
}
function fp_reject(callable $fn): void {
    try { $fn(); } catch (DomainException $ex) { return; }
    throw new RuntimeException('Expected validation error');
}
$today='2026-11-16';
$admin=['id'=>1,'name'=>'Demo','role'=>'admin'];
$staff=['id'=>1,'role'=>'staff'];
$input=['name'=>'School A','programme'=>'Montessori A','pack'=>'school','effective'=>$today,
    'dueDay'=>1,'grace'=>7,'lead'=>1,'late'=>500,'items'=>[
        ['id'=>'q','label'=>'School','type'=>'tuition','cycle'=>'quarter','base'=>7900,'derived'=>1,'amount'=>22800,'prorate'=>1],
        ['id'=>'m','label'=>'School','type'=>'tuition','cycle'=>'monthly','amount'=>8200,'prorate'=>1],
        ['id'=>'kit','label'=>'Materials','type'=>'kit','cycle'=>'once','amount'=>6500],
        ['id'=>'renewal','label'=>'Renewal','type'=>'renewal','cycle'=>'annual','amount'=>5000],
        ['id'=>'snack','label'=>'Snack','type'=>'service','cycle'=>'use','amount'=>25,'optional'=>1],
        ['id'=>'mid','label'=>'Afternoon','type'=>'daycare','cycle'=>'monthly','amount'=>2200,'binding'=>'mid'],
        ['id'=>'fullDay','label'=>'Full day','type'=>'daycare','cycle'=>'use','amount'=>400,'binding'=>'fullDay'],
    ],'op'=>'published','default'=>1,'plan'=>0,'confirm'=>1];
$other=$input;
$other['name']='School B';
unset($other['items'][0]['derived'],$other['default']);
$d=fp_definition($input);
fp_assert($d['items'][0]['amount']===23700 && $d['items'][1]['amount']===8200,'Derived and independent rates');
fp_assert(fp_definition($other)['items'][0]['amount']===22800,'Fixed quarterly rate');
$bad=$input;
$bad['items'][0]['base']=-1;
fp_reject(fn()=>fp_definition($bad));
fp_reject(fn()=>fp_save($input,$staff,$today));
$v=['plan_id'=>1,'id'=>1,'definition'=>fa_json($d)];
$selection=['start'=>$today,'frequency'=>'quarter','care'=>'mid','allowDays'=>1,'joining'=>1,'selected'=>['snack']];
$a=fp_agreement($v,$selection,$today);
$rows=fa_schedule($a,'2027-11-30');
fp_assert($rows['school-2026-11']['amount']===1975000 && $rows['school-2027-02']['amount']===2370000,'Quarterly proration');
fp_assert($rows['care-2026-11']['amount']===110000,'Weekday proration');
fp_assert($rows['item-renewal-2027-11']['on']==='2027-11-16','Renewal anniversary');
fp_assert(count(array_filter(array_keys($rows),fn($key)=>str_contains($key,'kit')))===1,'Kit only once');
fp_assert(!isset($rows['item-snack-2026-11']),'No automatic per-use fee');
ob_start();
fp_bill_preview($a,null,'test');
$html=ob_get_clean();
fp_assert(str_contains($html,'₹7,900 × 3 = ₹23,700') && str_contains(fp_rate($d),'₹7,900 × 3 = ₹23,700') && str_contains($html,'₹32,350'),'Header and preview agree');
if (!in_array('--local-db',$argv,true)) { echo "Plan calculations OK\n"; exit; }
if (app_config()['db']['host']!=='lg-dev-db') throw new RuntimeException('Local DB only');
start_session_once();
db()->beginTransaction();
try {
    $state=static function(int $id):array {
        return fa_query('SELECT * FROM fee_accounts WHERE student_id=?',[$id])->fetch();
    };
    $audit=static function():string {
        $rows=[];
        foreach (['fee_accounts','fee_invoices','fee_payments','fee_account_events','fee_account_items'] as $table) {
            $rows[]=fa_query("SELECT * FROM $table ORDER BY 1,2")->fetchAll();
        }
        return hash('sha256',fa_json($rows));
    };
    $baseline=$audit();
    fp_save(['op'=>'draft']+$input,$admin,$today);
    $history=fp_history(); $draft=reset($history)[0];
    $pid=(int)$draft['plan_id'];
    fp_assert(!isset(fp_available(fp_history(),$today)[$pid]),'Draft excluded');
    $publish=['plan'=>$pid,'last'=>$draft['id']]+$input;
    fp_save($publish,$admin,$today);
    fp_reject(fn()=>fp_save($publish,$admin,$today));
    fp_save($other,$admin,$today);
    $versions=fp_available(fp_history(),$today);
    $second=reset($versions);
    $first=$versions[$pid];
    fp_assert($second['name']==='School B' && $second['items'][0]['amount']===22800 && $first['items']===$d['items'],'Two plans save and reload');
    fp_assert(fp_defaults($versions,$today)['Montessori A']===$pid,'Programme default');
    fp_assert($baseline===$audit(),'No changes to accounts or financial records on publish');
    fa_query("INSERT INTO students(first_name,grade,teacher_id) VALUES ('Plan test','Grade 1',1)");
    $sid=(int)db()->lastInsertId();
    $in=$selection+['student_id'=>$sid,'planId'=>$pid,'version'=>$first['id'],'op'=>'assign','reviewed'=>1];
    [$review,$token]=fp_review($in,$sid,$today,null,[]);
    $in['token']=$token;
    fp_reject(fn()=>fp_assign($in,$staff,$today));
    fp_reject(fn()=>fp_assign(['frequency'=>'monthly']+$in,$admin,$today));
    fp_assign($in,$admin,$today);
    fp_assert(!fa_ledger($sid),'Confirmation does not issue');
    fp_reject(fn()=>fp_assign($in,$admin,$today));
    $post=static function($op,$data=[]) use ($sid,$admin,$today,$state) {
        fa_post($data+['op'=>$op,'student_id'=>$sid,'asof'=>$today,'revision'=>$state($sid)['revision'],'date'=>$today,'method'=>'upi'],$admin,$today,[]);
    };
    $post('issue');
    $post('pay',['total'=>'1000','allocation'=>'oldest']);
    $post('usage',['item'=>'snack']);
    $ledger=fa_ledger($sid);
    fp_assert(count(array_filter($ledger,fn($r)=>$r['title']==='Snack'))===1,'Explicit service use');
    $frozen=$audit();
    fp_save(['name'=>'School A','last'=>$first['id'],'effective'=>'2027-01-01','plan'=>$pid]+$other,$admin,$today);
    fp_assert($audit()===$frozen,'Republishing does not alter agreements or issued charges');
    fp_assert(fp_available(fp_history(),$today)[$pid]['id']===$first['id'],'Future versions wait');
    $next=['planId'=>$second['plan_id'],'version'=>$second['id'],'start'=>'2027-02-01']+$in;
    fp_reject(fn()=>fp_review(['start'=>'2027-01-01']+$next,$sid,$today,$state($sid),$ledger));
    [$new,$token]=fp_review($next,$sid,$today,$state($sid),$ledger);
    fp_assign(['token'=>$token]+$next,$admin,$today);
    $changed=fa_decode($state($sid)['arrangement']);
    $rows=fa_schedule($changed,'2027-03-31');
    fp_assert($rows['school-2026-11']['amount']===1975000 && $rows['school-2027-02']['amount']===2280000,'Only the future quarter changes');
    fp_assert(!isset($rows['item-renewal-2027-02']) && fa_ledger($sid)===$ledger,'No repeat joining fees or rewritten invoices');
    $before=fa_query('SELECT * FROM fee_invoices WHERE student_id=? ORDER BY id',[$sid])->fetchAll();
    $post('adjust',['action'=>'reduce','charge'=>'care-2026-11','amount'=>'120','reason'=>'Parent request']);
    fp_assert($before===fa_query('SELECT * FROM fee_invoices WHERE student_id=? ORDER BY id',[$sid])->fetchAll(),'Issued invoices immutable');
    fp_assert((float)fa_ledger($sid)['care-2026-11']['correction']===-120.0,'Correction linked to invoice');
    $post('issue');
    fp_assert((float)fa_ledger($sid)['care-2026-11']['correction']===-120.0,'No duplicate corrections');
    $frozen=$audit();
    fp_save(['op'=>'archived','last'=>$second['id'],'plan'=>$second['plan_id']]+$other,$admin,$today);
    fp_assert(!isset(fp_available(fp_history(),$today)[$second['plan_id']]) && $audit()===$frozen,'Archive preserves active contracts');
    echo "Plan lifecycle, assignments, recalculation and ledger isolation OK\n";
} finally {
    db()->rollBack();
}
