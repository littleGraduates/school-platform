<?php
/**
 * postiz/index.php — Social media, built into MTT.
 *
 * Create posts, Reels and Stories, tick the school's channels (Facebook,
 * Instagram, …) and post now or schedule it. Below: what's scheduled and
 * what went out recently. Everything goes through the school's Postiz
 * (includes/postiz.php); staff never leave MTT or sign in to Postiz.
 * Access is gated by the `postiz` module (admins always have it).
 */
declare(strict_types=1);

require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/functions.php';
require_once __DIR__ . '/../includes/postiz.php';

$user    = require_module('postiz');
$isAdmin = ($user['role'] ?? '') === 'admin';
$tz      = new DateTimeZone(date_default_timezone_get());
$utc     = new DateTimeZone('UTC');
$self    = '/postiz/index.php';

$photoLimit = postiz_file_limit(POSTIZ_PHOTO_BYTES);
$videoLimit = postiz_file_limit(POSTIZ_VIDEO_BYTES);

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!$_POST && (int)($_SERVER['CONTENT_LENGTH'] ?? 0) > postiz_ini_limit('post_max_size')) {
        flash_set('error', 'The upload is too large for this server. Choose a smaller file.');
        redirect($self);
    }
    csrf_check();
    $action = (string)($_POST['action'] ?? '');
    try {
        if ($action === 'setup' && $isAdmin) {
            postiz_auto_setup((string)app_setting('app_name', 'Little Graduates'));
            flash_set('ok', 'Social media is set up. Now connect the school\'s pages below.');
            redirect($self);
        }
        if ($action === 'connect' && $isAdmin) {
            $scheme = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') ? 'https' : 'http';
            $back   = $scheme . '://' . ($_SERVER['HTTP_HOST'] ?? 'localhost') . $self . '?connected=1';
            header('Location: ' . postiz_connect_link((string)($_POST['provider'] ?? ''), $back), true, 303);
            exit;
        }
        if ($action === 'delete') {
            postiz_delete_post((string)($_POST['post_id'] ?? ''));
            flash_set('ok', 'Post removed from the schedule.');
            redirect($self);
        }
        if ($action !== 'create') redirect($self);

        $format = (string)($_POST['format'] ?? 'post');
        $content = trim(str_replace("\r\n", "\n", (string)($_POST['content'] ?? '')));
        if ($format === 'story' && $content !== '') throw new RuntimeException('Put Story text directly on your photo or video.');
        if ($format === 'post' && $content === '') throw new RuntimeException('Write something to post.');
        if (mb_strlen($content) > 2200) throw new RuntimeException('Keep the post under 2,200 characters (Instagram\'s limit).');

        $picked = array_map('strval', (array)($_POST['channels'] ?? []));
        $byId   = [];
        foreach (postiz_integrations() as $ch) if (!$ch['disabled']) $byId[$ch['id']] = $ch;
        $channels = array_values(array_intersect_key($byId, array_flip($picked)));
        if (!$channels) throw new RuntimeException('Pick at least one channel.');

        if (count($channels) !== count(array_unique($picked))) throw new RuntimeException('A page is no longer connected. Review the selected pages.');
        foreach ($channels as $channel) postiz_settings_for($channel['identifier'], $format);

        $whenUtc = null;
        if (($_POST['when'] ?? 'now') === 'schedule') {
            $local = DateTimeImmutable::createFromFormat('Y-m-d\TH:i', (string)($_POST['at'] ?? ''), $tz);
            if (!$local || $local->format('Y-m-d\TH:i') !== $_POST['at']) throw new RuntimeException('Choose the date and time to post.');
            if ($local < new DateTimeImmutable('+2 minutes', $tz)) throw new RuntimeException('Pick a time in the future.');
            $whenUtc = $local->setTimezone($utc);
        }

        $uploads = postiz_validate_uploads($format, $_FILES['photos'] ?? [], $channels);
        $images = [];
        foreach ($uploads as [$tmp, $ext, $mime]) {
            $images[] = postiz_upload($tmp, 'lg-' . bin2hex(random_bytes(6)) . '.' . $ext, $mime);
        }
        postiz_create_post($content, $channels, $whenUtc, $images, $format);
        $names = implode(', ', array_map(static fn($c) => $c['name'], $channels));
        flash_set('ok', $whenUtc
            ? 'Scheduled for ' . $whenUtc->setTimezone($tz)->format('D j M, g:i A') . ' on ' . $names . '.'
            : 'Posting now to ' . $names . '. It can take a minute to appear.');
        redirect($self);
    } catch (RuntimeException $ex) {
        flash_set('error', $action === 'setup'
            ? 'Social media setup failed. Check the Postiz address and account settings, then try again.'
            : $ex->getMessage());
        if ($action === 'create') {
            $_SESSION['postiz_draft'] = [
                'format' => $format,
                'content' => (string)($_POST['content'] ?? ''),
                'channels' => (array)($_POST['channels'] ?? []),
                'at' => ($_POST['when'] ?? '') === 'schedule' ? (string)($_POST['at'] ?? '') : '',
                'hadPhotos' => !empty($_FILES['photos']['name'][0]),
            ];
        }
        redirect($self);
    }
}

