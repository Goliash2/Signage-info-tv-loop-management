# Deployment

Reference configuration for the atrium screen. Two machines are involved:

- **server** — Linux + Apache/Nginx + PHP-FPM + MariaDB, serves the admin and the player
- **kiosk** — Linux box wired to the TV, runs Chromium in kiosk mode

## Server

0. Requirements: PHP **8.0+** with `pdo_mysql`, `fileinfo` and `mbstring`,
   plus MariaDB 10.3+ / MySQL 5.7+.

   After step 3 below, verify everything at once:

   ```bash
   php backend/db/preflight.php
   ```

   It checks the PHP version, extensions, upload limits, directory permissions
   and database connectivity, and exits non-zero if anything is blocking.

1. Deploy the code to `/var/www/signage` and build the player:

   ```bash
   cd /var/www/signage/frontend && npm ci && npm run build
   ```

2. Copy `apache-vhost.conf` **or** `nginx.conf` into the web server config and
   adjust `ServerName` / paths / certificate locations.

3. Set the database credentials — either in the vhost (`SetEnv` /
   `fastcgi_param`) or in `backend/conf/conf.local.php`.

4. Create the schema and the first account:

   ```bash
   mysql -u signage -p signage < backend/db/schema.sql
   php backend/db/manage-user.php create <username>
   ```

5. Check `php.ini` allows the media sizes you expect:

   ```ini
   upload_max_filesize = 512M
   post_max_size       = 512M
   max_execution_time  = 300
   ```

   These must be at least as large as `SIGNAGE_MAX_UPLOAD_BYTES`, otherwise PHP
   discards the request body before the application ever sees it.

### Points that are easy to get wrong

- **The document root must be `backend/public`.** Anything higher exposes
  `conf/`, `lib/` and `db/` to the network.
- **On Nginx, `.htaccess` is ignored.** The `location ^~ /uploads/` block is the
  only thing preventing a stored file from reaching the PHP interpreter.
- **The SPA fallback is required.** Without it, a reload of `/tv/kiosk` returns
  404 and the screen is blank after every kiosk restart.
- **The player and the API must share an origin.** The playlist returns paths
  like `/uploads/xyz.mp4`, resolved against the page origin.

## Kiosk

1. Auto-login a `kiosk` user into an X session.
2. Install the units:

   ```bash
   sudo cp signage-kiosk.service /etc/systemd/system/
   sudo cp signage-kiosk-restart.{service,timer} /etc/systemd/system/
   sudo systemctl daemon-reload
   sudo systemctl enable --now signage-kiosk signage-kiosk-restart.timer
   ```

3. Point the URL in `signage-kiosk.service` at your server.

4. Hide the pointer and stop the translation prompt:

   ```bash
   sudo apt install unclutter-xfixes xdotool
   sudo cp signage-cursor.service /etc/systemd/system/
   sudo systemctl daemon-reload
   sudo systemctl enable --now signage-cursor
   sudo install -D -m 644 chromium-policy.json /etc/chromium/policies/managed/signage.json
   sudo systemctl restart signage-kiosk
   ```

   **The page's `cursor: none` is not enough on its own.** A CSS cursor is only
   resolved when the pointer moves and the browser runs a hit-test, so a pointer
   nobody has touched since X started keeps the arrow it had before the page
   loaded - sitting in the middle of the panel until someone nudges the mouse.
   Nothing the page can do reaches that. `signage-cursor.service` hides it at
   the X level, which does not depend on movement.

   Install `unclutter-xfixes`, not the older `unclutter`: the xfixes version
   hides the cursor outright through the XFixes extension and runs in the
   foreground, which is what the unit expects. If you use the classic
   `unclutter` instead, add `Type=forking` to the unit, since it daemonises
   itself.

   The managed policy turns off the translation prompt along with sign-in, sync
   and notifications. Unlike command-line flags it cannot be lost when the unit
   is edited or overridden from the UI. Confirm it loaded at `chrome://policy`.

   Google Chrome reads `/etc/opt/chrome/policies/managed/` instead.

### Why the restarts

The player releases video elements on every transition and prunes its media
cache, but a browser rendering full-screen video continuously for weeks still
accumulates memory. There are three independent layers:

| Layer | What it does |
|---|---|
| `RELOAD_AT_HOUR` in `Kiosk.vue` | Page reloads itself at 04:00, or after 24 h uptime |
| `signage-kiosk-restart.timer` | Restarts the browser process at 04:30 |
| `MemoryMax` + `Restart=always` | Restarts Chromium if it runs away or crashes |

