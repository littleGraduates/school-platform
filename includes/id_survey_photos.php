<?php
declare(strict_types=1);
require_once __DIR__ . '/survey_photos.php';

// Only the school's ID photo collection opts in. Generic surveys also
// accept photos, including family and trip photos that are not ID portraits.
const ID_PHOTO_SURVEY = 6;
const ID_PHOTO_SPEC = 'id_card_photos_2026';

function id_survey_person(array $card): string
{
    return ($card['kind'] === 'student' ? 'student_' : 'staff_') . $card['id'];
}

// Some phones append depth maps or motion data after the JPEG. When
// the primary image does not end near EOF, walk marker lengths to avoid
// mistaking the EXIF thumbnail's EOI for a complete primary scan.
function id_photo_has_jpeg_scan(string $path): bool
{
    $bytes = @file_get_contents($path);
    if (!$bytes || !str_starts_with($bytes, "\xff\xd8")) return false;
    $length = strlen($bytes);
    $scan = false;
    $start = 0;
    for ($pos = 2; $pos < $length - 1;) {
        if ($scan) {
            $pos = strpos($bytes, "\xff", $pos);
            if ($pos === false) return false;
        }
        if ($bytes[$pos] !== "\xff") return false;
        $marker = $pos;
        $pos += strspn($bytes, "\xff", $pos);
        if ($pos >= $length) return false;
        $code = ord($bytes[$pos++]);
        if ($scan && ($code === 0 || ($code >= 0xd0 && $code <= 0xd7))) continue;
        if ($code === 0xd9) return $scan && $marker > $start;
        if ($code < 0xc0 || ($code >= 0xd0 && $code <= 0xd8) || $pos + 2 > $length) return false;
        $size = unpack('n', $bytes, $pos)[1];
        if ($size < 2) return false;
        $pos += $size;
        $scan = $code === 0xda;
        if ($scan) $start = $pos;
    }
    return false;
}

/** Validate only permanent, readable, browser-compatible survey images. */
function id_survey_image(array $answer, ?string &$issue = null): ?array
{
    $issue = 'invalid_reference';
    $photo = $answer['photo'] ?? null;
    if (!is_array($photo) || !is_string($photo['file'] ?? null) || !is_string($photo['mime'] ?? null)) return null;
    $ref = survey_photo_ref($photo);
    if (!$ref || !survey_photo_previewable($ref['mime'])) return null;
    $issue = 'file_unavailable';
    $dir = realpath(survey_photos_dir());
    if (!$dir) return null;
    $path = $dir . '/' . $ref['file'];
    if (realpath($path) !== $path || !is_file($path) || !is_readable($path)) return null;
    $issue = 'size_mismatch';
    $bytes = filesize($path);
    if (!$bytes || $bytes > SURVEY_PHOTO_MAX_BYTES || ($ref['size'] && $ref['size'] !== $bytes)) return null;
    $issue = 'invalid_image';
    $image = @getimagesize($path);
    if (!$image || !$image[0] || !$image[1] || $image['mime'] !== $ref['mime']
        || survey_photo_detect_mime($path) !== $ref['mime']) return null;
    $issue = 'incomplete_image';
    // getimagesize can succeed on the header of a truncated image. Check the
    // container as well without decoding the whole school's photos on each GET.
    if ($ref['mime'] === 'image/webp') {
        if (@file_get_contents($path, false, null, 4, 4) !== pack('V', $bytes - 8)) return null;
    } else {
        $end = $ref['mime'] === 'image/png' ? "IEND\xae\x42\x60\x82" : "\xff\xd9";
        $tail = @file_get_contents($path, false, null, max(0, $bytes - 128));
        if (!$tail || (!str_contains($tail, $end)
            && ($ref['mime'] !== 'image/jpeg' || !id_photo_has_jpeg_scan($path)))) return null;
    }
    $issue = null;
    return ['path' => $path, 'mime' => $ref['mime'], 'size' => $bytes];
}

/**
 * Survey choices are typed roster IDs. Never infer identity from names,
 * row order, uploaded filenames or a bare numeric ID shared by both rosters.
 */
