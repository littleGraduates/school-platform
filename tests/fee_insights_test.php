<?php
declare(strict_types=1);
if (PHP_SAPI!=='cli') exit;
require_once __DIR__.'/../includes/functions.php';
require_once __DIR__.'/../includes/fee_families.php';
require_once __DIR__.'/../includes/fee_breakdown.php';
require_once __DIR__.'/../includes/fee_views/helpers.php';

function db(): PDO { return $GLOBALS['pdo']; }
function csrf_token(): string { return 'test'; }
function checkInsight(bool $ok,string $message): void {
    if (!$ok) throw new RuntimeException($message);
}
set_error_handler(static function($no,$message,$file,$line){ throw new ErrorException($message,0,$no,$file,$line); });
$pdo=new PDO('sqlite::memory:');
$pdo->setAttribute(PDO::ATTR_DEFAULT_FETCH_MODE,PDO::FETCH_ASSOC);
$pdo->exec("CREATE TABLE fee_family_events(id INTEGER PRIMARY KEY,branch_key TEXT,prior_id INTEGER,
    actor_id INTEGER,kind TEXT,payload TEXT, UNIQUE(branch_key,prior_id));
    CREATE TABLE fee_cofee_runs(id INTEGER PRIMARY KEY,branch_key TEXT,fy_start TEXT,digest TEXT,created_at TEXT,snapshot TEXT);
    CREATE TABLE inquiry_children(promoted_student_id INTEGER,family_id INTEGER);
    CREATE TABLE student_parents(student_id INTEGER,phone TEXT);
    CREATE TABLE fee_payments(id INTEGER,paid_on TEXT,method TEXT,amount NUMERIC,invoice_id INTEGER);
    CREATE TABLE fee_invoices(id INTEGER,student_id INTEGER,title TEXT);
    CREATE TABLE fee_account_items(invoice_id INTEGER,item_key TEXT);
    CREATE TABLE fee_account_entries(payment_id INTEGER,event_id INTEGER);
    CREATE TABLE fee_account_events(id INTEGER,event_type TEXT);
    INSERT INTO inquiry_children VALUES (5,1),(6,1),(7,1),(7,2);
    INSERT INTO student_parents VALUES (1,'9000000000'),(2,'9000000000'),(3,'9000000000');
    INSERT INTO fee_invoices VALUES (1,1,'Tuition'),(2,1,'Starter kit'),(3,99,'Outside');
    INSERT INTO fee_account_items VALUES (1,'school-2026-06'),(2,'kit');
    INSERT INTO fee_payments VALUES (1,'2026-06-01','upi',100.51,1),(2,'2026-06-01','upi',200,2),
        (3,'2026-08-01','cash',-10,1),(4,'2026-08-02','cash',80,2),(5,'2026-06-01','upi',200,3);
    INSERT INTO fee_account_events VALUES (1,'payment'),(2,'refund'),(3,'credit');
    INSERT INTO fee_account_entries VALUES (1,1),(2,1),(3,2),(4,3)");
$fy='2026-04-01';
$today='2026-12-15';
$scope=cf_collection_scope('Example');
$year=CF_GROUPS['yearly'];
$care=CF_GROUPS['aftercare'];
$report=['start'=>$fy,'end'=>$today,'rows'=>[]];
$children=$positions=$cfCarried=[];
foreach (range(1,8) as $id) {
    $children[$id]=['id'=>$id,'first_name'=>'Child '.$id,'last_name'=>'Test','grade'=>'Class A','admission_number'=>'S'.$id,
        'parent_name'=>'Guardian <'.$id.'>','parent_phone'=>'9000000000'];
    $p=['student'=>$id,'name'=>'Child '.$id.' - '.($id===3?'Another':'Guardian'),'admission'=>'','phone'=>'9000000000',
        'groups'=>[$year],'received'=>0];
    $key=cf_key($p);
    unset($p['phone']);
    $keys[$id]=$key;
    $report['people'][$key]=$p;
    if ($id<4) $report['reviews'][$key]=['basis'=>'confirmed','student'=>$id];
}
$report['people'][$keys[3]]['familyReview']=4;
foreach ([1,2] as $id) {
    $report['people'][$keys[$id]]['schedules'][$year]=cf_schedule_row(['fee cycle'=>'monthly','reference fee'=>'100',
        'next installment amount'=>'100','next request date'=>'2026-12-27'],$year,$fy,$today);
}
$base=['sources'=>['paid'=>1],'issues'=>[],'group'=>$year,'invoice'=>'Example','paid'=>'2026-11-29',
    'notes'=>'','method'=>'CoFee','utr'=>'shared-reference','amount'=>10000,'items'=>[['label'=>'','amount'=>10000]]];
