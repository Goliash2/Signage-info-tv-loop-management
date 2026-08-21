<?php
// Included fragment, never served directly.
if (!defined('SIGNAGE_ADMIN')) { http_response_code(404); exit; }
// backend/public/admin/_nav.php
// Top bar and section switcher. Expects the caller to have emitted _head.php.
$currentPage = basename($_SERVER['SCRIPT_NAME'] ?? '');
$showTabs = $showTabs ?? true;
$navBrand = getAppConfig();

$sections = [
    'dashboard.php' => t('nav.content'),
    'screens.php'   => t('nav.screens'),
    'users.php'     => t('nav.users'),
    'logs.php'      => t('nav.activity'),
];
?>
<header class="topbar">
    <?php if ($navLogo = brandLogoUrl()): ?>
        <img class="topbar__logo" src="<?= htmlspecialchars($navLogo, ENT_QUOTES) ?>" alt="">
    <?php endif; ?>
    <a class="topbar__brand" href="/admin/dashboard.php">
        <?= htmlspecialchars($navBrand['brand_name']) ?><?php
        if ($navBrand['brand_subtitle']): ?> <span><?= htmlspecialchars($navBrand['brand_subtitle']) ?></span><?php
        endif; ?>
    </a>
    <div class="topbar__spacer"></div>
    <?php if (!empty($_SESSION['username'])): ?>
    <div class="topbar__user">
        <span><?= te('nav.signed_in_as') ?> <strong><?= htmlspecialchars($_SESSION['username']) ?></strong></span>
        <?php if (($_SESSION['login_method'] ?? 'local') !== 'ldap'): ?>
            <a href="/admin/change-password.php"><?= te('nav.change_password') ?></a>
        <?php endif; ?>
        <a href="#" id="logoutLink"><?= te('nav.sign_out') ?></a>
    </div>
    <?php endif; ?>
</header>

<?php if ($showTabs && !empty($_SESSION['username'])): ?>
<nav class="tabs">
    <?php foreach ($sections as $file => $label): ?>
        <a href="/admin/<?= $file ?>" class="<?= $currentPage === $file ? 'is-active' : '' ?>"><?= htmlspecialchars($label) ?></a>
    <?php endforeach; ?>
</nav>
<?php endif; ?>

<?php if (!empty($_SESSION['username'])): ?>
<script>
    document.getElementById('logoutLink').addEventListener('click', async (e) => {
        e.preventDefault();
        try {
            await fetch('/api/logout.php', {
                method: 'POST',
                headers: { 'X-CSRF-Token': document.querySelector('meta[name="csrf-token"]').content }
            });
        } finally {
            window.location.href = '/admin/login.php';
        }
    });
</script>
<?php endif; ?>
