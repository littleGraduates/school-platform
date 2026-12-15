<?php
/**
 * money.php — the "Money in one place" overview (Phase 4 of the UX roadmap).
 *
 * Recorded fee payments, open balances and recorded expenses, with an
 * admin-only comparison by calendar month. Expense totals are not cash paid.
 *
 * Read-only rollup with deep links into the existing pages; the source
 * of truth stays where it was (per-child Fees tab, Expenses module).
 *
 * Access: admins, or anyone holding the fees, students OR expenses module.
 */
declare(strict_types=1);

require_once __DIR__ . '/includes/auth.php';
require_once __DIR__ . '/includes/functions.php';

require_once __DIR__.'/includes/fee_summary.php';
require_once __DIR__.'/includes/fees.php';
require_once __DIR__.'/includes/money_summary.php';
$user = require_login();
$canFees     = $user['role'] === 'admin' || user_has_module($user, 'fees') || user_has_module($user, 'students');
$canExpenses = $user['role'] === 'admin' || user_has_module($user, 'expenses');
if (!$canFees && !$canExpenses) {
    http_response_code(403);
    echo 'Forbidden — the Money overview needs the fees, students, or expenses module.';
    exit;
}

$isMoneyAdmin = $user['role'] === 'admin';
// Each destination retains its own existing module gate.
$canChildFees = $isMoneyAdmin || user_has_module($user, 'students');
$canFeeTools = $isMoneyAdmin || user_has_module($user, 'fees');
$today=date('Y-m-d');
$fy=cf_start($today);
$yearView=($_GET['period']??'')==='year';
$monthStart=substr($today,0,7).'-01';
$from=$yearView?$fy:$monthStart;
$monthLabel=$yearView?'Financial year to date':fa_date($today)->format('F Y');
$ledgerOnly=($_GET['source']??'')==='school';
$report=null;
$nextRequests=$overlap=$feeMonths=$expenseMonths=[];
$collected=$nPayments=$refunds=0;
$collectionsAvailable=false;
$dues=[]; $duesTotal=0; $duesAvailable=false;
$hasSchoolData=false;
if ($canFees) {
    try {
        if ($isMoneyAdmin) {
            $children=array_column(fee_student_options(),null,'id');
            $scope=cf_collection_scope(app_setting('cofee_branch_name','The Little Graduates'));
            $report=cf_previous(db(),$scope,$fy);
            $local=fi_school_rows(db(),$children,$fy,$today);
            $historyData=fi_history($local,$report,$children,$today);
            $feeMonths=fi_months($ledgerOnly?$local:$historyData['rows']);
            $overlap=array_filter($historyData['overlap'],static fn($r)=>$r['paid']>=$from);
            if ($report) $nextRequests=cf_next_requests(array_intersect_key(cf_by_student($report),$children),$today,$report['end']);
            foreach ($feeMonths as $ym=>$month) {
                if ($ym.'-01'<$from) continue;
                $collected+=$month['total'];
                $nPayments+=$month['payments'];
                $refunds+=$month['refunds'];
            }
        } else {
            $row=fa_collections($from,fa_day($today,'+1 day'));
            $collected=(int)round((float)$row['collected']*100);
            $nPayments=(int)$row['payments'];
        }
        $collectionsAvailable=true;
    } catch (Throwable $e) { error_log('Money collections unavailable: '.get_class($e)); }
    try {
        $positions=fa_positions(db(),$today,isset($children)?array_keys($children):null);
        $hasSchoolData=(bool)$positions;
        $dues=array_filter($positions,static fn($r)=>$r['due']>0);
        usort($dues,static fn($l,$r)=>$r['due']<=>$l['due']);
        $duesTotal=array_sum(array_column($dues,'due'));
        $duesAvailable=true;
    } catch (Throwable $e) { error_log('Money balances unavailable: '.get_class($e)); }
}
$expMonth=$expPending=$expPendingSum=0;
$expensesAvailable=false;
if ($canExpenses) {
    try {
        $expenses=money_expenses(db(),$fy,$today,$isMoneyAdmin?null:(int)$user['id']);
        $expenseMonths=$expenses['months'];
        $expMonth=$yearView?array_sum($expenseMonths):($expenseMonths[substr($today,0,7)]??0);
        $expPending=$expenses['count'];
        $expPendingSum=$expenses['pending'];
        $expensesAvailable=true;
    } catch (Throwable $e) { error_log('Money expenses unavailable: '.get_class($e)); }
}
$history=[];
$historyFeesAvailable=$collectionsAvailable;
$historyExpensesAvailable=$expensesAvailable;
$historyMax=0;
$historyHasNegative=false;
$breakdown='/fees/?view=breakdown&source='.($ledgerOnly?'school':'history');
$periodQuery='&period='.($yearView?'year':'month');
$nextDate=array_key_first($nextRequests);
if ($isMoneyAdmin) {
    for ($date=fa_date($fy);$date->format('Y-m-d')<=$today;$date=$date->modify('+1 month')) {
        $ym=$date->format('Y-m');
        $fees=$collectionsAvailable?($feeMonths[$ym]['total']??0):null;
        $cost=$expensesAvailable?($expenseMonths[$ym]??0):null;
        $history[$ym]=['label'=>$date->format('M'),'full_label'=>$date->format('F Y'),'fees'=>$fees,'expenses'=>$cost];
        $historyMax=max($historyMax,abs($fees??0),abs($cost??0));
        $historyHasNegative=$historyHasNegative || $fees<0 || $cost<0;
    }
}
header('Cache-Control: private, no-store');

