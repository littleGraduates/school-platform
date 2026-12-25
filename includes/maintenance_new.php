<?php if (!isset($branches,$user)) exit; ?>
<dialog class="md-sheet" id="md-new" aria-labelledby="md-new-title" <?= isset($_GET['new'])?'open':'' ?>>
<form class="md-form" enctype="multipart/form-data" method="post" action="<?= e(md_link($f)) ?>">
    <?php md_token(); ?>
    <input type="hidden" name="action" value="create">
    <input type="hidden" name="request_key" value="<?= bin2hex(random_bytes(16)) ?>">
    <div class="md-cap"><h2 id="md-new-title">Report an issue</h2>
        <a aria-label="Close" data-dismiss href="<?= e(md_link($f)) ?>"><?= md_icon('close') ?></a>
    </div>
    <div class="md-body">
        <h3>What needs attention?</h3>
        <p>A voice note, photo or short description is enough.</p>
        <div class="md-capture">
            <button type="button" id="md-record" class="md-btn md-voice"><?= md_icon('mic') ?><span>Record voice</span></button>
            <label class="md-btn"><?= md_icon('photo') ?>Add photo<input type="file" name="photo" accept="image/jpeg,image/png,image/webp"></label>
        </div>
        <div id="md-record-status" role="status"></div>
        <div class="md-preview" id="md-audio" hidden><audio controls preload="metadata"></audio><button type="button" data-remove="voice">Remove</button></div>
        <div class="md-preview" id="md-picture" hidden><img alt="Photo preview"><button type="button" data-remove="photo">Remove</button></div>
        <textarea name="description" rows="2" maxlength="2000" aria-label="Describe the issue" placeholder="For example, the water pump won’t start."></textarea>
        <div class="md-hints"><label class="md-upload">Upload audio<input type="file" name="voice" accept="audio/*,.m4a,.webm"></label><span>Up to 4 MB each</span></div>
        <?php if (count($branches)>1): ?>
            <label class="md-label">Branch<select required name="branch_id"><?php md_options([''=>'Choose branch']+$branches,$f['branch']??''); ?></select></label>
        <?php else: ?><input type="hidden" name="branch_id" value="<?= (int)array_key_first($branches) ?>"><?php endif; ?>
        <label class="md-label">Where is it?<input name="area" maxlength="120" required placeholder="Room, area or equipment"></label>
        <div class="md-places"><?php foreach (['Playground','Classroom','Washroom','Kitchen','Other'] as $place): ?><button type="button" data-place><?= $place ?></button><?php endforeach; ?></div>
        <label class="md-label">Category<select name="category"><?php md_options(MD_CATEGORIES,'other'); ?></select></label>
        <fieldset><legend>How urgent is it?</legend>
            <div class="md-levels"><?php foreach (MD_PRIORITIES as $key=>$label): ?>
            <label><input type="radio" name="priority" value="<?= $key ?>" <?= $key==='routine'?'checked':'' ?>>
                <span><?= $label ?><small><?= ['routine'=>'7 days','soon'=>'2 days','urgent'=>'Today'][$key] ?></small></span>
            </label><?php endforeach; ?></div>
        </fieldset>
        <p class="md-warning" data-safety hidden>Immediate danger? Keep children away and call the school lead now. Do not wait for a reply here.</p>
        <p class="md-privacy">Visible to admins and the assigned person. Avoid capturing children or personal details.</p>
        <p role="alert" hidden></p>
    </div>
    <div class="md-bottom"><button type="submit" class="md-btn md-primary">Send report <?= md_icon('arrow') ?></button></div>
</form>
</dialog>
