<?php
// backend/conf/conf.php
//
// Configuration is read from two places, environment variables first:
//
//   1. environment variables (SIGNAGE_*), typically set in the Apache vhost
//      or the PHP-FPM pool
//   2. backend/conf/conf.local.php, a git-ignored file returning an array
//
// An environment variable always wins over the file, so a server can override
// a checked-out configuration without editing it.
//
// There is no .env support: nothing in this project parses one.
// See conf.local.example.php for the file format.

/**
 * Load the git-ignored local configuration file, once.
 */
function localConfig() {
    static $local = null;

    if ($local === null) {
        $localFile = __DIR__ . '/conf.local.php';
        $loaded = file_exists($localFile) ? require $localFile : null;
        $local = is_array($loaded) ? $loaded : [];
    }

    return $local;
}

/**
 * Resolve one application setting: environment variable, then the 'app'
 * section of conf.local.php, then the built-in default.
 */
function configValue($envName, $localKey, $default = null) {
    $env = getenv($envName);
    if ($env !== false && $env !== '') {
        return $env;
    }

    $app = localConfig()['app'] ?? [];
    if (array_key_exists($localKey, $app)) {
        return $app[$localKey];
    }

    return $default;
}

/**
 * Interpret a setting as a boolean, accepting both real booleans from the file
 * and the string forms an environment variable can carry.
 */
function configFlag($envName, $localKey, $default = false) {
    $value = configValue($envName, $localKey, $default);

    if (is_bool($value)) {
        return $value;
    }

    return in_array(strtolower((string)$value), ['1', 'true', 'yes', 'on'], true);
}

/**
 * Interpret a setting as a list, accepting either an array from the file or a
 * comma-separated string from the environment.
 */
function configList($envName, $localKey) {
    $value = configValue($envName, $localKey, []);

    if (is_array($value)) {
        return array_values(array_filter(array_map('trim', $value)));
    }

    return array_values(array_filter(array_map('trim', explode(',', (string)$value))));
}

/**
 * Where each database credential came from.
 *
 * The environment wins over the file, which is easy to forget: editing
 * conf.local.php then has no effect at all because a SetEnv in the vhost is
 * still supplying the old value. This makes that visible.
 *
 * @return array<string,string> key => 'environment' | 'conf.local.php' | 'missing'
 */
function connectionSources() {
    $local = localConfig();
    $map = [
        'server' => 'SIGNAGE_DB_HOST',
        'userDb' => 'SIGNAGE_DB_USER',
        'passDb' => 'SIGNAGE_DB_PASS',
        'dbName' => 'SIGNAGE_DB_NAME',
    ];

    $sources = [];
    foreach ($map as $key => $env) {
        if (getenv($env) !== false && getenv($env) !== '') {
            $sources[$key] = 'environment';
        } elseif (isset($local[$key]) && $local[$key] !== '') {
            $sources[$key] = 'conf.local.php';
        } else {
            $sources[$key] = 'missing';
        }
    }

    return $sources;
}

function getConnection() {
    static $config = null;

    if ($config !== null) {
        return $config;
    }

    $local = localConfig();

    $config = [
        'server' => getenv('SIGNAGE_DB_HOST') ?: ($local['server'] ?? null),
        'userDb' => getenv('SIGNAGE_DB_USER') ?: ($local['userDb'] ?? null),
        'passDb' => getenv('SIGNAGE_DB_PASS') ?: ($local['passDb'] ?? null),
        'dbName' => getenv('SIGNAGE_DB_NAME') ?: ($local['dbName'] ?? null),
    ];

    $missing = array_keys(array_filter($config, static fn($v) => $v === null || $v === ''));
    if ($missing) {
        throw new RuntimeException(
            'Database configuration incomplete. Missing: ' . implode(', ', $missing) .
            '. Set the SIGNAGE_DB_* environment variables or create backend/conf/conf.local.php.'
        );
    }

    return $config;
}

/**
 * Application-level settings (non-secret).
 */
