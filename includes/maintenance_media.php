<?php
declare(strict_types=1);

const MAINTENANCE_MEDIA_DIR = __DIR__ . '/../uploads/maintenance';
const MAINTENANCE_MEDIA_LIMIT = 4 * 1024 * 1024;
const MAINTENANCE_MEDIA_TYPES = [
    'photo' => ['jpg' => 'image/jpeg'],
    'voice' => ['webm' => 'audio/webm', 'ogg' => 'audio/ogg', 'm4a' => 'audio/mp4',
                'mp3' => 'audio/mpeg', 'wav' => 'audio/wav'],
];

/** Only server-generated names may be opened or removed, even on transaction rollback. */
function maintenance_media_path(string $kind, ?string $name): ?string
{
    if (!$name || !preg_match('/^[a-f0-9]{32}\.([a-z0-9]+)$/D', $name, $m)
        || !isset(MAINTENANCE_MEDIA_TYPES[$kind][$m[1]])) return null;
    $path = MAINTENANCE_MEDIA_DIR . '/' . $name;
    return is_link(MAINTENANCE_MEDIA_DIR) || is_link($path) ? null : $path;
}

function maintenance_media_remove(array $saved): void
{
    foreach (MAINTENANCE_MEDIA_TYPES as $kind => $_) {
        $path = maintenance_media_path($kind, $saved[$kind] ?? null);
        if ($path && is_file($path)) @unlink($path);
    }
}

/** Mobile Safari often labels an audio recording as video/mp4. Inspect the actual track handlers. */
function maintenance_audio_mp4(string $tmp): bool
{
    require_once __DIR__ . '/postiz_media.php';
    $file = @fopen($tmp, 'rb');
    if (!$file) return false;
    $budget = 2048;
    $data = $audio = false;
    try {
        foreach (postiz_boxes($file, 0, filesize($tmp), $budget) as [$type, $start, $end]) {
            if ($type === 'mdat' && $end > $start) $data = true;
            if ($type !== 'moov') continue;
            foreach (postiz_boxes($file, $start, $end, $budget) as [$box, $a, $b]) {
                if ($box !== 'trak') continue;
                foreach (postiz_boxes($file, $a, $b, $budget) as [$track, $c, $d]) {
                    if ($track !== 'mdia') continue;
                    foreach (postiz_boxes($file, $c, $d, $budget) as [$child, $from, $to]) {
                        if ($child !== 'hdlr') continue;
                        if ($to - $from < 12 || substr(fread($file, 12), 8) !== 'soun') return false;
                        $audio = true;
                    }
                }
            }
        }
        return $audio && $data && $budget >= 0;
    } finally {
        fclose($file);
    }
}

// Read EBML elements by length. A seek index can contain copies of the
// Tracks and Cluster identifiers, so searching for their raw bytes is unsafe.
function maintenance_ebml(string $data): Generator
{
    $end = strlen($data);
    for ($i=0, $count=0; $i<$end && ++$count<=256;) {
        $start = $i;
        $mask = 128;
        while ($mask >= 16 && !(ord($data[$i]) & $mask)) $mask >>= 1;
        if ($mask < 16) break;
        $i += [128=>1,64=>2,32=>3,16=>4][$mask];
        if ($i >= $end) break;
        $type = bin2hex(substr($data,$start,$i-$start));
        $first = ord($data[$i++]);
        if (!$first) break;
        $length = 1;
        for ($mask=128; !($first & $mask); $mask >>= 1) ++$length;
        if ($i + $length - 1 > $end) break;
        $size = $first & ($mask - 1);
        for ($n=1; $n<$length; ++$n) $size = ($size << 8) | ord($data[$i++]);
        if ($size === (1 << (7*$length))-1 && in_array($type,['18538067','1f43b675'],true)) $size = $end-$i;
        if ($size > $end-$i) break;
        yield $type => substr($data,$i,$size);
        $i += $size;
    }
    if ($i !== $end) throw new InvalidArgumentException('Invalid WebM recording. Record another voice note.');
}

function maintenance_audio_webm(string $bytes): bool
{
    $audio = false;
    foreach (maintenance_ebml($bytes) as $id=>$segment) {
        if ($id !== '18538067') continue;
        foreach (maintenance_ebml($segment) as $box=>$value) {
            if ($box === '1f43b675') return $audio && strlen($value)>8;
            if ($box !== '1654ae6b') continue;
            foreach (maintenance_ebml($value) as $key=>$entry) {
                if ($key !== 'ae') continue;
                $fields = iterator_to_array(maintenance_ebml($entry));
                if (ltrim($fields['83'] ?? '',"\0") !== "\x02" ||
                    !in_array($fields['86'] ?? '',['A_OPUS','A_VORBIS'],true)) return false;
                $audio = true;
            }
        }
    }
    return false;
}

