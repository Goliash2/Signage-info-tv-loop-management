<?php
// backend/lib/app.php

require_once __DIR__ . '/../conf/conf.php';
require_once __DIR__ . '/i18n.php';

$appConfig = getAppConfig();

// Pin the timezone before anything formats a date. Without this PHP uses UTC
// while MySQL uses the system zone, and every stored timestamp is off by the
// offset - visibly in the activity log, and invisibly in item scheduling.
if (!@date_default_timezone_set($appConfig['timezone'])) {
    error_log('Unknown timezone "' . $appConfig['timezone'] . '", falling back to UTC.');
    date_default_timezone_set('UTC');
}

// Error reporting: never leak stack traces / SQL to the browser in production.
error_reporting(E_ALL);
ini_set('log_errors', '1');
ini_set('display_errors', $appConfig['debug'] ? '1' : '0');
ini_set('display_startup_errors', $appConfig['debug'] ? '1' : '0');

// Detect HTTPS (directly or behind a terminating proxy).
function isHttps() {
    if (!empty($_SERVER['HTTPS']) && strtolower($_SERVER['HTTPS']) !== 'off') {
        return true;
    }
    if (($_SERVER['SERVER_PORT'] ?? null) == 443) {
        return true;
    }
    if (strtolower($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '') === 'https') {
        return true;
    }
    return false;
}

// Harden the session cookie before starting the session.
if (session_status() === PHP_SESSION_NONE) {
    session_set_cookie_params([
        'lifetime' => 0,
        'path'     => '/',
        'httponly' => true,
        'secure'   => isHttps(),
        'samesite' => 'Strict',
    ]);
    ini_set('session.use_strict_mode', '1');
    session_start();
}

// Idle session timeout (2 hours).
const SESSION_IDLE_TIMEOUT = 7200;
if (!empty($_SESSION['auth'])) {
    if (isset($_SESSION['last_activity']) && (time() - $_SESSION['last_activity']) > SESSION_IDLE_TIMEOUT) {
        $_SESSION = [];
        session_destroy();
    } else {
        $_SESSION['last_activity'] = time();
    }
}

// Security headers.
header('X-Content-Type-Options: nosniff');
header('X-Frame-Options: SAMEORIGIN');
header('Referrer-Policy: same-origin');

// CORS: same-origin by default. Only origins explicitly allow-listed in the
// config get a header, and never with a wildcard alongside credentials.
$origin = $_SERVER['HTTP_ORIGIN'] ?? '';
if ($origin !== '' && in_array($origin, $appConfig['cors_origins'], true)) {
    header("Access-Control-Allow-Origin: $origin");
    header('Vary: Origin');
    header('Access-Control-Allow-Credentials: true');
    header('Access-Control-Allow-Methods: GET, POST, OPTIONS');
    header('Access-Control-Allow-Headers: Content-Type, X-CSRF-Token');
}

if ($_SERVER['REQUEST_METHOD'] === 'OPTIONS') {
    http_response_code(204);
    exit(0);
}

// Turn any uncaught error into a logged, diagnosable response instead of a
// blank 500. An API client should always get JSON back, and the server log
// should always carry the real reason.
set_exception_handler(static function (Throwable $e) {
    error_log('Unhandled exception: ' . $e->getMessage() . ' in ' . $e->getFile() . ':' . $e->getLine());

    if (headers_sent()) {
        return;
    }

    http_response_code(500);

    $debug = getAppConfig()['debug'];
    $hint = null;

    // The single most common cause on an upgraded installation.
    if ($e instanceof PDOException && stripos($e->getMessage(), 'unknown column') !== false) {
        $hint = t('err.schema_outdated');
    }

    if (isApiRequest()) {
        header('Content-Type: application/json');
        echo json_encode(array_filter([
            'error' => t('err.server'),
            'hint'  => $hint,
            'debug' => $debug ? $e->getMessage() : null,
        ]));
        return;
    }

    header('Content-Type: text/plain; charset=utf-8');
    echo "Chyba serveru.\n";
    if ($hint) {
        echo $hint . "\n";
    }
    if ($debug) {
        echo "\n" . $e . "\n";
    }
});

