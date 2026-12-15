<?php
declare(strict_types=1);
if (PHP_SAPI!=='cli') exit;
require_once __DIR__.'/../includes/functions.php';
require_once __DIR__.'/../includes/fee_batches.php';

function fb_assert(bool $ok,string $why): void {
    if (!$ok) throw new RuntimeException($why);
}
$today='2026-12-15';
$from='2027-01-01';
$opts=fb_options([],$today);
fb_assert($opts['from']===$from && $opts['through']==='2027-05-31','School year default');
$def=fp_seed(['name'=>'Demo','rates'=>FA_GUIDE],'school');
$def['dueDay']=5;
$version=['id'=>4,'plan_id'=>1,'definition'=>fa_json($def),'state'=>'published','effective'=>'2026-06-01']+$def;
$templates=fb_templates([1=>[$version]],$from);
fb_assert(count($templates)===2,'Two rates on the plan');
$quarter=fp_agreement($version,['start'=>$from,'frequency'=>'quarter'],$today);
$monthly=fp_agreement($version,['start'=>$from,'frequency'=>'monthly'],$today);
$rows=fb_charges($quarter,[],$from,'2027-12-31');
fb_assert(count($rows)===4 && array_sum(array_column($rows,'amount'))===9480000,'Four quarters');
$jan=$rows['school-2027-01'];
fb_assert($jan['from']===$from && $jan['through']==='2027-03-31' && $jan['on']==='2027-01-05','Service and bill dates');
fb_assert(fb_overlaps('school-2027-01',$jan,[CF_GROUPS['yearly']=>[['from'=>'2026-06-01','through'=>'2027-05-31']]]),'Prepaid period');
fb_assert(!fb_overlaps('school-2027-01',$jan,[CF_GROUPS['aftercare']=>[$jan]]),'Separate programmes');
$monthly['adjustments']=['school-2027-02'=>['discount'=>82000],'school-2027-03'=>['discount'=>820000]];
$m=fb_charges($monthly,['school-2027-01'=>['id'=>1]],$from,'2027-12-31');
fb_assert(count($m)===10 && $m['school-2027-02']['amount']===738000,'Issued, waived and discounted lines');
$join=fp_agreement($version,['start'=>'2027-01-17','frequency'=>'monthly','joining'=>1],$today);
$lines=fb_charges($join,[],$from,'2028-02-29');
fb_assert($lines['school-2027-01']['from']==='2027-01-17' && $lines['school-2027-01']['amount']===396800,'Proration');
fb_assert($lines['item-admission-join']['through']==='2028-01-16' && $lines['item-renewal-2028-01']['through']==='2029-01-16'
    && count(array_filter(array_keys($lines),fn($k)=>str_contains($k,'admission')))===1,'One joining validity and repeating renewal');
echo "Invoice planning, proration, validity and coverage OK\n";
$yearly=$def;
$yearly['items'][]=['id'=>'year','type'=>'tuition','binding'=>'','cycle'=>'annual','label'=>'Full year',
    'amount'=>65000,'base'=>null,'prorate'=>false,'optional'=>false];
$annual=fp_agreement(['definition'=>fa_json($yearly)]+$version,['start'=>'2027-06-15','frequency'=>'annual'],$today);
$years=fb_charges($annual,[],'2027-06-01','2028-07-15');
fb_assert($years['school-2027-06']['from']==='2027-06-15' && $years['school-2027-06']['through']==='2028-03-31'
    && $years['school-2028-06']['from']==='2028-06-15' && !isset($years['item-admission-join']),'Annual tuition independent of joining');
fb_assert(fb_match($templates,['cycle'=>'quarterly','fee'=>2370000],[])['options']['frequency']==='quarter'
    && fb_match($templates,['cycle'=>'monthly','fee'=>738000],[])===null,'No silent substitution of an individual rate');
echo "Annual tuition and exact plan matching OK\n";

$annualRange=fa_annual_tuition_dates('2026-06-01');
$termCoverage=[CF_GROUPS['yearly']=>[$annualRange]];
fb_assert(fb_overlaps('school-2027-03',['from'=>'2027-03-01','through'=>'2027-03-31'],$termCoverage)
    && !fb_overlaps('school-2027-04',['from'=>'2027-04-01','through'=>'2027-05-31'],$termCoverage),
    'Annual coverage excludes summer');
$reviews=[['period'=>null],['period'=>['from'=>'2026-10-01','through'=>'2026-12-31']],
    ['period'=>['from'=>'2026-12-01','through'=>'2027-02-28']]];
fb_assert(count(fb_joining_warnings('school-2027-01',$jan,$reviews))===2
    && !fb_joining_warnings('care-2027-01',$jan,$reviews),'Check only potentially conflicting tuition');
echo "Joining overlap warnings and March cutoff OK\n";
