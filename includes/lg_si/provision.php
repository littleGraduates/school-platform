<?php
declare(strict_types=1);

// The caller supplies a server-only path. No replacement or retrieval through the UI.
function si_install_key(string $path, #[\SensitiveParameter] string $secret): void {
    si_check((bool)preg_match('/^sk-proj-[a-zA-Z0-9_-]{30,500}$/D',$secret),'Use a restricted OpenAI project key.');
    si_check($path!=='' && !file_exists($path) && !is_link($path),'Setup unavailable.');
    si_provider([
        ['role'=>'system','content'=>'Connection test. Respond with the single word Ready.'],
        ['role'=>'user','content'=>'Ready']
    ],$secret);
    $mask=umask(0077);
    try {
        $out=@fopen($path,'xb');
        if (!$out) throw new RuntimeException('storage');
        try {
            $ok=fwrite($out,$secret)===strlen($secret) && fflush($out) && (fileperms($path)&0077)===0;
        } finally {
            fclose($out);
            if (empty($ok)) unlink($path);
        }
        if (!$ok) throw new RuntimeException('storage');
    } finally { umask($mask); }
}
