<?php
/**
 * Authenticated Hero Banner / Slider Manager Endpoint
 * Stores active hero slide definitions in data/hero-slides.json and uploads images/videos safely to img/hero/.
 */

require_once __DIR__ . '/auth_guard.php';
require_once __DIR__ . '/upload_helper.php';

$secrets = taqi_load_secrets();
taqi_require_admin($secrets);

function taqi_hero_data_path(): string
{
    return dirname(__DIR__) . '/data/hero-slides.json';
}

function taqi_hero_default_slides(): array
{
    return [
        [
            'id' => 'hero_default_1',
            'title' => "Bring Nature's Freshness Home",
            'subtitle' => 'Premium ornamental plant collection to beautify every corner of your home.',
            'buttonText' => 'Explore Collection',
            'buttonLink' => '#shop',
            'mediaType' => 'IMAGE',
            'mediaUrl' => 'img/slide1.jpeg',
            'posterUrl' => 'img/slide1.jpeg',
            'active' => true,
        ],
        [
            'id' => 'hero_default_2',
            'title' => 'Exotic Indoor Plants',
            'subtitle' => 'The best choice for fresher air circulation and minimalist aesthetics.',
            'buttonText' => 'View Products',
            'buttonLink' => '#shop',
            'mediaType' => 'IMAGE',
            'mediaUrl' => 'img/slide2.jpeg',
            'posterUrl' => 'img/slide2.jpeg',
            'active' => true,
        ],
        [
            'id' => 'hero_default_3',
            'title' => 'Rare Monstera Collection',
            'subtitle' => 'Get unique Monstera varieties rarely found elsewhere.',
            'buttonText' => 'Check Plants',
            'buttonLink' => '#shop',
            'mediaType' => 'IMAGE',
            'mediaUrl' => 'img/slide3.jpeg',
            'posterUrl' => 'img/slide3.jpeg',
            'active' => true,
        ],
    ];
}

function taqi_hero_load_slides(): array
{
    $path = taqi_hero_data_path();
    if (!is_file($path)) {
        return taqi_hero_default_slides();
    }
    $raw = @file_get_contents($path);
    $decoded = $raw !== false ? json_decode($raw, true) : null;
    if (!is_array($decoded)) {
        return taqi_hero_default_slides();
    }
    return array_values($decoded);
}

