<?php
// backend/db/preflight.php
// Run on a freshly prepared server, before creating the schema:
//     php backend/db/preflight.php
// Reports everything the application needs and exits non-zero if something is
// missing, so it can also be used in a provisioning script.

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit("This script may only be run from the command line.\n");
}

$failures = 0;
$warnings = 0;

function check($label, $ok, $detail = '', $fatal = true) {
    global $failures, $warnings;
    if ($ok) {
        printf("  [ OK ]  %-38s %s\n", $label, $detail);
        return true;
    }
    if ($fatal) {
        $failures++;
        printf("  [FAIL]  %-38s %s\n", $label, $detail);
    } else {
        $warnings++;
        printf("  [WARN]  %-38s %s\n", $label, $detail);
    }
    return false;
}

echo "\nSignage preflight check\n";
echo str_repeat('=', 62) . "\n\n";

echo "PHP\n";
check('version >= 8.0', PHP_VERSION_ID >= 80000, PHP_VERSION);
foreach (['pdo_mysql', 'fileinfo', 'mbstring', 'session', 'json'] as $ext) {
    check("extension $ext", extension_loaded($ext));
}
check('getimagesize available', function_exists('getimagesize'));

echo "\nUpload limits\n";
$uploadMax = ini_get('upload_max_filesize');
$postMax   = ini_get('post_max_size');
$toBytes = static function ($v) {
    $v = trim((string)$v);
    $unit = strtolower(substr($v, -1));
    $n = (int)$v;
    return match ($unit) { 'g' => $n * 1073741824, 'm' => $n * 1048576, 'k' => $n * 1024, default => $n };
};
check('file_uploads enabled', (bool)ini_get('file_uploads'));
check('upload_max_filesize >= 64M', $toBytes($uploadMax) >= 67108864, $uploadMax, false);
check('post_max_size >= upload_max_filesize', $toBytes($postMax) >= $toBytes($uploadMax), $postMax);

echo "\nFilesystem\n";
require_once __DIR__ . '/../lib/uploads.php';
$uploadDir = uploadsDir();
$dirOk = ensureUploadsDir($uploadDir);
check('uploads directory writable', $dirOk, $uploadDir);
check('uploads/.htaccess present', file_exists($uploadDir . '/.htaccess'),
      'ignored by nginx - see deploy/nginx.conf', false);

echo "\nConfiguration\n";
require_once __DIR__ . '/../conf/conf.php';
require_once __DIR__ . '/../lib/DatabaseConnector.php';

// Apply the configured timezone exactly as lib/app.php does, so everything
// below reports the zone the application will actually run in.
$configuredTz = getAppConfig()['timezone'];
$tzOk = @date_default_timezone_set($configuredTz);
if (!$tzOk) {
    date_default_timezone_set('UTC');
}
check('timezone valid', $tzOk, $tzOk ? $configuredTz : 'unknown zone "' . $configuredTz . '"');

// Which files are actually in play, and are they current? An old conf.php
// silently ignores the 'app' section of conf.local.php, which is invisible
// from the application itself.
$localFile = __DIR__ . '/../conf/conf.local.php';
$localExists = file_exists($localFile);
check('conf.local.php present', $localExists,
      $localExists ? $localFile : 'using environment variables only', false);

$confCurrent = function_exists('configValue');
check('conf.php supports the "app" section', $confCurrent,
      $confCurrent ? '' : 'conf.php is out of date - deploy the current backend/conf/conf.php');

