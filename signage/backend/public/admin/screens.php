<?php
// backend/public/admin/screens.php
require_once __DIR__ . '/../../lib/app.php';
require_once __DIR__ . '/../../lib/screens.php';

requireAuth();

define('SIGNAGE_ADMIN', true);
$csrf = csrfToken();
$pageTitle = t('screens.title');

// Shown next to every screen so the person configuring a kiosk can copy the
// exact address, not reconstruct it.
$playerBase = (isHttps() ? 'https://' : 'http://') . ($_SERVER['HTTP_HOST'] ?? 'localhost') . '/tv/';
?>
<!DOCTYPE html>
<html lang="<?= htmlspecialchars(currentLocale()) ?>">
<head>
    <?php require __DIR__ . '/_head.php'; ?>
</head>
<body>
    <?php require __DIR__ . '/_nav.php'; ?>

    <main class="page">
        <div class="page-head">
            <div>
                <h1><?= te('screens.title') ?></h1>
                <p class="lead" style="margin:0"><?= te('screens.lead') ?></p>
            </div>
        </div>

        <div id="flash" class="flash"></div>

        <div class="card">
            <form id="createForm" class="inline-form">
                <input type="text" id="newName" placeholder="<?= te('screens.name_ph') ?>"
                       maxlength="255" required>
                <input type="text" id="newSlug" placeholder="<?= te('screens.slug') ?>"
                       pattern="[a-z0-9][a-z0-9-]*" maxlength="64">
                <input type="text" id="newLocation" placeholder="<?= te('screens.location_ph') ?>"
                       maxlength="255">
                <button type="submit" class="btn" id="createBtn"><?= te('screens.add') ?></button>
                <span class="muted"><?= te('screens.slug_hint') ?></span>
            </form>

            <div class="table-wrap">
                <table>
                    <thead>
                        <tr>
                            <th><?= te('screens.col_state') ?></th>
                            <th><?= te('screens.name') ?></th>
                            <th><?= te('screens.col_url') ?></th>
                            <th><?= te('screens.col_content') ?></th>
                            <th><?= te('screens.col_status') ?></th>
                            <th><?= te('screens.col_actions') ?></th>
                        </tr>
                    </thead>
                    <tbody id="screenRows">
                        <tr><td colspan="6" class="muted"><?= te('common.loading') ?></td></tr>
                    </tbody>
                </table>
            </div>
        </div>
    </main>

    <?php require __DIR__ . '/_footer.php'; ?>

    <script>
        const CSRF = document.querySelector('meta[name="csrf-token"]').content;
        const PLAYER_BASE = <?= json_encode($playerBase) ?>;
        const T = <?= jsStrings([
            'screens.enabled', 'screens.disabled', 'screens.default', 'screens.default_hint',
            'screens.make_default', 'screens.published_of', 'screens.confirm_delete',
            'screens.deleted', 'screens.created', 'screens.saved', 'screens.slug_changed',
            'screens.default_set', 'screens.none', 'common.edit', 'common.delete',
            'common.request_failed', 'screens.name', 'screens.slug', 'screens.location',
            'screens.state_running', 'screens.state_stale', 'screens.state_dark',
            'screens.state_never', 'screens.state_tip', 'screens.seen_from',
        ]) ?>;
        const ITEM_FORMS = <?= json_encode(pluralForms('screens.items'), JSON_UNESCAPED_UNICODE) ?>;
        const LOCALE = <?= json_encode(currentLocale()) ?>;

        const flash = document.getElementById('flash');
        const rows = document.getElementById('screenRows');

        const esc = (s) => String(s ?? '').replace(/[&<>"']/g, (c) => (
            { '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c]
        ));

        function pluralCategory(n) {
            if (LOCALE === 'cs') {
                if (n === 1) return 'one';
                if (n >= 2 && n <= 4) return 'few';
                return 'other';
            }
            return n === 1 ? 'one' : 'other';
        }

        function show(message, ok) {
            flash.className = 'flash ' + (ok ? 'flash--ok' : 'flash--err');
            flash.innerHTML = message;
            flash.style.display = 'block';
            window.scrollTo({ top: 0, behavior: 'smooth' });
        }

        async function api(url, options) {
            const res = await fetch(url, options);
            const data = await res.json().catch(() => ({}));
            if (!res.ok) {
                throw new Error(data.hint || data.error
                    || T['common.request_failed'].replace('{0}', res.status));
            }
            return data;
        }

        // The dot is the at-a-glance answer to "is that screen actually on?".
        // The state is computed on the server, because this browser's clock has
        // no bearing on when the screen last reported in.
        function stateCell(s) {
            const label = T['screens.state_' + s.status] || s.status;
            let tip = label + ' — ' + (s.last_seen_label || '');
            if (s.last_seen_ip) {
                tip += ' (' + T['screens.seen_from'].replace('{0}', s.last_seen_ip) + ')';
            }
            tip += '\n\n' + T['screens.state_tip'];

            // For a screen that has never connected the two lines would say the
            // same thing, so show only one.
            const detail = (s.last_seen_label && s.last_seen_label !== label)
                ? '<br><span class="muted">' + esc(s.last_seen_label) + '</span>'
                : '';

            return '<span class="state" title="' + esc(tip) + '">'
                 + '<span class="state__dot state__dot--' + esc(s.status) + '"></span>'
                 + '<span class="state__text">' + esc(label) + detail + '</span>'
                 + '</span>';
        }

        function nameCell(s) {
            let html = '<strong>' + esc(s.name) + '</strong>';
            if (Number(s.is_default)) {
                html += ' <span class="pill pill--ok" title="' + esc(T['screens.default_hint']) + '">'
                      + esc(T['screens.default']) + '</span>';
            }
            if (s.location) {
                html += '<br><span class="muted">' + esc(s.location) + '</span>';
            }
            return html;
        }

        function urlCell(s) {
            const url = PLAYER_BASE + s.slug;
            return '<a href="' + esc(url) + '" target="_blank" rel="noopener"><code>' + esc(url) + '</code></a>';
        }

        function contentCell(s) {
            const total = Number(s.item_count);
            const form = ITEM_FORMS[pluralCategory(total)] || ITEM_FORMS.other;
            let html = esc(form.replace('{0}', total));
            if (total > 0) {
                html += '<br><span class="muted">'
                      + esc(T['screens.published_of'].replace('{0}', Number(s.published_count)))
                      + '</span>';
            }
            return html;
        }

        function actionCell(s) {
            const id = Number(s.id);
            const parts = ['<button class="btn btn--ghost" data-edit="' + id + '">'
                           + esc(T['common.edit']) + '</button>'];
            if (!Number(s.is_default)) {
                parts.push('<button class="btn btn--ghost" data-default="' + id + '">'
                           + esc(T['screens.make_default']) + '</button>');
                parts.push('<button class="btn btn--danger" data-delete="' + id + '" data-name="'
                           + esc(s.name) + '">' + esc(T['common.delete']) + '</button>');
            }
            return '<div class="btn-row">' + parts.join('') + '</div>';
        }

        let screens = [];

        async function load() {
            try {
                const data = await api('/api/screens.php');
                screens = data.screens;

                if (!screens.length) {
                    rows.innerHTML = '<tr><td colspan="6" class="empty">' + esc(T['screens.none']) + '</td></tr>';
                    return;
                }

                rows.innerHTML = screens.map((s) =>
                    '<tr>' +
                    '<td>' + stateCell(s) + '</td>' +
                    '<td>' + nameCell(s) + '</td>' +
                    '<td>' + urlCell(s) + '</td>' +
                    '<td>' + contentCell(s) + '</td>' +
                    '<td>' + (Number(s.enabled)
                        ? '<span class="pill pill--ok">' + esc(T['screens.enabled']) + '</span>'
                        : '<span class="pill pill--warn">' + esc(T['screens.disabled']) + '</span>') + '</td>' +
                    '<td>' + actionCell(s) + '</td>' +
                    '</tr>'
                ).join('');
                wire();
            } catch (err) {
                rows.innerHTML = '<tr><td colspan="6">' + esc(err.message) + '</td></tr>';
            }
        }

        function wire() {
            rows.querySelectorAll('[data-edit]').forEach((btn) => {
                btn.addEventListener('click', async () => {
                    const s = screens.find((x) => Number(x.id) === Number(btn.dataset.edit));
                    if (!s) return;

                    const name = prompt(T['screens.name'], s.name);
                    if (name === null) return;
                    const slug = prompt(T['screens.slug'], s.slug);
                    if (slug === null) return;
                    const location = prompt(T['screens.location'], s.location || '');
                    if (location === null) return;

                    try {
                        const d = await api('/api/screens.php?action=update', {
                            method: 'POST',
                            headers: { 'Content-Type': 'application/json', 'X-CSRF-Token': CSRF },
                            body: JSON.stringify({
                                id: Number(s.id), name, slug, location, enabled: Number(s.enabled),
                            })
                        });
                        // Renaming the address strands the kiosk pointed at the
                        // old one, so say so rather than reporting a plain OK.
                        show(d.slug_changed
                            ? T['screens.slug_changed'].replace('{0}', esc(d.old_slug)).replace('{1}', esc(d.slug))
                            : esc(T['screens.saved']), !d.slug_changed);
                        load();
                    } catch (err) { show(esc(err.message), false); }
                });
            });

            rows.querySelectorAll('[data-default]').forEach((btn) => {
                btn.addEventListener('click', async () => {
                    try {
                        await api('/api/screens.php?action=set-default', {
                            method: 'POST',
                            headers: { 'Content-Type': 'application/json', 'X-CSRF-Token': CSRF },
                            body: JSON.stringify({ id: Number(btn.dataset.default) })
                        });
                        show(esc(T['screens.default_set']), true);
                        load();
                    } catch (err) { show(esc(err.message), false); }
                });
            });

            rows.querySelectorAll('[data-delete]').forEach((btn) => {
                btn.addEventListener('click', async () => {
                    if (!confirm(T['screens.confirm_delete'].replace('{0}', btn.dataset.name))) return;
                    try {
                        const d = await api('/api/screens.php?action=delete', {
                            method: 'POST',
                            headers: { 'Content-Type': 'application/json', 'X-CSRF-Token': CSRF },
                            body: JSON.stringify({ id: Number(btn.dataset.delete) })
                        });
                        show(esc(T['screens.deleted'].replace('{0}', d.items_deleted)), true);
                        load();
                    } catch (err) { show(esc(err.message), false); }
                });
            });
        }

        document.getElementById('createForm').addEventListener('submit', async (e) => {
            e.preventDefault();
            const btn = document.getElementById('createBtn');
            const name = document.getElementById('newName');
            const slug = document.getElementById('newSlug');
            const location = document.getElementById('newLocation');

            btn.disabled = true;
            try {
                const d = await api('/api/screens.php?action=create', {
                    method: 'POST',
                    headers: { 'Content-Type': 'application/json', 'X-CSRF-Token': CSRF },
                    body: JSON.stringify({
                        name: name.value, slug: slug.value, location: location.value, enabled: 1,
                    })
                });
                show(T['screens.created']
                        .replace('{0}', esc(name.value))
                        .replace('{1}', esc(PLAYER_BASE + d.slug)), true);
                name.value = ''; slug.value = ''; location.value = '';
                load();
            } catch (err) {
                show(esc(err.message), false);
            } finally {
                btn.disabled = false;
            }
        });

        load();

        // The dots go stale just by sitting on the page; refresh them so the
        // view is not quietly lying about a screen that dropped a minute ago.
        setInterval(load, 60 * 1000);
    </script>
</body>
</html>
