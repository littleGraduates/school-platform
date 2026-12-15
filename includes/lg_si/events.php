<?php
declare(strict_types=1);
$month=si_date(($_GET['month']??date('Y-m')).'-01');
$monthKey=$month->format('Y-m');
$media=['poster'=>[],'photo'=>[]];
$messages=[];
if ($kid) {
    if (si_consent($kid)) foreach (si_query("SELECT id,kind,label,created_at FROM lg_si_media WHERE student_id=? AND approved=1 AND created_at>NOW()-INTERVAL ? DAY ORDER BY id DESC",[$sid,$settings['retention_days']]) as $row) {
        if (isset($rights[$row['kind']])) $media[$row['kind']][$row['id']]=$row['label'].' · '.$row['created_at'];
    }
    if (isset($rights['message'])) foreach (si_query("SELECT id,category,created_at FROM lg_si_drafts WHERE student_id=? AND author=? AND approved=1 AND feature='message'",[$sid,$uid]) as $row) {
        $messages[$row['id']]=$row['category'].' · '.$row['created_at'];
    }
}
if ($post) {
    si_require((bool)$kid);
    if (isset($_POST['event'])) {
        $event=si_query('SELECT * FROM lg_si_events WHERE id=? AND student_id=?',[(int)$_POST['event'],$sid])->fetch();
        si_require($event && ((int)$event['author']===$uid || isset($rights['admin'])));
        if (isset($_POST['delete'])) si_query('DELETE FROM lg_si_events WHERE id=?',[$event['id']]);
        else {
            si_check(isset($_POST['approve']),'Review the event.');
            si_query('UPDATE lg_si_events SET approved=1 WHERE id=?',[$event['id']]);
        }
        si_log($uid,'events',isset($_POST['delete'])?'removed':'approved',(int)$event['id']);
        si_done('Event updated.','events',$sid,['month'=>$monthKey]);
    }
    $category=si_field('category',40);
    $date=si_date(si_field('date',10))->format('Y-m-d');
    $title=si_field('title',100);
    $remind=si_field('remind',3,false);
    si_check(in_array($category,SI_OCCASIONS,true) && in_array($remind,['','0','1','3','7','14','30'],true),'Check the event and reminder.');
    if ($category==='Birthday') {
        si_check(!$kid['dob'] || si_birthdays([$kid],$date,$date),'Use the student’s recorded birthday or select Birthday celebration.');
        $title='Birthday';
    }
    $linked=[];
    foreach (['photo'=>$media['photo'],'poster'=>$media['poster'],'message'=>$messages] as $kind=>$options) {
        $ref=(int)($_POST[$kind]??0);
        si_require(!$ref || isset($options[$ref]));
        $linked[]=$ref?:null;
    }
    try {
        si_query('INSERT INTO lg_si_events(author,student_id,category,title,occurs,description,notes,remind,photo_id,poster_id,draft_id) VALUES(?,?,?,?,?,?,?,?,?,?,?)',
            [$uid,$sid,$category,$title,$date,si_field('description',1200,false),si_field('notes',1200,false),$remind===''?null:$remind,...$linked]);
    } catch (PDOException $e) {
        if (($e->errorInfo[1]??0)===1062) throw new DomainException('This occasion is already in the calendar.');
        throw $e;
    }
    si_log($uid,'events','created',(int)db()->lastInsertId());
    si_done('Event saved for review.','events',$sid,['month'=>substr($date,0,7)]);
}
$scope=$kid?[$sid=>$kid]:$kids;
$events=si_occasions($scope,$monthKey.'-01',$month->format('Y-m-t'));
?>
<section class="si-box">
<form class="si-row"><input type="hidden" name="tool" value="events"><?php si_picker($kids,$sid); ?>
<label>Month<input type="month" name="month" value="<?= $monthKey ?>"></label><button>Show calendar</button></form>
<div class="si-row">
<a href="?tool=events&amp;student=<?= $sid ?>&amp;month=<?= $month->modify('-1 month')->format('Y-m') ?>">← Previous</a>
<h2><?= $month->format('F Y') ?></h2>
<a href="?tool=events&amp;student=<?= $sid ?>&amp;month=<?= $month->modify('+1 month')->format('Y-m') ?>">Next →</a></div>
<div class="si-month">
<?php foreach (['Mon','Tue','Wed','Thu','Fri','Sat','Sun'] as $day) echo "<small>$day</small>";
for ($i=1;$i<=$month->format('t');$i++):
    $d=$monthKey.'-'.sprintf('%02d',$i); ?>
