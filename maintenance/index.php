<?php
declare(strict_types=1);
require_once __DIR__.'/../includes/auth.php';
require_once __DIR__.'/../includes/functions.php';
require_once __DIR__.'/../includes/maintenance.php';
require_once __DIR__.'/../includes/maintenance_queue.php';
require_once __DIR__.'/../includes/maintenance_view.php';

$user = require_login();
$admin = $user['role'] === 'admin';
header('Cache-Control: private, no-store');
header('Referrer-Policy: same-origin');
$db = db();
$f = md_filters($_GET,$admin);
if ($_SERVER['REQUEST_METHOD']==='POST') {
    csrf_check();
    $create = ($_POST['action'] ?? '')==='create';
    $json = ($_SERVER['HTTP_ACCEPT'] ?? '')==='application/json';
    if ($json) header('Content-Type: application/json');
    try {
        if ($create) {
            require_once __DIR__.'/../includes/maintenance_media.php';
            $id = md_create($db,$user,$_POST,$_FILES);
        } else {
            $id = md_update($db,$user,$_POST);
        }
        $_SESSION['md_saved'] = ['id'=>$id,'action'=>$create?'new':'update'];
        $next = md_link(['id'=>$id]+$f);
        if ($json) { echo json_encode(['url'=>$next]); exit; }
        redirect($next);
    } catch (Throwable $error) {
        if (!($error instanceof InvalidArgumentException)) log_caught($error);
        $message = $error instanceof InvalidArgumentException ? $error->getMessage() : 'Could not save. Please try again.';
        if ($json) { http_response_code(422); echo json_encode(['error'=>$message]); exit; }
        flash_set('error',$message);
        redirect(md_link($f));
    }
}
if (isset($_GET['csv'])) md_export($db,$user,$f);
$branches = $db->query('SELECT id,name FROM id_card_branches ORDER BY name')->fetchAll(PDO::FETCH_KEY_PAIR);
$people = $admin ? $db->query('SELECT id,name FROM users WHERE active=1 ORDER BY name')->fetchAll(PDO::FETCH_KEY_PAIR) : [];
$detail = null;
if (isset($_GET['id'])) {
    $q = $db->prepare(MD_FIELDS.MD_FROM.'WHERE r.id=?');
    $q->execute([(int)$_GET['id']]);
    $detail = $q->fetch();
    if (!$detail || !maintenance_can_view($detail,$user)) {
        http_response_code(404);
        exit('This request is unavailable.');
    }
    $q = $db->prepare('SELECT e.*, u.name FROM maintenance_events e LEFT JOIN users u ON u.id=e.actor_id WHERE report_id=? ORDER BY e.id DESC');
    $q->execute([$detail['id']]);
    $events = $q->fetchAll();
    $actions = md_actions($detail,$user);
    $posted = ($_SESSION['md_saved']['id'] ?? 0)===(int)$detail['id'] ? $_SESSION['md_saved']['action'] : '';
    unset($_SESSION['md_saved']);
    if (isset($_GET['panel'])) { require __DIR__.'/../includes/maintenance_detail.php'; exit; }
}
$base = array_intersect_key($f,['branch'=>true]);
$report = isset($f['report']);
$view = $f['view'] ?? 'open';
$counts = md_stats($db,$user,$f);
$stats = ['open'=>'Open issues','urgent'=>'Urgent','late'=>'Overdue','unassigned'=>'Unassigned','review'=>'For review'];
if (!$admin) $stats = ['open'=>'Open issues','mine'=>'Assigned to me','late'=>'Overdue','review'=>'For review'];
$counts['open']=$counts['total'];
$views = ['open'=>'Open','mine'=>'Assigned to me','sent'=>'Reported by me','closed'=>'Closed','all'=>'All issues'];
$age = MD_AGES[$f['age'] ?? ''] ?? '';
$filterKeys = ['status','category','owner','age','priority'];
$extra = array_intersect_key($f,array_flip($filterKeys));
[$total,$pages,$page,$rows] = md_list($db,$user,$f);
$pageTitle = 'Maintenance';
$bodyClass = 'page-maintenance';
$wideLayout = true;
require __DIR__.'/../includes/header.php';
?>
<div class="md-desk">
    <header class="md-head">
        <div>
            <h1>Maintenance</h1>
            <?php if (count($branches)>1): ?>
            <form method="get" class="md-campus"><?= md_icon('pin') ?>
                <select aria-label="Branch" name="branch" data-auto><?php md_options([''=>'All branches']+$branches,$f['branch']??''); ?></select>
                <noscript><button>Go</button></noscript>
            </form>
            <?php else: ?><p><?= md_icon('pin') ?><?= e((string)reset($branches)) ?></p><?php endif; ?>
        </div>
        <div class="md-tools">
            <?php if ($admin): ?><a class="md-btn" href="<?= e(md_link($report?$base:['report'=>1]+$base)) ?>"><?= md_icon($report?'back':'chart') ?><?= $report?'Back to issues':'Aging report' ?></a><?php endif; ?>
            <a class="md-btn md-voice" data-new="voice" href="<?= e(md_link(['new'=>1]+$f)) ?>"><?= md_icon('mic') ?>Voice report</a>
            <a class="md-btn md-primary" data-new="text" href="<?= e(md_link(['new'=>1]+$f)) ?>"><?= md_icon('plus') ?>Report issue</a>
        </div>
    </header>
    <?php if ($report): require __DIR__.'/../includes/maintenance_aging.php'; else: ?>
    <nav class="md-stats" aria-label="Open issue counts">
        <?php foreach ($stats as $key=>$label): ?>
            <a href="<?= e(md_link(['view'=>$key]+$base)) ?>" class="md-metric md-tone-<?= $key ?>" <?= $view===$key?'aria-current="true"':'' ?>>
                <span class="md-symbol"><?= md_icon($key) ?></span>
                <span><b><?= $counts[$key] ?></b><?= $label ?></span>
            </a>
        <?php endforeach; ?>
    </nav>
    <?php endif; ?>
    <section class="md-queue" aria-label="Issue list">
        <div class="md-tabs">
            <?php foreach ($views as $key=>$label): ?>
            <a href="<?= e(md_link(['view'=>$key]+$base)) ?>" <?= $view===$key?'aria-current="page"':'' ?>><?= $label ?></a>
            <?php endforeach; ?>
        </div>
        <form class="md-search" method="get">
            <?php foreach (['view','branch','report'] as $key): if (isset($f[$key])): ?>
                <input type="hidden" name="<?= $key ?>" value="<?= e($f[$key]) ?>">
            <?php endif; endforeach; ?>
            <label><?= md_icon('search') ?><input name="q" type="search" aria-label="Search issues" placeholder="Search by issue, place, name or ID" value="<?= e($f['q']??'') ?>"></label>
            <button type="button" class="md-btn" data-filters aria-expanded="<?= $extra?'true':'false' ?>"><?= md_icon('filter') ?>Filters<?= $extra?' ('.count($extra).')':'' ?></button>
            <select name="sort" aria-label="Sort issues" data-auto><?php md_options([''=>'Priority first','oldest'=>'Oldest first','latest'=>'Newest first','due'=>'Due date'],$f['sort']??''); ?></select>
            <div class="md-filters" <?= !$extra?'hidden':'' ?>>
                <?php foreach (['category'=>['Category',MD_CATEGORIES],'priority'=>['Priority',MD_PRIORITIES],
                    'status'=>['Status',array_diff_key(MD_STATES,['closed'=>1])],'owner'=>['Assignee',$admin?['none'=>'Unassigned']+$people:[]],'age'=>['Age',MD_AGES]] as $key=>[$label,$values]):
                    if (!$values || ($key==='status' && in_array($view,['closed','review'],true)) || ($key==='owner' && $view==='unassigned')) continue; ?>
                <select name="<?= $key ?>" aria-label="<?= $label ?>" data-auto><?php md_options([''=>$label]+$values,$f[$key]??''); ?></select>
                <?php endforeach; ?>
                <a href="<?= e(md_link($base)) ?>">Clear all</a>
            </div>
            <noscript><button>Search</button></noscript>
        </form>
        <div id="md-results">
            <div class="md-match" aria-live="polite"><strong><?= e($stats[$view]??$views[$view]??'Issues') ?><?= $age?' · '.$age:'' ?> (<?= $total ?>)</strong>
                <?php if ($admin): ?><a href="<?= e(md_link(['csv'=>1]+$f)) ?>"><?= md_icon('download') ?> Export CSV</a><?php endif; ?>
            </div>
            <?php if (!$total): ?>
            <div class="md-empty"><span class="md-symbol"><?= md_icon('review') ?></span>
                <h2><?= $view==='open' && !$counts['open']?'No open issues':'No matching issues' ?></h2>
                <?php if ($f): ?><a href="/maintenance/index.php">Reset view</a><?php else: ?><p>Use a voice note, a photo or a few words to report something.</p><?php endif; ?>
            </div>
            <?php else: ?>
            <div class="md-grid md-labels"><span>Issue &amp; location</span><span>Priority</span><span>Status</span><span>Assigned to</span><span>Age &amp; due date</span></div>
            <?php foreach ($rows as $r): ?>
            <a class="md-grid md-row" data-issue href="<?= e(md_link(['id'=>$r['id']]+$f)) ?>">
                <div class="md-topic"><span class="md-symbol md-cat-<?= e($r['category']) ?>"><?= md_icon($r['category']) ?></span>
                    <div><strong><?= e($r['summary']) ?></strong><small><?= md_reference($r['id']) ?> · <?= e($r['area']) ?><?= count($branches)>1?' · '.e($r['branch_name']):'' ?>
                    <?= $r['voice']?md_icon('mic'):'' ?><?= $r['photo']?md_icon('photo'):'' ?></small></div>
                </div>
                <span class="md-prio md-<?= $r['priority'] ?>"><?= MD_PRIORITIES[$r['priority']] ?></span>
                <?= md_badge($r) ?>
                <span class="md-owner"><?php if ($r['assigned_active']): ?><span><?= e(user_initials($r['assignee'])) ?></span><?= e($r['assignee']) ?><?php else: ?><?= $admin && $r['status']!=='closed'?'+ Assign':'Unassigned' ?><?php endif; ?></span>
                <span class="md-date"><?= md_age($r) ?><small <?= $r['overdue']?'class="md-red"':'' ?>><?= md_due($r) ?></small></span>
                <?= md_icon('arrow') ?>
            </a>
            <?php endforeach; endif; ?>
            <?php if ($pages>1): ?><div class="md-pages">
                <?php if ($page>1): ?><a href="<?= e(md_link(['page'=>$page-1]+$f)) ?>">Previous</a><?php endif; ?>
                Page <?= $page ?> of <?= $pages ?>
                <?php if ($page<$pages): ?><a href="<?= e(md_link(['page'=>$page+1]+$f)) ?>">Next</a><?php endif; ?>
            </div><?php endif; ?>
        </div>
    </section>
</div>
<?php require __DIR__.'/../includes/maintenance_new.php'; ?>
<dialog class="md-sheet" id="md-detail" aria-labelledby="md-title" <?= $detail?'open':'' ?>><?php if ($detail) require __DIR__.'/../includes/maintenance_detail.php'; ?></dialog>
<?php require __DIR__.'/../includes/footer.php'; ?>
