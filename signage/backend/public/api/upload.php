<?php
// backend/public/api/upload.php
require_once __DIR__ . '/../../lib/app.php';
require_once __DIR__ . '/../../lib/logger.php';
require_once __DIR__ . '/../../lib/screens.php';
require_once __DIR__ . '/../../lib/uploads.php';

requireAuth();
requireCsrf();

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    jsonResponse(['error' => t('err.method')], 405);
}

$appConfig = getAppConfig();
$maxBytes  = $appConfig['max_upload_bytes'];

// An empty $_POST together with an empty $_FILES means the request body blew
// past post_max_size and PHP discarded it before we ever got here.
if (empty($_FILES) && empty($_POST) && ($_SERVER['CONTENT_LENGTH'] ?? 0) > 0) {
    jsonResponse([
        'error' => t('err.file_over_php_limit',
            ini_get('post_max_size') . ' / ' . ini_get('upload_max_filesize'))
    ], 413);
}

if (!isset($_FILES['file'])) {
    jsonResponse(['error' => t('err.no_file')], 400);
}

$file = $_FILES['file'];

if (($file['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK) {
    jsonResponse(['error' => uploadErrorMessage($file['error'])], 400);
}

// Guard against a spoofed tmp_name pointing at an arbitrary server file.
if (!is_uploaded_file($file['tmp_name'])) {
    jsonResponse(['error' => t('err.upload_invalid')], 400);
}

if ($file['size'] <= 0) {
    jsonResponse(['error' => t('err.file_empty')], 400);
}

if ($file['size'] > $maxBytes) {
    jsonResponse([
        'error' => t('err.file_too_large', round($maxBytes / 1048576))
    ], 413);
}

// Determine the real type from the file contents. The browser-supplied
// $_FILES['type'] is attacker-controlled and is deliberately ignored.
$detected = detectMediaType($file['tmp_name']);

if ($detected === null) {
    jsonResponse([
        'error' => t('err.file_type')
    ], 400);
}

[$mimeType, $extension, $kind] = [$detected['mime'], $detected['extension'], $detected['kind']];

$uploadDir = uploadsDir();
if (!ensureUploadsDir($uploadDir)) {
    error_log('Upload directory is not writable: ' . $uploadDir);
    jsonResponse(['error' => t('err.uploads_readonly')], 500);
}

// The stored name is fully server-generated: random basename plus an extension
// taken from our own whitelist, never from the client.
$filename   = bin2hex(random_bytes(16)) . '.' . $extension;
$targetPath = $uploadDir . DIRECTORY_SEPARATOR . $filename;

if (!move_uploaded_file($file['tmp_name'], $targetPath)) {
    jsonResponse(['error' => t('err.store_failed')], 500);
}

@chmod($targetPath, 0644);

global $pdo;

$title = pathinfo((string)$file['name'], PATHINFO_FILENAME);
$title = trim(mb_substr($title, 0, 255));
if ($title === '') {
    $title = 'Untitled';
}

// Which screen this upload belongs to. The admin sends the id it is currently
// working on; without one, fall back to the default screen.
$targetScreen = currentAdminScreen($pdo, $_POST['screen_id'] ?? null);
if (!$targetScreen) {
    jsonResponse(['error' => t('err.screen_missing')], 400);
}

try {
    // Land the new item at the end of the target screen's loop rather than at
    // position 0. Done as one INSERT ... SELECT so a second upload arriving at
    // the same moment cannot read the same maximum; if two ever do collide,
    // the playlist's "ORDER BY ordering, id" still gives them a stable order.
    $stmt = $pdo->prepare(
        "INSERT INTO items (screen_id, title, type, filename, duration_seconds, ordering, created_at)
         SELECT :screen_id, :title, :type, :filename, :duration_seconds,
                COALESCE(MAX(ordering), 0) + 1, :created_at
         FROM items WHERE screen_id = :screen_id_max"
    );
    $stmt->execute([
        ':screen_id'        => $targetScreen['id'],
        ':screen_id_max'    => $targetScreen['id'],
        ':title'            => $title,
        ':type'             => $kind,
        ':filename'         => $filename,
        ':duration_seconds' => $kind === 'image' ? 10 : null,
        ':created_at'       => date('Y-m-d H:i:s'),
    ]);
} catch (PDOException $e) {
    // Do not leave an orphan file behind if the row could not be written.
    @unlink($targetPath);
    error_log('Upload insert failed: ' . $e->getMessage());
    jsonResponse(['error' => t('err.item_save_failed')], 500);
}

$itemId = $pdo->lastInsertId();

logActivity('upload', 'item', $itemId, [
    'filename'      => $filename,
    'original_name' => $file['name'],
    'detected_mime' => $mimeType,
    'type'          => $kind,
    'size'          => $file['size'],
]);

jsonResponse(['success' => true, 'id' => $itemId, 'filename' => $filename]);
