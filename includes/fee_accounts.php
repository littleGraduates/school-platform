<?php
declare(strict_types=1);
require_once __DIR__.'/fee_schedule.php';
require_once __DIR__.'/fee_plans.php';

function fa_query(string $sql, array $args=[]): PDOStatement {
    $st = db()->prepare($sql);
    $st->execute($args);
    return $st;
}
function fa_name(array $s): string { return trim($s['first_name'].' '.$s['last_name']); }
function fa_json(array $value): string { return json_encode($value,JSON_THROW_ON_ERROR|JSON_UNESCAPED_UNICODE); }
function fa_decode(string $value): array { return json_decode($value,true,32,JSON_THROW_ON_ERROR); }
function fa_plans(): array {
    $fs=fee_structure();
    $rates=[
        'quarter'=>$fs['quarterlyRate'],'monthly'=>$fs['schoolFeeMonthly']+$fs['monthlyBilling'],
        'ukg'=>$fs['ukgReadiness'],'grace'=>$fs['graceDays'],'late'=>$fs['lateFee'],
        'admission'=>$fs['admission'][0]['amount'],'kit'=>$fs['admission'][1]['amount'],
        'renewal'=>$fs['admission'][2]['amount'],'mid'=>$fs['carePlans']['enrichment']['monthly'],
    ];
    foreach (array_diff_key(FA_GUIDE,$rates) as $code=>$default) $rates[$code]=fee_int('account_'.$code,$default);
    $plans = [-1=>['name'=>'School rates','rates'=>$rates],0=>['name'=>'2026–27 · Parent Fee Guide','rates'=>FA_GUIDE]];
    foreach (fa_query('SELECT * FROM fee_plans WHERE rates<>\'{}\' ORDER BY id DESC') as $plan) {
        $plans[$plan['id']] = ['name'=>$plan['name'],'rates'=>fa_decode($plan['rates'])];
    }
    return $plans;
}
function fa_ledger(int $id=0): array {
    $sql = 'SELECT m.student_id,m.item_key,i.id,i.title,i.issue_date,i.amount,i.notes,
                   COALESCE((SELECT SUM(delta) FROM fee_invoice_adjustments x WHERE x.invoice_id=i.id),0) correction,
                   COALESCE((SELECT SUM(amount) FROM fee_payments p WHERE p.invoice_id=i.id),0) paid
            FROM fee_account_items m JOIN fee_invoices i ON i.id=m.invoice_id';
    $all = [];
    foreach (fa_query($sql.($id?' WHERE m.student_id=?':''),$id?[$id]:[]) as $row) {
        $all[$row['student_id']][$row['item_key']] = $row;
    }
    return $id ? ($all[$id] ?? []) : $all;
}
function fa_legacy(int $id): array {
    return fa_query("SELECT COUNT(*) n, COALESCE(SUM(i.amount-COALESCE((SELECT SUM(amount) FROM fee_payments WHERE invoice_id=i.id),0)),0) balance
        FROM fee_invoices i LEFT JOIN fee_account_items m ON m.invoice_id=i.id
        WHERE i.student_id=? AND m.invoice_id IS NULL AND i.status NOT IN ('waived','cancelled')",[$id])->fetch();
}
function fa_text(array $input,string $key,int $limit,bool $required=true): string {
    $s = trim((string)($input[$key] ?? ''));
    fa_check((!$required || $s !== '') && mb_strlen($s) <= $limit,"Check $key (up to $limit characters).");
    return $s;
}
function fa_setup(array $input, string $today, array $plans, bool $preview=false): array {
    $planId = filter_var($input['planId']??'',FILTER_VALIDATE_INT);
    fa_check($planId!==false,'Choose a rate card.');
    fa_check(isset($plans[$planId]),'Choose a rate card.');
    $rates = $plans[$planId]['rates'];
    $plan = $plans[$planId]['name'];
    $start = $input['start'];
    fa_date($start);
    fa_check($start >= fa_day($today,'-1 year') && $start <= fa_day($today,'+1 year'),'Choose a billing start within a year of today.');
    $pack = $input['pack'];
    $frequency = $input['frequency'];
    $care = $input['care'];
    fa_check($pack !== 'external' || $care!=='none' || isset($input['allowDays']),'Select a daycare plan or enable on-demand days.');
    fa_check(in_array($pack,['school','external'],true) && in_array($frequency,['quarter','monthly'],true)
        && in_array($care,fa_care_options($pack),true),'Choose a care plan for this programme.');
    $ukg = $pack==='school' && isset($input['ukg']);
    $joining = isset($input['joining']);
    $allowDays = isset($input['allowDays']);
    $admission = $rates['admission']*100;
    $reason = '';
    if ($joining && $pack==='school' && isset($input['exception'])) {
        $admission = fa_money_input($input,'admission');
        $reason = fa_text($input,'reason',250,!$preview);
    }
    return compact('planId','rates','plan','start','pack','frequency','care','ukg','joining','allowDays','admission','reason')
        + ['days'=>[],'changes'=>[],'activated'=>$today];
}
function fa_change(array $a,array $input,string $today): array {
    $on = $input['on'];
    fa_date($on);
    fa_check($on >= max($today,$a['start']) && $on <= fa_day($today,'+3 months'),'Choose a date from today through the next three months.');
    fa_check(in_array($input['care'],fp_slots($a),true) && $input['care']!==fa_care_at($a,$on),'Choose a different care plan.');
    $a['changes'][$on]=$input['care'];
    ksort($a['changes']);
    return $a;
}
function fa_event(int $id,int $uid,string $kind,string $description,?array $receipt=null): int {
    fa_query('INSERT INTO fee_account_events(student_id,actor_id,event_type,description,snapshot,receipt_key) VALUES(?,?,?,?,?,?)',
        [$id,$uid,$kind,$description,$receipt?fa_json($receipt):null,$receipt?bin2hex(random_bytes(32)):null]);
    return (int)db()->lastInsertId();
}
function fa_entry(int $invoice,int $event,int $uid,int $amount,string $date,string $method,string $reference): void {
    fa_query('INSERT INTO fee_payments(invoice_id,amount,paid_on,method,reference_no,receipt_token,notes,recorded_by_user_id)
        VALUES(?,?,?,?,?,?,?,?)',[$invoice,fa_decimal($amount),$date,$method,$reference===''?null:$reference,
        $method==='other'?null:bin2hex(random_bytes(16)),'Fee account · '.$event,$uid]);
    fa_query('INSERT INTO fee_account_entries(payment_id,event_id) VALUES(?,?)',[db()->lastInsertId(),$event]);
}
// Issue due items and selected prepayments. A credit transfer has zero net cash flow.
function fa_issue(int $id,int $uid,string $today,array $bill,array $ledger,array $split=[],array $corrected=[]): void {
    foreach ($bill['rows'] as $key=>$row) {
        $amount = fa_decimal($row['amount']);
        if (isset($ledger[$key])) {
            if (isset($corrected[$key])) {
                $invoice=$ledger[$key];
                $delta=$row['amount']-fa_amount($invoice['amount'])-(int)round(100*(float)$invoice['correction']);
                if ($delta) fa_query('INSERT INTO fee_invoice_adjustments(invoice_id,event_id,delta) VALUES(?,?,?)',
                    [$invoice['id'],$corrected[$key],fa_decimal($delta)]);
            }
        } elseif ($row['amount'] && ($row['on'] <= $today || isset($split[$key]) || str_starts_with($key,'day-'))) {
            fa_query('INSERT INTO fee_invoices(student_id,title,amount,issue_date,due_date,notes,created_by_user_id) VALUES(?,?,?,?,?,?,?)',
                [$id,$row['label'],$amount,$row['on'],$row['until'],$row['detail'],$uid]);
            $invoice = (int)db()->lastInsertId();
            fa_query('INSERT INTO fee_account_items(student_id,item_key,invoice_id) VALUES(?,?,?)',[$id,$key,$invoice]);
            $ledger[$key] = ['id'=>$invoice];
        }
    }
    foreach ($bill['moves'] as [$from,$to,$value]) {
        if (!isset($ledger[$to])) continue;
        $event = fa_event($id,$uid,'credit',fa_rupees($value).' credit from '.$bill['rows'][$from]['label'].' applied to '.$bill['rows'][$to]['label']);
        foreach ([$from=>-$value,$to=>$value] as $key=>$amt) {
            fa_entry((int)$ledger[$key]['id'],$event,$uid,$amt,$today,'other','Fee credit');
        }
    }
}
function fa_split(array $input,array $bill): array {
    $total = fa_money_input($input,'total');
    $split = [];
    if (($input['allocation']??'')==='oldest') {
        $remaining=$total;
        foreach ($bill['rows'] as $key=>$row) {
            if (!$remaining) break;
            if (!$row['left']) continue;
            $split[$key]=min($remaining,$row['left']);
            $remaining-=$split[$key];
        }
        fa_check($remaining===0 && $total>0,'Enter a positive amount within outstanding and upcoming charges.');
        return $split;
    }
    foreach ($input['split'] ?? [] as $key=>$value) {
        if ($value==='') continue;
        $amt = fa_amount($value);
        if (!$amt) continue;
        fa_check(isset($bill['rows'][$key]) && $amt <= $bill['rows'][$key]['left'],'Check the outstanding amount on each line.');
        $split[$key]=$amt;
    }
    fa_check($total > 0 && array_sum($split)===$total,'The split must match the amount received.');
    return $split;
}
// Billing day, booking day and service start need not coincide.
function fa_charge_service(string $key,array $row): array {
    if (preg_match('/^day-(\d{4}-\d{2}-\d{2})$/D',$key,$m)) return ['from'=>$m[1],'through'=>$m[1]];
    if (isset($row['serviceFrom'],$row['serviceThrough'])) return ['from'=>$row['serviceFrom'],'through'=>$row['serviceThrough']];
    if (in_array($key,['admission','registration','kit'],true) || str_starts_with($key,'renewal-') || str_ends_with($key,'-join')) {
        return ['from'=>$row['on'],'through'=>fa_day($row['on'],'+1 year -1 day')];
    }
    if ($row['through']) return ['from'=>$row['on'],'through'=>$row['through']];
    if (preg_match('/^(care|ukg)-\d{4}-\d{2}$/D',$key)) return ['from'=>$row['on'],'through'=>fa_day($row['on'],'last day of this month')];
    return [];
}
function fa_charge_dates(array $line): string {
    return isset($line['from'],$line['through'])?'Service from '.fa_short($line['from']).' through '.fa_short($line['through']):'';
}
function fa_receipt(array $student,array $user,array $input,array $split,string $today,array $bill,array $ledger,array $a): int {
    $date = $input['date'];
    $method = $input['method'];
    fa_date($date);
    fa_check($date <= $today && $date >= fa_day($today,'-1 year') && isset(FA_METHODS[$method]),'Check the payment date and method.');
    $ref = fa_text($input,'reference',80,$method==='cofee');
    if ($method==='cofee') {
        $exists=fa_query("SELECT 1 FROM fee_payments p JOIN fee_invoices i ON i.id=p.invoice_id
            WHERE i.student_id=? AND p.method='cofee' AND p.reference_no=? LIMIT 1 FOR UPDATE",[$student['id'],$ref])->fetchColumn();
        fa_check(!$exists,'This online payment reference was already recorded for this child.');
    }
    $id = (int)$student['id'];
    $uid = (int)$user['id'];
    $total = array_sum($split);
    $kind = $total<0?'Refund':'Payment';
    $lines = [];
    foreach ($split as $key=>$value) {
        $row=$bill['rows'][$key];
        $lines[]=['label'=>$row['label'],'value'=>abs($value),'left'=>$value<0?0:max(0,$row['left']-$value),'by'=>$row['until']]+fa_charge_service($key,$row);
        $ledger[$key]['paid']=fa_decimal((int)round(100*(float)($ledger[$key]['paid']??0))+$value);
    }
    $after=fa_bill($a,$today,$ledger);
    $upcoming=[];
    foreach ($after['rows'] as $row) {
        if ($row['left'] && $row['on'] <= $after['end']) $upcoming[]=[$row['label'],$row['on'],$row['left']];
    }
    $snapshot = compact('kind','date','ref','total','lines','upcoming') + [
        'method'=>FA_METHODS[$method],'child'=>fa_name($student),'grade'=>$student['grade'],
        'parent'=>$student['parent_name'],'staff'=>$user['name'],'due'=>$after['due'],'soon'=>$after['soon'],
        'through'=>$after['through'],'issued'=>date('j M Y, g:i a'),'school'=>app_name(),
    ];
    $event = fa_event($id,$uid,strtolower($kind),$kind.' · '.fa_rupees(abs($total)).' · '.FA_METHODS[$method],$snapshot);
    foreach ($split as $key=>$value) fa_entry((int)$ledger[$key]['id'],$event,$uid,$value,$date,$method,$ref);
    return $event;
}

function fa_closures(bool $lock=false): array {
    return fa_query('SELECT closed_on,reason FROM fee_care_closures'.($lock?' FOR UPDATE':''))->fetchAll(PDO::FETCH_KEY_PAIR);
}
function fa_book(array &$a,array $input,int $id,int $uid,string $today): string {
    $day=$input['day'];
    $date=fa_date($day);
    fa_check($day>=max($today,fp_at($a,$day)['start']) && $day<=fa_day($today,'+3 months'),'Choose a day within the booking window.');
    fa_check(!fa_closed($day,fa_closures(true)),'The centre is closed that day.');
    $here = $input['op']==='arrive';
    $walkin = $day===$today;
    fa_check($here===$walkin,'Book ahead or check in today.');
    $existing=$a['days'][$day]??null;
    $included=$date->format('N')<6 && fa_care_at($a,$day)!=='none';
    fa_check(!$included,'Weekday care is included in the monthly plan.');
    if ($existing) {
        fa_check($here,'Already recorded for this day.');
        $a['days'][$day]['here']=true;
        $kind=$existing['kind'];
    } else {
        $kind=$input['kind']??'';
        $agreed=fp_at($a,$day);
        fa_check($agreed['allowDays'] && in_array($kind,fp_day_codes($agreed),true),'Choose an allowed day rate.');
        $a['days'][$day]=compact('kind','walkin','here');
    }
    if ($here) {
        $att=fa_query('SELECT * FROM attendance WHERE student_id=? AND attendance_date=? FOR UPDATE',[$id,$day])->fetch();
        fa_check(!$att || (!$att['check_out'] && $att['status']!=='holiday'),'Attendance is closed for today.');
        fa_check(!$existing || empty($att['check_in']),'This child is already checked in.');
        if (!$att || !$att['check_in']) {
            fa_query("INSERT INTO attendance(student_id,attendance_date,status,check_in,marked_by_user_id)
                VALUES(?,?,'present',CURRENT_TIME,?) ON DUPLICATE KEY UPDATE check_in=CURRENT_TIME,status='present',marked_by_user_id=VALUES(marked_by_user_id)",[$id,$day,$uid]);
        }
    }
    return ($existing?'Booked arrival':($here?'Walk-in':'Booked')).' · '.fa_short($day).' · '.FA_LABELS[$kind];
}

function fa_amendment(array $a,array $input,string $today,array $ledger): array {
    $new=fa_change($a,$input,$today);
    foreach ($a['days'] as $day=>$booking) {
        if ($day>=$input['on'] && fa_date($day)->format('N')<6 && fa_care_at($new,$day)!=='none') {
            throw new DomainException('A weekday booking overlaps this change on '.fa_short($day).'. Choose a later date.');
        }
    }
    $before=fa_bill($a,$today,$ledger);
    $after=fa_bill($new,$today,$ledger);
    $refund=[];
    foreach ($before['rows'] as $key=>$row) {
        if (!str_starts_with($key,'care-')) continue;
        $excess=min($row['paid'],$row['amount'])-($after['rows'][$key]['amount']??0);
        if ($excess>0) $refund[$key]=-$excess;
    }
    return [$new,$before,$after,$refund];
}

// Caller owns the transaction. Serialise submissions per child and reject stale forms.
function fa_post(array $input,array $user,string $today,array $plans): array {
    $op=$input['op']??'';
    $uid=(int)$user['id'];
    $id=(int)($input['student_id']??0);
    fa_check($user['role']==='admin' || in_array($op,['pay','book','arrive'],true),'Administrator access required.');
    if ($op==='close') {
        $day=$input['day'];
        fa_date($day);
        fa_check($day>=$today && !fa_closed($day,fa_closures(true)),'Choose an upcoming open day.');
        foreach (fa_query('SELECT arrangement FROM fee_accounts WHERE active=1 FOR UPDATE') as $row) {
            fa_check(!isset(fa_decode($row['arrangement'])['days'][$day]),'A child is booked for that day. The centre was left open.');
        }
        fa_query('INSERT INTO fee_care_closures VALUES(?,?,?)',[$day,fa_text($input,'reason',100),$uid]);
        return ['?view=care','Closure saved.'];
    }
    fa_check((bool)fa_query("SELECT id FROM students WHERE id=? AND is_active=1 AND enrollment_status='enrolled' FOR UPDATE",[$id])->fetchColumn(),'Choose an enrolled child.');
    $student=fee_student_lookup($id);
    fa_check((bool)$student,'Could not load this child.');
    $record=fa_query('SELECT * FROM fee_accounts WHERE student_id=? FOR UPDATE',[$id])->fetch();
    fa_check((int)($record['revision']??0)===(int)($input['revision']??-1) && ($input['asof']??'')===$today,
        'This account has changed. Review the updated amounts before submitting again.');
    $active=!empty($record['active']);
    $ledger=fa_ledger($id);
    $receipt=0;
    $next='account';
    $split=[];
    $refund=[];
    if (!$active) {
        fa_check(in_array($op,['activate','draft'],true),'Set up fees first.');
        $a=fa_setup($input,$today,$plans);
        if ($a['planId']===-1) {
            fa_check(($input['schoolHash']??'')===hash('sha256',fa_json($a['rates'])),'School rates changed. Review the latest amounts.');
        }
        $active=$op==='activate';
        fa_check(!$active || (isset($input['reviewed']) && (!fa_legacy($id)['n'] || isset($input['legacy']))),'Review rates and any earlier invoices first.');
        $next=$active?'collect':'children';
        $desc=($active?'Started ':'Draft · ').$a['plan'].' from '.fa_short($a['start']).' · '.FA_LABELS[$a['care']].' · '.$a['reason'];
    } else {
        $a=fa_decode($record['arrangement']);
        switch ($op) {
            case 'usage':
                $current=fp_at($a,$today);
                $item=null;
                foreach ($current['definition']['items']??[] as $choice) {
                    if ($choice['cycle']==='use' && $choice['id']===($input['item']??'') && in_array($choice['id'],$current['selected'],true)) $item=$choice;
                }
                fa_check($item && $current['start']<=$today,'Choose an active per-use service.');
                $a['extras']['use-'.bin2hex(random_bytes(8))]=['label'=>$item['label'],'on'=>$today,'amount'=>$item['amount']*100];
                $desc='Recorded one use · '.$item['label'].' · '.fp_price($item);
                break;
            case 'adjust':
                [$a,$desc,$refund]=fa_adjust($a,$input,$today,$ledger);
                break;
            case 'change':
                [$a,$before,$after,$refund]=fa_amendment($a,$input,$today,$ledger);
                $desc=FA_LABELS[$input['care']].' from '.fa_short($input['on']).' · '.fa_text($input,'reason',250);
                if ($refund) $desc.=' · '.fa_rupees(-array_sum($refund)).(isset($input['refund'])?' refunded':' credit');
                if (isset($input['refund'])) {
                    fa_check($refund && (int)($input['refundAmount']??0)===-array_sum($refund),'Check the refund amount before applying this change.');
                } else $refund=[];
                break;
            case 'book':
            case 'arrive':
                $desc=fa_book($a,$input,$id,$uid,$today);
                $next='care';
                break;
            case 'pay':
                $split=fa_split($input,fa_bill($a,$today,$ledger));
                break;
            case 'issue':
                $desc='Issued outstanding charges through '.fa_short($today);
                break;
            default: throw new DomainException('Unknown fee action.');
        }
    }
    fa_query('INSERT INTO fee_accounts(student_id,arrangement,active) VALUES(?,?,?)
        ON DUPLICATE KEY UPDATE arrangement=VALUES(arrangement),active=VALUES(active),revision=revision+1',[$id,fa_json($a),(int)$active]);
    $event=isset($desc)?fa_event($id,$uid,$op,$desc):0;
    if ($active) {
        $bill=fa_bill($a,$today,$ledger);
        if ($refund) {
            $receipt=fa_receipt($student,$user,$input,$refund,$today,$bill,$ledger,$a);
            $ledger=fa_ledger($id);
            $bill=fa_bill($a,$today,$ledger);
        }
        $corrected=[];
        if ($op==='adjust' && $input['action']!=='extra') $corrected[$input['charge']]=$event;
        if ($op==='change') {
            foreach ($before['rows'] as $key=>$old) {
                if (str_starts_with($key,'care-') && $old['amount']!==($after['rows'][$key]['amount']??0)) $corrected[$key]=$event;
            }
        }
        fa_issue($id,$uid,$today,$bill,$ledger,$split,$corrected);
        if ($split) {
            $ledger=fa_ledger($id);
            $bill=fa_bill($a,$today,$ledger);
            $receipt=fa_receipt($student,$user,$input,$split,$today,$bill,$ledger,$a);
        }
    }
    return ["?view=$next&student_id=$id".($receipt?"&receipt=$receipt":''),$receipt?'Recorded. Receipt ready to share.':'Saved.'];
}
