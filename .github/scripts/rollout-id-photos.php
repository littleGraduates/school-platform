<?php
declare(strict_types=1);

// Only the private release checkout may run the initial survey import.
// Record the cutoff BEFORE copying. A retry cannot pick up later submissions.
if (PHP_SAPI !== 'cli' || $argc !== 3) exit(1);
$site = realpath($argv[1]);
$log = realpath($argv[2]);
if (!$site || $site !== realpath(getenv('HOME') . '/thelittlegraduates.in/mtt')
    || !$log || str_starts_with($log . '/', $site . '/') || (fileperms($log) & 0077)) exit(1);
umask(0077);
require_once $site . '/includes/auth.php';
require_once $site . '/includes/functions.php';
require_once $site . '/includes/id_cards.php';
restore_exception_handler();
date_default_timezone_set(app_config()['app']['timezone'] ?? 'Asia/Kolkata');

$pdo = db();
$key = 'id_card_photos_2026_rollout';
$setting = $pdo->prepare("SELECT setting_value FROM app_settings WHERE setting_key = ?");
$setting->execute([$key]);
$value = $setting->fetchColumn();
if ($value === 'done') {
    echo "Already applied\n";
    exit;
}
if ($value === false) {
    $value = (string)$pdo->query("SELECT COALESCE(MAX(id), 0) FROM survey_responses")->fetchColumn();
    $pdo->prepare("INSERT INTO app_settings (setting_key, setting_value) VALUES (?, ?)")->execute([$key, $value]);
}
if (!ctype_digit($value)) throw new RuntimeException('Invalid photo rollout marker.');
$cutoff = (int)$value;
$survey = $pdo->prepare("SELECT 1 FROM surveys WHERE id = ? AND spec_key = ?");
$survey->execute([ID_PHOTO_SURVEY, ID_PHOTO_SPEC]);
$hasSurvey = (bool)$survey->fetchColumn();
$system = ['role' => 'admin'];
$result = id_sync_profiles($pdo, $system, $site . '/uploads', $cutoff);
echo json_encode($result, JSON_THROW_ON_ERROR) . "\n";
if ($result['failed']) throw new RuntimeException('Profile copies failed. Check private logs and retry.');

// Verify the stored student pointers and latest staff documents against the
// import receipts, including the exact image bytes at the new location.
$receipt = $pdo->prepare("SELECT i.stored_photo, i.staff_document_id, r.answers, d.stored_name
    FROM id_card_photo_imports i JOIN survey_responses r ON r.id = i.response_id
    LEFT JOIN staff_documents d ON d.id = i.staff_document_id AND d.user_id = i.subject_id AND d.kind = 'photo'
    WHERE i.response_id = ? AND i.kind = ? AND i.subject_id = ?");
$verified = $review = 0;
$groups = [];
foreach (id_card_roster($pdo, $system, $cutoff) as $card) {
    if ($card['review_upload']) $review++;
    if (!$card['survey_id']) continue;
    $receipt->execute([$card['survey_id'], $card['kind'], $card['id']]);
    $row = $receipt->fetch();
    if (!$row || $card['pending']) throw new RuntimeException('Missing import receipt.');
    $student = $card['kind'] === 'student';
    $expected = $student ? student_photo_url($row['stored_photo']) : '/staff/download.php?id=' . $row['staff_document_id'];
    $folder = $student ? 'student_photos' : 'staff_docs/' . $card['id'];
    $copy = $site . '/uploads/' . $folder . '/' . $row['stored_photo'];
    $image = id_survey_image(json_decode($row['answers'], true, 512, JSON_THROW_ON_ERROR));
    if ($expected !== $card['fallback'] || (!$student && $row['stored_name'] !== $row['stored_photo'])
        || !$image || !is_readable($copy)
        || hash_file('sha256', $copy) !== hash_file('sha256', $image['path'])) {
        throw new RuntimeException('Profile verification failed. Check private logs.');
    }
    $verified++;
    $groups[$card['kind']] = true;
}
echo "Verified $verified. Review $review.\n";
// Only the job outcome appears on the public deployment marker. Never
// publish counts, names, file paths, survey answers or photo references.
$status = json_decode(file_get_contents($log . '/deploy-status.json'), true, 32, JSON_THROW_ON_ERROR);
$status['id_photo_import'] = match (true) {
    !$hasSurvey => 'survey_unavailable',
    !$verified => 'no_matches',
    count($groups) < 2 => 'verified_one_roster',
    $review > 0 => 'verified_with_skips',
    default => 'verified',
};
if (!file_put_contents($log . '/deploy-status.json', json_encode($status, JSON_THROW_ON_ERROR) . "\n")) {
    throw new RuntimeException('Could not save deployment status.');
}
if ($verified) {
    $pdo->prepare("UPDATE app_settings SET setting_value = 'done' WHERE setting_key = ?")->execute([$key]);
}
echo "ID photos ready\n";
