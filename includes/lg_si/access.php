<?php
declare(strict_types=1);
const SI_FEATURES=['message'=>'Message Studio','poster'=>'Creative Studio','photo'=>'Weekly Photo Studio','events'=>'Student Events','academic'=>'Academic Assistant','admin'=>'LG SI settings'];
const SI_BASE='LG_SI_ACCESS';
function si_key(string $feature): string { return 'LG_SI_'.strtoupper($feature).'_ACCESS'; }
function si_query(string $sql,array $args=[]): PDOStatement {
    $st=db()->prepare($sql);
    $st->execute($args);
    return $st;
}
function si_require(bool $allowed): void {
    if (!$allowed) { http_response_code(403); exit('LG SI access denied.'); }
}
function si_check(bool $ok,string $message): void {
    if (!$ok) throw new DomainException($message);
}
function si_settings(): array { return si_query('SELECT * FROM lg_si_settings WHERE id=1')->fetch(); }
function si_rights(array $user): array {
    if (isset($user['active']) && !$user['active']) return [];
    try {
        $grants=si_query('SELECT permission FROM lg_si_permissions WHERE user_id=?',[$user['id']])->fetchAll(PDO::FETCH_COLUMN);
        if (!in_array(SI_BASE,$grants,true)) return [];
        // A former administrator needs a fresh, staff-specific grant.
        if ($user['role']!=='admin' && in_array(si_key('admin'),$grants,true)) return [];
        $off=explode(',',si_settings()['disabled']);
        $out=[];
        foreach (SI_FEATURES as $key=>$label) {
            if (!in_array(si_key($key),$grants,true) || in_array($key,$off,true)) continue;
            if ($key==='admin' && $user['role']!=='admin') continue;
            if (in_array($key,['photo','events'],true) && !si_class_access($user)) continue;
            $out[$key]=$label;
        }
        return $out;
    } catch (Throwable $e) { return []; } // Existing school pages also work before migration.
}
function si_class_access(array $u): bool {
    return user_has_module($u,'students') || user_has_module($u,'montessori');
}
function si_students(array $u,int $id=0): array {
    if (!si_class_access($u)) return [];
    $args=[];
    $sql="SELECT id,first_name,last_name,grade,dob,photo_consent,consent_given FROM students
          WHERE is_active=1 AND enrollment_status='enrolled'";
    if ($u['role']!=='admin') { $sql.=' AND teacher_id=?'; $args[]=$u['id']; }
    if ($id) { $sql.=' AND id=?'; $args[]=$id; }
    return array_column(si_query($sql.' ORDER BY grade,first_name,last_name',$args)->fetchAll(),null,'id');
}
function si_consent(array $s): bool {
    return (int)$s['photo_consent']===1 && ($s['consent_given']===null || (int)$s['consent_given']===1);
}
function si_log(int $uid,string $feature,string $action,?int $id=null,?string $detail=null): int {
    si_query('INSERT INTO lg_si_log(actor,feature,action,object_id,detail,created_at) VALUES(?,?,?,?,?,NOW())',[$uid,$feature,$action,$id,$detail]);
    return (int)db()->lastInsertId();
}
function si_grant(array $actor,int $id,array $chosen): void {
    si_require($actor['role']==='admin');
    db()->beginTransaction();
    try {
        $target=si_query('SELECT role,active FROM users WHERE id=? FOR UPDATE',[$id])->fetch();
        si_check((bool)$target,'User missing.');
        $allowed=[SI_BASE];
        foreach (SI_FEATURES as $k=>$label) if ($k!=='admin' || $target['role']==='admin') $allowed[]=si_key($k);
        si_check(!array_diff($chosen,$allowed),'Invalid grant.');
        $new=in_array(SI_BASE,$chosen,true)?array_intersect($allowed,$chosen):[];
        si_check(!$new || $target['active'],'Inactive accounts cannot receive LG SI access.');
        $before=si_query('SELECT permission FROM lg_si_permissions WHERE user_id=?',[$id])->fetchAll(PDO::FETCH_COLUMN);
        si_query('DELETE FROM lg_si_permissions WHERE user_id=?',[$id]);
        foreach ($new as $p) si_query('INSERT INTO lg_si_permissions VALUES(?,?)',[$id,$p]);
        si_log((int)$actor['id'],'admin','permissions',$id,implode(',',$before).' → '.implode(',',$new));
        db()->commit();
    } catch (Throwable $e) { db()->rollBack(); throw $e; }
}
