<?php
declare(strict_types=1);
const SI_OCCASIONS=['Birthday','Birthday celebration','Achievement','Student participation','First day at school','Graduation','Special recognition','Student of the Week','Custom occasion'];
function si_occasions(array $kids,string $from,string $through): array {
    $days=[];
    if (!$kids) return [];
    $marks=implode(',',array_fill(0,count($kids),'?'));
    $events=si_query("SELECT * FROM lg_si_events WHERE student_id IN ($marks) AND occurs BETWEEN ? AND ? ORDER BY occurs,id",[...array_keys($kids),$from,$through]);
    foreach ($events as $r) {
        $key=$r['category']==='Birthday'?'b'.$r['student_id']:'e'.$r['id'];
        $days[$r['occurs']][$key]=$r;
    }
    foreach (si_birthdays($kids,$from,$through) as $date=>$group) foreach ($group as $id=>$k) {
        $days[$date]['b'.$id]??=['student_id'=>$id,'title'=>'Birthday','category'=>'Birthday','occurs'=>$date,'remind'=>7,'approved'=>1];
    }
    ksort($days);
    return $days;
}
function si_reminders(array $kids): void {
    $today=date('Y-m-d');
    $events=si_occasions($kids,$today,date('Y-m-d',strtotime('+30 days')));
    $links=[];
    foreach ($events as $date=>$group) foreach ($group as $r) {
        if (!$r['approved'] || $r['remind']===null || si_date($date)->modify('-'.$r['remind'].' days')->format('Y-m-d')>$today) continue;
        $links[]='<p class="note"><a href="?tool=events&amp;student='.(int)$r['student_id'].'&amp;month='.substr($date,0,7).'">'.
            e(date('j M',strtotime($date)).' · '.si_name($kids[$r['student_id']]).' · '.$r['title']).' →</a></p>';
    }
    if ($links) echo '<details class="si-box"><summary>Upcoming reminders · '.count($links).'</summary>'.implode('',$links).'</details>';
}