if ($localExists && $confCurrent) {
    $local = require $localFile;
    $hasApp = is_array($local) && !empty($local['app']);
    check('conf.local.php has an "app" section', $hasApp,
          $hasApp ? implode(', ', array_keys($local['app'])) : 'optional; defaults apply', false);

    // Everything is rendered as UTF-8. A config saved as Windows-1250 or
    // ISO-8859-2 - easy to do when editing on a Windows machine - passes PHP
    // fine and only shows up as mangled accents in the header and footer,
    // while the rest of the interface (from lang/) stays correct.
    $rawLocal = file_get_contents($localFile);
    $encodingOk = mb_check_encoding($rawLocal, 'UTF-8');
    check('conf.local.php is UTF-8', $encodingOk,
          $encodingOk ? '' : 'not valid UTF-8 - accented characters will render as replacement '
                           . 'marks. Convert it: iconv -f WINDOWS-1250 -t UTF-8 conf.local.php');

    // Even in a valid file, an individual value can still be broken.
    if ($encodingOk && $hasApp) {
        $badValues = [];
        foreach ($local['app'] as $key => $value) {
            if (is_string($value) && !mb_check_encoding($value, 'UTF-8')) {
                $badValues[] = $key;
            }
        }
        check('config values are UTF-8', empty($badValues),
              empty($badValues) ? '' : 'not UTF-8: ' . implode(', ', $badValues), false);
    }
}
try {
    $conn = getConnection();
    check('database credentials resolved', true,
          $conn['userDb'] . '@' . $conn['server'] . '/' . $conn['dbName']);

    // The environment wins over conf.local.php. When a SetEnv in the vhost is
    // still supplying an old password, editing the file changes nothing and
    // the failure looks inexplicable - so name the source of each value.
    $sources = connectionSources();
    $fromEnv = array_keys($sources, 'environment', true);
    check('credentials come from one place', empty($fromEnv) || count($fromEnv) === 4,
          empty($fromEnv)
            ? 'all from conf.local.php'
            : (count($fromEnv) === 4
                ? 'all from the environment - conf.local.php is ignored for these'
                : 'MIXED: ' . implode(', ', $fromEnv) . ' from the environment, the rest '
                  . 'from conf.local.php. Editing the file will not change the first group.'),
          false);

    $pdo = (new DatabaseConnector())->getDbLink();
    check('database reachable', true);

    // PHP and MySQL on different clocks is the most damaging silent
    // misconfiguration here: log entries look wrong, and less visibly an item
    // does not start until the offset has passed. DatabaseConnector pins the
    // session zone, so this confirms that actually took effect.
    $phpNow   = date('Y-m-d H:i:s');
    $mysqlNow = $pdo->query("SELECT NOW()")->fetchColumn();
    $drift    = abs(strtotime($phpNow) - strtotime($mysqlNow));
    check('PHP and database clocks agree', $drift <= 2,
          $drift > 2 ? 'PHP ' . $phpNow . ' vs database ' . $mysqlNow
                       . ' - off by ' . round($drift / 60) . ' min'
                     : '');

    // Shown for a human to sanity-check against a wall clock; nothing can
    // verify that the configured zone is the intended one.
    check('local time now', true,
          date('Y-m-d H:i:s') . '  (' . date_default_timezone_get() . ', UTC' . date('P') . ')');

    $tables = $pdo->query("SHOW TABLES")->fetchAll(PDO::FETCH_COLUMN);
    foreach (['items', 'users', 'activity_logs', 'login_attempts'] as $t) {
        check("table $t", in_array($t, $tables, true),
              in_array($t, $tables, true) ? '' : 'import backend/db/schema.sql', false);
    }

    if (in_array('users', $tables, true)) {
        $userCount = (int)$pdo->query("SELECT COUNT(*) FROM users")->fetchColumn();
        check('at least one account exists', $userCount > 0,
              $userCount . ' account(s) - create with manage-user.php', false);
    }
} catch (Throwable $e) {
    check('database reachable', false, $e->getMessage());

    // Which of the two sources the password came from is the first thing to
    // establish: editing the wrong one explains most "but I just changed it".
    $sources = connectionSources();
    echo "\n  Password came from: " . $sources['passDb'] . "\n";
    if ($sources['passDb'] === 'environment') {
        echo "  Change it where the environment is set (vhost SetEnv / PHP-FPM pool),\n";
        echo "  not in conf.local.php - the file is overridden.\n";
    }
    echo "\n";
}

$appConfig = getAppConfig();
check('timezone configured', $appConfig['timezone'] !== 'UTC',
      $appConfig['timezone'] === 'UTC'
        ? 'still the UTC default - set "timezone" to the zone your editors are in'
        : $appConfig['timezone'], false);
check('debug output disabled', !$appConfig['debug'],
      $appConfig['debug'] ? 'SIGNAGE_DEBUG=1 must not be set in production' : '', false);

if ($appConfig['ldap_enabled']) {
    echo "\nDirectory authentication\n";
    check('extension ldap', extension_loaded('ldap'), 'apt install php-ldap');
    check('host configured', !empty($appConfig['ldap_host']), $appConfig['ldap_host']);
    check('DN template configured', !empty($appConfig['ldap_dn_template']), $appConfig['ldap_dn_template']);
    check('TLS certificate verification on', $appConfig['ldap_tls_require_cert'] !== 0,
          $appConfig['ldap_tls_require_cert'] === 0 ? 'SIGNAGE_LDAP_TLS_REQUIRE_CERT=0 disables it' : '', false);
}

echo "\n" . str_repeat('=', 62) . "\n";
if ($failures > 0) {
    echo "$failures blocking problem(s), $warnings warning(s). Fix the failures before going live.\n\n";
    exit(1);
}
echo $warnings > 0
    ? "No blocking problems, $warnings warning(s) to review.\n\n"
    : "All checks passed.\n\n";
exit(0);
