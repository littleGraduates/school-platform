<?php
declare(strict_types=1);
require_once __DIR__.'/fee_breakdown.php';

// Pending reimbursements are a separate queue. The expense series is based
// on expense date and approved costs, not the date of a bank withdrawal.
function money_expenses(PDO $db,string $start,string $today,?int $owner): array {
    $q=$db->prepare("SELECT SUBSTR(expense_date,1,7) AS ym,status,COUNT(*) AS entries,SUM(amount) AS total
        FROM expenses WHERE expense_date<=? AND (expense_date>=? OR status='submitted')
        AND status IN ('submitted','approved','reimbursed')".($owner===null?'':' AND user_id=?')."
        GROUP BY SUBSTR(expense_date,1,7),status");
    $q->execute($owner===null?[$today,$start]:[$today,$start,$owner]);
    $months=[];
    $pending=$count=0;
    foreach ($q as $row) {
        // The database stores DECIMAL amounts. Convert once per aggregate.
        $value=(int)round(100*(float)$row['total']);
        if ($row['status']==='submitted') {
            $pending+=$value;
            $count+=(int)$row['entries'];
        } else {
            $months[$row['ym']]=($months[$row['ym']]??0)+$value;
        }
    }
    return compact('months','pending','count');
}
