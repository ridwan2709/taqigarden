<?php
/**
 * Authenticated Plant Image Upload Endpoint (Refactored & Hardened)
 */

require_once __DIR__ . '/api/auth_guard.php';
require_once __DIR__ . '/api/upload_helper.php';

$secrets = taqi_load_secrets();
taqi_require_admin($secrets);

$slotMap = [
    'plantImage' => 'imageUrl',
    'plantImage2' => 'imageUrl2',
    'plantImage3' => 'imageUrl3',
    'plantImage4' => 'imageUrl4',
    'plantImage5' => 'imageUrl5',
];

$response = ['success' => false];

try {
    $primaryProvided = isset($_FILES['plantImage']) && (int) $_FILES['plantImage']['error'] !== UPLOAD_ERR_NO_FILE;
    $requirePrimary = ($_POST['requirePrimary'] ?? '1') !== '0';

    if ($requirePrimary && !$primaryProvided) {
        taqi_json_response([
            'success' => false,
            'message' => 'Gambar utama tanaman wajib diunggah.'
        ], 400);
    }

    foreach ($slotMap as $field => $responseKey) {
        if (!isset($_FILES[$field])) {
            continue;
        }
        $err = (int) ($_FILES[$field]['error'] ?? UPLOAD_ERR_NO_FILE);
        if ($err === UPLOAD_ERR_NO_FILE) {
            continue;
        }
        $response[$responseKey] = taqi_handle_image_upload($_FILES[$field], 'img/tanaman/', 'plant', 5 * 1024 * 1024);
    }

    $response['success'] = true;
    taqi_json_response($response, 200);
} catch (RuntimeException $e) {
    taqi_json_response([
        'success' => false,
        'message' => $e->getMessage()
    ], 400);
} catch (Throwable $e) {
    taqi_json_response([
        'success' => false,
        'message' => 'Terjadi kesalahan saat memproses upload gambar.'
    ], 500);
}
