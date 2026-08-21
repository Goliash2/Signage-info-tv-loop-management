<?php
// backend/public/admin/users.php
require_once __DIR__ . '/../../lib/app.php';

requireAuth();

define('SIGNAGE_ADMIN', true);
$csrf = csrfToken();
$pageTitle = t('users.title');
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
                <h1><?= te('users.title') ?></h1>
                <p class="lead" style="margin:0"><?= te('users.lead') ?></p>
            </div>
        </div>

        <div id="ldapNotice" class="flash flash--warn"></div>
        <div id="flash" class="flash"></div>

        <div class="card">
            <form id="createForm" class="inline-form">
                <input type="text" id="newUsername" placeholder="<?= te('users.placeholder') ?>"
                       pattern="[a-zA-Z0-9._-]{3,64}" required>
                <select id="newMethod">
                    <option value="local"><?= te('users.method_local') ?></option>
                    <option value="ldap"><?= te('users.method_ldap') ?></option>
                </select>
                <button type="submit" class="btn" id="createBtn"><?= te('users.create') ?></button>
                <span class="muted" id="createHint"><?= te('users.hint_local') ?></span>
            </form>

            <div class="table-wrap">
                <table>
                    <thead>
                        <tr>
                            <th><?= te('users.col_username') ?></th>
                            <th><?= te('users.col_method') ?></th>
                            <th><?= te('users.col_changed') ?></th>
                            <th><?= te('users.col_status') ?></th>
                            <th><?= te('users.col_actions') ?></th>
                        </tr>
                    </thead>
                    <tbody id="userRows">
                        <tr><td colspan="5" class="muted"><?= te('common.loading') ?></td></tr>
                    </tbody>
                </table>
            </div>
        </div>
    </main>

    <?php require __DIR__ . '/_footer.php'; ?>

    <script>
        const CSRF = document.querySelector('meta[name="csrf-token"]').content;
        const T = <?= jsStrings([
            'users.hint_local', 'users.hint_ldap', 'users.credentials', 'users.created_ldap',
            'users.ldap_unusable', 'users.pill_directory', 'users.pill_local',
            'users.managed_by_dir', 'common.never', 'users.must_change', 'users.active',
            'users.reset', 'users.to_local', 'users.to_directory', 'common.delete',
            'users.confirm_reset', 'users.confirm_to_ldap', 'users.confirm_to_local',
            'users.confirm_delete', 'users.deleted', 'users.method_changed',
            'common.request_failed',
        ]) ?>;

        const flash = document.getElementById('flash');
        const ldapNotice = document.getElementById('ldapNotice');
        const rows = document.getElementById('userRows');
        const methodSelect = document.getElementById('newMethod');
        const createHint = document.getElementById('createHint');

        const esc = (s) => String(s ?? '').replace(/[&<>"']/g, (c) => (
            { '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c]
        ));

        function show(message, ok) {
            flash.className = 'flash ' + (ok ? 'flash--ok' : 'flash--err');
            flash.innerHTML = message;
            flash.style.display = 'block';
            window.scrollTo({ top: 0, behavior: 'smooth' });
        }

        function showCredentials(username, password) {
            show(
                T['users.credentials'].replace('{0}', esc(username)) +
                '<code class="secret">' + esc(password) + '</code>',
                true
            );
        }

        methodSelect.addEventListener('change', () => {
            createHint.textContent = methodSelect.value === 'ldap'
                ? T['users.hint_ldap']
                : T['users.hint_local'];
        });

        async function api(url, options) {
            const res = await fetch(url, options);
            const data = await res.json().catch(() => ({}));
            if (!res.ok) {
                throw new Error(data.hint || data.error
                    || T['common.request_failed'].replace('{0}', res.status));
            }
            return data;
        }

        function methodCell(user) {
            return user.login_method === 'ldap'
                ? '<span class="pill pill--ok">' + esc(T['users.pill_directory']) + '</span>'
                : '<span class="pill">' + esc(T['users.pill_local']) + '</span>';
        }

        function passwordCell(user) {
            if (user.login_method === 'ldap') {
                return '<span class="muted">' + esc(T['users.managed_by_dir']) + '</span>';
            }
            return user.password_changed_at
                ? esc(user.password_changed_at)
                : '<span class="muted">' + esc(T['common.never']) + '</span>';
        }

        function statusCell(user) {
            return Number(user.must_change_password)
                ? '<span class="pill pill--warn">' + esc(T['users.must_change']) + '</span>'
                : '<span class="pill pill--ok">' + esc(T['users.active']) + '</span>';
        }

        function actionCell(user) {
            const id = Number(user.id);
            const parts = [];
            if (user.login_method === 'ldap') {
                parts.push('<button class="btn btn--ghost" data-method="' + id + '" data-to="local">'
                           + esc(T['users.to_local']) + '</button>');
            } else {
                parts.push('<button class="btn btn--ghost" data-reset="' + id + '">'
                           + esc(T['users.reset']) + '</button>');
                parts.push('<button class="btn btn--ghost" data-method="' + id + '" data-to="ldap">'
                           + esc(T['users.to_directory']) + '</button>');
            }
            parts.push('<button class="btn btn--danger" data-delete="' + id + '" data-name="'
                       + esc(user.username) + '">' + esc(T['common.delete']) + '</button>');
            return '<div class="btn-row">' + parts.join('') + '</div>';
        }

        async function load() {
            try {
                const data = await api('/api/users.php');

                if (data.ldap && !data.ldap.available && data.ldap.reason) {
                    ldapNotice.innerHTML = T['users.ldap_unusable'].replace('{0}', esc(data.ldap.reason));
                    ldapNotice.style.display = 'block';
                } else {
                    ldapNotice.style.display = 'none';
                }

                rows.innerHTML = data.users.map((u) =>
                    '<tr>' +
                    '<td>' + esc(u.username) + '</td>' +
                    '<td>' + methodCell(u) + '</td>' +
                    '<td>' + passwordCell(u) + '</td>' +
                    '<td>' + statusCell(u) + '</td>' +
                    '<td>' + actionCell(u) + '</td>' +
                    '</tr>'
                ).join('');
                wire();
            } catch (err) {
                rows.innerHTML = '<tr><td colspan="5">' + esc(err.message) + '</td></tr>';
            }
        }

        function wire() {
            rows.querySelectorAll('[data-reset]').forEach((btn) => {
                btn.addEventListener('click', async () => {
                    if (!confirm(T['users.confirm_reset'])) return;
                    try {
                        const d = await api('/api/users.php?action=reset', {
                            method: 'POST',
                            headers: { 'Content-Type': 'application/json', 'X-CSRF-Token': CSRF },
                            body: JSON.stringify({ id: Number(btn.dataset.reset) })
                        });
                        showCredentials(d.username, d.password);
                        load();
                    } catch (err) { show(esc(err.message), false); }
                });
            });

            rows.querySelectorAll('[data-method]').forEach((btn) => {
                btn.addEventListener('click', async () => {
                    const to = btn.dataset.to;
                    const warning = to === 'ldap'
                        ? T['users.confirm_to_ldap']
                        : T['users.confirm_to_local'];
                    if (!confirm(warning)) return;
                    try {
                        const d = await api('/api/users.php?action=set-method', {
                            method: 'POST',
                            headers: { 'Content-Type': 'application/json', 'X-CSRF-Token': CSRF },
                            body: JSON.stringify({ id: Number(btn.dataset.method), login_method: to })
                        });
                        if (d.password) {
                            showCredentials(d.username, d.password);
                        } else {
                            show(esc(d.message || T['users.method_changed']), true);
                        }
                        load();
                    } catch (err) { show(esc(err.message), false); }
                });
            });

            rows.querySelectorAll('[data-delete]').forEach((btn) => {
                btn.addEventListener('click', async () => {
                    if (!confirm(T['users.confirm_delete'].replace('{0}', btn.dataset.name))) return;
                    try {
                        await api('/api/users.php?action=delete', {
                            method: 'POST',
                            headers: { 'Content-Type': 'application/json', 'X-CSRF-Token': CSRF },
                            body: JSON.stringify({ id: Number(btn.dataset.delete) })
                        });
                        show(T['users.deleted'], true);
                        load();
                    } catch (err) { show(esc(err.message), false); }
                });
            });
        }

        document.getElementById('createForm').addEventListener('submit', async (e) => {
            e.preventDefault();
            const btn = document.getElementById('createBtn');
            const input = document.getElementById('newUsername');
            btn.disabled = true;
            try {
                const d = await api('/api/users.php?action=create', {
                    method: 'POST',
                    headers: { 'Content-Type': 'application/json', 'X-CSRF-Token': CSRF },
                    body: JSON.stringify({ username: input.value, login_method: methodSelect.value })
                });
                if (d.password) {
                    showCredentials(d.username, d.password);
                } else {
                    show(T['users.created_ldap'].replace('{0}', esc(d.username)), true);
                }
                input.value = '';
                load();
            } catch (err) {
                show(esc(err.message), false);
            } finally {
                btn.disabled = false;
            }
        });

        load();
    </script>
</body>
</html>
