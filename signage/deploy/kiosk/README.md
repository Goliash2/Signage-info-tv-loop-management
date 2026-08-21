# Kiosk player machine

Turning a bare Debian install into a screen that boots straight into the
player and stays there.

## Recommended: `install-kiosk.sh`

Automated, and the path this project is tested on. It targets a **minimal
Debian 12/13 install with no desktop environment** and builds a Wayland kiosk
(`cage` compositor + Chromium), so there is no X server, window manager, login
screen or panel to go wrong.

```bash
# 1. Install Debian minimal: no desktop, only "standard system utilities"
# 2. Copy the script to the machine and set your URL
sudo nano install-kiosk.sh          # KIOSK_URL near the top
sudo bash install-kiosk.sh
sudo reboot
```

What it sets up:

| | |
|---|---|
| `cage` + Chromium on tty1 | Replaces the getty; no desktop involved |
| Auto-login as a locked `kiosk` user | Password login disabled, session started by systemd |
| Transparent cursor theme + pointer nudge | The pointer is invisible from boot — see below |
| Watchdog every minute | Restarts the browser if it stops answering on the DevTools port |
| Nightly restart at 03:00 | Reclaims memory a long-running browser accumulates |
| Hardware watchdog | Enabled automatically when `/dev/watchdog` exists |
| `kiosk-diag` | One command that dumps service state, logs, GPU and session info |

The script is idempotent: re-run it after editing the CONFIG block.

After it finishes, two things remain that software cannot do:

1. Set **Restore on AC Power Loss / Power On** in BIOS/UEFI, so the machine
   comes back after an outage.
2. Reboot, so `kiosk.service` takes over tty1.

### Why the cursor needs two mechanisms

A CSS `cursor: none` is only resolved when the pointer moves and the browser
runs a hit-test. A pointer nobody has touched since boot keeps the arrow the
compositor drew, parked in the middle of the screen. The page cannot reach
that, so the script:

* installs a fully transparent cursor theme (`XCURSOR_THEME=blank`), and
* synthesises one pointer movement through `/dev/uinput` after the page has
  loaded, which delivers a `pointer.enter` event and lets the page's own
  `cursor: none` take over.

Either alone leaves a visible arrow in some situation.

## Alternative: `x11-manual/`

For a machine that already runs X11 and where you would rather assemble the
pieces yourself. Same idea, different plumbing: systemd units for the browser,
the cursor (`unclutter-xfixes`), a nightly restart timer, and a Chromium
managed-policy file.

Do not use both. `install-kiosk.sh` covers everything in this directory.

See `x11-manual/` and the deployment guide one level up.
