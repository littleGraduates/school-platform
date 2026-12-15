<?php
declare(strict_types=1);
// Run with php -d disable_functions=curl_init,curl_setopt_array,curl_exec,curl_getinfo
// This test refuses to run with real network primitives.
if (PHP_SAPI!=='cli' || function_exists('curl_init') || !defined('CURLOPT_POSTFIELDS')) exit(1);
require_once __DIR__.'/../lg_si_test.php';
function app_config(): array { return []; }
putenv('LG_SI_OPENAI_KEY');
$file=tmpfile();
fwrite($file,"file-placeholder\n");
fflush($file);
putenv('LG_SI_OPENAI_KEY_FILE='.stream_get_meta_data($file)['uri']);
si_test(si_config('OPENAI_KEY')==='file-placeholder');
putenv('LG_SI_OPENAI_KEY=placeholder');
si_test(si_config('OPENAI_KEY')==='placeholder');
fclose($file);
putenv('LG_SI_OPENAI_KEY_FILE');
putenv('LG_SI_HTTPS_PROXY=http://proxy.test');
putenv('LG_SI_CA_FILE=/example/ca.pem');
if (!function_exists('curl_init')) {
    function curl_init(string $url) {
        si_test($url==='https://api.openai.com/v1/chat/completions');
        return true;
    }
    function curl_setopt_array($ch,array $args) {
        $body=json_decode($args[CURLOPT_POSTFIELDS],true,32,JSON_THROW_ON_ERROR);
        si_test($body['temperature']===0.2);
        si_test($body['model']==='gpt-4.1-mini' && $body['max_completion_tokens']===700);
        si_test(in_array('Authorization: Bearer '.($GLOBALS['probeKey']??'placeholder'),$args[CURLOPT_HTTPHEADER],true));
        si_test(!str_contains($args[CURLOPT_POSTFIELDS],'placeholder'));
        si_test($args[CURLOPT_PROXY]==='http://proxy.test' && $args[CURLOPT_CAINFO]==='/example/ca.pem');
        si_test(!isset($args[CURLOPT_SSL_VERIFYPEER]) && !isset($args[CURLOPT_SSL_VERIFYHOST]));
        si_test($body['store']===false && $args[CURLOPT_TIMEOUT]<=25);
        si_test(count($body['messages'])===2 && $body['messages'][0]['role']==='system');
        si_test(!isset($body['tools']) && !str_contains($args[CURLOPT_POSTFIELDS],'private-photo'));
    }
    function curl_exec($ch) {
        if ($GLOBALS['status']===0) return false;
        if ($GLOBALS['status']!==200) return json_encode(['error'=>['code'=>$GLOBALS['code'],'message'=>'private value']]);
        return json_encode(['choices'=>[['finish_reason'=>'stop','message'=>['content'=>'Mocked draft']]],
            'usage'=>['prompt_tokens'=>123,'completion_tokens'=>15]]);
    }
    function curl_getinfo($ch,$field) {return $GLOBALS['status'];}
}
$status=200;
foreach (['message','photo','poster','academic'] as $feature) {
    foreach (SI_LANG as $lang) {
        $request=si_prompt($feature,['language'=>$lang,'tone'=>'Friendly and warm','operation'=>'Translate','safe'=>1,
            'facts'=>'ഇന്ന് · innu · today','image'=>'private-photo','notes'=>'private-photo'],null);
        si_test(si_provider($request)===['Mocked draft',123,15]);
    }
}
foreach([[401,'','authentication'],[403,'','access'],[429,'insufficient_quota','quota'],
         [429,'rate_limit_exceeded','rate'],[503,'','provider'],[0,'','connection']] as [$status,$code,$label]) {
    try {si_provider($request);throw new LogicException('Uncaught HTTP error');}
    catch(RuntimeException $e) {si_test($e->getMessage()===$label);}
}
echo "OpenAI request, four text contexts, three languages, field filtering and safe errors OK\n";

require_once __DIR__.'/../../includes/lg_si/provision.php';
$dir=sys_get_temp_dir().'/si-'.bin2hex(random_bytes(8));
mkdir($dir,0700);
$path=$dir.'/openai';
$probeKey='sk-proj-'.str_repeat('x',65);
try {
    $status=401;
    try {si_install_key($path,$probeKey);si_test(false);} catch(RuntimeException $e){si_test($e->getMessage()==='authentication');}
    si_test(!file_exists($path));
    $status=200;
    si_install_key($path,$probeKey);
    si_test((fileperms($path)&0777)===0600 && file_get_contents($path)===$probeKey);
    try {si_install_key($path,$probeKey.'a');si_test(false);} catch(DomainException $e){}
    si_test(file_get_contents($path)===$probeKey);
} finally {
    if (is_file($path)) unlink($path);
    rmdir($dir);
}
echo "Private key test before save, file permissions and no overwrite OK\n";
