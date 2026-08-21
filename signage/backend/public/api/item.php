<?php
// backend/public/api/item.php
require_once __DIR__ . '/../../lib/app.php';
require_once __DIR__ . '/../../lib/logger.php';
require_once __DIR__ . '/../../lib/datetime.php';
require_once __DIR__ . '/../../lib/screens.php';
require_once __DIR__ . '/../../lib/uploads.php';

requireAuth();

global $pdo;

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    jsonResponse(['error' => t('err.method')], 405);
}

$input = json_decode(file_get_contents('php://input'), true) ?: [];
requireCsrf($input['_csrf'] ?? null);
$action = $_GET['action'] ?? 'update';

if ($action === 'delete') {
    $id = filter_var($input['id'] ?? null, FILTER_VALIDATE_INT);
    if (!$id) jsonResponse(['error' => t('err.item_id')], 400);

    // Get item details before deleting
    $stmt = $pdo->prepare("SELECT * FROM items WHERE id = :id");
    $stmt->execute([':id' => $id]);
    $item = $stmt->fetch();

    if (!$item) {
        jsonResponse(['error' => t('err.item_missing')], 404);
    }

    // Resolve inside the uploads directory so a tampered filename column can
    // never point unlink() at something else.
    $filePath = realpath(uploadsDir() . DIRECTORY_SEPARATOR . basename($item['filename']));
    $uploadsBase = realpath(uploadsDir());
    if ($filePath !== false && $uploadsBase !== false
        && strncmp($filePath, $uploadsBase . DIRECTORY_SEPARATOR, strlen($uploadsBase) + 1) === 0
        && is_file($filePath)) {
        unlink($filePath);
    }

    $stmt = $pdo->prepare("DELETE FROM items WHERE id = :id");
    $stmt->execute([':id' => $id]);

    logActivity('delete', 'item', $id, [
        'title'    => $item['title'],
        'filename' => $item['filename'],
        'type'     => $item['type'],
    ]);

    jsonResponse(['success' => true]);
}

if ($action !== 'update') {
    jsonResponse(['error' => t('err.action')], 400);
}

$id = filter_var($input['id'] ?? null, FILTER_VALIDATE_INT);
if (!$id) jsonResponse(['error' => t('err.item_id')], 400);

$updates = [];
$params  = [':id' => $id];
$errors  = [];

/**
 * Validate and normalise one incoming field. Anything not listed here is
 * ignored, so the request body can never reach a column we did not intend.
 */
$assign = static function ($field, $value) use (&$updates, &$params) {
    $updates[] = "$field = :$field";
    $params[":$field"] = $value;
};

if (array_key_exists('title', $input)) {
    $title = trim((string)$input['title']);
    if ($title === '') {
        $errors[] = t('err.title_empty');
    } elseif (mb_strlen($title) > 255) {
        $errors[] = t('err.title_long');
    } else {
        $assign('title', $title);
    }
}

if (array_key_exists('duration_seconds', $input)) {
    $raw = $input['duration_seconds'];
    if ($raw === '' || $raw === null) {
        $assign('duration_seconds', null);
    } else {
        $duration = filter_var($raw, FILTER_VALIDATE_INT);
        if ($duration === false || $duration < 1 || $duration > 3600) {
            $errors[] = t('err.duration_range');
        } else {
            $assign('duration_seconds', $duration);
        }
    }
}

if (array_key_exists('transition', $input)) {
    $allowed = ['fade', 'slide', 'none'];
    if (!in_array($input['transition'], $allowed, true)) {
        $errors[] = t('err.transition', implode(', ', $allowed));
    } else {
        $assign('transition', $input['transition']);
    }
}

foreach (['start_at', 'end_at'] as $dateField) {
    if (array_key_exists($dateField, $input)) {
        // Accepts both the datetime-local "T" form and MySQL's space form.
        $assign($dateField, fromDatetimeLocal($input[$dateField]));
    }
}

foreach (['unlimited', 'published'] as $boolField) {
    if (array_key_exists($boolField, $input)) {
        $assign($boolField, !empty($input[$boolField]) && $input[$boolField] !== '0' ? 1 : 0);
    }
}

// Moving an item to another screen. The new position is appended to that
// screen's loop, because the old number means nothing there - it could collide
// with an existing item or leave a gap at the front.
if (array_key_exists('screen_id', $input)) {
    $newScreenId = filter_var($input['screen_id'], FILTER_VALIDATE_INT);
    $screenStmt = $pdo->prepare("SELECT id FROM screens WHERE id = :id");
    $screenStmt->execute([':id' => $newScreenId]);

    if (!$newScreenId || !$screenStmt->fetch()) {
        $errors[] = t('err.screen_missing');
    } elseif ((int)$newScreenId !== (int)$item['screen_id']) {
        $assign('screen_id', $newScreenId);

        $nextStmt = $pdo->prepare(
            "SELECT COALESCE(MAX(ordering), 0) + 1 FROM items WHERE screen_id = :id"
        );
        $nextStmt->execute([':id' => $newScreenId]);
        $assign('ordering', (int)$nextStmt->fetchColumn());
    }
}

if (array_key_exists('ordering', $input) && !array_key_exists(':screen_id', $params)) {
    $ordering = filter_var($input['ordering'], FILTER_VALIDATE_INT);
    if ($ordering === false || $ordering < 0 || $ordering > 9999) {
        $errors[] = t('err.ordering_range');
    } else {
        $assign('ordering', $ordering);
    }
}

if ($errors) {
    jsonResponse(['error' => implode('. ', $errors)], 400);
}

// A schedule that ends before it starts would silently never play.
$start = $params[':start_at'] ?? null;
$end   = $params[':end_at'] ?? null;
if ($start !== null && $end !== null && strtotime($end) < strtotime($start)) {
    jsonResponse(['error' => t('err.date_order')], 400);
}

if (empty($updates)) {
    jsonResponse(['success' => true, 'message' => t('err.no_changes')]);
}

$sql = "UPDATE items SET " . implode(', ', $updates) . " WHERE id = :id";
$stmt = $pdo->prepare($sql);
$stmt->execute($params);

$changes = $params;
unset($changes[':id']);

logActivity('edit', 'item', $id, [
    'updated_fields' => array_keys($changes),
    'changes'        => $changes,
]);

jsonResponse(['success' => true]);
