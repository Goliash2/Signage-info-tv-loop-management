<?php
// backend/public/admin/logs.php
require_once __DIR__ . '/../../lib/app.php';

requireAuth();

define('SIGNAGE_ADMIN', true);
$csrf = csrfToken();
$pageTitle = t('logs.title');

// Action names and failure reasons are stored in English. Hand the browser the
// translated labels rather than duplicating the catalogue there.
$actionLabels = [];
foreach (['login', 'logout', 'upload', 'edit', 'delete', 'change_password',
          'user_create', 'user_reset', 'user_delete', 'user_set_method'] as $a) {
    $actionLabels[$a] = t('action.' . $a);
}
$reasonLabels = [];
foreach (['invalid_credentials', 'rate_limited', 'change_password_bad_current'] as $r) {
    $reasonLabels[$r] = t('reason.' . $r);
}

// The counted line is assembled in the browser, so hand it the raw plural
// templates rather than one rendered example per category.
$totalTemplates = pluralForms('logs.total');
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
                <h1><?= te('logs.title') ?></h1>
                <p class="muted" style="margin:0" id="totalLabel"></p>
            </div>
            <div class="btn-row">
                <button class="btn" data-tab="activity"><?= te('logs.tab_content') ?></button>
                <button class="btn btn--ghost" data-tab="login"><?= te('logs.tab_logins') ?></button>
            </div>
        </div>

        <div class="card">
            <div class="table-wrap">
                <table>
                    <thead id="logHead"></thead>
                    <tbody id="logRows">
                        <tr><td class="muted"><?= te('common.loading') ?></td></tr>
                    </tbody>
                </table>
            </div>

            <div class="form-actions">
                <button class="btn btn--ghost" id="prevBtn"><?= te('logs.prev') ?></button>
                <button class="btn btn--ghost" id="nextBtn"><?= te('logs.next') ?></button>
            </div>
        </div>
    </main>

    <?php require __DIR__ . '/_footer.php'; ?>

    <script>
        const T = <?= jsStrings([
            'common.loading', 'logs.none', 'logs.col_when', 'logs.col_who', 'logs.col_action',
            'logs.col_item', 'logs.col_details', 'logs.col_ip', 'logs.col_user', 'logs.col_result',
            'logs.col_reason', 'logs.deleted_user', 'logs.success', 'logs.failure',
        ]) ?>;
        const ACTIONS = <?= json_encode($actionLabels, JSON_UNESCAPED_UNICODE) ?>;
        const REASONS = <?= json_encode($reasonLabels, JSON_UNESCAPED_UNICODE) ?>;
        const TOTAL_FORMS = <?= json_encode($totalTemplates, JSON_UNESCAPED_UNICODE) ?>;
        const PLURAL_RULE = <?= json_encode(currentLocale()) ?>;

        const esc = (s) => String(s ?? '').replace(/[&<>"']/g, (c) => (
            { '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c]
        ));

        // Mirrors the rule in the language file for the one string the browser
        // has to assemble itself.
        function pluralCategory(n) {
            if (PLURAL_RULE === 'cs') {
                if (n === 1) return 'one';
                if (n >= 2 && n <= 4) return 'few';
                return 'other';
            }
            return n === 1 ? 'one' : 'other';
        }

        let type = 'activity';
        let offset = 0;
        const limit = 50;
        let total = 0;

        const head = document.getElementById('logHead');
        const rows = document.getElementById('logRows');

        function describe(log) {
            const d = log.details || {};
            if (d.title) return esc(d.title);
            if (d.original_name) return esc(d.original_name);
            if (d.username) return esc(d.username) + (d.login_method ? ' (' + esc(d.login_method) + ')' : '');
            if (d.updated_fields) return '<span class="muted">' + esc(d.updated_fields.join(', ')) + '</span>';
            return '';
        }

        function th(...keys) {
            return '<tr>' + keys.map((k) => '<th>' + esc(T[k]) + '</th>').join('') + '</tr>';
        }

        async function load() {
            rows.innerHTML = '<tr><td class="muted">' + esc(T['common.loading']) + '</td></tr>';
            try {
                const res = await fetch('/api/logs.php?type=' + type + '&limit=' + limit + '&offset=' + offset);
                const data = await res.json();
                if (!res.ok) throw new Error(data.hint || data.error || res.status);

                total = data.total;
                const label = document.getElementById('totalLabel');
                if (total) {
                    const form = TOTAL_FORMS[pluralCategory(total)] || TOTAL_FORMS.other;
                    label.textContent = form
                        .replace('{0}', total)
                        .replace('{1}', offset + 1)
                        .replace('{2}', Math.min(offset + limit, total));
                } else {
                    label.textContent = T['logs.none'];
                }

                const empty = (cols) =>
                    '<tr><td colspan="' + cols + '" class="empty">' + esc(T['logs.none']) + '</td></tr>';

                if (type === 'activity') {
                    head.innerHTML = th('logs.col_when', 'logs.col_who', 'logs.col_action',
                                        'logs.col_item', 'logs.col_details', 'logs.col_ip');
                    rows.innerHTML = data.logs.map((l) =>
                        '<tr>' +
                        '<td>' + esc(l.created_at) + '</td>' +
                        '<td>' + esc(l.username || T['logs.deleted_user']) + '</td>' +
                        '<td>' + esc(ACTIONS[l.action] || l.action) + '</td>' +
                        '<td>' + (l.entity_id ? '#' + esc(l.entity_id) : '') + '</td>' +
                        '<td>' + describe(l) + '</td>' +
                        '<td class="muted">' + esc(l.ip_address) + '</td>' +
                        '</tr>'
                    ).join('') || empty(6);
                } else {
                    head.innerHTML = th('logs.col_when', 'logs.col_user', 'logs.col_result',
                                        'logs.col_reason', 'logs.col_ip');
                    rows.innerHTML = data.logs.map((l) =>
                        '<tr>' +
                        '<td>' + esc(l.attempted_at) + '</td>' +
                        '<td>' + esc(l.username) + '</td>' +
                        '<td>' + (Number(l.success)
                            ? '<span class="pill pill--ok">' + esc(T['logs.success']) + '</span>'
                            : '<span class="pill pill--warn">' + esc(T['logs.failure']) + '</span>') + '</td>' +
                        '<td class="muted">' + esc(REASONS[l.failure_reason] || l.failure_reason || '') + '</td>' +
                        '<td class="muted">' + esc(l.ip_address) + '</td>' +
                        '</tr>'
                    ).join('') || empty(5);
                }

                document.getElementById('prevBtn').disabled = offset === 0;
                document.getElementById('nextBtn').disabled = offset + limit >= total;
            } catch (err) {
                rows.innerHTML = '<tr><td>' + esc(err.message) + '</td></tr>';
            }
        }

        document.querySelectorAll('[data-tab]').forEach((btn) => {
            btn.addEventListener('click', () => {
                type = btn.dataset.tab;
                offset = 0;
                document.querySelectorAll('[data-tab]').forEach((b) => {
                    b.className = b.dataset.tab === type ? 'btn' : 'btn btn--ghost';
                });
                load();
            });
        });

        document.getElementById('prevBtn').addEventListener('click', () => {
            offset = Math.max(0, offset - limit);
            load();
        });
        document.getElementById('nextBtn').addEventListener('click', () => {
            if (offset + limit < total) { offset += limit; load(); }
        });

        load();
    </script>
</body>
</html>
