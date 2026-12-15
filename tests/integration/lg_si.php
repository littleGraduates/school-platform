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
