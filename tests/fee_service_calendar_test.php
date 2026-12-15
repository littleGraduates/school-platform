<?php
declare(strict_types=1);
if (PHP_SAPI!=='cli') exit;
require_once __DIR__.'/../includes/functions.php';
require_once __DIR__.'/../includes/fee_accounts.php';
require_once __DIR__.'/../includes/cofee_sync.php';
require_once __DIR__.'/../includes/fee_views/service_calendar.php';

$report=['start'=>'2026-04-01','end'=>'2026-12-15','people'=>['a'=>['student'=>1,'name'=>'Parent']]];
$year=CF_GROUPS['yearly'];
$care=CF_GROUPS['aftercare'];
$payment=['group'=>$year,'tx'=>'early','amount'=>2370000,'paid'=>'2026-11-27','person'=>'a','sources'=>['paid'=>true],'issues'=>[]];
$rows=[
    $payment+['period'=>['from'=>'2026-12-01','through'=>'2027-02-28']],
    ['tx'=>'late','paid'=>'2026-09-10','period'=>['from'=>'2026-07-01','through'=>'2026-07-31']]+$payment,
    ['tx'=>'care','group'=>$care,'notes'=>'After Care December']+$payment,
    ['tx'=>'sat','group'=>$care,'notes'=>'Saturday care']+$payment,
    ['tx'=>'join','group'=>CF_GROUPS['joining']]+$payment,
];
$schedule=['asOf'=>$report['end'],'request'=>'2026-09-27','next'=>2370000,'review'=>null];
$child=['schedules'=>[$year=>$schedule]];
$events=fa_service_events($report,$rows,$child,'2026-09-10');
$expected=[
    ['School fee','2026-12','2027-02','paid'],
    ['School fee','2026-07','2026-07','paid'],
    ['Care','2026-12','2026-12','paid'],
    ['Saturday','2026-11','2026-11','check'],
    ['Joining','2026-11','2026-11','paid'],
    ['School fee','2026-09','2026-09','next'],
];
foreach ($expected as $i=>$want) {
    if (array_slice(array_values($events[$i]),0,4)!==$want) throw new RuntimeException('Event '.$i);
}
foreach (['Daycare June and July 26','Saturday care','Daycare June 2025','May adjustment',''] as $note) {
    if (fa_care_note_month($note,$report['start'])) throw new RuntimeException('Ambiguous note');
}
$report['rows']=[$payment];
$report['periods']['early']=$rows[0]['period'];
$child['schedules'][$year]=['next'=>0,'review'=>'2027-03-01','estimate'=>2370000,'cycle'=>'quarterly']+$schedule;
ob_start();
fa_service_calendar($report,[1=>true],1,$child,$report['end']);
$html=ob_get_clean();
foreach (['Nov 2026 – Apr 2027','grid-column:span 3','grid-column:span 2','31 May 2027','Mar 2027 – May 2027','27 Nov 2026','Open receipt'] as $text) {
    if (!str_contains($html,$text)) throw new RuntimeException($text);
}
echo "Early, late, mixed care, joining and cross-year calendar OK\n";

// The Yearly membership and Joining receipts can have different payer identities.
$plan=cf_schedule_row(['fee cycle'=>'Annual','reference fee'=>'67150','school start'=>'2026-06-01',
    'total pending'=>'0'],$year,$report['start'],$report['end']);
$person=['student'=>1,'name'=>'Child','groups'=>[$year],'received'=>0,'schedules'=>[$year=>$plan]];
$family=['student'=>1,'name'=>'Guardian','groups'=>[CF_GROUPS['joining']],'received'=>7865000];
$annual=['start'=>$report['start'],'end'=>$report['end'],'people'=>['a'=>$person,'b'=>$family]];
foreach (['2026-05-10'=>3312676,'2026-06-10'=>2561348,'2026-07-15'=>840976] as $date=>$amount) {
    $other=$date==='2026-05-10'?1150000:0;
    $annual['rows'][]=['tx'=>$date,'paid'=>$date,'amount'=>$amount+$other,'person'=>'b','group'=>CF_GROUPS['joining'],
        'items'=>[['label'=>'Annual Fee','amount'=>$amount],['label'=>'Annual Resource Renewal','amount'=>$other]]]+$payment;
}
$account=cf_by_student($annual)[1];
$paidYear=$account['schedules'][$year];
$calendar=fa_service_events($annual,$annual['rows'],$account,$annual['end']);
if ($paidYear['from']!=='2026-06-01' || $paidYear['through']!=='2027-05-31' || $paidYear['renewal']!=='2027-06-01'
    || $account['payments']!==3 || $account['received']!==7865000 || count($calendar[0]['parts'])!==3
    || array_sum($calendar[0]['parts'])!==6715000 || $calendar[0]['end']!=='2027-05' || $calendar[1]['start']!=='2027-06'
    || cf_next_requests([$account],$annual['end'],$annual['end'])) throw new RuntimeException('Annual coverage');
foreach (['partial','separate child','manual','quarterly','unverified','pending'] as $case) {
    $changed=$annual;
    switch ($case) {
        case 'partial': array_pop($changed['rows']); break;
        case 'separate child': $changed['people']['b']['student']=2; break;
        case 'manual': $changed['periods']['2026-05-10']=['from'=>null,'through'=>null]; break;
        case 'quarterly': $changed['people']['a']['schedules'][$year]['cycle']='quarterly'; break;
        case 'unverified': $changed['rows'][0]['sources']=[]; break;
        case 'pending': $changed['people']['a']['schedules'][$year]['pending']=100; break;
    }
    if (cf_by_student($changed)[1]['schedules'][$year]['through']) throw new RuntimeException($case);
}
echo "Split annual tuition, item separation, school-year boundary and manual precedence OK\n";
$terms=cf_prepaid_terms($annual,[1=>true],'2027-04-01');
if (array_keys($terms)!==[1] || isset($terms[1]['annualReceipts']) ||
    cf_prepaid_terms($annual,[],'2027-05-01') || cf_prepaid_terms($annual,[1=>true],'2027-07-01')) {
    throw new RuntimeException('Previous FY scope');
}
$newFY=['start'=>'2027-04-01','end'=>'2027-04-10','rows'=>[]];
ob_start();
fa_service_calendar($newFY,[1=>true],1,['prepaid'=>$terms[1]],$newFY['end']);
$carried=ob_get_clean();
if (!str_contains($carried,'31 May 2027') || str_contains($carried,'Open receipt') ||
    cf_fee_activity($newFY,[1=>true])['received']!==0) throw new RuntimeException('April double count');
echo "April rollover preserves coverage with zero current-year collections OK\n";
