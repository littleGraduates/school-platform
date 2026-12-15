<?php
declare(strict_types=1);
require_once __DIR__.'/../includes/auth.php';
require_once __DIR__.'/../includes/functions.php';
require_once __DIR__.'/../includes/fees.php';
require_once __DIR__.'/../includes/fee_accounts.php';
require_once __DIR__.'/../includes/fee_views/helpers.php';
require_once __DIR__.'/../includes/student_tabs.php';

$user=require_module('fees');
if (!user_has_module($user,'students')) redirect('/fees/tools.php');
header('Cache-Control: private, no-store');
$admin=$user['role']==='admin';
$canArrive=user_has_module($user,'daycare');
$today=date('Y-m-d');
$view=$_GET['view']??'today';
$insights=in_array($view,['families','breakdown','invoices'],true);
if ($insights && !$admin) { http_response_code(403); exit('Administrator access required.'); }
if ($view==='invoices') {
    require_once __DIR__.'/../includes/fee_batches.php';
    $_SESSION['invoice_review']??=bin2hex(random_bytes(32));
}
$sid=$insights?0:(int)($_GET['student_id']??0);
$children=array_column(fee_student_options(),null,'id');
$student=$children[$sid]??null;
$record=$student?fa_query('SELECT * FROM fee_accounts WHERE student_id=?',[$sid])->fetch():null;
$active=!empty($record['active']);
$revision=(int)($record['revision']??0);
$a=$record?fa_decode($record['arrangement']):null;
$ledger=$active?fa_ledger($sid):[];
$bill=$active?fa_bill($a,$today,$ledger):null;

if ($_SERVER['REQUEST_METHOD']==='POST') {
    csrf_check();
    $preview=isset($_POST['preview']);
    if (($_POST['op']??'')==='arrive' && !$canArrive) { http_response_code(403); exit('Daycare access required.'); }
    try {
        $process=$_POST['process']??'';
        if ($process==='fee_delivery') {
            fa_check($admin && $view==='invoices','Administrator access required.');
            if (isset($_POST['sample'])) {
                fd_sample($_POST,$user,$today);
                flash_set('ok','Test accepted by the service. Check your personal device or inbox for delivery.');
            } else {
                fd_save($_POST,$user);
                flash_set('ok','Test destinations saved. No messages sent.');
            }
            redirect('?view=invoices&delivery=1#delivery');
        }
        if ($process==='invoices') {
            fa_check($admin && $view==='invoices','Administrator access required.');
            db()->beginTransaction();
            $n=fb_apply($_POST,$user,$today,$_SESSION['invoice_review']);
            db()->commit();
            $done=['generate'=>'drafts generated','schedule'=>'invoices scheduled for automatic issue','pause'=>'schedules paused','cancel'=>'drafts cancelled','issue'=>'invoices issued'][$_POST['batch_action']];
            flash_set('ok',"$n $done. No payments collected or messages sent.");
            redirect('?view=invoices&mode=saved'.(isset($_GET['child'])?'&child='.(int)$_GET['child']:''));
        }
        if ($process==='family') {
            fa_check($admin && $view==='families','Administrator access required.');
            require_once __DIR__.'/../includes/fee_families.php';
            $scope=cf_collection_scope(app_setting('cofee_branch_name','The Little Graduates'));
            fi_save(db(),$scope,$today,(int)$user['id'],$children,$_POST);
            flash_set('ok','Family reporting updated. Receipts and school balances are unchanged.');
            redirect('?view=families&family='.(int)$_POST['family']);
        }
        if (in_array($process,['period','cofee_period'],true)) {
            fa_check($admin && $student && $sid===(int)($_POST['student_id']??0),'Check the child and permissions.');
            require_once __DIR__.'/../includes/cofee_sync.php';
            cf_set_payment_period(db(),app_setting('cofee_branch_name','The Little Graduates'),$today,(int)$user['id'],$sid,$_POST);
            flash_set('ok','Coverage saved. Receipt and billing dates are unchanged.');
            redirect('?view=payments&student_id='.$sid);
        }
        if ($process==='import') {
            fa_check($admin && isset($_POST['confirm']),'Confirm the import as an administrator.');
            db()->beginTransaction();
            fp_import((int)$user['id']);
            [$url,$message]=['?view=plans','Rate cards imported. Existing agreements are unchanged.'];
        } elseif ($process==='editor') {
            fa_check($admin,'Administrator access required.');
            if ($preview) { fp_preview_rates(fp_definition($_POST)); exit; }
            db()->beginTransaction();
            [$url,$message]=fp_save($_POST,$user,$today);
        } elseif ($process==='assignment') {
            fa_check($student && $sid===(int)$_POST['student_id'] && ($admin || (!$active && !isset($_POST['exception']))),'Check the child and permissions.');
            if ($preview) {
                [$new,$token]=fp_review($_POST,$sid,$today,$record?:null,$ledger);
                fp_bill_preview($new,$active?$a:null,$token);
                exit;
            }
            db()->beginTransaction();
            [$url,$message]=fp_assign($_POST,$user,$today);
        } else {
            fa_check(!in_array($_POST['op']??'',['draft','activate','plan'],true),'Reload the plan manager.');
            if ($preview) {
                fa_check($admin && $student && $active,'Choose an active child.');
                [$new,$before,$after,$refund]=fa_amendment($a,$_POST,$today,$ledger);
                fa_change_preview($new,$before,$after,$refund,$_POST['on']);
                exit;
            }
            if (in_array($_POST['op']??'', ['usage','change','adjust','pay','issue','book'],true)) {
                fa_check($student && $sid===(int)($_POST['student_id']??0),'Choose the child again.');
            }
            db()->beginTransaction();
            [$url,$message]=fa_post($_POST,$user,$today,[]);
        }
        db()->commit();
        flash_set('ok',$message);
        redirect($url);
    } catch (Throwable $ex) {
        if (db()->inTransaction()) db()->rollBack();
        $error=$ex instanceof DomainException?$ex->getMessage():'Could not save. Please review your entries.';
        if (!$ex instanceof DomainException) error_log('Fees: '.$ex->getMessage());
        if ($preview) { http_response_code(422); echo e($error); exit; }
        flash_set('error',$error);
        if ($view==='invoices' && ($process??'')==='fee_delivery') redirect('?view=invoices&delivery=1#delivery');
        if ($view==='families') redirect('?view=families&family='.(int)($_POST['family']??0));
        redirect('?'.http_build_query(['view'=>$view,'student_id'=>$sid]));
    }
}
if (!in_array($view,['today','children','collect','plans','care','account','setup','change','history','payments','families','breakdown','invoices'],true)) $view='today';
if (($view==='change' || ($view==='setup' && $active)) && !$admin) $view='account';
if (!$student && in_array($view,['setup','change','account','payments','history'],true)) $view='children';