$pageTitle = 'Money';
$bodyClass = 'page-money-overview';
require __DIR__ . '/includes/header.php';
?>

<div class="money-overview">
    <div class="money-heading">
        <div><h1>Money</h1><p><?= e($monthLabel) ?> · <?= fa_short($from) ?> – <?= fa_short($today) ?></p></div>
        <div class="money-actions">
            <details class="money-tools">
                <summary class="btn">More tools <span aria-hidden="true">⌄</span></summary>
                <nav aria-label="Money tools">
                    <?php if ($canChildFees): ?><a href="/students/fees_report.php">Fees report</a><?php endif; ?>
                    <?php if ($canFeeTools): ?><a href="/fees/index.php">Fees</a><?php endif; ?>
                    <?php if ($canFees): ?><a href="/fees_calculator.php">Fee calculator</a><?php endif; ?>
                    <?php if ($canExpenses): ?>
                        <a href="/expenses/index.php"><?= $isMoneyAdmin ? 'All expenses' : 'My expenses' ?></a>
                        <a href="/expenses/edit.php">Add expense</a>
                    <?php endif; ?>
                </nav>
            </details>
            <?php if ($canChildFees && $canFeeTools): ?>
                <a class="btn btn-primary" href="/fees/?view=collect">Collect payment</a>
            <?php elseif ($canChildFees): ?>
                <a class="btn btn-primary" href="/students/fees_report.php">Manage child fees</a>
            <?php elseif ($canFeeTools): ?>
                <a class="btn btn-primary" href="/fees/index.php">Open fees</a>
            <?php elseif ($canExpenses): ?>
                <a class="btn btn-primary" href="/expenses/edit.php">+ Add expense</a>
            <?php endif; ?>
        </div>
    </div>

    <nav class="money-actions" aria-label="Reporting period">
        <a class="btn <?= !$yearView?'btn-primary':'' ?>" href="?period=month<?= $ledgerOnly?'&amp;source=school':'' ?>">This month</a>
        <a class="btn <?= $yearView?'btn-primary':'' ?>" href="?period=year<?= $ledgerOnly?'&amp;source=school':'' ?>">Financial year</a>
        <?php if ($report): ?>
        <a class="money-text-link" href="<?= e('?source='.($ledgerOnly?'history':'school').$periodQuery) ?>"><?= $ledgerOnly?'Show payment history':'Compare school ledger' ?> →</a>
        <?php endif; ?>
    </nav>
    <section class="money-kpis" aria-label="Money summary" aria-describedby="money-summary-scope">
        <?php if ($canFees): ?>
            <div class="money-kpi money-kpi-payments" data-money-kpi="payments">
                <h2><?= $ledgerOnly || !$report?'School ledger · net fees':'Fees received' ?></h2>
                <strong><?= $collectionsAvailable ? fa_rupees($collected) : 'Unavailable' ?></strong>
                <?php if ($collectionsAvailable): ?><p><?= $nPayments ?> <?= $nPayments===1?'payment':'payments' ?><?= $refunds?' · '.$refunds.' refunds':'' ?></p>
                <?php if ($isMoneyAdmin): ?><a class="money-text-link" href="<?= e($breakdown.($yearView?'':'&month='.substr($today,0,7))) ?>">Fee breakdown →</a><?php endif; endif; ?>
            </div>
            <div class="money-kpi money-kpi-dues" data-money-kpi="dues">
                <h2>School balance now</h2>
                <strong><?= $duesAvailable ? ($hasSchoolData?fa_rupees($duesTotal):'—') : 'Unavailable' ?></strong>
                <p><?= !$hasSchoolData && $duesAvailable?'No active plan or open invoice':($duesAvailable ? count($dues) . ' ' . (count($dues) === 1 ? 'child' : 'children') . ' with open balances' : 'Dues summary could not be loaded') ?></p>
            </div>
        <?php endif; ?>
        <?php if ($canExpenses): ?>
            <div class="money-kpi" data-money-kpi="expenses">
                <h2>Approved costs</h2>
                <strong><?= $expensesAvailable ? fa_rupees($expMonth) : 'Unavailable' ?></strong>
                <p><?= $isMoneyAdmin?'School':'Your expenses' ?> · approved or reimbursed</p>
            </div>
            <div class="money-kpi" data-money-kpi="review">
                <h2>Awaiting review</h2>
                <strong><?= $expensesAvailable ? fa_rupees($expPendingSum) : 'Unavailable' ?></strong>
                <p><?= $expensesAvailable ? $expPending . ' submitted expense' . ($expPending === 1 ? '' : 's') . ' · through today' : 'Expense summary could not be loaded' ?></p>
                <?php if ($isMoneyAdmin && $expensesAvailable && $expPending > 0): ?><a class="money-text-link" href="/expenses/index.php?status=submitted">Review expenses <span aria-hidden="true">→</span></a><?php endif; ?>
            </div>
        <?php endif; ?>
    </section>
    <div id="money-summary-scope" class="money-scope">
    <?php if ($canFees): ?>
        <?php if (!$collectionsAvailable): ?>Payment records are unavailable.<?php elseif ($report && !$ledgerOnly): ?>
        Payment history through <?= fa_short($historyData['through']) ?>. Later receipts come from the school ledger.
        <?php if ($overlap): ?>
        <a class="money-text-link" href="<?= e('?source=school'.$periodQuery) ?>"><?= count($overlap) ?> ledger entries (<?= fa_rupees(array_sum(array_column($overlap,'amount'))) ?> net) in the same reporting window are shown separately to prevent double counting. Review →</a>
        <?php endif; ?>
        <?php else: ?>School ledger receipts only.<?php endif; ?>
    <?php endif; ?>
    <?php if ($canExpenses): ?>Costs use the expense date. Submitted expenses appear separately. Rejected expenses are excluded.<?php endif; ?>
    </div>

    <div class="money-layout<?= !$isMoneyAdmin ? ' money-layout-single' : '' ?>">
        <?php if ($canFees): ?>
            <section class="money-panel money-dues" aria-labelledby="money-dues-title">
                <div class="money-section-heading">
                    <div><h2 id="money-dues-title">School balances</h2><p>Scheduled dues and separate open invoices as of today</p></div>
                    <?php if ($canChildFees): ?><a class="money-text-link" href="/students/fees_report.php">Fees report <span aria-hidden="true">→</span></a><?php endif; ?>
                </div>
                <?php if ($nextDate): ?>
                <details class="money-history-values">
                    <summary>Next request · <?= fa_short($nextDate) ?> · <?= count($nextRequests[$nextDate]) ?> children · <?= fa_rupees(array_sum($nextRequests[$nextDate])) ?></summary>
                    <p class="money-scope">Upcoming requests are separate from school balances.</p>
                    <table class="money-history-table">
                        <thead><tr><th scope="col">Child</th><th scope="col">Request</th><th scope="col">Statement</th></tr></thead>
                        <tbody><?php foreach ($nextRequests[$nextDate] as $childId=>$requestAmount): ?>
                        <tr><th scope="row"><a href="/fees/?view=account&amp;student_id=<?= (int)$childId ?>"><?= e(fa_name($children[$childId])) ?></a></th>
                        <td><?= fa_rupees($requestAmount) ?></td><td><a href="/fees/?view=families&amp;family=<?= (int)$childId ?>">Family →</a></td></tr>
                        <?php endforeach; ?></tbody>
                    </table>
                    <a class="money-text-link" href="/fees/?view=children&amp;filter=upcoming">All upcoming requests →</a>
                </details>
                <?php endif; ?>
                <?php if (!$duesAvailable): ?>
                    <p class="money-empty">The dues summary is unavailable. Try again shortly.</p>
                <?php elseif (!$dues): ?>
                    <div class="money-empty"><strong>No open school balances</strong><p><?= $hasSchoolData?'No charges due today.':'Payment history alone does not establish what a family owes.' ?></p></div>
                <?php else: ?>
                    <table class="money-dues-table">
                        <caption class="sr-only">Outstanding amounts by child, highest balance first. The split shows amounts from plans and separate invoices.</caption>
                        <thead><tr><th scope="col">Child</th><th scope="col">Due by source</th><th scope="col">Due</th><?php if ($canChildFees): ?><th scope="col"><span class="sr-only">Actions</span></th><?php endif; ?></tr></thead>
                        <tbody>
                            <?php foreach ($dues as $d):
                                $full = trim($d['first_name'] . ' ' . $d['last_name']);
                                $due = $d['due'];
                            ?>
                                <tr data-student-id="<?= (int)$d['student_id'] ?>">
                                    <th scope="row" class="money-child">
                                        <?php if ($canChildFees): ?><a href="/students/view.php?id=<?= (int)$d['student_id'] ?>"><?= e($full) ?></a><?php else: ?><strong><?= e($full) ?></strong><?php endif; ?>
                                        <span class="<?= e(grade_badge_class($d['grade'])) ?>"><?= e($d['grade']) ?></span>
                                    </th>
                                    <td class="money-invoice-totals"><span>Plan <b><?= fa_rupees($d['planDue']) ?></b></span><span>Other <b><?= fa_rupees($d['legacy']) ?></b></span></td>
                                    <td class="money-due-value"><span class="money-mobile-label">Due</span><strong><?= fa_rupees($due) ?></strong></td>
                                    <?php if ($canChildFees): ?><td class="money-child-action"><a class="btn" href="<?= e(fa_destination((int)$d['student_id'],$user,$d['account'])) ?>">Open fees<span class="sr-only"> for <?= e($full) ?></span> <span aria-hidden="true">→</span></a></td><?php endif; ?>
                                </tr>
                            <?php endforeach; ?>
                        </tbody>
                    </table>
                <?php endif; ?>
            </section>
        <?php endif; ?>

        <?php if ($isMoneyAdmin): ?>
            <section class="money-panel money-history" aria-labelledby="money-history-title">
                <div class="money-section-heading"><div><h2 id="money-history-title">Financial year to date</h2><p><?= fa_short($fy) ?> – <?= fa_short($today) ?></p></div></div>
                <?php if ($historyFeesAvailable || $historyExpensesAvailable): ?>
                    <div class="money-chart<?= $historyHasNegative ? ' money-chart-signed' : '' ?>" aria-hidden="true">
                        <?php foreach ($history as $period): ?>
                            <div class="money-chart-month"><div class="money-chart-bars">
                                <?php foreach (['fees', 'expenses'] as $series):
                                    $value = $period[$series];
                                    $height = $value !== null && $historyMax > 0 ? (abs($value) / $historyMax) * ($historyHasNegative ? 50 : 100) : 0;
                                ?>
                                    <div class="money-chart-track"><span class="money-chart-bar money-chart-<?= $series ?><?= $value !== null && $value < 0 ? ' money-chart-negative' : '' ?>" style="height:<?= number_format($height, 4, '.', '') ?>%"></span></div>
                                <?php endforeach; ?>
                            </div><span><?= e($period['label']) ?></span></div>
                        <?php endforeach; ?>
                    </div>
                    <div class="money-chart-legend"><span><i class="money-legend-fees" aria-hidden="true"></i>Fee payments<?= !$historyFeesAvailable ? ' · unavailable' : '' ?></span><span><i class="money-legend-expenses" aria-hidden="true"></i>Approved costs<?= !$historyExpensesAvailable ? ' · unavailable' : '' ?></span></div>
                    <?php if ($historyHasNegative): ?><p class="money-scope">Negative totals appear below the zero line.</p><?php endif; ?>
                <?php else: ?><p class="money-empty">The monthly comparison is unavailable. Try again shortly.</p><?php endif; ?>
                <details class="money-history-values" open>
                    <summary>Monthly amounts</summary>
                    <table class="money-history-table">
                        <caption class="sr-only">Exact recorded totals for each calendar month in Indian rupees</caption>
                        <thead><tr><th scope="col">Month</th><th scope="col">Fee payments</th><th scope="col">Approved costs</th></tr></thead>
                        <tbody><?php foreach ($history as $key => $period): ?><tr data-month="<?= e($key) ?>"><th scope="row"><a class="money-text-link" href="<?= e($breakdown.'&month='.$key) ?>"><?= e($period['full_label']) ?></a></th><td><?= $period['fees'] !== null ? fa_rupees($period['fees']) : 'Unavailable' ?></td><td><?= $period['expenses'] !== null ? fa_rupees($period['expenses']) : 'Unavailable' ?></td></tr><?php endforeach; ?></tbody>
                    </table>
                </details>
                <p class="money-scope">Choose a month to review payments by category. Totals include entries through today.</p>
                <a class="money-text-link" href="/expenses/index.php">View expense records <span aria-hidden="true">→</span></a>
            </section>
        <?php elseif ($canExpenses && !$canFees): ?>
            <section class="money-panel money-expense-shortcut" aria-labelledby="money-expense-title"><h2 id="money-expense-title">Your expense records</h2><p>Open your submissions to view receipts, review status and reimbursements.</p><a class="btn" href="/expenses/index.php">View my expenses <span aria-hidden="true">→</span></a></section>
        <?php endif; ?>
    </div>
</div>

<?php require __DIR__ . '/includes/footer.php'; ?>