// First admin visit sets Postiz up by itself: no button, no sign-up.
if ($isAdmin && !postiz_configured() && postiz_base_url() !== '' && empty($_SESSION['postiz_setup_tried'])) {
    $_SESSION['postiz_setup_tried'] = true;
    try {
        postiz_auto_setup((string)app_setting('app_name', 'Little Graduates'));
        flash_set('ok', 'Social media is set up. Now connect the school\'s pages below.');
    } catch (RuntimeException $ex) {
        flash_set('error', 'Automatic setup failed. Check the Postiz address and account settings before retrying.');
    }
    redirect($self);
}

$draft = $_SESSION['postiz_draft'] ?? ['content' => '', 'channels' => []];
unset($_SESSION['postiz_draft']);

$error = '';
$channels = $upcoming = $recent = [];
if (postiz_configured()) {
    try {
        $channels = array_values(array_filter(postiz_integrations(), static fn($c) => !$c['disabled']));
        $now   = new DateTimeImmutable('now', $utc);
        $posts = postiz_list_posts($now->modify('-14 days'), $now->modify('+60 days'));
        foreach ($posts as $p) {
            $t = $p['date'] !== '' ? new DateTimeImmutable($p['date']) : $now;
            if ($t > $now && !in_array($p['state'], ['PUBLISHED', 'ERROR'], true)) $upcoming[] = $p + ['t' => $t];
            else $recent[] = $p + ['t' => $t];
        }
        usort($upcoming, static fn($a, $b) => $a['t'] <=> $b['t']);
        $recent = array_slice($recent, 0, 15);
    } catch (RuntimeException $ex) {
        $error = $ex->getMessage();
    }
}

$format = in_array($draft['format'] ?? '', ['reel', 'story'], true) ? $draft['format'] : 'post';
$hasMeta = (bool)array_intersect(POSTIZ_META, array_column($channels, 'identifier'));
$defaultAt = (new DateTimeImmutable('tomorrow 10:00', $tz))->format('Y-m-d\TH:i');
$minAt     = (new DateTimeImmutable('+3 minutes', $tz))->format('Y-m-d\TH:i');
if (($draft['at'] ?? '') >= $minAt) $defaultAt = $draft['at'];
$pageTitle = 'Social media';
require __DIR__ . '/../includes/header.php';

$stateLabel = static function (string $s): array {
    return match ($s) {
        'PUBLISHED' => ['Posted', 'pill-ok'],
        'ERROR'     => ['Failed', 'pill-warn'],
        'DRAFT'     => ['Draft', ''],
        default     => ['Scheduled', ''],
    };
};
?>

<div class="page-head social-head">
    <div>
        <h1>Social media</h1>
        <p class="muted"><?= $channels ? 'Share a post, Reel or Story with families.' : 'Share school updates with families.' ?></p>
    </div>
    <?php if ($channels && $isAdmin): ?><a class="btn btn-ghost" href="#connect-page">Connect another page</a><?php endif; ?>
