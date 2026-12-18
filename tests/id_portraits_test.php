<?php
/** Isolated source selection, file versioning and reversible edits. */
declare(strict_types=1);
require_once __DIR__ . '/../includes/id_portrait_batch.php';

function portrait_check(bool $condition, string $label): void
{
    if (!$condition) throw new RuntimeException($label);
    echo "ok $label\n";
}

function portrait_png(int $width): string
{
    $image = imagecreatetruecolor($width, 600);
    ob_start();
    imagepng($image);
    return (string)ob_get_clean();
}

$pdo = new PDO('sqlite::memory:');
$pdo->exec("CREATE TABLE students (id INT, photo_path TEXT, is_active INT, enrollment_status TEXT);
    INSERT INTO students VALUES (4,'original.jpg',NULL,NULL), (5,NULL,1,'enrolled'), (6,'old.jpg',1,'left');
    CREATE TABLE users (id INT, role TEXT, active INT);
    INSERT INTO users VALUES (4,'teacher',1), (5,'teacher',0), (6,'admin',1);
    CREATE TABLE staff_documents (id INT, user_id INT, kind TEXT);
    INSERT INTO staff_documents VALUES (7,4,'photo'), (8,4,'photo'), (9,4,'other'), (10,5,'photo'), (11,6,'photo');
    CREATE TABLE surveys (id INT, spec_key TEXT);
    INSERT INTO surveys VALUES (6,'id_card_photos_2026'), (7,'unrelated');
    CREATE TABLE survey_responses (id INT, survey_id INT, answers TEXT, submitted_at TEXT)");
$root = sys_get_temp_dir() . '/id-portrait-' . bin2hex(random_bytes(10));
$dir = $root . '/id_portraits';
mkdir($root, 0700);
survey_photos_testing_dir($root);
try {
    $student = id_portrait_current($pdo, 'student', 4);
    $teacher = id_portrait_current($pdo, 'teacher', 4);
    portrait_check($student['photo'] === '/students/photo.php?f=original.jpg'
        && $teacher['photo'] === '/staff/download.php?id=8', 'Separate student and teacher fallback photos');
    foreach ([['student', 5], ['student', 6], ['teacher', 5], ['teacher', 6], ['staff', 4]] as [$kind, $id]) {
        portrait_check(id_portrait_current($pdo, $kind, $id) === null, "No source for ineligible or missing $kind $id");
    }
    $png = portrait_png(480);
    $file = str_repeat('a', 32) . '.png';
    file_put_contents("$root/$file", $png);
    $insert = $pdo->prepare("INSERT INTO survey_responses VALUES (?, ?, ?, '2026-01-01')");
    foreach ([[1,6,'student_4'], [2,6,'student_4'], [3,6,'staff_4'], [4,6,'student_4'],
              [5,6,'student_40'], [6,7,'student_4']] as [$id, $survey, $person]) {
        $photo = ['file' => $id === 4 ? str_repeat('b', 32) . '.png' : $file, 'mime' => 'image/png'];
        $insert->execute([$id, $survey, json_encode(['person' => $person, 'photo' => $photo])]);
    }
    $insert->execute([7, 6, '{"person":"student_4",']);
    $current = id_portrait_current($pdo, 'student', 4);
    $staff = id_portrait_current($pdo, 'teacher', 4);
    portrait_check($current['photo'] === survey_photo_staff_url(2, 'photo')
        && $staff['photo'] === survey_photo_staff_url(3, 'photo'), 'Latest usable ID survey by exact roster key');
    portrait_check(id_portrait_source($current) !== id_portrait_source($student)
        && id_portrait_url($current, $dir) === '', 'Survey changes fingerprint and starts unedited');

    id_portrait_save($current, $png, true, $dir);
    $url = id_portrait_url($current, $dir);
    portrait_check(str_contains($url, '&polo=1') && str_contains($url, '&source=' . id_portrait_source($current))
        && is_file("$dir/.htaccess") && id_portrait_url($student, $dir) === ''
        && id_portrait_url($staff, $dir) === '', 'Private versioned student edit scoped to its exact source');
    foreach (['invalid', substr($png, 0, -3), portrait_png(481), str_repeat('a', ID_PORTRAIT_MAX_BYTES + 1)] as $bad) {
        try {
            id_portrait_save($current, $bad, false, $dir);
            throw new RuntimeException('Invalid image accepted');
        } catch (InvalidArgumentException $e) {
            portrait_check(id_portrait_url($current, $dir) === $url, 'Failed save keeps the previous copy');
        }
    }
    id_portrait_save($current, $png, false, $dir);
    $updated = id_portrait_url($current, $dir);
    portrait_check($updated !== '' && $updated !== $url && !str_contains($updated, 'polo=')
        && count(glob("$dir/*.dat")) === 1, 'Replacement invalidates the previous URL in one file');
    foreach (['existing', 'review', 'unavailable'] as $status) {
        id_portrait_save($current, $png, false, $dir, detected: $status);
        $label = $status === 'existing' ? 'existing' : 'review';
        portrait_check(str_ends_with(id_portrait_url($current, $dir), '&polo=' . $label),
            'Uniform status survives a fresh roster read');
        id_portrait_save($staff, $png, false, $dir, detected: $status);
        portrait_check(!str_contains(id_portrait_url($staff, $dir), 'polo='), 'Teacher has no uniform status');
    }
    $fit = '-36,36,-20,10';
    id_portrait_save($current, $png, true, $dir, $fit);
    $manual = id_portrait_url($current, $dir);
    $bytes = file_get_contents(id_portrait_path($current, $dir));
    portrait_check(str_ends_with($manual, '&polo=1&fit=' . $fit) && $bytes[0] === '2'
        && substr($bytes, ID_PORTRAIT_HEADER + ID_PORTRAIT_FIT_BYTES) === $png,
        'Signed fit settings round trip separately from the portrait PNG');
    foreach (['37,0,0,0', '0,-37,0,0', '0,0,21,0', '0,0,0,-11', '1,0,0', '0,0.5,0,0', '0,0,0,0,0'] as $badFit) {
        try {
            id_portrait_save($current, $png, true, $dir, $badFit);
            throw new RuntimeException('Malformed fit accepted');
        } catch (InvalidArgumentException $e) {
            portrait_check(id_portrait_url($current, $dir) === $manual, 'Invalid fit preserves saved settings');
        }
    }
    id_portrait_save($staff, $png, true, $dir, $fit);
    $staffUrl = id_portrait_url($staff, $dir);
    portrait_check($staffUrl !== '' && !str_contains($staffUrl, 'polo=') && !str_contains($staffUrl, 'fit='),
        'Teacher portraits never carry a polo or manual fit');
    $snap = id_portrait_snapshot([$current + ['survey_id' => 2], $staff + ['survey_id' => 3]], $dir);
    $job = fn($action, $key = '', $report = []) => id_portrait_job(1, $action, $snap, $key, $report, $dir);
    $ticket = $job('queue');
    $key = explode('#id-batch-', $ticket['path'])[1];
    portrait_check($ticket['photos']['student']['manual'] === 1 && $ticket['photos']['teacher']['saved'] === 1
        && !str_contains(json_encode($job('status')), $key), 'MCP reports totals without returning a claim key');
    $reject = function ($claim) {
        try {
            $claim();
            throw new RuntimeException('Invalid batch claim accepted');
        } catch (InvalidArgumentException $e) {
            portrait_check(true, 'Denied unauthorized, stale or repeated batch claim');
        }
    };
    $reject(fn() => id_portrait_job(2, 'claim', $snap, $key, [], $dir));
    $reject(fn() => $job('claim', str_repeat('0', 64)));
    $stale = $snap;
    $stale['versions'] = [];
    $reject(fn() => id_portrait_job(1, 'claim', $stale, $key, [], $dir));
    portrait_check($job('claim', $key)['state'] === 'running', 'The matching administrator claims a fresh batch');
    $reject(fn() => $job('claim', $key));
    $reject(fn() => $job('finish', $key, ['state' => 'finished', 'saved' => 300]));
    $report = ['state' => 'finished', 'saved' => 1, 'review' => 0, 'skipped' => 0, 'check' => 0,
        'existing' => 0, 'fitted' => 1, 'unsaved' => 0];
    $job('finish', $key, $report);
    portrait_check($job('status')['report']['saved'] === 1, 'Final batch totals can be read back');
    $reject(fn() => $job('finish', $key, $report));
    $key = explode('#id-batch-', $job('queue')['path'])[1];
    $expired = json_decode(file_get_contents("$dir/.batch-1"), true);
    $expired['expires'] = time() - 1;
    file_put_contents("$dir/.batch-1", json_encode($expired));
    $reject(fn() => $job('claim', $key));
    portrait_check($job('status')['state'] === 'expired', 'Unclaimed batches expire');
    $insert->execute([8, 6, json_encode(['person' => 'student_4', 'photo' => $photo])]);
    $new = id_portrait_current($pdo, 'student', 4);
    portrait_check(id_portrait_source($new) !== id_portrait_source($current)
        && id_portrait_url($new, $dir) === '', 'New response does not display stale edits');
    id_portrait_restore($current, $dir);
    id_portrait_restore($current, $dir);
    portrait_check(id_portrait_url($current, $dir) === '' && id_portrait_url($staff, $dir) === $staffUrl
        && file_get_contents("$root/$file") === $png
        && $pdo->query("SELECT photo_path FROM students WHERE id = 4")->fetchColumn() === 'original.jpg',
        'Restoring is idempotent and leaves the teacher copy, survey bytes and profile intact');
} finally {
    survey_photos_testing_dir(null);
    foreach ([$dir, $root] as $folder) {
        if (!is_dir($folder)) continue;
        foreach (array_diff(scandir($folder), ['.', '..']) as $name) unlink("$folder/$name");
        rmdir($folder);
    }
}
