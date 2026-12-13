<?php
declare(strict_types=1);
require_once __DIR__ . '/../includes/postiz_media.php';

// Synthetic MP4 box headers exercise the parser without a codec or a network.
function box(string $name, string $payload): string
{
    return pack('N', 8 + strlen($payload)) . $name . $payload;
}
function expect_duration(string $bytes, ?float $expected): void
{
    $tmp = tempnam(sys_get_temp_dir(), 'clip');
    try {
        file_put_contents($tmp, $bytes);
        try {
            $actual = postiz_video_seconds($tmp);
        } catch (RuntimeException $ex) {
            $actual = null;
        }
        if ($actual !== $expected) throw new LogicException('Unexpected MP4 duration');
    } finally {
        unlink($tmp);
    }
}

$media = box('mdat', 'data');
$video = box('trak', box('mdia', box('hdlr', str_repeat(chr(0), 8) . 'vide')));
$audio = str_replace('vide', 'soun', $video);
$header = box('mvhd', pack('x12NN', 1000, 60000));
$longHeader = box('mvhd', pack('Cx19NJ', 1, 1000, 61001));
expect_duration($media . box('moov', $header . $audio . $video), 60.0);
expect_duration(box('moov', $longHeader . $video) . $media, 61.001);
expect_duration($media . box('moov', $header . $audio), null);
expect_duration(box('moov', $header . $video), null);
expect_duration($media . box('moov', $video), null);
expect_duration($media . box('moov', $header . substr($video, 0, -1)), null);
expect_duration(pack('N', 4) . 'moov' . $media, null);
echo "PASS video track, durations, truncated and audio-only MP4 checks\n";
