<?php
// Exercise roster permissions and both photo sources without any live connection.
declare(strict_types=1);
require_once __DIR__ . '/../includes/functions.php';
require_once __DIR__ . '/../includes/id_cards.php';

function db(): PDO
{
    static $pdo;
    return $pdo ??= new PDO('sqlite::memory:');
}

function card_check(bool $pass, string $description): void
{
    if (!$pass) throw new RuntimeException($description);
    echo "ok $description\n";
}

$pdo = db();
$pdo->exec("CREATE TABLE surveys (id INT, spec_key TEXT);
    CREATE TABLE survey_responses (id INT, survey_id INT, answers TEXT, submitted_at TEXT);
    CREATE TABLE id_card_photo_imports (response_id INT, submitted_at TEXT, kind TEXT, subject_id INT);");
$pdo->exec("CREATE TABLE grade_levels (name TEXT, label TEXT, sort_order INT, promotes_to TEXT, is_active INT);
    INSERT INTO grade_levels VALUES ('K1', 'Kindergarten', 1, NULL, 1);
    CREATE TABLE students (id INT, first_name TEXT, last_name TEXT, admission_number TEXT, grade TEXT,
        section TEXT, academic_year TEXT, teacher_id INT, photo_path TEXT, is_active INT, enrollment_status TEXT);
    INSERT INTO students VALUES
        (1, 'A & B', 'Test', '0095', 'K1', 'A', '2026-27', 1, 'folder/a b.jpg', 1, 'enrolled'),
        (2, 'C', NULL, NULL, 'K1', 'A', '2026-27', 1, NULL, NULL, NULL),
        (3, 'D', 'Test', '', 'K1', 'B', '2026-27', 1, NULL, 1, 'enrolled'),
        (4, 'E', 'Test', '004', 'K1', 'C', '2026-27', 1, NULL, 1, 'pending'),
        (5, 'F', 'Test', '005', 'K1', 'D', '2026-27', 1, NULL, 0, 'enrolled');
    CREATE TABLE users (id INT, name TEXT, role TEXT, active INT);
    INSERT INTO users VALUES (1, 'A Teacher', 'teacher', 1), (2, 'B Teacher', 'teacher', 1),
        (3, 'Inactive', 'teacher', 0), (4, 'School', 'admin', 1);
    CREATE TABLE staff_documents (id INT, user_id INT, kind TEXT);
    INSERT INTO staff_documents VALUES (7, 1, 'photo'), (8, 1, 'photo'), (9, 1, 'other'), (10, 2, 'other');");

foreach ([[], ['role' => 'teacher', 'id' => 1], ['role' => 'staff']] as $viewer) {
    card_check(id_card_roster($pdo, $viewer) === [], 'No roster for ' . ($viewer['role'] ?? 'guest'));
}
$cards = id_card_roster($pdo, ['role' => 'admin']);
card_check(array_column($cards, 'kind') === ['student', 'student', 'student', 'teacher', 'teacher'],
    'Only enrolled active students, legacy enrolments and active teachers');
card_check($cards[0]['name'] === 'A & B Test' && $cards[0]['number'] === '0095'
    && $cards[0]['year'] === '2026-27' && $cards[0]['classes'] === ['Kindergarten A'],
    'Keep full name, admission number, school year and configured class label');
card_check($cards[0]['photo'] === '/students/photo.php?f=a%20b.jpg', 'Use the protected student photo route');
card_check($cards[1]['photo'] === '' && $cards[1]['number'] === '2' && $cards[1]['label'] === 'Student ID',
    'Handle missing admission number and photo');
card_check($cards[3]['classes'] === ['Kindergarten A', 'Kindergarten B'] && $cards[3]['number'] === '1'
    && $cards[3]['label'] === 'Staff ID', 'Unique assigned classes and staff number');
card_check($cards[3]['photo'] === '/staff/download.php?id=8' && $cards[4]['photo'] === '',
    'Use only the latest photo and never an unrelated staff document');
card_check($cards[4]['classes'] === [] && $cards[4]['profile'] === '/staff/view.php?id=2',
    'Keep unassigned teachers and link to the right profile');
$pdo->exec("UPDATE students SET grade = '1', section = '' WHERE id = 3");
$numeric = id_card_roster($pdo, ['role' => 'admin']);
card_check($numeric[3]['classes'] === ['1', 'Kindergarten A'], 'Keep numeric class labels as strings for filters');
