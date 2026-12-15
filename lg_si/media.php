<?php
declare(strict_types=1);
require __DIR__.'/../includes/lg_si/bootstrap.php';
require_once __DIR__.'/../includes/lg_si/media.php';
si_require(!$post && in_array($tool,['photo','poster'],true));
$download=isset($_GET['download']);
if (isset($_GET['profile'])) {
    si_require($tool==='poster' && $kid && si_consent($kid) && !$download);
    $name=si_query('SELECT photo_path FROM students WHERE id=?',[$sid])->fetchColumn();
    $root=realpath(__DIR__.'/../uploads/student_photos');
    $file=$root && $name && basename($name)===$name?realpath($root.'/'.$name):false;
    si_require($file && dirname($file)===$root && is_file($file) && filesize($file)<=STUDENT_PHOTO_MAX_BYTES);
    $data=file_get_contents($file);
    $image=@getimagesizefromstring($data);
    si_require($image && $image[0]*$image[1]<=16000000 && isset(STUDENT_PHOTO_MIME_ALLOW[$image['mime']]));
    $mime=$image['mime'];
    si_log($uid,$tool,'profile photo preview',$sid);
} else {
    $item=si_media_row((int)($_GET['asset']??0),$kids,$rights,$uid,true);
    si_require($tool===$item['kind'] && (!$download || $item['approved']));
    $data=$item['content']; $mime=$item['mime'];
    si_log($uid,$tool,$download?'download':'preview',(int)$item['id']);
}
header("Content-Type: $mime");
header("Content-Security-Policy: default-src 'none'; sandbox");
header('Cross-Origin-Resource-Policy: same-origin');
if ($download) header('Content-Disposition: attachment; filename="lg-si-'.$item['id'].'.'.STUDENT_PHOTO_MIME_ALLOW[$mime].'"');
echo $data;
