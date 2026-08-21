<script setup>
import { ref, onMounted, onUnmounted, computed } from 'vue'
import { useRoute } from 'vue-router'

// Which display this browser is. Taken from the path (/tv/<slug>) so a kiosk is
// configured by its URL alone - no per-machine settings file, no pairing step.
// Empty means the server's default screen, which is what /tv/ resolves to.
const route = useRoute()
const screenSlug = computed(() => String(route.params.slug || ''))

const playlist = ref([])
const currentIndex = ref(0)
const isOffline = ref(!navigator.onLine)

// 'loading' until the first answer from the server, then 'ready', or 'error'
// while the server cannot be reached and there is nothing to fall back on.
// Without this an empty playlist is indistinguishable from one that has not
// been fetched yet, and the screen sits on "Loading" forever.
const loadState = ref('loading')

const currentItem = computed(() => playlist.value[currentIndex.value])
const nextItem = computed(() => {
  const len = playlist.value.length
  if (len === 0) return undefined
  return playlist.value[(currentIndex.value + 1) % len]
})

// Config
const API_URL = '/api' // Relative path for production
// Safety net only. The playlist is normally re-checked at the start of every
// loop, so an edit in the admin shows up within one pass of the content.
const PLAYLIST_REFRESH_INTERVAL = 60 * 1000
// Floor between two checks, so a short single-item playlist cannot turn the
// per-loop check into a request every few seconds.
const MIN_REFRESH_INTERVAL = 10 * 1000
const DEFAULT_IMAGE_DURATION = 10 * 1000
// Hard ceiling for a video that never reports 'ended' (broken file, blocked
// autoplay, decoder stall). Refined down once real metadata arrives.
const VIDEO_FALLBACK_TIMEOUT = 15 * 60 * 1000
// Extra grace on top of the real video duration before the watchdog fires.
const VIDEO_WATCHDOG_GRACE = 5 * 1000
// Delay before skipping past an item that failed to load, so a playlist of
// broken files cannot spin the loop at full speed.
const ERROR_SKIP_DELAY = 2 * 1000
// How often to check that the loop is still alive.
const HEARTBEAT_INTERVAL = 30 * 1000
// Local hour at which the kiosk reloads itself, and the uptime after which it
// reloads regardless. A browser left rendering for weeks accumulates memory no
// matter how careful the page is, so a scheduled restart is the backstop.
const RELOAD_AT_HOUR = 4
const MAX_UPTIME = 24 * 60 * 60 * 1000

let playlistInterval = null
let heartbeatInterval = null
let itemTimeout = null
const startedAt = Date.now()
// Incremented on every transition. Timers capture the value and only act while
// it still matches, so a stale timer can never double-advance the playlist.
let playToken = 0

const clearItemTimer = () => {
  if (itemTimeout !== null) {
    clearTimeout(itemTimeout)
    itemTimeout = null
  }
}

const scheduleAdvance = (delayMs, token) => {
  clearItemTimer()
  itemTimeout = setTimeout(() => {
    itemTimeout = null
    if (token === playToken) next()
  }, delayMs)
}

// Only report a problem when there is nothing on screen to fall back on. If a
// playlist is already playing, a failed refresh is not the viewer's problem.
const noteFetchFailure = () => {
  if (playlist.value.length === 0) {
    loadState.value = 'error'
  }
}

let isFetching = false
let lastFetchAt = 0

/**
 * Re-check the playlist at the start of a loop, unless one just happened.
 */
const maybeRefreshPlaylist = () => {
  if (Date.now() - lastFetchAt < MIN_REFRESH_INTERVAL) return
  fetchPlaylist()
}

const fetchPlaylist = async () => {
  // The per-loop check and the interval can coincide; one request is enough.
  if (isFetching) return
  isFetching = true
  lastFetchAt = Date.now()

  try {
    // no-store: the playlist must come from the server, never from the HTTP
    // cache. The service worker keeps a copy, but only serves it when the
    // network actually fails.
    const url = screenSlug.value
      ? `${API_URL}/playlist.php?screen=${encodeURIComponent(screenSlug.value)}`
      : `${API_URL}/playlist.php`
    const res = await fetch(url, { cache: 'no-store' })
    if (!res.ok) {
      noteFetchFailure()
      return
    }

    const newPlaylist = await res.json()
    if (!Array.isArray(newPlaylist)) {
      noteFetchFailure()
      return
    }

    // Recorded before the comparison below. An empty playlist serialises
    // identically to the initial empty state, so the early return would
    // otherwise skip this and the screen would stay on "Loading" for good.
    loadState.value = 'ready'

    if (JSON.stringify(newPlaylist) === JSON.stringify(playlist.value)) return

    const wasEmpty = playlist.value.length === 0
    const previousId = currentItem.value?.id

    playlist.value = newPlaylist

    if (wasEmpty || !isValidIndex(currentIndex.value)) {
      // Nothing was playing, or the index no longer points anywhere:
      // (re)start the loop from the top.
      currentIndex.value = 0
      playCurrent()
    } else if (currentItem.value?.id !== previousId) {
      // The slot we were playing now holds a different item. Without this the
      // new item would be rendered with no timer attached to it and the loop
      // would stop for good.
      playCurrent()
    }
  } catch (e) {
    console.error('Failed to fetch playlist', e)
    noteFetchFailure()
  } finally {
    isFetching = false
  }
}

