<?php
declare(strict_types=1);
require_once __DIR__.'/fee_exceptions.php';
require_once __DIR__.'/fee_plan_schedule.php';

// Versioned rate cards use whole rupees. Ledger calculations use integer paise.
const FA_GUIDE = [
    'quarter'=>23700, 'monthly'=>8200, 'ukg'=>1500, 'early'=>1000, 'mid'=>2200, 'full'=>3500,
    'halfDay'=>250, 'fullDay'=>400, 'admission'=>7500, 'kit'=>6500, 'renewal'=>5000,
    'registration'=>1000, 'after'=>5000, 'evening'=>3500, 'grace'=>7, 'late'=>500,
];
const FA_LABELS = [
    'quarter'=>'School fee · quarterly', 'monthly'=>'School fee · monthly', 'ukg'=>'UKG readiness',
    'early'=>'Care to 1:30 pm', 'mid'=>'Care to 3:30 pm', 'full'=>'Care to 6 pm',
    'halfDay'=>'Half day · up to 4 hours', 'fullDay'=>'Full day · up to 8 hours',
    'admission'=>'Admission fee', 'kit'=>'Starter kit', 'renewal'=>'Resource renewal',
    'registration'=>'Daycare registration', 'after'=>'Afterschool care · 1–6 pm', 'evening'=>'Evening care · 3–6 pm',
    'grace'=>'Grace period in days', 'late'=>'Late fee', 'none'=>'No care',
];
const FA_METHODS = ['cash'=>'Cash','upi'=>'UPI','bank_transfer'=>'Bank transfer','card'=>'Card','cheque'=>'Cheque','cofee'=>'CoFee'];

// Keep original payment codes and source data for reconciliation.
function fa_payment_method(string $method): string {
    if (strcasecmp(trim($method),'cofee')===0) return 'Online payment';
    return preg_replace('/^Offline via /i','',$method);
}
function fa_event_label(string $description): string {
    return preg_replace('/ · CoFee$/i',' · Online payment',$description);
}
function fa_check(bool $ok, string $message): void {
    if (!$ok) throw new DomainException($message);
}
function fa_date(string $s): DateTimeImmutable {
    $day = DateTimeImmutable::createFromFormat('!Y-m-d', $s);
    fa_check($day && $day->format('Y-m-d') === $s && $s >= '2000-01-01' && $s <= '2100-12-31', 'Choose a valid date.');
    return $day;
}
function fa_day(string $date, string $change): string {
    return fa_date($date)->modify($change)->format('Y-m-d');
}
// Annual tuition ends with the teaching term. An April or May advance
// can pay for June. Joining validity and annual resource renewals are separate.
function fa_annual_tuition_dates(string $start): array {
    $year=(int)substr($start,0,4);
    $month=(int)substr($start,5,2);
    if ($month<=3) $year--;
    $from=max($start,$year.'-06-01');
    $through=($year+1).'-03-31';
    $renewal=($year+1).'-06-01';
    return compact('from','through','renewal');
}
function fa_short(string $s): string { return fa_date($s)->format('j M Y'); }
function fa_amount(string $s): int {
    fa_check((bool)preg_match('/^\d{1,8}(?:\.\d{1,2})?$/D', $s), 'Enter an amount with up to two decimal places.');
    [$whole,$part] = array_pad(explode('.', $s), 2, '');
    return (int)$whole * 100 + (int)str_pad($part, 2, '0');
}
function fa_decimal(int $p): string { return number_format($p / 100, 2, '.', ''); }
function fa_rupees(int $p): string {
    $rupees=(string)intdiv(abs($p),100);
    $grouped=preg_replace('/(?<=\d)(?=(?:\d{2})*\d{3}$)/',',',$rupees);
    return ($p<0?'−':'').'₹'.$grouped.($p%100?sprintf('.%02d',abs($p%100)):'');
}
function fa_money_input(array $in, string $key): int {
    return fa_amount(trim((string)($in[$key] ?? '')));
}
function fa_care_options(string $pack): array {
    return $pack === 'school' ? ['none','early','mid','full'] : ['after','evening','none'];
}
function fa_closed(string $day, array $closures): string {
    $d = fa_date($day);
    if ($d->format('N') === '7') return 'Sunday';
    if ($d->format('N') === '6' && (int)$d->format('j') >= 8 && (int)$d->format('j') <= 14) return 'Second Saturday';
    return $closures[$day] ?? '';
}
function fa_care_at(array $a, string $date): string {
    $a=fp_at($a,$date);
    if ($date < $a['start']) return 'none';
    $care = $a['care'];
    foreach ($a['changes'] as $on=>$code) if ($on <= $date) $care = $code;
    return $care;
}
function fa_charge(string $name, string $on, int $amount, string $detail, int $grace, string $through = ''): array {
    return ['label'=>$name, 'on'=>$on, 'amount'=>$amount, 'detail'=>$detail,
            'until'=>fa_day($on,"+$grace days"), 'through'=>$through];
}

