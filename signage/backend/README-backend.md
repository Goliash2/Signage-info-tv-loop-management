# Digital Signage Backend

Pure PHP backend (MySQL/MariaDB) for the Digital Signage System.

## Requirements
- PHP 8.0+ with `pdo_mysql` and `fileinfo` enabled
- MySQL 5.7+ / MariaDB 10.3+
- Web server (Apache/Nginx) with the document root set to `backend/public`

## Installation

### 1. Configuration

Two sources, environment variables first:

1. **`SIGNAGE_*` environment variables** &mdash; set in the Apache vhost
   (`SetEnv`) or the PHP-FPM pool (`fastcgi_param` / `env[...]`).
2. **`backend/conf/conf.local.php`** &mdash; a git-ignored PHP file returning an
   array. Copy `conf.local.example.php` to start.

The environment always wins, so a server can override the file without editing
it. There is **no `.env` support**: nothing in this project parses one.

Database credentials are required; everything else has a working default:

```php
<?php
return [
    'server' => 'localhost',
    'userDb' => 'signage',
    'passDb' => '...',
    'dbName' => 'signage',

    'app' => [
        'theme'            => 'default',
        'brand_name'       => 'Signage',
        'ldap_enabled'     => true,
        'ldap_host'        => 'ldaps://ldap.example.org',
        'ldap_dn_template' => 'cn={username},ou=users,dc=example,dc=org',
    ],
];
```

| Environment variable | `app` key | Default | Purpose |
|---|---|---|---|
| `SIGNAGE_DB_HOST` / `_USER` / `_PASS` / `_NAME` | top level | &mdash; | Database connection (required) |
| `SIGNAGE_DEBUG` | `debug` | off | Show PHP errors in the browser. Never in production. |
| `SIGNAGE_MAX_UPLOAD_BYTES` | `max_upload_bytes` | 512 MB | Application upload ceiling |
| `SIGNAGE_CORS_ORIGINS` | `cors_origins` | empty | Cross-origin callers. Empty = same-origin only. |
| `SIGNAGE_TRUSTED_PROXIES` | `trusted_proxies` | empty | Proxies whose `X-Forwarded-For` may be trusted |
| `SIGNAGE_TIMEZONE` | `timezone` | `UTC` | Zone for stored timestamps and scheduling |
| `SIGNAGE_LOCALE` | `locale` | `en` | Interface language: file in `backend/lang/` |
| `SIGNAGE_THEME` | `theme` | `default` | Theme file in `assets/themes/` |
| `SIGNAGE_BRAND_NAME` | `brand_name` | `Signage` | Name in the header and title |
| `SIGNAGE_BRAND_SUBTITLE` | `brand_subtitle` | empty | Smaller text beside it |
| `SIGNAGE_BRAND_LOGO` | `brand_logo` | empty | Logo path, e.g. `/assets/brand/logo.svg` |
| `SIGNAGE_OPERATOR` | `operator` | empty | Operator line in the footer |
| `SIGNAGE_LDAP_ENABLED` | `ldap_enabled` | off | Enable directory authentication |
| `SIGNAGE_LDAP_HOST` | `ldap_host` | empty | Directory URI, e.g. `ldaps://ldap.example.org` |
| `SIGNAGE_LDAP_PORT` | `ldap_port` | `636` | Directory port |
| `SIGNAGE_LDAP_DN_TEMPLATE` | `ldap_dn_template` | empty | Bind DN, with `{username}` and `{initial}` |
| `SIGNAGE_LDAP_TIMEOUT` | `ldap_timeout` | `5` | Network timeout in seconds |
| `SIGNAGE_LDAP_TLS_REQUIRE_CERT` | `ldap_tls_require_cert` | `2` | `0` skips certificate verification |

Lists accept an array in the file or a comma-separated string in the
environment. Flags accept a real boolean in the file, or `1`/`true`/`yes`/`on`
in the environment.

### 2. Ready-made configurations

`backend/conf/examples/` holds complete `conf.local.php` files for specific
deployments, so the branding and directory settings do not have to be
remembered. Copy one and fill in the database credentials:

```bash
cp backend/conf/examples/cvut.conf.local.php backend/conf/conf.local.php
```

### 3. Schema

Fresh install:

```bash
mysql -u <user> -p <database> < backend/db/schema.sql
```

Existing install — apply the migrations:

```bash
php backend/db/apply-logging-migration-mysql.php
php backend/db/apply-auth-migration.php
```

### 4. Screens

A screen is one physical display. Its `slug` is the URL segment the kiosk
browser is pointed at:

```
/tv/            the screen flagged is_default
/tv/lobby       a named screen
/tv/kiosk       reserved alias for the default screen, kept so installations
                that predate screens keep working unchanged
```

Every item belongs to exactly one screen, and `ordering` is counted within that
screen - two screens both start at position 1. Moving an item to another screen
appends it to that screen's loop rather than carrying its old number across.

