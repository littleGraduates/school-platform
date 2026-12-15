<?php
declare(strict_types=1);
if (PHP_SAPI!=='cli') exit;
require_once __DIR__.'/../lg_si_test.php';
require_once __DIR__.'/../../includes/auth.php';
restore_exception_handler();
ini_set('display_errors','1');
if ((require __DIR__.'/../../includes/config.php')['db']['host']!=='lg-dev-db') exit(1);
foreach(['lg_si_permissions','lg_si_settings','lg_si_log','users'] as $table) db()->exec("CREATE TEMPORARY TABLE $table AS SELECT * FROM $table orig WHERE 0");
db()->exec("ALTER TABLE lg_si_log MODIFY id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY, MODIFY created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP");
db()->exec("INSERT INTO lg_si_settings(id,daily_limit) VALUES (1,2)");
db()->exec("INSERT INTO users(id,name,pin_hash,role) VALUES(1,'Demo','disabled','admin')");
$u=['id'=>1,'role'=>'admin'];
si_test(!si_rights($u));
si_grant($u,1,[SI_BASE,si_key('message')]);
si_test(array_keys(si_rights($u))===['message']);
si_test(si_generate(1,'message',$msg,fn()=>['Hello',100,20])==='Hello');
try {si_generate(1,'message',$msg,fn()=>throw new RuntimeException('private value'));si_test(false);}catch(DomainException $e){}
try {si_generate(1,'message',$msg,fn()=>['Error',1,1]);si_test(false);}catch(DomainException $e){}
si_test(si_query("SELECT detail FROM lg_si_log WHERE action='failed'")->fetchColumn()==='provider');
si_grant($u,1,[]);
si_test(!si_rights($u));
echo "Default deny, revocation, simulated generation, safe failure and quota OK\n";
db()->exec('CREATE TEMPORARY TABLE students AS SELECT * FROM students orig WHERE 0');
db()->exec("INSERT INTO students(id,first_name,grade,teacher_id,is_active,enrollment_status) VALUES
 (1,'One','Class',5,1,'enrolled'),(2,'Two','Class',3,1,'enrolled'),(3,'Three','Class',5,0,'withdrawn')");
$teacher=['id'=>5,'role'=>'teacher','modules'=>['students']];
si_test(array_keys(si_students($teacher))===[1]);
si_test(!si_students($teacher,2));
si_test(!si_students(['modules'=>[]]+$teacher));
db()->exec("CREATE TEMPORARY TABLE lg_si_events AS SELECT * FROM lg_si_events orig WHERE 0");
db()->exec("INSERT INTO lg_si_events(id,author,student_id,category,title,occurs,description,notes) VALUES
(1,5,1,'Birthday','Birthday','2027-02-28','',''), (2,3,2,'Birthday','Birthday','2027-02-28','','')");
$kids=[1=>['id'=>1,'dob'=>'2020-02-29']];
$events=si_occasions($kids,'2027-02-01','2027-03-01');
si_test(count($events['2027-02-28'])===1 && isset($events['2027-02-28']['b1']['id']));
echo "Staff assignment, withdrawal, duplicate birthdays and event isolation OK\n";

require_once __DIR__.'/../../.github/scripts/rollout-lg-si.php';
db()->exec("INSERT INTO users(id,name,pin_hash,role,active) VALUES
 (2,'Second','disabled','admin',1),(3,'Inactive','disabled','admin',0),
 (4,'Other','disabled','non_teaching',1),(5,'Teacher','disabled','teacher',1)");
$roster=fn()=>si_query('SELECT id,role,active FROM users ORDER BY id')->fetchAll();
$before=$roster();
db()->exec("UPDATE lg_si_settings SET disabled='events' WHERE id=1");
try {si_rollout_admins();si_test(false);} catch(DomainException $e) {}
si_test(!si_query('SELECT 1 FROM lg_si_permissions')->fetchColumn());
db()->exec("UPDATE lg_si_settings SET disabled='' WHERE id=1");
si_rollout_admins();
si_test($before===$roster());
foreach ($before as $row) si_test(si_rights($row)===($row['id']<=2?SI_FEATURES:[]));
si_test(!si_rights(['id'=>2,'role'=>'teacher','modules'=>['students']]));
si_test(!si_rights(['active'=>0]+$u));
si_grant($u,2,[]);
db()->exec('UPDATE users SET active=1 WHERE id=3');
si_rollout_admins();
si_test(si_rights($u)===SI_FEATURES && !si_rights($before[1]) && !si_rights($roster()[2]));
si_test((int)si_query("SELECT COUNT(*) FROM lg_si_log WHERE action='initial admin rollout'")->fetchColumn()===1);
echo "Admin cohort, rollback, demotion, inactive staff and re-deploy after revocation OK\n";

db()->exec("CREATE TEMPORARY TABLE lg_si_drafts AS SELECT * FROM lg_si_drafts orig WHERE 0");
db()->exec("ALTER TABLE lg_si_drafts MODIFY id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY, MODIFY created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP");
si_save_copies(1,'message','Appreciation',[1=>'First copy',2=>'Second copy'],false);
si_test(si_query('SELECT student_id,body FROM lg_si_drafts ORDER BY id')->fetchAll(PDO::FETCH_KEY_PAIR)===[1=>'First copy',2=>'Second copy']);
si_test((int)si_query("SELECT COUNT(*) FROM lg_si_log WHERE action='draft' AND actor=1")->fetchColumn()===2);
db()->exec("ALTER TABLE lg_si_drafts ADD UNIQUE KEY one_per_child (student_id)");
try {
    si_save_copies(1,'message','Appreciation',[3=>'Must roll back',1=>'Duplicate'],true);
    si_test(false);
} catch(PDOException $e) {si_test($e->getCode()==='23000');}
si_test((int)si_query('SELECT COUNT(*) FROM lg_si_drafts')->fetchColumn()===2);
si_test(!si_query("SELECT 1 FROM lg_si_log WHERE action='approved'")->fetchColumn());
echo "Separate draft records and rollback on partial failure OK\n";
