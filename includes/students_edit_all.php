<?php
/**
 * includes/students_edit_all.php — the "Edit all" view of students/index.php.
 *
 * A spreadsheet-style table: one row per child, common fields editable in
 * place, one Save button. Only the fields shown are written; medical notes and
 * withdrawal details stay on /students/edit.php.
 */
declare(strict_types=1);

const STUDENTS_EDIT_GENDERS = ['Male', 'Female', 'Other'];

// Helper: upsert one parent row (father / mother) for a student. Inserts
// when name is set and no row exists; updates when both exist; deletes the
// row when name is cleared.
function students_edit_parent(PDO $pdo, int $studentId, string $relation, array $r): void
{
    $name  = trim((string)($r['name']  ?? ''));
    $phone = trim((string)($r['phone'] ?? ''));
    $email = trim((string)($r['email'] ?? ''));

    $sel = $pdo->prepare("SELECT id FROM student_parents WHERE student_id = :s AND relation = :r LIMIT 1");
    $sel->execute([':s' => $studentId, ':r' => $relation]);
    $existingId = (int)($sel->fetchColumn() ?: 0);

    if ($name === '' && $phone === '' && $email === '') {
        // Empty triple → remove the relation row if present.
        if ($existingId > 0) {
            $pdo->prepare("DELETE FROM student_parents WHERE id = :id")->execute([':id' => $existingId]);
        }
        return;
    }
    // Must have at least a name for the parent record to be meaningful.
    if ($name === '') $name = ucfirst($relation);

    if ($existingId > 0) {
        $pdo->prepare("
            UPDATE student_parents SET name=:n, phone=:p, email=:e
            WHERE id=:id
        ")->execute([
            ':n'=>$name, ':p'=>$phone ?: null, ':e'=>$email ?: null,
            ':id'=>$existingId,
        ]);
    } else {
        $pdo->prepare("
            INSERT INTO student_parents (student_id, relation, name, phone, email, is_primary)
            VALUES (:s, :rel, :n, :p, :e, :pr)
        ")->execute([
            ':s'=>$studentId, ':rel'=>$relation, ':n'=>$name,
            ':p'=>$phone ?: null, ':e'=>$email ?: null,
            ':pr'=>$relation === 'father' ? 1 : 0, // father defaults to primary if no one else
        ]);
    }
}

