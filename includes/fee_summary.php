<?php
declare(strict_types=1);
require_once __DIR__.'/fee_accounts.php';

// Merge a child's scheduled fees with standalone invoices exactly once. Issued
// account invoices contribute their actual payments through the schedule.
// Callers enforce their module gate and pass only visible IDs on scoped pages.
function fa_positions(PDO $pdo,string $today,?array $ids=null,bool $withDays=false): array {
    if ($ids===[]) return [];
    $scope=$ids===null?'':' WHERE s.id IN ('.implode(',',array_fill(0,count($ids),'?')).')';
    $query=static function(string $sql) use($pdo,$ids): PDOStatement {
        $st=$pdo->prepare($sql);
        $st->execute($ids??[]);
        return $st;
    };
    $accounts=[];
    foreach ($query("SELECT s.id,s.first_name,s.last_name,s.grade,a.arrangement
        FROM students s JOIN fee_accounts a ON a.student_id=s.id AND a.active=1
        AND s.is_active=1 AND s.enrollment_status='enrolled'".$scope) as $s) {
        $accounts[$s['id']]=$s;
    }
    $positions=$ledger=[];
    $empty=['due'=>0,'overdue'=>0,'legacy'=>0,'soon'=>0,'through'=>'','account'=>false,'planDue'=>0];
    $sql="SELECT s.id AS student_id,s.first_name,s.last_name,s.grade,m.item_key,
            i.id,i.title,i.issue_date,i.due_date,i.amount,i.status,i.notes,
            COALESCE((SELECT SUM(p.amount) FROM fee_payments p WHERE p.invoice_id=i.id),0) paid
          FROM students s JOIN fee_invoices i ON i.student_id=s.id
          LEFT JOIN fee_account_items m ON m.invoice_id=i.id".$scope;
    foreach ($query($sql) as $row) {
        $id=(int)$row['student_id'];
        if (isset($accounts[$id]) && $row['item_key']!==null) {
            $ledger[$id][$row['item_key']]=$row;
            continue;
        }
        if (!in_array($row['status'],['open','partial'],true)) continue;
        $left=max(0,(int)round(100*(float)$row['amount'])-(int)round(100*(float)$row['paid']));
        if (!$left) continue;
        $positions[$id]??=array_intersect_key($row,array_flip(['student_id','first_name','last_name','grade']))+$empty;
        $positions[$id]['legacy']+=$left;
        $positions[$id]['due']+=$left;
        if ($row['due_date'] && $row['due_date']>'0000-00-00' && $row['due_date']<$today) $positions[$id]['overdue']+=$left;
    }
    foreach ($accounts as $id=>$s) {
        $b=fa_bill(fa_decode($s['arrangement']),$today,$ledger[$id]??[]);
        $positions[$id]??=['student_id'=>$id,'first_name'=>$s['first_name'],'last_name'=>$s['last_name'],'grade'=>$s['grade']]+$empty;
        $positions[$id]['account']=true;
        $positions[$id]['credit']=fa_balance_credit($b);
        $positions[$id]['planDue']=$b['due'];
        $positions[$id]['due']+=$b['due'];
        $positions[$id]['soon']=$b['soon'];
        $positions[$id]['through']=$b['through'];
        foreach ($b['rows'] as $key=>$charge) {
            if ($withDays && str_starts_with($key,'day-')) $positions[$id]['days'][substr($key,4)]=$charge['left'];
            if ($charge['until']<$today) $positions[$id]['overdue']+=$charge['left'];
        }
    }
    return $positions;
}

// Count a split receipt once. Credit transfers are internal, and refunds
// reduce the net sum without becoming positive payment counts.
function fa_collections(string $start,?string $end=null): array {
    $sql="SELECT COALESCE(SUM(p.amount),0) collected,
              COUNT(DISTINCT CASE WHEN e.event_type='payment' THEN CONCAT('r',e.id)
                                  WHEN e.id IS NULL THEN CONCAT('p',p.id) END) payments
           FROM fee_payments p LEFT JOIN fee_account_entries x ON x.payment_id=p.id
           LEFT JOIN fee_account_events e ON e.id=x.event_id
           WHERE p.paid_on>=?";
    return fa_query($sql.($end?' AND p.paid_on<?':''),$end?[$start,$end]:[$start])->fetch();
}

function fa_destination(int $id,array $user,bool $account=true): string {
    return $account && user_has_module($user,'students') && user_has_module($user,'fees')
        ? '/fees/?view=account&student_id='.$id : '/students/fees.php?student_id='.$id;
}

// Optional per-student context for existing tools. Never apply plan rates to
// public calculator requests, prospects, unapproved intakes or other children.
function fa_tool_context(int $id,array $user): ?array {
    if ($id<=0 || !user_has_module($user,'students') || !user_has_module($user,'fees')) return null;
    $raw=fa_query("SELECT a.arrangement FROM fee_accounts a JOIN students s ON s.id=a.student_id
        WHERE a.student_id=? AND a.active=1 AND s.is_active=1 AND s.enrollment_status='enrolled'",[$id])->fetchColumn();
    if (!$raw) return null;
    $a=fa_decode($raw);
    return ['plan'=>$a,'bill'=>fa_bill($a,date('Y-m-d'),fa_ledger($id))];
}