$legacy=$student?fa_legacy($sid):null;
$title=['today'=>'Overview','children'=>'Children']
    +($admin?['invoices'=>'Invoices','families'=>'Families','breakdown'=>'Fee breakdown']:[])
    +['collect'=>'Collections','care'=>'Calendar','plans'=>'Fee settings'];
$cfLatest=null;
$cfStudents=$cfCarried=[];
if ($admin && !in_array($view,['plans','invoices'],true)) {
    require_once __DIR__.'/../includes/cofee_sync.php';
    try {
        $scope=cf_collection_scope(app_setting('cofee_branch_name','The Little Graduates'));
        $fy=cf_start($today);
        $cfLatest=cf_previous(db(),$scope,$fy);
        if ($cfLatest) $cfStudents=array_intersect_key(cf_by_student($cfLatest),$children);
        $previous=cf_previous(db(),$scope,fa_day($fy,'-1 year'));
        if ($previous) $cfCarried=cf_prepaid_terms($previous,$children,$today);
        unset($previous);
    } catch (PDOException|JsonException $err) {
        // Optional comparison data must not prevent access to the school ledger.
        error_log('CoFee comparison unavailable in Fees: '.get_class($err));
        $cfLatest=null;
        $cfStudents=$cfCarried=[];
    }
}
$cfOnly=$cfLatest && $view==='children' && in_array($_GET['source']??'',['history','cofee'],true);
$cfFamily=$cfLatest?cf_family_review($cfLatest,$children):[];
$families=$familyState=[];
if ($admin && ($view==='families' || ($cfFamily && (in_array($view,['today','children','breakdown'],true) || isset($cfFamily[$sid]))))) {
    require_once __DIR__.'/../includes/fee_families.php';
    try {
        $familyState=fi_state(db(),$scope,$children,$cfLatest);
        $positions=$view==='families'?fa_positions(db(),$today,array_keys($children)):[];
        $families=fi_families($familyState,$cfLatest?cf_fee_activity($cfLatest,$children)['rows']:[],
            $cfLatest?cf_next_requests($cfStudents,$today,$cfLatest['end']):[],$positions);
    } catch (PDOException $err) {
        error_log('Fee family reporting unavailable: '.$err->getCode());
        $familyState=[];
    }
}
$cfAccount=$student && (isset($cfStudents[$sid]) || isset($cfFamily[$sid]) || isset($cfCarried[$sid]));
$cfHistory=$cfAccount && in_array($view,['account','payments','history'],true);
if ($student && !$active && !$cfHistory && !in_array($view,['today','children','plans'],true)) $view='setup';
if ($cfLatest) {
    require_once __DIR__.'/../includes/fee_views/linked_payments.php';
}
$section=isset($title[$view])?$view:'children';
$pageTitle='Fees · '.($title[$view]??'Child account');
$bodyClass='page-fee-accounts';
require __DIR__.'/../includes/header.php';
?>
<link rel="stylesheet" href="/assets/css/fee-accounts.css?v=<?= filemtime(__DIR__."/../assets/css/fee-accounts.css") ?>">
<script defer src="/assets/js/fee-plans.js?v=<?= filemtime(__DIR__."/../assets/js/fee-plans.js") ?>"></script>
<script defer src="/assets/js/fee-accounts.js?v=<?= filemtime(__DIR__."/../assets/js/fee-accounts.js") ?>"></script>
<div class="fa">
<nav class="fa-nav" aria-label="Fees">
<strong>Fees</strong>
<?php foreach ($title as $key=>$label): ?>
<a href="<?= $key==='reports'?'/students/fees_report.php':'?view='.$key ?>" <?= $section===$key?'aria-current="page"':'' ?> <?= $key==='plans'?'class="fa-settings"':'' ?>><?php if ($key==='plans'): ?><svg aria-hidden="true" width="17" height="17" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><circle cx="12" cy="12" r="3"/><path d="M10 2h4l1 3 2 1 3-.5 2 3.5-2 2v2l2 2-2 3.5-3-.5-2 1-1 3h-4l-1-3-2-1-3 .5-2-3.5 2-2v-2L2 9l2-3.5L7 6l2-1z"/></svg><?php endif; ?><?= $label ?></a>
<?php endforeach; ?>
</nav>
<?php if ($admin && $view==='invoices'): ?>
    <?php require __DIR__.'/../includes/fee_views/invoices.php'; ?>