// Add up all segments before rounding, including multiple changes in one month.
function fa_care_month(array $a, string $month): array {
    $a=fp_at($a,$month);
    $start = max($month, $a['start']);
    $count = (int)fa_date($month)->format('t');
    $end = substr($month,0,8).$count;
    $periods = [$start=>fa_care_at($a,$start)];
    foreach ($a['changes'] as $on=>$code) if ($on > $start && $on <= $end) $periods[$on] = $code;
    $dates = array_keys($periods);
    $value = 0;
    $detail = [];
    foreach ($dates as $i=>$on) {
        $code = $periods[$on];
        $from = (int)substr($on,-2);
        $to = isset($dates[$i+1]) ? (int)substr($dates[$i+1],-2)-1 : $count;
        $rate = $a['rates'][$code] ?? 0;
        $value += $rate * ($to-$from+1);
        $detail[] = "{$from}–{$to} " . FA_LABELS[$code] . ' @ ' . fa_rupees(100*$rate) . '/mo';
    }
    $title = count($dates)>1 ? 'Care · split month' : FA_LABELS[$periods[$start]];
    return fa_charge($title.' · '.fa_date($month)->format('M Y'), $start, (int)round($value/$count)*100, implode(' + ', $detail), $a['rates']['grace']);
}

function fa_legacy_schedule(array $a, string $through): array {
    $start = $a['start'];
    $r = $a['rates'];
    $first = substr($start,0,7).'-01';
    $out = [];
    $school = $a['pack'] === 'school';
    $grace = $r['grace'];
    if ($a['joining']) {
        foreach ($school ? ['admission','kit'] : ['registration'] as $code) {
            $amount = $code === 'admission' ? $a['admission'] : $r[$code]*100;
            $out[$code] = fa_charge(FA_LABELS[$code], $start, $amount, $code === 'admission' ? $a['reason'] : 'On joining', $grace);
        }
    }
    $step = $a['frequency'] === 'quarter' ? 3 : 1;
    for ($i=0, $m=fa_date($first); $m->format('Y-m-d') <= $through; $i++, $m=$m->modify('+1 month')) {
        $ym = $m->format('Y-m');
        $day = $ym.'-01';
        $on = max($start,$day);
        $days = (int)$m->format('t');
        $n = $days - (int)substr($on,-2) + 1;
        if ($school && $i % $step === 0) {
            $rate = $r[$a['frequency']];
            $last = $m->modify("+$step months -1 day");
            $title = 'School fee · '.$m->format($m->format('Y')===$last->format('Y')?'M':'M Y').($step === 3 ? '–'.$last->format('M') : '').' '.$last->format('Y');
            $part = $n === $days ? '' : "$n of $days days in ".$m->format('M').($step === 3 ? ' + 2 full months' : '');
            $out["school-$ym"] = fa_charge($title,$on,(int)round($rate*($step-1+$n/$days)/$step)*100,$part,$grace,$last->format('Y-m-d'));
        }
        if ($a['ukg']) $out["ukg-$ym"] = fa_charge('UKG readiness · '.$m->format('M Y'),$on,(int)round($r['ukg']*$n/$days)*100,"$n of $days days",$grace);
        if ($school && $i % 12 === 0 && ($i || $a['joining'])) {
            $anniv = $ym.'-'.sprintf('%02d',min((int)substr($start,-2),$days));
            $out["renewal-$ym"] = fa_charge('Annual resource renewal',$anniv,$r['renewal']*100,'Yearly on joining date',$grace);
        }
        $care = fa_care_month($a,$day);
        if ($care['amount'] || str_contains($care['label'],'split month')) $out["care-$ym"] = $care;
    }
    foreach ($a['days'] as $day=>$booking) {
        $on = $booking['walkin'] ? $day : fa_day($day,'-1 day');
        $out['day-'.$day] = fa_charge(fa_date($day)->format('D j M Y').' · '.FA_LABELS[$booking['kind']],$on,
            $r[$booking['kind']]*100,$booking['walkin']?'Unbooked arrival':'Booked in advance',$booking['walkin']?$grace:0);
    }
    return $out;
}

