<?php
// backend/public/api/playlist.php
require_once __DIR__ . '/../../lib/app.php';
require_once __DIR__ . '/../../lib/screens.php';

if ($_SERVER['REQUEST_METHOD'] !== 'GET') {
    jsonResponse(['error' => t('err.method')], 405);
}

// The player must always see the current state. This response is never worth
// caching: the service worker keeps its own copy purely as an outage fallback.
header('Cache-Control: no-store, no-cache, must-revalidate, max-age=0');
header('Pragma: no-cache');

global $pdo;

// Which display is asking. Omitted means the default screen, which is what a
// kiosk installed before screens existed still requests.
$screen = screenBySlug($pdo, $_GET['screen'] ?? '');

if (!$screen) {
    // No screens configured at all. An empty playlist puts the player on its
    // "nothing scheduled" placeholder, which is more useful on a wall than an
    // error the screen cannot act on.
    jsonResponse([]);
}

// Record the visit before the enabled check: a switched-off screen whose kiosk
// is still running is a different situation from one nobody has plugged in,
// and the admin should be able to tell them apart.
require_once __DIR__ . '/../../lib/logger.php';
touchScreen($pdo, $screen['id'], getClientIP());

if (!$screen['enabled']) {
    jsonResponse([]);
}

$now = date('Y-m-d H:i:s');

// An item plays when it belongs to this screen, is published, and is either
// marked unlimited or inside its scheduling window.
//
// NOTE: a missing start_at means "no start restriction", not "never starts".
// Comparing NULL with <= yields NULL, so an item that was simply uploaded and
// published - the common case, since uploads have no dates - used to be
// excluded from the playlist with no indication why.
$sql = "SELECT * FROM items
        WHERE screen_id = :screen_id
        AND published = 1
        AND (
            unlimited = 1
            OR (
                (start_at IS NULL OR start_at <= :now)
                AND (end_at IS NULL OR end_at >= :now)
            )
        )
        ORDER BY ordering ASC, id ASC";

$stmt = $pdo->prepare($sql);
$stmt->execute([':screen_id' => $screen['id'], ':now' => $now]);
$items = $stmt->fetchAll();

// Add full URL path to filename
foreach ($items as &$item) {
    $item['url'] = '/uploads/' . $item['filename'];
}
unset($item);

jsonResponse($items);
