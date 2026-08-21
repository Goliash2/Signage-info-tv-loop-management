#!/bin/bash
#
# install-kiosk.sh
# --------------------------------------------------------------------------
# Jednorázová instalace kiosku, který na celou obrazovku zobrazuje přehrávač
# tohoto projektu (/tv). Spouští se JAKO ROOT na čerstvě nainstalovaném
# Debianu 12/13 (minimal, bez desktop prostředí).
#
# Před spuštěním nastav KIOSK_URL v sekci CONFIG níž na adresu své instalace.
#
#   sudo bash install-kiosk.sh
#
# Skript je idempotentní - lze ho bezpečně spustit znovu (např. po úpravě
# CONFIG sekce), existující konfigurace se přepíší.
# --------------------------------------------------------------------------

# --------------------------------------------------------------------------
# Pojistka: pokud byl skript spuštěn pod 'sh' (dash) místo 'bash',
# přepni se na bash. Bez toho spadne na bash-only konstrukcích ([[ ]], EUID).
# --------------------------------------------------------------------------
if [ -z "${BASH_VERSION:-}" ]; then
  echo "Skript byl spuštěn pod jiným shellem než bash - přepínám na bash..." >&2
  exec /bin/bash "$0" "$@"
fi

set -euo pipefail

# ============================================================================
#  CONFIG - TOHLE JE HLAVNÍ MÍSTO K ÚPRAVĚ
# ============================================================================

# URL, která se má zobrazovat na TV (marketingová stránka s upoutávkami)
KIOSK_URL="https://signage.example.org/tv"

# Systémový uživatel, pod kterým poběží prohlížeč (vytvoří se automaticky)
KIOSK_USER="kiosk"

# Port pro Chrome DevTools Protocol - používá ho watchdog ke kontrole,
# že prohlížeč skutečně žije a odpovídá. Měň jen pokud koliduje s něčím jiným.
CDP_PORT="9222"

# Jak často (v minutách) watchdog kontroluje, že stránka odpovídá
WATCHDOG_INTERVAL_MIN="1"

# Timeout (v sekundách) na odpověď od Chromia, než to watchdog vyhodnotí jako zaseknuté
WATCHDOG_TIMEOUT_SEC="5"

# Čas pravidelného "tvrdého" restartu prohlížeče (prevence memory leaků).
# Formát je systemd OnCalendar, výchozí = každý den ve 3:00 ráno.
NIGHTLY_RESTART_TIME="*-*-* 03:00:00"

# --- APT repozitáře ---------------------------------------------------------
# Debian mirror, ze kterého se stahují balíčky.
# Výchozí je globální CDN - funguje odkudkoliv. Lokální mirror bývá rychlejší:
#   https://ftp.cz.debian.org/debian   (CZ alias)
#   https://ftp.sh.cvut.cz/debian      (Silicon Hill, Praha)
DEBIAN_MIRROR="https://deb.debian.org/debian"

# Má skript sám nastavit APT repozitáře? Nastav na "no", pokud si sources.list
# spravuješ ručně nebo máš firemní proxy/repo.
CONFIGURE_APT_SOURCES="yes"

# --- Kurzor myši ------------------------------------------------------------
# Skrýt kurzor myši? Cage sám o sobě kurzor vykresluje uprostřed obrazovky
# i když není připojená žádná myš, a CSS 'cursor: none' na něj nezabere,
# dokud kurzor poprvé nevstoupí do okna prohlížeče.
# "yes" = nainstaluje se plně průhledný kurzorový motiv.
HIDE_CURSOR="yes"

# Postrčit kurzor po startu? Dokud kurzor poprvé nevstoupí do okna prohlížeče,
# kreslí ho kompozitor a CSS 'cursor: none' na něj nemá vliv. Tohle po načtení
# stránky syntetizuje pohyb myši přes /dev/uinput (ydotool), čímž se kurzor
# dostane "dovnitř" stránky a CSS pravidlo se uplatní.
# Zároveň ho odsune do pravého dolního rohu.
CURSOR_NUDGE="yes"

