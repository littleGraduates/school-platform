<?php
declare(strict_types=1);
require_once __DIR__.'/../includes/auth.php';
require_once __DIR__.'/../includes/functions.php';
require_once __DIR__.'/../includes/lg_si/access.php';
$actor=require_admin();
header('Cache-Control: private, no-store');
if ($_SERVER['REQUEST_METHOD']==='POST') {
    csrf_check();
    try {
        si_grant($actor,(int)($_POST['uid']??0),(array)($_POST['grant']??[]));
        flash_set('ok','LG SI access updated.');
    } catch (DomainException $e) { flash_set('error',$e->getMessage()); }
    redirect('/lg_si/access.php');
}
$pageTitle='LG SI · Access';
$grants=[];
foreach (si_query('SELECT * FROM lg_si_permissions') as $g) $grants[$g['user_id']][]=$g['permission'];
require __DIR__.'/../includes/header.php';
?>
<div class="si"><a href="/admin.php">← Users &amp; access</a>
<h1>LG SI access</h1>
<p>Choose access and at least one feature. Clearing LG SI access removes every grant for that user. Existing school permissions stay unchanged.</p>
<form method="get" class="si-row"><input name="q" placeholder="Find staff" aria-label="Find staff" value="<?= e($_GET['q']??'') ?>">
<label><input type="checkbox" name="enabled" <?= isset($_GET['enabled'])?'checked':'' ?>> Authorised only</label><button>Filter</button></form>
<?php foreach (si_query('SELECT id,name,role,active FROM users WHERE name LIKE ? ORDER BY name',['%'.trim($_GET['q']??'').'%']) as $staff):
$granted=$grants[$staff['id']]??[];
if (isset($_GET['enabled']) && (!$granted || !$staff['active'])) continue; ?>
<details class="si-box"><summary><?= e($staff['name'].' · '.$staff['role']) ?> · <?= !$staff['active']?'Inactive':($granted?'Enabled':'Off') ?></summary>
<form method="post"><input type="hidden" name="_csrf" value="<?= e(csrf_token()) ?>"><input type="hidden" name="uid" value="<?= $staff['id'] ?>">
<div class="si-grid">
<?php foreach (['base'=>'LG SI access']+SI_FEATURES as $k=>$title):
if ($k==='admin' && $staff['role']!=='admin') continue;
$key=$k==='base'?SI_BASE:si_key($k); ?>
<label><input type="checkbox" name="grant[]" value="<?= $key ?>" <?= in_array($key,$granted,true)?'checked':'' ?>> <?= e($title) ?></label>
<?php endforeach; ?></div><button>Save permissions</button></form></details>
<?php endforeach; ?>
<details class="si-box"><summary>Recent changes</summary>
<?php foreach(si_query("SELECT l.*,IF(l.actor=0,'System',a.name) actor_name,u.name target FROM lg_si_log l LEFT JOIN users a ON l.actor=a.id LEFT JOIN users u ON l.object_id=u.id WHERE l.action='permissions' ORDER BY l.id DESC LIMIT 50") as $log): ?>
<p><?= e($log['created_at'].' · '.$log['actor_name'].' · '.$log['target'].' · '.$log['detail']) ?></p>
<?php endforeach; ?></details></div>
<?php require __DIR__.'/../includes/footer.php'; ?>
