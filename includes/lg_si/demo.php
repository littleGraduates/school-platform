<?php
declare(strict_types=1);
require_once __DIR__.'/examples.php';
$offline=PHP_SAPI==='cli';
if ($offline) { $live=false; $brand='Little Graduates'; }
function si_demo_asset(string $file): string {
    $path='/assets/img/'.$file;
    if (PHP_SAPI!=='cli') return $path;
    $mime=str_ends_with($file,'.png')?'image/png':'image/svg+xml';
    return 'data:'.$mime.';base64,'.base64_encode(file_get_contents(dirname(__DIR__,2).$path));
}
?>
<!doctype html>
<html lang="en"><head>
<meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1">
<title>LG SI · Teacher demo</title>
<style>
<?php readfile(__DIR__.'/../../assets/css/lg-si-demo.css'); ?>
</style></head>
<body>
<header><img src="<?= si_demo_asset('logo.png') ?>" alt=""><div><strong><?= htmlspecialchars($brand,ENT_QUOTES,'UTF-8') ?></strong><small>LG SI · Teacher demo</small></div>
<button id="reset">↻ Start over</button></header>
<main>
<section class="hero"><div><b><?= $live?'Live AI available':'Offline examples' ?> · Fictional students</b>
<h1>One note, two families.</h1><p>Start with a classroom moment. Review a private message for each family.</p></div>
<img alt="" src="<?= si_demo_asset('school-supplies.svg') ?>"></section>
<div class="columns">
<section class="card"><h2><span>1</span> Pick an example</h2>
<div id="topics" class="row"></div>
<h3>Select students by name</h3>
<div class="row" id="people"></div>
<h3>Teacher’s note</h3><div id="note"></div>
<small>[Child] becomes a first name after writing. The sample names stay on this device.</small>
<label for="lang">Write in</label>
<select id="lang"><option>English</option><option>Malayalam</option><option>Manglish</option></select>
<?php if ($live): ?><input type="hidden" id="csrf" value="<?= htmlspecialchars(csrf_token(),ENT_QUOTES,'UTF-8') ?>"><?php endif; ?>
<button class="primary" id="make"><?= $live?'Write with LG SI':'Show sample drafts' ?> →</button>
</section>
<section class="card preview"><h2><span>2</span> Review together</h2>
<div class="row"><button id="short" aria-pressed="false">Shorten</button><button id="translate">Translate</button>
<?php if ($live): ?><button id="example">Use sample</button><?php endif; ?></div>
<p id="status" role="status"></p><div id="results"></div>
<div id="empty"><img alt="" src="<?= si_demo_asset('school-check.svg') ?>"><strong>Your drafts will appear here</strong><p>Try the same note in Malayalam or Manglish.</p></div>
</section>
</div><footer>Demo only · No real student records · Nothing is saved or sent to families</footer>
</main>
<script type="application/json" id="samples"><?= json_encode(SI_EXAMPLES,JSON_HEX_TAG|JSON_UNESCAPED_UNICODE|JSON_THROW_ON_ERROR) ?></script>
<script>
<?php readfile(__DIR__.'/../../assets/js/lg-si-demo.js'); ?>
</script></body></html>
