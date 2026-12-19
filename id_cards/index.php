<?php
declare(strict_types=1);
require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/functions.php';
require_once __DIR__ . '/../includes/id_cards.php';
require_once __DIR__ . '/../includes/id_card_branches.php';
require_once __DIR__ . '/../includes/id_portraits.php';

$user = require_admin();
header('Cache-Control: private, no-store');
header('Referrer-Policy: no-referrer');
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_check();
    $batch = $_POST['batch'] ?? null;
    if (!is_string($batch) || !preg_match('/^[a-f0-9]{64}$/D', $batch)) {
        http_response_code(400);
        exit('Invalid photo batch.');
    }
    try {
        $updated = id_sync_profiles(db(), $user, __DIR__ . '/../uploads', null, $batch);
        flash_set($updated['failed'] ? 'error' : 'success', sprintf(
            'Updated %d student %s and %d teacher %s. %sPrevious files were kept.',
            $updated['student'], $updated['student'] === 1 ? 'photo' : 'photos',
            $updated['teacher'], $updated['teacher'] === 1 ? 'photo' : 'photos',
            $updated['failed'] ? $updated['failed'] . ' failed. ' : ''
        ));
    } catch (Throwable $e) {
        error_log('ID card update: ' . $e->getMessage());
        flash_set('error', 'Could not confirm the photo batch. Review the current list before trying again.');
    }
    redirect('/id_cards/index.php');
}
$cards = id_card_print_roster(db(), $user);
$school = app_name();
$branches = id_card_branches(db());
$assignments = db()->query('SELECT person_key, branch_id FROM id_card_branch_assignments')->fetchAll(PDO::FETCH_KEY_PAIR);
$classes = $years = [];
$counts = ['student' => 0, 'teacher' => 0];
$fromSurvey = $counts;
$pending = $review = 0;
foreach ($cards as $card) {
    $counts[$card['kind']]++;
    if ($card['survey_id']) $fromSurvey[$card['kind']]++;
    if ($card['pending']) $pending++;
    if ($card['review_upload']) $review++;
    foreach ($card['classes'] as $class) $classes[$class] = $class;
    if ($card['year'] !== '') $years[$card['year']] = $card['year'];
}
natcasesort($classes);
rsort($years, SORT_NATURAL);
$pageTitle = 'ID cards';
$bodyClass = 'page-id-cards';
$wideLayout = true;
require __DIR__ . '/../includes/header.php';

