<?php
// backend/public/admin/login.php
require_once __DIR__ . '/../../lib/app.php';

// Already signed in? Skip straight through.
if (!empty($_SESSION['auth'])) {
    header('Location: ' . (!empty($_SESSION['must_change_password'])
        ? '/admin/change-password.php'
        : '/admin/dashboard.php'));
    exit;
}

define('SIGNAGE_ADMIN', true);
$csrf = csrfToken();
$pageTitle = t('login.title');
$showTabs = false;
?>
<!DOCTYPE html>
<html lang="<?= htmlspecialchars(currentLocale()) ?>">
<head>
    <?php require __DIR__ . '/_head.php'; ?>
</head>
<body>
    <?php require __DIR__ . '/_nav.php'; ?>

    <main class="page page--narrow">
        <div class="card login-card">
            <h1><?= te('login.heading') ?></h1>

            <div id="error" class="flash flash--err"></div>
            <div id="slowWarning" class="flash flash--warn"></div>

            <form id="loginForm">
                <div class="field">
                    <label for="username"><?= te('login.username') ?></label>
                    <input type="text" id="username" autocomplete="username" autofocus required>
                </div>
                <div class="field">
                    <label for="password"><?= te('login.password') ?></label>
                    <input type="password" id="password" autocomplete="current-password" required>
                </div>
                <button type="submit" class="btn btn--block" id="submitBtn">
                    <span class="btn__spinner" id="btnSpinner" aria-hidden="true" style="display:none"></span>
                    <span id="btnText"><?= te('login.submit') ?></span>
                </button>
            </form>

            <p class="hint" style="margin-top:18px"><?= te('login.ldap_hint') ?></p>
        </div>
    </main>

    <?php require __DIR__ . '/_footer.php'; ?>

    <script>
        const CSRF = document.querySelector('meta[name="csrf-token"]').content;
        const T = <?= jsStrings([
            'login.failed',
            'login.signing_in',
            'login.slow_warning',
            'login.submit',
            'common.server_silent'
        ]) ?>;
        const submitBtn = document.getElementById('submitBtn');
        const btnSpinner = document.getElementById('btnSpinner');
        const btnText = document.getElementById('btnText');
        const err = document.getElementById('error');
        const slowWarning = document.getElementById('slowWarning');

        let slowTimer = null;

        document.getElementById('loginForm').addEventListener('submit', async (e) => {
            e.preventDefault();
            const username = document.getElementById('username').value;
            const password = document.getElementById('password').value;

            submitBtn.disabled = true;
            btnSpinner.style.display = 'inline-block';
            btnText.textContent = T['login.signing_in'] || 'Ověřuji…';
            err.style.display = 'none';
            slowWarning.style.display = 'none';

            if (slowTimer) clearTimeout(slowTimer);
            slowTimer = setTimeout(() => {
                slowWarning.textContent = T['login.slow_warning'];
                slowWarning.style.display = 'block';
            }, 2000);

            try {
                const res = await fetch('/api/login.php', {
                    method: 'POST',
                    headers: { 'Content-Type': 'application/json', 'X-CSRF-Token': CSRF },
                    body: JSON.stringify({ username, password, _csrf: CSRF })
                });
                const data = await res.json().catch(() => ({}));

                if (slowTimer) {
                    clearTimeout(slowTimer);
                    slowTimer = null;
                }

                if (res.ok && data.success) {
                    window.location.href = data.redirect || '/admin/dashboard.php';
                } else {
                    slowWarning.style.display = 'none';
                    err.textContent = data.hint || data.error || T['login.failed'];
                    err.style.display = 'block';
                }
            } catch (e) {
                if (slowTimer) {
                    clearTimeout(slowTimer);
                    slowTimer = null;
                }
                slowWarning.style.display = 'none';
                err.textContent = T['common.server_silent'];
                err.style.display = 'block';
            } finally {
                submitBtn.disabled = false;
                btnSpinner.style.display = 'none';
                btnText.textContent = T['login.submit'] || 'Přihlásit se';
            }
        });
    </script>
</body>
</html>
