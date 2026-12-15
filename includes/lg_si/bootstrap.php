<?php
declare(strict_types=1);
require_once __DIR__.'/../auth.php';
require_once __DIR__.'/../functions.php';
require_once __DIR__.'/access.php';
header('Cache-Control: private, no-store');
header('Referrer-Policy: no-referrer');
header('X-Content-Type-Options: nosniff');
$me=require_login();
$uid=(int)$me['id'];
$rights=si_rights($me);
$tool=(string)($_GET['tool']??'');
si_require($rights && ($tool==='' || isset($rights[$tool])));
$post=$_SERVER['REQUEST_METHOD']==='POST';
if ($post) csrf_check();
$settings=si_settings();
$kids=$tool!=='admin' && $tool!==''?si_students($me):[];
$sid=(int)(($post?$_POST:$_GET)['student']??0);
si_require(!$sid || isset($kids[$sid]));
$kid=$kids[$sid]??null;
function si_name(array $s): string {return trim($s['first_name'].' '.$s['last_name']);}
function si_field(string $key,int $max,bool $required=true): string {
    $v=trim((string)($_POST[$key]??''));
    si_check((!$required || $v!=='') && mb_strlen($v)<=$max,'Check the '.$key.' field.');
    return $v;
}
function si_csrf(): void {echo '<input type="hidden" name="_csrf" value="'.e(csrf_token()).'">';}
function si_select(array $items,string $current=''): void {
    foreach($items as $v) echo '<option'.($current===$v?' selected':'').'>'.e($v).'</option>';
}
function si_picker(array $kids,int $sid,bool $required=false): void { ?>
<label>Student<select name="student" <?= $required?'required':'' ?>><option value=""><?= $required?'Choose a student':'No student' ?></option>
<?php foreach ($kids as $id=>$s): ?><option value="<?= $id ?>" <?= $sid===$id?'selected':'' ?>><?= e(si_name($s).' · '.$s['grade']) ?></option><?php endforeach; ?></select></label>
<?php }
function si_done(string $msg,string $tool,int $sid=0,array $extra=[]): never {
    flash_set('ok',$msg);
    redirect('/lg_si/index.php?'.http_build_query(['tool'=>$tool,'student'=>$sid]+$extra));
}
