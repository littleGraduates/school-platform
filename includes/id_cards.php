<?php
declare(strict_types=1);
require_once __DIR__ . '/id_survey_photos.php';

/** Internal school IDs use the same roster photos as Students and Staff.
 * Only administrators can issue cards across both rosters. Never fetch
 * family contacts, payroll, identity documents or credentials here.
 */
function id_card_roster(PDO $pdo, array $viewer, ?int $cutoff = null): array
{
    if (($viewer['role'] ?? '') !== 'admin') return [];

    $cards = $classes = [];
    $students = $pdo->query("SELECT id, first_name, last_name, admission_number, grade,
            section, academic_year, teacher_id, photo_path
        FROM students WHERE COALESCE(is_active, 1) = 1
            AND COALESCE(enrollment_status, 'enrolled') = 'enrolled'
        ORDER BY first_name, last_name, id");
    foreach ($students as $s) {
        $id = (int)$s['id'];
        $class = trim(grade_label($s['grade']) . ' ' . trim((string)$s['section']));
        if ($class !== '' && $s['teacher_id']) $classes[(int)$s['teacher_id']][$class] = $class;
        $admission = trim((string)$s['admission_number']);
        $cards[] = [
            'kind' => 'student', 'id' => $id,
            'name' => trim($s['first_name'] . ' ' . $s['last_name']),
            'classes' => $class === '' ? [] : [$class], 'year' => trim((string)$s['academic_year']),
            'label' => $admission === '' ? 'Student ID' : 'Admission no.',
            'number' => $admission === '' ? (string)$id : $admission,
            'photo' => empty($s['photo_path']) ? '' : student_photo_url($s['photo_path']),
            'profile' => '/students/edit.php?id=' . $id,
        ];
    }

    // Match Staff's newest-photo rule without reading unrelated documents.
    $teachers = $pdo->query("SELECT u.id, u.name, MAX(d.id) AS photo_id
        FROM users u LEFT JOIN staff_documents d ON d.user_id = u.id AND d.kind = 'photo'
        WHERE u.role = 'teacher' AND u.active = 1
        GROUP BY u.id, u.name ORDER BY u.name, u.id");
    foreach ($teachers as $t) {
        $id = (int)$t['id'];
        $assigned = $classes[$id] ?? [];
        natcasesort($assigned);
        $cards[] = [
            'kind' => 'teacher', 'id' => $id, 'name' => trim($t['name']),
            'classes' => array_values($assigned), 'year' => '',
            'label' => 'Staff ID', 'number' => (string)$id,
            'photo' => $t['photo_id'] ? '/staff/download.php?id=' . (int)$t['photo_id'] : '',
            'profile' => '/staff/view.php?id=' . $id,
        ];
    }
    $survey = id_survey_latest($pdo, $cutoff);
    foreach ($cards as &$card) {
        $entry = $survey[id_survey_person($card)] ?? [];
        $card['fallback'] = $card['photo'];
        $card['survey_id'] = $entry['id'] ?? null;
        $card['pending'] = $entry['pending'] ?? false;
        $card['review_upload'] = $entry['review'] ?? false;
        $card['upload_issue'] = $entry['issue'] ?? null;
        if ($card['survey_id']) $card['photo'] = survey_photo_staff_url($card['survey_id'], 'photo');
    }
    unset($card);
    return $cards;
}

/** Printed IDs are a presentation of stable, role-specific roster keys.
 * They never change an admission number, a survey key or a portrait path.
 */
function id_card_code(array $card): string
{
    $prefix = $card['kind'] === 'student' ? 'LG-S-' : 'LG-T-';
    return $prefix . str_pad((string)$card['id'], 4, '0', STR_PAD_LEFT);
}

/** Keep separate numbers separate. Never truncate emergency digits to fit. */
function id_card_phones(string $value): array
{
    $phones = [];
    foreach (preg_split('~[,;/\r\n]+~', $value) as $part) {
        $part = trim($part);
        if ($part === '') continue;
        $part = preg_replace('/^\+91\s+(?=\+91\s*\d)/', '', $part);
        $phone = preg_replace('/[\s().-]+/', '', $part);
        if (preg_match('/^(?:\+91|91)?([6-9]\d{4})(\d{5})$/D', $phone, $m)) {
            $phone = "+91 $m[1] $m[2]";
        } elseif (!preg_match('/^\+?\d{7,15}$/D', $phone)) {
            continue;
        }
        $phones[] = $phone;
    }
    return array_values(array_unique($phones));
}

/** Only the signed-in card editor needs contact details. Keep them out of
 * photo imports, MCP batch reports and stored portrait data.
 */
function id_card_print_roster(PDO $pdo, array $viewer): array
{
    if (($viewer['role'] ?? '') !== 'admin') return [];
    $cards = id_card_roster($pdo, $viewer);
    $contacts = $parents = [];
    $query = $pdo->query("SELECT p.student_id, p.phone FROM student_parents p
        JOIN students s ON s.id = p.student_id
        WHERE COALESCE(s.is_active, 1) = 1 AND COALESCE(s.enrollment_status, 'enrolled') = 'enrolled'
            AND p.phone IS NOT NULL
        ORDER BY p.student_id, p.is_primary DESC, p.id");
    foreach ($query as $row) {
        $id = $row['student_id'];
        if (!isset($parents[$id])) $parents[$id] = id_card_phones($row['phone'])[0] ?? null;
    }
    $query = $pdo->query("SELECT id, emergency_contact_phone AS phone FROM students
        WHERE COALESCE(is_active, 1) = 1 AND COALESCE(enrollment_status, 'enrolled') = 'enrolled'");
    foreach ($query as $row) $contacts['student'][$row['id']] = $row;
    $query = $pdo->query("SELECT p.user_id AS id, p.designation, p.emergency_contact_name AS name, p.emergency_phone AS phone
        FROM staff_profiles p JOIN users u ON p.user_id = u.id WHERE u.role = 'teacher' AND u.active = 1");
    foreach ($query as $row) $contacts['teacher'][$row['id']] = $row;
    foreach ($cards as &$card) {
        $contact = $contacts[$card['kind']][$card['id']] ?? [];
        $card['code'] = id_card_code($card);
        // Preserve teacher class assignments for admin filters only.
        $card['subtitle'] = $card['kind'] === 'teacher'
            ? (trim((string)($contact['designation'] ?? '')) ?: 'Teacher')
            : implode(' · ', array_filter([...$card['classes'], $card['year']], 'strlen'));
        $card['phones'] = id_card_phones((string)($contact['phone'] ?? ''));
        $card['contact'] = trim((string)($contact['name'] ?? ''));
        $card['parent_phone'] = $card['kind'] === 'student' ? ($parents[$card['id']] ?? '') : '';
        $card['missing_contact'] = !$card['phones'] || ($card['kind'] === 'student' && !$card['parent_phone']);
    }
    unset($card);
    return $cards;
}
