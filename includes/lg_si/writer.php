<?php
declare(strict_types=1);
$choices=array_merge(...array_values($categories));
$audiences=['Parent or guardian','Class families','School community','Staff','Public social media'];
$multi=in_array($tool,['message','photo'],true);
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
    $selected=si_recipients($_POST,$kids,$kid,$tool);
    si_check(in_array($category,$choices,true),'Review the writing topic.');
    $approved=($_POST['save']??'')==='approve';
    si_check(!$approved || isset($_POST['reviewed']),'Confirm the facts and wording before approval.');
    $copies=si_recipient_copies($body,$selected);
    si_save_copies($uid,$tool,$category,$copies,$approved);
    $notice=count($copies)>1 ? count($copies).($approved?' copies approved. Nothing was sent.':' private drafts saved.') :
        ($approved?'Approved for manual use. Nothing was sent.':'Draft saved privately.');
    si_done($notice,$tool,$sid?:($tool==='photo'?(int)array_key_first($copies):0));
}
$history=[];
foreach (si_query('SELECT * FROM lg_si_drafts WHERE author=? AND feature=? ORDER BY id DESC LIMIT 100',[$uid,$tool]) as $row) {
    if (!$row['student_id'] || isset($kids[$row['student_id']])) $history[$row['id']]=$row;
}
$edit=null;
if (isset($_GET['edit'])) {
    $edit=$history[(int)$_GET['edit']]??null;
    si_require($edit && (int)$edit['student_id']===$sid);
    if ($multi && $kid) {
        // Restore the placeholder before reusing a private copy for another child.
        $name=trim($kid['first_name']);
        if ($name!=='') $edit['body']=preg_replace('/(?<![\p{L}\p{M}])'.preg_quote($name,'/').'(?![\p{L}\p{M}])/u','[Child]',$edit['body']);
    }
}
$current=$edit['category']??($occasion?(str_starts_with($occasion['category'],'Birthday')?'Birthday':'Special day'):null)??($_GET['category']??'');
?>

<form class="si-box si-compose" data-writer="<?= $tool ?>" method="post">
<?php si_csrf(); ?>
<div>
<h2>1 · Context</h2>
<div class="si-grid">
<label>Topic<select name="category"><?php foreach ($categories as $group=>$topics): ?><optgroup label="<?= e($group) ?>"><?php si_select($topics,$current); ?></optgroup><?php endforeach; ?></select></label>
<label>Audience<select name="audience"><?php si_select($audiences); ?></select></label>
<?php if ($kids && !$multi) si_picker($kids,$sid); ?>
</div>
<?php if ($kids && $multi): ?>
<div data-people>
<div class="si-row"><strong>Students</strong><small data-count aria-live="polite"></small></div>
<div data-chips></div>
<details <?= $sid?'':'open' ?>><summary>Choose by name</summary>
<label><input type="search" aria-label="Find a student" placeholder="Search student names" autocomplete="off"></label>
<div class="si-people">
<?php $duplicates=array_count_values(array_map(fn($k)=>mb_strtolower(si_name($k)),$kids));
foreach ($kids as $id=>$s): $name=si_name($s); ?>
<label><input type="checkbox" name="students[]" value="<?= (int)$id ?>" data-first="<?= e(trim($s['first_name'])) ?>" <?= $id===$sid?'checked':'' ?>> <?= e($name) ?><?= $duplicates[mb_strtolower($name)]>1?' · '.e($s['grade']).' #'.(int)$id:'' ?></label>
<?php endforeach; ?>
<small hidden data-empty>No matching student</small>
</div></details>
</div>
<?php endif; ?>
<small>Use [Child] for a first name. <?= $multi?'Each selected student gets a separate private draft. Leave everyone unchecked for a general message.':'Choose a student to personalise the draft.' ?></small>
<label>What happened or what do you need?
<textarea name="facts" maxlength="2500" placeholder="Type in English, Malayalam or Manglish. You can also use your keyboard microphone."><?= e($occasion?$occasion['title'].' · '.$occasion['occurs']:'') ?></textarea></label>
<div class="si-row"><button type="button" data-outline>Start with a template</button></div>
<div class="si-grid"><label>Write in<select name="language"><?php si_select(SI_LANG); ?></select></label>
<label>Tone<select name="tone"><?php si_select(SI_TONES); ?></select></label></div>
<?php if ($tool==='academic'): ?><label><input type="checkbox" name="evidence"> Comments and reports are based on my recorded observations.</label><?php endif; ?>
<label><input type="checkbox" name="safe"> I removed names, personal contacts and identifying details from the notes and draft before AI use.</label>
<div class="si-row">
<?php foreach (SI_OPERATIONS as $op): ?><button type="button" data-operation="<?= $op ?>" <?= si_config('OPENAI_KEY')?'':'disabled' ?>><?= $op ?></button><?php endforeach; ?></div>
</div><div>
<h2>2 · Review</h2>
<div role="status"><?= si_config('OPENAI_KEY')?'':'AI offline · You can still write, save and review a draft.' ?></div>
<label>Editable draft<textarea rows="7" name="draft" required maxlength="4000"><?= e($edit['body']??'') ?></textarea></label>
<?php if ($multi): ?><div data-preview aria-live="polite"></div><?php endif; ?>
<label><input type="checkbox" name="reviewed"> I checked the facts, audience and wording.</label>
<div class="si-row"><button name="save" value="draft">Save draft</button><button type="submit" name="save" value="approve">Approve for copy</button></div>
<small>Each save creates a new version. Nothing is sent or published.</small>
</div></form>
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
<?php endforeach; ?></section>
