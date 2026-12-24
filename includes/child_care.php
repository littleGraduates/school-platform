<?php
/**
 * includes/child_care.php — what the person looking after a child must see
 * without opening the child's record: allergies, and who collects the child.
 */
declare(strict_types=1);

require_once __DIR__ . '/db.php';

/** The allergies worth warning about, or '' when the record is blank or says there are none. */
function child_allergy_text(?string $raw): string
{
    $text  = trim((string)preg_replace('/\s+/u', ' ', (string)$raw));
    $plain = trim((string)preg_replace('/[^a-z]+/', ' ', strtolower($text)));
    $none  = ['', 'no', 'none', 'nil', 'na', 'n a', 'nothing', 'not applicable', 'no allergy', 'no allergies',
              'none known', 'no known allergy', 'no known allergies', 'not any', 'nope'];
    // A record in Malayalam has no a-z letters; it is still a real note.
    if (in_array($plain, $none, true) && !preg_match('/\p{L}/u', (string)preg_replace('/[a-z]/i', '', $text))) return '';
    return $text;
}

/** [student_id => ['allergies' => string, 'pickup_person' => string, 'pickup_phone' => string]] */
function child_care_notes(array $studentIds): array
{
    $ids = array_values(array_unique(array_map('intval', $studentIds)));
    if (!$ids) return [];
    $stmt = db()->prepare('SELECT id, allergies, pickup_person, pickup_phone FROM students
        WHERE id IN (' . implode(',', array_fill(0, count($ids), '?')) . ')');
    $stmt->execute($ids);
    $out = [];
    foreach ($stmt->fetchAll() as $row) {
        $out[(int)$row['id']] = [
            'allergies'     => child_allergy_text($row['allergies']),
            'pickup_person' => trim((string)$row['pickup_person']),
            'pickup_phone'  => trim((string)$row['pickup_phone']),
        ];
    }
    return $out;
}
