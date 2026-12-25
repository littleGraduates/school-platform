<?php
if (empty($detail) || !isset($user)) exit;
$r = $detail;
$canAssign = isset($actions['assign']);
$showAssign = $canAssign && !$r['assigned_active'] && $r['status']!=='review';
$hidden = static function () use ($r): void { md_token(); ?>
    <input type="hidden" name="id" value="<?= (int)$r['id'] ?>">
    <input type="hidden" name="version" value="<?= (int)$r['version'] ?>">
<?php };
?>
<div class="md-cap">
    <span><?= md_reference($r['id']) ?> <?= md_badge($r) ?></span>
    <a aria-label="Close" data-dismiss href="<?= e(md_link($f)) ?>"><?= md_icon('close') ?></a>
</div>
<div class="md-body">
    <?php if (in_array($posted,['new','update'],true)): ?><p class="md-success" role="status"><?= $posted==='new'?'Report received. Track it under Reported by me.':'Update saved.' ?></p><?php endif; ?>
    <span class="md-prio md-<?= $r['priority'] ?>"><?= MD_PRIORITIES[$r['priority']] ?></span> · <?= MD_CATEGORIES[$r['category']] ?>
    <h2 id="md-title"><?= e($r['summary']) ?></h2>
    <p class="md-location"><?= md_icon('pin') ?><?= e($r['area']) ?> · <?= e($r['branch_name']) ?></p>
    <?php if ($r['priority']==='urgent' && !$r['closed_at']): ?><p class="md-warning">Keep children away from any immediate hazard and contact the school lead directly.</p><?php endif; ?>
    <?php if ($r['description'] && $r['description']!==$r['summary']): ?><div class="md-note"><?= e($r['description']) ?></div><?php endif; ?>
    <?php if ($r['voice']): ?><audio aria-label="Voice report" controls preload="metadata" src="/maintenance/media.php?id=<?= $r['id'] ?>&amp;kind=voice"></audio><?php endif; ?>
    <?php if ($r['photo']): ?><a href="/maintenance/media.php?id=<?= $r['id'] ?>&amp;kind=photo" target="_blank" rel="noopener"><img class="md-evidence" alt="Issue photo" src="/maintenance/media.php?id=<?= $r['id'] ?>&amp;kind=photo"></a><?php endif; ?>
    <?php if ($r['legacy_id'] && user_has_module($user,'logbook')): ?><a href="/logbook/view.php?id=<?= (int)$r['legacy_id'] ?>">Original logbook entry</a><?php endif; ?>
    <div class="md-facts">
        <span>Assigned to<b><?= $r['assigned_active']?e($r['assignee']):'Unassigned' ?></b></span>
        <span><?= $r['closed_at']?'Time to close':'Age' ?><b><?= md_age($r) ?> · <?= md_due($r) ?></b></span>
    </div>
    <?php if ($r['status']==='waiting' || $r['status']==='review'):
        $keyEvent = $r['status']==='waiting' ? 'Waiting' : 'Submitted for review';
        foreach ($events as $entry):
            if ($entry['action_label'] !== $keyEvent) continue; ?>
            <h3><?= $r['status']==='waiting' ? 'What’s blocking the work' : 'Fix to verify' ?></h3>
            <div class="md-note"><?= e($entry['note']) ?></div>
        <?php break; endforeach; endif; ?>
    <?php if ($canAssign): ?>
    <details class="md-edit" <?= $showAssign?'open':'' ?>>
        <summary><?= $r['assigned_active']?'Edit assignment, priority or due date':'Assign responsibility' ?></summary>
        <form class="md-form" method="post" action="<?= e(md_link($f)) ?>">
            <?php $hidden(); ?>
            <input type="hidden" name="action" value="assign">
            <label class="md-label">Assigned to<select name="assignee_id"><?php md_options([''=>'Unassigned']+$people,$r['assignee_id']); ?></select></label>
            <div class="md-pair">
                <label class="md-label">Priority<select name="priority"><?php md_options(MD_PRIORITIES,$r['priority']); ?></select></label>
                <label class="md-label">Due date<input type="date" name="due_on" data-today="<?= date('Y-m-d') ?>" required value="<?= e($r['due_on']) ?>"></label>
            </div>
            <label class="md-label">Issue summary<input name="summary" required maxlength="140" value="<?= e($r['summary']) ?>"></label>
            <p role="alert" hidden></p>
            <button class="md-btn md-primary" type="submit">Save details</button>
        </form>
    </details>
    <?php endif; ?>
    <?php unset($actions['assign']); if ($actions): ?>
        <form class="md-form md-progress" method="post" action="<?= e(md_link($f)) ?>">
            <?php $hidden(); ?>
            <label class="md-label">Action<select name="action"><?php md_options($actions,array_key_first($actions)); ?></select></label>
            <label class="md-label">Note<textarea name="note" rows="2" maxlength="2000" placeholder="What changed? Include the next step or fix."></textarea></label>
            <p role="alert" hidden></p>
            <button class="md-btn md-primary" type="submit"><?= e(reset($actions)) ?></button>
        </form>
    <?php endif; ?>
    <h3 class="md-history">Activity</h3>
    <ol class="md-timeline">
        <?php foreach ($events as $event): ?>
            <li><strong><?= e($event['action_label']) ?></strong><small><?= e($event['name']??'Former staff') ?> · <?= date('j M Y, g:i a',strtotime($event['created_at'])) ?></small>
                <?php if ($event['note']!==''): ?><div class="md-note"><?= e($event['note']) ?></div><?php endif; ?>
            </li>
        <?php endforeach; ?>
        <li><strong><?= $r['legacy_id']?'Reported in logbook':'Issue reported' ?></strong><small><?= e($r['reporter']??'Former staff') ?> · <?= date('j M Y, g:i a',strtotime($r['created_at'])) ?></small></li>
    </ol>
</div>
