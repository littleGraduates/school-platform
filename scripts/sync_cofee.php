<?php
declare(strict_types=1);
if (PHP_SAPI!=='cli') { http_response_code(404); exit; }
require_once __DIR__.'/../includes/db.php';
require_once __DIR__.'/../includes/functions.php';
require_once __DIR__.'/../includes/cofee_sync.php';
date_default_timezone_set('Asia/Kolkata');
ini_set('display_errors','0');
try {
    $options=getopt('',['inbox:','branch:','date:','apply','expect-members:','expect-paid:','expect-link:','collections-only']);
    $end=$options['date']??date('Y-m-d');
    $branch=$options['branch']??app_setting('cofee_branch_name','The Little Graduates');
    fa_date($end);
    $base=realpath($options['inbox']??'');
    fa_check(isset($options['inbox']) && $base && is_dir($base) &&
        !str_starts_with($base.'/',realpath(__DIR__.'/..').'/'),'Use --inbox=/private/path outside the school website.');
    $folder=$base.'/'.$end;
    fa_check(is_dir($folder) && !is_link($folder) && !(fileperms($folder)&0077),'Missing private dated folder or permissions are not 0700.');
    $paths=[];
    $reports=isset($options['collections-only'])?['collections'=>'Collection Report']:array_diff_key(CF_FILES,['members'=>true]);
    foreach (CF_GROUPS + $reports as $kind=>$label) {
        $files=glob($folder.'/'.$kind.'.{csv,xlsx}',GLOB_BRACE);
        fa_check(count($files)===1 && !is_link($files[0]),'Supply one '.$kind.' CSV or XLSX.');
        if (isset(CF_GROUPS[$kind])) $paths['members'][]=$files[0];
        else $paths[$kind]=$files[0];
    }
    $checks=[];
    if (isset($options['expect-members'])) $checks['members']=(int)$options['expect-members'];
    if (isset($options['expect-paid'])) $checks['received']=cf_amount($options['expect-paid']);
    if (isset($options['expect-link'])) $checks['by_link']=cf_amount($options['expect-link']);
    $result=cf_sync(db(),$paths,$branch,$end,isset($options['apply']),null,$checks);
    echo cf_json(['action'=>$result['action'],'start'=>$result['start'],'end'=>$result['end'],
        'amount_unit'=>'paise','stats'=>$result['stats'],'blocked'=>$result['blocks']]).PHP_EOL;
    if ($result['blocks']) exit(1);
    exit($result['stats']['unassigned'] || $result['stats']['review'] || $result['stats']['flagged_rows'] || $result['stats']['school_only'] || $result['stats']['unrecorded'] ? 2 : 0);
} catch (Throwable $e) {
    fwrite(STDERR,($e instanceof DomainException?$e->getMessage():'Could not read reports or save snapshot. Check the database, migration 085 and file format.').PHP_EOL);
    exit(1);
}
