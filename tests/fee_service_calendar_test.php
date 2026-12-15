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