# Za jak dlouho po startu prohlížeče kurzor postrčit (sekundy).
# Musí být delší než načtení stránky.
CURSOR_NUDGE_DELAY="12"

# ============================================================================
#  Od tohoto místa dolů obvykle není potřeba nic měnit
# ============================================================================

if [ "$(id -u)" -ne 0 ]; then
  echo "Tento skript musí běžet jako root (použij: sudo bash install-kiosk.sh)" >&2
  exit 1
fi

# ----------------------------------------------------------------------------
#  Nastavení APT repozitářů
# ----------------------------------------------------------------------------
if [ "${CONFIGURE_APT_SOURCES}" = "yes" ]; then
  echo "==> Nastavuji APT repozitáře (mirror: ${DEBIAN_MIRROR})..."

  # Zjisti distribuci a codename (bookworm / trixie / ...)
  if [ ! -r /etc/os-release ]; then
    echo "CHYBA: /etc/os-release nenalezen, nelze rozpoznat distribuci." >&2
    exit 1
  fi
  . /etc/os-release
  DIST_ID="${ID:-unknown}"
  CODENAME="${VERSION_CODENAME:-}"

  if [ "${DIST_ID}" != "debian" ]; then
    echo "UPOZORNĚNÍ: Detekována distribuce '${DIST_ID}', ne Debian." >&2
    echo "  Tato část skriptu je psaná pro Debian. Na Ubuntu je navíc balíček" >&2
    echo "  'chromium' jen přechodový obal na snap - doporučuji Debian." >&2
    echo "  Pokud chceš pokračovat, nastav CONFIGURE_APT_SOURCES=\"no\" a" >&2
    echo "  nakonfiguruj si repozitáře ručně." >&2
    exit 1
  fi

  if [ -z "${CODENAME}" ]; then
    echo "CHYBA: nepodařilo se zjistit VERSION_CODENAME z /etc/os-release." >&2
    exit 1
  fi

  echo "    Detekováno: Debian ${VERSION_ID:-?} (${CODENAME})"

  # HTTPS vyžaduje CA certifikáty. Na holé minimal instalaci nemusí být.
  # Pokud chybí, dočasně shodíme mirror na http (balíčky jsou stejně podepsané
  # GPG klíčem, takže integrita zůstává zaručena) a https vrátíme na konci.
  MIRROR_TO_USE="${DEBIAN_MIRROR}"
  DOWNGRADED_TO_HTTP="no"
  if [ ! -s /etc/ssl/certs/ca-certificates.crt ]; then
    MIRROR_TO_USE="$(echo "${DEBIAN_MIRROR}" | sed 's|^https://|http://|')"
    DOWNGRADED_TO_HTTP="yes"
    echo "    CA certifikáty zatím nejsou k dispozici - používám dočasně HTTP."
  fi

  # Záloha původní konfigurace (jen při prvním běhu, ať si nepřepíšeme zálohu)
  if [ -f /etc/apt/sources.list ] && [ ! -f /etc/apt/sources.list.kiosk-bak ]; then
    cp /etc/apt/sources.list /etc/apt/sources.list.kiosk-bak
    echo "    Původní sources.list zazálohován do /etc/apt/sources.list.kiosk-bak"
  fi

  # Zakomentuj CD-ROM záznamy - ty způsobují, že si apt říká o vložení disku
  if [ -f /etc/apt/sources.list ]; then
    sed -i 's|^\(deb cdrom:\)|# \1|' /etc/apt/sources.list
  fi

  # Zapiš repozitáře v deb822 formátu (podporováno od Debianu 11 výš)
  mkdir -p /etc/apt/sources.list.d
  cat > /etc/apt/sources.list.d/kiosk-debian.sources <<EOF
Types: deb
URIs: ${MIRROR_TO_USE}
Suites: ${CODENAME} ${CODENAME}-updates
Components: main contrib non-free non-free-firmware
Signed-By: /usr/share/keyrings/debian-archive-keyring.gpg

