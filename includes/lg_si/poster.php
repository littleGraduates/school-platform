<?php
declare(strict_types=1);
$layouts=si_layouts($settings);
if ($post) {
    if (isset($_POST['asset'])) {
        si_media_action($uid,$kids,$rights,$tool);
        si_done('Media removed.',$tool,$sid);
    }
    $layout=si_field('layout',32);
    si_check(isset($layouts[$layout]) && isset($_POST['approved']),'Review the image and approved design.');
    si_store($uid,$kid,'poster',$layouts[$layout],date('Y-m-d',strtotime('monday this week')),$_FILES['poster']??[]);
    si_done('Approved poster saved privately.',$tool,$sid);
}
$source='';
if ($kid && si_consent($kid)) {
    if (isset($_GET['photo'])) {
        $photo=si_media_row((int)$_GET['photo'],$kids,$rights,$uid);
        si_require($photo['kind']==='photo' && $photo['approved'] && (int)$photo['student_id']===$sid);
        $source='/lg_si/media.php?tool=photo&asset='.$photo['id'];
    } elseif (si_query('SELECT photo_path FROM students WHERE id=?',[$sid])->fetchColumn()) {
        $source='/lg_si/media.php?tool=poster&profile=1&student='.$sid;
    }
}
if (!$source) unset($layouts['portrait']);
?>
<section class="si-box"><h2>Birthdays · next 30 days</h2><div class="si-row">
<?php $birthdays=si_birthdays($kids,date('Y-m-d'),date('Y-m-d',strtotime('+29 days')));
if (!$birthdays) echo 'No upcoming birthdays.';
foreach ($birthdays as $day=>$group) foreach ($group as $s): ?>
<a class="si-link" href="?tool=poster&amp;student=<?= $s['id'] ?>&amp;birthday=1"><?= e(si_name($s).' · '.date('j M',strtotime($day))) ?></a>
<?php endforeach; ?></div>
<form class="si-row"><input type="hidden" name="tool" value="poster"><?php si_picker($kids,$sid); ?><button>Open designer</button></form></section>
<?php if (!$layouts): ?><p>Ask an authorised LG SI administrator to approve poster designs in settings.</p>
<?php elseif ($kid && !si_consent($kid)): ?><p role="alert">Student posters are blocked until photo consent is confirmed.</p>
<?php else: ?>
<details class="si-box"><summary>Write a poster headline with LG SI</summary>
<form data-writer="poster"><?php si_csrf(); ?><input type="hidden" name="student" value="<?= $sid ?>">
<label>Occasion or creative brief<textarea name="facts" maxlength="600" placeholder="Onam celebration · warm greeting for families"></textarea></label>
<div class="si-grid"><label>Write in<select name="language"><?php si_select(SI_LANG); ?></select></label>
<label>Tone<select name="tone"><?php si_select(SI_TONES); ?></select></label></div>
<label><input type="checkbox" name="safe"> My brief and headline contain no identifying details.</label>
<button type="button" data-operation="Generate" <?= si_config('OPENAI_KEY')?'':'disabled' ?>>Suggest headline</button>
<p role="status"><?= si_config('OPENAI_KEY')?'':'AI offline · Enter a headline manually.' ?></p>
<label>Suggestion<input name="draft" maxlength="65"></label>
<button type="button" data-apply-headline>Use headline in preview</button></form></details>
<div class="si-split">
<form method="post" class="si-box" data-poster data-brand="<?= e($settings['brand']) ?>" data-color="<?= e($settings['accent']) ?>" data-photo="<?= e($source) ?>" enctype="multipart/form-data">
<?php si_csrf(); ?><input type="hidden" name="student" value="<?= $sid ?>">
<label>Approved design<select name="layout">
<?php foreach ($layouts as $key=>$label): if ($key==='portrait' && !$source) continue; ?>
<option value="<?= $key ?>" <?= $source && $key==='portrait'?'selected':'' ?>><?= e($label) ?></option>
<?php endforeach; ?></select></label>
<label>Size<select name="format"><?php foreach(SI_FORMATS as $title=>$dims): ?><option value="<?= $dims[1] ?>"><?= e($title) ?> · <?= implode(' × ',$dims) ?></option><?php endforeach; ?></select></label>
<label>Headline<input name="headline" maxlength="65" data-title="<?= e($occasion['title']??'') ?>"></label>
<label>Featured text<input name="subject" maxlength="90" value="<?= e($kid?si_name($kid):'') ?>"></label>
<label>Supporting line<input name="subtitle" maxlength="120" value="<?= e($occasion?date('j F',strtotime($occasion['occurs'])):($kid && $kid['dob']?date('j F',strtotime($kid['dob'])):'')) ?>"></label>
<?php if ($source): ?><label><input type="checkbox" name="with_photo" checked> Use authorised photo</label><?php endif; ?>
<div class="si-row"><button type="button" data-remix>New arrangement</button></div>
<label><input type="checkbox" name="approved" required> I checked the text, image and permissions.</label>
<div class="si-row"><button type="submit" disabled>Approve and save</button></div><div role="status"></div>
</form>
<div><canvas width="1080" height="1350" aria-label="Private poster preview"></canvas><small>Preview only · Nothing will be published.</small></div></div>
<?php endif; ?>
<h2>Poster history</h2><div class="si-grid">
<?php si_gallery(si_query("SELECT id,author,student_id,kind,uses_photo,label,approved,created_at FROM lg_si_media WHERE kind='poster' AND student_id <=> ?
    AND (student_id IS NOT NULL OR author=?) AND created_at>NOW()-INTERVAL ? DAY ORDER BY id DESC LIMIT 30",[$sid?:null,$uid,$settings['retention_days']])->fetchAll(),$kids,$rights,$uid); ?>
</div>
