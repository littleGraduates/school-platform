<?php
declare(strict_types=1);

const POSTIZ_MAX_PHOTOS = 4;
const POSTIZ_PHOTO_BYTES = 10 * 1024 * 1024;
const POSTIZ_VIDEO_BYTES = 40 * 1024 * 1024;
const POSTIZ_STORY_SECONDS = 60;
const POSTIZ_META = ['facebook', 'instagram', 'instagram-standalone'];

function postiz_ini_limit(string $key): int
{
    $value = trim((string)ini_get($key));
    if ((float)$value <= 0) return PHP_INT_MAX;
    $unit = match (strtolower(substr($value, -1))) {
        'g' => 1073741824, 'm' => 1048576, 'k' => 1024, default => 1,
    };
    return (int)((float)$value * $unit);
}

function postiz_file_limit(int $cap): int
{
    // Leave room for the multipart envelope and caption.
    return min($cap, postiz_ini_limit('upload_max_filesize'), postiz_ini_limit('post_max_size') - 65536);
}

/** Walk MP4 boxes without reading the video into PHP memory. Only descend into known containers. */
function postiz_boxes($file, int $start, int $end, int &$budget): Generator
{
    for ($pos = $start; $pos + 8 <= $end; $pos += $size) {
        if (--$budget < 0 || fseek($file, $pos) !== 0) return;
        $header = fread($file, 8);
        if (strlen($header) !== 8) return;
        ['size' => $size, 'type' => $type] = unpack('Nsize/a4type', $header);
        $offset = 8;
        if ($size === 1) {
            $large = fread($file, 8);
            if (strlen($large) !== 8) return;
            $size = unpack('J', $large)[1];
            $offset = 16;
        } elseif ($size === 0) {
            $size = $end - $pos;
        }
        if ($size < $offset || $size > $end - $pos) return;
        yield [$type, $pos + $offset, $pos + $size];
    }
}

/** An MP4 MIME type alone can also describe audio-only files. */
function postiz_video_seconds(string $path): float
{
    $file = fopen($path, 'rb');
    if (!$file) throw new RuntimeException('Could not open the video.');
    $video = $data = false;
    $duration = 0;
    $budget = 2048;
    try {
        foreach (postiz_boxes($file, 0, filesize($path), $budget) as [$type, $start, $end]) {
            if ($type === 'mdat' && $end > $start) $data = true;
            if ($type !== 'moov') continue;
            foreach (postiz_boxes($file, $start, $end, $budget) as [$box, $a, $b]) {
                if ($box === 'mvhd' && $b - $a >= 20) {
                    $header = fread($file, min($b - $a, 32));
                    $version = ord($header[0]);
                    if ($version === 0 || ($version === 1 && strlen($header) >= 32)) {
                        $time = $version === 0 ? unpack('x12/Nscale/Nticks', $header) : unpack('x20/Nscale/Jticks', $header);
                        if ($time['scale']) $duration = $time['ticks'] / $time['scale'];
                    }
                }
                if ($box !== 'trak') continue;
                foreach (postiz_boxes($file, $a, $b, $budget) as [$track, $c, $d]) {
                    if ($track !== 'mdia') continue;
                    foreach (postiz_boxes($file, $c, $d, $budget) as [$child, $from, $to]) {
                        if ($child === 'hdlr' && $to - $from >= 12 && substr(fread($file, 12), 8) === 'vide') $video = true;
                    }
                }
            }
        }
    } finally {
        fclose($file);
    }
    if (!$data || !$video || $duration <= 0) throw new RuntimeException('Choose a playable MP4 video. Try exporting it as H.264.');
    return $duration;
}

/** Check every file before the first external upload. */
function postiz_validate_uploads(string $format, array $files, array $channels): array
{
    $uploads = [];
    $limit = $format === 'post' ? POSTIZ_MAX_PHOTOS : 1;
    $finfo = new finfo(FILEINFO_MIME_TYPE);
    foreach ((array)($files['error'] ?? []) as $i => $error) {
        if ($error === UPLOAD_ERR_NO_FILE) continue;
        if ($error !== UPLOAD_ERR_OK) throw new RuntimeException('Upload failed. Try a smaller file and check your connection.');
        if (count($uploads) >= $limit) throw new RuntimeException($limit === 1 ? 'Choose just one file.' : 'Add up to four photos per post.');
        $tmp = $files['tmp_name'][$i] ?? '';
        if (!is_string($tmp) || !is_uploaded_file($tmp)) throw new RuntimeException('Choose your file again.');
        $mime = $finfo->file($tmp);
        if ($mime === 'video/mp4' && $format !== 'post') {
            if (filesize($tmp) > postiz_file_limit(POSTIZ_VIDEO_BYTES)) throw new RuntimeException('Video too large. Choose a smaller MP4.');
            $seconds = postiz_video_seconds($tmp);
            if ($format === 'story' && $seconds > POSTIZ_STORY_SECONDS) throw new RuntimeException('Trim the Story to 60 seconds or less.');
            if ($format === 'reel' && $seconds < 3) throw new RuntimeException('Choose a Reel at least 3 seconds long.');
            $ext = 'mp4';
        } else {
            if ($format === 'reel') throw new RuntimeException('Choose one MP4 video for your Reel.');
            $ext = ['image/jpeg' => 'jpg', 'image/png' => 'png', 'image/webp' => 'webp'][$mime] ?? null;
            if (!$ext || !@getimagesize($tmp)) throw new RuntimeException($format === 'story' ? 'Choose a JPG, PNG, WebP or MP4 for your Story.' : 'Photos must be JPG, PNG or WebP.');
            if (filesize($tmp) > postiz_file_limit(POSTIZ_PHOTO_BYTES)) throw new RuntimeException('Choose a smaller photo.');
        }
        $uploads[] = [$tmp, $ext, $mime];
    }
    if (!$uploads) {
        if ($format === 'reel') throw new RuntimeException('Choose one MP4 video for your Reel.');
        if ($format === 'story') throw new RuntimeException('Choose a photo or MP4 video for your Story.');
        if (array_filter($channels, static fn($c) => str_starts_with($c['identifier'], 'instagram'))) {
            throw new RuntimeException('Instagram needs at least one photo.');
        }
    }
    return $uploads;
}