Types: deb
URIs: https://security.debian.org/debian-security
Suites: ${CODENAME}-security
Components: main contrib non-free non-free-firmware
Signed-By: /usr/share/keyrings/debian-archive-keyring.gpg

Types: deb
URIs: ${MIRROR_TO_USE}
Suites: ${CODENAME}-backports
Components: main contrib non-free non-free-firmware
Signed-By: /usr/share/keyrings/debian-archive-keyring.gpg
EOF

  echo "    Repozitáře zapsány do /etc/apt/sources.list.d/kiosk-debian.sources"
  echo "    Komponenty: main contrib non-free non-free-firmware"
  echo "    (non-free-firmware je potřeba pro firmware grafiky - jinak hrozí"
  echo "     černá obrazovka nebo softwarové vykreslování)"
fi

echo "==> Instaluji balíčky (chromium, cage, curl, watchdog)..."
export DEBIAN_FRONTEND=noninteractive
apt-get update
apt-get install -y --no-install-recommends \
  chromium \
  cage \
  seatd \
  dbus \
  xwayland \
  x11-apps \
  libgl1-mesa-dri \
  curl \
  watchdog \
  fonts-liberation \
  ca-certificates \
  firmware-misc-nonfree \
  firmware-linux-free \
  || {
    echo "" >&2
    echo "CHYBA: instalace balíčků selhala." >&2
    echo "Zkontroluj konektivitu a dostupnost mirroru:" >&2
    echo "  curl -I ${DEBIAN_MIRROR}/dists/${CODENAME:-trixie}/Release" >&2
    echo "Pokud mirror neodpovídá, změň DEBIAN_MIRROR v CONFIG sekci na" >&2
    echo "  https://deb.debian.org/debian" >&2
    exit 1
  }

if [ "${CURSOR_NUDGE}" = "yes" ]; then
  echo "==> Instaluji ydotool (nepovinné, pro postrčení kurzoru)..."
  # ydotool byl v roce 2024 vyhozen z Debian testing a do trixie se vrátil
  # jen přes backports. V bookwormu je v main, ale ve staré verzi 0.1.8.
  # Proto zkoušíme nejdřív backports, pak main, a když nic - jen varujeme.
  YDOTOOL_OK="no"
  if apt-get install -y --no-install-recommends \
       -t "${CODENAME:-trixie}-backports" ydotool >/dev/null 2>&1; then
    YDOTOOL_OK="yes"
    echo "    ydotool nainstalován z ${CODENAME}-backports."
  elif apt-get install -y --no-install-recommends ydotool >/dev/null 2>&1; then
    YDOTOOL_OK="yes"
    echo "    ydotool nainstalován z main."
  else
    echo "    VAROVÁNÍ: ydotool se nepodařilo nainstalovat." >&2
    echo "    Postrčení kurzoru bude vypnuto. Kurzor by měl přesto zůstat" >&2
    echo "    neviditelný díky průhlednému motivu (HIDE_CURSOR)." >&2
    CURSOR_NUDGE="no"
  fi

  # Ve verzi 0.1.x je démon v samostatném balíčku 'ydotoold'
  if [ "${YDOTOOL_OK}" = "yes" ] && ! command -v ydotoold >/dev/null 2>&1; then
    apt-get install -y --no-install-recommends ydotoold >/dev/null 2>&1 || true
  fi
fi

# Pokud jsme kvůli chybějícím certifikátům jeli po HTTP, vrať se na HTTPS
if [ "${CONFIGURE_APT_SOURCES}" = "yes" ] && [ "${DOWNGRADED_TO_HTTP:-no}" = "yes" ]; then
  echo "==> CA certifikáty nainstalovány - přepínám mirror zpět na HTTPS..."
  sed -i "s|^URIs: ${MIRROR_TO_USE}$|URIs: ${DEBIAN_MIRROR}|" \
    /etc/apt/sources.list.d/kiosk-debian.sources
  apt-get update -qq
