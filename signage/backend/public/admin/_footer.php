<?php
// Included fragment, never served directly.
if (!defined('SIGNAGE_ADMIN')) { http_response_code(404); exit; }
// backend/public/admin/_footer.php
$footerConfig = getAppConfig();
?>
<footer class="footer">
    <?= htmlspecialchars($footerConfig['brand_name']) ?>
    <?php if ($footerConfig['operator']): ?>
        <span class="footer__sep">|</span>
        <?= te('nav.operated_by') ?> <?= htmlspecialchars($footerConfig['operator']) ?>
    <?php endif; ?>
</footer>
