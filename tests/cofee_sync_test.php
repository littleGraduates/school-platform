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
    ['yearly'=>$year,'joining'=>$join,'aftercare'=>$care]=CF_GROUPS;
    $sample=['id'=>'A','name'=>'Asha Shah','mobile'=>'+91 9000000001','admission_number'=>'001',
        'branch_id'=>'school','groups'=>[['name'=>$year,'member_status'=>'active'],['name'=>$join,'is_member_active'=>true],['name'=>$care,'membership_status'=>'Active'],['name'=>'Test']]];
    $page=static fn($rows)=>['ok'=>true,'data'=>['data'=>$rows,'total'=>2]];
    $live=cf_live_members('school',fn($n)=>$page([$n?array_replace($sample,['id'=>'B','groups'=>[['name'=>$year,'member_status'=>'active']]]):$sample]));
    cf_test(count($live)===4 && $live[0]['group']===$year && $live[0]['phone']==='9000000001','Read all member pages and groups');
    [$school]=cf_local($db);
    $current=cf_collect(['members'=>$live],$school,[],'2025-04-01','2025-04-05');
    cf_test($current['stats']['matched']===0 && $current['stats']['review']===1,'Distinct CoFee IDs with identical details require review');
    cf_reject(fn()=>cf_live_members('school',fn($n)=>$page([$sample])),'Reject repeated CoFee page');
    cf_reject(fn()=>cf_live_members('other',fn($n)=>$page([$sample])),'Reject membership from another branch');
    cf_reject(fn()=>cf_live_members('school',fn($n)=>$page($n?[]:[$sample])),'Reject truncated roster');
    cf_reject(fn()=>cf_live_members('school',fn($n)=>['ok'=>false,'status'=>401]),'Expired integration cannot be mistaken for an empty roster');
    $unsupported=array_replace($sample,['active'=>true,'groups'=>[['name'=>$year,'status'=>'active']]]);
    cf_reject(fn()=>cf_live_members('school',fn($n)=>$page([$unsupported])),'Branch and group flags cannot substitute for membership status');
    cf_test(cf_group(' Yearly 2026-2027 ')===$year && cf_group('Aftercare 26-27 - Closed')===null,'Match full group names with dash variants only');
    cf_test(!cf_membership_status('Inactive') && !cf_membership_status('false'),'Explicit inactive status');
    cf_reject(fn()=>cf_membership_status('paid'),'Payment status is not membership');
    cf_test(cf_match(['name'=>'Reena Test','phone'=>'','admission'=>'003'],$school)[2]===[],'No withdrawn school candidates');
    $paths=[];
    foreach (CF_FILES as $k=>$_) $paths[$k]=$dir.'/'.$k.'.csv';
    $mh=['Name','Primary Number','Group','Admission Number','Status'];
    $members=[
        ['Asha Shah - Parent','9000000001',$join,'001','Active'],
        ['Asha Shah - Parent','9000000001','Aftercare 26-27','001','Active'],
        ['Ravi Shah','919000000001',$year,'','Active'],
        ['Unknown','9000000001',$year,'','Active'],
        ['Reena Test','',$year,'003','Active'],
        ['Alex Smith','9000000004',$care,'','Active'],
        ['Asha Shah - Parent','9000000001',$year,'001','Inactive'],
        ['Former Member','9000000099',$year,'009','Inactive'],
    ];
    $h=['Name','Phone Number','Admission Number','Group Name','Currency','Total Amount','Amount Paid','Status','Invoice ID',
        'Transaction ID','Remaining Amount','Branch Name','Paid On','Due On','Payment Link Generated Date','Settled On','Amount Paid Till Date','Type'];
    $a=['Asha Shah - Parent','9000000001','001',$join,'INR','2,000','1,000.50','Partially Paid','I1','T1','500','School',
        '03/04/2025','01 Apr 2025','1 Apr 2025','04-04-2025','1500','Group'];
    $b=array_replace($a,[6=>'499.50',9=>'T2',12=>'2025-04-04']);
    $c=array_replace($a,[6=>'100',7=>'Paid',8=>'I0',9=>'T3',10=>'0',13=>'2025-03-31',14=>'2025-03-31',15=>'']);
    $d=array_replace($a,[0=>'Extra',1=>'9000000099',2=>'',3=>'',5=>'50',6=>'50',7=>'Paid',8=>'',9=>'T4',10=>'0',13=>'',14=>'',15=>'',16=>'50',17=>'Quick Collect']);
    $e=array_replace($a,[3=>$care,5=>'25',6=>'',7=>'Pending',8=>'I2',9=>'',10=>'25',12=>'',15=>'',16=>'']);
    cf_csv($paths['members'],$mh,$members);
    cf_csv($paths['paid'],$h,[$a,$b,$c,$d]);
    cf_csv($paths['generated'],$h,[$a,$b,$e]);
    cf_csv($paths['due'],$h,[$a,$b,$e]);
    cf_csv($paths['settled'],$h,[$a,$b]);
    $run=static fn(bool $apply=false)=>cf_sync($db,$paths,'School','2025-04-05',$apply);
    $count=static fn()=>(int)$db->query('SELECT COUNT(*) FROM fee_cofee_runs')->fetchColumn();
    cf_csv($paths['members'],array_slice($mh,0,4),[array_slice($members[0],0,4)]);
    cf_reject(fn()=>$run(true),'Reject branch-wide list without membership status');
    cf_csv($paths['members'],$mh,[$members[0],$members[1]]);
    cf_reject(fn()=>$run(true),'Reject missing group');
    cf_csv($paths['members'],$mh,[...$members,array_replace($members[2],[4=>'Inactive'])]);
    cf_reject(fn()=>$run(true),'Reject conflicting membership statuses');
    cf_csv($paths['members'],$mh,$members);
    $preview=$run();
    cf_test($count()===0,'Dry run saves nothing');
    cf_test(cf_start('2026-03-31')==='2025-04-01' && cf_start('2026-04-01')==='2026-04-01','April rollover');
    cf_test(cf_amount('₹36,54,098.15')===365409815 && cf_date('45748')==='2025-04-01','Paise and Excel dates');
    cf_reject(fn()=>cf_date('31/04/2025'),'Invalid date');
    cf_reject(fn()=>cf_amount('1,2.99'),'Malformed rupees');
    $s=$preview['stats'];
    cf_test($s['rows']===4 && $s['received']===160000 && $s['due']===52500,'Four reports, split payment, excluded Quick Collect, prior-year invoice, one balance per invoice');
    cf_test($s['local_confirmed']===1 && $s['unrecorded']===2,'Split local receipt matched once');
    cf_test($s['review']===3 && $s['matched']===2 && $s['school_only']===2,'Shared parent number, extra, inactive, absent, and ambiguous children');
    $asha=array_values(array_filter($preview['people'],fn($p)=>$p['student']===1))[0];
    cf_test(count($asha['groups'])===2 && $asha['received']===160000 && $asha['due']===52500,'Multiple groups for one child');
    cf_test(!str_contains(cf_json($preview),'9000000001'),'No raw phone number stored');
    cf_test($s['active_groups']===[$year=>3,$care=>2,$join=>1] && $s['inactive']===2 && $s['members']===5,'Count memberships separately and deduplicate children');
    $excluded=[
        array_replace($c,[3=>$year,9=>'InactiveHere']),
        array_replace($c,[0=>'Former Member',1=>'9000000099',2=>'009',3=>$year,9=>'FormerTx']),
        array_replace($c,[3=>'Test',9=>'TestTx']),
        array_replace($c,[0=>'Missing',3=>$care,9=>'NotListed']),
        array_replace($c,[17=>'Quick Collect',9=>'QuickTx'])
    ];
    cf_csv($paths['paid'],$h,[$a,$b,$c,$d,...$excluded]);
    $filtered=$run();
    cf_test($filtered['stats']['unassigned']===1 && $filtered['rows']===$preview['rows'] && !str_contains(cf_json($filtered),'Former Member'),'Inactive, other groups and payment-only identities cannot enter snapshot or totals');
    cf_csv($paths['paid'],$h,[$a,$b,$c,$d]);
    $files=[];
    foreach (CF_GROUPS as $k=>$label) {
        $files[]=$file=$dir.'/'.$k.'.csv';
        cf_csv($file,$mh,array_filter($members,fn($r)=>cf_group($r[2])===$label));
    }
    cf_test(cf_sync($db,['members'=>$files]+$paths,'School','2025-04-05')['people']===$preview['people'],'Three group files produce the same unique children');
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
    cf_test($duplicate['received']===160000 && $duplicate['flagged_rows']===1,'Duplicate payment reported and counted once');
    cf_csv($paths['paid'],$h,[$a,$b,$c,$d,array_replace($c,[6=>'101'])]);
    $conflict=$run()['stats'];
    cf_test($conflict['received']===150000 && $conflict['flagged_rows']===2,'Conflicting transaction ID excluded');
    cf_csv($paths['paid'],$h,[$a,$b,array_replace($c,[7=>'Refunded']),$d]);
    $refund=$run()['stats'];
    cf_test($refund['received']===150000 && $refund['flagged_rows']===1,'Refunds routed for review');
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
    $old=cf_previous($db,'School','2025-04-01');
    $changed=$members;
    unset($changed[1]);
    cf_csv($paths['members'],$mh,$changed);
    cf_test((bool)$run(true)['blocks'] && $count()===2,'Disappearing group membership blocks replacement');
    $changed[] = array_replace($members[1],[4=>'Inactive']);
    cf_csv($paths['members'],$mh,$changed);
    $next=$run(true);
    cf_test($next['action']==='Saved' && $next['stats']['due']===50000 && $next['stats']['members']===5 && $count()===3,'Confirmed group deactivation removes only that membership and its balance');
    cf_test(cf_previous($db,'School','2025-04-01',$old['id'])===$old,'Earlier snapshot unchanged');
    cf_test($db->query('SELECT COUNT(*) FROM students')->fetchColumn()===5 && $db->query('SELECT COUNT(*) FROM fee_invoices')->fetchColumn()===2 && $db->query('SELECT COUNT(*) FROM fee_payments')->fetchColumn()===2,'No student or ledger inserts');
    $short=['members'=>$paths['members'],'collections'=>$dir.'/short.csv'];
    $headers=explode(',','Name,Group Name,Fee Head,Amount Paid,UTR,Invoice ID,Paid On,Settled On,Status,Paid Via,Type,Quick Collect Notes,Transaction ID');
    $line=['Asha Shah - Parent',$join,'Starter kit','600.25','Batch','Bill1','03-04-2025','04-04-2025','Paid','CoFee','Quick Collect','Kit, fees','T1'];
    $part=array_replace($line,[2=>'Tuition',3=>'400.25']);
    $other=array_replace($line,[8=>'Not Paid',3=>'0',5=>'',6=>'',7=>'',12=>'Pending']);
    $shared=array_replace($line,[5=>'Bill2',12=>'T2']);
    $examples=[$line,$part,$other,$shared,array_replace($line,[1=>$year,12=>'Inactive']),array_replace($line,[1=>'',12=>'Outside']),array_replace($line,[0=>'Asha Shah',12=>'Different'])];
    cf_csv($short['collections'],$headers,[...$examples,$headers,$part,$line]);
    $shortSync=static fn(bool $save=false)=>cf_sync($db,$short,'School','2025-04-05',$save);
    $check=$shortSync();
    cf_test($check['stats']['received']===160075 && $check['stats']['transactions']===2 && $check['stats']['unassigned']===1,'Quick Collect split items, repeated headers, overlapping exports, shared settlement, exact names and group status');
    cf_test($check['stats']['collections']===['unpaid'=>1,'outside'=>1,'copies'=>2] && $check['stats']['due']===null && $check['stats']['by_link']===null,'Skip unpaid and unrelated entries without inventing balances');
    cf_test(count(array_filter($check['rows'],fn($r)=>count($r['items'])===2))===1 && !$check['blocks'],'Separate fee items retained once per transaction');
    cf_test($shortSync(true)['action']==='Saved' && $shortSync(true)['action']==='Already synced' && $count()===4,'Collection snapshot saved once');
    cf_test(cf_previous($db,'School','2025-04-01')['id']===$next['id'],'Collection history cannot replace full comparison');
    cf_csv($short['collections'],$headers,[$line,array_replace($line,[3=>'799'])]);
    cf_reject(fn()=>$shortSync(true),'Conflicting amount fails closed');
    cf_csv($short['collections'],$headers,[$line,array_replace($part,[0=>'Ravi Shah'])]);
    cf_reject(fn()=>$shortSync(true),'Conflicting member fails closed');
    cf_csv($short['collections'],$headers,[$shared,$line]);
    cf_test((bool)$shortSync(true)['blocks'] && $count()===4,'A missing component of a previous payment blocks replacement');
    cf_csv($short['collections'],$headers,[$part,$line]);
    cf_test((bool)$shortSync(true)['blocks'] && $count()===4,'Short report cannot silently drop earlier transactions');
    $db->exec("INSERT INTO student_parents VALUES (5,1,'9000000003')");
    $reviewHeaders=['Name','Group','Primary Number','Admission Number','Status','Reviewed child','Match basis'];
    $roster=[
        ['Parent A',$join,'9000000003','','Active','Asha Shah','phone'],
        ['Care parent',$care,'9000000003','','Active','Asha Shah','phone'],
        ['Older sibling',$year,'9000000001','','Active','Asha Shah','confirmed'],
        ['Younger sibling',$year,'9000000001','','Active','Ravi Shah','confirmed'],
        ['Unknown',$care,'9000000005','','Active','','']
    ];
    $lines=[];
    foreach ($roster as $i=>$r) $lines[]=array_replace($line,[0=>$r[0],1=>$r[1],5=>'B'.$i,12=>'X'.$i]);
    cf_csv($short['collections'],$headers,$lines);
    cf_csv($short['members'],$reviewHeaders,$roster);
    $reviewRun=static fn(bool $save=false)=>cf_sync($db,$short,'Reviewed','2025-04-05',$save,1,['reviewed'=>true]);
    cf_reject(fn()=>$shortSync(true),'Reviewed links require explicit opt-in');
    cf_reject(fn()=>cf_sync($db,$short,'Reviewed','2025-04-05',true,null,['reviewed'=>true]),'New reviews require an actor');
    $preview=$reviewRun();
    $linked=cf_by_student($preview);
    cf_test(count($linked)===2 && $linked[1]['received']===180075 && $linked[2]['received']===60025 &&
        $linked[1]['groups'][$care]===60025 && $linked[1]['latest']==='2025-04-03' && $linked[1]['payments']===3 &&
        $preview['stats']['review']===1 && $count()===4,'Preview combines aliases, keeps siblings separate and leaves unknown members for review');
    foreach ([
        'Ambiguous phone'=>[2,[6=>'phone']],
        'Wrong phone'=>[0,[5=>'Ravi Shah']],
        'Duplicate membership'=>[1,[1=>$join]],
        'Ambiguous school name'=>[0,[5=>'Alex Smith',6=>'confirmed']],
        'Conflicting admission'=>[0,[3=>'002']],
        'Inactive child'=>[0,[5=>'Reena Test',6=>'confirmed']]
    ] as $why=>[$i,$change]) {
        $bad=$roster;
        $bad[$i]=array_replace($bad[$i],$change);
        cf_csv($short['members'],$reviewHeaders,$bad);
        cf_reject(fn()=>$reviewRun(true),$why);
    }
    cf_csv($short['members'],$reviewHeaders,$roster);
    $saved=$reviewRun(true);
    cf_test($saved['action']==='Saved' && $count()===5,'Reviewed comparison saved');
    cf_csv($short['members'],array_slice($reviewHeaders,0,5),array_map(fn($r)=>array_slice($r,0,5),$roster));
    $again=cf_sync($db,$short,'Reviewed','2025-04-05',true);
    cf_test($again['action']==='Already synced' && cf_by_student($again)===$linked,'Daily rerun reuses verified links without duplicate receipts');
    $visible=[1=>['first_name'=>'Asha','last_name'=>'Shah'],2=>['first_name'=>'Ravi','last_name'=>'Shah']];
    $activity=cf_fee_activity($again,$visible);
    cf_test($activity['received']===300125 && $activity['linked']===240100 && $activity['count']===4 &&
        $activity['months']===['2025-04'=>300125] && $activity['days']===['2025-04-03'=>300125],
        'Overview, calendar and collections agree, including unlinked payments once');
    $one=cf_fee_activity($again,$visible,1);
    cf_test($one['received']===$linked[1]['received'] && count($one['rows'])===3 && $one['groups'][$year]===60025 &&
        cf_fee_activity($again,[1=>$visible[1]],2)['rows']===[],'Child account excludes sibling, unlinked and non-enrolled payments');
    $activity['rows'][]=array_replace($one['rows'][0],['paid'=>'2025-03-01','group'=>$year]);
    $patterns=cf_payment_patterns($activity,$linked);
    cf_test(count($patterns[$year]['amount-60025']['children'][1])===2 && count($patterns[$care]['amount-60025']['children'])===1,
        'Payment patterns group distinct children, dates and programmes');
    require_once __DIR__.'/../includes/functions.php';
    require_once __DIR__.'/../includes/fee_accounts.php';
    require_once __DIR__.'/../includes/fee_views/helpers.php';
    require_once __DIR__.'/../includes/fee_views/linked_payments.php';
    ob_start();
    fa_linked_overview($again,$visible,$linked);
    $overview=ob_get_clean();
    cf_test(str_contains($overview,'₹3,001.25') && str_contains($overview,'₹2,401') &&
        str_contains($overview,'2 children') && str_contains($overview,'cal_month=2025-04'),'Main Fees overview renders saved history without a billing plan');
    $_GET=['paid_day'=>'2025-04-03'];
    ob_start();
    fa_linked_history($again,$visible,1);
    $account=ob_get_clean();
    cf_test(str_contains($account,'₹1,800.75') && str_contains($account,'Parent A') && !str_contains($account,'Younger sibling'),
        'Child payment view shows only this child’s transactions');
    $_GET=['unlinked'=>'1'];
    ob_start();
    fa_linked_history($again,$visible);
    $reviewHtml=ob_get_clean();
    cf_test(str_contains($reviewHtml,'Unknown') && !str_contains($reviewHtml,'Parent A'),'Filter unmatched payments without assigning them');
    $_GET=[];
    // A collection row records zero paid, never the amount requested.
    $unpaid=array_replace($other,[0=>'Older sibling',1=>$year,2=>'',11=>'Tuition',12=>'Open-1']);
    $unpaid2=array_replace($unpaid,[12=>'Open-2']);
    $unpaidCare=array_replace($unpaid,[0=>'Care parent',1=>$care,11=>'Daycare',12=>'Open-care']);
    $unmatched=array_replace($unpaidCare,[0=>'Unknown',12=>'Unlinked']);
    $inactive=array_replace($unpaidCare,[0=>'Inactive',12=>'Inactive']);
    $members=array_map(fn($r)=>[...$r,'',''],$roster);
    $members[1]=[...$roster[1],'250','250'];
    $members[2]=[...$roster[2],'3200',''];
    $members[]=['Inactive',$care,'9000000003','','Inactive','','','250','250'];
    cf_csv($short['members'],[...$reviewHeaders,'Total pending','Raised unpaid'],$members);
    cf_csv($short['collections'],$headers,[...$lines,$unpaid,$unpaid2,$unpaid,$unpaidCare,$inactive,$unmatched]);
    $notices=$reviewRun();
    $accounts=cf_by_student($notices);
    cf_test(cf_raised_summary($accounts)===['count'=>3,'total'=>25000,'unknown'=>2,'children'=>1] &&
        !isset($accounts[2]['raised']) && $accounts[1]['received']===180075 && $accounts[1]['payments']===3,
        'Unpaid rows deduplicate, exclude inactive and unmatched names, never use the contract balance or cross siblings');
    $members[2][8]='1600';
    cf_csv($short['members'],[...$reviewHeaders,'Total pending','Raised unpaid'],$members);
    $confirmed=$reviewRun();
    $accounts=cf_by_student($confirmed);
    cf_test(cf_raised_summary($accounts)['total']===185000 && $accounts[1]['raised'][$year]['count']===2,
        'Use a membership balance once for multiple pending requests');
    ob_start();
    fa_linked_overview($confirmed,$visible,$accounts);
    $pendingHtml=ob_get_clean();
    cf_test(str_contains($pendingHtml,'₹1,850') && str_contains($pendingHtml,'filter=pending') &&
        str_contains($pendingHtml,'₹3,001.25'),'Pending is separate from receipts');
    $settled=array_replace($lines[2],[5=>'NewBill',12=>'Open-1']);
    cf_csv($short['collections'],$headers,[...$lines,$unpaid,$settled]);
    cf_reject(fn()=>$reviewRun(),'An ID cannot be both paid and unpaid in one export');
    cf_csv($short['collections'],$headers,[...$lines,$settled]);
    $closed=cf_by_student($reviewRun());
    cf_test(!cf_raised_summary($closed)['count'] && $closed[1]['payments']===4,'Fresh paid status clears pending without adding a duplicate');
    cf_csv($short['collections'],$headers,$lines);
    $columns=['School start','Fee cycle','Reference fee','Next installment amount','Next request date','Total pending','Coverage from','Coverage through','Review month'];
    $scheduled=array_map(static fn($r)=>array_merge($r,array_fill(0,count($columns),'')),$roster);
    $scheduled[2]=array_merge($roster[2],['2025-06-01','Monthly','8200','8200','27/04/2025','24600','','','']);
    $scheduled[3]=array_merge($roster[3],['2025-06-01','Quarterly','23700','0','27/04/2025','23700','01/12/2025','28/02/2026','2026-03-01']);
    cf_csv($short['members'],array_merge($reviewHeaders,$columns),$scheduled);
    $withSchedule=cf_sync($db,$short,'FY','2025-04-05',true,1,['reviewed'=>true]);
    $projected=cf_by_student($withSchedule);
    cf_test(cf_next_requests($projected,'2025-04-06','2025-04-05')===['2025-04-27'=>[1=>820000]] &&
        $projected[1]['schedules'][$year]['pending']===2460000 && $projected[1]['received']===180075,
        'Upcoming request is distinct from pending balance and historical receipts');
    cf_test(!cf_next_requests($projected,'2025-04-28','2025-04-05') &&
        !cf_next_requests($projected,'2025-04-06','2025-04-06'),'Past and stale requests never appear as upcoming');
    ob_start();
    fa_year_account($withSchedule,$projected[2],'2025-04-05');
    $annualHtml=ob_get_clean();
    cf_test(str_contains($annualHtml,'1 Apr 2025') && str_contains($annualHtml,'31 Mar 2026') &&
        str_contains($annualHtml,'June 2025') && str_contains($annualHtml,'28 Feb 2026') &&
        str_contains($annualHtml,'Review · Mar 2026') && str_contains($annualHtml,'Next payment') && !str_contains($annualHtml,'CoFee'),
        'Separate financial year, school start, coverage and review date');
    cf_reject(fn()=>cf_schedule_row(['next installment amount'=>'7000'],$year,'2025-04-01','2025-04-05'),'Missing request date rejected');
    cf_reject(fn()=>cf_schedule_row(['coverage from'=>'2025-07-01','coverage through'=>'2025-06-01'],$year,'2025-04-01','2025-04-05'),'Inverted coverage rejected');
    cf_csv($short['members'],array_slice($reviewHeaders,0,5),array_map(fn($r)=>array_slice($r,0,5),$roster));
    $reloaded=cf_sync($db,$short,'FY','2025-04-05',true);
    cf_test($reloaded['action']==='Already synced' && cf_by_student($reloaded)===$projected,'Schedule round trip keeps links without creating new bills');
    $edit=['revision'=>$reloaded['id'],'tx'=>'X2','from'=>'2025-03-01','through'=>'2025-03-31'];
    cf_reject(fn()=>cf_set_payment_period($db,'FY','2025-04-05',1,2,$edit),'Cannot edit a sibling’s receipt');
    cf_reject(fn()=>cf_set_payment_period($db,'FY','2025-04-05',1,1,['through'=>'']+$edit),'Both dates required');
    $revision=cf_set_payment_period($db,'FY','2025-04-05',1,1,$edit);
    cf_reject(fn()=>cf_set_payment_period($db,'FY','2025-04-05',1,1,$edit),'Stale period update rejected');
    $resync=cf_sync($db,$short,'FY','2025-04-05',true);
    $receipts=array_column(cf_fee_activity($resync,$visible,1)['rows'],null,'tx');
    cf_test($resync['id']===$revision && $resync['action']==='Already synced' &&
        $receipts['X2']['period']['from']==='2025-03-01' && $receipts['X2']['paid']==='2025-04-03' &&
        cf_by_student($resync)===$projected && $resync['rows']===$reloaded['rows'],
        'Late payment covers the prior month, survives sync and keeps receipt and next request intact');
    $db->exec("INSERT INTO student_parents VALUES (6,2,'9000000003')");
    cf_reject(fn()=>$reviewRun(true),'Revalidate stored phone on future imports');
    cf_test($count()===7 && cf_by_student(cf_previous($db,cf_collection_scope('Reviewed'),'2025-04-01'))===$linked &&
        $db->query('SELECT COUNT(*) FROM fee_payments')->fetchColumn()===2,'Saved links and payments unchanged after failure');
} finally {
    foreach (glob($dir.'/*') as $path) unlink($path);
    rmdir($dir);
}
