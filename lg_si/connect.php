<?php
declare(strict_types=1);
require __DIR__.'/../includes/lg_si/bootstrap.php';
require_once __DIR__.'/../includes/lg_si/ai.php';
require_once __DIR__.'/../includes/lg_si/provision.php';
si_require($me['role']==='admin' && isset($rights['admin']) && empty($_SESSION['_app_workspace']));
si_require(!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS']!=='off');
header("Content-Security-Policy: default-src 'none'; form-action 'self'; base-uri 'none'; frame-ancestors 'none'");
header('X-Frame-Options: DENY');
$path=si_private_key_path();
si_require($path!=='' && is_writable(dirname($path)) && !file_exists($path) && !is_link($path)
    && function_exists('curl_init') && !si_config('OPENAI_KEY')
    && !getenv('LG_SI_OPENAI_KEY_FILE') && empty(app_config()['lg_si']['openai_key_file']));
$error='';
if ($post) {
    try {
        si_log($uid,'admin','connection test');
        si_install_key($path,trim((string)($_POST['secret']??'')));
        si_log($uid,'admin','OpenAI connected');
        si_done('OpenAI connected. The test used only sample text.','admin');
    } catch (Throwable $e) {
        $label=in_array($e->getMessage(),[...SI_PROVIDER_ERRORS,'storage'],true)?$e->getMessage():'setup';
        $error='Connection failed ('.$label.'). Check project access and private storage.';
        http_response_code(422);
    }
}
?>
<!doctype html><html lang="en"><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1">
<title>LG SI · Connect OpenAI</title>
<main>
<a href="/lg_si/index.php?tool=admin">← LG SI settings</a>
<h1>Connect OpenAI</h1>
<p>Use a dedicated production project key with Chat Completions request access only.</p>
<p>LG SI will test one sample word and save the key privately on the school server. This page closes after setup.</p>
<?php if ($error): ?><p role="alert"><?= e($error) ?></p><?php endif; ?>
<form method="post" autocomplete="off"><?php si_csrf(); ?>
<p><label>OpenAI project key <input name="secret" type="password" maxlength="508" autocomplete="new-password" required></label></p>
<button>Test and connect</button>
</form></main></html>
