<?php
/**
 * Authenticated Site Settings Endpoint for Taqi Garden Admin Dashboard
 * Manages public payment instructions (Wise / Bank / PayPal) and Hubungi Kami contact details in data/site-settings.json.
 */

require_once __DIR__ . '/auth_guard.php';

$secrets = taqi_load_secrets();
taqi_require_admin($secrets);

function taqi_site_settings_path(): string
{
    return dirname(__DIR__) . '/data/site-settings.json';
}

function taqi_default_site_settings(): array
{
    return [
        'contact' => [
            'whatsappNumber' => '6285121090713',
            'phoneDisplay' => '+62 858-6290-7657',
            'businessHours' => 'Mon - Fri, 9:00 AM - 5:00 PM WIB',
            'email' => 'info@taqigarden.com',
            'address' => "Kp Cipianang Gading RT01 RW04 No 09,\nKelurahan Ranga Mekar,\nKecamatan Bogor Selatan 16136,\nKota Bogor, Jawa Barat, Indonesia",
            'whatsappGroupEnabled' => false,
            'whatsappGroupUrl' => '',
            'whatsappGroupLabel' => 'Join WhatsApp Group',
        ],
        'payments' => [
            'shopifyCheckoutEnabled' => true,
            'wiseEnabled' => false,
            'wiseTitle' => 'Wise Transfer (USD / International)',
            'wiseAccountName' => '',
            'wiseDetails' => '',
            'bankEnabled' => false,
            'bankTitle' => 'Bank Wire Transfer',
            'bankName' => '',
            'bankAccount' => '',
            'bankDetails' => '',
            'paypalEnabled' => false,
            'paypalEmail' => '',
            'paypalLink' => '',
            'paymentNote' => 'Use your Order Number (#1001) as payment reference and send proof via WhatsApp or email.',
        ],
    ];
}

function taqi_load_site_settings(): array
{
    $defaults = taqi_default_site_settings();
    $path = taqi_site_settings_path();
    if (!is_file($path)) {
        return $defaults;
    }
    $raw = @file_get_contents($path);
    $decoded = $raw !== false ? json_decode($raw, true) : null;
    if (!is_array($decoded)) {
        return $defaults;
    }
    return [
        'contact' => array_merge($defaults['contact'], is_array($decoded['contact'] ?? null) ? $decoded['contact'] : []),
        'payments' => array_merge($defaults['payments'], is_array($decoded['payments'] ?? null) ? $decoded['payments'] : []),
    ];
}

$rawBody = file_get_contents('php://input');
$input = json_decode((string) $rawBody, true);
if (!is_array($input)) {
    $input = $_POST;
}

$action = trim((string) ($input['action'] ?? 'get'));

switch ($action) {
    case 'get':
        taqi_json_response([
            'success' => true,
            'settings' => taqi_load_site_settings(),
        ]);
        break;

    case 'save':
        $current = taqi_load_site_settings();
        $inContact = is_array($input['contact'] ?? null) ? $input['contact'] : [];
        $inPay = is_array($input['payments'] ?? null) ? $input['payments'] : [];

        $waDigits = preg_replace('/\D+/', '', (string) ($inContact['whatsappNumber'] ?? $current['contact']['whatsappNumber']));
        if ($waDigits === '') {
            taqi_json_response(['success' => false, 'message' => 'Nomor WhatsApp wajib diisi (format angka, contoh: 6285121090713).'], 400);
        }

        $paypalLink = trim((string) ($inPay['paypalLink'] ?? ''));
        if ($paypalLink !== '' && !preg_match('#^https?://#i', $paypalLink)) {
            taqi_json_response(['success' => false, 'message' => 'Link PayPal harus diawali https:// atau http://.'], 400);
        }

        $waGroupEnabled = !empty($inContact['whatsappGroupEnabled']);
        $waGroupUrl = trim((string) ($inContact['whatsappGroupUrl'] ?? ''));
        if ($waGroupUrl !== '' && !preg_match('#^https?://#i', $waGroupUrl)) {
            taqi_json_response(['success' => false, 'message' => 'Link Group WhatsApp harus diawali https:// atau http://.'], 400);
        }
        if ($waGroupEnabled && $waGroupUrl === '') {
            taqi_json_response(['success' => false, 'message' => 'Masukkan link invite Group WhatsApp sebelum mengaktifkannya.'], 400);
        }

        $nextSettings = [
            'contact' => [
                'whatsappNumber' => $waDigits,
                'phoneDisplay' => trim((string) ($inContact['phoneDisplay'] ?? '')),
                'businessHours' => trim((string) ($inContact['businessHours'] ?? '')),
                'email' => trim((string) ($inContact['email'] ?? '')),
                'address' => trim((string) ($inContact['address'] ?? '')),
                'whatsappGroupEnabled' => $waGroupEnabled,
                'whatsappGroupUrl' => $waGroupUrl,
                'whatsappGroupLabel' => trim((string) ($inContact['whatsappGroupLabel'] ?? 'Join WhatsApp Group')) ?: 'Join WhatsApp Group',
            ],
            'payments' => [
                'shopifyCheckoutEnabled' => !isset($inPay['shopifyCheckoutEnabled']) || !empty($inPay['shopifyCheckoutEnabled']),
                'wiseEnabled' => !empty($inPay['wiseEnabled']),
                'wiseTitle' => trim((string) ($inPay['wiseTitle'] ?? 'Wise Transfer (USD / International)')) ?: 'Wise Transfer (USD / International)',
                'wiseAccountName' => trim((string) ($inPay['wiseAccountName'] ?? '')),
                'wiseDetails' => trim((string) ($inPay['wiseDetails'] ?? '')),
                'bankEnabled' => !empty($inPay['bankEnabled']),
                'bankTitle' => trim((string) ($inPay['bankTitle'] ?? 'Bank Wire Transfer')) ?: 'Bank Wire Transfer',
                'bankName' => trim((string) ($inPay['bankName'] ?? '')),
                'bankAccount' => trim((string) ($inPay['bankAccount'] ?? '')),
                'bankDetails' => trim((string) ($inPay['bankDetails'] ?? '')),
                'paypalEnabled' => !empty($inPay['paypalEnabled']),
                'paypalEmail' => trim((string) ($inPay['paypalEmail'] ?? '')),
                'paypalLink' => $paypalLink,
                'paymentNote' => trim((string) ($inPay['paymentNote'] ?? '')),
            ],
        ];

        $path = taqi_site_settings_path();
        $dir = dirname($path);
        if (!is_dir($dir) && !mkdir($dir, 0755, true) && !is_dir($dir)) {
            taqi_json_response(['success' => false, 'message' => 'Gagal menyiapkan folder penyimpanan pengaturan.'], 500);
        }

        $json = json_encode($nextSettings, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        if ($json === false || @file_put_contents($path, $json . "\n", LOCK_EX) === false) {
            taqi_json_response(['success' => false, 'message' => 'Gagal menyimpan pengaturan ke site-settings.json.'], 500);
        }

        taqi_json_response([
            'success' => true,
            'message' => 'Pengaturan website & pembayaran berhasil disimpan.',
            'settings' => $nextSettings,
        ]);
        break;

    default:
        taqi_json_response(['success' => false, 'message' => 'Aksi tidak dikenal.'], 400);
}
