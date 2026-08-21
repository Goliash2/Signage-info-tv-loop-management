<?php
// backend/public/api/screens.php
// Management of the physical displays. A screen's slug is the URL segment its
// kiosk browser is pointed at, so renaming one means reconfiguring that kiosk.
require_once __DIR__ . '/../../lib/app.php';
require_once __DIR__ . '/../../lib/logger.php';
require_once __DIR__ . '/../../lib/screens.php';

requireAuth();

global $pdo;

if ($_SERVER['REQUEST_METHOD'] === 'GET') {
    jsonResponse(['screens' => allScreens($pdo)]);
}

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    jsonResponse(['error' => t('err.method')], 405);
}

$input = json_decode(file_get_contents('php://input'), true) ?: [];
requireCsrf($input['_csrf'] ?? null);

$action = $_GET['action'] ?? '';

/**
 * Shared validation for create and update.
 */
function validateScreen(PDO $pdo, array $input, $existingId = null) {
    $name = trim((string)($input['name'] ?? ''));
    if ($name === '' || mb_strlen($name) > 255) {
        jsonResponse(['error' => t('err.screen_name')], 400);
    }

    // An empty slug is derived from the name, so nobody has to think about
    // URL-safe characters unless they want to.
    $slug = trim((string)($input['slug'] ?? ''));
    if ($slug === '') {
        $slug = slugify($name);
    }

    if (!isValidSlug($slug)) {
        jsonResponse(['error' => t('err.screen_slug')], 400);
    }

    $stmt = $pdo->prepare("SELECT id FROM screens WHERE slug = :slug" .
        ($existingId ? " AND id <> :id" : ""));
    $params = [':slug' => $slug];
    if ($existingId) {
        $params[':id'] = $existingId;
    }
    $stmt->execute($params);
    if ($stmt->fetch()) {
        jsonResponse(['error' => t('err.screen_slug_taken')], 409);
    }

    return [
        'name'     => $name,
        'slug'     => $slug,
        'location' => trim((string)($input['location'] ?? '')) ?: null,
        'enabled'  => !empty($input['enabled']) ? 1 : 0,
    ];
}

if ($action === 'create') {
    $data = validateScreen($pdo, $input);

    // The very first screen has to be the default one, or /tv/ resolves to
    // nothing.
    $isFirst = (int)$pdo->query("SELECT COUNT(*) FROM screens")->fetchColumn() === 0;

    $stmt = $pdo->prepare(
        "INSERT INTO screens (slug, name, location, enabled, is_default)
         VALUES (:slug, :name, :location, :enabled, :is_default)"
    );
    $stmt->execute([
        ':slug'       => $data['slug'],
        ':name'       => $data['name'],
        ':location'   => $data['location'],
        ':enabled'    => $data['enabled'],
        ':is_default' => $isFirst ? 1 : 0,
    ]);
    $id = (int)$pdo->lastInsertId();

    logActivity('screen_create', 'screen', $id, ['name' => $data['name'], 'slug' => $data['slug']]);

    jsonResponse(['success' => true, 'id' => $id, 'slug' => $data['slug']]);
}

if ($action === 'update') {
    $id = filter_var($input['id'] ?? null, FILTER_VALIDATE_INT);
    if (!$id) jsonResponse(['error' => t('err.screen_id')], 400);

    $stmt = $pdo->prepare("SELECT * FROM screens WHERE id = :id");
    $stmt->execute([':id' => $id]);
    $screen = $stmt->fetch(PDO::FETCH_ASSOC);
    if (!$screen) jsonResponse(['error' => t('err.screen_missing')], 404);

    $data = validateScreen($pdo, $input, $id);

    $stmt = $pdo->prepare(
        "UPDATE screens SET slug = :slug, name = :name, location = :location, enabled = :enabled
         WHERE id = :id"
    );
    $stmt->execute([
        ':slug'     => $data['slug'],
        ':name'     => $data['name'],
        ':location' => $data['location'],
        ':enabled'  => $data['enabled'],
        ':id'       => $id,
    ]);

    logActivity('screen_edit', 'screen', $id, [
        'name' => $data['name'],
        'slug' => $data['slug'],
        // Worth recording: the kiosk pointed at the old slug stops working.
        'slug_changed' => $screen['slug'] !== $data['slug'] ? $screen['slug'] . ' -> ' . $data['slug'] : null,
    ]);

    jsonResponse([
        'success'     => true,
        'slug'        => $data['slug'],
        'slug_changed' => $screen['slug'] !== $data['slug'],
        'old_slug'    => $screen['slug'],
    ]);
}

if ($action === 'set-default') {
    $id = filter_var($input['id'] ?? null, FILTER_VALIDATE_INT);
    if (!$id) jsonResponse(['error' => t('err.screen_id')], 400);

    $stmt = $pdo->prepare("SELECT * FROM screens WHERE id = :id");
    $stmt->execute([':id' => $id]);
    $screen = $stmt->fetch(PDO::FETCH_ASSOC);
    if (!$screen) jsonResponse(['error' => t('err.screen_missing')], 404);

    $pdo->beginTransaction();
    $pdo->exec("UPDATE screens SET is_default = 0");
    $stmt = $pdo->prepare("UPDATE screens SET is_default = 1 WHERE id = :id");
    $stmt->execute([':id' => $id]);
    $pdo->commit();

    logActivity('screen_set_default', 'screen', $id, ['name' => $screen['name']]);

    jsonResponse(['success' => true]);
}

if ($action === 'delete') {
    $id = filter_var($input['id'] ?? null, FILTER_VALIDATE_INT);
    if (!$id) jsonResponse(['error' => t('err.screen_id')], 400);

    $stmt = $pdo->prepare("SELECT * FROM screens WHERE id = :id");
    $stmt->execute([':id' => $id]);
    $screen = $stmt->fetch(PDO::FETCH_ASSOC);
    if (!$screen) jsonResponse(['error' => t('err.screen_missing')], 404);

    // Never leave the installation without somewhere for /tv/ to resolve to.
    $remaining = (int)$pdo->query("SELECT COUNT(*) FROM screens")->fetchColumn();
    if ($remaining <= 1) {
        jsonResponse(['error' => t('err.screen_delete_last')], 400);
    }
    if ($screen['is_default']) {
        jsonResponse(['error' => t('err.screen_delete_default')], 400);
    }

    // Deleting a screen deletes its content. The files go too, otherwise they
    // sit in uploads/ forever with nothing referencing them.
    require_once __DIR__ . '/../../lib/uploads.php';
    $uploadDir = uploadsDir();

    $items = $pdo->prepare("SELECT filename FROM items WHERE screen_id = :id");
    $items->execute([':id' => $id]);
    $files = $items->fetchAll(PDO::FETCH_COLUMN);

    $stmt = $pdo->prepare("DELETE FROM screens WHERE id = :id");
    $stmt->execute([':id' => $id]);

    $removed = 0;
    foreach ($files as $filename) {
        // basename(): the stored name is generated, but never build a path
        // from a database value without stripping directory parts.
        $path = $uploadDir . '/' . basename((string)$filename);
        if (is_file($path) && @unlink($path)) {
            $removed++;
        }
    }

    logActivity('screen_delete', 'screen', $id, [
        'name'          => $screen['name'],
        'slug'          => $screen['slug'],
        'items_deleted' => count($files),
        'files_removed' => $removed,
    ]);

    jsonResponse(['success' => true, 'items_deleted' => count($files)]);
}

jsonResponse(['error' => t('err.action')], 400);
