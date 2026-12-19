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

foreach ([[], ['role' => 'teacher'], ['role' => 'staff']] as $viewer) {
    card_check(id_card_print_roster($pdo, $viewer) === [], 'No contact lookup for ' . ($viewer['role'] ?? 'guest'));
}
$pdo->exec("ALTER TABLE students ADD COLUMN emergency_contact_phone TEXT;
    UPDATE students SET emergency_contact_phone = '+91 90000 00001' WHERE id = 1;
    CREATE TABLE student_parents (id INT, student_id INT, phone TEXT, is_primary INT);
    INSERT INTO student_parents VALUES (1, 1, '9000000008', 0), (2, 1, '9000000001', 1),
        (3, 2, 'N/A', 1), (4, 2, '9000000002', 0), (5, 2, '9000000003', 0);
    CREATE TABLE staff_profiles (user_id INT, emergency_contact_name TEXT, emergency_phone TEXT, designation TEXT);
    INSERT INTO staff_profiles VALUES (1, 'Test Contact', '+91 +91 90000 00004, 9000000005', '  Montessori Guide  ');");
$print = id_card_print_roster($pdo, ['role' => 'admin']);
card_check($print[3]['subtitle'] === 'Montessori Guide' && $print[3]['classes'] === $numeric[3]['classes']
    && $print[4]['subtitle'] === 'Teacher' && $print[0]['subtitle'] === 'Kindergarten A · 2026-27',
    'Print teacher designations without classes, retaining class filters and student class and year');
$pdo->exec("UPDATE staff_profiles SET designation = ' ' WHERE user_id = 1");
card_check(id_card_print_roster($pdo, ['role' => 'admin'])[3]['subtitle'] === 'Teacher',
    'A blank designation on a teacher with assigned classes defaults to Teacher');
card_check($print[0]['code'] === 'LG-S-0001' && $print[0]['number'] === '0095'
    && $print[3]['code'] === 'LG-T-0001' && id_card_code(['kind' => 'student', 'id' => 12345]) === 'LG-S-12345',
    'Separate stable display IDs from admissions and preserve large roster numbers');
card_check($print[0]['phones'] === [$print[0]['parent_phone']] && $print[0]['parent_phone'] === '+91 90000 00001'
    && !$print[0]['missing_contact'], 'Match the primary parent and emergency numbers across formats');
card_check($print[1]['parent_phone'] === '+91 90000 00002' && $print[1]['missing_contact']
    && !$print[2]['parent_phone'] && $print[2]['missing_contact'], 'Fall back to first usable guardian and flag missing contacts');
card_check($print[3]['parent_phone'] === '' && $print[3]['contact'] === 'Test Contact'
    && $print[3]['phones'] === ['+91 90000 00004', '+91 90000 00005'] && !$print[3]['missing_contact']
    && $print[4]['missing_contact'], 'Keep both staff emergency numbers and never mix students with staff');
card_check(id_card_phones('90000-00001 / +91 9000000001; unknown') === ['+91 90000 00001'],
    'Remove duplicates and invalid contact text');
card_check(id_card_roster($pdo, ['role' => 'admin']) === $numeric, 'Keep private contacts out of the photo roster');

require_once __DIR__ . '/../includes/id_card_branches.php';
card_check(id_card_branch_details('  Kaloor, Kochi ', '95624 40111') === ['Kaloor, Kochi', '+91 95624 40111']
    && id_card_branch_details('Centre', '0484-234-5678')[1] === '04842345678',
    'Normalize branch names, Indian mobile numbers and landlines');
foreach ([['', '9000000001'], [str_repeat('a', 33), '9000000001'], ['Campus', '+91 123456'],
    ['Campus', '9000000001 / 9000000002'], ['Campus', '']] as [$name, $phone]) {
    try {
        id_card_branch_details($name, $phone);
        throw new RuntimeException('Accepted invalid branch details');
    } catch (InvalidArgumentException $expected) {}
}
$pdo->exec("CREATE TABLE id_card_branches (id INT PRIMARY KEY, name TEXT, phone TEXT);
    INSERT INTO id_card_branches VALUES (1, 'Home', '9000000001'), (2, 'West', '9000000002');");
$branches = id_card_branches($pdo);
card_check($branches[ID_CARD_HOME_BRANCH]['name'] === 'Home' && $branches[2]['phone'] === '9000000002',
    'Use stable branch keys regardless of display order');
foreach ([['teacher', 2, ['student_1']], ['admin', 999, ['student_1']], ['admin', 1, []],
    ['admin', 1, ['student_1', 'student_5']], ['admin', 1, ['staff_4']], ['admin', 1, ['staff_1', 'staff_1']]] as [$role, $id, $people]) {
    try {
        id_card_assign_branch($pdo, ['role' => $role], $id, $people);
        throw new RuntimeException('Accepted invalid branch transfer');
    } catch (InvalidArgumentException $expected) {}
}
foreach ([$print[0], $print[3]] as $card) {
    $before = $card['code'];
    $card['branch_id'] = 2;
    card_check(id_card_code($card) === $before, 'Branch transfers keep the permanent ' . $card['kind'] . ' ID');
}