The heartbeat in the player also restarts the playback loop if it ever goes
idle, so a single bad media file cannot leave a frozen frame on the wall.

## Upgrading the existing installation

Do this in one maintenance window. The screen keeps showing its cached playlist
while the server is down, but the admin will be unavailable.

### 0. Back up first

```bash
mysqldump -u signage -p signage > /root/signage-backup-$(date +%F).sql
tar czf /root/signage-uploads-$(date +%F).tar.gz -C /var/www/signage/backend/public uploads
```

### 1. Audit what is already in uploads/

Files uploaded before the validation fix kept the extension of whatever was
sent. Check that nothing executable is sitting there already:

```bash
find /var/www/signage/backend/public/uploads -type f      ! -iname '*.jpg' ! -iname '*.jpeg' ! -iname '*.png' ! -iname '*.gif'      ! -iname '*.webp' ! -iname '*.mp4' ! -iname '*.webm' ! -name '.htaccess'
```

Anything listed should be inspected and removed. A single `.php` file here is a
live web shell.

### 2. Deploy the code, keeping the app running

Put the credentials in place *before* rotating them, so the old and new code
never disagree:

```bash
cp backend/conf/conf.local.example.php backend/conf/conf.local.php
# fill in the CURRENT credentials
```

### 3. Migrate the database

```bash
php backend/db/apply-logging-migration-mysql.php     # skip if already applied
php backend/db/apply-auth-migration.php
php backend/db/apply-screens-migration.php
php backend/db/apply-heartbeat-migration.php
```

The second script adds the account columns (`must_change_password`,
`password_changed_at`, `created_at`, `login_method`) and flags every existing
local account for a forced password change. That is intentional.

If `/api/users.php` returns 500, the auth migration has not been applied.

**Use these scripts rather than the files in `backend/db/migrations/`.** The
scripts report what they changed and check first, so re-running one is safe.
The raw `.sql` files are there for installations where SQL is applied by hand
(phpMyAdmin); they are guarded too, but they tell you nothing about what they
did.

### 4. Rotate the database password

It was committed to the repository in plaintext, so it must be considered known.

```sql
ALTER USER 'signage'@'localhost' IDENTIFIED BY '<new password>';
FLUSH PRIVILEGES;
```

Then update `conf.local.php` (or the vhost `SetEnv` / `fastcgi_param`).

### 5. Issue real accounts

```bash
php backend/db/manage-user.php list
php backend/db/manage-user.php reset admin        # or create per-person accounts
```

Once signed in, further accounts can be managed from `/admin/users.php`.

### 6. Make sure the uploads directory is hardened

```bash
php -r 'require "backend/lib/uploads.php"; var_dump(ensureUploadsDir(uploadsDir()));'
ls -la backend/public/uploads/.htaccess
```

On Nginx this file does nothing - the `location ^~ /uploads/` block in
`nginx.conf` is what protects you.

### 7. Rebuild and redeploy the player

```bash
cd frontend && npm ci && npm run build
```

### 8. Replace the web server configuration

Use `apache-vhost.conf` or `nginx.conf` from this directory. The three things
that must be right: document root at `backend/public`, the uploads block, and
the SPA fallback for `/tv/`.

### 9. Restart the kiosk

```bash
sudo apt install unclutter-xfixes xdotool
sudo cp deploy/signage-cursor.service /etc/systemd/system/
sudo systemctl daemon-reload
sudo systemctl enable --now signage-cursor
sudo systemctl restart signage-kiosk
```

Otherwise the screen picks up the new build at its next nightly reload.

`signage-cursor.service` is new. Without it the mouse pointer sits in the
middle of the panel until somebody moves it - see step 4 of the kiosk setup
for why the page cannot hide it on its own.

## Verifying a deployment

```bash
# The admin must not be reachable without a session
curl -sI https://signage.example.org/admin/dashboard.php | head -1   # expect 302

# The playlist must be readable by the kiosk
curl -s https://signage.example.org/api/playlist.php | head -c 100

# A PHP file must never be served from uploads
curl -sI https://signage.example.org/uploads/anything.php | head -1   # expect 403/404

# The player must survive a deep-link reload
curl -sI https://signage.example.org/tv/kiosk | head -1               # expect 200
```
