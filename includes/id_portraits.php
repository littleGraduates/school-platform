<?php
declare(strict_types=1);

require_once __DIR__ . '/functions.php';
require_once __DIR__ . '/id_cards.php';

// Profile uploads receive unique filenames/document IDs. Survey submissions
// receive unique response IDs. A changed source must not inherit old edits.
function id_portrait_source(array $card): string
{
    if (empty($card['photo'])) return '';
    return hash('sha256', id_survey_person($card) . '|' . $card['photo']);
}

/** Resolve one active member, never load every roster image per request. */
function id_portrait_current(PDO $pdo, string $kind, int $id): ?array
{
    if ($kind === 'student') {
        $sql = "SELECT photo_path FROM students WHERE id = ?
            AND COALESCE(is_active, 1) = 1 AND COALESCE(enrollment_status, 'enrolled') = 'enrolled'";
    } elseif ($kind === 'teacher') {
        $sql = "SELECT (SELECT MAX(d.id) FROM staff_documents d
                WHERE d.user_id = u.id AND d.kind = 'photo') AS photo_id
            FROM users u WHERE u.id = ? AND u.role = 'teacher' AND u.active = 1";
    } else {
        return null;
    }
    $query = $pdo->prepare($sql);
    $query->execute([$id]);
    $row = $query->fetch(PDO::FETCH_ASSOC);
    if (!$row) return null;
    $card = ['kind' => $kind, 'id' => $id, 'photo' => ''];
    if (!empty($row['photo_path'])) $card['photo'] = student_photo_url($row['photo_path']);
    if (!empty($row['photo_id'])) $card['photo'] = '/staff/download.php?id=' . (int)$row['photo_id'];

    // answers is LONGTEXT and can contain malformed JSON. Prefilter by the
    // roster key, then require the exact typed person and a usable photo.
    $person = id_survey_person($card);
    $query = $pdo->prepare("SELECT r.id, r.answers FROM surveys s JOIN survey_responses r ON r.survey_id = s.id
        WHERE s.id = ? AND s.spec_key = ? AND r.answers LIKE ?
        ORDER BY r.submitted_at DESC, r.id DESC");
    $query->execute([ID_PHOTO_SURVEY, ID_PHOTO_SPEC, '%"' . $person . '"%']);
    foreach ($query as $response) {
        $answer = json_decode($response['answers'], true);
        if (($answer['person'] ?? null) !== $person || !id_survey_image($answer)) continue;
        $card['photo'] = survey_photo_staff_url((int)$response['id'], 'photo');
        break;
    }
    return $card['photo'] === '' ? null : $card;
}

const ID_PORTRAIT_DIR = __DIR__ . '/../uploads/id_portraits';
const ID_PORTRAIT_MAX_BYTES = 2 * 1024 * 1024;
const ID_PORTRAIT_HEADER = 33; // One polo flag + a 32-hex revision, followed by PNG bytes.
// Flag 2 appends four signed bytes before the PNG. Older files stay readable.
const ID_PORTRAIT_FIT_BYTES = 4;

function id_portrait_fit(string $value): string
{
    $fields = explode(',', $value);
    if (count($fields) !== 4) throw new InvalidArgumentException('Invalid fit.');
    foreach ([36, 36, 20, 10] as $i => $limit) {
        $n = filter_var($fields[$i], FILTER_VALIDATE_INT);
        if ($n === false || abs($n) > $limit) throw new InvalidArgumentException('Invalid fit.');
    }
    return pack('c4', ...array_map('intval', $fields));
}

function id_portrait_path(array $card, string $dir = ID_PORTRAIT_DIR): string
{
    return $dir . '/' . id_survey_person($card) . '-' . id_portrait_source($card) . '.dat';
}

