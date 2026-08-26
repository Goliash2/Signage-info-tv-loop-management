<?php
// backend/public/admin/dashboard.php
require_once __DIR__ . '/../../lib/app.php';
require_once __DIR__ . '/../../lib/screens.php';

// Enforced here, not only in the router: with the document root set to
// backend/public the web server serves this file directly and index.php never
// runs.
requireAuth();

global $pdo;

// Which screen's content is being edited. Remembered in the session so upload
// and edit round-trips come back to the same one.
$screens = allScreens($pdo);
$screen  = currentAdminScreen($pdo, $_GET['screen'] ?? null);

if ($screen) {
    $stmt = $pdo->prepare(
        "SELECT * FROM items WHERE screen_id = :id ORDER BY ordering ASC, created_at DESC"
    );
    $stmt->execute([':id' => $screen['id']]);
    $items = $stmt->fetchAll();
} else {
    $items = [];
}

define('SIGNAGE_ADMIN', true);
$csrf = csrfToken();
$pageTitle = t('dash.title');

$publishedCount = 0;
foreach ($items as $i) {
    if ($i['published']) $publishedCount++;
}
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
                <h1><?= $screen ? te('dash.for_screen', $screen['name']) : te('dash.heading') ?></h1>
                <p class="muted" style="margin:0">
                    <?= te('dash.summary', tn('dash.items', count($items)), $publishedCount) ?>
                </p>
            </div>
            <div>
                <?php if (count($screens) > 1): ?>
                <label class="screen-switch">
                    <span class="muted"><?= te('screens.switch') ?></span>
                    <select id="screenSwitch">
                        <?php foreach ($screens as $s): ?>
                            <option value="<?= (int)$s['id'] ?>" <?= $screen && $s['id'] === $screen['id'] ? 'selected' : '' ?>>
                                <?= htmlspecialchars($s['name']) ?><?= $s['enabled'] ? '' : ' (' . te('screens.disabled') . ')' ?>
                            </option>
                        <?php endforeach; ?>
                    </select>
                </label>
                <?php endif; ?>
                <input type="file" id="uploadInput" hidden
                       accept="image/jpeg,image/png,image/gif,image/webp,video/mp4,video/webm">
                <div class="btn-row">
                    <button class="btn" id="uploadBtn"><?= te('dash.upload') ?></button>
                    <!-- A plain link, not window.open(): a popup blocker cannot
                         stop it, and it shows the real player, not a copy. -->
                    <a href="/tv/<?= $screen ? htmlspecialchars($screen['slug'], ENT_QUOTES) : '' ?>"
                       target="_blank" rel="noopener"
                       class="btn btn--ghost" id="previewBtn"><?= te('dash.preview') ?></a>
                </div>
                <span class="muted" id="uploadStatus"></span>
            </div>
        </div>

        <?php if ($screen && !$screen['enabled']): ?>
            <div class="flash flash--warn" style="display:block"><?= te('dash.screen_disabled') ?></div>
        <?php endif; ?>

        <div id="flash" class="flash"></div>

        <div class="card">
            <?php if (!$items): ?>
                <p class="empty">
                    <?= te('dash.empty') ?><br>
                    <?= t('dash.empty_hint') ?>
                </p>
            <?php else: ?>
            <div class="table-wrap">
                <table>
                    <thead>
                        <tr>
                            <th><?= te('dash.col_preview') ?></th>
                            <th><?= te('dash.col_title') ?></th>
                            <th><?= te('dash.col_type') ?></th>
                            <th><?= te('dash.col_order') ?></th>
                            <th><?= te('dash.col_status') ?></th>
                            <th><?= te('dash.col_actions') ?></th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php
                        $now = time();
                        $dateFormat = t('dash.date_format');
                        foreach ($items as $item):
                            $isPublished = !empty($item['published']);
                            $isUnlimited = !empty($item['unlimited']);
                            $startTs     = !empty($item['start_at']) ? strtotime($item['start_at']) : null;
                            $endTs       = !empty($item['end_at']) ? strtotime($item['end_at']) : null;

                            $isCurrentlyProjecting = false;
                            $scheduleBadge = '';

                            if ($isUnlimited) {
                                $isCurrentlyProjecting = $isPublished;
                                $scheduleBadge = '<span class="pill">' . te('dash.unlimited') . '</span>';
                            } elseif ($startTs !== null && $now < $startTs) {
                                $isCurrentlyProjecting = false;
                                $scheduleBadge = '<span class="pill pill--info">' . te('dash.from_date', date($dateFormat, $startTs)) . '</span>';
                            } elseif ($endTs !== null && $now > $endTs) {
                                $isCurrentlyProjecting = false;
                                $scheduleBadge = '<span class="pill pill--warn">' . te('dash.until_date', date($dateFormat, $endTs)) . '</span>';
                            } elseif ($endTs !== null && $now <= $endTs && ($startTs === null || $startTs <= $now)) {
                                $isCurrentlyProjecting = $isPublished;
                                $scheduleBadge = '<span class="pill pill--info">' . te('dash.until_date', date($dateFormat, $endTs)) . '</span>';
                            } elseif ($startTs !== null && $startTs <= $now && $endTs === null) {
                                $isCurrentlyProjecting = $isPublished;
                                $scheduleBadge = '<span class="pill pill--info">' . te('dash.from_date', date($dateFormat, $startTs)) . '</span>';
                            } else {
                                $isCurrentlyProjecting = $isPublished;
                                $scheduleBadge = '<span class="pill">' . te('dash.unlimited') . '</span>';
                            }

                            $rowClass = (!$isPublished || !$isCurrentlyProjecting) ? ' class="row--inactive"' : '';
                        ?>
                        <tr<?= $rowClass ?>>
                            <td>
                                <?php if ($item['type'] === 'image'): ?>
                                    <img src="/uploads/<?= htmlspecialchars($item['filename']) ?>" class="preview" alt="">
                                <?php else: ?>
                                    <video src="/uploads/<?= htmlspecialchars($item['filename']) ?>" class="preview" preload="metadata"></video>
                                <?php endif; ?>
                            </td>
                            <td><?= htmlspecialchars($item['title']) ?></td>
                            <td><?= $item['type'] === 'image' ? te('dash.type_image') : te('dash.type_video') ?></td>
                            <td><?= htmlspecialchars((string)$item['ordering']) ?></td>
                            <td>
                                <?= $item['published']
                                    ? '<span class="pill pill--ok">' . te('dash.published') . '</span>'
                                    : '<span class="pill pill--off">' . te('dash.draft') . '</span>' ?>
                                <?= $scheduleBadge ?>
                            </td>
                            <td>
                                <div class="btn-row">
                                    <a href="/admin/edit.php?id=<?= (int)$item['id'] ?>" class="btn btn--ghost"><?= te('common.edit') ?></a>
                                    <button class="btn btn--danger" data-delete-id="<?= (int)$item['id'] ?>"
                                            data-name="<?= htmlspecialchars($item['title'], ENT_QUOTES) ?>"><?= te('common.delete') ?></button>
                                </div>
                            </td>
                        </tr>
                        <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
            <?php endif; ?>
        </div>
    </main>

    <?php require __DIR__ . '/_footer.php'; ?>

    <script>
        const CSRF = document.querySelector('meta[name="csrf-token"]').content;
        const T = <?= jsStrings(['dash.uploading', 'dash.confirm_delete', 'dash.upload_failed', 'dash.delete_failed']) ?>;
        const uploadBtn = document.getElementById('uploadBtn');
        const uploadInput = document.getElementById('uploadInput');
        const uploadStatus = document.getElementById('uploadStatus');
        const flash = document.getElementById('flash');

        function show(message, ok) {
            flash.className = 'flash ' + (ok ? 'flash--ok' : 'flash--err');
            flash.textContent = message;
            flash.style.display = 'block';
        }

        uploadBtn.addEventListener('click', () => uploadInput.click());

        const screenSelect = document.getElementById('screenSwitch');
        if (screenSelect) {
            screenSelect.addEventListener('change', () => {
                window.location.href = '/admin/dashboard.php?screen=' + encodeURIComponent(screenSelect.value);
            });
        }

        uploadInput.addEventListener('change', async (e) => {
            const file = e.target.files[0];
            if (!file) return;

            const formData = new FormData();
            formData.append('file', file);
            const screenSwitch = document.getElementById('screenSwitch');
            if (screenSwitch) formData.append('screen_id', screenSwitch.value);

            uploadBtn.disabled = true;
            uploadStatus.textContent = T['dash.uploading'];
            flash.style.display = 'none';

            try {
                const res = await fetch('/api/upload.php', {
                    method: 'POST',
                    headers: { 'X-CSRF-Token': CSRF },
                    body: formData
                });
                const data = await res.json().catch(() => ({}));
                if (res.ok && data.success) {
                    // Straight into the editor: a freshly uploaded item has no
                    // title, timing or ordering yet, and is not published.
                    window.location.href = data.id
                        ? '/admin/edit.php?id=' + Number(data.id) + '&new=1'
                        : '/admin/dashboard.php';
                } else {
                    uploadStatus.textContent = '';
                    show(T['dash.upload_failed'].replace('{0}', data.hint || data.error || res.status), false);
                }
            } catch (err) {
                uploadStatus.textContent = '';
                show(T['dash.upload_failed'].replace('{0}', err.message), false);
            } finally {
                uploadBtn.disabled = false;
                uploadInput.value = '';
            }
        });

        document.querySelectorAll('[data-delete-id]').forEach((btn) => {
            btn.addEventListener('click', async () => {
                if (!confirm(T['dash.confirm_delete'].replace('{0}', btn.dataset.name))) return;

                try {
                    const res = await fetch('/api/item.php?action=delete', {
                        method: 'POST',
                        headers: { 'Content-Type': 'application/json', 'X-CSRF-Token': CSRF },
                        body: JSON.stringify({ id: Number(btn.dataset.deleteId) })
                    });
                    const data = await res.json().catch(() => ({}));
                    if (res.ok && data.success) {
                        window.location.reload();
                    } else {
                        show(T['dash.delete_failed'].replace('{0}', data.hint || data.error || res.status), false);
                    }
                } catch (err) {
                    show(T['dash.delete_failed'].replace('{0}', err.message), false);
                }
            });
        });
    </script>
</body>
</html>