function taqi_hero_save_slides(array $slides): void
{
    $path = taqi_hero_data_path();
    $dir = dirname($path);
    if (!is_dir($dir) && !mkdir($dir, 0755, true) && !is_dir($dir)) {
        taqi_json_response(['success' => false, 'message' => 'Gagal membuat folder data banner.'], 500);
    }
    $json = json_encode(array_values($slides), JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    if ($json === false || @file_put_contents($path, $json . "\n", LOCK_EX) === false) {
        taqi_json_response(['success' => false, 'message' => 'Gagal menyimpan file konfigurasi hero-slides.json.'], 500);
    }
}

function taqi_hero_ini_bytes(string $iniValue): int
{
    $val = trim($iniValue);
    if ($val === '') {
        return 0;
    }
    $last = strtolower($val[strlen($val) - 1]);
    $num = (int) $val;
    switch ($last) {
        case 'g':
            return $num * 1024 * 1024 * 1024;
        case 'm':
            return $num * 1024 * 1024;
        case 'k':
            return $num * 1024;
        default:
            return $num;
    }
}

function taqi_hero_is_safe_media_url(string $url): bool
{
    $u = trim($url);
    if ($u === '') {
        return false;
    }
    if (strpos($u, '..') !== false) {
        return false;
    }
    if (preg_match('#^(https?://|img/)#i', $u)) {
        return true;
    }
    return false;
}

function taqi_hero_is_safe_link(string $link): bool
{
    $l = trim($link);
    if ($l === '') {
        return true;
    }
    if (preg_match('/^(javascript|data|vbscript):/i', $l)) {
        return false;
    }
    return true;
}

function taqi_hero_cleanup_local_file(string $relPath): void
{
    $norm = ltrim(str_replace('\\', '/', trim($relPath)), '/');
    if (strpos($norm, 'img/hero/') !== 0 || strpos($norm, '..') !== false) {
        return;
    }
    $heroRoot = realpath(dirname(__DIR__) . '/img/hero');
    $target = realpath(dirname(__DIR__) . '/' . $norm);
    if ($heroRoot && $target && strpos($target, $heroRoot) === 0 && is_file($target)) {
        @unlink($target);
    }
}

$contentType = $_SERVER['CONTENT_TYPE'] ?? '';
$contentLen = (int) ($_SERVER['CONTENT_LENGTH'] ?? 0);
if (stripos($contentType, 'application/json') === false && empty($_POST) && empty($_FILES) && $contentLen > 0) {
    taqi_json_response([
        'success' => false,
        'message' => 'Ukuran file yang dikirim melebihi batas post_max_size server PHP (' . ini_get('post_max_size') . '). Perkecil video atau gunakan URL video langsung.'
    ], 413);
}

$input = [];
if (stripos($contentType, 'application/json') !== false) {
    $rawBody = file_get_contents('php://input');
    $decodedBody = json_decode((string) $rawBody, true);
    if (is_array($decodedBody)) {
        $input = $decodedBody;
    }
} else {
    $input = $_POST;
}

$action = trim((string) ($input['action'] ?? 'list'));
$uploadMax = taqi_hero_ini_bytes((string) ini_get('upload_max_filesize'));
$postMax = taqi_hero_ini_bytes((string) ini_get('post_max_size'));
$effectiveMax = ($uploadMax > 0 && $postMax > 0) ? min($uploadMax, $postMax) : max($uploadMax, $postMax);

switch ($action) {
    case 'list':
        $slides = taqi_hero_load_slides();
        taqi_json_response([
            'success' => true,
            'slides' => $slides,
            'serverLimits' => [
                'uploadMaxFilesize' => (string) ini_get('upload_max_filesize'),
                'postMaxSize' => (string) ini_get('post_max_size'),
                'effectiveMaxBytes' => $effectiveMax,
            ],
        ]);
        break;

    case 'save_slide':
        $slides = taqi_hero_load_slides();
        $id = trim((string) ($input['id'] ?? ''));
        $title = trim((string) ($input['title'] ?? ''));
        $subtitle = trim((string) ($input['subtitle'] ?? ''));
        $buttonText = trim((string) ($input['buttonText'] ?? 'Explore Collection'));
        $buttonLink = trim((string) ($input['buttonLink'] ?? '#shop'));
        $mediaType = strtoupper(trim((string) ($input['mediaType'] ?? 'IMAGE')));
        $mediaUrlInput = trim((string) ($input['mediaUrl'] ?? ''));
        $posterUrlInput = trim((string) ($input['posterUrl'] ?? ''));
        $active = !isset($input['active']) || $input['active'] === '1' || $input['active'] === true || $input['active'] === 'true';

        if ($title === '') {
            taqi_json_response(['success' => false, 'message' => 'Judul banner wajib diisi.'], 400);
        }
        if (!in_array($mediaType, ['IMAGE', 'VIDEO'], true)) {
            taqi_json_response(['success' => false, 'message' => 'Tipe media harus IMAGE atau VIDEO.'], 400);
        }
        if (!taqi_hero_is_safe_link($buttonLink)) {
            taqi_json_response(['success' => false, 'message' => 'Link tombol tidak valid.'], 400);
        }

        $existingIndex = -1;
        foreach ($slides as $idx => $s) {
            if (($s['id'] ?? '') === $id && $id !== '') {
                $existingIndex = $idx;
                break;
            }
        }
        $oldSlide = $existingIndex >= 0 ? $slides[$existingIndex] : null;
        $finalMediaUrl = $mediaUrlInput;
        $finalPosterUrl = $posterUrlInput;

        try {
            if ($mediaType === 'IMAGE') {
                if (isset($_FILES['mediaFile']) && (int) ($_FILES['mediaFile']['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_NO_FILE) {
                    $finalMediaUrl = taqi_handle_image_upload($_FILES['mediaFile'], 'img/hero', 'hero_img', 5242880);
                }
                if ($finalMediaUrl === '' && $oldSlide && ($oldSlide['mediaType'] ?? '') === 'IMAGE') {
                    $finalMediaUrl = (string) ($oldSlide['mediaUrl'] ?? '');
                }
                if (!taqi_hero_is_safe_media_url($finalMediaUrl)) {
                    taqi_json_response(['success' => false, 'message' => 'Pilih file gambar atau masukkan path/URL gambar yang valid (img/... atau https://...).'], 400);
                }
                $finalPosterUrl = $finalMediaUrl;
            } else {
                if (isset($_FILES['videoFile']) && (int) ($_FILES['videoFile']['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_NO_FILE) {
                    $finalMediaUrl = taqi_handle_video_upload($_FILES['videoFile'], 'img/hero/videos', 'hero_vid', 52428800);
                }
                if ($finalMediaUrl === '' && $oldSlide && ($oldSlide['mediaType'] ?? '') === 'VIDEO') {
                    $finalMediaUrl = (string) ($oldSlide['mediaUrl'] ?? '');
                }
                if (!taqi_hero_is_safe_media_url($finalMediaUrl)) {
                    taqi_json_response(['success' => false, 'message' => 'Unggah file video (MP4/WebM/MOV) atau masukkan URL video yang valid (https://... atau img/...).'], 400);
                }

                if (isset($_FILES['posterFile']) && (int) ($_FILES['posterFile']['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_NO_FILE) {
                    $finalPosterUrl = taqi_handle_image_upload($_FILES['posterFile'], 'img/hero', 'hero_poster', 5242880);
                }
                if ($finalPosterUrl !== '' && !taqi_hero_is_safe_media_url($finalPosterUrl)) {
                    taqi_json_response(['success' => false, 'message' => 'URL poster gambar tidak valid.'], 400);
                }
            }
        } catch (RuntimeException $e) {
            taqi_json_response(['success' => false, 'message' => $e->getMessage()], 400);
        }

        $record = [
            'id' => $oldSlide ? $oldSlide['id'] : ('hero_' . bin2hex(random_bytes(5))),
            'title' => $title,
            'subtitle' => $subtitle,
            'buttonText' => $buttonText !== '' ? $buttonText : 'Explore Collection',
            'buttonLink' => $buttonLink !== '' ? $buttonLink : '#shop',
            'mediaType' => $mediaType,
            'mediaUrl' => $finalMediaUrl,
            'posterUrl' => $finalPosterUrl,
            'active' => $active,
        ];

        if ($oldSlide) {
            if (($oldSlide['mediaUrl'] ?? '') !== '' && $oldSlide['mediaUrl'] !== $finalMediaUrl) {
                taqi_hero_cleanup_local_file((string) $oldSlide['mediaUrl']);
            }
            if (($oldSlide['posterUrl'] ?? '') !== '' && $oldSlide['posterUrl'] !== $finalPosterUrl && $oldSlide['posterUrl'] !== $finalMediaUrl) {
                taqi_hero_cleanup_local_file((string) $oldSlide['posterUrl']);
            }
            $slides[$existingIndex] = $record;
        } else {
            $slides[] = $record;
        }

        taqi_hero_save_slides($slides);
        taqi_json_response([
            'success' => true,
            'message' => 'Slide Hero Banner berhasil disimpan.',
            'slide' => $record,
            'slides' => $slides,
        ]);
        break;

    case 'toggle_slide':
        $id = trim((string) ($input['id'] ?? ''));
        $slides = taqi_hero_load_slides();
        $found = false;
        foreach ($slides as &$s) {
            if (($s['id'] ?? '') === $id) {
                $s['active'] = !empty($input['active']);
                $found = true;
                break;
            }
        }
        unset($s);
        if (!$found) {
            taqi_json_response(['success' => false, 'message' => 'Slide tidak ditemukan.'], 404);
        }
        taqi_hero_save_slides($slides);
        taqi_json_response([
            'success' => true,
            'message' => 'Status slide diperbarui.',
            'slides' => $slides,
        ]);
        break;

    case 'reorder_slide':
        $id = trim((string) ($input['id'] ?? ''));
        $dir = strtolower(trim((string) ($input['direction'] ?? 'up')));
        $slides = taqi_hero_load_slides();
        $count = count($slides);
        $idxFound = -1;
        for ($i = 0; $i < $count; $i++) {
            if (($slides[$i]['id'] ?? '') === $id) {
                $idxFound = $i;
                break;
            }
        }
        if ($idxFound < 0) {
            taqi_json_response(['success' => false, 'message' => 'Slide tidak ditemukan.'], 404);
        }
        $swapIdx = $dir === 'down' ? $idxFound + 1 : $idxFound - 1;
        if ($swapIdx >= 0 && $swapIdx < $count) {
            $tmp = $slides[$idxFound];
            $slides[$idxFound] = $slides[$swapIdx];
            $slides[$swapIdx] = $tmp;
            taqi_hero_save_slides($slides);
        }
        taqi_json_response([
            'success' => true,
            'slides' => $slides,
        ]);
        break;

    case 'delete_slide':
        $id = trim((string) ($input['id'] ?? ''));
        $slides = taqi_hero_load_slides();
        $remaining = [];
        $deleted = null;
        foreach ($slides as $s) {
            if (($s['id'] ?? '') === $id && $deleted === null) {
                $deleted = $s;
                continue;
            }
            $remaining[] = $s;
        }
        if (!$deleted) {
            taqi_json_response(['success' => false, 'message' => 'Slide tidak ditemukan.'], 404);
        }
        if (!empty($deleted['mediaUrl'])) {
            taqi_hero_cleanup_local_file((string) $deleted['mediaUrl']);
        }
        if (!empty($deleted['posterUrl']) && $deleted['posterUrl'] !== ($deleted['mediaUrl'] ?? '')) {
            taqi_hero_cleanup_local_file((string) $deleted['posterUrl']);
        }
        taqi_hero_save_slides($remaining);
        taqi_json_response([
            'success' => true,
            'message' => 'Slide berhasil dihapus.',
            'slides' => $remaining,
        ]);
        break;

    default:
        taqi_json_response(['success' => false, 'message' => 'Aksi tidak dikenal.'], 400);
}