/** Read only the short revision header while displaying a roster. */
function id_portrait_url(array $card, string $dir = ID_PORTRAIT_DIR): string
{
    $source = id_portrait_source($card);
    if ($source === '') return '';
    $path = id_portrait_path($card, $dir);
    if (is_link($dir) || is_link($path) || !is_file($path)) return '';
    $bytes = @file_get_contents($path, false, null, 0, ID_PORTRAIT_HEADER + ID_PORTRAIT_FIT_BYTES);
    if (!$bytes || strlen($bytes) < ID_PORTRAIT_HEADER + ID_PORTRAIT_FIT_BYTES) return '';
    $header = substr($bytes, 0, ID_PORTRAIT_HEADER);
    if (!preg_match('/^[0-4][a-f0-9]{32}$/D', $header)) return '';
    $manual = $header[0] === '2' ? implode(',', unpack('c4', substr($bytes, ID_PORTRAIT_HEADER))) : '';
    return '/id_cards/portrait.php?kind=' . $card['kind'] . '&id=' . $card['id']
        . '&source=' . $source . '&v=' . substr($header, 1)
        . ($card['kind'] === 'student' ? match ($header[0]) {
            '1', '2' => '&polo=1', '3' => '&polo=review', '4' => '&polo=existing', default => '',
        } : '')
        . ($manual !== '' ? '&fit=' . $manual : '');
}

function id_portrait_valid_png(string $png): bool
{
    if (strlen($png) > ID_PORTRAIT_MAX_BYTES || !str_ends_with($png, "\x00\x00\x00\x00IEND\xae\x42\x60\x82")) return false;
    $info = @getimagesizefromstring($png);
    return $info && $info[2] === IMAGETYPE_PNG && $info[0] === 480 && $info[1] === 600
        && @imagecreatefromstring($png) !== false;
}

function id_portrait_prepare_dir(string $dir): void
{
    if (is_link($dir) || (!is_dir($dir) && !@mkdir($dir, 0700) && !is_dir($dir))) {
        throw new RuntimeException('Portrait folder unavailable.');
    }
    // The deployment preserves uploads, including any pre-existing access
    // rules. Ensure this new directory is independently protected as well.
    $deny = $dir . '/.htaccess';
    $rule = "Require all denied\n";
    if (!is_file($deny) && @file_put_contents($deny, $rule, LOCK_EX) !== strlen($rule)) {
        throw new RuntimeException('Portrait folder protection unavailable.');
    }
}

/** Save image, revision and polo state together via a same-directory rename. */
function id_portrait_save(array $card, string $png, bool $polo, string $dir = ID_PORTRAIT_DIR,
                          string $fit = '', string $detected = ''): void
{
    if (!id_portrait_source($card) || !id_portrait_valid_png($png)) {
        throw new InvalidArgumentException('A 480 × 600 PNG portrait is required.');
    }
    id_portrait_prepare_dir($dir);
    $flag = '0';
    if ($card['kind'] === 'student') {
        $flag = $polo ? '1' : match ($detected) {
            'review', 'unavailable' => '3', 'existing' => '4', default => '0',
        };
    }
    $settings = $flag === '1' && $fit !== '' ? id_portrait_fit($fit) : '';
    $bytes = ($settings !== '' ? '2' : $flag) . bin2hex(random_bytes(16)) . $settings . $png;
    $temp = $dir . '/.' . bin2hex(random_bytes(16)) . '.tmp';
    try {
        if (@file_put_contents($temp, $bytes) !== strlen($bytes)
            || !@rename($temp, id_portrait_path($card, $dir))) {
            throw new RuntimeException('Portrait write failed.');
        }
    } finally {
        if (is_file($temp)) @unlink($temp);
    }
}

function id_portrait_restore(array $card, string $dir = ID_PORTRAIT_DIR): void
{
    $path = id_portrait_path($card, $dir);
    if (is_link($dir) || is_link($path) || (is_file($path) && !@unlink($path))) {
        throw new RuntimeException('Could not restore the portrait.');
    }
}
