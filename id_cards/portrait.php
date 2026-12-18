<?php
declare(strict_types=1);

require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/id_portraits.php';

function portrait_error(int $status, string $message): never
{
    http_response_code($status);
    header('Content-Type: application/json; charset=utf-8');
    echo json_encode(['ok' => false, 'error' => $message]);
    exit;
}

header('X-Content-Type-Options: nosniff');
try {
    $user = current_user();
    header('Cache-Control: private, no-store');
    if (!$user) portrait_error(401, 'Please sign in again.');
    if ($user['role'] !== 'admin') portrait_error(403, 'Administrator access required.');
    $method = $_SERVER['REQUEST_METHOD'];
    if (!in_array($method, ['GET', 'POST'], true)) {
        header('Allow: GET, POST');
        portrait_error(405, 'Unsupported method.');
    }
    $post = $method === 'POST';
    $data = $post ? $_POST : $_GET;
    if ($post && (!is_string($data['_csrf'] ?? null) || !hash_equals(csrf_token(), $data['_csrf']))) {
        portrait_error(403, 'Please reload the page and try again.');
    }
    // Release the session before parallel image reads and database queries.
    session_write_close();
    $kind = $data['kind'] ?? '';
    $id = filter_var($data['id'] ?? '', FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
    $source = $data['source'] ?? '';
    if (!in_array($kind, ['student', 'teacher'], true) || !$id
        || !is_string($source) || !preg_match('/^[0-9a-f]{64}$/D', $source)) {
        portrait_error(400, 'Invalid portrait request.');
    }
    $card = id_portrait_current(db(), $kind, $id);
    if (!$card || !hash_equals(id_portrait_source($card), $source)) {
        portrait_error(409, 'The photo or roster changed. Reload the page to use the current photo.');
    }

    if (!$post) {
        $path = id_portrait_path($card);
        $version = $data['v'] ?? '';
        if (!is_string($version) || !preg_match('/^[0-9a-f]{32}$/D', $version)
            || is_link(ID_PORTRAIT_DIR) || is_link($path) || !is_file($path)) {
            portrait_error(404, 'Portrait unavailable.');
        }
        $bytes = @file_get_contents($path);
        if (!$bytes || !hash_equals(substr($bytes, 1, 32), $version)) {
            portrait_error(404, 'Portrait unavailable.');
        }
        header('Content-Type: image/png');
        header('Content-Length: ' . (strlen($bytes) - ID_PORTRAIT_HEADER));
        echo substr($bytes, ID_PORTRAIT_HEADER);
        exit;
    }

    $action = $data['action'] ?? '';
    if ($action === 'restore') {
        id_portrait_restore($card);
    } elseif ($action === 'save') {
        $photo = $_FILES['photo'] ?? [];
        if (($photo['error'] ?? -1) !== UPLOAD_ERR_OK || $photo['size'] > ID_PORTRAIT_MAX_BYTES
            || !is_uploaded_file($photo['tmp_name'])) {
            portrait_error(400, 'Upload a PNG portrait up to 2 MB.');
        }
        id_portrait_save($card, (string)file_get_contents($photo['tmp_name']), ($data['polo'] ?? '0') === '1');
    } else {
        portrait_error(400, 'Unknown portrait action.');
    }
    header('Content-Type: application/json; charset=utf-8');
    echo json_encode(['ok' => true, 'url' => id_portrait_url($card)]);
} catch (InvalidArgumentException $e) {
    portrait_error(400, 'Upload a valid 480 × 600 PNG portrait.');
} catch (Throwable $e) {
    error_log('ID portrait failure: ' . $e->getMessage());
    portrait_error(500, 'The ID portrait could not be processed. Try again.');
}
