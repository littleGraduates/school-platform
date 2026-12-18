<?php
/** Isolated source selection, file versioning and reversible edits. */
declare(strict_types=1);
require_once __DIR__ . '/../includes/id_portraits.php';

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
    id_portrait_save($staff, $png, true, $dir);
    $staffUrl = id_portrait_url($staff, $dir);
    portrait_check($staffUrl !== '' && !str_contains($staffUrl, 'polo='), 'Teachers cannot be marked as wearing added polos');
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
