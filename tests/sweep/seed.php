<?php
/**
 * Fill an empty development database with a small made-up school, so that
 * tests/sweep/sweep.py opens pages that have something on them.
 * Refuses to run anywhere except an empty local database.
 */
declare(strict_types=1);

if (PHP_SAPI !== 'cli') exit(1);
require_once __DIR__ . '/../../includes/auth.php';
require_once __DIR__ . '/../../includes/functions.php';

$cfg = app_config()['db'];
if (!in_array($cfg['host'], ['127.0.0.1', 'localhost'], true) || !preg_match('/(_dev|_test|_sweep)$/', (string)$cfg['name'])) {
    fwrite(STDERR, "Sweep data goes only into a local *_dev, *_test or *_sweep database.\n");
    exit(1);
}
$pdo = db();
if ((int)$pdo->query('SELECT COUNT(*) FROM students')->fetchColumn() > 0) {
    fwrite(STDERR, "Students already exist; not adding sweep data.\n");
    exit(1);
}

function add(string $table, array $row): int
{
    $cols = array_keys($row);
    db()->prepare("INSERT INTO $table (`" . implode('`, `', $cols) . '`) VALUES (' . implode(', ', array_fill(0, count($cols), '?')) . ')')
        ->execute(array_values($row));
    return (int)db()->lastInsertId();
}
$day = static fn(string $when): string => date('Y-m-d', strtotime($when));
$schoolDays = static function (int $back) use ($day): array {
    return array_values(array_filter(array_map(static fn(int $n): string => $day("-$n day"), range(0, $back)),
        static fn(string $d): bool => date('N', strtotime($d)) !== '7'));
};