<?php if (!empty($events[$d])): ?><a href="#day-<?= $d ?>" style="grid-column:<?= date('N',strtotime($d)) ?>"><?= $i ?><small>● <?= count($events[$d]) ?></small></a>
<?php else: ?><span style="grid-column:<?= date('N',strtotime($d)) ?>"><?= $i ?></span><?php endif; ?>
<?php endfor; ?></div>
<?php if (!$events): ?><p>No events this month.</p><?php endif; ?>
<?php foreach ($events as $day=>$group): ?><h3 id="day-<?= $day ?>"><?= date('D j M',strtotime($day)) ?></h3>
<?php foreach ($group as $event):
$id=(int)$event['student_id']; ?>
<div class="si-box">
<a href="?tool=events&amp;student=<?= $id ?>&amp;month=<?= $monthKey ?>"><?= e(si_name($kids[$id])) ?></a> · <?= e($event['title']) ?>
<small><?= e($event['category']) ?> · <?= $event['approved']?'Approved':'Needs approval' ?> · <?= $event['remind']===null?'No reminder':($event['remind']?$event['remind'].' days before':'On the day') ?></small>
<p><?= e($event['description']??'') ?></p><small><?= e($event['notes']??'') ?></small>
<div class="si-row">
<?php if (isset($rights['poster'])): ?><a href="?tool=poster&amp;student=<?= $id ?>&amp;occasion=<?= (int)($event['id']??0) ?>">Create poster</a><?php endif; ?>
<?php if (isset($rights['message'])): ?><a href="?tool=message&amp;student=<?= $id ?>&amp;occasion=<?= (int)($event['id']??0) ?>&amp;category=Birthday">Draft WhatsApp message</a><?php endif; ?>
<?php if ($sid===$id):
foreach ($media as $kind=>$available) if (isset($available[$event[$kind.'_id']??0])) echo '<a href="media.php?tool='.$kind.'&amp;asset='.(int)$event[$kind.'_id'].'">View '.$kind.'</a>';
if (isset($messages[$event['draft_id']??0])) echo '<a href="?tool=message&amp;student='.$id.'&amp;edit='.(int)$event['draft_id'].'">View message</a>';
endif; ?></div>
<?php if (isset($event['id']) && ((int)$event['author']===$uid || isset($rights['admin']))): ?>
<form class="si-row" method="post"><?php si_csrf(); ?><input type="hidden" name="student" value="<?= $id ?>"><input type="hidden" name="event" value="<?= $event['id'] ?>">
<?php if (!$event['approved']): ?><button type="submit" name="approve">Approve event</button><?php endif; ?>
<button name="delete" data-confirm-event>Delete event</button></form>
<?php endif; ?></div>
<?php endforeach; endforeach; ?></section>
<section class="si-box"><h2>Add an occasion</h2>
<form method="post"><?php si_csrf(); ?>
<div class="si-grid"><?php si_picker($kids,$sid,true); ?>
<label>Category<select name="category"><?php si_select(SI_OCCASIONS,'Birthday celebration'); ?></select></label>
<label>Title<input name="title" required maxlength="100"></label>
<label>Date<input type="date" name="date" required value="<?= $monthKey===date('Y-m')?date('Y-m-d'):$monthKey.'-01' ?>"></label>
<label>LG SI reminder<select name="remind"><option value="">Off</option><?php foreach ([0,1,3,7,14,30] as $n): ?><option value="<?= $n ?>"><?= $n?$n.' days before':'On the day' ?></option><?php endforeach; ?></select></label></div>
<label>Description<textarea name="description" maxlength="1200"></textarea></label>
<label>Internal notes<textarea name="notes" maxlength="1200"></textarea></label>
<?php if (!$sid): ?><small>Open a student’s calendar to attach approved work and view history.</small><?php endif; ?>
<div class="si-grid"><?php foreach ($media+['message'=>$messages] as $kind=>$options): if (!$options) continue; ?>
<label>Approved <?= $kind ?><select name="<?= $kind ?>"><option value="">None</option>
<?php foreach ($options as $ref=>$title): ?><option value="<?= $ref ?>"><?= e($title) ?></option><?php endforeach; ?></select></label>
<?php endforeach; ?></div><button type="submit">Save for review</button></form></section>
<?php if ($kid): ?><section class="si-box"><h2>Student event history</h2>
<?php foreach(si_query('SELECT occurs,title,approved FROM lg_si_events WHERE student_id=? ORDER BY occurs DESC',[$sid]) as $r): ?>
<p><a href="?tool=events&amp;student=<?= $sid ?>&amp;month=<?= substr($r['occurs'],0,7) ?>#day-<?= $r['occurs'] ?>"><?= e($r['occurs'].' · '.$r['title']) ?></a> · <?= $r['approved']?'Approved':'Draft' ?></p>
<?php endforeach; ?></section><?php endif; ?>
