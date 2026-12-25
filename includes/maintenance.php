<?php
declare(strict_types=1);

const MD_CATEGORIES = [
    'repair' => 'Repairs', 'water' => 'Water & plumbing', 'power' => 'Electrical',
    'safety' => 'Safety', 'play' => 'Play equipment', 'space' => 'Space & access',
    'clean' => 'Cleaning', 'supplies' => 'Supplies', 'tech' => 'Technology', 'other' => 'Other'
];
const MD_STATES = ['new'=>'Reported', 'working'=>'In progress', 'waiting'=>'Waiting',
    'review'=>'For review', 'closed'=>'Closed'];
const MD_PRIORITIES = ['routine'=>'Routine', 'soon'=>'High', 'urgent'=>'Urgent'];
const MD_DAYS = ['routine'=>7, 'soon'=>2, 'urgent'=>0];
const MD_AGES = ['fresh'=>'0–2 days', 'recent'=>'3–6 days', 'old'=>'7–13 days', 'stale'=>'14+ days'];

function maintenance_can_view(array $report, array $user): bool
{
    $uid = (int)($user['id'] ?? 0);
    return $uid > 0 && ($user['role'] === 'admin' || (int)$report['reporter_id'] === $uid || (int)$report['assignee_id'] === $uid);
}

function md_text(array $data, string $key, int $length, bool $required = false): string
{
    $v = $data[$key] ?? '';
    if (!is_string($v) || !mb_check_encoding($v, 'UTF-8') || mb_strlen(trim($v)) > $length) {
        throw new InvalidArgumentException("Use up to $length characters for $key.");
    }
    if ($required && trim($v) === '') throw new InvalidArgumentException("Enter the $key.");
    return trim($v);
}

function md_reference(int $id): string
{
    return 'M-' . str_pad((string)$id,4,'0',STR_PAD_LEFT);
}

function md_actions(array $r, array $user): array
{
    $admin = $user['role'] === 'admin';
    $reporter = (int)$r['reporter_id'] === (int)$user['id'];
    $worker = $admin || (int)$r['assignee_id'] === (int)$user['id'];
    if (!maintenance_can_view($r,$user)) return [];
    if ($r['status'] === 'closed') return $admin || $reporter ? ['reopen'=>'Reopen'] : [];
    $actions = [];
    if ($r['status'] === 'review') {
        if ($admin) $actions['close'] = 'Verify & close';
        if ($admin || $reporter) $actions['return'] = 'Send back';
    } elseif ($worker) {
        if ($r['status'] !== 'working') $actions['start'] = $r['status']==='waiting' ? 'Resume work' : 'Start work';
        if ($r['status'] !== 'waiting') $actions['wait'] = 'Mark waiting';
        $actions['resolve'] = 'Submit for review';
    }
    if ($admin) $actions['assign'] = 'Save details';
    return $actions + ['note'=>'Add update'];
}

// Insert inbox items in the same transaction as the change. Never include a
// complaint or a recording in email or in an unrelated staff member's inbox.
function md_alert(PDO $db, array $r, int $actor, string $event): void
{
    $title = ($r['priority']==='urgent' ? 'Urgent · ' : '') . 'Maintenance ' . md_reference((int)$r['id']);
    $sql = "INSERT INTO notifications (user_id, category, event_type, title, body, link, email_status)
        SELECT id, 'system', 'maintenance', ?, ?, ?, 'skipped' FROM users
        WHERE active=1 AND id<>? AND (role='admin' OR id IN (?,?))";
    $db->prepare($sql)->execute([$title,$event,'/maintenance/index.php?id='.$r['id'],$actor,$r['reporter_id'],$r['assignee_id']]);
}

function md_create(PDO $db, array $user, array $data, array $files): int
{
    $area = md_text($data,'area',120,true);
    $detail = md_text($data,'description',2000);
    $priority = md_text($data,'priority',12);
    $category = md_text($data,'category',24);
    $key = md_text($data,'request_key',32);
    $branch = md_text($data,'branch_id',10);
    $uid = (int)$user['id'];
    if (!isset(MD_PRIORITIES[$priority], MD_CATEGORIES[$category]) || !preg_match('/^[a-f0-9]{32}$/D',$key)) {
        throw new InvalidArgumentException('Check the category and urgency, or reload the page.');
    }
    $check = $db->prepare('SELECT id FROM id_card_branches WHERE id=?');
    $check->execute([$branch]);
    if (!ctype_digit($branch) || !$check->fetchColumn()) throw new InvalidArgumentException('Choose a school branch.');
    $existing = $db->prepare('SELECT id FROM maintenance_reports WHERE reporter_id=? AND request_key=?');
    $existing->execute([$uid,$key]);
    if ($id = $existing->fetchColumn()) return (int)$id;
    $saved = maintenance_media_save($files);
    if ($detail === '' && !$saved['photo'] && !$saved['voice']) throw new InvalidArgumentException('Describe the issue, record a voice note or add a photo.');
    try {
        $db->beginTransaction();
        $summary = $detail !== '' ? mb_substr(preg_replace('/\s+/u',' ',$detail),0,120)
            : MD_CATEGORIES[$category] . ($saved['voice'] ? ' · Voice report' : ' · Photo report');
        $due = date('Y-m-d', strtotime('+'.MD_DAYS[$priority].' days'));
        $db->prepare('INSERT INTO maintenance_reports
            (branch_id,reporter_id,category,area,summary,description,priority,due_on,photo,voice,request_key)
            VALUES (?,?,?,?,?,?,?,?,?,?,?)')->execute([$branch,$uid,$category,$area,$summary,$detail,$priority,$due,
                $saved['photo'],$saved['voice'],$key]);
        $id = (int)$db->lastInsertId();
        md_alert($db,['id'=>$id, 'priority'=>$priority, 'reporter_id'=>$uid, 'assignee_id'=>null],$uid,'New report · '.MD_CATEGORIES[$category]);
        $db->commit();
        return $id;
    } catch (Throwable $e) {
        if ($db->inTransaction()) $db->rollBack();
        maintenance_media_remove($saved);
        if ($e instanceof PDOException && ($e->errorInfo[1] ?? null) === 1062) {
            $existing->execute([$uid,$key]);
            if ($id = $existing->fetchColumn()) return (int)$id;
        }
        throw $e;
    }
}