const isValidIndex = (index) =>
  Number.isInteger(index) && index >= 0 && index < playlist.value.length

const playCurrent = () => {
  playToken++
  const token = playToken

  if (playlist.value.length === 0) {
    // Nothing to show. Drop any pending timer and wait for the next refresh
    // rather than computing an index against a zero-length list.
    clearItemTimer()
    currentIndex.value = 0
    return
  }

  if (!isValidIndex(currentIndex.value)) {
    currentIndex.value = 0
  }

  const item = currentItem.value
  if (!item) {
    clearItemTimer()
    return
  }

  // Preload next
  preload(nextItem.value)

  if (item.type === 'image') {
    const duration = (Number(item.duration_seconds) > 0
      ? Number(item.duration_seconds) * 1000
      : DEFAULT_IMAGE_DURATION)
    scheduleAdvance(duration, token)
  } else {
    // Videos advance on 'ended'. The watchdog is the safety net for files that
    // never fire it - without it the kiosk freezes on a single frame forever.
    const declared = Number(item.duration_seconds) > 0
      ? Number(item.duration_seconds) * 1000 + VIDEO_WATCHDOG_GRACE
      : VIDEO_FALLBACK_TIMEOUT
    scheduleAdvance(declared, token)
  }
}

const next = () => {
  clearItemTimer()

  const len = playlist.value.length
  if (len === 0) {
    currentIndex.value = 0
    return
  }

  const current = isValidIndex(currentIndex.value) ? currentIndex.value : -1
  const nextIndex = (current + 1) % len
  currentIndex.value = nextIndex

  // Starting a new pass over the content: this is the natural moment to pick up
  // anything the marketing team changed, so an edit appears within one loop
  // rather than waiting for the periodic refresh.
  if (nextIndex === 0) {
    maybeRefreshPlaylist()
  }

  playCurrent()
}

// --- Video element handling -------------------------------------------------

const onVideoCanPlay = (event) => {
  // Driven off the element's own event rather than a template ref: with
  // <transition mode="out-in"> the ref can still point at the outgoing element.
  const video = event.target
  const playPromise = video.play()
  if (playPromise && typeof playPromise.catch === 'function') {
    playPromise.catch((e) => {
      console.error('Autoplay failed', e)
      // The watchdog will move us on; no need to stall here.
    })
  }
}

const onVideoLoadedMetadata = (event) => {
  const token = playToken
  const duration = event.target.duration
  // Tighten the watchdog to the real length once we know it.
  if (Number.isFinite(duration) && duration > 0) {
    scheduleAdvance(duration * 1000 + VIDEO_WATCHDOG_GRACE, token)
  }
}

const onVideoEnded = () => {
  next()
}

const onMediaError = (event) => {
  const src = event?.target?.currentSrc || event?.target?.src || 'unknown'
  console.error('Media failed to load, skipping:', src)
  scheduleAdvance(ERROR_SKIP_DELAY, playToken)
}

/**
 * Release a media element that is leaving the DOM.
 *
 * Vue detaches the old <video> on every transition, but a detached element
 * keeps its decoded buffers, demuxer and any in-flight network request alive
 * until the GC eventually collects it. On a kiosk that loops video for weeks
 * that is a steady leak, so the resource is dropped explicitly here.
 */
const releaseMedia = (el) => {
  if (!el) return

  const media = el.tagName === 'VIDEO' ? el : el.querySelector('video')
  if (media) {
    try {
      media.pause()
      media.removeAttribute('src')
      // Forces the element to abandon the current resource.
      media.load()
    } catch (e) {
      console.warn('Could not release video element', e)
    }
  }

  const image = el.tagName === 'IMG' ? el : el.querySelector('img')
  if (image) {
    // Lets the decoded bitmap be reclaimed without issuing a new request.
    image.removeAttribute('src')
  }
}

const onAfterLeave = (el) => {
  releaseMedia(el)
}

const preload = (item) => {
  if (!item) return
  if (item.type === 'image') {
    const img = new Image()
    img.src = item.url
  }
  // Videos are left to the browser: preloading them into memory here would
  // defeat the point of releasing them on the way out.
}

const updateOnlineStatus = () => {
  isOffline.value = !navigator.onLine
}

/**
 * Restart the loop if it has gone idle.
 *
 * A healthy loop always has a pending timer: images wait on their duration and
 * videos wait on the watchdog. A null timer with a non-empty playlist therefore
 * means playback died, and on an unattended screen nobody is there to notice.
 */
const ensureLoopAlive = () => {
  if (playlist.value.length === 0) return
  if (itemTimeout !== null) return

  console.warn('[kiosk] playback loop was idle - restarting')
  playCurrent()
}

