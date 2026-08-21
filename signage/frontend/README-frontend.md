# Digital Signage Frontend

Vue 3 + Vite application for the Digital Signage Player.

## Setup

1.  Install dependencies:
    ```bash
    cd frontend
    npm install
    ```

2.  **Configuration**:
    The player calls the API on relative paths (`/api`, `/uploads`), so it must be
    served from the same origin as the backend. Timing constants (image duration
    fallback, video watchdog, nightly reload hour) live at the top of
    `src/views/Kiosk.vue`.

## Development

Run the dev server:
```bash
npm run dev
```
Access at `http://localhost:5173`.
Note: Ensure the backend is running on port 8000 for the proxy to work.

## Production Build

1.  Build the project:
    ```bash
    npm run build
    ```
    Output will be in `dist/`.

2.  **Deployment**:
    Serve the contents of `dist/` at `/tv/` on the same host as the backend.
    `sw.js` must be served from `/tv/sw.js` (the root of the app's scope) and
    with `Cache-Control: no-cache`, so a new build is picked up.

## Which screen a kiosk shows

The path decides, and that is the entire per-machine configuration:

```
/tv/            the screen marked as default in the admin
/tv/lobby       the screen whose slug is "lobby"
/tv/kiosk       reserved alias for the default screen, so an installation set
                up before screens existed keeps working untouched
```

The player reads the slug from the route and asks for
`/api/playlist.php?screen=<slug>`. That request doubles as the screen's
heartbeat, which is what the status dot in the admin is based on - there is no
agent to install and nothing to pair.

An unknown slug, or a screen that has been switched off, returns an empty
playlist rather than an error, so the display shows the "nothing scheduled"
placeholder instead of a browser error page.

## Kiosk mode

The screen runs Chromium in kiosk mode on Linux. Ready-made systemd units and
web server configuration are in `../deploy/` -- see `deploy/README.md`.

```bash
chromium --kiosk --noerrdialogs --disable-infobars          --autoplay-policy=no-user-gesture-required          https://signage.example.org/tv/
```

**The web server needs an SPA fallback for `/tv/`.** Without it a reload of
`/tv/lobby` returns 404 and the screen stays blank after a restart. This matters
more with several screens, because every one of them is a distinct path that
does not exist as a file.

## Player resilience

The player is written for a screen nobody is watching over:

- every item has a timer, so a video that never fires `ended` (broken file,
  blocked autoplay, decoder stall) cannot freeze the wall
- media that fails to load is skipped after a short delay
- leaving `<video>` elements are explicitly released, otherwise detached decoder
  buffers accumulate over a run of weeks
- a heartbeat restarts the playback loop if it ever goes idle, including after
  the page was hidden (Chromium pauses `requestAnimationFrame` in a hidden tab,
  which otherwise leaves a Vue transition half finished)
- the page reloads itself nightly, and after 24 h of uptime regardless
