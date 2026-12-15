<?php
declare(strict_types=1);
if (PHP_SAPI !== 'cli') exit(1);

// One approved production cohort. Never seed permissions from the migration
// or from a user's role at login. The marker commits with the grants.
function si_rollout_admins(): void {
    db()->beginTransaction();
    try {
        si_check((bool)si_query('SELECT id FROM lg_si_settings WHERE id=1 FOR UPDATE')->fetchColumn(),'Settings missing.');
        if (!si_query("SELECT 1 FROM lg_si_log WHERE actor=0 AND action='initial admin rollout' LIMIT 1")->fetchColumn()) {
            si_check(!si_query('SELECT 1 FROM lg_si_permissions LIMIT 1 FOR UPDATE')->fetchColumn(),'Review existing grants.');
            $admins=si_query("SELECT id,role,active FROM users WHERE role='admin' AND active=1 ORDER BY id FOR UPDATE")->fetchAll();
            si_check((bool)$admins,'No active administrators.');
            $permissions=[SI_BASE,...array_map('si_key',array_keys(SI_FEATURES))];
            foreach ($admins as $admin) {
                $id=(int)$admin['id'];
                foreach ($permissions as $permission) {
                    si_query('INSERT INTO lg_si_permissions(user_id,permission) VALUES(?,?)',[$id,$permission]);
                }
                si_check(si_rights($admin)===SI_FEATURES,'Admin rights verification failed.');
                si_log(0,'admin','permissions',$id,implode(',',$permissions));
            }
            si_check((int)si_query('SELECT COUNT(*) FROM lg_si_permissions')->fetchColumn()===count($permissions)*count($admins),'Unexpected grants.');
            si_log(0,'admin','initial admin rollout',null,(string)count($admins));
        }
        db()->commit();
    } catch (Throwable $e) {
        db()->rollBack();
        throw $e;
    }
}
if (realpath($_SERVER['SCRIPT_FILENAME'])===__FILE__) {
    if ($argc!==2 || realpath($argv[1])!==realpath(getenv('HOME').'/thelittlegraduates.in/mtt')) exit(1);
    require_once $argv[1].'/includes/auth.php';
    require_once $argv[1].'/includes/lg_si/access.php';
    restore_exception_handler();
    date_default_timezone_set(app_config()['app']['timezone']??'Asia/Kolkata');
    si_rollout_admins();
    echo "LG SI ready\n";
}