function md_update(PDO $db, array $user, array $data): int
{
    $id = (int)md_text($data,'id',10);
    $action = md_text($data,'action',12);
    $note = md_text($data,'note',2000);
    $uid = (int)$user['id'];
    $db->beginTransaction();
    try {
        $q = $db->prepare('SELECT * FROM maintenance_reports WHERE id=? FOR UPDATE');
        $q->execute([$id]);
        $r = $q->fetch();
        if (!$r || !maintenance_can_view($r,$user)) throw new InvalidArgumentException('This request is unavailable.');
        if ((int)md_text($data,'version',10) !== (int)$r['version']) {
            throw new InvalidArgumentException('This request has changed. Reload to see the latest update before continuing.');
        }
        if (!isset(md_actions($r,$user)[$action])) throw new InvalidArgumentException('This action is unavailable.');
        if ($note === '' && !in_array($action,['start','assign','close'],true)) {
            throw new InvalidArgumentException('Please include a note explaining this update.');
        }
        $events = ['note'=>'Added an update', 'start'=>'Started work', 'resolve'=>'Submitted for review',
            'wait'=>'Waiting', 'return'=>'Sent back for more work', 'close'=>'Verified and closed', 'reopen'=>'Reopened'];
        if ($action === 'assign') {
            $person = md_text($data,'assignee_id',10);
            $priority = md_text($data,'priority',12);
            $due = md_text($data,'due_on',10,true);
            $summary = md_text($data,'summary',140,true);
            $date = DateTimeImmutable::createFromFormat('!Y-m-d',$due);
            if (!$date || $date->format('Y-m-d') !== $due || $due < '1000-01-01' || !isset(MD_PRIORITIES[$priority])) {
                throw new InvalidArgumentException('Check the priority and due date.');
            }
            $changes = [];
            if ((string)$r['assignee_id'] !== $person) {
                if ($person !== '') {
                    $staff = $db->prepare('SELECT name FROM users WHERE active=1 AND id=?');
                    $staff->execute([$person]);
                    $name = $staff->fetchColumn();
                    if (!ctype_digit($person) || $name === false) throw new InvalidArgumentException('Choose an active staff member.');
                    $changes[] = 'Assigned to '.$name;
                } else {
                    $changes[] = 'Removed assignment';
                }
                $r['assignee_id'] = $person === '' ? null : (int)$person;
            }
            if ($r['priority'] !== $priority) $changes[] = 'Priority set to '.MD_PRIORITIES[$priority];
            if ($r['due_on'] !== $due) $changes[] = 'Due '.date('d M Y',strtotime($due));
            if ($r['summary'] !== $summary) $changes[] = 'Edited summary';
            if (!$changes) throw new InvalidArgumentException('Change a detail before saving.');
            $r['priority'] = $priority;
            $r['summary'] = $summary;
            $r['due_on'] = $due;
            $events['assign'] = implode(' · ',$changes);
        }
        $r['status'] = ['start'=>'working','wait'=>'waiting','resolve'=>'review','return'=>'working',
            'close'=>'closed','reopen'=>'new'][$action] ?? $r['status'];
        $r['closed_at'] = $action==='close' ? date('Y-m-d H:i:s') : null;
        $db->prepare('UPDATE maintenance_reports SET assignee_id=?, priority=?, due_on=?, summary=?, status=?,
            closed_at=?, version=version+1, updated_at=NOW() WHERE id=?')->execute([$r['assignee_id'],$r['priority'],
                $r['due_on'],$r['summary'],$r['status'],$r['closed_at'],$id]);
        $db->prepare('INSERT INTO maintenance_events (report_id,actor_id,action_label,note) VALUES (?,?,?,?)')
            ->execute([$id,$uid,$events[$action],$note]);
        md_alert($db,$r,$uid,$action==='assign' ? 'Assignment or details updated' : $events[$action]);
        $db->commit();
        return $id;
    } catch (Throwable $e) {
        $db->rollBack();
        throw $e;
    }
}
