<?php
declare(strict_types=1);
require __DIR__.'/../includes/lg_si/bootstrap.php';
require_once __DIR__.'/../includes/lg_si/ai.php';
si_require($post && in_array($tool,['message','academic','poster','photo'],true));
header('Content-Type: application/json; charset=utf-8');
try {
    $messages=si_prompt($tool,$_POST,$kid);
    si_check(si_config('OPENAI_KEY')!=='','AI service is not configured. Write a draft manually.');
    $result=si_generate($uid,$tool,$messages);
    si_require(isset(si_rights($me)[$tool]) && (!$sid || si_students($me,$sid)));
    echo json_encode(['text'=>$result],JSON_THROW_ON_ERROR);
} catch (DomainException $e) {
    http_response_code(422);echo json_encode(['error'=>$e->getMessage()]);
} catch (Throwable $e) {http_response_code(503);echo '{"error":"LG SI is temporarily unavailable."}';}
