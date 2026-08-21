<?php
// backend/conf/conf.local.example.php
//
// Copy to conf.local.php and fill in. conf.local.php is git-ignored and must
// never be committed.
//
// Everything here can also be supplied as a SIGNAGE_* environment variable
// (see the table in README-backend.md), and the environment always wins. Use
// whichever suits the deployment; this file is usually the simpler option.

return [
    // --- Database (required) ---------------------------------------------
    'server' => 'localhost',
    'userDb' => 'signage',
    'passDb' => 'CHANGE_ME',
    'dbName' => 'signage',

    // --- Application settings (all optional) ------------------------------
    'app' => [

        // Timezone for everything stored and displayed: log entries, and the
        // window an item's start_at / end_at is compared against.
        //
        // Worth setting deliberately. PHP defaults to UTC when php.ini has no
        // date.timezone, while MySQL follows the system zone; left alone the
        // two disagree and a schedule fires at the wrong hour.
        'timezone' => 'UTC',

        // Interface language: a file in backend/lang/. 'en' or 'cs'.
        'locale' => 'en',

        // Show PHP errors in the browser. Never true in production.
        'debug' => false,

        // Application-level upload ceiling, in bytes (512 MB).
        // php.ini's upload_max_filesize / post_max_size must be at least this.
        'max_upload_bytes' => 536870912,

        // Origins allowed to call the API cross-origin. Leave empty: the
        // player and the admin are served from the same origin.
        'cors_origins' => [],

        // Reverse proxies whose X-Forwarded-For header may be trusted. Leave
        // empty when clients reach the server directly - otherwise the login
        // rate limiter can be bypassed with a forged header.
        'trusted_proxies' => [],

        // --- Branding (all optional) --------------------------------------
        // Defaults are generic. 'theme' maps to assets/themes/<name>.css.
        // 'brand_logo' and any theme background live in assets/brand/, which
        // is git-ignored - see assets/themes/README.md.

        // 'theme'          => 'default',
        // 'brand_name'     => 'Signage',
        // 'brand_subtitle' => 'Lobby screen',
        // 'brand_logo'     => '/assets/brand/logo.svg',
        // 'operator'       => 'IT department, Example Organisation',

        // --- Directory authentication (LDAP) ------------------------------
        // Only affects accounts whose login_method is 'ldap'. Requires the
        // php-ldap extension. There is no default server on purpose.

        'ldap_enabled' => false,

        // 'ldap_host'        => 'ldaps://ldap.example.org',
        // 'ldap_port'        => 636,
        //
        // Bind DN template. {username} is the login name, {initial} its first
        // character (for directories that shard by initial letter):
        //   cn={username},ou=users,dc=example,dc=org
        //   uid={username},ou=people,dc=example,dc=org
        //   cn={username},ou={initial},ou=IDM,dc=ms,dc=example,dc=org
        // 'ldap_dn_template' => 'cn={username},ou=users,dc=example,dc=org',

        'ldap_timeout' => 5,

        // 2 = require a valid TLS certificate (keep this).
        // 0 = do not verify. Only for a directory using a private CA that the
        //     server does not trust yet.
        'ldap_tls_require_cert' => 2,
    ],
];