function id_card_enhance_button(bool $all = false): void { ?>
    <button type="button" class="btn id-enhance" <?= $all ? 'id="id-enhance-all"' : 'data-enhance' ?>>
        <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linejoin="round" aria-hidden="true"><path d="m10 3 2.4 7.6L20 13l-7.6 2.4L10 23l-2.4-7.6L0 13l7.6-2.4L10 3ZM19 1l1.2 3.8L24 6l-3.8 1.2L19 11l-1.2-3.8L14 6l3.8-1.2Z"/></svg>
        <?= $all ? 'Enhance all faces' : 'Enhance with AI' ?>
    </button>
<?php } ?>
<section class="id-studio" aria-label="ID card session" data-csrf="<?= e(csrf_token()) ?>">
    <header class="id-head">
        <div><h1>ID cards</h1><p>Student and teacher photo IDs · Portrait · 53.98 × 85.60 mm</p></div>
        <div class="id-actions">
            <a href="/id_cards/branches.php" class="btn" id="id-manage">Manage branches</a>
            <?php id_card_enhance_button(true); ?>
            <button class="btn" type="button" id="id-new">New session</button>
            <button class="btn btn-primary" type="button" id="id-print" disabled>
                <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" aria-hidden="true"><path d="M6 9V3h12v6M6 17H3V9h18v8h-3M6 14h12v7H6zM16 11.5h2"/></svg>
                <span>Print selected</span>
            </button>
        </div>
    </header>
    <div class="id-survey">
        <div><a href="/surveys/responses.php?id=<?= ID_PHOTO_SURVEY ?>">Survey photos</a>
            · <?= $fromSurvey['student'] ?> <?= $fromSurvey['student'] === 1 ? 'student' : 'students' ?>
            · <?= $fromSurvey['teacher'] ?> <?= $fromSurvey['teacher'] === 1 ? 'teacher' : 'teachers' ?>
            <?php if ($review): ?><span> · <?= $review ?> <?= $review === 1 ? 'upload' : 'uploads' ?> to review</span><?php endif; ?>
            <small>Enhancing saves a separate ID photo with a light grey background. Original photos stay unchanged.</small>
        </div>
        <?php if ($pending): ?>
            <form id="id-sync" method="post" data-count="<?= $pending ?>">
                <input type="hidden" name="_csrf" value="<?= e(csrf_token()) ?>">
                <input type="hidden" name="batch" value="<?= e(id_photo_batch_hash($cards)) ?>">
                <button class="btn" type="submit">Update profiles (<?= $pending ?>)</button>
            </form>
        <?php endif; ?>
    </div>
    <label class="id-uniform-option">
        <input type="checkbox" id="id-uniform" checked>
        <span><strong>Include student uniforms</strong>
        <small>When enhancing, add the red school polo where missing. Teacher clothing stays unchanged.</small></span>
    </label>
    <noscript><p>Enable JavaScript to select, enhance and print cards.</p></noscript>
    <div class="id-tools">
        <div class="id-kinds" role="group" aria-label="Card type">
            <?php foreach (['all' => ['All', count($cards)], 'student' => ['Students', $counts['student']], 'teacher' => ['Teachers', $counts['teacher']]] as $kind => [$label, $count]): ?>
                <button type="button" data-kind-filter="<?= $kind ?>" aria-pressed="<?= $kind === 'all' ? 'true' : 'false' ?>"><?= $label ?> <span><?= $count ?></span></button>
            <?php endforeach; ?>
        </div>
        <label class="id-search"><?= $navIcon('search') ?><input id="id-search" type="search" autocomplete="off" placeholder="Search by name or ID" aria-label="Search by name or ID"></label>
        <select id="id-branch" aria-label="Branch">
            <option value="">All branches</option>
            <?php foreach ($branches as $id => $branch): ?>
                <option value="<?= $id ?>"><?= e($branch['name']) ?></option>
            <?php endforeach; ?>
        </select>
        <select id="id-class" aria-label="Class">
            <option value="">All classes</option>
            <?php foreach ($classes as $class): ?><option><?= e($class) ?></option><?php endforeach; ?>
        </select>
        <?php if (count($years) > 1): ?>
            <select id="id-year" aria-label="Academic year">
                <option value="">All years</option>
                <?php foreach ($years as $year): ?><option><?= e($year) ?></option><?php endforeach; ?>
            </select>
        <?php endif; ?>
        <select id="id-photos" aria-label="Photo or contact status">
            <option value="">All cards</option><option value="ready">With photo</option>
            <option value="missing">Missing photo</option><option value="enhanced">Enhanced</option>
            <option value="saved">Saved ID photos</option>
            <option value="unsaved">Unsaved previews</option>
            <option value="review">To review</option>
            <option value="uniform">Polo added</option>
            <option value="fit">Check uniform fit</option>
            <option value="contact">Missing contact details</option>
            <option value="survey">Survey photos</option>
            <option value="profile">Profile photos</option>
            <option value="pending">Profile updates</option>
        </select>
    </div>
    <div class="id-batch">
        <label><input type="checkbox" id="id-all"> Select visible</label>
        <span id="id-count" aria-live="polite"></span>
        <button type="button" id="id-clear" class="id-link" hidden>Clear selection</button>
        <div class="id-actions" id="id-batch-actions" hidden>
            <?php if (count($branches) > 1): ?>
                <form id="id-assign" method="post" action="/id_cards/branches.php">
                    <input type="hidden" name="_csrf" value="<?= e(csrf_token()) ?>">
                    <input type="hidden" name="op" value="assign">
                    <input type="hidden" name="people">
                    <select name="branch_id" aria-label="New branch" required>
                        <option value="">Choose branch</option>
                        <?php foreach ($branches as $id => $branch): ?>
                            <option value="<?= $id ?>"><?= e($branch['name']) ?></option>
                        <?php endforeach; ?>
                    </select>
                    <button class="btn" type="submit">Assign branch</button>
                </form>
            <?php endif; ?>
            <button type="button" data-restore class="id-link" hidden>Restore originals</button>
            <?php id_card_enhance_button(); ?>
        </div>
    </div>
    <div class="id-progress">
        <p id="id-notice" role="status"></p>
        <button hidden class="btn" type="button" id="id-save">Save preview photos</button>
        <button hidden class="id-link" type="button" data-stop>Stop</button>
        <button hidden class="id-link" type="button" id="id-restore-all">Restore all originals</button>
    </div>
    <div class="id-grid">
        <?php foreach ($cards as $card):
            $name = $card['name'];
            $role = ucfirst($card['kind']);
            $photo = $card['photo'];
            $saved = id_portrait_url($card);
            $fallbackLabel = $card['kind'] === 'student' ? 'Admission photo' : 'Staff photo';
            $source = $card['survey_id'] ? 'Survey photo' : $fallbackLabel;
            $classText = implode(' · ', $card['classes']);
            $parent = $card['parent_phone'];
            $shared = in_array($parent, $card['phones'], true);
            $otherPhones = array_diff($card['phones'], [$parent]);
            $person = id_survey_person($card);
            $branch = $branches[$assignments[$person] ?? ID_CARD_HOME_BRANCH];
        ?>
        <article class="id-item" data-kind="<?= $card['kind'] ?>" data-classes="<?= e(json_encode($card['classes'], JSON_THROW_ON_ERROR)) ?>" data-year="<?= e($card['year']) ?>"
            data-branch="<?= (int)$branch['id'] ?>" data-key="<?= e($person) ?>"
            data-admission="<?= $role === 'Student' ? e($card['number']) : '' ?>" data-contact-missing="<?= (int)$card['missing_contact'] ?>"
            data-person="<?= (int)$card['id'] ?>" data-fingerprint="<?= e(id_portrait_source($card)) ?>" data-saved="<?= e($saved) ?>"
            data-source="<?= $card['survey_id'] ? 'survey' : 'profile' ?>" data-label="<?= e($source) ?>"
            data-fallback="<?= $card['survey_id'] ? e($card['fallback']) : '' ?>" data-profile-label="<?= e($fallbackLabel) ?>"
            data-pending="<?= (int)$card['pending'] ?>" data-review="<?= (int)$card['review_upload'] ?>">
            <button type="button" class="id-preview" aria-label="Preview <?= e($name) ?>, <?= $role ?> ID <?= e($card['code']) ?>" aria-haspopup="dialog">
                <span class="id-stock id-<?= $card['kind'] ?>">
                    <span class="id-brand">
                        <span class="id-crest"><img src="/assets/img/logo.png" alt=""></span>
                        <span>
                            <strong><?= e($school) ?></strong>
                            <span class="id-location"><span><?= e($branch['name']) ?></span></span>
                            <small class="id-office">
                                <svg viewBox="0 0 24 24" width="16" height="16" fill="currentColor" aria-hidden="true"><path d="M6.6 10.8a15.4 15.4 0 0 0 6.6 6.6l2.2-2.2a1 1 0 0 1 1-.24c1.16.38 2.4.58 3.6.58.55 0 1 .45 1 1V20a1 1 0 0 1-1 1A17 17 0 0 1 3 4a1 1 0 0 1 1-1h3.46a1 1 0 0 1 1 1c0 1.2.2 2.44.58 3.6a1 1 0 0 1-.24 1Z"/></svg>
                                <?= e($branch['phone']) ?>
                            </small>
                        </span>
                    </span>
                    <svg class="id-confetti" viewBox="0 0 300 160" aria-hidden="true">
                        <g fill="none" stroke-linecap="round" stroke-width="5">
                            <path d="M0 108 Q16 136 42 111 Q59 97 48 89 Q36 81 33 100 Q29 128 70 148" stroke="#d6eaae"/>
                            <path d="M254 22 Q241 56 261 54 T281 32 T300 39" stroke="#b1e3e9"/>
                            <path d="M59 31 l5 10 M56 40 l11 -6" stroke="#efb548"/>
                            <path d="M252 109 l12 2 M259 104 l-2 12" stroke="#e89eb8"/>
                        </g>
                        <circle cx="23" cy="57" r="5" fill="#7acacb"/>
                        <circle cx="277" cy="87" r="3.5" fill="#a0c952"/>
                        <circle cx="239" cy="141" r="4" fill="#ffc866"/>
                    </svg>
                    <span class="id-portrait">
                        <?php if ($photo): ?><img class="id-photo" loading="lazy" src="<?= e($saved ?: $photo) ?>" alt=""><?php endif; ?>
                        <span class="id-placeholder" <?= $photo ? 'hidden' : '' ?>><?= $navIcon('person') ?>No photo</span>
                    </span>
                    <span class="id-role"><?= $role ?></span>
                    <span class="id-details">
                        <strong class="id-name"><?= e($name) ?></strong>
                        <span class="id-class-line" title="<?= e($classText) ?>"><?= e(implode(' · ', array_filter([
                            mb_strlen($classText) > 32 && count($card['classes']) > 1
                                ? count($card['classes']) . ' assigned classes'
                                : ($classText ?: ($role === 'Teacher' ? 'Teaching staff' : '')),
                            $card['year']
                        ], 'strlen'))) ?></span>
                    </span>
                    <span class="id-fields">
                        <small><?= $role === 'Student' ? 'Student ID' : 'Staff ID' ?></small>
                        <b class="id-number"><?= e($card['code']) ?></b>
                    </span>
                    <span class="id-emergency">
                        <?php if ($parent): ?>
                            <span class="id-contact-row"><span><?= $shared ? 'Parent & emergency' : 'Parent' ?></span><b dir="ltr"><?= e($parent) ?></b></span>
                        <?php endif; ?>
                        <?php if ($role === 'Teacher' && $otherPhones && $card['contact'] !== ''): ?>
                            <span class="id-contact-row"><span>Contact</span><strong class="id-contact-name"><?= e($card['contact']) ?></strong></span>
                        <?php endif; ?>
                        <?php foreach ($otherPhones as $phone): ?>
                            <span class="id-contact-row"><span>Emergency</span><b dir="ltr"><?= e($phone) ?></b></span>
                        <?php endforeach; ?>
                        <?php if (!$parent && !$otherPhones): ?>
                            <span class="id-contact-note">In an emergency, call the school number above.</span>
                        <?php endif; ?>
                    </span>
                    <svg class="id-ribbon" viewBox="0 0 400 30" preserveAspectRatio="none" aria-hidden="true">
                        <path d="M0 5Q50 0 112 18T230 18V30H0Z" fill="#9ac950"/>
                        <path d="M56 30Q138 -3 206 16T358 13V30Z" fill="#ffbf43"/>
                        <path d="M182 30Q245 5 310 16T400 4V30Z" fill="#47b8c0"/>
                        <path d="M264 30Q328 29 400 1V30Z" fill="currentColor"/>
                    </svg>
                </span>
            </button>
            <?php if ($card['missing_contact']): ?>
                <a class="id-contact-fix" href="<?= e($card['profile']) ?>">Add <?= $role === 'Student' && !$parent
                    ? ($card['phones'] ? 'parent phone' : 'parent and emergency phones') : 'emergency phone' ?></a>
            <?php endif; ?>
            <div class="id-caption">
                <div class="id-source">
                    <?php if ($photo): ?><img loading="lazy" src="<?= e($photo) ?>" alt="Original photo of <?= e($name) ?>"><?php endif; ?>
                    <span class="id-source-label" <?= !$photo ? 'hidden' : '' ?>><?= e($source) ?></span>
                    <?php if ($card['review_upload']): ?><a class="id-check" href="/surveys/responses.php?id=<?= ID_PHOTO_SURVEY ?>">Review upload</a><?php endif; ?>
                    <a class="id-fix" href="<?= e($card['profile']) ?>" <?= $photo ? 'hidden' : '' ?>><?= $photo ? 'Check photo' : 'Add photo' ?></a>
                </div>
                <label class="id-select"><input type="checkbox" class="id-pick" aria-label="Select <?= e($name) ?>, <?= $role ?> ID <?= e($card['code']) ?>">Select</label>
            </div>
        </article>
        <?php endforeach; ?>
    </div>
    <div id="id-empty" hidden><h2>No matching cards</h2><p>Try another name, class or photo filter.</p><button type="button" class="btn" id="id-reset">Reset filters</button></div>
    <p class="id-instructions">Enhance all faces saves ID photos for students and teachers, including hidden cards. Select cards to enhance only those portraits. New source photos take priority. Print up to nine cards per A4 sheet at 100% scale with browser headers and footers off.</p>