// Database Connection
require_once __DIR__ . '/DatabaseConnector.php';

try {
    $dbConnector = new DatabaseConnector();
    $pdo = $dbConnector->getDbLink();
    $pdo->setAttribute(PDO::ATTR_DEFAULT_FETCH_MODE, PDO::FETCH_ASSOC);
} catch (Throwable $e) {
    error_log('Database connection failed: ' . $e->getMessage());
    http_response_code(500);
    header('Content-Type: application/json');
    echo json_encode(['error' => t('err.db_unavailable')]);
    exit;
}

// Helper Functions

function jsonResponse($data, $status = 200) {
    http_response_code($status);
    header('Content-Type: application/json');
    echo json_encode($data);
    exit;
}

/**
 * The configured brand logo, but only if the file is actually there.
 *
 * A theme can be enabled on a checkout that has no brand images (they are not
 * redistributed with the source). Emitting an <img> for a missing file would
 * leave a gap in the header, so resolve it here instead.
 *
 * @return string|null URL path, or null when there is nothing to show.
 */
function brandLogoUrl() {
    $configured = (string)getAppConfig()['brand_logo'];
    if ($configured === '') {
        return null;
    }

    // Only paths inside the document root are resolvable; anything else
    // (a full URL, say) is passed through untouched.
    if (!str_starts_with($configured, '/')) {
        return $configured;
    }

    $path = __DIR__ . '/../public' . $configured;
    return is_file($path) ? $configured : null;
}

function isApiRequest() {
    return strpos(parse_url($_SERVER['REQUEST_URI'] ?? '', PHP_URL_PATH) ?? '', '/api/') !== false;
}

/**
 * Return the CSRF token for this session, creating it on first use.
 */
function csrfToken() {
    if (empty($_SESSION['csrf_token'])) {
        $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
    }
    return $_SESSION['csrf_token'];
}

/**
 * Reject any state-changing request that does not carry the session's CSRF
 * token in the X-CSRF-Token header (or a _csrf field in the JSON body).
 */
function requireCsrf($bodyToken = null) {
    if (in_array($_SERVER['REQUEST_METHOD'], ['GET', 'HEAD', 'OPTIONS'], true)) {
        return;
    }

    $sent = $_SERVER['HTTP_X_CSRF_TOKEN'] ?? $bodyToken ?? '';
    $expected = $_SESSION['csrf_token'] ?? '';

    if ($expected === '' || !is_string($sent) || !hash_equals($expected, $sent)) {
        jsonResponse(['error' => t('err.csrf')], 403);
    }
}

function requireAuth() {
    if (empty($_SESSION['auth']) || $_SESSION['auth'] !== true) {
        if (isApiRequest()) {
            jsonResponse(['error' => t('err.unauthorized')], 401);
        }
        header('Location: /admin/login.php');
        exit;
    }

    // A user flagged for a forced password change may only reach the
    // change-password screen and its API endpoint.
    if (!empty($_SESSION['must_change_password'])) {
        $path = parse_url($_SERVER['REQUEST_URI'] ?? '', PHP_URL_PATH) ?? '';
        // Match with or without the .php suffix so both the direct URL and the
        // router-style URL are accepted.
        $normalized = preg_replace('/\.php$/', '', $path);
        $allowed = ['/admin/change-password', '/api/change-password', '/api/logout'];
        if (!in_array($normalized, $allowed, true)) {
            if (isApiRequest()) {
                jsonResponse(['error' => t('err.pw_required'), 'must_change_password' => true], 403);
            }
            header('Location: /admin/change-password.php');
            exit;
        }
    }
}
