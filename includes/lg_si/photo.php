<?php
declare(strict_types=1);
$week=si_date((string)($_GET['week']??date('Y-m-d')))->modify('monday this week');
$start=$week->format('Y-m-d');
$grades=array_unique(array_column($kids,'grade'));
$grade=(string)($_GET['grade']??($kid['grade']??''));
si_check(!$grade || in_array($grade,$grades,true),'Choose an assigned class.');
if ($post && isset($_POST['asset'])) {
    si_media_action($uid,$kids,$rights,'photo');
    si_done('Photo history updated.','photo',$sid,['week'=>$start]);
}
if ($post && isset($_POST['upload'])) {
    si_require($kid && si_consent($kid));
    si_check($start<=date('Y-m-d') && isset($_POST['verified']),'Check the week and photo authorisation.');
    $files=$_FILES['photos']??[];
    $count=count($files['name']??[]);
    si_check($count>=1 && $count<=6,'Select one to six photos.');
    $label=si_field('activity',120,false)?:'Weekly photo';
    db()->beginTransaction();
    for ($i=0;$i<$count;$i++) {
        $file=[];
        foreach (['error','tmp_name','size'] as $k) $file[$k]=$files[$k][$i];
        si_store($uid,$kid,'photo',$label,$start,$file);
    }
    db()->commit();
    si_done('Photos uploaded for review.','photo',$sid,['week'=>$start]);
}
$categories=['Weekly writing'=>['Auto suggest','Personalised update','Montessori highlight','Activity description','Appreciation caption','Classroom highlights','Social media caption']];
if ($post) {require __DIR__.'/writer.php';return;}
$stats=[];
foreach (si_query("SELECT student_id,COUNT(*) total,SUM(approved) approved FROM lg_si_media WHERE kind='photo' AND week_start=?
    AND created_at>NOW()-INTERVAL ? DAY GROUP BY student_id",[$start,$settings['retention_days']]) as $row) $stats[$row['student_id']]=$row;
$list=array_filter($kids,fn($k)=>!$grade || $k['grade']===$grade);
$eligible=array_filter($list,'si_consent');
$missing=array_diff_key($eligible,$stats);
?>
<section class="si-box"><form class="si-row">
<input type="hidden" name="tool" value="photo">
<label>Week of<input type="date" name="week" value="<?= $start ?>" max="<?= date('Y-m-d') ?>" required></label>
<label>Class<select name="grade"><option value="">All assigned</option><?php si_select($grades,$grade); ?></select></label>
<button>Show week</button></form>
<p class="note"><?= count($eligible)-count($missing) ?> of <?= count($eligible) ?> eligible students have photos · <?= count($missing) ?> still need photos · <?= count($list)-count($eligible) ?> without consent</p>
<div class="si-grid">
<?php foreach ($list as $id=>$s): ?>
<a class="si-link" href="<?= e('?'.http_build_query(['tool'=>'photo','week'=>$start,'grade'=>$grade,'student'=>$id])) ?>#week"><?= e(si_name($s)) ?>
<small><?= e($s['grade']) ?> · <?= !isset($eligible[$id])?'Consent required':(!isset($stats[$id])?'Missing photo':$stats[$id]['approved'].' / '.$stats[$id]['total'].' approved') ?></small></a>
<?php endforeach; ?></div></section>
<?php if (!$kid) return; ?>
<section id="week" class="si-box"><h2><?= e(si_name($kid)) ?> · <?= $week->format('j M') ?> – <?= $week->modify('+6 days')->format('j M Y') ?></h2>
<?php if (si_consent($kid)): ?>
<form method="post" enctype="multipart/form-data" data-upload><?php si_csrf(); ?>
<input type="hidden" name="student" value="<?= $sid ?>"><input type="hidden" name="upload" value="1">
<label>Photos · up to six<input type="file" name="photos[]" accept="image/jpeg,image/png,image/webp" required multiple></label>
<label>Activity description<input name="activity" maxlength="120"></label>
<label><input type="checkbox" name="verified" required> I checked everyone pictured and the school's photo permissions.</label>
<p class="hint">Photos stay private for up to <?= $settings['retention_days'] ?> days. LG SI sends only reviewed text to the writing service.</p>
<button type="submit">Upload for review</button><div role="status"></div></form>
<?php else: ?><p>Uploads and photo previews are blocked because consent is missing or declined.</p><?php endif; ?>
<h2>Photo history</h2><div class="si-grid">
<?php si_gallery(si_query("SELECT id,author,student_id,kind,uses_photo,label,approved,created_at,week_start FROM lg_si_media WHERE kind='photo' AND student_id=?
    AND created_at>NOW()-INTERVAL ? DAY ORDER BY week_start DESC,id DESC LIMIT 40",[$sid,$settings['retention_days']])->fetchAll(),$kids,$rights,$uid); ?>
</div></section>
<h2>Write a weekly highlight</h2>
<?php require __DIR__.'/writer.php'; ?>
