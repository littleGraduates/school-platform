<?php
declare(strict_types=1);
si_require($me['role']==='admin');
if ($post) {
    $limit=(int)($_POST['daily_limit']??0);
    $days=(int)($_POST['days']??0);
    $color=si_field('accent',7);
    si_check($limit>=0 && $limit<=500 && $days>=1 && $days<=365 && (bool)preg_match('/^#[a-f0-9]{6}$/iD',$color),'Check colour, limit and retention.');
    $disabled=array_diff(array_keys(SI_FEATURES+SI_ACADEMIC),['admin'],(array)($_POST['enabled']??[]));
    $layouts=defined('SI_LAYOUTS') && isset($_POST['layouts_form'])?json_encode(array_intersect_key(array_flip((array)($_POST['layouts']??[])),SI_LAYOUTS),JSON_THROW_ON_ERROR):$settings['layouts'];
    si_query('UPDATE lg_si_settings SET daily_limit=?,retention_days=?,disabled=?,brand=?,accent=?,layouts=? WHERE id=1',
        [$limit,$days,implode(',',$disabled),si_field('brand',80),$color,$layouts]);
    si_log($uid,'admin','settings');
    si_done('Settings saved.','admin');
}
?>
<section class="si-box"><a href="/lg_si/access.php">Manage user access →</a>
<p>OpenAI · <?= e(SI_OPENAI_MODEL) ?> · <?= si_config('OPENAI_KEY') && function_exists('curl_init')?'Configured · see request history for availability':'Offline · server key or cURL missing' ?></p>
<?php if (!si_config('OPENAI_KEY') && si_private_key_path() && function_exists('curl_init')): ?>
<p><a href="/lg_si/connect.php">Connect OpenAI securely →</a></p>
<?php endif; ?>
<form method="post"><?php si_csrf(); ?>
<div class="si-grid">
<?php foreach (SI_FEATURES as $key=>$title): if ($key==='admin') continue; ?>
<label><input type="checkbox" name="enabled[]" value="<?= $key ?>" <?= in_array($key,explode(',',$settings['disabled']),true)?'':'checked' ?>> <?= e($title) ?></label>
<?php endforeach; ?></div>
<details><summary>Academic tools</summary><div class="si-grid">
<?php foreach (SI_ACADEMIC as $k=>$title): ?><label><input type="checkbox" name="enabled[]" value="<?= $k ?>" <?= isset(si_academic($settings)[$k])?'checked':'' ?>> <?= e($title) ?></label><?php endforeach; ?>
</div></details>
<div class="si-grid">
<label>Daily AI attempts per person<input name="daily_limit" type="number" min="0" max="500" value="<?= $settings['daily_limit'] ?>"></label>
<label>Media retention in days<input name="days" type="number" min="1" max="365" value="<?= $settings['retention_days'] ?>"></label>
<label>School name<input name="brand" maxlength="80" required value="<?= e($settings['brand']) ?>"></label>
<label>Brand colour<input name="accent" type="color" value="<?= e($settings['accent']) ?>"></label>
</div>
<?php if (defined('SI_LAYOUTS')): ?>
<h2>Approved designs</h2><img src="/assets/img/logo.png" width="48" alt="School logo">
<input type="hidden" name="layouts_form" value="1"><div class="si-grid">
<?php foreach(SI_LAYOUTS as $k=>$label): ?><label><input type="checkbox" name="layouts[]" value="<?= $k ?>" <?= isset(si_layouts($settings)[$k])?'checked':'' ?>> <?= e($label) ?></label><?php endforeach; ?></div>
<?php endif; ?>
<button>Save settings</button></form></section>
<section class="si-box"><h2>Usage in the last 30 days</h2>
<?php foreach(si_query("SELECT feature,COUNT(*) n,SUM(tokens_in+tokens_out) tokens, SUM(cost_usd) cost,COUNT(cost_usd) priced FROM lg_si_log WHERE action='generated' AND created_at>=NOW()-INTERVAL 30 DAY GROUP BY feature") as $r): ?>
<p><?= e(SI_FEATURES[$r['feature']]) ?> · <?= $r['n'] ?> generations · <?= $r['tokens'] ?> tokens · <?= $r['priced']==$r['n']?'estimated $'.e((string)$r['cost']):'Pricing unavailable' ?></p>
<?php endforeach; ?>
<small>Estimated costs use the rates set on the server. Provider bills are authoritative.</small>
<h2>Recent activity and errors</h2>
<?php foreach(si_query('SELECT l.*,u.name FROM lg_si_log l LEFT JOIN users u ON u.id=l.actor ORDER BY l.id DESC LIMIT 50') as $r): ?>
<p><?= e(implode(' · ',[$r['created_at'],$r['name']??'System',$r['feature'],$r['action'],$r['detail']])) ?></p>
<?php endforeach; ?></section>
