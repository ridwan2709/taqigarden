<?php
/**
 * Public Form Handler (Contact Inquiries & Newsletter Subscriptions)
 * Stores visitor submissions safely in JSON files blocked from direct HTTP access via .htaccess.
 */

require_once __DIR__ . '/auth_guard.php';

taqi_enforce_same_origin();

if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'POST') {
    taqi_json_response(['success' => false, 'message' => 'Metode tidak diizinkan.'], 405);
}

$rawBody = file_get_contents('php://input');
$input = json_decode((string) $rawBody, true);
if (!is_array($input)) {
    taqi_json_response(['success' => false, 'message' => 'Payload JSON tidak valid.'], 400);
}

function taqi_clean_single_line(string $val, int $maxLen): string
{
    $clean = trim(strip_tags($val));
    $clean = preg_replace('/[\r\n\t]+/', ' ', $clean);
    if (function_exists('mb_substr')) {
        return (string) mb_substr((string) $clean, 0, $maxLen, 'UTF-8');
    }
    return substr((string) $clean, 0, $maxLen);
}

function taqi_read_json_list(string $path): array
{
    if (!is_file($path)) {
        return [];
    }
    $decoded = json_decode((string) @file_get_contents($path), true);
    return is_array($decoded) ? $decoded : [];
}

function taqi_write_json_list(string $path, array $items): bool
{
    $dir = dirname($path);
    if (!is_dir($dir) && !@mkdir($dir, 0755, true)) {
        return false;
    }
    $encoded = json_encode(array_values($items), JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    if ($encoded === false) {
        return false;
    }
    return @file_put_contents($path, $encoded . "\n", LOCK_EX) !== false;
}

$action = trim((string) ($input['action'] ?? ''));

if ($action === 'contact') {
    $name = taqi_clean_single_line((string) ($input['name'] ?? ''), 120);
    $email = taqi_clean_single_line((string) ($input['email'] ?? ''), 160);
    $phone = taqi_clean_single_line((string) ($input['phone'] ?? ''), 40);
    $subject = taqi_clean_single_line((string) ($input['subject'] ?? ''), 180);
    $message = trim(strip_tags((string) ($input['message'] ?? '')));
    if (function_exists('mb_substr')) {
        $message = (string) mb_substr($message, 0, 3000, 'UTF-8');
    } else {
        $message = substr($message, 0, 3000);
    }

    if ($name === '' || $subject === '' || $message === '') {
        taqi_json_response(['success' => false, 'message' => 'Please complete your name, subject, and message.'], 400);
    }
    if (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
        taqi_json_response(['success' => false, 'message' => 'Please enter a valid email address.'], 400);
    }

    $storagePath = dirname(__DIR__) . '/data/contact-messages.json';
    $records = taqi_read_json_list($storagePath);

    $clientIp = (string) ($_SERVER['REMOTE_ADDR'] ?? '');
    $recentCount = 0;
    $cutoff = time() - 60;
    foreach ($records as $rec) {
        if (($rec['ipHash'] ?? '') === sha1($clientIp) && (int) ($rec['timestamp'] ?? 0) >= $cutoff) {
            $recentCount++;
        }
    }
    if ($clientIp !== '' && $recentCount >= 5) {
        taqi_json_response(['success' => false, 'message' => 'Too many messages sent recently. Please try again in a minute.'], 429);
    }

    $records[] = [
        'id' => 'msg_' . bin2hex(random_bytes(6)),
        'name' => $name,
        'email' => $email,
        'phone' => $phone,
        'subject' => $subject,
        'message' => $message,
        'ipHash' => $clientIp !== '' ? sha1($clientIp) : '',
        'timestamp' => time(),
        'createdAt' => date('c'),
    ];

    if (count($records) > 1000) {
        $records = array_slice($records, -1000);
    }

    if (!taqi_write_json_list($storagePath, $records)) {
        taqi_json_response(['success' => false, 'message' => 'Unable to save your message right now. Please try WhatsApp.'], 500);
    }

    taqi_json_response([
        'success' => true,
        'message' => 'Thank you! Your message has been sent to Taqi Garden.',
    ]);
}

if ($action === 'newsletter') {
    $email = taqi_clean_single_line((string) ($input['email'] ?? ''), 160);
    if (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
        taqi_json_response(['success' => false, 'message' => 'Please enter a valid email address.'], 400);
    }

    $storagePath = dirname(__DIR__) . '/data/newsletter-subscribers.json';
    $subscribers = taqi_read_json_list($storagePath);

    foreach ($subscribers as $sub) {
        if (strcasecmp((string) ($sub['email'] ?? ''), $email) === 0) {
            taqi_json_response([
                'success' => true,
                'alreadySubscribed' => true,
                'message' => 'You are already subscribed to Taqi Garden updates!',
            ]);
        }
    }

    $subscribers[] = [
        'id' => 'sub_' . bin2hex(random_bytes(6)),
        'email' => strtolower($email),
        'createdAt' => date('c'),
    ];

    if (!taqi_write_json_list($storagePath, $subscribers)) {
        taqi_json_response(['success' => false, 'message' => 'Unable to save subscription right now.'], 500);
    }

    taqi_json_response([
        'success' => true,
        'message' => 'Thank you for subscribing to Taqi Garden!',
    ]);
}

taqi_json_response(['success' => false, 'message' => 'Aksi form tidak dikenali.'], 400);