/**
 * Chromium pauses requestAnimationFrame in a hidden tab, which leaves a Vue
 * <transition mode="out-in"> half finished and stalls playback permanently.
 * Re-check the loop whenever the page becomes visible again.
 */
const onVisibilityChange = () => {
  if (document.visibilityState === 'visible') {
    ensureLoopAlive()
  }
}

const shouldReload = () => {
  const uptime = Date.now() - startedAt
  if (uptime > MAX_UPTIME) return true

  // Reload once inside the quiet hour, but only after the kiosk has been up
  // long enough that it cannot loop-reload.
  const hour = new Date().getHours()
  return hour === RELOAD_AT_HOUR && uptime > 2 * 60 * 60 * 1000
}

const heartbeat = () => {
  if (shouldReload()) {
    console.log('[kiosk] scheduled reload')
    window.location.reload()
    return
  }
  ensureLoopAlive()
}

onMounted(() => {
  fetchPlaylist()
  playlistInterval = setInterval(fetchPlaylist, PLAYLIST_REFRESH_INTERVAL)
  heartbeatInterval = setInterval(heartbeat, HEARTBEAT_INTERVAL)

  window.addEventListener('online', updateOnlineStatus)
  window.addEventListener('offline', updateOnlineStatus)
  document.addEventListener('visibilitychange', onVisibilityChange)
})

onUnmounted(() => {
  clearInterval(playlistInterval)
  playlistInterval = null
  clearInterval(heartbeatInterval)
  heartbeatInterval = null
  clearItemTimer()
  window.removeEventListener('online', updateOnlineStatus)
  window.removeEventListener('offline', updateOnlineStatus)
  document.removeEventListener('visibilitychange', onVisibilityChange)
})
</script>

<template>
  <div class="kiosk-container">
    <div v-if="!currentItem" class="placeholder">
      <template v-if="loadState === 'loading'">
        <span class="placeholder-title">Načítám obsah&hellip;</span>
      </template>
      <template v-else-if="loadState === 'error'">
        <span class="placeholder-title">Server není dostupný</span>
        <span class="placeholder-hint">Zkouším se připojit znovu</span>
      </template>
      <template v-else>
        <span class="placeholder-title">Není naplánován žádný obsah</span>
        <span class="placeholder-hint">Obsah přidáte v administraci</span>
      </template>
    </div>

    <transition
      :name="currentItem?.transition || 'fade'"
      mode="out-in"
      @after-leave="onAfterLeave"
    >
      <div v-if="currentItem" :key="currentItem.id" class="media-item">
        <img
          v-if="currentItem.type === 'image'"
          :src="currentItem.url"
          class="media-content"
          alt=""
          @error="onMediaError"
        >
        <video
          v-else
          :src="currentItem.url"
          class="media-content"
          muted
          autoplay
          playsinline
          preload="auto"
          @canplay="onVideoCanPlay"
          @loadedmetadata="onVideoLoadedMetadata"
          @ended="onVideoEnded"
          @error="onMediaError"
        ></video>
      </div>
    </transition>

    <div v-if="isOffline" class="offline-indicator">Offline režim</div>
  </div>
</template>

<style scoped>
.kiosk-container {
  width: 100vw;
  height: 100vh;
  background: black;
  overflow: hidden;
  position: relative;
  /* Also set in index.html so it applies before mount; repeated here so the
     component is correct on its own. */
  cursor: none;
  /* Nothing on the panel is meant to be selected or long-pressed. */
  user-select: none;
  -webkit-user-select: none;
  -webkit-touch-callout: none;
}

.media-item {
  width: 100%;
  height: 100%;
  position: absolute;
  top: 0;
  left: 0;
}

.media-content {
  width: 100%;
  height: 100%;
  object-fit: contain; /* or cover depending on preference */
}

/* Deliberately understated: this sits on a screen in a public atrium, so it
   should read as "nothing scheduled", not as a crashed application. */
.placeholder {
  position: absolute;
  inset: 0;
  display: flex;
  flex-direction: column;
  justify-content: center;
  align-items: center;
  gap: 0.6rem;
  color: #6a6a6a;
  font-family: system-ui, sans-serif;
  text-align: center;
  padding: 2rem;
}

.placeholder-title {
  font-size: 1.6rem;
  font-weight: 300;
  letter-spacing: 0.02em;
}

.placeholder-hint {
  font-size: 0.95rem;
  color: #4a4a4a;
}

.offline-indicator {
  position: absolute;
  bottom: 20px;
  right: 20px;
  background: rgba(255, 0, 0, 0.7);
  color: white;
  padding: 5px 10px;
  border-radius: 4px;
  font-size: 0.8rem;
}

/* Transitions */
.fade-enter-active,
.fade-leave-active {
  transition: opacity 1s ease;
}

.fade-enter-from,
.fade-leave-to {
  opacity: 0;
}

.slide-enter-active,
.slide-leave-active {
  transition: transform 1s ease;
}

.slide-enter-from {
  transform: translateX(100%);
}

.slide-leave-to {
  transform: translateX(-100%);
}

.none-enter-active,
.none-leave-active {
  transition: none;
}
</style>