</div>

<?php if (!postiz_configured()): ?>
    <div class="empty">
        <?php if (!$isAdmin): ?>
            <p>Social media isn't set up yet. Ask an admin to set it up.</p>
        <?php elseif (postiz_base_url() === ''): ?>
            <p>Social media isn't set up yet. Add the Postiz address as <strong>Social Media URL</strong> in <a href="/admin.php#external-postiz">App settings</a>, then come back here.</p>
        <?php else: ?>
            <p>Review your <a href="/admin.php#external-postiz">Postiz settings</a>, then connect your school’s social media account.</p>
            <form method="post">
                <input type="hidden" name="_csrf" value="<?= e(csrf_token()) ?>">
                <input type="hidden" name="action" value="setup">
                <button class="btn btn-primary" type="submit">Set up Social media</button>
            </form>
        <?php endif; ?>
    </div>
<?php elseif ($error !== ''): ?>
    <div class="empty">
        <p>Social media is unavailable right now. Try again in a few minutes.</p>
        <?php if ($isAdmin): ?><a href="/admin.php#external-postiz">Check Postiz settings</a><?php endif; ?>
    </div>
<?php else: ?>

<?php if (!$channels && !$isAdmin): ?>
    <p class="card">Ask an admin to connect a school page before you create a post.</p>
