<?php
// backend/public/admin/index.php
// Entry point for /admin/. The old code redirected here from requireAuth()
// while this file did not exist, so signed-out users hit a 404 instead of the
// login form.
require_once __DIR__ . '/../../lib/app.php';

if (empty($_SESSION['auth'])) {
    header('Location: /admin/login.php');
} elseif (!empty($_SESSION['must_change_password'])) {
    header('Location: /admin/change-password.php');
} else {
    header('Location: /admin/dashboard.php');
}
exit;