function fa_recurring(string $key,array $row): bool {
    return $row['recurring']??(preg_match('/^(school|care|ukg)-/',$key)===1);
}

// A projection is read-only. Only an explicit action posts invoices to the ledger.
function fa_bill(array $a, string $today, array $ledger): array {
    $end = fa_day(substr(max($today,$a['anchor']??$a['start']),0,7).'-01','+4 months -1 day');
    $rows = fa_schedule($a,$end);
    foreach ($ledger as $key=>$item) {
        if (isset($rows[$key])) continue;
        if (str_starts_with($key,'care-')) {
            $rows[$key] = fa_care_month($a,substr($key,5).'-01');
        } else {
            $rows[$key] = fa_charge($item['title'],$item['issue_date'],fa_amount($item['amount']),$item['notes'] ?? '',0);
        }
    }
    fa_apply_exceptions($a,$rows);
    $byDate = static fn($l,$r)=>strcmp($l['on'],$r['on']);
    uasort($rows,$byDate);
    $credits = $moves = [];
    $paid = $due = $soon = $pending = 0;
    $through = '';
    $gap = false;
    foreach ($rows as $key=>$row) {
        $p = (int)round(100*(float)($ledger[$key]['paid'] ?? 0));
        $paid += $p;
        $left = $row['amount']-$p;
        $applied = 0;
        foreach ($credits as $source=>$value) {
            if ($left <= 0) break;
            if (!$value || substr($row['on'],0,7) <= substr($rows[$source]['on'],0,7)) continue;
            $use = min($value,$left);
            $moves[] = [$source,$key,$use];
            $applied += $use;
            $left -= $use;
            $credits[$source] -= $use;
        }
        if ($left < 0) $credits[$key] = -$left;
        $rows[$key] += ['paid'=>$p,'left'=>max(0,$left),'credit'=>$applied,'issued'=>isset($ledger[$key])];
        if ($row['through']) {
            if ($left > 0) $gap = true;
            if (!$gap) $through = $row['through'];
        }
        $policy=fp_at($a,$row['on']);
        if ($left <= 0 || $row['until'] >= $today || $row['until'] < $a['activated']
            || !fa_recurring($key,$row) || !$policy['rates']['late']) continue;
        $ym = substr($row['on'],0,7);
        $late = 'late-'.$ym;
        if (!isset($rows[$late])) {
            $rows[$late] = fa_charge('Late fee · '.fa_date($row['on'])->format('M Y'),fa_day($row['until'],'+1 day'),
                100*$policy['rates']['late'],'Once per month after grace',0) +
                ['paid'=>0,'left'=>100*$policy['rates']['late'],'credit'=>0,'issued'=>false];
        }
    }
    uasort($rows,$byDate);
    foreach ($rows as $row) {
        if ($row['on'] <= $today) {
            $due += $row['left'];
            if (!$row['issued'] && $row['amount']) $pending++;
        } elseif ($row['on'] <= $end) $soon += $row['left'];
    }
    return compact('rows','due','soon','paid','through','pending','moves','credits','end');
}

function fa_balance_credit(array $bill): int {
    return array_sum($bill['credits'])+array_sum(array_column($bill['moves'],2));
}
