<?php
// backend/lib/screens.php
// Screens are physical displays. Each item belongs to exactly one; the slug is
// the URL segment the kiosk browser is pointed at, /tv/<slug>.

// Slugs the player's own routing uses, so a screen can never shadow them.
const RESERVED_SLUGS = ['kiosk', 'assets', 'api', 'admin', 'uploads', 'tv'];

/**
 * Is this usable as a URL segment?
 */
function isValidSlug($slug) {
    return (bool)preg_match('/^[a-z0-9][a-z0-9-]{0,63}$/', (string)$slug)
        && !in_array($slug, RESERVED_SLUGS, true);
}

/**
 * Turn a display name into a candidate slug: "2. patro" -> "2-patro".
 * Diacritics are folded so the URL stays ASCII.
 */
function slugify($text) {
    $text = (string)$text;

    if (function_exists('transliterator_transliterate')) {
        $folded = transliterator_transliterate('Any-Latin; Latin-ASCII; Lower()', $text);
        if ($folded !== false) {
            $text = $folded;
        }
    } else {
        // Without intl, handle the accented characters this project actually
        // sees rather than dropping them silently.
        $text = strtr(mb_strtolower($text), [
            'á'=>'a','č'=>'c','ď'=>'d','é'=>'e','ě'=>'e','í'=>'i','ň'=>'n','ó'=>'o',
            'ř'=>'r','š'=>'s','ť'=>'t','ú'=>'u','ů'=>'u','ý'=>'y','ž'=>'z',
            'ä'=>'a','ö'=>'o','ü'=>'u','ß'=>'ss','ł'=>'l',
        ]);
    }

    $text = mb_strtolower($text);
    $text = preg_replace('/[^a-z0-9]+/', '-', $text);
    $text = trim((string)$text, '-');

    return substr($text, 0, 64);
}

// How long after its last playlist fetch a screen stops counting as running,
// and then as merely stale. The player refreshes once per loop and at least
// once a minute, so ten minutes of silence already means something is wrong.
const SCREEN_FRESH_SECONDS = 600;
const SCREEN_STALE_SECONDS = 3600;

/**
 * Record that a screen's player just asked for its playlist.
 *
 * Throttled: the player fetches on every loop, and a write per loop per screen
 * would add up for no gain. One statement, no read first - the WHERE decides.
 */
function touchScreen(PDO $pdo, $screenId, $ip = null) {
    $stmt = $pdo->prepare(
        "UPDATE screens
         SET last_seen_at = :now, last_seen_ip = :ip
         WHERE id = :id
           AND (last_seen_at IS NULL OR last_seen_at < :threshold)"
    );

    $stmt->execute([
        ':now'       => date('Y-m-d H:i:s'),
        ':ip'        => $ip,
        ':id'        => $screenId,
        ':threshold' => date('Y-m-d H:i:s', time() - 60),
    ]);
}

/**
 * Turn a last-seen timestamp into an indicator state.
 *
 * 'never'   - created but no player has ever connected
 * 'running' - seen within SCREEN_FRESH_SECONDS
 * 'stale'   - seen within SCREEN_STALE_SECONDS
 * 'dark'    - longer ago than that
 */
function screenStatus($lastSeenAt) {
    if (empty($lastSeenAt)) {
        return 'never';
    }

    $age = time() - strtotime($lastSeenAt);

    if ($age <= SCREEN_FRESH_SECONDS) return 'running';
    if ($age <= SCREEN_STALE_SECONDS) return 'stale';
    return 'dark';
}

/**
 * A translated "last seen" phrase, bucketed so no exact clock is implied.
 */
function screenLastSeenLabel($lastSeenAt) {
    if (empty($lastSeenAt)) {
        return t('screens.seen_never');
    }

    $age = max(0, time() - strtotime($lastSeenAt));

    if ($age < 60)    return t('screens.seen_now');
    if ($age < 3600)  return tn('screens.seen_min', (int)floor($age / 60));
    if ($age < 86400) return tn('screens.seen_hour', (int)floor($age / 3600));

    return tn('screens.seen_day', (int)floor($age / 86400));
}

/**
 * Every screen, ordered for display.
 *
 * @return array<int,array<string,mixed>>
 */
function allScreens(PDO $pdo) {
    $screens = $pdo->query(
        "SELECT s.*,
                (SELECT COUNT(*) FROM items i WHERE i.screen_id = s.id) AS item_count,
                (SELECT COUNT(*) FROM items i WHERE i.screen_id = s.id AND i.published = 1) AS published_count
         FROM screens s
         ORDER BY s.is_default DESC, s.name"
    )->fetchAll(PDO::FETCH_ASSOC);

    // Derived server-side: the admin's browser clock cannot be trusted to
    // agree with the one the timestamps were written against.
    foreach ($screens as &$screen) {
        $screen['status'] = screenStatus($screen['last_seen_at'] ?? null);
        $screen['last_seen_label'] = screenLastSeenLabel($screen['last_seen_at'] ?? null);
    }
    unset($screen);

    return $screens;
}

/**
 * The screen /tv/ resolves to, or null when none exists yet.
 */
function defaultScreen(PDO $pdo) {
    $row = $pdo->query(
        "SELECT * FROM screens WHERE is_default = 1 ORDER BY id LIMIT 1"
    )->fetch(PDO::FETCH_ASSOC);

    if ($row) {
        return $row;
    }

    // The flag was cleared somehow. Falling back to the first screen keeps the
    // player working rather than showing an error nobody can act on.
    return $pdo->query("SELECT * FROM screens ORDER BY id LIMIT 1")->fetch(PDO::FETCH_ASSOC) ?: null;
}

/**
 * Resolve a slug to a screen. An empty slug, or the legacy 'kiosk' path that
 * existing installations are still pointed at, means the default screen.
 */
function screenBySlug(PDO $pdo, $slug) {
    $slug = trim((string)$slug);

    if ($slug === '' || $slug === 'kiosk') {
        return defaultScreen($pdo);
    }

    $stmt = $pdo->prepare("SELECT * FROM screens WHERE slug = :slug");
    $stmt->execute([':slug' => $slug]);

    return $stmt->fetch(PDO::FETCH_ASSOC) ?: null;
}

/**
 * The screen the admin is currently working on.
 *
 * Remembered in the session so uploading, editing and going back to the list
 * all stay on the same screen without threading the id through every link.
 */
function currentAdminScreen(PDO $pdo, $requestedId = null) {
    if ($requestedId !== null && $requestedId !== '') {
        $stmt = $pdo->prepare("SELECT * FROM screens WHERE id = :id");
        $stmt->execute([':id' => (int)$requestedId]);
        $screen = $stmt->fetch(PDO::FETCH_ASSOC);
        if ($screen) {
            $_SESSION['admin_screen_id'] = (int)$screen['id'];
            return $screen;
        }
    }

    if (!empty($_SESSION['admin_screen_id'])) {
        $stmt = $pdo->prepare("SELECT * FROM screens WHERE id = :id");
        $stmt->execute([':id' => (int)$_SESSION['admin_screen_id']]);
        $screen = $stmt->fetch(PDO::FETCH_ASSOC);
        if ($screen) {
            return $screen;
        }
        // It was deleted while the session was open.
        unset($_SESSION['admin_screen_id']);
    }

    return defaultScreen($pdo);
}