/** Save the posted rows in one transaction and report the result as a flash message. */
function students_edit_save(array $rows, array $teacherIds): void
{
    $saved = 0;
    $skipped = [];
    $pdo = db();
    $pdo->beginTransaction();
    try {
        $upd = $pdo->prepare("
            UPDATE students SET
                admission_number = :adm, first_name = :f, last_name = :l,
                grade = :g, teacher_id = :tid, gender = :gender,
                enrollment_status = :es, academic_year = :ay, is_active = :active,
                emergency_contact_name = :emN, emergency_contact_phone = :emP,
                home_address = :addr, permanent_address = :paddr
            WHERE id = :id
        ");
        foreach ($rows as $sid => $r) {
            $sid = (int)$sid;
            if ($sid <= 0 || !is_array($r)) continue;
            // PHP drops every field past max_input_vars (1,000 by default). A row
            // without its last field was cut short, and saving it would blank the rest.
            if (!isset($r['complete'])) { $skipped[] = "#$sid — did not arrive in full, please save it again"; continue; }

            $first = trim($r['first_name'] ?? '');
            $grade = $r['grade'] ?? '';
            $tid   = (int)($r['teacher_id'] ?? 0);
            $name  = $first !== '' ? $first : ('#' . $sid);

            if ($first === '')                              { $skipped[] = "$name — first name blank"; continue; }
            if (!in_array($grade, grade_names(), true))     { $skipped[] = "$name — invalid grade"; continue; }
            if (!in_array($tid, $teacherIds, true))         { $skipped[] = "$name — teacher not set"; continue; }

            $gender = $r['gender'] ?? '';
            if ($gender !== '' && !in_array($gender, STUDENTS_EDIT_GENDERS, true)) $gender = '';

            $es = $r['enrollment_status'] ?? 'enrolled';
            if (!array_key_exists($es, ENROLLMENT_STATUSES)) $es = 'enrolled';

            $ay = trim($r['academic_year'] ?? '');
            if (!preg_match('/^\d{4}-\d{2}$/', $ay)) $ay = current_academic_year();

            $adm    = trim($r['admission_number'] ?? '');
            $active = !empty($r['is_active']) ? 1 : 0;

            $emN  = trim($r['emergency_name']  ?? '');
            $emP  = trim($r['emergency_phone'] ?? '');
            $addr = trim($r['home_address']      ?? '');
            $paddr= trim($r['permanent_address'] ?? '');

            $upd->execute([
                ':adm' => $adm !== '' ? $adm : null,
                ':f' => $first, ':l' => trim($r['last_name'] ?? ''),
                ':g' => $grade, ':tid' => $tid, ':gender' => $gender ?: null,
                ':es' => $es, ':ay' => $ay, ':active' => $active,
                ':emN' => $emN ?: null, ':emP' => $emP ?: null,
                ':addr' => $addr ?: null, ':paddr' => $paddr ?: null,
                ':id' => $sid,
            ]);

            if (is_array($r['father'] ?? null)) students_edit_parent($pdo, $sid, 'father', $r['father']);
            if (is_array($r['mother'] ?? null)) students_edit_parent($pdo, $sid, 'mother', $r['mother']);

            $saved++;
        }
        $pdo->commit();
    } catch (Throwable $e) {
        $pdo->rollBack();
        error_log('Students edit-all failed: ' . $e->getMessage());
        flash_set('error', 'Save failed, so nothing was changed. Please try again.');
        return;
    }

    $msg = "$saved student" . ($saved === 1 ? '' : 's') . ' saved.';
    if ($skipped) $msg .= ' Skipped ' . count($skipped) . ': ' . implode('; ', array_slice($skipped, 0, 5)) . (count($skipped) > 5 ? '…' : '');
    flash_set($skipped ? 'error' : 'ok', $msg);
}

/** Father and mother of the children on screen: [student_id][relation]. */
function students_edit_parents(array $students): array
{
    if (!$students) return [];
    $ids = array_map(static fn(array $s): int => (int)$s['id'], $students);
    $st = db()->prepare("
        SELECT student_id, relation, name, phone, email
        FROM student_parents
        WHERE student_id IN (" . implode(',', array_fill(0, count($ids), '?')) . ") AND relation IN ('father','mother')
    ");
    $st->execute($ids);
    $parents = [];
    foreach ($st as $r) {
        $parents[(int)$r['student_id']][$r['relation']] = ['name' => $r['name'] ?? '', 'phone' => $r['phone'] ?? '', 'email' => $r['email'] ?? ''];
    }
    return $parents;
}

function students_edit_render(array $students, array $teachers, array $validGrades, array $availableYears): void
{
    $parentByStudent = students_edit_parents($students);
    ?>
<form method="post" id="gridForm">
    <input type="hidden" name="_csrf" value="<?= e(csrf_token()) ?>">

    <div class="grid-actions-bar">
        <button class="btn btn-primary" type="submit">Save all changes</button>
        <span class="muted small">Editing <?= count($students) ?> row<?= count($students) === 1 ? '' : 's' ?> · only the rows you change are saved · ⤢ opens the full profile, where photos are uploaded.</span>
    </div>

    <div class="grid-scroll">
        <table class="grid-table">
            <thead>
                <tr>
                    <th class="grid-sticky-col">First name</th>
                    <th>Last name</th>
                    <th class="grid-cell-center">Photo</th>
                    <th>Admission #</th>
                    <th>Grade</th>
                    <th>Teacher</th>
                    <th>Gender</th>
                    <th>Status</th>
                    <th>Year</th>
                    <th class="grid-cell-center">Active</th>
                    <th>Emergency name</th>
                    <th>Emergency phone</th>
                    <th>Father name</th>
                    <th>Father phone</th>
                    <th>Father email</th>
                    <th>Mother name</th>
                    <th>Mother phone</th>
                    <th>Mother email</th>
                    <th>Home address</th>
                    <th>Permanent address</th>
                    <th class="grid-cell-center">Open</th>
                </tr>
            </thead>
            <tbody>
                <?php foreach ($students as $s):
                    $sid = (int)$s['id']; $p = "rows[$sid]";
                    $father = $parentByStudent[$sid]['father'] ?? ['name'=>'','phone'=>'','email'=>''];
                    $mother = $parentByStudent[$sid]['mother'] ?? ['name'=>'','phone'=>'','email'=>''];
                ?>
                    <tr>
                        <td class="grid-sticky-col"><input type="text" name="<?= $p ?>[first_name]" value="<?= e($s['first_name']) ?>" required></td>
                        <td><input type="text" name="<?= $p ?>[last_name]" value="<?= e($s['last_name'] ?? '') ?>"></td>
                        <td class="grid-cell-center">
                            <?php if (!empty($s['photo_path'])): ?>
                                <img class="grid-avatar" src="<?= e(student_photo_url($s['photo_path'])) ?>" alt="">
                            <?php else: ?>
                                <a class="grid-photo-add" href="/students/edit.php?id=<?= $sid ?>" title="Upload on the full edit page" aria-label="Upload photo">+</a>
                            <?php endif; ?>
                        </td>
                        <td><input type="text" name="<?= $p ?>[admission_number]" value="<?= e($s['admission_number'] ?? '') ?>"></td>
                        <td>
                            <select name="<?= $p ?>[grade]">
                                <?php foreach ($validGrades as $g): ?>
                                    <option value="<?= e($g) ?>" <?= $s['grade'] === $g ? 'selected' : '' ?>><?= e($g) ?></option>
                                <?php endforeach; ?>
                            </select>
                        </td>
                        <td>
                            <select name="<?= $p ?>[teacher_id]">
                                <option value="0">—</option>
                                <?php foreach ($teachers as $t): ?>
                                    <option value="<?= (int)$t['id'] ?>" <?= (int)($s['teacher_id'] ?? 0) === (int)$t['id'] ? 'selected' : '' ?>><?= e($t['name']) ?></option>
                                <?php endforeach; ?>
                            </select>
                        </td>
                        <td>
                            <select name="<?= $p ?>[gender]">
                                <option value="">—</option>
                                <?php foreach (STUDENTS_EDIT_GENDERS as $g): ?>
                                    <option value="<?= e($g) ?>" <?= ($s['gender'] ?? '') === $g ? 'selected' : '' ?>><?= e($g) ?></option>
                                <?php endforeach; ?>
                            </select>
                        </td>
                        <td>
                            <select name="<?= $p ?>[enrollment_status]">
                                <?php foreach (ENROLLMENT_STATUSES as $code => $label): ?>
                                    <option value="<?= e($code) ?>" <?= ($s['enrollment_status'] ?? 'enrolled') === $code ? 'selected' : '' ?>><?= e($label) ?></option>
                                <?php endforeach; ?>
                            </select>
                        </td>
                        <td>
                            <select name="<?= $p ?>[academic_year]">
                                <?php foreach ($availableYears as $y): ?>
                                    <option value="<?= e($y) ?>" <?= ($s['academic_year'] ?? '') === $y ? 'selected' : '' ?>><?= e($y) ?></option>
                                <?php endforeach; ?>
                            </select>
                        </td>
                        <td class="grid-cell-center"><input type="checkbox" name="<?= $p ?>[is_active]" value="1" <?= ($s['is_active'] ?? 1) ? 'checked' : '' ?>></td>
                        <td><input type="text"  name="<?= $p ?>[emergency_name]"  value="<?= e($s['emergency_contact_name']  ?? '') ?>"></td>
                        <td><input type="tel"   name="<?= $p ?>[emergency_phone]" value="<?= e($s['emergency_contact_phone'] ?? '') ?>"></td>
                        <td><input type="text"  name="<?= $p ?>[father][name]"  value="<?= e($father['name'])  ?>"></td>
                        <td><input type="tel"   name="<?= $p ?>[father][phone]" value="<?= e($father['phone']) ?>"></td>
                        <td><input type="email" name="<?= $p ?>[father][email]" value="<?= e($father['email']) ?>"></td>
                        <td><input type="text"  name="<?= $p ?>[mother][name]"  value="<?= e($mother['name'])  ?>"></td>
                        <td><input type="tel"   name="<?= $p ?>[mother][phone]" value="<?= e($mother['phone']) ?>"></td>
                        <td><input type="email" name="<?= $p ?>[mother][email]" value="<?= e($mother['email']) ?>"></td>
                        <td><textarea name="<?= $p ?>[home_address]"      rows="1"><?= e($s['home_address']      ?? '') ?></textarea></td>
                        <td><textarea name="<?= $p ?>[permanent_address]" rows="1"><?= e($s['permanent_address'] ?? '') ?></textarea></td>
                        <td class="grid-cell-center"><a class="btn btn-ghost btn-small" href="/students/edit.php?id=<?= $sid ?>" title="Full profile (upload photos here)" aria-label="Open full profile">⤢</a><input type="hidden" name="<?= $p ?>[complete]" value="1"></td>
                    </tr>
                <?php endforeach; ?>
            </tbody>
        </table>
    </div>

    <div class="grid-actions-bar">
        <button class="btn btn-primary" type="submit">Save all changes</button>
    </div>
</form>
<script>
// Send only the rows that were changed: the whole school is more fields than PHP accepts at once.
document.getElementById('gridForm').addEventListener('submit', function (event) {
    var changed = 0;
    this.querySelectorAll('tbody tr').forEach(function (row) {
        var fields = Array.from(row.querySelectorAll('input, select, textarea'));
        var dirty = fields.some(function (f) {
            if (f.type === 'checkbox') return f.checked !== f.defaultChecked;
            if (f.tagName !== 'SELECT') return f.value !== f.defaultValue;
            var before = Array.from(f.options).findIndex(function (o) { return o.defaultSelected; });
            return f.selectedIndex !== Math.max(before, 0);
        });
        if (dirty) changed++;
        else fields.forEach(function (f) { f.disabled = true; });
    });
    if (changed) return;
    event.preventDefault();
    this.querySelectorAll('tbody :disabled').forEach(function (f) { f.disabled = false; });
    this.querySelector('.grid-actions-bar .muted').textContent = 'Nothing has changed yet.';
});
// Coming back with the Back button must not leave unchanged rows locked.
window.addEventListener('pageshow', function () {
    document.querySelectorAll('#gridForm tbody :disabled').forEach(function (f) { f.disabled = false; });
});
</script>
<?php
}
