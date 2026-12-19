<?php
declare(strict_types=1);
require __DIR__.'/../includes/lg_si/bootstrap.php';
require_once __DIR__.'/../includes/lg_si/ai.php';
require_once __DIR__.'/../includes/lg_si/media.php';
require_once __DIR__.'/../includes/lg_si/calendar.php';
$occasion=null;
if (isset($_GET['occasion']) && (int)$_GET['occasion']) {
    si_require($sid && isset($rights['events']));
    $occasion=si_query('SELECT title,occurs,category FROM lg_si_events WHERE student_id=? AND id=?',[$sid,(int)$_GET['occasion']])->fetch();
    si_require((bool)$occasion);
}
$pageTitle='LG SI';
$home='/lg_si/index.php';
$parts=__DIR__.'/../includes/lg_si/';
$description=['message'=>'Turn quick notes into messages for families or staff.','poster'=>'Make birthday cards and school announcements.','photo'=>'See who needs a photo and write weekly highlights.','events'=>'Plan celebrations and follow up on reminders.','academic'=>'Prepare classroom plans and evidence-based comments.','admin'=>'Review usage, privacy and school branding.'];
$art=['message'=>'school-day','poster'=>'school-supplies','photo'=>'social-camera','events'=>'school-check','academic'=>'school-supplies','admin'=>'school-check'];
ob_start();
try {
    if (!$tool) {
        si_require(!$post);
        if (isset($rights['message'])) echo '<a class="si-link" href="/lg_si/demo.php" target="_blank" rel="noopener">Open teacher demo · Fictional students ↗</a>';
        if (isset($rights['events'])) si_reminders(si_students($me));
        if (isset($rights['photo']) && ($n=si_missing(si_students($me)))) echo '<p class="note"><a href="?tool=photo">This week · '.$n.' students still need photos →</a></p>';
        echo '<div class="si-cards">';
        foreach ($rights as $k=>$label) { ?>
            <a class="si-tile" href="?tool=<?= $k ?>"><img alt="" src="/assets/img/<?= $art[$k] ?>.svg"><strong><?= e($label) ?> →</strong><?= e($description[$k]) ?></a>
        <?php }
        echo '</div>';
    } else {
        if (!is_file($parts.$tool.'.php')) { http_response_code(503); echo 'Workspace unavailable.'; }
        else require $parts.$tool.'.php';
    }
} catch (Throwable $ex) {
    if (db()->inTransaction()) db()->rollBack();
    ob_clean();
    http_response_code($ex instanceof DomainException?422:500);
    echo '<p role="alert">'.e($ex instanceof DomainException?$ex->getMessage():'Unable to complete this action. Please try again.').'</p><a href="?tool='.e($tool).'">Back to workspace</a>';
}
$content=ob_get_clean();
require __DIR__.'/../includes/header.php';
?>
<div class="si">
<div class="si-row si-head"><a href="<?= $home ?>">LG SI</a><a href="/today.php">Close ×</a></div>
<h1><?= e($rights[$tool]??'What are you working on?') ?></h1>
<?php if ($tool): ?><nav class="si-row"><?php foreach ($rights as $k=>$title): ?><a <?= $k===$tool?'aria-current="page"':'' ?> href="?tool=<?= $k ?>"><?= e($title) ?></a><?php endforeach; ?></nav><?php endif; ?>
<?= $content ?>
</div>
<script src="/assets/js/lg-si.js?v=<?= filemtime(__DIR__.'/../assets/js/lg-si.js') ?>" defer></script>
<?php require __DIR__.'/../includes/footer.php'; ?>