Screens are managed at `/admin/screens.php`. Reserved slugs (`kiosk`, `api`,
`admin`, `assets`, `uploads`, `tv`) are refused, and a slug is derived from the
name when left empty - "2. patro" becomes `2-patro`.

Deleting a screen deletes its content, including the uploaded files. The
default screen and the last remaining screen cannot be deleted.

A disabled screen serves an empty playlist rather than an error, so its kiosk
shows the "nothing scheduled" placeholder instead of a broken page.

### 5. Screen status

Each screen records when its player last asked for a playlist, and from which
address. No agent runs on the kiosk - the player already fetches once per loop,
so the request itself is the heartbeat. Writes are throttled to one a minute.

The admin turns that into an indicator:

| | | |
|---|---|---|
| green | running | fetched within 10 minutes |
| amber | not answering | within the last hour |
| red | down | longer than an hour |
| grey | never connected | no player has ever asked |

The thresholds are `SCREEN_FRESH_SECONDS` and `SCREEN_STALE_SECONDS` in
`lib/screens.php`. The state is computed server-side, because the browser
looking at the admin has no bearing on when a screen reported in.

A screen that is switched off still records its heartbeat, so "somebody
disabled this" stays distinguishable from "the machine is dead".

### 6. Authentication method

Each account carries a `login_method`:

- **`local`** &mdash; verified against the password hash stored here.
- **`ldap`** &mdash; verified by binding to the directory. No password is kept
  locally, and the account cannot change its password through this application.

Directory login stays off until it is enabled *and* `php-ldap` is installed.
Set it in `conf.local.php` under `app`, or as environment variables — see the
configuration table above. There is no default server: an unconfigured
installation must not point at somebody else's directory.

The DN template depends on how your directory is laid out:

| Layout | Template |
|---|---|
| Flat `ou=users` | `cn={username},ou=users,dc=example,dc=org` |
| POSIX-style | `uid={username},ou=people,dc=example,dc=org` |
| Sharded by initial letter | `cn={username},ou={initial},ou=IDM,dc=ms,dc=example,dc=org` |

`php backend/db/preflight.php` reports whether the directory settings are
usable.

The method is chosen when creating an account and can be changed later, both in
`/admin/users.php` and from the command line:

```bash
php backend/db/manage-user.php ldap <username>
```

Switching an account to the directory deletes its local password hash, so it
cannot be used as a second way in.

### 7. Create an admin account

There is no default account. Passwords are generated, shown once, and must be
changed at first login:

```bash
php backend/db/manage-user.php create <username>
```

Other commands: `list`, `reset <username>`, `delete <username>`.

Give each person their own account — the activity log is only useful if actions
can be traced to an individual.

### 8. Permissions

The web server needs write access to `backend/public/uploads/`. The directory is
created automatically on first upload, together with an `.htaccess` that blocks
script execution inside it.

**On Nginx, `.htaccess` is ignored — add this to the server block:**

```nginx
location ^~ /uploads/ {
    location ~ \.(php|phtml|phps|pl|py|cgi|sh)$ { deny all; }
    add_header X-Content-Type-Options nosniff;
}
```

## Serving

Point the document root at `backend/public`.

```bash
php -S localhost:8000 -t backend/public   # development only
```

## API Endpoints

| Endpoint | Auth | CSRF | Purpose |
|---|---|---|---|
| `GET /api/playlist.php?screen=<slug>` | public | – | Active playlist for one screen. Omit `screen` for the default one. Also records the screen's heartbeat. |
| `POST /api/login.php` | – | yes | Sign in |
| `POST /api/logout.php` | yes | yes | Sign out |
| `POST /api/change-password.php` | yes | yes | Change own password (local accounts only) |
| `GET/POST /api/users.php` | yes | yes | Manage accounts and login methods |
| `GET/POST /api/screens.php` | yes | yes | Manage screens |
| `POST /api/upload.php` | yes | yes | Upload media (multipart) |
| `POST /api/item.php?action=update\|delete` | yes | yes | Manage playlist items |
| `GET /api/logs.php` | yes | – | Activity / login logs |

All state-changing requests must carry the session CSRF token in an
`X-CSRF-Token` header (or a `_csrf` body field). Admin pages expose it in a
`<meta name="csrf-token">` tag.

## Uploads

Accepted formats are decided by inspecting the file's contents, not by the
browser-supplied MIME type or file name:

JPEG, PNG, GIF, WebP, MP4, WebM.

The stored filename is always server-generated (random hex plus an extension
from the internal whitelist), so a file can never be stored under an executable
extension. WMV is not accepted — browsers cannot play it.

## Admin Interface

`/admin/` redirects to the login page, the dashboard, or the forced
password-change screen depending on session state.

| Page | |
|---|---|
| `dashboard.php` | Content of one screen, with a switcher when there is more than one |
| `edit.php` | One item: title, timing, position, which screen it belongs to |
| `screens.php` | Screens, their player URLs and status |
| `users.php` | Accounts and sign-in methods |
| `logs.php` | Activity log and sign-in attempts |

The dashboard remembers which screen you were working on for the session, so
uploading and editing return to the same one.