</section>
<dialog id="id-dialog" aria-labelledby="id-dialog-title">
    <div class="id-dialog-head"><h2 id="id-dialog-title">Card preview</h2><button type="button" class="id-close" aria-label="Close preview" autofocus><?= $navIcon('close') ?></button></div>
    <div id="id-preview-body">
    <div id="id-focus"></div>
    <div class="id-comparison"></div>
    <button hidden type="button" class="btn" id="id-fit">Adjust uniform fit</button>
    <button hidden type="button" class="id-link" id="id-polo-toggle">Add polo to this card</button>
    <p id="id-dialog-count"></p>
    <p class="id-description">Enhancing saves a separate ID photo with a light grey background. Originals stay unchanged. Review each portrait before printing.</p>
    <label class="id-uniform-option" id="id-dialog-option">
        <input type="checkbox" id="id-dialog-uniform" checked> Include student uniforms when enhancing
    </label>
    <div class="id-actions">
        <button hidden class="id-link" type="button" data-stop>Stop</button>
        <button type="button" data-restore class="id-link" hidden>Restore originals</button>
        <?php id_card_enhance_button(); ?>
    </div>
    </div>
    <form id="id-fitting" hidden>
        <canvas width="480" height="600" aria-label="Uniform fit preview"></canvas>
        <p class="id-description">Fit the collar below the chin. Only this student’s ID photo will change.</p>
        <label>Size <input name="scale" type="range" min="80" max="120" value="100"><output></output></label>
        <label>Up / down <input name="y" type="range" min="-36" max="36" value="0"><output></output></label>
        <label>Left / right <input name="x" type="range" min="-36" max="36" value="0"><output></output></label>
        <label>Tilt <input name="angle" type="range" min="-10" max="10" value="0"><output></output></label>
        <div class="id-actions">
            <button type="button" class="id-link" id="id-fit-reset">Reset</button>
            <button type="button" class="btn" id="id-fit-cancel">Cancel</button>
            <button type="submit" class="btn btn-primary">Save ID photo</button>
        </div>
    </form>
    <p id="id-dialog-notice" role="status"></p>
</dialog>
<div id="id-sheets" aria-hidden="true"></div>
<?php require __DIR__ . '/../includes/footer.php'; ?>