fi

echo "==> Vytvářím uživatele '${KIOSK_USER}'..."

# Skupiny, do kterých uživatele přidáme POKUD na daném systému existují.
# Na Debianu s systemd nejsou nutné (logind přiděluje ACL na GPU a vstupní
# zařízení dynamicky aktivní session), ale neuškodí a pomůžou při použití
# seatd backendu místo logind.
#   video / input  - existují na Debianu standardně
#   seat / _seatd  - konvence Gentoo/Void/Alpine, na Debianu NEexistují
CANDIDATE_GROUPS="video input render seat _seatd"

EXISTING_GROUPS=""
for g in ${CANDIDATE_GROUPS}; do
  if getent group "${g}" >/dev/null 2>&1; then
    if [ -z "${EXISTING_GROUPS}" ]; then
      EXISTING_GROUPS="${g}"
    else
      EXISTING_GROUPS="${EXISTING_GROUPS},${g}"
    fi
  fi
done
echo "    Skupiny nalezené na tomto systému: ${EXISTING_GROUPS:-(žádné)}"

if ! id -u "${KIOSK_USER}" >/dev/null 2>&1; then
  if [ -n "${EXISTING_GROUPS}" ]; then
    useradd -m -s /bin/bash -G "${EXISTING_GROUPS}" "${KIOSK_USER}"
  else
    useradd -m -s /bin/bash "${KIOSK_USER}"
  fi
  echo "    Uživatel '${KIOSK_USER}' vytvořen."
else
  if [ -n "${EXISTING_GROUPS}" ]; then
    usermod -aG "${EXISTING_GROUPS}" "${KIOSK_USER}"
  fi
  echo "    Uživatel '${KIOSK_USER}' už existoval - skupiny aktualizovány."
fi

# Uzamkni heslo - přihlašování probíhá výhradně přes systemd unit, ne interaktivně
passwd -l "${KIOSK_USER}" >/dev/null 2>&1 || true

echo "==> Zapisuji konfiguraci do /etc/kiosk/kiosk.conf..."
mkdir -p /etc/kiosk
cat > /etc/kiosk/kiosk.conf <<EOF
# Konfigurace kiosku. Po úpravě této hodnoty stačí spustit:
#   systemctl restart kiosk.service
KIOSK_URL="${KIOSK_URL}"
CDP_PORT="${CDP_PORT}"
WATCHDOG_TIMEOUT_SEC="${WATCHDOG_TIMEOUT_SEC}"
CURSOR_NUDGE="${CURSOR_NUDGE}"
CURSOR_NUDGE_DELAY="${CURSOR_NUDGE_DELAY}"
YDOTOOL_SOCKET="/run/ydotoold/socket"
EOF

echo "==> Vytvářím spouštěcí wrapper /usr/local/bin/kiosk-browser.sh..."
cat > /usr/local/bin/kiosk-browser.sh <<'EOF'
#!/bin/bash
set -e
source /etc/kiosk/kiosk.conf

# Postrčení kurzoru: na Waylandu si klient myš posunout nesmí, musí se to udělat
# o úroveň níž přes /dev/uinput. Až tenhle pohyb vyvolá pointer.enter event,
# díky kterému začne platit CSS 'cursor: none' na stránce.
if [ "${CURSOR_NUDGE:-no}" = "yes" ]; then
  (
    sleep "${CURSOR_NUDGE_DELAY:-12}"
    export YDOTOOL_SOCKET="${YDOTOOL_SOCKET:-/run/ydotoold/socket}"
    # Syntaxe se mezi ydotool 0.1.x a 1.x liší, zkusíme obě.
    nudge() {
      ydotool mousemove -x "$1" -y "$2" 2>/dev/null \
        || ydotool mousemove -- "$1" "$2" 2>/dev/null \
        || true
    }
    # První pohyb jen "probudí" pointer focus, druhý odsune kurzor do rohu.
    nudge 20 20
    sleep 0.3
    nudge 9999 9999
  ) &
