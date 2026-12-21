<?php
/**
 * Secure Image Upload Helper for Taqi Garden
 * Validates file size, true server-side MIME type (finfo / getimagesize), and safe extension.
 */

if (basename(__FILE__) === basename($_SERVER['SCRIPT_FILENAME'] ?? '')) {
    http_response_code(403);
    exit('Forbidden');
}

function taqi_detect_image_mime(string $tmpPath): string
{
    if (function_exists('finfo_open')) {
        $finfo = finfo_open(FILEINFO_MIME_TYPE);
        if ($finfo !== false) {
            $mime = (string) finfo_file($finfo, $tmpPath);
            finfo_close($finfo);
            if ($mime !== '') {
                return $mime;
            }
        }
    }

    $imgInfo = @getimagesize($tmpPath);
    if (is_array($imgInfo) && !empty($imgInfo['mime'])) {
        return (string) $imgInfo['mime'];
    }

    return '';
}

function taqi_handle_image_upload(array $file, string $subFolder, string $prefix, int $maxBytes = 5242880): string
{
    $errorCode = (int) ($file['error'] ?? UPLOAD_ERR_NO_FILE);
    if ($errorCode !== UPLOAD_ERR_OK) {
        throw new RuntimeException('Upload file gagal (kode error: ' . $errorCode . ').');
    }

    $tmpName = (string) ($file['tmp_name'] ?? '');
    if ($tmpName === '' || !is_uploaded_file($tmpName)) {
        throw new RuntimeException('Sumber file upload tidak valid.');
    }

    $size = (int) ($file['size'] ?? 0);
    if ($size <= 0 || $size > $maxBytes) {
        $maxMb = round($maxBytes / 1048576, 1);
        throw new RuntimeException('Ukuran gambar harus antara 1 byte hingga ' . $maxMb . 'MB.');
    }

    $allowedMimeMap = [
        'image/jpeg' => 'jpg',
        'image/png' => 'png',
        'image/gif' => 'gif',
        'image/webp' => 'webp',
    ];

    $mime = taqi_detect_image_mime($tmpName);
    if (!isset($allowedMimeMap[$mime])) {
        throw new RuntimeException('Format gambar tidak didukung. Gunakan JPG, PNG, GIF, atau WebP.');
    }

    $safeFolder = trim(str_replace('\\', '/', $subFolder), '/') . '/';
    $uploadDir = dirname(__DIR__) . '/' . $safeFolder;
    if (!is_dir($uploadDir) && !mkdir($uploadDir, 0755, true) && !is_dir($uploadDir)) {
        throw new RuntimeException('Gagal menyiapkan folder penyimpanan gambar.');
    }

    $safeExt = $allowedMimeMap[$mime];
    $fileName = $prefix . '_' . bin2hex(random_bytes(8)) . '.' . $safeExt;
    $destPath = $uploadDir . $fileName;

    if (!move_uploaded_file($tmpName, $destPath)) {
        throw new RuntimeException('Gagal menyimpan gambar ke server.');
    }

    return $safeFolder . $fileName;
}

function taqi_detect_video_mime(string $tmpPath): string
{
    if (function_exists('finfo_open')) {
        $finfo = finfo_open(FILEINFO_MIME_TYPE);
        if ($finfo !== false) {
            $mime = strtolower((string) finfo_file($finfo, $tmpPath));
            finfo_close($finfo);
            if ($mime !== '') {
                return $mime;
            }
        }
    }

    return '';
}

function taqi_handle_video_upload(array $file, string $subFolder, string $prefix, int $maxBytes = 52428800): string
{
    $errorCode = (int) ($file['error'] ?? UPLOAD_ERR_NO_FILE);
    if ($errorCode === UPLOAD_ERR_INI_SIZE || $errorCode === UPLOAD_ERR_FORM_SIZE) {
        throw new RuntimeException('Ukuran video melebihi batas upload PHP server (' . ini_get('upload_max_filesize') . '). Perkecil video atau gunakan URL video.');
    }
    if ($errorCode !== UPLOAD_ERR_OK) {
        throw new RuntimeException('Upload video gagal (kode error: ' . $errorCode . ').');
    }

    $tmpName = (string) ($file['tmp_name'] ?? '');
    if ($tmpName === '' || !is_uploaded_file($tmpName)) {
        throw new RuntimeException('Sumber file video tidak valid.');
    }

    $size = (int) ($file['size'] ?? 0);
    if ($size <= 0 || $size > $maxBytes) {
        $maxMb = round($maxBytes / 1048576, 1);
        throw new RuntimeException('Ukuran video harus antara 1 byte hingga ' . $maxMb . 'MB.');
    }

    $allowedMimeMap = [
        'video/mp4' => 'mp4',
        'application/mp4' => 'mp4',
        'video/webm' => 'webm',
        'video/quicktime' => 'mov',
    ];

    $mime = taqi_detect_video_mime($tmpName);
    if (!isset($allowedMimeMap[$mime])) {
        throw new RuntimeException('Format video tidak didukung (' . ($mime ?: 'unknown') . '). Gunakan MP4, WebM, atau MOV.');
    }

    $safeFolder = trim(str_replace('\\', '/', $subFolder), '/') . '/';
    $uploadDir = dirname(__DIR__) . '/' . $safeFolder;
    if (!is_dir($uploadDir) && !mkdir($uploadDir, 0755, true) && !is_dir($uploadDir)) {
        throw new RuntimeException('Gagal menyiapkan folder penyimpanan video.');
    }

    $safeExt = $allowedMimeMap[$mime];
    $fileName = $prefix . '_' . bin2hex(random_bytes(8)) . '.' . $safeExt;
    $destPath = $uploadDir . $fileName;

    if (!move_uploaded_file($tmpName, $destPath)) {
        throw new RuntimeException('Gagal menyimpan video ke server.');
    }

    return $safeFolder . $fileName;
}
