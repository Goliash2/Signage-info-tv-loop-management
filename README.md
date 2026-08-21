# Digital Signage

A small, self-hosted digital signage system: a web admin where someone drops in
images and videos, and a browser-based player that loops them full-screen on a
TV.

Built for a lobby screen that has to run unattended for months — so the design
priorities are staying on screen and recovering by itself, not features.

```
   admin (PHP)                player (Vue)             kiosk machines
  ┌──────────────┐          ┌──────────────┐          ┌─────────────┐
  │ upload       │          │ /tv/lobby    │─────────▶│ Debian      │
  │ schedule     │          │ /tv/floor-2  │─────────▶│ cage +      │
  │ publish      │─MySQL───▶│ /tv/canteen  │─────────▶│ Chromium    │
  │ screens      │          │              │          │ watchdog    │
  │ users, audit │◀─────────│  heartbeat   │          └─────────────┘
  └──────────────┘          └──────────────┘
```

One admin, any number of displays. A screen is a row in the database with a
slug; the slug is the URL its kiosk is pointed at, and that is the whole of the
per-machine configuration - no pairing step, no agent, no config file on the
box.

## What it does

- **Any number of screens**, each with its own playlist at `/tv/<slug>`
- **A status dot per screen** — green while it is fetching its playlist, amber
  after ten minutes of silence, red after an hour
- **Images and videos** in a loop, with per-item duration and transitions
- **Scheduling**: show an item from a date, until a date, or indefinitely
- **Keeps playing when the network drops** — a service worker caches the
  playlist and its media, and the player falls back to that copy
- **Picks up changes within one loop** — the playlist is re-checked at the
  start of every pass, so an edit appears without touching the screen
- **Recovers on its own** — watchdog on the playback loop, nightly reload,
  browser restart, and a memory ceiling with automatic restart
- **Individual accounts** with an audit log, local passwords or LDAP
- **Themeable and translatable** — ships neutral and in English; a theme is
  one small CSS file, a language one PHP file

## Repository layout

```
signage/backend/     PHP application: API, admin, database scripts
signage/frontend/    Vue player, built into dist/ and served at /tv/
signage/deploy/      Web-server templates and the kiosk installer
Dockerfile           Everything above, built into one image
docker-compose.yml   That image plus MariaDB
```

## Requirements

| | |
|---|---|
| Server | PHP 8.0+ (`pdo_mysql`, `fileinfo`, `mbstring`; `ldap` if used), MySQL 5.7+ / MariaDB 10.3+ |
| Build | Node 18+ (player only, not needed at runtime) |
| Kiosk | Debian 12/13 minimal — see [deploy/kiosk/](signage/deploy/kiosk/) |

## Quick start with Docker

```bash
cp .env.example .env        # set DB_ROOT_PASSWORD and DB_PASSWORD
docker compose up -d
docker compose exec app php backend/db/manage-user.php create <username>
```

(Run from the repository root. The path in the last command is inside the
container, where the application lives at `/var/www/signage`.)

Player at `http://localhost:8080/tv/`, admin at `http://localhost:8080/admin/`.
The schema is imported on first start; the account is not created for you,
because this project ships no default password.

## Quick start without Docker

Everything below is run from `signage/`, which is where the application lives:

```bash
cd signage

# 1. Database
mysql -u root -p -e "CREATE DATABASE signage CHARACTER SET utf8mb4"
mysql -u signage -p signage < backend/db/schema.sql

# 2. Configuration
cp backend/conf/conf.local.example.php backend/conf/conf.local.php
$EDITOR backend/conf/conf.local.php

# 3. Check the server has what it needs
php backend/db/preflight.php

# 4. First account (password is generated and shown once)
php backend/db/manage-user.php create <username>

# 5. Build the player
cd frontend && npm ci && npm run build
# copy frontend/dist/ to backend/public/tv/
```

The schema creates one screen to start with; add more in the admin under
**Screens**, then point each kiosk at the address shown next to it.

Point the web server's document root at **`backend/public`** — `conf/`, `lib/`
and `db/` sit outside it deliberately. Templates for both Apache and nginx are
in [deploy/](signage/deploy/).

There is no default account and no default password.

## Documentation

| | |
|---|---|
| [backend/README-backend.md](signage/backend/README-backend.md) | Configuration, authentication, API, uploads |
| [frontend/README-frontend.md](signage/frontend/README-frontend.md) | Player behaviour, offline cache, kiosk notes |
| [deploy/README.md](signage/deploy/README.md) | Server deployment, upgrades, verification |
| [deploy/kiosk/README.md](signage/deploy/kiosk/README.md) | Bare Debian to a running screen |
| [backend/public/assets/themes/README.md](signage/backend/public/assets/themes/README.md) | Theming and branding |
| [backend/conf/examples/](signage/backend/conf/examples/) | Ready-made configurations |

## Language

English by default, Czech included. Set `locale` in the app config or
`SIGNAGE_LOCALE`:

```php
'app' => ['locale' => 'cs'],
```

Adding a language is one file in `backend/lang/` — copy `en.php`, translate the
values, and set the plural rule for the language. An unknown locale falls back
to English rather than failing, and a missing key renders as the key itself so
gaps are visible rather than blank.

## Licence

MIT — see [LICENSE](LICENSE).
