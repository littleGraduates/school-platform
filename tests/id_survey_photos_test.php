<?php
// Run with php tests/id_survey_photos_test.php. No live data, storage or login.
declare(strict_types=1);
require_once __DIR__ . '/../includes/functions.php';
require_once __DIR__ . '/../includes/id_cards.php';
require_once __DIR__ . '/../includes/id_survey_photos.php';

function db(): PDO
{
    static $db;
    return $db ??= new PDO('sqlite::memory:');
}

function check_photo(bool $ok, string $message): void
{
    if (!$ok) throw new RuntimeException($message);
    echo "ok $message\n";
}

// Small distinct, valid RGB PNGs without a GD dependency.
function test_png(string $rgb): string
{
    $chunk = static fn(string $key, string $bytes): string =>
        pack('N', strlen($bytes)) . $key . $bytes . pack('N', crc32($key . $bytes));
    return "\x89PNG\r\n\x1a\n"
        . $chunk('IHDR', pack('NNCCCCC', 16, 20, 8, 2, 0, 0, 0))
        . $chunk('IDAT', gzcompress(str_repeat("\0" . str_repeat($rgb, 16), 20)))
        . $chunk('IEND', '');
}

$pdo = db();
$pdo->exec("CREATE TABLE grade_levels (name TEXT, label TEXT, sort_order INT, promotes_to TEXT, is_active INT);
    CREATE TABLE students (id INTEGER PRIMARY KEY, first_name TEXT, last_name TEXT, admission_number TEXT,
        grade TEXT, section TEXT, academic_year TEXT, teacher_id INT, photo_path TEXT, is_active INT, enrollment_status TEXT);
    INSERT INTO students (id, first_name, photo_path, is_active, enrollment_status) VALUES
        (1, 'Ada', 'admission.png', 1, 'enrolled'), (2, 'Bea', 'fallback.png', 1, 'enrolled'),
        (3, 'Cal', NULL, 1, 'enrolled'), (4, 'Dan', NULL, 0, 'enrolled'), (5, 'Eva', NULL, 1, 'pending');
    CREATE TABLE users (id INTEGER PRIMARY KEY, name TEXT, role TEXT, active INT);
    INSERT INTO users VALUES (1, 'Teacher A', 'teacher', 1), (2, 'Teacher B', 'teacher', 1),
        (3, 'Former teacher', 'teacher', 0), (4, 'Other staff', 'staff', 1), (50, 'Admin', 'admin', 1);
    CREATE TABLE staff_documents (id INTEGER PRIMARY KEY, user_id INT, kind TEXT, stored_name TEXT,
        original_name TEXT, mime_type TEXT, size_bytes INT, uploaded_by INT);
    INSERT INTO staff_documents (id, user_id, kind, stored_name) VALUES
        (1, 1, 'photo', 'staff.png'), (2, 1, 'other', 'notes.txt'), (3, 2, 'photo', 'fallback.png');
    CREATE TABLE surveys (id INTEGER PRIMARY KEY, spec_key TEXT);
    INSERT INTO surveys VALUES (6, 'id_card_photos_2026'), (7, 'trip'), (8, 'id_card_photos_2026');
    CREATE TABLE survey_responses (id INTEGER PRIMARY KEY, survey_id INT, answers TEXT, submitted_at TEXT);
    CREATE TABLE id_card_photo_imports (response_id INTEGER PRIMARY KEY, submitted_at TEXT, kind TEXT, subject_id INT,
        previous_photo TEXT, stored_photo TEXT, staff_document_id INT, actor_id INT, imported_at TEXT DEFAULT CURRENT_TIMESTAMP)");

$root = sys_get_temp_dir() . '/id-survey-' . bin2hex(random_bytes(8));
mkdir($root, 0700);
try {
    survey_photos_testing_dir($root . '/survey_photos');
    $source = survey_photos_dir();
    mkdir("$root/student_photos");
    mkdir("$root/staff_docs/1", 0700, true);
    $old = test_png("\x11\x22\x33");
    file_put_contents("$root/student_photos/admission.png", $old);
    file_put_contents("$root/staff_docs/1/staff.png", $old);
    $photo = static function (string $bytes) use ($source): array {
        $file = bin2hex(random_bytes(16)) . '.png';
        file_put_contents("$source/$file", $bytes);
        return ['file' => $file, 'mime' => 'image/png', 'size' => strlen($bytes), 'name' => 'portrait.png'];
    };
    $submit = static function (int $id, $person, $photo, int $day = 5, int $survey = 6) use ($pdo): void {
        $pdo->prepare('INSERT INTO survey_responses VALUES (?, ?, ?, ?)')->execute([
            $id, $survey, json_encode(compact('person', 'photo'), JSON_THROW_ON_ERROR), "2026-06-0$day 10:00:00",
        ]);
    };
    $child = $photo(test_png("\x91\x02\x33"));
    if (function_exists('imagejpeg')) {
        $jpeg = bin2hex(random_bytes(16)) . '.jpg';
        ob_start();
        imagejpeg(imagecreatetruecolor(100, 120));
        $bytes = ob_get_clean();
        $ref = ['photo' => ['file' => $jpeg, 'mime' => 'image/jpeg']];
        file_put_contents("$source/$jpeg", $bytes . str_repeat("phone metadata", 50));
        check_photo(id_survey_image($ref, $reason) !== null && $reason === null,
            'Complete JPEG can have metadata beyond the end of the primary scan');
        file_put_contents("$source/$jpeg", "\xff\xd8\xff\xe1\x00\x06\xff\xd8\xff\xd9" . substr($bytes, 2, -2));
        clearstatcache();
        check_photo(!id_survey_image($ref, $reason) && $reason === 'incomplete_image',
            'A thumbnail end marker does not complete a truncated photo');
        unlink("$source/$jpeg");
        check_photo(!id_survey_image($ref, $reason) && $reason === 'file_unavailable',
            'A reference without a readable file is distinguished from a broken image');
    }
    $teacher = $photo(test_png("\x81\x67\x20"));
    $broken = $photo('not an image');
    $missing = $photo($old);
    unlink($source . '/' . $missing['file']);
    $submit(10, 'student_1', $teacher, 2);
    $submit(11, 'student_1', $child, 2);
    $submit(12, 'student_1', $teacher, 1);
    $submit(13, 'staff_1', $teacher, 3);
    $submit(14, 'student_1', $broken);
    $submit(15, 'staff_1', $missing);
    $submit(16, 'student_2', $child + ['pending' => true]);
    $submit(17, 'staff_2', $broken);
    $submit(18, 'student_2', $child, 5, 7);
    $submit(19, 'student_3', $child, 5, 8);
    $submit(20, 'student_3', ['file' => '../admission.png'] + $child);
    $submit(21, 'student_3', ['size' => 1] + $child);
    $submit(22, 'student_3', ['mime' => 'image/jpeg'] + $child);
    $submit(23, 'student_3', $photo(substr($old, 0, -12)));
    foreach (['student_4', 'student_5', 'staff_3', 'staff_4', 'staff_50', 'student_999',
              '3', 'Cal', 'student_03', "student_3\n", ['student_3']] as $i => $person) {
        $submit(30 + $i, $person, $child);
    }
    $pdo->exec("INSERT INTO survey_responses VALUES (41, 6, '{bad json', '2026-06-06')");
    $admin = ['id' => 50, 'role' => 'admin'];
    $cards = id_card_roster($pdo, $admin);
    check_photo(count($cards) === 5 && array_column($cards, 'survey_id') === [11, null, null, 13, null],
        'Latest usable timestamp, then response ID, with typed active roster IDs only');
    check_photo($cards[0]['photo'] === '/surveys/photo.php?id=11&k=photo'
        && $cards[3]['photo'] === '/surveys/photo.php?id=13&k=photo', 'Separate student and staff survey URLs for the same numeric ID');
    check_photo($cards[1]['photo'] === '/students/photo.php?f=fallback.png' && $cards[2]['photo'] === ''
        && $cards[4]['photo'] === '/staff/download.php?id=3', 'Reject pending, missing, damaged, mismatched and unrelated uploads');
    check_photo($cards[0]['review_upload'] && $cards[3]['review_upload'], 'Flag newer unusable uploads even with an older usable portrait');
    $pdo->exec("UPDATE surveys SET spec_key = 'other' WHERE id = 6");
    check_photo(!array_filter(array_column(id_card_roster($pdo, $admin), 'survey_id')), 'Survey ID alone is insufficient');
    $pdo->exec("UPDATE surveys SET spec_key = 'id_card_photos_2026' WHERE id = 6");

    foreach ([[], ['id' => 1, 'role' => 'teacher'], ['id' => 4, 'role' => 'staff']] as $viewer) {
        $denied = false;
        try { id_sync_profiles($pdo, $viewer, $root); } catch (RuntimeException $e) { $denied = true; }
        check_photo($denied && !id_card_roster($pdo, $viewer), 'Deny roster and imports for ' . ($viewer['role'] ?? 'guest'));
    }
    $stale = id_photo_batch_hash($cards);
    $submit(42, 'student_3', $child);
    $denied = false;
    try { id_sync_profiles($pdo, $admin, $root, null, $stale); } catch (RuntimeException $e) { $denied = true; }
    check_photo($denied && !$pdo->query('SELECT COUNT(*) FROM id_card_photo_imports')->fetchColumn(),
        'A changed batch must be reviewed again before any writes');

    $result = id_sync_profiles($pdo, ['role' => 'admin'], $root, 41);
    check_photo($result['student'] === 1 && $result['teacher'] === 1 && !$result['failed'],
        'Release cutoff updates eligible profiles only');
    $history = $pdo->query('SELECT * FROM id_card_photo_imports ORDER BY response_id')->fetchAll(PDO::FETCH_ASSOC);
    $studentFile = $pdo->query('SELECT photo_path FROM students WHERE id = 1')->fetchColumn();
    $doc = $pdo->query('SELECT * FROM staff_documents ORDER BY id DESC LIMIT 1')->fetch(PDO::FETCH_ASSOC);
    check_photo(array_column($history, 'response_id') === [11, 13] && $history[0]['previous_photo'] === 'admission.png'
        && $history[0]['stored_photo'] === $studentFile && $history[1]['previous_photo'] === 'staff.png'
        && $history[1]['staff_document_id'] === $doc['id'] && $history[1]['actor_id'] === null,
        'Record both replaced filenames and a reversible link to the new staff document');
    check_photo($doc['kind'] === 'photo' && $doc['user_id'] === 1 && $doc['mime_type'] === 'image/png'
        && $pdo->query('SELECT COUNT(*) FROM staff_documents')->fetchColumn() === 4
        && $pdo->query('SELECT stored_name FROM staff_documents WHERE id = 2')->fetchColumn() === 'notes.txt',
        'Append a teacher photo without changing non-photo documents');
    check_photo(file_get_contents("$root/student_photos/$studentFile") === file_get_contents($source . '/' . $child['file'])
        && file_get_contents("$root/staff_docs/1/" . $doc['stored_name']) === file_get_contents($source . '/' . $teacher['file'])
        && file_get_contents("$root/student_photos/admission.png") === $old && file_get_contents("$root/staff_docs/1/staff.png") === $old,
        'Copy the right files and preserve both profile and survey originals');

    $pdo->exec("UPDATE students SET photo_path = 'manual.png' WHERE id = 1;
        INSERT INTO staff_documents (user_id, kind, stored_name) VALUES (1, 'photo', 'manual.png')");
    $again = id_sync_profiles($pdo, $admin, $root, 41);
    check_photo(!$again['student'] && !$again['teacher'] && !$again['failed']
        && $pdo->query('SELECT photo_path FROM students WHERE id = 1')->fetchColumn() === 'manual.png'
        && $pdo->query('SELECT stored_name FROM staff_documents ORDER BY id DESC LIMIT 1')->fetchColumn() === 'manual.png',
        'Retries do not replace later manual edits or duplicate documents');
    $batch = id_photo_batch_hash(id_card_roster($pdo, $admin));
    $result = id_sync_profiles($pdo, $admin, $root, null, $batch);
    check_photo($result['student'] === 1 && !$result['teacher'] && !$result['failed']
        && $pdo->query('SELECT actor_id FROM id_card_photo_imports WHERE response_id = 42')->fetchColumn() === 50,
        'An approved later batch fills missing photos and records its actor');

    $pdo->exec('DELETE FROM survey_responses WHERE id = 11');
    $older = id_card_roster($pdo, $admin)[0];
    check_photo($older['survey_id'] === 10 && !$older['pending']
        && !id_import_profile($pdo, $older, $root, 50), 'An older card fallback cannot roll back a newer import');

    // Force an error after the copy and UPDATE, before the transaction commits.
    $submit(43, 'student_1', $photo(test_png("\x50\x11\x26")), 7);
    $next = id_card_roster($pdo, $admin)[0];
    $before = glob("$root/student_photos/*");
    $pdo->exec("CREATE TRIGGER refuse_history BEFORE INSERT ON id_card_photo_imports
        BEGIN SELECT RAISE(ABORT, 'simulated write failure'); END");
    $rolledBack = false;
    try {
        id_import_profile($pdo, $next, $root, 50);
    } catch (PDOException $e) {
        $rolledBack = str_contains($e->getMessage(), 'simulated write failure');
    }
    check_photo($rolledBack && !$pdo->inTransaction() && glob("$root/student_photos/*") === $before
        && $pdo->query('SELECT photo_path FROM students WHERE id = 1')->fetchColumn() === 'manual.png',
        'A failed import rolls back the profile pointer and removes only the attempted copy');
} finally {
    survey_photos_testing_dir(null);
    $files = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root, FilesystemIterator::SKIP_DOTS),
        RecursiveIteratorIterator::CHILD_FIRST);
    foreach ($files as $file) {
        if ($file->isDir() && !$file->isLink()) rmdir($file->getPathname());
        else unlink($file->getPathname());
    }
    rmdir($root);
}
