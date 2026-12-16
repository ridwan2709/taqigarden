<?php
/**
 * Server-side Auth Guard, Secret Loader, & HTTP Helper for Taqi Garden PHP Endpoints.
 * Verifies Firebase ID Token via Google Identity Toolkit before allowing admin operations.
 */

if (basename(__FILE__) === basename($_SERVER['SCRIPT_FILENAME'] ?? '')) {
    http_response_code(403);
    exit('Forbidden');
}

function taqi_json_response(array $data, int $status = 200): void
{
    if (ob_get_level() > 0) {
        ob_clean();
    }
    http_response_code($status);
    header('Content-Type: application/json; charset=utf-8');
    header('Cache-Control: no-store, no-cache, must-revalidate, max-age=0');
    header('X-Content-Type-Options: nosniff');
    echo json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    exit;
}

function taqi_load_secrets(): array
{
    $path = dirname(__DIR__) . '/config/secrets.php';
    if (!is_file($path)) {
        taqi_json_response([
            'success' => false,
            'message' => 'File konfigurasi server config/secrets.php belum tersedia.'
        ], 500);
    }
    $secrets = require $path;
    if (!is_array($secrets)) {
        taqi_json_response([
            'success' => false,
            'message' => 'Format config/secrets.php tidak valid.'
        ], 500);
    }
    return $secrets;
}

function taqi_enforce_same_origin(): void
{
    $origin = $_SERVER['HTTP_ORIGIN'] ?? '';
    $host = $_SERVER['HTTP_HOST'] ?? '';
    if ($origin !== '' && $host !== '') {
        $originHost = parse_url($origin, PHP_URL_HOST);
        $originPort = parse_url($origin, PHP_URL_PORT);
        $originAuthority = $originPort ? ($originHost . ':' . $originPort) : $originHost;
        $hostOnly = explode(':', $host)[0];
        if (strcasecmp((string) $originAuthority, $host) !== 0 && strcasecmp((string) $originHost, $hostOnly) !== 0) {
            taqi_json_response([
                'success' => false,
                'message' => 'Akses lintas-origin (CORS) ditolak.'
            ], 403);
        }
    }

    if (($_SERVER['REQUEST_METHOD'] ?? '') === 'OPTIONS') {
        http_response_code(204);
        exit;
    }
}

function taqi_http_request(string $url, string $method = 'GET', array $headers = [], ?string $body = null, int $timeout = 20): array
{
    if (function_exists('curl_init')) {
        $ch = curl_init($url);
        $formattedHeaders = [];
        foreach ($headers as $k => $v) {
            $formattedHeaders[] = is_int($k) ? $v : ($k . ': ' . $v);
        }

        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_CUSTOMREQUEST => strtoupper($method),
            CURLOPT_HTTPHEADER => $formattedHeaders,
            CURLOPT_TIMEOUT => $timeout,
            CURLOPT_CONNECTTIMEOUT => 10,
            CURLOPT_SSL_VERIFYPEER => true,
            CURLOPT_SSL_VERIFYHOST => 2,
        ]);

        if ($body !== null) {
            curl_setopt($ch, CURLOPT_POSTFIELDS, $body);
        }

        $respBody = curl_exec($ch);
        $status = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $err = curl_error($ch);
        curl_close($ch);

        return [
            'status' => $status,
            'body' => $respBody === false ? '' : (string) $respBody,
            'error' => $err !== '' ? $err : null,
        ];
    }

    $headerLines = [];
    foreach ($headers as $k => $v) {
        $headerLines[] = is_int($k) ? $v : ($k . ': ' . $v);
    }

    $context = stream_context_create([
        'http' => [
            'method' => strtoupper($method),
            'header' => implode("\r\n", $headerLines),
            'content' => $body ?? '',
            'timeout' => $timeout,
            'ignore_errors' => true,
        ],
        'ssl' => [
            'verify_peer' => true,
            'verify_peer_name' => true,
        ],
    ]);

    $respBody = @file_get_contents($url, false, $context);
    $status = 0;
    if (isset($http_response_header[0]) && preg_match('/\s(\d{3})\s/', $http_response_header[0], $m)) {
        $status = (int) $m[1];
    }

    return [
        'status' => $status,
        'body' => $respBody === false ? '' : (string) $respBody,
        'error' => $respBody === false ? 'HTTP stream request failed' : null,
    ];
}

