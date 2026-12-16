<?php
/**
 * Authenticated Article Image Upload Endpoint (Refactored & Hardened)
 */

require_once __DIR__ . '/api/auth_guard.php';
require_once __DIR__ . '/api/upload_helper.php';

$secrets = taqi_load_secrets();
taqi_require_admin($secrets);

if (!isset($_FILES['articleImage']) || (int) ($_FILES['articleImage']['error'] ?? UPLOAD_ERR_NO_FILE) === UPLOAD_ERR_NO_FILE) {
    taqi_json_response([
        'success' => false,
        'message' => 'File gambar artikel tidak ditemukan.'
    ], 400);
}

try {
    $imageUrl = taqi_handle_image_upload($_FILES['articleImage'], 'img/artikel/', 'article', 2 * 1024 * 1024);
    taqi_json_response([
        'success' => true,
        'imageUrl' => $imageUrl,
        'message' => 'Gambar berhasil diupload'
    ], 200);
} catch (RuntimeException $e) {
    taqi_json_response([
        'success' => false,
        'message' => $e->getMessage()
    ], 400);
} catch (Throwable $e) {
    taqi_json_response([
        'success' => false,
        'message' => 'Terjadi kesalahan server saat mengunggah gambar.'
    ], 500);
}