$report['rows']=[
    ['person'=>$keys[1],'tx'=>'first']+$base,
    ['person'=>$keys[2],'tx'=>'second']+$base,
    ['person'=>$keys[3],'tx'=>'shared','group'=>$care,'notes'=>'Saturday care','paid'=>'2026-12-01']+$base,
    ['person'=>$keys[1],'tx'=>'joining','group'=>CF_GROUPS['joining'],'amount'=>30001,'items'=>[
        ['label'=>'Admission Charge','amount'=>10001],['label'=>'Yearly Starter Kit','amount'=>10000],
        ['label'=>'Annual Resource Renewal','amount'=>10000]]] + $base,
    ['person'=>$keys[2],'tx'=>'unpaid','sources'=>[]]+$base,
];
$pdo->prepare('INSERT INTO fee_cofee_runs VALUES(1,?,?,?, ?,?)')->execute([cf_scope($scope),$fy,'d',$today,cf_json($report)]);
$cfLatest=cf_previous($pdo,$scope,$fy);
$cfStudents=cf_by_student($cfLatest);
$activity=cf_fee_activity($cfLatest,$children);
$requests=cf_next_requests($cfStudents,$today,$today);
$state=fi_state($pdo,$scope,$children,$cfLatest);
$positions=[1=>['due'=>200,'account'=>false],2=>['due'=>320,'account'=>false]];
$families=fi_families($state,$activity['rows'],$requests,$positions);
$pair=$families[$state['keys'][1]];
checkInsight($pair['ids']===[1,2] && $pair['paid']===50001 && $pair['due']===520 && $pair['requests']===['2026-12-27'=>20000],'Sibling totals');
checkInsight($state['keys'][5]===$state['keys'][6] && $state['keys'][5]!==$state['keys'][7],'Ambiguous CRM family');
checkInsight(!fi_payers(['people'=>$report['people']],[1=>['9000000000'],2=>['9000000000']]),'Phone alone cannot link');
$careGroup=$families[$state['keys'][3]];
checkInsight($careGroup['pending']===10000 && array_sum($careGroup['shares'])===0,'Shared payment stays separate');
$split=['family'=>4,'action'=>'split','stamp'=>fi_stamp($careGroup['rows'][0]),'version'=>$state['token'],'shares'=>[3=>'65.55',4=>'34.45']];
$reject=static function(array $input) use($pdo,$scope,$today,$children): void {
    try { fi_save($pdo,$scope,$today,11,$children,$input); } catch (DomainException $e) { return; }
    throw new RuntimeException('Invalid edit accepted');
};
$reject(['shares'=>[3=>'65',4=>'34']]+$split);
$reject(['shares'=>[3=>'65',5=>'35']]+$split);
$reject(['stamp'=>'changed']+$split);
$reject(['family'=>1]+$split);
$reject(['shares'=>[3=>'-5',4=>'105']]+$split);
fi_save($pdo,$scope,$today,11,$children,$split);
$reject($split);
$state=fi_state($pdo,$scope,$children,$cfLatest);
$families=fi_families($state,$activity['rows'],$requests,$positions);
$careGroup=$families[$state['keys'][3]];
checkInsight($careGroup['pending']===0 && $careGroup['shares']===[3=>6555,4=>3445] && $careGroup['paid']===10000,'Split after reload');
$changed=['paid'=>'2026-12-02']+$activity['rows'][0];
checkInsight(fi_families($state,[$changed],[],[])[$state['keys'][3]]['pending']===10000,'Changed receipt invalidates split');
checkInsight(!fi_state($pdo,'other',$children,null)['splits'],'Branch isolation');
fi_save($pdo,$scope,$today,11,$children,['family'=>5,'action'=>'join','other'=>8,'version'=>$state['token']]);
$state=fi_state($pdo,$scope,$children,$cfLatest);
checkInsight($state['keys'][5]===$state['keys'][8],'Add sibling');
fi_save($pdo,$scope,$today,11,$children,['family'=>5,'action'=>'detach','other'=>8,'version'=>$state['token']]);
$familyState=fi_state($pdo,$scope,$children,$cfLatest);
$families=fi_families($familyState,$activity["rows"],$requests,$positions);
checkInsight($familyState['keys'][5]!==$familyState['keys'][8],'Separate sibling');
checkInsight(cf_previous($pdo,$scope,$fy)===$cfLatest,'Receipt snapshot unchanged');
$reporting=fi_breakdown($activity['rows'],$cfStudents,'');
checkInsight($reporting['total']===60001 && $reporting['count']===4 &&
    array_sum(array_column($reporting['categories'],'total'))===60001 && $reporting['categories']['Joining']['total']===20001,
    'Reconcile multi-item receipts including paise');
checkInsight(fi_breakdown($activity['rows'],$cfStudents,'2026-12')['total']===10000,'Monthly selection');
checkInsight(fi_breakdown([],[],'')['total']===0,'Empty source');
$local=fi_breakdown(fi_school_rows($pdo,$children,$fy,$today),[],'');
checkInsight($local['count']===2 && $local['total']===29051,'Local payment, refund and internal credit');
checkInsight(fi_category(['childId'=>1,'tx'=>'a','notes'=>''],['label'=>'Annual Fee'],[])===['Needs review','Annual fee · purpose unclear'],'Unclear annual fee');
checkInsight(fi_category(['childId'=>1,'tx'=>'a','notes'=>''],['label'=>'Annual Fee'],[1=>['schedules'=>[$year=>['annualReceipts'=>['a'=>300]]]]])===['Tuition','Annual'],'Identified annual tuition');
function fi_render_test(string $view,array $params): string {
    global $familyState,$families,$children,$cfStudents,$cfLatest,$cfCarried,$fy,$today,$positions;
    $_GET=$params;
    ob_start();
    require __DIR__.'/../includes/fee_views/'.$view.'.php';
    return ob_get_clean();
}
$index=fi_render_test('families',[]);
checkInsight(str_contains($index,'Guardian &lt;') && !str_contains($index,'Guardian <'),'Escape names');
checkInsight(str_contains(fi_render_test('families',['family'=>4]),'65.55'),'Show saved allocation');
checkInsight(str_contains(fi_render_test('breakdown',['month'=>'2026-12']),'View split') && str_contains(fi_render_test('breakdown',['month'=>'2026-12']),'Saturday'),'Care drilldown');
checkInsight(str_contains(fi_render_test('breakdown',['source'=>'school']),'290.51'),'School ledger net');
$cfLatest=null;
$pdo->exec('DELETE FROM fee_payments');
checkInsight(str_contains(fi_render_test('breakdown',[]),'No payments'),'No import or local payments');
echo "Family membership, split validation, receipt and fee breakdown checks passed\n";
