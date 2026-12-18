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
