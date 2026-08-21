<?php
// backend/public/admin/edit.php
require_once __DIR__ . '/../../lib/app.php';
require_once __DIR__ . '/../../lib/datetime.php';
require_once __DIR__ . '/../../lib/screens.php';

// Enforced here, not only in the router - see dashboard.php.
requireAuth();

global $pdo;

$id = filter_input(INPUT_GET, 'id', FILTER_VALIDATE_INT);
if (!$id) {
    header('Location: /admin/dashboard.php');
    exit;
}

$stmt = $pdo->prepare("SELECT * FROM items WHERE id = :id");
$stmt->execute([':id' => $id]);
$item = $stmt->fetch();

if (!$item) {
    http_response_code(404);
    echo t('edit.not_found');
    exit;
}

define('SIGNAGE_ADMIN', true);
$csrf = csrfToken();
$pageTitle = t('edit.title');
// Set by the upload flow, which sends the user straight here.
$isNew = filter_input(INPUT_GET, 'new', FILTER_VALIDATE_INT) === 1;
$e = static fn($v) => htmlspecialchars((string)$v, ENT_QUOTES);
$screens = allScreens($pdo);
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
                <h1><?= $isNew ? te('edit.title_new') : te('edit.title') ?></h1>
                <p class="muted" style="margin:0"><?= $e($item['title']) ?></p>
            </div>
        </div>

        <?php if ($isNew): ?>
        <div class="flash flash--ok" style="display:block">
            <?= t('edit.uploaded_ok') ?>
        </div>
        <?php endif; ?>

        <div id="flash" class="flash"></div>

        <div class="card">
            <form id="editForm">
                <input type="hidden" name="id" value="<?= (int)$item['id'] ?>">

                <div class="field">
                    <label><?= $item['type'] === 'image' ? te('edit.preview_image') : te('edit.preview_video') ?></label>
                    <?php if ($item['type'] === 'image'): ?>
                        <img src="/uploads/<?= $e($item['filename']) ?>" alt=""
                             style="max-width:320px;max-height:200px;border:1px solid var(--border-light);border-radius:2px">
                    <?php else: ?>
                        <video src="/uploads/<?= $e($item['filename']) ?>" controls preload="metadata"
                               style="max-width:320px;border:1px solid var(--border-light);border-radius:2px"></video>
                    <?php endif; ?>
                </div>

                <div class="field">
                    <label for="title"><?= te('edit.name') ?></label>
                    <input type="text" id="title" name="title" value="<?= $e($item['title']) ?>"
                           maxlength="255" required <?= $isNew ? 'autofocus' : '' ?>>
                    <?php if ($isNew): ?>
                        <p class="hint"><?= te('edit.name_hint_new') ?></p>
                    <?php endif; ?>
                </div>

                <?php if ($item['type'] === 'image'): ?>
                <div class="field">
                    <label for="duration"><?= te('edit.duration') ?></label>
                    <input type="number" id="duration" name="duration_seconds" min="1" max="3600"
                           value="<?= $e($item['duration_seconds'] ?? 10) ?>">
                    <p class="hint"><?= te('edit.duration_hint') ?></p>
                </div>
                <div class="field">
                    <label for="transition"><?= te('edit.transition') ?></label>
                    <select id="transition" name="transition">
                        <option value="fade" <?= $item['transition'] === 'fade' ? 'selected' : '' ?>><?= te('edit.transition_fade') ?></option>
                        <option value="slide" <?= $item['transition'] === 'slide' ? 'selected' : '' ?>><?= te('edit.transition_slide') ?></option>
                        <option value="none" <?= $item['transition'] === 'none' ? 'selected' : '' ?>><?= te('edit.transition_none') ?></option>
                    </select>
                </div>
                <?php else: ?>
                <p class="hint" style="margin-bottom:18px">
                    <?= te('edit.video_note') ?>
                </p>
                <?php endif; ?>

                <div class="field">
                    <label for="start_at"><?= te('edit.start_at') ?></label>
                    <input type="datetime-local" id="start_at" name="start_at"
                           value="<?= $e(toDatetimeLocal($item['start_at'])) ?>">
                    <p class="hint"><?= te('edit.start_hint') ?></p>
                </div>

                <div class="field">
                    <label for="end_at"><?= te('edit.end_at') ?></label>
                    <input type="datetime-local" id="end_at" name="end_at"
                           value="<?= $e(toDatetimeLocal($item['end_at'])) ?>">
                    <p class="hint"><?= te('edit.end_hint') ?></p>
                </div>

                <div class="field field--check">
                    <input type="checkbox" id="unlimited" name="unlimited" value="1" <?= $item['unlimited'] ? 'checked' : '' ?>>
                    <label for="unlimited"><?= te('edit.unlimited') ?> <span class="muted"><?= te('edit.unlimited_note') ?></span></label>
                </div>

                <?php if (count($screens) > 1): ?>
                <div class="field">
                    <label for="screen_id"><?= te('edit.screen') ?></label>
                    <select id="screen_id" name="screen_id">
                        <?php foreach ($screens as $s): ?>
                            <option value="<?= (int)$s['id'] ?>" <?= (int)$s['id'] === (int)$item['screen_id'] ? 'selected' : '' ?>>
                                <?= $e($s['name']) ?><?= $s['enabled'] ? '' : ' (' . te('screens.disabled') . ')' ?>
                            </option>
                        <?php endforeach; ?>
                    </select>
                    <p class="hint"><?= te('edit.screen_hint') ?></p>
                </div>
                <?php endif; ?>

                <div class="field">
                    <label for="ordering"><?= te('edit.ordering') ?></label>
                    <input type="number" id="ordering" name="ordering" min="0" max="9999" value="<?= $e($item['ordering']) ?>">
                    <p class="hint">
                        <?= te('edit.ordering_hint') ?><?= $isNew ? ' ' . te('edit.ordering_hint_new') : '' ?>
                    </p>
                </div>

                <div class="field field--check">
                    <input type="checkbox" id="published" name="published" value="1" <?= $item['published'] ? 'checked' : '' ?>>
                    <label for="published"><strong><?= te('edit.published') ?></strong> <span class="muted"><?= t('edit.published_note') ?></span></label>
                </div>

                <div class="form-actions">
                    <button type="submit" class="btn" id="saveBtn"><?= te('common.save') ?></button>
                    <a href="/admin/dashboard.php" class="btn btn--ghost"><?= $isNew ? te('edit.set_up_later') : te('common.cancel') ?></a>
                </div>
            </form>
        </div>
    </main>

    <?php require __DIR__ . '/_footer.php'; ?>

    <script>
        const CSRF = document.querySelector('meta[name="csrf-token"]').content;
        const T = <?= jsStrings(['edit.save_failed', 'common.request_failed']) ?>;
        const flash = document.getElementById('flash');

        function show(message, ok) {
            flash.className = 'flash ' + (ok ? 'flash--ok' : 'flash--err');
            flash.textContent = message;
            flash.style.display = 'block';
            window.scrollTo({ top: 0, behavior: 'smooth' });
        }

        document.getElementById('editForm').addEventListener('submit', async (e) => {
            e.preventDefault();
            const btn = document.getElementById('saveBtn');
            const formData = new FormData(e.target);
            const data = Object.fromEntries(formData.entries());

            // Handle checkboxes
            data.unlimited = formData.get('unlimited') ? 1 : 0;
            data.published = formData.get('published') ? 1 : 0;

            btn.disabled = true;
            try {
                const res = await fetch('/api/item.php?action=update', {
                    method: 'POST',
                    headers: { 'Content-Type': 'application/json', 'X-CSRF-Token': CSRF },
                    body: JSON.stringify(data)
                });
                const result = await res.json().catch(() => ({}));

                if (res.ok && result.success) {
                    const screenField = document.getElementById('screen_id');
                    window.location.href = '/admin/dashboard.php'
                        + (screenField ? '?screen=' + encodeURIComponent(screenField.value) : '');
                } else {
                    show(result.hint || result.error || T['common.request_failed'].replace('{0}', res.status), false);
                }
            } catch (err) {
                show(T['edit.save_failed'].replace('{0}', err.message), false);
            } finally {
                btn.disabled = false;
            }
        });
    </script>
</body>
</html>