fi

exec chromium \
  --kiosk "${KIOSK_URL}" \
  --noerrdialogs \
  --disable-infobars \
  --no-first-run \
  --incognito \
  --disable-session-crashed-bubble \
  --disable-translate \
  --overscroll-history-navigation=0 \
  --check-for-update-interval=31536000 \
  --remote-debugging-port="${CDP_PORT}" \
  --disable-pinch \
  --disable-dev-tools \
  --enable-features=OverlayScrollbar \
  --ozone-platform=wayland
EOF
chmod +x /usr/local/bin/kiosk-browser.sh

if [ "${HIDE_CURSOR}" = "yes" ]; then
  echo "==> Vytvářím průhledný kurzorový motiv 'blank'..."

  BLANK_THEME_DIR="/usr/share/icons/blank"
  mkdir -p "${BLANK_THEME_DIR}/cursors"
  TMP_CUR="$(mktemp -d)"

  # 1x1 plně průhledný PNG (base64, aby skript nepotřeboval ImageMagick)
  base64 -d > "${TMP_CUR}/transparent.png" <<'EOF'
iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mP8z8BQDwAEhQGAhKmMIQAAAABJRU5ErkJggg==
EOF

  # Konfigurák pro xcursorgen: <velikost> <xhot> <yhot> <soubor>
  echo "1 0 0 ${TMP_CUR}/transparent.png" > "${TMP_CUR}/blank.cursor"

  if xcursorgen "${TMP_CUR}/blank.cursor" "${BLANK_THEME_DIR}/cursors/left_ptr" 2>/dev/null; then
    # Nasymlinkuj všechny běžné názvy kurzorů na ten prázdný, ať se nikde
    # neobjeví fallback na výchozí motiv (např. při najetí na odkaz nebo text)
    for name in default arrow top_left_arrow pointer hand hand1 hand2 \
                xterm text ibeam crosshair watch wait progress left_ptr_watch \
                grab grabbing move fleur not-allowed no-drop help question_arrow \
                sb_h_double_arrow sb_v_double_arrow col-resize row-resize \
                n-resize s-resize e-resize w-resize ne-resize nw-resize \
                se-resize sw-resize ew-resize ns-resize nesw-resize nwse-resize; do
      ln -sf left_ptr "${BLANK_THEME_DIR}/cursors/${name}"
    done

    cat > "${BLANK_THEME_DIR}/index.theme" <<'EOF'
[Icon Theme]
Name=blank
Comment=Fully transparent cursor theme for kiosk displays
EOF

    echo "    Motiv 'blank' nainstalován do ${BLANK_THEME_DIR}"
    CURSOR_ENV="Environment=XCURSOR_THEME=blank
Environment=XCURSOR_SIZE=1
Environment=XCURSOR_PATH=/usr/share/icons"
  else
    echo "    VAROVÁNÍ: xcursorgen selhal - kurzor zůstane viditelný." >&2
    echo "    Zkontroluj, že je nainstalovaný balíček x11-apps." >&2
    CURSOR_ENV=""
  fi
  rm -rf "${TMP_CUR}"
else
  CURSOR_ENV=""
fi

if [ "${CURSOR_NUDGE}" = "yes" ] && command -v ydotoold >/dev/null 2>&1; then
  echo "==> Nastavuji ydotoold (démon pro syntetický pohyb myši)..."

  YDOTOOLD_BIN="$(command -v ydotoold)"
  # ydotoold drží trvalé virtuální vstupní zařízení. Bez démona by se zařízení
  # vytvářelo až při každém volání a kompozitor by ho přes udev nestihl
  # zaregistrovat dřív, než by událost odešla.
  KIOSK_UID="$(id -u "${KIOSK_USER}")"
  KIOSK_GID="$(id -g "${KIOSK_USER}")"

  cat > /etc/systemd/system/ydotoold.service <<EOF