function getAppConfig() {
    static $appConfig = null;

    if ($appConfig !== null) {
        return $appConfig;
    }

    $appConfig = [
        // Show PHP errors in the browser. Keep off in production.
        'debug' => configFlag('SIGNAGE_DEBUG', 'debug', false),

        // Max upload size in bytes (default 512 MB).
        'max_upload_bytes' => (int)configValue('SIGNAGE_MAX_UPLOAD_BYTES', 'max_upload_bytes', 536870912),

        // Origins allowed to call the API cross-origin. Empty (default) means
        // same-origin only, which is what the kiosk needs.
        'cors_origins' => configList('SIGNAGE_CORS_ORIGINS', 'cors_origins'),

        // Reverse-proxy IPs whose X-Forwarded-For header may be believed.
        'trusted_proxies' => configList('SIGNAGE_TRUSTED_PROXIES', 'trusted_proxies'),

        // Interface language. Maps to backend/lang/<code>.php; an unknown
        // value falls back to English rather than failing.
        'locale' => configValue('SIGNAGE_LOCALE', 'locale', 'en'),

        // Timezone for everything the application writes and displays: log
        // entries, and the scheduling window an item is compared against.
        //
        // This matters more than it looks. PHP defaults to UTC when php.ini
        // sets no date.timezone, while MySQL usually follows the system zone.
        // Left alone the two disagree, and an item scheduled from 08:00 does
        // not start until the offset has passed. Set it to the zone the people
        // entering the schedule are in.
        'timezone' => configValue('SIGNAGE_TIMEZONE', 'timezone', 'UTC'),

        // --- Branding -----------------------------------------------------
        // Everything here is cosmetic. Defaults are deliberately generic so a
        // fresh checkout carries no organisation's identity.
        //
        // 'theme' maps to assets/themes/<name>.css, loaded after admin.css.
        'theme'          => configValue('SIGNAGE_THEME', 'theme', 'default'),
        'brand_name'     => configValue('SIGNAGE_BRAND_NAME', 'brand_name', 'Signage'),
        'brand_subtitle' => configValue('SIGNAGE_BRAND_SUBTITLE', 'brand_subtitle', ''),
        // Path to a logo served from the web root, e.g. /assets/brand/logo.svg.
        // Empty means no image; the header shows the name alone.
        'brand_logo'     => configValue('SIGNAGE_BRAND_LOGO', 'brand_logo', ''),
        // Shown in the footer after the copyright line. Empty hides it.
        'operator'       => configValue('SIGNAGE_OPERATOR', 'operator', ''),

        // --- Directory authentication -----------------------------------
        // Accounts with login_method = 'ldap' are verified against this
        // directory instead of a locally stored password hash.
        // No default directory: an unconfigured installation must not point at
        // somebody else's server. ldapAvailable() reports the missing values.
        'ldap_enabled' => configFlag('SIGNAGE_LDAP_ENABLED', 'ldap_enabled', false),
        'ldap_host'    => configValue('SIGNAGE_LDAP_HOST', 'ldap_host', ''),
        'ldap_port'    => (int)configValue('SIGNAGE_LDAP_PORT', 'ldap_port', 636),

        // Bind DN template. Placeholders: {username} and {initial} (its first
        // character). Examples for common directory layouts:
        //   cn={username},ou=users,dc=example,dc=org
        //   uid={username},ou=people,dc=example,dc=org
        //   cn={username},ou={initial},ou=IDM,dc=ms,dc=example,dc=org
        'ldap_dn_template' => configValue('SIGNAGE_LDAP_DN_TEMPLATE', 'ldap_dn_template', ''),

        'ldap_timeout' => (int)configValue('SIGNAGE_LDAP_TIMEOUT', 'ldap_timeout', 5),

        // LDAP_OPT_X_TLS_REQUIRE_CERT: 2 = demand a valid certificate (default),
        // 0 = never check. Only lower this for a directory using a private CA
        // that the server does not trust yet.
        'ldap_tls_require_cert' =>
            (string)configValue('SIGNAGE_LDAP_TLS_REQUIRE_CERT', 'ldap_tls_require_cert', 2) === '0' ? 0 : 2,
    ];

    return $appConfig;
}
