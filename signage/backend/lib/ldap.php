<?php
// backend/lib/ldap.php
// Directory authentication for accounts whose login_method is 'ldap'.
//
// Derived from the Cebass example, with these deliberate differences:
//
//   * The password is NOT passed through htmlspecialchars(). Doing so silently
//     mangles any password containing & < > " ', so those users could never
//     log in. The directory expects the password exactly as typed.
//   * An empty password is rejected before binding. ldap_bind() with an empty
//     password performs an *unauthenticated* bind, which most directories
//     answer with success - which would let anyone in as any username.
//   * The username is escaped for use in a DN. Without it a username
//     containing a comma or equals sign rewrites the DN that is bound against.
//   * LDAP_OPT_DEBUG_LEVEL is not set. Level 7 writes the full conversation,
//     including the bind, to the server's error output.
//   * Connection failure returns false and is logged, instead of die()-ing
//     with an HTML message in the middle of a JSON response.

require_once __DIR__ . '/../conf/conf.php';

/**
 * Is directory authentication usable on this installation?
 *
 * @return array{ok:bool, reason:string|null}
 */
function ldapAvailable() {
    if (!extension_loaded('ldap')) {
        return ['ok' => false, 'reason' => t('ldap.no_extension')];
    }

    // An outdated conf.php silently ignores the 'app' section of
    // conf.local.php, which looks exactly like "LDAP is switched off".
    if (!function_exists('configValue')) {
        return [
            'ok' => false,
            'reason' => t('ldap.stale_conf'),
        ];
    }

    $config = getAppConfig();
    if (!$config['ldap_enabled']) {
        return [
            'ok' => false,
            'reason' => t('ldap.disabled'),
        ];
    }
    if (empty($config['ldap_host']) || empty($config['ldap_dn_template'])) {
        return ['ok' => false, 'reason' => t('ldap.not_configured')];
    }

    return ['ok' => true, 'reason' => null];
}

/**
 * Build the bind DN for a username from the configured template.
 *
 * Supported placeholders:
 *   {username} - the login name, escaped for DN use
 *   {initial}  - its first character, used by directories that shard
 *                entries into one branch per initial letter
 *
 * Examples:
 *   cn={username},ou=users,dc=example,dc=org
 *   uid={username},ou=people,dc=example,dc=org
 *   cn={username},ou={initial},ou=IDM,dc=ms,dc=example,dc=org
 */
function ldapBuildDn($username, $template) {
    $safe = ldap_escape($username, '', LDAP_ESCAPE_DN);
    $initial = ldap_escape(mb_substr($username, 0, 1), '', LDAP_ESCAPE_DN);

    return str_replace(['{username}', '{initial}'], [$safe, $initial], $template);
}

/**
 * Verify a username and password against the configured directory with detailed status.
 *
 * @param string $username
 * @param string $password
 * @return array{ok:bool, reason:string|null, server_error:bool, ldap_error?:string}
 */
function ldapAuthenticateDetailed($username, $password) {
    // An empty password must never reach ldap_bind(): see the note at the top.
    if (!is_string($password) || $password === '') {
        return ['ok' => false, 'reason' => 'empty_password', 'server_error' => false];
    }
    if (!is_string($username) || trim($username) === '') {
        return ['ok' => false, 'reason' => 'empty_username', 'server_error' => false];
    }

    $availability = ldapAvailable();
    if (!$availability['ok']) {
        error_log('LDAP authentication attempted but unavailable: ' . $availability['reason']);
        return [
            'ok' => false,
            'reason' => 'ldap_unavailable',
            'server_error' => true,
            'ldap_error' => $availability['reason'],
        ];
    }

    $config = getAppConfig();
    $dn = ldapBuildDn($username, $config['ldap_dn_template']);

    // Certificate policy has to be set before the connection is established.
    if ($config['ldap_tls_require_cert'] !== null) {
        ldap_set_option(null, LDAP_OPT_X_TLS_REQUIRE_CERT, $config['ldap_tls_require_cert']);
    }

    $connection = @ldap_connect($config['ldap_host'], (int)$config['ldap_port']);
    if ($connection === false) {
        error_log('LDAP: could not create a connection to ' . $config['ldap_host']);
        return [
            'ok' => false,
            'reason' => 'connection_failed',
            'server_error' => true,
            'ldap_error' => 'Connection failed to ' . $config['ldap_host'],
        ];
    }

    ldap_set_option($connection, LDAP_OPT_PROTOCOL_VERSION, 3);
    ldap_set_option($connection, LDAP_OPT_REFERRALS, 0);
    ldap_set_option($connection, LDAP_OPT_NETWORK_TIMEOUT, (int)$config['ldap_timeout']);

    // Suppressed: a failed bind is an expected outcome (wrong password), not a
    // condition worth emitting a PHP warning for.
    $bound = @ldap_bind($connection, $dn, $password);

    if (!$bound) {
        $errno = ldap_errno($connection);
        // 49 is "invalid credentials" - an ordinary failed login. Anything else
        // points at a configuration or connectivity problem worth recording.
        if ($errno !== 49) {
            $errStr = ldap_error($connection);
            error_log('LDAP bind failed for ' . $dn . ': ' . $errStr . ' (' . $errno . ')');
            @ldap_unbind($connection);
            return [
                'ok' => false,
                'reason' => 'server_error',
                'server_error' => true,
                'ldap_error' => $errStr . ' (' . $errno . ')',
            ];
        }
    }

    @ldap_unbind($connection);

    return [
        'ok' => (bool)$bound,
        'reason' => $bound ? null : 'invalid_credentials',
        'server_error' => false,
    ];
}

/**
 * Verify a username and password against the configured directory.
 *
 * @return bool True only on a successful authenticated bind.
 */
function ldapAuthenticate($username, $password) {
    $result = ldapAuthenticateDetailed($username, $password);
    return $result['ok'];
}