[Unit]
Description=ydotoold - drzi virtualni vstupni zarizeni pro ydotool
After=systemd-udev-settle.service

[Service]
Type=simple
ExecStartPre=/bin/mkdir -p /run/ydotoold
ExecStart=${YDOTOOLD_BIN} --socket-path=/run/ydotoold/socket --socket-own=${KIOSK_UID}:${KIOSK_GID}
Restart=always
RestartSec=3

[Install]
WantedBy=multi-user.target
EOF

  # uinput modul musí být načtený už při bootu
  echo "uinput" > /etc/modules-load.d/kiosk-uinput.conf
  modprobe uinput 2>/dev/null || true

  systemctl enable ydotoold.service >/dev/null 2>&1 || true
  echo "    ydotoold nakonfigurován (socket: /run/ydotoold/socket)"
else
  if [ "${CURSOR_NUDGE}" = "yes" ]; then
    echo "==> ydotoold není k dispozici - postrčení kurzoru se vypíná."
    CURSOR_NUDGE="no"
  fi
fi

# kiosk.conf se zapisoval dřív, než se vyjasnilo, jestli je ydotool dostupný.
# Srovnej v něm výslednou hodnotu.
sed -i "s|^CURSOR_NUDGE=.*|CURSOR_NUDGE=\"${CURSOR_NUDGE}\"|" /etc/kiosk/kiosk.conf

echo "==> Vytvářím PAM stack /etc/pam.d/kiosk..."
# Cage potřebuje regulérní logind session. Debianí /etc/pam.d/login je psaný pro
# interaktivní přihlášení (pam_nologin, pam_lastlog, pam_motd...) a pro tenhle
# účel se nehodí. Upstream cage doporučuje vlastní minimální PAM stack.
cat > /etc/pam.d/kiosk <<'EOF'
auth           required        pam_unix.so nullok
account        required        pam_unix.so
session        required        pam_unix.so
session        required        pam_systemd.so
EOF

echo "==> Vytvářím systemd službu kiosk.service (běží místo login promptu na tty1)..."
cat > /etc/systemd/system/kiosk.service <<EOF
[Unit]
Description=Kiosk browser session (cage + chromium)
# Startuj až jsou povolena přihlášení
After=systemd-user-sessions.service
# D-Bus a logind jsou pro cage povinné - bez nich neseženeme seat a cage skončí
Wants=dbus.socket systemd-logind.service
After=dbus.socket systemd-logind.service
Wants=network-online.target
After=network-online.target
# ydotoold poskytuje virtuální myš pro postrčení kurzoru (volitelné)
Wants=ydotoold.service
After=ydotoold.service
# Na systému bez virtuálních konzolí nestartuj
ConditionPathExists=/dev/tty0
# Nahraď getty na tty1, přihlašujeme se automaticky
Conflicts=getty@tty1.service
After=getty@tty1.service

[Service]
Type=simple
User=${KIOSK_USER}
# Vlastní PAM stack - vytvoří logind session, ta zajistí XDG_RUNTIME_DIR
# i ACL na /dev/dri/* a vstupní zařízení. XDG_RUNTIME_DIR proto NEnastavujeme
# ručně, o to se stará pam_systemd.
PAMName=kiosk
# Potřebujeme virtuální terminál
TTYPath=/dev/tty1
TTYReset=yes
TTYVHangup=yes
TTYVTDisallocate=yes
# Selhat hlasitě, pokud terminál neovládáme (lepší než tichá černá obrazovka)
StandardInput=tty-fail
StandardOutput=journal
StandardError=journal
# Zaznamenat do utmp, protože nahrazujeme getty
UtmpIdentifier=tty1
UtmpMode=user
${CURSOR_ENV}
ExecStart=/usr/bin/cage -s -- /usr/local/bin/kiosk-browser.sh
# Přepni zobrazovanou konzoli na tty1, ať je kiosk skutečně vidět
ExecStartPost=+/usr/bin/chvt 1
Restart=always
RestartSec=3
# Nezablokuj službu po několika rychlých restartech
StartLimitIntervalSec=0

