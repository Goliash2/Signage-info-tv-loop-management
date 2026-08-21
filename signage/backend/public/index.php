<?php
// backend/public/index.php

require_once __DIR__ . '/../lib/app.php';

// Simple Router.
// NOTE: with the document root pointed at backend/public the web server
// resolves /api/*.php and /admin/*.php directly and this router never sees
// them. Every endpoint therefore enforces its own auth; this file must never
// be the only gate.
$uri = parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH);
$method = $_SERVER['REQUEST_METHOD'];

/**
 * Resolve a request path to a real file inside $baseDir, or null when the
 * path escapes it (traversal) or does not exist.
 */
function resolveWithin($baseDir, $relativePath) {
    $base = realpath($baseDir);
    if ($base === false) {
        return null;
    }

    $decoded = rawurldecode($relativePath);
    if (strpos($decoded, chr(0)) !== false) {
        return null;
    }

    // Normalise Windows separators, then reject any traversal segment.
    $normalized = str_replace(chr(92), '/', $decoded);
    foreach (explode('/', $normalized) as $segment) {
        if ($segment === '..') {
            return null;
        }
    }

    $candidate = realpath($base . DIRECTORY_SEPARATOR . ltrim($normalized, '/'));
    if ($candidate === false || !is_file($candidate)) {
        return null;
    }

    // The resolved file must still live under the base directory.
    if (strncmp($candidate, $base . DIRECTORY_SEPARATOR, strlen($base) + 1) !== 0) {
        return null;
    }

    return $candidate;
}

// Route dispatching
if (strpos($uri, '/api/') === 0) {
    // API Routes
    $endpoint = explode('/', substr($uri, strlen('/api/')))[0];

    // Only [a-z0-9-] endpoint names, no dots, so no traversal is possible.
    if (!preg_match('/^[a-z0-9-]+$/i', $endpoint)) {
        jsonResponse(['error' => 'API Endpoint not found'], 404);
    }

    $apiFile = __DIR__ . '/api/' . $endpoint . '.php';

    if (is_file($apiFile)) {
        require_once $apiFile;
    } else {
        jsonResponse(['error' => 'API Endpoint not found'], 404);
    }
} elseif (strpos($uri, '/admin') === 0) {
    // Admin Routes
    $page = substr($uri, strlen('/admin'));
    if ($page === '' || $page === '/') {
        // The dashboard enforces auth itself and bounces guests to the login
        // page, so this is a safe default entry point.
        header('Location: /admin/dashboard.php');
        exit;
    }

    if (!preg_match('#^/[a-z0-9._-]+$#i', $page)) {
        http_response_code(404);
        echo "Admin page not found";
        exit;
    }

    if (!str_ends_with($page, '.php')) {
        $page .= '.php';
    }

    $adminFile = resolveWithin(__DIR__ . '/admin', $page);

    if ($adminFile !== null) {
        // Auth is enforced inside each admin page. Pages that must stay
        // reachable while signed out are listed here.
        $publicPages = ['login.php'];
        if (!in_array(basename($adminFile), $publicPages, true)) {
            requireAuth();
        }
        require_once $adminFile;
    } else {
        http_response_code(404);
        echo "Admin page not found";
    }
} elseif (strpos($uri, '/uploads/') === 0) {
    // Serve uploads. Restricted to real files inside the uploads directory.
    $file = resolveWithin(__DIR__ . '/uploads', substr($uri, strlen('/uploads')));

    if ($file !== null) {
        $mime = mime_content_type($file);
        // Never let a stored file be served as something executable.
        $allowedMime = ['image/jpeg', 'image/png', 'image/gif', 'image/webp', 'video/mp4', 'video/webm'];
        if (!in_array($mime, $allowedMime, true)) {
            $mime = 'application/octet-stream';
        }
        header("Content-Type: $mime");
        header('X-Content-Type-Options: nosniff');
        header('Content-Length: ' . filesize($file));
        readfile($file);
    } else {
        http_response_code(404);
        echo "File not found";
    }
} else {
    echo "Digital Signage Backend Running";
}
