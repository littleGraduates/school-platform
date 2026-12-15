<?php
declare(strict_types=1);
// Run with php -d disable_functions=curl_init,curl_setopt_array,curl_exec,curl_getinfo
// This test refuses to run with real network primitives.
if (PHP_SAPI!=='cli' || function_exists('curl_init') || !defined('CURLOPT_POSTFIELDS')) exit(1);
require_once __DIR__.'/../lg_si_test.php';
putenv('LG_SI_OPENAI_KEY=placeholder');
if (!function_exists('curl_init')) {
    function curl_init(string $url) {
        si_test($url==='https://api.openai.com/v1/chat/completions');
        return true;
    }
    function curl_setopt_array($ch,array $args) {
        $body=json_decode($args[CURLOPT_POSTFIELDS],true,32,JSON_THROW_ON_ERROR);
        si_test($body['store']===false && $args[CURLOPT_TIMEOUT]<=25);
        si_test(count($body['messages'])===2 && $body['messages'][0]['role']==='system');
        si_test(!isset($body['tools']) && !str_contains($args[CURLOPT_POSTFIELDS],'private-photo'));
    }
    function curl_exec($ch) {
        if ($GLOBALS['status']!==200) return false;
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
foreach([429,503,0] as $status) {
    try {si_provider($request);throw new LogicException('Uncaught HTTP error');}
    catch(RuntimeException $e) {si_test(in_array($e->getMessage(),['rate','provider'],true));}
}
echo "Four text contexts, three languages, field filtering, timeout and HTTP errors OK\n";