function maintenance_voice_extension(string $tmp, string $mime): string
{
    // Ignore browser-supplied names and MIME types. Fileinfo also labels audio-only WebM as video.
    if (in_array($mime, ['audio/mp4', 'audio/x-m4a', 'video/mp4', 'application/mp4'], true)) {
        if (maintenance_audio_mp4($tmp)) return 'm4a';
    } elseif ($mime === 'audio/webm' || $mime === 'video/webm') {
        if (maintenance_audio_webm((string)file_get_contents($tmp))) return 'webm';
    } elseif (in_array($mime, ['audio/ogg', 'application/ogg'], true)) {
        $bytes = (string)file_get_contents($tmp);
        if ((str_contains($bytes, 'OpusHead') || str_contains($bytes, "\x01vorbis")) && !str_contains($bytes, "\x80theora")) return 'ogg';
    } elseif (in_array($mime, ['audio/x-wav', 'audio/wav', 'audio/vnd.wave'], true)) {
        $bytes = (string)file_get_contents($tmp);
        if (str_starts_with($bytes, 'RIFF') && substr($bytes, 8, 4) === 'WAVE') {
            $fmt = false;
            for ($i = 12; $i + 8 <= strlen($bytes); $i += 8 + $length + ($length % 2)) {
                $length = unpack('V', $bytes, $i + 4)[1];
                if ($i + 8 + $length > strlen($bytes)) break;
                $type = substr($bytes, $i, 4);
                if ($type === 'fmt ' && $length >= 16) $fmt = true;
                if ($type === 'data' && $length && $fmt) return 'wav';
            }
        }
    } elseif ($mime === 'audio/mpeg' && preg_match('/\xff[\xe2\xe3\xf2\xf3\xfa\xfb][\x10-\xef]/', (string)file_get_contents($tmp))) {
        return 'mp3';
    }
    throw new InvalidArgumentException('Choose an audio-only WebM, Ogg, M4A, MP3 or WAV file, or record another voice note.');
}

/** Re-encode from pixels to strip GPS/EXIF and limit the size of phone photos. */
function maintenance_photo_write(string $tmp, string $mime, string $path): bool
{
    if (!function_exists('imagecreatefromstring') || !function_exists('imagejpeg')) {
        throw new InvalidArgumentException('Photo processing is unavailable. Send a description or a voice note instead.');
    }
    $info = @getimagesize($tmp);
    if (!$info || !in_array($mime, ['image/jpeg', 'image/png', 'image/webp'], true)
        || $info['mime'] !== $mime || !$info[0] || !$info[1] || max($info[0], $info[1]) > 8192
        || $info[0] * $info[1] > 16000000 || !($image = @imagecreatefromstring((string)file_get_contents($tmp)))) {
        throw new InvalidArgumentException('Choose a JPG, PNG or WebP photo up to 16 megapixels.');
    }
    $scale = min(1, 1920 / max($info[0], $info[1]));
    $width = max(1, (int)round($info[0] * $scale));
    $height = max(1, (int)round($info[1] * $scale));
    $output = imagecreatetruecolor($width, $height);
    imagefill($output, 0, 0, imagecolorallocate($output, 255, 255, 255));
    imagecopyresampled($output, $image, 0, 0, 0, 0, $width, $height, $info[0], $info[1]);
    unset($image);
    if ($mime === 'image/jpeg' && function_exists('exif_read_data')) {
        $orientation = (int)(@exif_read_data($tmp, 'IFD0')['Orientation'] ?? 1);
        if (in_array($orientation, [2, 4, 5, 7], true)) imageflip($output, IMG_FLIP_HORIZONTAL);
        $angle = match ($orientation) { 3, 4 => 180, 5, 8 => 90, 6, 7 => -90, default => 0 };
        if ($angle) $output = imagerotate($output, $angle, 0);
    }
    return @imagejpeg($output, $path, 85);
}

/** Save the optional photo and voice note together. Call maintenance_media_remove if DB insertion fails. */
function maintenance_media_save(array $files): array
{
    $saved = ['photo' => null, 'voice' => null];
    try {
        foreach (MAINTENANCE_MEDIA_TYPES as $kind => $_) {
            $upload = $files[$kind] ?? null;
            if ($upload === null || ($upload['error'] ?? null) === UPLOAD_ERR_NO_FILE) continue;
            $tmp = $upload['tmp_name'] ?? null;
            if (($upload['error'] ?? null) !== UPLOAD_ERR_OK || !is_string($tmp) || !is_uploaded_file($tmp)
                || !filesize($tmp) || filesize($tmp) > MAINTENANCE_MEDIA_LIMIT) {
                throw new InvalidArgumentException('Check your ' . ($kind === 'photo' ? 'photo' : 'voice note') . ' and try again. Each attachment must be 4 MB or smaller.');
            }
            $mime = (string)(new finfo(FILEINFO_MIME_TYPE))->file($tmp);
            $ext = $kind === 'photo' ? 'jpg' : maintenance_voice_extension($tmp, $mime);
            $dir = MAINTENANCE_MEDIA_DIR;
            // Deploys preserve uploads. Deny direct HTTP access even on older installations.
            $deny = $dir . '/.htaccess';
            $rule = "Require all denied\n";
            if (is_link($dir) || (!is_dir($dir) && !@mkdir($dir, 0700, true) && !is_dir($dir)) || is_link($deny)
                || (!is_file($deny) && @file_put_contents($deny, $rule, LOCK_EX) !== strlen($rule))
                || @file_get_contents($deny) !== $rule) {
                throw new InvalidArgumentException('Attachment storage is unavailable. Try again or submit without attachments.');
            }
            $saved[$kind] = bin2hex(random_bytes(16)) . '.' . $ext;
            $path = maintenance_media_path($kind, $saved[$kind]);
            if (!$path || !($kind === 'photo' ? maintenance_photo_write($tmp, $mime, $path) : @move_uploaded_file($tmp, $path))
                || !filesize($path) || !@chmod($path, 0600)) {
                throw new InvalidArgumentException('Could not save the attachment. Try again or submit without it.');
            }
        }
        return $saved;
    } catch (Throwable $error) {
        maintenance_media_remove($saved);
        throw $error;
    }
}