function id_survey_latest(PDO $pdo, ?int $cutoff = null): array
{
    // An older picture may become the best available card preview if a
    // response disappears. Do not let it roll back a newer profile update.
    $imported = [];
    foreach ($pdo->query("SELECT kind, subject_id AS id, submitted_at, response_id
        FROM id_card_photo_imports ORDER BY submitted_at DESC, response_id DESC") as $record) {
        $imported[id_survey_person($record)] ??= [$record['submitted_at'], (int)$record['response_id']];
    }
    $query = $pdo->prepare("SELECT r.id, r.answers, r.submitted_at
        FROM surveys s JOIN survey_responses r ON r.survey_id = s.id
        WHERE s.id = ? AND s.spec_key = ? AND r.id <= ?
        ORDER BY r.submitted_at DESC, r.id DESC");
    $query->execute([ID_PHOTO_SURVEY, ID_PHOTO_SPEC, $cutoff ?? PHP_INT_MAX]);
    $photos = [];
    foreach ($query as $row) {
        $answer = json_decode($row['answers'], true);
        $person = $answer['person'] ?? null;
        if (!is_string($person) || !preg_match('/^(student|staff)_[1-9][0-9]*$/D', $person)
            || isset($photos[$person]['id'])) continue;
        if (!id_survey_image($answer, $issue)) {
            $photos[$person]['review'] = true;
            if (!empty($answer['photo'])) $photos[$person]['issue'] ??= $issue;
            continue;
        }
        $photos[$person] = [
            'id' => (int)$row['id'],
            'pending' => !isset($imported[$person]) || [$row['submitted_at'], (int)$row['id']] > $imported[$person],
            'review' => isset($photos[$person]),
        ];
    }
    return $photos;
}

/** Bind admin confirmation to the actual outstanding responses and profiles. */
function id_photo_batch_hash(array $cards): string
{
    $pending = [];
    foreach ($cards as $card) {
        if ($card['pending']) $pending[id_survey_person($card)] = [$card['survey_id'], $card['fallback']];
    }
    return hash('sha256', json_encode($pending, JSON_THROW_ON_ERROR));
}

/** Copy to an independent, random profile filename. Preserve the survey
 * original and every previous profile file. Only remove our own partial copy.
 */
function id_copy_survey_image(string $root, string $folder, array $image): string
{
    $dir = $root . '/' . $folder;
    if (!is_dir($dir) && !@mkdir($dir, 0755, true) && !is_dir($dir)) {
        throw new RuntimeException('Profile folder unavailable.');
    }
    if (realpath($dir) !== $dir) throw new RuntimeException('Invalid profile folder.');
    $name = 'survey_' . bin2hex(random_bytes(16)) . '.' . SURVEY_PHOTO_MIME_EXT[$image['mime']];
    $path = $dir . '/' . $name;
    $handle = @fopen($path, 'xb');
    if (!$handle) throw new RuntimeException('Cannot create profile photo.');
    try {
        $bytes = file_get_contents($image['path']);
        if ($bytes === false || strlen($bytes) !== $image['size']
            || fwrite($handle, $bytes) !== $image['size'] || !fflush($handle)
            || hash_file('sha256', $path) !== hash('sha256', $bytes)) {
            throw new RuntimeException('Profile photo verification failed.');
        }
    } catch (Throwable $e) {
        @unlink($path);
        throw $e;
    } finally {
        fclose($handle);
    }
    return $path;
}

/** Lock the person and saved response before touching the profile. */
function id_import_profile(PDO $pdo, array $card, string $root, ?int $actor): bool
{
    $id = $card['id'];
    $student = $card['kind'] === 'student';
    $lock = $pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'mysql' ? ' FOR UPDATE' : '';
    $path = null;
    $pdo->beginTransaction();
    try {
        $person = $pdo->prepare(($student
            ? "SELECT photo_path FROM students WHERE id = ? AND COALESCE(is_active, 1) = 1
                AND COALESCE(enrollment_status, 'enrolled') = 'enrolled'"
            : "SELECT id FROM users WHERE id = ? AND role = 'teacher' AND active = 1") . $lock);
        $person->execute([$id]);
        $profile = $person->fetch(PDO::FETCH_ASSOC);
        if (!$profile) throw new RuntimeException('Roster changed.');
        $response = $pdo->prepare("SELECT r.answers, r.submitted_at FROM survey_responses r JOIN surveys s ON s.id = r.survey_id
            WHERE r.id = ? AND s.id = ? AND s.spec_key = ?" . $lock);
        $response->execute([$card['survey_id'], ID_PHOTO_SURVEY, ID_PHOTO_SPEC]);
        $row = $response->fetch(PDO::FETCH_ASSOC);
        $answer = json_decode($row['answers'] ?? '', true);
        if (($answer['person'] ?? null) !== id_survey_person($card) || !($image = id_survey_image($answer))) {
            throw new RuntimeException('Survey photo changed.');
        }
        $check = $pdo->prepare("SELECT response_id FROM id_card_photo_imports WHERE kind = ? AND subject_id = ?
            AND (submitted_at, response_id) >= (?, ?) LIMIT 1" . $lock);
        $check->execute([$card['kind'], $id, $row['submitted_at'], $card['survey_id']]);
        if ($check->fetchColumn() !== false) {
            $pdo->rollBack();
            return false;
        }
        if ($student) {
            $previous = $profile['photo_path'];
            $current = $previous ? student_photo_url($previous) : '';
        } else {
            $latest = $pdo->prepare("SELECT id, stored_name FROM staff_documents
                WHERE user_id = ? AND kind = 'photo' ORDER BY id DESC LIMIT 1" . $lock);
            $latest->execute([$id]);
            $doc = $latest->fetch(PDO::FETCH_ASSOC);
            $previous = $doc['stored_name'] ?? null;
            $current = $doc ? '/staff/download.php?id=' . $doc['id'] : '';
        }
        if ($current !== $card['fallback']) throw new RuntimeException('Profile changed during import.');
        $path = id_copy_survey_image($root, $student ? 'student_photos' : 'staff_docs/' . $id, $image);
        $name = basename($path);
        $documentId = null;
        if ($student) {
            $pdo->prepare("UPDATE students SET photo_path = ? WHERE id = ?")->execute([$name, $id]);
        } else {
            $pdo->prepare("INSERT INTO staff_documents
                (user_id, kind, original_name, stored_name, mime_type, size_bytes, uploaded_by)
                VALUES (?, 'photo', ?, ?, ?, ?, ?)")->execute([
                    $id, 'ID photo.' . pathinfo($name, PATHINFO_EXTENSION), $name, $image['mime'], $image['size'], $actor,
                ]);
            $documentId = (int)$pdo->lastInsertId();
        }
        $pdo->prepare("INSERT INTO id_card_photo_imports
            (response_id, submitted_at, kind, subject_id, previous_photo, stored_photo, staff_document_id, actor_id)
            VALUES (?, ?, ?, ?, ?, ?, ?, ?)")->execute([
                $card['survey_id'], $row['submitted_at'], $card['kind'], $id, $previous, $name, $documentId, $actor,
            ]);
        $pdo->commit();
        return true;
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
            if ($path) @unlink($path);
        }
        throw $e;
    }
}

/** Only invoked by a confirmed admin POST or the one-time release job.
 * A public survey submission must never directly change school profiles.
 */
function id_sync_profiles(PDO $pdo, array $viewer, string $uploadsRoot, ?int $cutoff = null, ?string $batch = null): array
{
    if (($viewer['role'] ?? '') !== 'admin') throw new RuntimeException('Administrator required.');
    $root = realpath($uploadsRoot);
    if (!$root || !is_dir($root)) throw new RuntimeException('Uploads unavailable.');
    $cards = id_card_roster($pdo, $viewer, $cutoff);
    if ($batch !== null && !hash_equals(id_photo_batch_hash($cards), $batch)) {
        throw new RuntimeException('Refresh the survey list before updating profiles.');
    }
    $result = ['student' => 0, 'teacher' => 0, 'failed' => 0];
    foreach ($cards as $card) {
        if (!$card['pending']) continue;
        try {
            if (id_import_profile($pdo, $card, $root, $viewer['id'] ?? null)) $result[$card['kind']]++;
        } catch (Throwable $e) {
            error_log('ID photo import failed for survey response ' . $card['survey_id'] . ': ' . $e->getMessage());
            $result['failed']++;
        }
    }
    return $result;
}