<?php elseif ($admin && $view==='families'): ?>
    <?php if ($familyState) require __DIR__.'/../includes/fee_views/families.php';
        else echo '<p class="fa-note">Family reporting is unavailable. Please reload after the database update.</p>'; ?>
<?php elseif ($admin && $view==='breakdown'): ?>
    <?php require __DIR__.'/../includes/fee_views/breakdown.php'; ?>
<?php elseif (in_array($view,['today','children','plans'],true) || !$student): ?>
    <?php require __DIR__.'/../includes/fee_views/directory.php'; ?>
<?php else: ?>
<div class="fa-desk">
<?php require __DIR__.'/../includes/fee_views/rail.php'; ?>
<div data-detail>

<div class="fa-head">
    <div class="fa-person"><span class="fa-avatar"><?= e(mb_substr($student['first_name'],0,1).mb_substr($student['last_name'],0,1)) ?></span>
    <div><h1><?= e(fa_name($student)) ?></h1>
    <small><?= e(implode(' · ',array_filter([$student['grade'],$student['admission_number'],$student['parent_name'],$student['parent_phone']]))) ?></small></div></div>
    <div class="fa-actions">
    <?php if ($admin): ?><a class="fa-btn" href="?view=families&amp;family=<?= $sid ?>">Family statement</a><a class="fa-btn" href="?view=invoices&amp;child=<?= $sid ?>">Plan invoices</a><?php endif; ?>
    <?php if ($cfAccount && !$active): ?>
    <?php if ($view==='setup'): ?><a data-desk class="fa-btn" href="?view=account&amp;student_id=<?= $sid ?>">Payment history</a>
    <?php else: ?><a data-desk class="fa-btn" href="?view=setup&amp;student_id=<?= $sid ?>"><?= $record?'Review draft':'Set up billing' ?></a><?php endif; ?>
    <?php endif; ?>
    <?php if ($active && $admin && in_array($view,['account','history','payments'],true)): ?><button type="button" data-open-adjust>Adjust fees</button><?php endif; ?>
    <?php if ($active): ?>
        <?php foreach (['account'=>'Account','care'=>'Calendar','change'=>'Change care','collect'=>'Collect payment'] as $key=>$label):
            if ($view===$key || (!$admin && $key==='change')) continue; ?>
        <a data-desk class="fa-btn <?= $key==='collect'?'primary':'' ?>" href="?view=<?= $key ?>&amp;student_id=<?= $sid ?>"><?= $label ?></a>
        <?php endforeach; ?>
    <?php endif; ?>
    </div>
