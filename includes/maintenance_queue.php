<?php
declare(strict_types=1);

const MD_AGE_SQL = 'GREATEST(0,DATEDIFF(COALESCE(r.closed_at,CURDATE()),r.created_at))';
const MD_FROM = " FROM maintenance_reports r
    LEFT JOIN users a ON a.id=r.assignee_id LEFT JOIN users p ON p.id=r.reporter_id
    LEFT JOIN id_card_branches b ON b.id=r.branch_id ";
const MD_FIELDS = 'SELECT r.*, a.name assignee, a.active assigned_active, p.name reporter, b.name branch_name, '
    . MD_AGE_SQL . ' age_days, (r.status<>\'closed\' AND r.due_on<CURDATE()) overdue ';

function md_filters(array $in, bool $admin): array
{
    $filters = [];
    foreach (['view','category','status','owner','branch','q','sort','age','priority','page','report'] as $key) {
        $v = $in[$key] ?? '';
        if (is_string($v) && trim($v)!=='') $filters[$key] = mb_substr(trim($v),0,100);
    }
    if (!$admin) unset($filters['owner'],$filters['report']);
    return $filters;
}

function md_scope(array $u, array $f): array
{
    $where = '1=1';
    $params = [];
    if ($u['role'] !== 'admin') {
        $where .= ' AND (r.reporter_id=? OR r.assignee_id=?)';
        $params = [$u['id'],$u['id']];
    }
    if (isset($f['branch'])) {
        $where .= ' AND r.branch_id=?';
        $params[] = (int)$f['branch'];
    }
    return [$where,$params];
}

function md_queue_where(array $u, array $f): array
{
    [$where,$params] = md_scope($u,$f);
    $view = $f['view'] ?? 'open';
    if ($view !== 'all') $where .= $view === 'closed' ? " AND r.status='closed'" : " AND r.status<>'closed'";
    $where .= match ($view) {
        'unassigned' => ' AND (r.assignee_id IS NULL OR COALESCE(a.active,0)=0)',
        'urgent' => " AND r.priority='urgent'",
        'late' => ' AND r.due_on<CURDATE()',
        'review' => " AND r.status='review'",
        'mine' => ' AND r.assignee_id='.(int)$u['id'],
        'sent' => ' AND r.reporter_id='.(int)$u['id'],
        default => ''
    };
    if (($f['owner'] ?? '')==='none') {
        $where .= ' AND (r.assignee_id IS NULL OR COALESCE(a.active,0)=0)';
        unset($f['owner']);
    }
    foreach (['status'=>'status','category'=>'category','owner'=>'assignee_id','priority'=>'priority'] as $filter=>$field) {
        if (isset($f[$filter])) {
            $where .= " AND r.$field=?";
            $params[] = $f[$filter];
        }
    }
    $buckets = ['fresh'=>'BETWEEN 0 AND 2','recent'=>'BETWEEN 3 AND 6','old'=>'BETWEEN 7 AND 13','stale'=>'>=14'];
    if (isset($buckets[$f['age'] ?? ''])) $where .= ' AND '.MD_AGE_SQL.' '.$buckets[$f['age']];
    if (isset($f['q'])) {
        $where .= " AND (r.id=? OR LOCATE(?, CONCAT_WS(' ',r.summary,r.description,r.area,a.name,p.name,b.name))>0
            OR EXISTS (SELECT 1 FROM maintenance_events e WHERE e.report_id=r.id AND LOCATE(?,e.note)>0))";
        $params[] = preg_match('/^(?:M-?|#)?(\d+)$/iD',$f['q'],$match) ? (int)$match[1] : 0;
        array_push($params, $f['q'], $f['q']);
    }
    return [$where,$params];
}

function md_stats(PDO $db, array $u, array $f): array
{
    [$where,$values] = md_scope($u,$f);
    $sql = "SELECT COUNT(*) AS total, SUM(r.priority='urgent') urgent, SUM(r.status='review') review,
        SUM(r.assignee_id IS NULL OR COALESCE(a.active,0)=0) unassigned, SUM(r.due_on<CURDATE()) late,
        SUM(r.assignee_id=?) mine, SUM(r.reporter_id=?) sent " . MD_FROM . "WHERE r.status<>'closed' AND $where";
    $q = $db->prepare($sql);
    $q->execute([$u['id'],$u['id'],...$values]);
    return array_map('intval',$q->fetch());
}

function md_list(PDO $db, array $u, array $f, bool $export=false): array
{
    [$where,$values] = md_queue_where($u,$f);
    $order = match($f['sort'] ?? '') {
        'oldest'=>'r.created_at', 'latest'=>'r.created_at DESC', 'due'=>'r.due_on',
        default=>"r.status='closed', r.priority='urgent' DESC, r.due_on<CURDATE() DESC, r.priority='soon' DESC, r.due_on"
    };
    $from = MD_FROM.'WHERE '.$where;
    $count = $db->prepare('SELECT COUNT(*)'.$from);
    $count->execute($values);
    $total = (int)$count->fetchColumn();
    $pages = max(1,(int)ceil($total/24));
    $page = min($pages,max((int)($f['page'] ?? 1),1));
    $limit = $export ? '' : ' LIMIT 24 OFFSET '.(($page-1)*24);
    $q = $db->prepare(MD_FIELDS.$from." ORDER BY $order, r.id DESC".$limit);
    $q->execute($values);
    return [$total,$pages,$page,$q];
}

function md_aging(PDO $db, array $user, array $filters): array
{
    [$where,$values] = md_scope($user,$filters);
    $age = MD_AGE_SQL;
    $q = $db->prepare("SELECT IF(a.active=1,a.id,0) owner_id, IF(a.active=1,a.name,'Unassigned') owner,
        COUNT(*) total, SUM(r.due_on<CURDATE()) late, MAX($age) oldest,
        SUM($age<=2) fresh, SUM($age BETWEEN 3 AND 6) recent, SUM($age BETWEEN 7 AND 13) old, SUM($age>=14) stale "
        .MD_FROM."WHERE r.status<>'closed' AND $where GROUP BY owner_id, owner ORDER BY oldest DESC,owner");
    $q->execute($values);
    return $q->fetchAll();
}

function md_export(PDO $db, array $user, array $filters): never
{
    if ($user['role'] !== 'admin') { http_response_code(403); exit; }
    [, , , $rows] = md_list($db,$user,$filters,true);
    header('Content-Type: text/csv; charset=utf-8');
    header('Content-Disposition: attachment; filename="maintenance-'.date('Y-m-d').'.csv"');
    $out = fopen('php://output','w');
    fwrite($out,"\xEF\xBB\xBF");
    fputcsv($out,['Reference','Issue','Category','Branch','Area','Priority','Status','Assigned to','Reported by',
        'Reported','Due date','Age (days)','Overdue','Last update','Closed'],',','"','');
    foreach ($rows as $row) {
        $cells = [md_reference($row['id']),$row['summary'],MD_CATEGORIES[$row['category']],$row['branch_name'],$row['area'],
            MD_PRIORITIES[$row['priority']],MD_STATES[$row['status']],$row['assigned_active']?$row['assignee']:'Unassigned',
            $row['reporter'],$row['created_at'],$row['due_on'],$row['age_days'],$row['overdue']?'Yes':'No',$row['updated_at'],$row['closed_at']];
        fputcsv($out,array_map(static fn($v)=>preg_match('/^[\s\x00-\x1f]*[=+@-]/u',(string)$v) ? "'".$v : $v,$cells),',','"','');
    }
    fclose($out);
    exit;
}