<?php endif; ?>
<?php if ($channels): ?>
<form method="post" class="social-compose" enctype="multipart/form-data">
    <div class="card social-fields">
        <h2 id="sc-heading">Create a post</h2>
        <?php if ($hasMeta): ?>
        <fieldset class="sc-formats" hidden>
            <legend>Format</legend>
            <div>
            <?php foreach ([
                'post' => ['Post', 'M4 4h16v16H4z M4 16l5-5 4 4 2-2 5 5 M15 8h.1'],
                'reel' => ['Reel', 'M5 3h14a2 2 0 0 1 2 2v14a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2V5a2 2 0 0 1 2-2z M3 9h18 M8 3l3 6 M14 3l3 6 M10 12l5 3-5 3z'],
                'story' => ['Story', 'M12 2a10 10 0 1 1-9.5 13 M2 11l.5-2 M5 5l2-1.5 M12 8v8 M8 12h8'],
            ] as $type => [$label, $icon]): ?>
                <label><input type="radio" name="format" value="<?= $type ?>" <?= $type === $format ? 'checked' : '' ?>>
                    <svg aria-hidden="true" width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.9" stroke-linejoin="round" stroke-linecap="round"><path d="<?= $icon ?>"/></svg>
                    <?= $label ?>
                </label>
            <?php endforeach; ?>
            </div>
        </fieldset>
        <?php endif; ?>
        <?php if (!empty($draft['hadPhotos'])): ?><p class="flash flash-error"><?= $format === 'post' ? 'Choose your photos again before submitting.' : 'Choose your file again before submitting.' ?></p><?php endif; ?>
        <input type="hidden" name="_csrf" value="<?= e(csrf_token()) ?>">
        <input type="hidden" name="action" value="create">
        <div class="field" id="sc-caption">
            <label for="sc-content" id="sc-caption-label">Post</label>
            <textarea id="sc-content" name="content" rows="3" maxlength="2200" required
                      placeholder="What happened at school today?"><?= e((string)$draft['content']) ?></textarea>
            <span id="sc-length" class="muted small"></span>
        </div>
        <div class="field">
            <label for="sc-photos" id="sc-media-label">Photos</label>
            <input id="sc-photos" type="file" name="photos[]" accept="image/jpeg,image/png,image/webp" multiple
                   data-limit="<?= POSTIZ_MAX_PHOTOS ?>" data-bytes="<?= $photoLimit ?>" data-video="<?= $videoLimit ?>" data-total="<?= min(POSTIZ_VIDEO_BYTES, postiz_ini_limit('post_max_size') - 65536) ?>" data-seconds="<?= POSTIZ_STORY_SECONDS ?>" aria-describedby="sc-help sc-error">
            <div class="muted small" id="sc-help">Up to <?= POSTIZ_MAX_PHOTOS ?> JPG, PNG or WebP photos, <?= round($photoLimit / 1048576, 1) ?> MB each. Instagram needs a photo.</div>
            <button class="btn btn-ghost btn-small" id="sc-remove" type="button" hidden>Remove media</button>
            <div id="sc-error" role="alert"></div>
        </div>
        <fieldset class="social-channels">
            <legend>Post to</legend>
            <?php foreach ($channels as $ch):
                $checked = !$draft['channels'] || in_array($ch['id'], (array)$draft['channels'], true); ?>
                <label class="social-opt social-channel">
                    <input type="checkbox" name="channels[]" data-meta="<?= in_array($ch['identifier'], POSTIZ_META, true) ? 1 : 0 ?>" data-platform="<?= e(postiz_platform_label($ch['identifier'])) ?>" value="<?= e($ch['id']) ?>" <?= $checked ? 'checked' : '' ?>>
                    <?php if ($ch['picture'] !== ''): ?><img src="<?= e($ch['picture']) ?>" alt="" width="24" height="24" loading="lazy" referrerpolicy="no-referrer"><?php endif; ?>
                    <span><?= e($ch['name']) ?> <span class="muted small"><?= e(postiz_platform_label($ch['identifier'])) ?></span></span>
                </label>
            <?php endforeach; ?>
        </fieldset>
        <p id="sc-network-help" class="small muted" hidden>Reels and Stories are available for Instagram and Facebook only.</p>
        <fieldset class="social-when">
            <legend>When · <?= e($tz->getName()) ?></legend>
            <label class="social-opt"><input type="radio" name="when" value="now"> <span>Post now</span></label>
            <label class="social-opt"><input type="radio" name="when" value="schedule" checked> <span>Schedule for</span></label>
            <input type="datetime-local" name="at" value="<?= e($defaultAt) ?>" min="<?= e($minAt) ?>" aria-label="Date and time to post">
        </fieldset>
        <div class="actions">
            <button class="btn btn-primary" type="submit">Schedule post</button>
        </div>
    </div>
    <aside class="card social-preview" hidden>
        <h2>Preview</h2>
        <div class="sc-byline"><img src="/assets/img/logo.png" alt="" width="42" height="42"><div><strong><?= e(app_name()) ?></strong><div id="sc-to" class="small muted"></div></div></div>
        <div id="sc-gallery"></div>
        <p id="sc-media-info" class="muted small" role="status"></p>
        <p id="sc-copy"></p>
        <p class="small muted">Only use photos and videos cleared for public sharing.</p>
    </aside>
</form>
<?php endif; ?>

<?php if ($isAdmin): ?>
<section id="connect-page" class="card">
    <div class="sc-intro">
        <div>
            <h2><?= $channels ? 'Connect another page' : 'Connect your first page' ?></h2>
            <p>Sign in with the Facebook account that manages the school Page. Select only the school’s accounts, then return here.</p>
        </div>
        <img src="/assets/img/social-camera.svg" width="190" height="122" alt="">
    </div>
    <div class="sc-networks">
        <?php foreach (['facebook' => 'Facebook Page', 'instagram' => 'Instagram via Facebook'] as $prov => $label): ?>
        <form method="post" class="sc-network">
            <input type="hidden" name="_csrf" value="<?= e(csrf_token()) ?>">
            <input type="hidden" name="action" value="connect">
            <input type="hidden" name="provider" value="<?= e($prov) ?>">
            <button type="submit">
                <span class="sc-symbol sc-<?= e($prov) ?>" aria-hidden="true"><?php if ($prov === 'facebook'): ?>f<?php else: ?><svg width="24" height="24" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><rect x="2" y="2" width="20" height="20" rx="6"/><circle cx="12" cy="12" r="5"/><circle cx="18" cy="6" r=".6"/></svg><?php endif; ?></span>
                <span><strong><?= e($label) ?></strong><small><?= $prov === 'facebook' ? 'Choose the school Page' : 'Use a linked professional account' ?></small></span>
                <span aria-hidden="true">→</span>
            </button>
        </form>
        <?php endforeach; ?>
    </div>
    <details>
    <summary>Other networks and standalone Instagram</summary>
    <p class="muted small">These connections need separate app credentials in Postiz.</p>
    <div class="social-connect">
        <?php foreach (array_diff_key(postiz_connectable(), ['facebook' => true, 'instagram' => true]) as $prov => $label): ?>
            <form method="post">
                <input type="hidden" name="_csrf" value="<?= e(csrf_token()) ?>">
                <input type="hidden" name="action" value="connect">
                <input type="hidden" name="provider" value="<?= e($prov) ?>">
                <button class="btn btn-ghost" type="submit">+ <?= e($label) ?></button>
            </form>
        <?php endforeach; ?>
    </div>
    </details>
