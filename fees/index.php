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
$plans=fa_plans();
$view=$_GET['view']??'today';
$sid=(int)($_GET['student_id']??0);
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
        if ($preview) {
            fa_check($admin && $student,'Choose a child.');
            if ($active) {
                [$new,$before,$after,$refund]=fa_amendment($a,$_POST,$today,$ledger);
                fa_change_preview($new,$before,$after,$refund,$_POST['on']);
            } else {
                fa_preview(fa_setup($_POST,$today,$plans,true),$today);
            }
            exit;
        }
        if (in_array($_POST['op']??'', ['draft','activate','change','adjust','pay','issue','book'],true)) {
            fa_check($student && $sid===(int)($_POST['student_id']??0),'Choose the child again.');
        }
        db()->beginTransaction();
        [$url,$message]=fa_post($_POST,$user,$today,$plans);
        db()->commit();
        flash_set('ok',$message);
        redirect($url);
    } catch (Throwable $ex) {
        if (db()->inTransaction()) db()->rollBack();
        $error=$ex instanceof DomainException?$ex->getMessage():'Could not save. Please review your entries.';
        if (!$ex instanceof DomainException) error_log('Fees: '.$ex->getMessage());
        if ($preview) { http_response_code(422); echo e($error); exit; }
        flash_set('error',$error);
        redirect('?'.http_build_query(['view'=>$view,'student_id'=>$sid]));
    }
}
if (!in_array($view,['today','children','collect','plans','care','account','setup','change','history','payments'],true)) $view='today';
if (in_array($view,['setup','change'],true) && !$admin) $view='account';
if (!$student && in_array($view,['setup','change','account','payments','history'],true)) $view='children';
if ($student && !$active && !in_array($view,['today','children','plans'],true)) $view=$admin?'setup':'account';
if ($active && $view==='setup') $view='account';
$legacy=$student?fa_legacy($sid):null;
$title=['today'=>'Overview','children'=>'Children','collect'=>'Collections','reports'=>'Reports','plans'=>'Fee settings'];
$section=isset($title[$view])?$view:'children';
$pageTitle='Fees · '.($title[$view]??'Child account');
$bodyClass='page-fee-accounts';
require __DIR__.'/../includes/header.php';
?>
<link rel="stylesheet" href="/assets/css/fee-accounts.css?v=<?= filemtime(__DIR__."/../assets/css/fee-accounts.css") ?>">
<script defer src="/assets/js/fee-accounts.js?v=<?= filemtime(__DIR__."/../assets/js/fee-accounts.js") ?>"></script>
<div class="fa">
<nav class="fa-nav" aria-label="Fees">
<strong>Fees</strong>
<?php foreach ($title as $key=>$label): ?>
<a href="<?= $key==='reports'?'/students/fees_report.php':'?view='.$key ?>" <?= $section===$key?'aria-current="page"':'' ?> <?= $key==='plans'?'class="fa-settings"':'' ?>><?php if ($key==='plans'): ?><svg aria-hidden="true" width="17" height="17" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><circle cx="12" cy="12" r="3"/><path d="M10 2h4l1 3 2 1 3-.5 2 3.5-2 2v2l2 2-2 3.5-3-.5-2 1-1 3h-4l-1-3-2-1-3 .5-2-3.5 2-2v-2L2 9l2-3.5L7 6l2-1z"/></svg><?php endif; ?><?= $label ?></a>
<?php endforeach; ?>
</nav>
<?php if (in_array($view,['today','children','plans'],true) || !$student): ?>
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
    <?php if ($active && $admin && in_array($view,['account','history','payments'],true)): ?><button type="button" data-open-adjust>Adjust fees</button><?php endif; ?>
    <?php if ($active): ?>
        <?php foreach (['account'=>'Account','care'=>'Care days','change'=>'Change care','collect'=>'Collect payment'] as $key=>$label):
            if ($view===$key || (!$admin && $key==='change')) continue; ?>
        <a data-desk class="fa-btn <?= $key==='collect'?'primary':'' ?>" href="?view=<?= $key ?>&amp;student_id=<?= $sid ?>"><?= $label ?></a>
        <?php endforeach; ?>
    <?php endif; ?>
    </div>
</div>
<div class="fa-context">
<a href="/students/view.php?id=<?= $sid ?>">Student profile</a>
<a href="/students/fees.php?student_id=<?= $sid ?>">Invoice ledger</a>
<?php if ($active): ?><a href="/fees/guide.php?student_id=<?= $sid ?>">Parent guide / PDF</a><?php endif; ?>
<?php if (user_has_module($user,'crm')):
    $family=fa_query('SELECT family_id FROM inquiry_children WHERE promoted_student_id=? LIMIT 1',[$sid])->fetchColumn();
    if ($family): ?><a href="/crm/view.php?id=<?= (int)$family ?>">Admission</a><?php endif; endif; ?>
</div>
<?php if ($legacy['n']): ?>
<p class="fa-note">This account excludes <?= (int)$legacy['n'] ?> separate invoice(s) with a balance of <?= fa_rupees((int)round(100*(float)$legacy['balance'])) ?>.
<a href="/students/fees.php?student_id=<?= $sid ?>">Check for overlap</a> before billing.</p>
<?php endif; ?>
<?php if ($active && $view!=='care') fa_metrics($bill); ?>
<?php require __DIR__.'/../includes/fee_views/'.match($view) {
    'setup','change'=>'arrangement.php', 'collect'=>'collect.php', 'care'=>'care.php', default=>'account.php'
}; ?>
</div></div>
<?php endif; ?>
</div>
<?php require __DIR__.'/../includes/footer.php'; ?>
