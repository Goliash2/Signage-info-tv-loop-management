<?php
// backend/public/admin/change-password.php
require_once __DIR__ . '/../../lib/app.php';

requireAuth();

define('SIGNAGE_ADMIN', true);
$csrf   = csrfToken();
$forced = !empty($_SESSION['must_change_password']);
$pageTitle = t('pw.title');
$showTabs = !$forced;

// A directory account has no local password to change here. The link is hidden
// in the navigation, but the URL can still be typed, and showing the form would
// suggest this is where the university password is changed - which it is not.
$isDirectory = ($_SESSION['login_method'] ?? 'local') === 'ldap';
?>
<!DOCTYPE html>
<html lang="<?= htmlspecialchars(currentLocale()) ?>">
<head>
    <?php require __DIR__ . '/_head.php'; ?>
</head>
<body>
    <?php require __DIR__ . '/_nav.php'; ?>

    <main class="page page--narrow" <?= $forced ? 'style="padding-top:34px"' : '' ?>>
        <div class="card login-card">
            <h1><?= te('pw.title') ?></h1>

            <?php if ($isDirectory): ?>
                <div class="flash flash--warn" style="display:block">
                    <strong><?= te('pw.directory_heading') ?></strong><br>
                    <?= te('pw.directory_body') ?>
                </div>
                <p style="margin-top:20px">
                    <a href="/admin/dashboard.php" class="btn"><?= te('pw.back_to_content') ?></a>
                </p>
            <?php else: ?>

            <?php if ($forced): ?>
                <div class="flash flash--warn" style="display:block">
                    <strong><?= te('pw.forced_heading') ?></strong><br>
                    <?= te('pw.forced_body') ?>
                </div>
            <?php endif; ?>

            <div id="error" class="flash flash--err"></div>

            <form id="pwForm">
                <div class="field">
                    <label for="current"><?= te('pw.current') ?></label>
                    <input type="password" id="current" name="current_password" autocomplete="current-password" required>
                </div>
                <div class="field">
                    <label for="new"><?= te('pw.new') ?></label>
                    <input type="password" id="new" name="new_password" autocomplete="new-password" minlength="12" required>
                    <p class="hint"><?= te('pw.min_hint', 12) ?></p>
                </div>
                <div class="field">
                    <label for="confirm"><?= te('pw.confirm') ?></label>
                    <input type="password" id="confirm" name="confirm_password" autocomplete="new-password" minlength="12" required>
                </div>

                <div class="form-actions">
                    <button type="submit" class="btn" id="submitBtn"><?= te('pw.submit') ?></button>
                    <?php if (!$forced): ?>
                        <a href="/admin/dashboard.php" class="btn btn--ghost"><?= te('common.cancel') ?></a>
                    <?php endif; ?>
                </div>
            </form>
            <?php endif; ?>
        </div>
    </main>

    <?php require __DIR__ . '/_footer.php'; ?>

    <?php if (!$isDirectory): ?>
    <script>
        const CSRF = document.querySelector('meta[name="csrf-token"]').content;
        const T = <?= jsStrings(['common.request_failed', 'common.server_silent']) ?>;
        const err = document.getElementById('error');
        const submitBtn = document.getElementById('submitBtn');

        document.getElementById('pwForm').addEventListener('submit', async (e) => {
            e.preventDefault();
            const data = Object.fromEntries(new FormData(e.target).entries());
            data._csrf = CSRF;

            err.style.display = 'none';
            submitBtn.disabled = true;

            try {
                const res = await fetch('/api/change-password.php', {
                    method: 'POST',
                    headers: { 'Content-Type': 'application/json', 'X-CSRF-Token': CSRF },
                    body: JSON.stringify(data)
                });
                const result = await res.json().catch(() => ({}));

                if (res.ok && result.success) {
                    window.location.href = result.redirect || '/admin/dashboard.php';
                } else {
                    err.textContent = result.hint || result.error || T['common.request_failed'].replace('{0}', res.status);
                    err.style.display = 'block';
                }
            } catch (ex) {
                err.textContent = T['common.server_silent'];
                err.style.display = 'block';
            } finally {
                submitBtn.disabled = false;
            }
        });
    </script>
    <?php endif; ?>
</body>
</html>
