# Security

## Reporting

Please report vulnerabilities privately through GitHub's *Report a
vulnerability* button on the Security tab, rather than opening a public issue.

## What this project does

- No default account and no default password. The first account is created
  from the command line and must change its password at first login.
- Passwords are hashed with `password_hash()` and rehashed on login when the
  algorithm's cost changes. Directory (LDAP) accounts store no local password
  at all.
- Login attempts are rate-limited per IP and recorded, along with an activity
  log of every content change.
- Sessions use `HttpOnly`, `SameSite=Strict`, `Secure` over HTTPS, a fixed idle
  timeout, and the session id is regenerated on login.
- Every state-changing request requires a CSRF token.
- Uploads are validated by content, not by filename: the MIME type is detected
  from the file, images must decode, and the stored name is generated rather
  than taken from the client. The uploads directory refuses to execute PHP at
  both the web-server and the application level.
- `conf/`, `lib/` and `db/` live outside the document root, with a deny-all
  `.htaccess` as a second line of defence if the root is misconfigured.

## What it expects from you

- **Serve it over HTTPS.** The session cookie only gets `Secure` on HTTPS.
- **Keep `conf.local.php` out of version control.** It holds the database
  password and the directory address. It is git-ignored; do not force-add it.
- **Do not set `SIGNAGE_DEBUG=1` in production.** It puts exception messages
  in responses.
- **Leave `trusted_proxies` empty** unless a reverse proxy really is in front.
  Trusting `X-Forwarded-For` from direct clients lets anyone bypass the login
  rate limiter with a forged header.
- **Keep `ldap_tls_require_cert` at 2.** Setting it to 0 accepts any
  certificate, which makes the directory bind interceptable.
- The admin interface is not meant to face the public internet. Put it behind
  the organisation's network or a VPN where that is an option.
