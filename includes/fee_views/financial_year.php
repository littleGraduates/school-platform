<?php
declare(strict_types=1);

function fa_school_start(array $students): ?string {
    foreach ($students as $entry) foreach ($entry['schedules']??[] as $schedule) {
        if ($schedule['term']) return $schedule['term'];
    }
    return null;
}

function fa_year_label(array $report,?string $term): string {
    $end=fa_day($report['start'],'+1 year -1 day');
    return 'Financial year · '.fa_short($report['start']).' – '.fa_short($end).
        ($term?' · School starts '.fa_date($term)->format('F Y'):'');
}

function fa_rate_label(array $s): string {
    if (isset($s['annualReceipts'])) return 'Annual · '.fa_rupees($s['fee']).' paid in full';
    $rate=trim(ucfirst($s['cycle']).($s['fee']?' · '.fa_rupees($s['fee']):''));
    if (!$rate) return 'Rate unconfirmed';
    return $rate.($s['basis']==='observed'?' (observed)':'');
}

function fa_request_label(array $s,string $today,string $asOf): string {
    if (isset($s['renewal'])) return 'Renewal review · '.fa_date($s['renewal'])->format('M Y');
    if ($s['asOf']!==$asOf) return 'Refresh schedule · '.fa_short($s['asOf']);
    if ($s['next']) return ($s['request']<$today?'Past request · ':'Request · ').fa_short($s['request']).' · '.fa_rupees($s['next']);
    if ($s['review']) return ($s['estimate']?'Estimate · ':'Review · ').fa_date($s['review'])->format('M Y').
        ($s['estimate']?' · '.fa_rupees($s['estimate']):'');
    return $s['cycle']==='occasional'?'As used':'No next request listed';
}

function fa_raised_amount(array $summary): string {
    if (!$summary['unknown']) return fa_rupees($summary['total']);
    return ($summary['total']?fa_rupees($summary['total']).' + ':'').$summary['unknown'].' to verify';
}

function fa_raised_label(string $group,array $item): string {
    $name=match($group) {
        CF_GROUPS['yearly']=>'Tuition', CF_GROUPS['aftercare']=>'Aftercare', default=>'Joining'
    };
    return $name.($item['count']>1?' · '.$item['count'].' requests':'').
        ($item['notes']?' · '.implode(' / ',$item['notes']):'');
}

function fa_raised_lines(array $child,string $end): void {
    foreach ($child['raised']??[] as $group=>$item) {
        fa_line('Pending · '.fa_raised_label($group,$item),$item['amount']===null?'Check amount':fa_rupees($item['amount']),
            'Raised and unpaid as of '.fa_short($end),'amber');
    }
}

function fa_year_account(array $report,array $child,string $today): void {
    $schedules=$child['schedules']??[];
    $term=$schedules[CF_GROUPS['yearly']]['term']??$schedules[CF_GROUPS['aftercare']]['term']??null;
?>
<section class="fa-card">
<h2>Fees and upcoming payments</h2>
<small><?= e(fa_year_label($report,$term)) ?></small>
<?php fa_raised_lines($child,$report['end']);
foreach ($schedules as $group=>$s):
    $coverage=$s['through']?'Paid period · '.fa_short($s['from']).' – '.fa_short($s['through']):'';
    fa_line($group,fa_rate_label($s),$coverage);
    fa_line('Next payment',fa_request_label($s,$today,$report['end']),
        $s['pending'] && !isset($child['raised'][$group])?'Plan balance · '.fa_rupees($s['pending']).' · May include future instalments.':'');
endforeach;
if (!$schedules): ?><p>Fee and next payment unconfirmed.</p><?php endif; ?>
<?php foreach ($child['joiningTuition']??[] as $months=>$amount) {
    fa_line([1=>'Monthly',3=>'Quarterly',12=>'Annual'][$months].' tuition at joining',fa_rupees($amount),
        'Already included in payments received','green');
}
fa_line('Received through '.fa_short($report['end']),fa_rupees($child['received']),$child['payments'].' payments');
foreach ($child['methods']??[] as $method=>$amount) fa_line(fa_payment_method((string)$method),fa_rupees($amount)); ?>
<small>Requests show when payment is expected. Estimates and reviews do not create charges.</small>
</section>
<?php }