[Install]
WantedBy=multi-user.target
EOF

echo "==> Vypínám getty na tty1 (nahrazuje ho kiosk.service)..."
systemctl disable getty@tty1.service 2>/dev/null || true

echo "==> Kontroluji správu seatů..."
# Na Debianu se systemd je primární backend systemd-logind - session vytváří
# samotný kiosk.service (PAMName=login + TTYPath), takže seatd není potřeba.
# Necháváme ho jako záložní backend, ale selhání není fatální.
if systemctl list-unit-files seatd.service >/dev/null 2>&1; then
  if systemctl enable --now seatd.service >/dev/null 2>&1; then
    echo "    seatd povolen jako záložní backend."
  else
    echo "    seatd se nepodařilo spustit - nevadí, použije se systemd-logind."
  fi
else
  echo "    seatd.service není k dispozici - použije se systemd-logind."
fi

echo "==> Vytvářím watchdog skript pro kontrolu zaseknuté stránky..."
cat > /usr/local/bin/kiosk-watchdog.sh <<'EOF'
#!/bin/bash
source /etc/kiosk/kiosk.conf

if ! curl -s -m "${WATCHDOG_TIMEOUT_SEC:-5}" "http://localhost:${CDP_PORT:-9222}/json/version" >/dev/null 2>&1; then
  logger -t kiosk-watchdog "Chromium DevTools port neodpovida - restartuji kiosk.service"
  systemctl restart kiosk.service
fi
EOF
chmod +x /usr/local/bin/kiosk-watchdog.sh

cat > /etc/systemd/system/kiosk-watchdog.service <<'EOF'
[Unit]
Description=Kiosk watchdog - kontrola, ze prohlizec odpovida

[Service]
Type=oneshot
ExecStart=/usr/local/bin/kiosk-watchdog.sh
EOF

cat > /etc/systemd/system/kiosk-watchdog.timer <<EOF
[Unit]
Description=Spousti kiosk-watchdog kazdych ${WATCHDOG_INTERVAL_MIN} min

[Timer]
OnBootSec=2min
OnUnitActiveSec=${WATCHDOG_INTERVAL_MIN}min
AccuracySec=10s

[Install]
WantedBy=timers.target
EOF

echo "==> Vytvářím noční preventivní restart prohlížeče (${NIGHTLY_RESTART_TIME})..."
cat > /etc/systemd/system/kiosk-nightly-restart.service <<'EOF'
[Unit]
Description=Preventivni nocni restart kiosk prohlizece (proti memory leakum)

[Service]
Type=oneshot
ExecStart=/bin/systemctl restart kiosk.service
EOF

cat > /etc/systemd/system/kiosk-nightly-restart.timer <<EOF
[Unit]
Description=Spousti kiosk-nightly-restart

[Timer]
OnCalendar=${NIGHTLY_RESTART_TIME}
Persistent=true

[Install]
WantedBy=timers.target
EOF

echo "==> Konfiguruji hardwarový watchdog (pokud je k dispozici /dev/watchdog)..."
if [ -e /dev/watchdog ]; then
  cat > /etc/watchdog.conf <<'EOF'
watchdog-device = /dev/watchdog
max-load-1 = 24
EOF
  systemctl enable --now watchdog.service
  echo "    Hardwarový watchdog nalezen a povolen."
else
  echo "    /dev/watchdog nenalezen - hardwarová vrstva ochrany přeskočena."
  echo "    (Nevadí, softwarové vrstvy watchdogu fungují nezávisle na tom.)"
fi

echo "==> Vytvářím diagnostický nástroj /usr/local/bin/kiosk-diag..."
cat > /usr/local/bin/kiosk-diag <<'EOF'
#!/bin/bash
# Diagnostika kiosku - spusť jako: sudo kiosk-diag
source /etc/kiosk/kiosk.conf 2>/dev/null || true

