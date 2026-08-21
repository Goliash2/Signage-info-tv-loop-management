<?php
// backend/lib/uploads.php
// Upload validation helpers. The rule everywhere here: the stored extension is
// derived from the file's actual contents, never from the client.

/**
 * MIME types we accept, mapped to the extension we will store them under.
 * 'wmv' is intentionally absent: it cannot be played by the kiosk browser.
 */
function allowedMediaTypes() {
    return [
        'image/jpeg' => ['extension' => 'jpg',  'kind' => 'image'],
        'image/png'  => ['extension' => 'png',  'kind' => 'image'],
        'image/gif'  => ['extension' => 'gif',  'kind' => 'image'],
        'image/webp' => ['extension' => 'webp', 'kind' => 'image'],
        'video/mp4'  => ['extension' => 'mp4',  'kind' => 'video'],
        'video/webm' => ['extension' => 'webm', 'kind' => 'video'],
    ];
}

/**
 * Inspect the file on disk and return its media type, or null when the file is
 * not one of the formats we accept.
 *
 * @return array{mime:string, extension:string, kind:string}|null
 */
function detectMediaType($path) {
    $allowed = allowedMediaTypes();

    $mime = null;

    // Images: getimagesize() parses the header, so a .php renamed to .jpg fails.
    $imageInfo = @getimagesize($path);
    if ($imageInfo !== false && !empty($imageInfo['mime'])) {
        $mime = strtolower($imageInfo['mime']);
    }

    // Everything else (video) goes through fileinfo.
    if ($mime === null && function_exists('finfo_open')) {
        $finfo = finfo_open(FILEINFO_MIME_TYPE);
        if ($finfo !== false) {
            $detected = finfo_file($finfo, $path);
            finfo_close($finfo);
            if (is_string($detected) && $detected !== '') {
                $mime = strtolower(trim($detected));
            }
        }
    }

    if ($mime === null) {
        return null;
    }

    // fileinfo reports some MP4 variants under alternative names.
    $aliases = [
        'video/quicktime'   => 'video/mp4',
        'video/x-m4v'       => 'video/mp4',
        'application/mp4'   => 'video/mp4',
        'video/3gpp'        => 'video/mp4',
        'video/x-matroska'  => 'video/webm',
    ];
    if (isset($aliases[$mime])) {
        $mime = $aliases[$mime];
    }

    if (!isset($allowed[$mime])) {
        return null;
    }

    return [
        'mime'      => $mime,
        'extension' => $allowed[$mime]['extension'],
        'kind'      => $allowed[$mime]['kind'],
    ];
}

/**
 * Absolute path of the uploads directory.
 */
function uploadsDir() {
    return __DIR__ . '/../public/uploads';
}

/**
 * Create the uploads directory if needed and drop in the hardening files that
 * stop a stored file from ever being executed.
 */
function ensureUploadsDir($dir) {
    if (!is_dir($dir) && !@mkdir($dir, 0755, true) && !is_dir($dir)) {
        return false;
    }

    $htaccess = $dir . '/.htaccess';
    if (!file_exists($htaccess)) {
        @file_put_contents($htaccess, <<<HTACCESS
# Never execute anything stored here - this directory holds user uploads.
php_flag engine off
AddType text/plain .php .php3 .php4 .php5 .php7 .phtml .phps .pl .py .cgi .sh .htaccess
Options -ExecCGI -Indexes
<FilesMatch "\.(?i:php[0-9]?|phtml|phps|pl|py|cgi|sh|htaccess)$">
    Require all denied
</FilesMatch>
<IfModule mod_headers.c>
    Header set X-Content-Type-Options "nosniff"
    Header set Content-Security-Policy "default-src 'none'; img-src 'self'; media-src 'self'"
</IfModule>
HTACCESS
        );
    }

    return is_writable($dir);
}

/**
 * Human-readable message for a PHP upload error code.
 */
function uploadErrorMessage($code) {
    switch ($code) {
        case UPLOAD_ERR_INI_SIZE:
            return 'File exceeds the server upload_max_filesize limit (' . ini_get('upload_max_filesize') . ').';
        case UPLOAD_ERR_FORM_SIZE:
            return 'File exceeds the form upload limit.';
        case UPLOAD_ERR_PARTIAL:
            return 'The file was only partially uploaded. Please try again.';
        case UPLOAD_ERR_NO_FILE:
            return 'No file was uploaded.';
        case UPLOAD_ERR_NO_TMP_DIR:
            return 'Server misconfiguration: no temporary directory available.';
        case UPLOAD_ERR_CANT_WRITE:
            return 'Server could not write the file to disk.';
        case UPLOAD_ERR_EXTENSION:
            return 'A PHP extension blocked the upload.';
        default:
            return 'Upload failed (error code ' . (int)$code . ').';
    }
}