</div>
<div class="fa-context">
<?php if ($admin && $active && $view!=='setup'): ?><a href="?view=setup&amp;student_id=<?= $sid ?>">Change fee plan</a><?php endif; ?>
<a href="/students/view.php?id=<?= $sid ?>">Student profile</a>
<a href="/students/fees.php?student_id=<?= $sid ?>">Invoice ledger</a>
<?php if ($active): ?><a href="/fees/guide.php?student_id=<?= $sid ?>">Parent guide / PDF</a><?php endif; ?>
<?php if (user_has_module($user,'crm')):
    $family=fa_query('SELECT family_id FROM inquiry_children WHERE promoted_student_id=? LIMIT 1',[$sid])->fetchColumn();
    if ($family): ?><a href="/crm/view.php?id=<?= (int)$family ?>">Admission</a><?php endif; endif; ?>
</div>
<?php if (isset($cfFamily[$sid])): $relative=$cfFamily[$sid];
    $shared=$families[$familyState['keys'][$sid]??'']??null; ?>
<p class="fa-note">Shared family payment with <a href="?view=account&amp;student_id=<?= (int)$relative['other'] ?>"><?= e(fa_name($children[$relative['other']])) ?></a>.
<a href="?view=families&amp;family=<?= $sid ?>#shared"><?= $shared?'Assigned to this child · '.fa_rupees($shared['shares'][$sid]).($shared['pending']?' · Split pending':''):'Check allocation' ?></a>. Original receipts are shown once under <?= e(fa_name($children[$relative['owner']])) ?>.</p>
<?php endif; ?>
<?php if (isset($cfStudents[$sid]) && !$cfHistory): $cfChild=$cfStudents[$sid]; ?>
<a class="fa-card fa-line" href="?view=payments&amp;student_id=<?= $sid ?>">
<span>Payment history · <?= $cfChild['payments'] ?> payments through <?= fa_short($cfLatest['end']) ?>
<small>Separate from school balances<?= $cfChild['latest']?' · Last paid '.fa_short($cfChild['latest']):'' ?></small></span>
<b><?= fa_rupees($cfChild['received']) ?> received →</b></a>
<?php endif; ?>
<?php if ($legacy['n']): ?>
<p class="fa-note">This account excludes <?= (int)$legacy['n'] ?> separate invoice(s) with a balance of <?= fa_rupees((int)round(100*(float)$legacy['balance'])) ?>.
<a href="/students/fees.php?student_id=<?= $sid ?>">Check for overlap</a> before billing.</p>
<?php endif; ?>
<?php if ($active && $view!=='care') fa_metrics($bill); ?>
<?php if ($cfHistory) {
    require_once __DIR__.'/../includes/fee_views/service_calendar.php';
    $calendarChild=$cfStudents[$sid]??[];
    if (isset($cfCarried[$sid])) $calendarChild['prepaid']=$cfCarried[$sid];
    $calendarSource=$cfLatest??['start'=>cf_start($today),'end'=>$today,'rows'=>[]];
    fa_service_calendar($calendarSource,$children,$sid,$calendarChild,$today);
}
if ($cfHistory && !isset($cfStudents[$sid]) && isset($cfFamily[$sid])): ?>
<section class="fa-card"><h2>Daycare · Shared payments</h2>
<small><?= e(fa_year_label($cfLatest,fa_school_start($cfStudents))) ?></small>
<p>See the family statement for payment shares. The individual fee and next request are unconfirmed.</p></section>
<?php endif; ?>
<?php if ($cfHistory && isset($cfStudents[$sid])) {
    fa_year_account($cfLatest,$cfStudents[$sid],$today);
    fa_linked_history($cfLatest,$children,$sid,$active && $view==='account',$admin);
}
if ($active || $view==='setup') require __DIR__.'/../includes/fee_views/'.match($view) {
    'setup'=>'assignment.php', 'change'=>'arrangement.php', 'collect'=>'collect.php', 'care'=>'care.php', default=>'account.php'
}; ?>
</div></div>
<?php endif; ?>
</div>
<?php require __DIR__.'/../includes/footer.php'; ?>