echo "===== 1. Stav služby ====="
systemctl is-enabled kiosk.service 2>&1
systemctl status kiosk.service --no-pager -l | head -20

echo ""
echo "===== 2. Posledních 40 řádků logu ====="
journalctl -u kiosk.service -b --no-pager -n 40

echo ""
echo "===== 3. Klíčové závislosti ====="
for p in chromium cage dbus-daemon Xwayland chvt; do
  if command -v "$p" >/dev/null 2>&1; then
    echo "  OK       $p -> $(command -v $p)"
  else
    echo "  CHYBÍ    $p"
  fi
done

echo ""
echo "===== 4. logind session a seat ====="
loginctl list-sessions --no-legend 2>/dev/null || echo "  loginctl nedostupný"
echo "--- seaty ---"
loginctl list-seats --no-legend 2>/dev/null || echo "  žádné seaty"

echo ""
echo "===== 5. Grafická zařízení ====="
if [ -d /dev/dri ]; then
  ls -l /dev/dri/
else
  echo "  /dev/dri NEEXISTUJE - chybí ovladač grafiky (KMS)!"
fi
echo "--- načtené grafické moduly ---"
lsmod 2>/dev/null | grep -E '^(i915|amdgpu|radeon|nouveau|virtio_gpu|vmwgfx)' || echo "  žádný KMS modul nenalezen"

echo ""
echo "===== 6. Chybějící firmware podle jádra ====="
journalctl -b --no-pager 2>/dev/null | grep -i 'firmware.*failed\|Direct firmware load.*failed' | head -10 \
  || echo "  žádné chyby firmware"

echo ""
echo "===== 7. Odpovídá Chromium na DevTools portu? ====="
if curl -s -m 3 "http://localhost:${CDP_PORT:-9222}/json/version" 2>/dev/null; then
  echo ""
  echo "  -> Chromium běží a odpovídá."
else
  echo "  -> Chromium NEodpovídá na portu ${CDP_PORT:-9222}."
fi

echo ""
echo "===== 9. Kurzor ====="
if [ -f /usr/share/icons/blank/cursors/left_ptr ]; then
  echo "  OK       pruhledny motiv 'blank' nainstalovan"
else
  echo "  CHYBI    motiv 'blank' - kurzor bude videt"
fi
echo "--- promenne prostredi v unitu ---"
systemctl show kiosk.service -p Environment --no-pager
echo "--- ydotoold ---"
systemctl is-active ydotoold.service 2>&1
ls -l /run/ydotoold/socket 2>/dev/null || echo "  socket neexistuje"
lsmod 2>/dev/null | grep -q '^uinput' && echo "  uinput modul nacten" || echo "  uinput modul NENI nacten"

echo ""
echo "===== 8. Konfigurace ====="
echo "  URL: ${KIOSK_URL:-(nenastaveno)}"
EOF
chmod +x /usr/local/bin/kiosk-diag
systemctl daemon-reload
systemctl enable kiosk.service
systemctl enable kiosk-watchdog.timer
systemctl enable kiosk-nightly-restart.timer
systemctl start kiosk-watchdog.timer
systemctl start kiosk-nightly-restart.timer

echo ""
echo "============================================================================"
echo " HOTOVO"
echo "============================================================================"
echo " Zobrazovaná URL:        ${KIOSK_URL}"
echo " Konfigurace:            /etc/kiosk/kiosk.conf"
echo " Noční restart v:        ${NIGHTLY_RESTART_TIME}"
echo " Watchdog interval:      každou ${WATCHDOG_INTERVAL_MIN} min"
echo ""
echo " NEZAPOMEŇ:"
echo " 1) V BIOS/UEFI nastavit 'Restore on AC Power Loss' / 'Power On' -"
echo "    tohle skript udělat nemůže, je to mimo OS."
echo " 2) Restartuj stroj (reboot), aby se kiosk.service spustil na tty1:"
echo "      reboot"
echo "============================================================================"