function taqi_extract_bearer_token(): string
{
    $candidates = [
        $_SERVER['HTTP_AUTHORIZATION'] ?? '',
        $_SERVER['REDIRECT_HTTP_AUTHORIZATION'] ?? '',
        $_SERVER['HTTP_X_FIREBASE_TOKEN'] ?? '',
    ];

    if (function_exists('apache_request_headers')) {
        $apacheHeaders = apache_request_headers();
        if (is_array($apacheHeaders)) {
            foreach ($apacheHeaders as $key => $val) {
                if (strcasecmp($key, 'Authorization') === 0 || strcasecmp($key, 'X-Firebase-Token') === 0) {
                    $candidates[] = (string) $val;
                }
            }
        }
    }

    foreach ($candidates as $raw) {
        $raw = trim((string) $raw);
        if ($raw === '') {
            continue;
        }
        if (preg_match('/^Bearer\s+(.+)$/i', $raw, $m)) {
            return trim($m[1]);
        }
        if (substr_count($raw, '.') === 2) {
            return $raw;
        }
    }

    return '';
}

function taqi_require_admin(array $secrets): array
{
    taqi_enforce_same_origin();

    if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
        taqi_json_response([
            'success' => false,
            'message' => 'Metode request tidak diizinkan.'
        ], 405);
    }

    $idToken = taqi_extract_bearer_token();
    if ($idToken === '') {
        taqi_json_response([
            'success' => false,
            'message' => 'Akses ditolak: token autentikasi tidak ditemukan. Silakan login ulang.'
        ], 401);
    }

    $apiKey = trim((string) ($secrets['firebase_web_api_key'] ?? ''));
    if ($apiKey === '' || strpos($apiKey, 'YOUR_FIREBASE') !== false) {
        taqi_json_response([
            'success' => false,
            'message' => 'Konfigurasi Firebase API key di server belum diisi.'
        ], 500);
    }

    $verifyUrl = 'https://identitytoolkit.googleapis.com/v1/accounts:lookup?key=' . urlencode($apiKey);
    $res = taqi_http_request(
        $verifyUrl,
        'POST',
        ['Content-Type' => 'application/json'],
        json_encode(['idToken' => $idToken])
    );

    if ($res['status'] !== 200) {
        taqi_json_response([
            'success' => false,
            'message' => 'Sesi login tidak valid atau sudah kedaluwarsa. Silakan login ulang.'
        ], 401);
    }

    $decoded = json_decode($res['body'], true);
    $user = $decoded['users'][0] ?? null;
    if (!is_array($user) || empty($user['localId'])) {
        taqi_json_response([
            'success' => false,
            'message' => 'Akun admin tidak terverifikasi.'
        ], 401);
    }

    if (!empty($user['disabled'])) {
        taqi_json_response([
            'success' => false,
            'message' => 'Akun ini sedang dinonaktifkan.'
        ], 403);
    }

    $allowedEmails = $secrets['allowed_admin_emails'] ?? [];
    if (is_array($allowedEmails) && count($allowedEmails) > 0) {
        $email = strtolower((string) ($user['email'] ?? ''));
        $normalizedAllowed = array_map(function ($item) {
            return strtolower(trim((string) $item));
        }, $allowedEmails);
        if ($email === '' || !in_array($email, $normalizedAllowed, true)) {
            taqi_json_response([
                'success' => false,
                'message' => 'Akun Anda tidak memiliki izin akses admin.'
            ], 403);
        }
    }

    return $user;
}
