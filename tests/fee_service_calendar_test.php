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
$_GET=['window'=>'2026-11'];
ob_start();
fa_service_calendar($report,[1=>true],1,$child,$report['end']);
$html=ob_get_clean();
$_GET=[];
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
if ($paidYear['from']!=='2026-06-01' || $paidYear['through']!=='2027-03-31' || $paidYear['renewal']!=='2027-06-01'
    || $account['payments']!==3 || $account['received']!==7865000 || count($calendar[0]['parts'])!==3
    || array_sum($calendar[0]['parts'])!==6715000 || $calendar[0]['end']!=='2027-03' || $calendar[1]['start']!=='2027-06'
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
$newFY=['start'=>'2027-04-01','end'=>'2027-04-10','rows'=>[]];
if (cf_prepaid_terms($annual,[1=>true],'2027-04-01') || cf_prepaid_terms($annual,[1=>true],'2027-05-01')
    || cf_fee_activity($newFY,[1=>true])['received']!==0 || fa_annual_tuition_dates('2026-05-12')['from']!=='2026-06-01') {
    throw new RuntimeException('Summer months excluded from annual tuition');
}
$estimate=['next'=>0,'review'=>'2027-04-01','estimate'=>6715000,'cycle'=>'annual']+$schedule;
$events=fa_service_events($annual,[],['schedules'=>[$year=>$estimate]],$annual['end']);
if ($events[0]['start']!=='2027-06' || $events[0]['end']!=='2028-03') throw new RuntimeException('Annual forecast');
echo "Annual tuition stops in March without April or May carryover\n";

$payments=[
    ['paid'=>'2026-05-31','amount'=>15000],
    ['paid'=>'2026-06-01','amount'=>20000],['paid'=>'2026-06-01','amount'=>10000],
    ['paid'=>'2026-06-07','amount'=>30000],['paid'=>'2026-06-08','amount'=>40000],
    ['paid'=>'2026-06-30','amount'=>50000],['paid'=>'2026-07-01','amount'=>60000],
];
$requests=['2026-06-07'=>[1=>12300],'2026-06-08'=>[2=>23400]];
$t=fa_calendar_totals($payments,$requests,'2026-06-01','2027-05-31');
if ($t['total']!==210000 || $t['count']!==6 || $t['upcoming']!==35700 ||
    $t['months']['2026-06']['received']!==150000 || $t['days']['2026-06-01']['received']!==30000 ||
    $t['weeks']['2026-06-01']!==['received'=>60000,'next'=>12300] || $t['weeks']['2026-07-01']['received']!==60000 ||
    array_sum(array_column($t['weeks'],'received'))!==$t['total']) throw new RuntimeException('Week and year rollups');
$_GET=['range'=>'school','cal_month'=>'2026-06','cal_week'=>'2026-06-08'];
$annual['id']=1;
$kids=[1=>['first_name'=>'Student','last_name'=>'One']];
ob_start();
fa_service_calendar($annual,$kids,1,$account,'2026-12-15');
$html=ob_get_clean();
foreach (['Jun 2026 – May 2027','grid-column:span 10','June 2026','8 Jun 2026 – 14 Jun 2026','₹34,023.24'] as $text) {
    if (!str_contains($html,$text)) throw new RuntimeException('Year layout '.$text);
}
$_GET=['range'=>'year','cal_month'=>'2026-06','cal_day'=>'2026-06-10'];
ob_start();
fa_service_calendar($annual,$kids,1,$account,'2026-12-15');
$html=ob_get_clean();
if (!str_contains($html,'Jan 2026 – Dec 2026') || !str_contains($html,'10 Jun 2026 · ₹25,613.48 received') ||
    !str_contains($html,'₹78,650') || !str_contains($html,'Back to month')) throw new RuntimeException('Daily detail');
$_GET=[];
echo "Year, month, week and day totals OK\n";

// Default student and overview calendars follow the school term. The extra
// renewal column belongs to the following year, even when clicked.
$render=static function(array $query) use($annual,$kids,$account): string {
    $_GET=$query;
    ob_start();
    fa_service_calendar($annual,$kids,1,$account,'2026-12-15');
    return ob_get_clean();
};
$default=$render([]);
foreach (['School year · Jun 2026 – May 2027 · Renewal Jun 2027',
    'aria-current="true">School year','aria-label="June 2027 · Renewal"',
    'Annual renewal review','grid-column:span 10','₹34,023.24</strong> received · 2 payments'] as $text) {
    if (!str_contains($default,$text)) throw new RuntimeException('Default school calendar '.$text);
}
$renew=$render(['cal_month'=>'2027-06']);
if (!str_contains($renew,'June 2027 · No receipts reported') ||
    !str_contains($renew,'₹34,023.24</strong> received · 2 payments')) throw new RuntimeException('Renewal preview');
$financial=$render(['range'=>'fy','cal_month'=>'2026-05']);
if (!str_contains($financial,'Apr 2026 – Mar 2027') || !str_contains($financial,'₹78,650</strong> received · 3 payments') ||
    !str_contains($financial,'May 2026 · ₹44,626.76 received') || str_contains($financial,'fc-renewal')) {
    throw new RuntimeException('Financial year includes early receipts once');
}
$zoomed=$render(['range'=>'fy','window'=>'2026-09']);
if (!str_contains($zoomed,'range=fy#fee-calendar') || !str_contains($zoomed,'Sep 2026 – Feb 2027')) {
    throw new RuntimeException('Preserve selected range when zooming');
}
$_GET=[];
if (fa_calendar_range($report,null,'2026-12-15')['first']!=='2026-06-01' ||
    fa_calendar_range($newFY,null,'2027-04-10')['first']!=='2026-06-01' ||
    fa_calendar_range($report,'2026-07-01','2026-12-15')['first']!=='2026-07-01') {
    throw new RuntimeException('School calendar fallback and supplied term');
}
echo "Default school year, renewal preview and optional financial year OK\n";

$sample=['start'=>'2026-04-01','end'=>'2026-12-15','people'=>['a'=>$person]];
$sample['people']['a']['schedules'][$year]=cf_schedule_row(['fee cycle'=>'Quarterly','reference fee'=>'23700',
    'school start'=>'2026-06-01','coverage from'=>'2026-12-01','coverage through'=>'2027-02-28',
    'coverage transaction'=>'early'],$year,$sample['start'],$sample['end']);
$sample['rows']=[
    ['tx'=>'part2','paid'=>'2026-09-09','amount'=>870000]+$payment,
    $payment,
    ['tx'=>'part1','paid'=>'2026-09-02','amount'=>1500000]+$payment,
    ['tx'=>'care','paid'=>'2026-10-30','group'=>$care,'notes'=>'Nov 26 Aftercare']+$payment,
    ['tx'=>'kit','amount'=>650000,'group'=>CF_GROUPS['joining'],'items'=>[['label'=>'Yearly Starter Kit','amount'=>650000]]]+$payment,
    ['tx'=>'visit','group'=>$care,'notes'=>'Aug 7 friday']+$payment,
];
$original=$sample;
$activity=cf_fee_activity($sample,[1=>true]);
$byTx=array_column($activity['rows'],null,'tx');
foreach (['part1','part2'] as $key) {
    $p=$byTx[$key]['period'];
    if (empty($p['suggested']) || $p['from']!=='2026-09-01' || $p['through']!=='2026-11-30') throw new RuntimeException('Split quarter');
}
if ($sample!==$original || $activity['received']!==array_sum(array_column($sample['rows'],'amount'))
    || $byTx['early']['period']['through']!=='2027-02-28' || isset($byTx['early']['period']['suggested'])
    || $byTx['care']['period']['from']!=='2026-11-01' || $byTx['visit']['period']['through']!=='2026-08-07'
    || $byTx['kit']['period']['through']!=='2027-11-26' || $byTx['kit']['serviceKind']!=='One-time fee') throw new RuntimeException('Projection isolation');
$sample['periods']=['care'=>['from'=>null,'through'=>null],'part2'=>['from'=>'2026-07-01','through'=>'2026-07-31']];
$byTx=array_column(cf_fee_activity($sample,[1=>true])['rows'],null,'tx');
if ($byTx['care']['period']['from'] || $byTx['part2']['period']['from']!=='2026-07-01' || $byTx['part1']['period']) throw new RuntimeException('Manual precedence');
$sample['people']['a']['schedules'][$year]=cf_schedule_row(['fee cycle'=>'monthly','reference fee'=>'7380',
    'school start'=>'2026-06-01'],$year,$sample['start'],$sample['end']);
$sample['rows']=[];
foreach (['2026-07-29','2026-09-02','2026-11-02'] as $date) $sample['rows'][]=['tx'=>$date,'paid'=>$date,'amount'=>738000]+$payment;
$byTx=array_column(cf_fee_activity($sample,[1=>true])['rows'],null,'tx');
if ($byTx['2026-07-29']['period']['from']!=='2026-08-01' || $byTx['2026-09-02']['period']['through']!=='2026-09-30'
    || $byTx['2026-11-02']['period']) throw new RuntimeException('Missing month must stay empty');
$annualRows=cf_fee_activity($annual,[1=>true])['rows'];
if (array_column(array_column($annualRows,'period'),'through')!==array_fill(0,3,'2027-03-31')
    || count(fa_service_events($annual,$annualRows,$account,$annual['end']))!==3) throw new RuntimeException('Duplicate annual coverage');
if (fa_charge_service('day-2026-11-14',['on'=>'2026-11-12'])['from']!=='2026-11-14') throw new RuntimeException('Booking date');
echo "Receipt dates, splits, manual overrides and service ranges OK\n";

// A fee head establishes what was received even if dates, schedule and rate
// are missing. Never repeat the receipt total on individual service rows.
require_once __DIR__.'/../includes/fee_breakdown.php';
$entry=['group'=>CF_GROUPS['joining'],'paid'=>'2026-09-10','amount'=>3927700,'tx'=>'combined','notes'=>'','items'=>[
    ['label'=>'Term Fees (3 months)','amount'=>2027700],
    ['label'=>'Yearly Starter Kit','amount'=>650000],
    ['label'=>'Annual Resource Renewal','amount'=>500000],
    ['label'=>'Admission Charge','amount'=>750000]
]]+$payment;
$mixed=['start'=>$report['start'],'end'=>$report['end'],'rows'=>[$entry],
    'people'=>['a'=>['student'=>1,'name'=>'Test','received'=>$entry['amount'],'groups'=>[CF_GROUPS['joining']]]]];
$student=cf_by_student($mixed)[1];
$activity=cf_fee_activity($mixed,[1=>true]);
$entryRow=$activity['rows'][0];
$events=array_column(fa_service_events($mixed,[$entryRow],$student,$mixed['end']),null,'kind');
$breakdown=fi_breakdown([$entryRow],[1=>$student],'');
if ($entryRow['period'] || $student['joiningTuition'][3]!==2027700 ||
    $breakdown['categories']['Tuition']['sub']['Quarterly at joining']['total']!==2027700 ||
    $breakdown['total']!==3927700 || array_sum(array_column($breakdown['categories'],'total'))!==3927700 ||
    $events['School fee']['state']!=='check' || !str_contains($events['School fee']['detail'],'₹20,277') ||
    !str_contains($events['Joining']['detail'],'₹14,000') || !str_contains($events['Renewal']['detail'],'₹5,000') ||
    str_contains(fa_service_label($entryRow,'Tuition'),'valid from') ||
    str_contains(fa_service_label($entryRow,'Resources'),'Tuition')) throw new RuntimeException('Mixed joining receipt');
$mixed['periods']['combined']=['from'=>'2026-09-12','through'=>'2026-11-30'];
$confirmed=cf_fee_activity($mixed,[1=>true])['rows'];
$events=array_column(fa_service_events($mixed,$confirmed,$student,$mixed['end']),null,'kind');
if ($events['School fee']['state']!=='paid' || $events['School fee']['end']!=='2026-11'
    || $events['Joining']['end']!=='2027-09' || $events['Renewal']['end']!=='2027-09'
    || fa_joining_tuition(['amount'=>100]+$entry)!==null) throw new RuntimeException('Joining tuition independent of validity');
$mixed['rows']=[];
unset($mixed['periods']);
foreach (['first'=>1167235,'second'=>1112765] as $tx=>$part) {
    $mixed['rows'][]=['tx'=>$tx,'amount'=>$part,'items'=>[['label'=>'Term Fees(3 months)','amount'=>$part]]]+$entry;
}
if (cf_by_student($mixed)[1]['joiningTuition'][3]!==2280000) throw new RuntimeException('Split quarter');
echo "Fee-head tuition, category amounts, undated and split receipts OK\n";
