<?php
// Included fragment, never served directly.
if (!defined('SIGNAGE_ADMIN')) { http_response_code(404); exit; }
// backend/public/admin/_head.php
// Shared document head. Expects $csrf and optionally $pageTitle.

$brand = getAppConfig();
// Every page sets its own; this is only a guard.
$pageTitle = $pageTitle ?? $brand['brand_name'];

// Theme files live in assets/themes/. Restricting the name keeps a
// misconfigured value from reaching outside that directory.
$theme = preg_match('/^[a-z0-9_-]+$/', (string)$brand['theme']) ? $brand['theme'] : 'default';
$themeFile = __DIR__ . '/../assets/themes/' . $theme . '.css';
?>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1.0">
<meta name="csrf-token" content="<?= htmlspecialchars($csrf, ENT_QUOTES) ?>">
<meta name="robots" content="noindex, nofollow">
<title><?= htmlspecialchars($pageTitle) ?> – <?= htmlspecialchars($brand['brand_name']) ?></title>
<?php if ($headLogo = brandLogoUrl()): ?>
<link rel="icon" href="<?= htmlspecialchars($headLogo, ENT_QUOTES) ?>">
<?php endif; ?>
<link rel="stylesheet" href="/assets/admin.css">
<?php if ($theme !== 'default' && is_file($themeFile)): ?>
<link rel="stylesheet" href="/assets/themes/<?= htmlspecialchars($theme, ENT_QUOTES) ?>.css">
<?php endif; ?>
