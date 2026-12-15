<?php
declare(strict_types=1);
require_once __DIR__.'/cofee_sync.php';

// Report local payments independently. One receipt can span several invoices.
// Refunds reduce the relevant lines. Moving credit is internal to the ledger.
function fi_school_rows(PDO $db,array $children,string $start,string $through): array {
    $query=$db->prepare("SELECT p.id,p.paid_on,p.method,p.amount,i.title,i.student_id,m.item_key,
            e.event_type,e.id AS event_id FROM fee_payments p JOIN fee_invoices i ON i.id=p.invoice_id
        LEFT JOIN fee_account_items m ON m.invoice_id=i.id
        LEFT JOIN fee_account_entries x ON x.payment_id=p.id
        LEFT JOIN fee_account_events e ON e.id=x.event_id
        WHERE p.paid_on BETWEEN ? AND ? ORDER BY p.paid_on DESC,p.id DESC");
    $query->execute([$start,$through]);
    $rows=[];
    foreach ($query as $line) {
        $id=(int)$line['student_id'];
        if (!isset($children[$id]) || $line['event_type']==='credit') continue;
        $tx=$line['event_id']?'event-'.$line['event_id']:'payment-'.$line['id'];
        $amount=cf_amount((string)$line['amount']);
        $rows[$tx]??=['childId'=>$id,'tx'=>$tx,'paid'=>$line['paid_on'],'amount'=>0,'school'=>true,
            'method'=>FA_METHODS[$line['method']]??$line['method'],'items'=>[]];
        $rows[$tx]['amount']+=$amount;
        $rows[$tx]['items'][]=['label'=>$line['title'],'key'=>$line['item_key'],'amount'=>$amount];
    }
    return array_values($rows);
}

function fi_category(array $row,array $item,array $students): array {
    $label=trim(explode(' · ',$item['label'])[0]);
    $head=cf_normal($label);
    if (!empty($row['school'])) {
        $key=explode('-', (string)$item['key'])[0];
        return match($key) {
            'school'=>['Tuition',$label],
            'care'=>['Daycare','Regular care'],
            'day'=>['Daycare','Per visit'],
            'registration','admission','kit'=>['Joining',$label],
            'renewal'=>['Resources','Annual renewal'],
            'late'=>['Other fees','Late fee'],
            default=>match($head) {
                'admission fee','admission charge','starter kit','yearly starter kit'=>['Joining',$label],
                'annual resource renewal','resource renewal'=>['Resources','Annual renewal'],
                default=>['Other fees',$label?:'Separate invoice']
            }
        };
    }
    $note=cf_normal($row['notes']);
    $schedule=$students[$row['childId']]['schedules'][CF_GROUPS['yearly']]??[];
    if ($months=fa_tuition_months($head)) {
        $label=$months===3?'Quarterly':'Monthly';
        return ['Tuition',$label.(($row['group']??'')===CF_GROUPS['joining']?' at joining':'')];
    }
    if ($head!=='') return match($head) {
        'annual fee'=>isset($schedule['annualReceipts'][$row['tx']])?['Tuition','Annual']:['Needs review','Annual fee · purpose unclear'],
        'admission charge'=>['Joining','Admission'],
        'yearly starter kit'=>['Joining','Starter kit'],
        'annual resource renewal'=>['Resources','Annual renewal'],
        default=>['Other fees',$label]
    };
    if (str_contains($note,'uniform')) return ['Other fees','Uniform'];
    if (preg_match('/late (fee|fine)/',$note)) return ['Other fees','Late fee'];
    if ($row['group']===CF_GROUPS['aftercare']) {
        return ['Daycare',match(true) {
            str_contains($note,'saturday')=>'Saturday',
            str_contains($note,'holiday')=>'Holiday',
            str_contains($note,'noon')=>'Noon care',
            default=>'Other aftercare'
        }];
    }
    if ($row['group']===CF_GROUPS['yearly']) {
        if (str_contains($note,'care')) return ['Needs review','Combined tuition and care'];
        if (str_contains($note,'quarter')) return ['Tuition','Quarterly'];
        // Only label an unitemised payment by a matching rate. Do not infer
        // service dates, allocate partial payments or project a bill.
        $cycle=$schedule['cycle']??'';
        if (in_array($cycle,['monthly','quarterly'],true) && $row['amount']===$schedule['fee'])
            return ['Tuition',ucfirst($cycle).' · rate match'];
        return ['Tuition','Cycle unspecified'];
    }
    return ['Needs review','No fee head'];
}

function fi_breakdown(array $rows,array $students,string $month): array {
    $categories=$months=[];
    $total=$count=0;
    foreach ($rows as $row) {
        $paid=substr($row['paid'],0,7);
        $months[$paid]=($months[$paid]??0)+$row['amount'];
        if ($month!=='' && $month!==$paid) continue;
        $total+=$row['amount'];
        $count++;
        $items=$row['items']??[];
        if (!$items || array_sum(array_column($items,'amount'))!==$row['amount']) {
            $items=[['label'=>'','amount'=>$row['amount'],'unverified'=>true]];
        }
        foreach ($items as $item) {
            [$category,$sub]=isset($item['unverified'])?['Needs review','Check item totals']:fi_category($row,$item,$students);
            $categories[$category]??=['total'=>0,'sub'=>[]];
            $categories[$category]['total']+=$item['amount'];
            $bucket=&$categories[$category]['sub'][$sub];
            $bucket??=['total'=>0,'lines'=>[]];
            $bucket['total']+=$item['amount'];
            $bucket['lines'][]=['row'=>$row,'amount'=>$item['amount'],'label'=>$item['label']];
            unset($bucket);
        }
    }
    uasort($categories,static fn($a,$b)=>$b['total']<=>$a['total']);
    return compact('months','total','count','categories');
}

function fi_receipt_url(array $row): string {
    $id=$row['childId'];
    if (!empty($row['school'])) return '/students/fees.php?student_id='.$id;
    return ($id?'?view=payments&student_id='.$id:'?view=collect&unlinked=1').'#receipt-'.hash('sha256',$row['tx']);
}

// Cash history follows the last imported reporting date. Keep all school
// receipts inside that window available for comparison instead of assuming
// that two similar-looking payments are the same transaction.
function fi_history(array $school,?array $report,array $children,string $today): array {
    $start=cf_start($today);
    $rows=$overlap=[];
    $through=null;
    if ($report && $report['start']===$start) {
        $through=min($today,$report['end']);
        foreach (cf_fee_activity($report,$children)['rows'] as $row) {
            if ($row['paid']>=$start && $row['paid']<=$through) $rows[]=$row;
        }
    }
    foreach ($school as $row) {
        if ($row['paid']<$start || $row['paid']>$today) continue;
        if ($through && $row['paid']<=$through) $overlap[]=$row;
        else $rows[]=$row;
    }
    return compact('rows','overlap','through');
}

function fi_months(array $rows): array {
    $months=[];
    foreach ($rows as $row) {
        $ym=substr($row['paid'],0,7);
        $months[$ym]??=['total'=>0,'payments'=>0,'refunds'=>0];
        $months[$ym]['total']+=$row['amount'];
        $months[$ym][$row['amount']<0?'refunds':'payments']++;
    }
    return $months;
}
