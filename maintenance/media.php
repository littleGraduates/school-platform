<?php
declare(strict_types=1);
require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/maintenance.php';
require_once __DIR__ . '/../includes/maintenance_media.php';

$user = require_login();
session_write_close();
header('Cache-Control: private, no-store');
header('X-Content-Type-Options: nosniff');
header('Cross-Origin-Resource-Policy: same-origin');
if (!in_array($_SERVER['REQUEST_METHOD'], ['GET', 'HEAD'], true)) {
    header('Allow: GET, HEAD');
    http_response_code(405);
    exit;
}
$id = filter_input(INPUT_GET, 'id', FILTER_VALIDATE_INT);
$kind = $_GET['kind'] ?? '';
if (!$id || $id < 1 || !is_string($kind) || !isset(MAINTENANCE_MEDIA_TYPES[$kind])) {
    http_response_code(400);
    exit;
}
$query = db()->prepare('SELECT id, reporter_id, assignee_id, photo, voice FROM maintenance_reports WHERE id = ?');
$query->execute([$id]);
$report = $query->fetch();
if (!$report || !maintenance_can_view($report, $user) || !($path = maintenance_media_path($kind, $report[$kind]))
    || !is_file($path) || !($stream = @fopen($path, 'rb'))) {
    http_response_code(404);
    exit;
}

$size = fstat($stream)['size'];
$start = 0;
$end = $size - 1;
header('Accept-Ranges: bytes');
// Safari uses an initial 0-1 byte probe. Support single open-ended and suffix ranges too.
if (isset($_SERVER['HTTP_RANGE']) && $_SERVER['REQUEST_METHOD'] === 'GET') {
    $range = trim($_SERVER['HTTP_RANGE']);
    if (preg_match('/^bytes=(\d+)-(\d*)$/D', $range, $parts)) {
        $start = (int)$parts[1];
        if ($parts[2] !== '') $end = min($end, (int)$parts[2]);
    } elseif (preg_match('/^bytes=-(\d+)$/D', $range, $parts)) {
        $start = max(0, $size - (int)$parts[1]);
    } else {
        $start = $size;
    }
    if ($start > $end) {
        http_response_code(416);
        header("Content-Range: bytes */$size");
        exit;
    }
    http_response_code(206);
    header("Content-Range: bytes $start-$end/$size");
}
$ext = pathinfo($path, PATHINFO_EXTENSION);
header('Content-Type: ' . MAINTENANCE_MEDIA_TYPES[$kind][$ext]);
header('Content-Disposition: inline; filename="report-' . $id . '.' . $ext . '"');
header('Content-Length: ' . ($end - $start + 1));
if ($_SERVER['REQUEST_METHOD'] !== 'HEAD') {
    stream_copy_to_stream($stream, fopen('php://output', 'wb'), $end - $start + 1, $start);
}
fclose($stream);
