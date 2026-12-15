<?php
declare(strict_types=1);
$choices=array_merge(...array_values($categories));
$audiences=['Parent or guardian','Class families','School community','Staff','Public social media'];
$grades=array_values(array_unique(array_column($kids,'grade')));
if ($post) {
    if (isset($_POST['remove'])) {
        $removed=si_query('DELETE FROM lg_si_drafts WHERE id=? AND author=? AND feature=? AND student_id <=> ?',
            [(int)$_POST['remove'],$uid,$tool,$sid?:null])->rowCount();
        si_require($removed===1);
        si_log($uid,$tool,'delete draft',(int)$_POST['remove']);
        si_done('Draft removed.',$tool,$sid);
    }
    $category=si_field('category',100);
    $body=si_field('draft',4000);
    $grade=si_field('grade',40,false);
    si_check(in_array($category,$choices,true) && (!$grade || in_array($grade,$grades,true)) && (!$kid || !$grade || $kid['grade']===$grade),'Review your student and class.');
    $approved=($_POST['save']??'')==='approve';
    si_check(!$approved || isset($_POST['reviewed']),'Confirm the facts and wording before approval.');
    si_query('INSERT INTO lg_si_drafts(author,student_id,feature,category,body,approved) VALUES(?,?,?,?,?,?)',
        [$uid,$sid?:null,$tool,$category,$body,(int)$approved]);
    si_log($uid,$tool,$approved?'approved':'draft',(int)db()->lastInsertId());
    si_done($approved?'Approved for manual use. Nothing was sent.':'Draft saved privately.',$tool,$sid);
}
$history=[];
foreach (si_query('SELECT * FROM lg_si_drafts WHERE author=? AND feature=? ORDER BY id DESC LIMIT 100',[$uid,$tool]) as $row) {
    if (!$row['student_id'] || isset($kids[$row['student_id']])) $history[$row['id']]=$row;
}
$edit=null;
if (isset($_GET['edit'])) {
    $edit=$history[(int)$_GET['edit']]??null;
    si_require($edit && (int)$edit['student_id']===$sid);
}
$current=$edit['category']??($occasion?(str_starts_with($occasion['category'],'Birthday')?'Birthday':'Special day'):null)??($_GET['category']??'');
?>
<div class="si-split">
<form class="si-box" data-writer="<?= $tool ?>" method="post">
<?php si_csrf(); ?>
<h2>1 · Context</h2>
<div class="si-grid">
<label>Topic<select name="category"><?php foreach ($categories as $group=>$topics): ?><optgroup label="<?= e($group) ?>"><?php si_select($topics,$current); ?></optgroup><?php endforeach; ?></select></label>
<label>Audience<select name="audience"><?php si_select($audiences); ?></select></label>
<?php if($kids): ?><label>Class<select name="grade"><option value="">Any assigned class</option><?php si_select($grades,$kid['grade']??''); ?></select></label>
<?php si_picker($kids,$sid); endif; ?>
</div>
<small>Names and class stay in school. Use [Child] in your notes and personalise after review.</small>
<label>What happened or what do you need?
<textarea name="facts" maxlength="2500" placeholder="Type in English, Malayalam or Manglish. You can also use your keyboard microphone."><?= e($occasion?$occasion['title'].' · '.$occasion['occurs']:'') ?></textarea></label>
<div class="si-row"><button type="button" data-outline>Start with a template</button></div>
<div class="si-grid"><label>Write in<select name="language"><?php si_select(SI_LANG); ?></select></label>
<label>Tone<select name="tone"><?php si_select(SI_TONES); ?></select></label></div>
<?php if ($tool==='academic'): ?><label><input type="checkbox" name="evidence"> Comments and reports are based on my recorded observations.</label><?php endif; ?>
<label><input type="checkbox" name="safe"> I removed names, personal contacts and identifying details from the notes and draft before AI use.</label>
<div class="si-row">
<?php foreach (SI_OPERATIONS as $op): ?><button type="button" data-operation="<?= $op ?>" <?= si_config('OPENAI_KEY')?'':'disabled' ?>><?= $op ?></button><?php endforeach; ?></div>
<div role="status"><?= si_config('OPENAI_KEY')?'':'AI offline · You can still write, save and review a draft.' ?></div>
<h2>2 · Review</h2>
<label>Editable draft<textarea rows="7" name="draft" required maxlength="4000"><?= e($edit['body']??'') ?></textarea></label>
<label><input type="checkbox" name="reviewed"> I checked the facts, audience and wording.</label>
<div class="si-row"><button name="save" value="draft">Save draft</button><button type="submit" name="save" value="approve">Approve for copy</button></div>
<small>Each save creates a new version. Nothing is sent or published.</small>
</form>
<section class="si-box"><h2>My recent writing</h2>
<?php if (!$history): ?><p class="hint">Your drafts and approved copies will appear here.</p><?php endif; ?>
<?php foreach($history as $row): ?>
<details class="si-box"><summary><?= e($row['category'].' · '.($row['approved']?'Approved':'Draft')) ?>
<small><?= e(($row['student_id']?si_name($kids[$row['student_id']]).' · ':'').$row['created_at']) ?></small></summary>
<p class="draft"><?= e($row['body']) ?></p>
<form method="post" class="si-row"><?php si_csrf(); ?><input type="hidden" name="student" value="<?= (int)$row['student_id'] ?>">
<a href="?tool=<?= $tool ?>&amp;student=<?= (int)$row['student_id'] ?>&amp;edit=<?= $row['id'] ?>">Edit a copy</a>
<?php if ($row['approved']): ?><button type="button" data-copy>Copy</button><?php endif; ?>
<button name="remove" value="<?= $row['id'] ?>">Delete</button></form></details>
<?php endforeach; ?></section></div>
