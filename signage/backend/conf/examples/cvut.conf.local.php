<?php
// backend/conf/examples/cvut.conf.local.php
//
// Ready-made configuration for an installation at the Czech Technical
// University in Prague: Czech interface, CVUT theme, CVUT directory login.
//
// Copy it into place and fill in the four database values:
//
//     cp backend/conf/examples/cvut.conf.local.php backend/conf/conf.local.php
//     $EDITOR backend/conf/conf.local.php
//
// The logo and the page background are NOT in this repository - they belong to
// the university and are not ours to redistribute. Put them here on the
// machine that needs them (the theme works without them, it just falls back to
// a text wordmark and a flat background):
//
//     backend/public/assets/brand/logo.svg
//     backend/public/assets/brand/page-background.png
//
// Both files can be taken from an existing CVUT portal, e.g.
//     https://usermap.cvut.cz/assets/images/logo-w.svg
//     https://usermap.cvut.cz/assets/images/page-background.png

return [
    // --- Database (required) ---------------------------------------------
    'server' => 'localhost',
    'userDb' => 'signage',
    'passDb' => 'CHANGE_ME',
    'dbName' => 'signage',

    'app' => [
        // --- Interface ----------------------------------------------------
        // Central European time, with automatic summer-time handling.
        'timezone' => 'Europe/Prague',
        'locale'   => 'cs',
        'theme'    => 'cvut',

        'brand_name'     => 'Plasma',
        'brand_subtitle' => 'Informační obrazovka',
        'brand_logo'     => '/assets/brand/logo.svg',
        'operator'       => '16302 – Oddělení počítačové techniky a síťových služeb, '
                          . 'ČVUT v Praze, Fakulta dopravní',

        // --- Directory authentication -------------------------------------
        // Requires php-ldap on the server. Accounts still have to be created
        // with login_method = 'ldap' before this applies to them.
        'ldap_enabled' => true,

        // University-wide IDM. Entries are sharded into one branch per initial
        // letter, which is what {initial} fills in.
        'ldap_host'        => 'ldaps://ldap.cvut.cz',
        'ldap_port'        => 636,
        'ldap_dn_template' => 'cn={username},ou={initial},ou=IDM,dc=ms,dc=cvut,dc=cz',

        // Faculty of Transportation Sciences directory instead - flat layout:
        // 'ldap_host'        => 'ldaps://rin.fd.cvut.cz',
        // 'ldap_dn_template' => 'cn={username},ou=users,dc=fd,dc=cvut,dc=cz',

        'ldap_timeout' => 5,

        // Keep certificate verification on. 0 accepts any certificate, which
        // makes the directory bind interceptable.
        'ldap_tls_require_cert' => 2,

        // --- Everything else stays at its default -------------------------
        // 'debug'           => false,
        // 'max_upload_bytes'=> 536870912,
        // 'cors_origins'    => [],
        // 'trusted_proxies' => [],
    ],
];