// ---- People. Every PIN is 1234. --------------------------------------------
$pin = password_hash('1234', PASSWORD_DEFAULT, ['cost' => 4]);
$pdo->exec('DELETE FROM users');
$modules = implode(',', array_map(static fn($m) => trim($m, "' "), explode(',', substr((string)$pdo->query("SELECT COLUMN_TYPE FROM information_schema.columns
    WHERE table_schema = DATABASE() AND table_name = 'users' AND column_name = 'modules'")->fetchColumn(), 4, -1))));
$people = [];
foreach ([
    'admin'      => ['Sweep Admin', 'admin', $modules],
    'teacher'    => ['Sweep Teacher', 'teacher', 'montessori,students,materials,plans,tasks,logbook'],
    'subteacher' => ['Sweep Subteacher', 'teacher', 'montessori,students'],
    'aya'        => ['Sweep Aya', 'non_teaching', 'daycare,tasks'],
    'driver'     => ['Sweep Driver', 'non_teaching', 'transport'],
    'office'     => ['Sweep Office', 'teacher', 'crm,fees,expenses,staff,recruitment,inventory,wacrm'],
] as $key => [$name, $role, $mods]) {
    $people[$key] = add('users', ['name' => $name, 'pin_hash' => $pin, 'role' => $role, 'modules' => $mods, 'active' => 1]);
}
$ids = array_values($people);
foreach ($ids as $i => $id) {
    add('staff_profiles', ['user_id' => $id, 'date_of_birth' => '1990-06-1' . $i, 'work_start' => '08:30:00', 'work_end' => '15:30:00']);
    add('staff_pay', ['user_id' => $id, 'effective_from' => $day('-1 year'), 'basic' => 15000, 'hra' => 3000]);
    foreach ($schoolDays(40) as $n => $d) {
        add('staff_attendance', ['user_id' => $id, 'att_date' => $d, 'status' => $n % 13 === 5 ? 'absent' : 'present',
            'check_in' => '08:35:00', 'check_out' => $n ? '15:40:00' : null, 'marked_by' => $ids[0]]);
    }
    add('staff_leave_requests', ['user_id' => $id, 'leave_type' => 'casual', 'start_date' => $day('+3 day'), 'end_date' => $day('+4 day'),
        'days_count' => 2, 'status' => $i % 2 ? 'pending' : 'approved']);
}

// ---- Children, with an apostrophe and ampersand to catch bad escaping. -----
$cab = add('transport_cabs', ['name' => 'Cab 1', 'driver_name' => 'Driver', 'capacity' => 8]);
$route = add('transport_routes', ['name' => 'East', 'cab_id' => $cab, 'direction' => 'both', 'pickup_time' => '08:00:00', 'drop_time' => '15:30:00']);
$grades = ['Playgroup', 'Nursery', 'LKG', 'UKG'];
$year = academic_years_in_use()[0] ?? current_academic_year(); // The list opens on this one.
$children = [];
for ($i = 0; $i < 16; $i++) {
    $grade = $i === 12 ? 'Daycare' : $grades[$i % 4];
    $children[] = $child = add('students', [
        'admission_number' => 'SW' . (100 + $i), 'first_name' => "Child $i", 'last_name' => "O'Test & Co",
        'dob' => (2021 + $i % 3) . '-05-1' . $i % 9, 'joining_date' => $day('-120 day'), 'grade' => $grade, 'academic_year' => $year,
        'teacher_id' => $grade === 'LKG' ? $people['teacher'] : $people['admin'],
        'enrollment_status' => ['intake_pending', 'withdrawn'][$i - 14] ?? 'enrolled', 'is_active' => $i === 15 ? 0 : 1,
        'transport' => $i % 3 ? 'own' : 'cab',
        'allergies' => [2 => "Peanuts & egg, says 'mum'", 6 => 'None', 12 => 'Milk'][$i] ?? null,
        'pickup_person' => $i === 12 ? "Grandma O'Test" : null, 'pickup_phone' => $i === 12 ? '+91 90000 00999' : null,
    ]);
    add('student_parents', ['student_id' => $child, 'relation' => 'mother', 'name' => "Parent $i", 'phone' => sprintf('90000001%02d', $i), 'is_primary' => 1]);
    foreach ($schoolDays(25) as $n => $d) {
        if ($n === 0 && $i % 2) continue;
        add('attendance', ['student_id' => $child, 'attendance_date' => $d, 'status' => ['present', 'present', 'absent', 'late'][($n + $i) % 4], 'marked_by_user_id' => $ids[0]]);
    }
    $invoice = add('fee_invoices', ['student_id' => $child, 'title' => 'Term 1', 'amount' => 12000, 'issue_date' => $day('-60 day'),
        'due_date' => $day('-50 day'), 'status' => $i % 3 ? 'partial' : 'open', 'created_by_user_id' => $ids[0]]);
    if ($i % 3) {
        add('fee_payments', ['invoice_id' => $invoice, 'amount' => 5000, 'paid_on' => $day("-$i day"), 'method' => 'upi',
            'receipt_token' => bin2hex(random_bytes(16)), 'recorded_by_user_id' => $ids[0]]);
    } else {
        add('transport_stops', ['route_id' => $route, 'student_id' => $child, 'stop_order' => $i, 'lat' => 10 + $i / 1000, 'lng' => 76.3]);
    }
    add('student_baselines', ['student_id' => $child, 'teacher_id' => $people['teacher'], 'gross_motor' => 'Runs', 'recorded_at' => $day('-90 day')]);
    add('child_observations', ['student_id' => $child, 'author_id' => $people['teacher'], 'author_name' => 'Sweep Teacher', 'grade' => $grade,
        'observed_on' => $day('-3 day'), 'submission_token' => bin2hex(random_bytes(32))]);
    add('logbook_entries', ['log_type' => 'incident', 'occurred_at' => $day('-1 day') . ' 10:00:00', 'student_id' => $child, 'title' => 'Bump', 'logged_by' => $ids[0]]);
}
$trip = add('transport_trips', ['route_id' => $route, 'trip_date' => $day('today'), 'direction' => 'pickup', 'status' => 'running', 'started_at' => date('Y-m-d H:i:s')]);
foreach ([0, 3, 6] as $i) add('transport_trip_stops', ['trip_id' => $trip, 'student_id' => $children[$i], 'stop_order' => $i]);

// ---- Calendar, leave and one parent page with two children. ----------------
add('school_calendar', ['kind' => 'holiday', 'title' => "Founder's day & more", 'starts_on' => $day('+5 day'), 'ends_on' => $day('+6 day'), 'notes' => '']);
add('school_calendar', ['kind' => 'holiday', 'title' => 'UKG trip rest day', 'starts_on' => $day('today'), 'ends_on' => $day('today'), 'grade' => 'UKG', 'notes' => '']);
add('school_calendar', ['kind' => 'meeting', 'title' => 'Parent meeting', 'starts_on' => $day('+9 day'), 'ends_on' => $day('+9 day'), 'starts_at' => '10:30:00', 'grade' => 'LKG', 'notes' => 'Bring the diary']);
add('school_calendar', ['kind' => 'event', 'title' => 'Staff training', 'starts_on' => $day('-9 day'), 'ends_on' => $day('-9 day'), 'for_parents' => 0, 'notes' => '']);
$page = add('parent_page_links', ['token' => bin2hex(random_bytes(32)), 'created_by_user_id' => $ids[0]]);
foreach ([6, 9] as $i) add('parent_page_children', ['link_id' => $page, 'student_id' => $children[$i]]);
add('child_leave_requests', ['student_id' => $children[10], 'starts_on' => $day('today'), 'ends_on' => $day('+2 day'), 'reason' => "Fever & cold, says 'mum'"]);
add('child_leave_requests', ['student_id' => $children[6], 'link_id' => $page, 'starts_on' => $day('+3 day'), 'ends_on' => $day('+3 day')]);
add('app_settings', ['setting_key' => 'parent_page_whatsapp', 'setting_value' => '9000000000']);
add('app_settings', ['setting_key' => 'parent_page_fees', 'setting_value' => '1']);

$post = add('school_calendar', ['kind' => 'message', 'title' => "Sports day & kids' picnic", 'notes' => "Come in <white>.\nDetails: https://example.com/day?a=1&b=2.", 'created_by_user_id' => $ids[0]]);
add('school_calendar', ['kind' => 'message', 'title' => 'LKG only', 'notes' => 'Bring a leaf.', 'grade' => 'LKG']);
add('school_post_seen', ['post_id' => $post, 'link_id' => $page]);

// ---- Office. ----------------------------------------------------------------
$stages = $pdo->query('SELECT code FROM crm_stages ORDER BY id')->fetchAll(PDO::FETCH_COLUMN);
for ($i = 0; $i < 2 * count($stages); $i++) {
    $phone = sprintf('98000000%02d', $i);
    $family = add('inquiry_families', ['primary_name' => "Lead $i", 'primary_phone' => $phone, 'status' => $stages[$i % count($stages)],
        'owner_id' => $i % 2 ? $people['admin'] : $people['office'], 'expected_fee' => 50000, 'expected_start' => $day('+60 day')]);
    add('inquiry_children', ['family_id' => $family, 'first_name' => "Kid $i", 'dob' => '2023-01-01', 'target_grade' => 'Nursery']);
    add('inquiry_touchpoints', ['family_id' => $family, 'kind' => 'call', 'occurred_at' => $day("-$i day") . ' 10:00:00', 'follow_up_at' => $day(($i - 10) . ' day') . ' 11:00:00', 'body' => 'Called']);
    add('crm_appointments', ['family_id' => $family, 'scheduled_at' => $day(($i - 5) . ' day') . ' 11:00:00']);
    add('crm_bot_messages', ['family_id' => $family, 'phone' => $phone, 'phone_last10' => $phone, 'direction' => $i % 2 ? 'in' : 'out', 'body' => 'Hello']);
}
$columns = $pdo->query('SELECT id FROM task_columns ORDER BY position')->fetchAll(PDO::FETCH_COLUMN);
for ($i = 0; $i < 12; $i++) {
    add('tasks', ['title' => "Task $i", 'column_id' => $columns[$i % count($columns)], 'due_date' => $day(($i - 6) . ' day'),
        'assigned_to_user_id' => $ids[$i % count($ids)], 'created_by_user_id' => $ids[0]]);
    add('expenses', ['user_id' => $ids[$i % count($ids)], 'merchant' => "Shop $i", 'expense_date' => $day("-$i day"), 'amount' => 100 + $i,
        'status' => ['submitted', 'approved', 'rejected', 'reimbursed'][$i % 4]]);
}
foreach (['resume_received', 'screening', 'demo', 'offered', 'hired', 'rejected'] as $i => $status) {
    add('recruit_candidates', ['first_name' => "Candidate $i", 'position_applied' => 'caregiver', 'status' => $status]);
    add('inventory_items', ['name' => "Item $i", 'quantity' => $i, 'reorder_level' => 3]);
    add('parent_feedback', ['entry_date' => $day('-2 day'), 'student_id' => $children[$i], 'parent_comments' => 'Thank you']);
}
foreach ($pdo->query('SELECT id FROM mm_materials ORDER BY id LIMIT 20')->fetchAll(PDO::FETCH_COLUMN) as $i => $material) {
    add('mm_daily_checks', ['material_id' => $material, 'check_date' => $day('today'), 'condition_code' => 'good']);
    add('mm_condition_checks', ['material_id' => $material, 'period' => date('Y-m'), 'condition_code' => $i % 5 ? 'good' : 'missing', 'needs_replacement' => $i % 5 ? 0 : 1]);
}
add('mm_share_links', ['token' => bin2hex(random_bytes(32)), 'period' => date('Y-m'), 'label' => 'Kreedo', 'created_by_user_id' => $ids[0]]);
add('weekly_plans', ['teacher_id' => $people['teacher'], 'week_key' => date('o-\WW'), 'class_grade' => 'LKG', 'status' => 'submitted', 'addressed_to_user_id' => $ids[0]]);
// Never let a sweep reach a real outside service.
$pdo->exec("DELETE FROM app_settings WHERE setting_key LIKE 'postiz%' OR setting_key LIKE '%\\_url'");

echo json_encode($people), "\n";