</section>
<?php endif; ?>

<?php if ($channels || $upcoming || $recent): ?>
<h2 class="section-h-spaced">Scheduled · <?= count($upcoming) ?></h2>
<?php if (!$upcoming): ?>
    <p class="muted">Nothing scheduled.</p>
<?php else: ?>
    <ul class="card social-list">
        <?php foreach ($upcoming as $p): [$label, $tone] = $stateLabel($p['state']); ?>
            <li class="social-item">
                <?php if ($p['picture'] !== ''): ?><img src="<?= e($p['picture']) ?>" width="36" height="36" alt="" loading="lazy" referrerpolicy="no-referrer"><?php endif; ?>
                <div>
                    <strong><?= e($p['t']->setTimezone($tz)->format('D j M, g:i A')) ?></strong>
                    · <?= e($p['channel'] ?: postiz_platform_label($p['identifier'])) ?>
                    <span class="pill <?= e($tone) ?>"><?= e($label) ?></span>
                    <p class="social-text"><?= $p['story'] ? 'Story' : (nl2br(e(mb_strimwidth($p['content'], 0, 280, '…'))) ?: 'Media post') ?></p>
                </div>
                <form method="post" onsubmit="return confirm('Remove this post from the schedule?');">
                    <input type="hidden" name="_csrf" value="<?= e(csrf_token()) ?>">
                    <input type="hidden" name="action" value="delete">
                    <input type="hidden" name="post_id" value="<?= e($p['id']) ?>">
                    <button class="btn btn-ghost btn-small" type="submit">Remove</button>
                </form>
            </li>
        <?php endforeach; ?>
    </ul>
<?php endif; ?>

<h2 class="section-h-spaced">Recent · Last 14 days</h2>
<?php if (!$recent): ?>
    <p class="muted">No posts in the last two weeks.</p>
<?php else: ?>
    <ul class="card social-list">
        <?php foreach ($recent as $p): [$label, $tone] = $stateLabel($p['state'] ?: 'PUBLISHED'); ?>
            <li class="social-item">
                <?php if ($p['picture'] !== ''): ?><img src="<?= e($p['picture']) ?>" width="36" height="36" alt="" loading="lazy" referrerpolicy="no-referrer"><?php endif; ?>
                <div>
                    <strong><?= e($p['t']->setTimezone($tz)->format('D j M, g:i A')) ?></strong>
                    · <?= e($p['channel'] ?: postiz_platform_label($p['identifier'])) ?>
                    <span class="pill <?= e($tone) ?>"><?= e($label) ?></span>
                    <p class="social-text"><?= $p['story'] ? 'Story' : (nl2br(e(mb_strimwidth($p['content'], 0, 280, '…'))) ?: 'Media post') ?></p>
                </div>
            </li>
        <?php endforeach; ?>
    </ul>
<?php endif; ?>

<?php endif; ?>
<?php endif; ?>

<?php require __DIR__ . '/../includes/footer.php'; ?>