function fa_year_row(array $student,?array $linked,array $report,array $position,string $today,string $destination,string $filters,?string $familyName=null,?array $prepaid=null,?array $allocation=null): void {
    $schedules=$linked['schedules']??[];
    if (!empty($linked['raised'])) $filters.=' pending';
    $methods=array_map(static fn($m)=>fa_payment_method((string)$m),array_keys($linked['methods']??[]));
    $grades=[$student['grade'],$student['admission_number']];
    $search=[$student['parent_phone'],$student['parent_name'],...($linked['labels']??[])];
    foreach ($schedules as $s) {
        if ($s['asOf']===$report['end'] && $s['request']>=$today && $s['next']) $filters.=' upcoming';
        if ($s['cycle']) $filters.=' '.$s['cycle'];
    }
?>
<a class="fa-child fa-year-row" data-filter-values="<?= e($filters) ?>" data-search="<?= e(implode(' ',$search)) ?>" href="<?= e($destination) ?>">
<span><?= e(fa_name($student)) ?><small><?= e(implode(' · ',array_filter($grades))) ?></small>
<?php if ($prepaid): ?><small class="green">Tuition prepaid through <?= fa_short($prepaid['through']) ?></small><?php endif; ?>
<?php if ($familyName): ?><small class="amber">Shared with <?= e($familyName) ?> · <?= ($allocation['pending']??true)?'awaiting allocation':'allocated' ?></small><?php endif; ?>
<?php if ($position['account']??false): ?><small>School plan · <?= fa_rupees($position['soon']) ?> upcoming</small><?php endif; ?>
<?php if (!empty($position['due'])): ?><small class="amber">School due · <?= fa_rupees($position['due']) ?></small><?php endif; ?></span>
<span><small class="fa-mobile-label">Fee</small>
<?php if (!$schedules): ?>Unconfirmed<?php endif; ?>
<?php foreach ($schedules as $group=>$s): ?>
<span><?= $group===CF_GROUPS['aftercare']?'Care · ':'' ?><?= e(fa_rate_label($s)) ?></span>
<?php if ($s['through']): ?><small>Covered <?= fa_date($s['from'])->format('M Y') ?> – <?= fa_date($s['through'])->format('M Y') ?></small><?php endif; ?>
<?php endforeach; ?></span>
<span><small class="fa-mobile-label">Received</small>
<?php if ($allocation): ?>
<?= fa_rupees($allocation['shares'][$student['id']]) ?> assigned
<small><?= fa_rupees($allocation['paid']) ?> family total</small>
<?php else: ?>
<?= $linked?fa_rupees($linked['received']):($familyName?'Check family':'No payment history') ?>
<?php endif; ?>
<?php if ($linked): ?><small><?= $linked['payments'] ?> payments · <?= e(implode(' / ',$methods)) ?></small><?php endif; ?></span>
<span><small class="fa-mobile-label">Pending and upcoming</small>
<?php foreach ($linked['raised']??[] as $group=>$item): ?>
<small class="amber"><b>Pending · <?= $item['amount']===null?'Check amount':fa_rupees($item['amount']) ?></b> · <?= e(fa_raised_label($group,$item)) ?></small>
<?php endforeach; ?>
<?php if (!$schedules): ?>Unconfirmed<?php endif; ?>
<?php foreach ($schedules as $group=>$s): ?>
<span><?= $group===CF_GROUPS['aftercare']?'Care · ':'' ?><?= e(fa_request_label($s,$today,$report['end'])) ?></span>

<?php endforeach; ?></span>
</a>
<?php }
