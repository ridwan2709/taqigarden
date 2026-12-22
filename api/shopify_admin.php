<?php
/**
 * Authenticated Shopify Admin GraphQL Proxy for Taqi Garden Dashboard
 * Keeps SHOPIFY_ADMIN_TOKEN (shpat_...) strictly on the server side.
 */

require_once __DIR__ . '/auth_guard.php';
require_once __DIR__ . '/upload_helper.php';

$secrets = taqi_load_secrets();
taqi_require_admin($secrets);

function shopify_admin_config(array $secrets): array
{
    $domain = trim((string) ($secrets['shopify_store_domain'] ?? ''));
    $domain = preg_replace('#^https?://#i', '', $domain);
    $domain = rtrim((string) $domain, '/');
    $clientId = trim((string) ($secrets['shopify_client_id'] ?? ''));
    $clientSecret = trim((string) ($secrets['shopify_client_secret'] ?? ''));
    $token = trim((string) ($secrets['shopify_admin_token'] ?? ''));
    $version = trim((string) ($secrets['shopify_api_version'] ?? '2025-01'));

    $hasClientCreds = (
        $clientId !== '' &&
        $clientSecret !== '' &&
        strpos($clientId, 'YOUR_SHOPIFY') === false &&
        strpos($clientSecret, 'YOUR_SHOPIFY') === false
    );
    $hasManualToken = (
        $token !== '' &&
        strpos($token, 'YOUR_ADMIN_ACCESS_TOKEN') === false
    );

    return [
        'domain' => $domain,
        'client_id' => $clientId,
        'client_secret' => $clientSecret,
        'has_client_creds' => $hasClientCreds,
        'token' => $token,
        'version' => $version !== '' ? $version : '2025-01',
        'configured' => (
            $domain !== '' &&
            strpos($domain, 'YOUR_STORE') === false &&
            ($hasClientCreds || $hasManualToken)
        ),
    ];
}

function shopify_token_cache_path(): string
{
    return dirname(__DIR__) . '/config/shopify_token_cache.json';
}

function shopify_fetch_client_credentials_token(array $cfg): string
{
    $tokenUrl = 'https://' . $cfg['domain'] . '/admin/oauth/access_token';
    $body = http_build_query([
        'grant_type' => 'client_credentials',
        'client_id' => $cfg['client_id'],
        'client_secret' => $cfg['client_secret'],
    ]);

    $res = taqi_http_request(
        $tokenUrl,
        'POST',
        ['Content-Type' => 'application/x-www-form-urlencoded'],
        $body
    );

    $decoded = json_decode($res['body'], true);
    if ($res['status'] < 200 || $res['status'] >= 300 || !is_array($decoded) || empty($decoded['access_token'])) {
        $errDetail = is_array($decoded)
            ? ($decoded['error_description'] ?? $decoded['error'] ?? $res['body'])
            : ($res['error'] ?? ('HTTP ' . $res['status']));
        taqi_json_response([
            'success' => false,
            'message' => 'Gagal mengambil token Admin Shopify via Client Credentials: ' . $errDetail
        ], 401);
    }

    $expiresIn = isset($decoded['expires_in']) ? (int) $decoded['expires_in'] : 86400;
    $cacheData = [
        'client_hash' => hash('sha256', $cfg['domain'] . '|' . $cfg['client_id']),
        'access_token' => (string) $decoded['access_token'],
        'scope' => (string) ($decoded['scope'] ?? ''),
        'expires_at' => time() + max(300, $expiresIn),
        'updated_at' => date('c'),
    ];

    @file_put_contents(
        shopify_token_cache_path(),
        json_encode($cacheData, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES),
        LOCK_EX
    );

    return $cacheData['access_token'];
}

function shopify_get_active_token(array $cfg, bool $forceRefresh = false): string
{
    if (!empty($cfg['has_client_creds'])) {
        $expectedHash = hash('sha256', $cfg['domain'] . '|' . $cfg['client_id']);
        $cachePath = shopify_token_cache_path();

        if (!$forceRefresh && is_file($cachePath)) {
            $raw = @file_get_contents($cachePath);
            $cached = json_decode((string) $raw, true);
            if (
                is_array($cached) &&
                !empty($cached['access_token']) &&
                ($cached['client_hash'] ?? '') === $expectedHash &&
                (int) ($cached['expires_at'] ?? 0) > (time() + 120)
            ) {
                return (string) $cached['access_token'];
            }
        }

        return shopify_fetch_client_credentials_token($cfg);
    }

    return $cfg['token'];
}

function shopify_inspect_active_scopes(array $cfg, string $token): string
{
    $endpoint = 'https://' . $cfg['domain'] . '/admin/api/' . $cfg['version'] . '/graphql.json';
    $res = taqi_http_request(
        $endpoint,
        'POST',
        [
            'Content-Type' => 'application/json',
            'X-Shopify-Access-Token' => $token,
        ],
        json_encode(['query' => '{ currentAppInstallation { accessScopes { handle } } }'])
    );

    if ($res['status'] !== 200) {
        return '';
    }
    $decoded = json_decode($res['body'], true);
    $scopes = $decoded['data']['currentAppInstallation']['accessScopes'] ?? [];
    if (!is_array($scopes) || count($scopes) === 0) {
        return 'tidak ada scope aktif sama sekali';
    }
    $handles = array_map(function ($s) {
        return $s['handle'] ?? '';
    }, $scopes);
    return implode(', ', array_filter($handles));
}

function shopify_admin_graphql_raw(array $cfg, string $query, array $variables = [], bool $retried = false): array
{
    if (!$cfg['configured']) {
        return [
            'ok' => false,
            'status' => 400,
            'code' => 'NOT_CONFIGURED',
            'message' => 'Konfigurasi Shopify Admin di config/secrets.php belum diisi.',
        ];
    }

    $activeToken = shopify_get_active_token($cfg, $retried);
    $endpoint = 'https://' . $cfg['domain'] . '/admin/api/' . $cfg['version'] . '/graphql.json';
    $payload = ['query' => $query];
    if (!empty($variables)) {
        $payload['variables'] = $variables;
    }

    $res = taqi_http_request(
        $endpoint,
        'POST',
        [
            'Content-Type' => 'application/json',
            'X-Shopify-Access-Token' => $activeToken,
        ],
        json_encode($payload)
    );

    if ($res['status'] === 401 && !empty($cfg['has_client_creds']) && !$retried) {
        return shopify_admin_graphql_raw($cfg, $query, $variables, true);
    }

    if ($res['status'] < 200 || $res['status'] >= 300) {
        $detail = $res['error'] ? (' (' . $res['error'] . ')') : '';
        return [
            'ok' => false,
            'status' => $res['status'] >= 400 ? $res['status'] : 502,
            'message' => 'Shopify Admin API HTTP ' . $res['status'] . $detail,
        ];
    }

    $decoded = json_decode($res['body'], true);
    if (!is_array($decoded)) {
        return [
            'ok' => false,
            'status' => 502,
            'message' => 'Respons Shopify Admin API bukan JSON yang valid.',
        ];
    }

    if (!empty($decoded['errors'])) {
        $msgs = array_map(function ($err) {
            return is_array($err) ? ($err['message'] ?? json_encode($err)) : (string) $err;
        }, $decoded['errors']);
        $combined = implode('; ', $msgs);

        if (stripos($combined, 'Access denied') !== false) {
            $activeScopes = shopify_inspect_active_scopes($cfg, $activeToken);
            $scopeHint = $activeScopes !== '' ? (' | Scope aktif pada token ini: [' . $activeScopes . ']') : '';
            return [
                'ok' => false,
                'status' => 400,
                'message' => 'Shopify GraphQL error: ' . $combined . $scopeHint . '. Pastikan di Dev Dashboard sudah Release versi terbaru dan App sudah di-Install/Update di toko.',
            ];
        }

        return [
            'ok' => false,
            'status' => 400,
            'message' => 'Shopify GraphQL error: ' . $combined,
        ];
    }

    return [
        'ok' => true,
        'data' => $decoded['data'] ?? [],
    ];
}

function shopify_admin_graphql(array $cfg, string $query, array $variables = [], bool $retried = false): array
{
    $result = shopify_admin_graphql_raw($cfg, $query, $variables, $retried);
    if (empty($result['ok'])) {
        $resp = ['success' => false, 'message' => $result['message'] ?? 'Shopify GraphQL error'];
        if (!empty($result['code'])) {
            $resp['code'] = $result['code'];
        }
        taqi_json_response($resp, (int) ($result['status'] ?? 400));
    }
    return $result['data'] ?? [];
}

function shopify_check_user_errors(array $block, string $key): void
{
    $userErrors = $block[$key]['userErrors'] ?? [];
    if (!empty($userErrors)) {
        $msgs = array_map(function ($err) {
            return $err['message'] ?? 'Unknown Shopify error';
        }, $userErrors);
        taqi_json_response([
            'success' => false,
            'message' => implode('; ', $msgs)
        ], 400);
    }
}

function shopify_upload_staged_file(array $cfg, string $filePath, string $mime, string $filename, int $size): string
{
    $stagedMutation = <<<'GQL'
mutation StagedUploadsCreate($input: [StagedUploadInput!]!) {
  stagedUploadsCreate(input: $input) {
    stagedTargets {
      url
      resourceUrl
      parameters {
        name
        value
      }
    }
    userErrors {
      field
      message
    }
  }
}
GQL;

    $data = shopify_admin_graphql($cfg, $stagedMutation, [
        'input' => [[
            'filename' => $filename,
            'mimeType' => $mime,
            'httpMethod' => 'POST',
            'resource' => 'IMAGE',
            'fileSize' => (string) $size,
        ]],
    ]);
    shopify_check_user_errors($data, 'stagedUploadsCreate');

    $target = $data['stagedUploadsCreate']['stagedTargets'][0] ?? null;
    if (!$target || empty($target['url']) || empty($target['resourceUrl'])) {
        throw new RuntimeException('Gagal menyiapkan staged upload ke Shopify.');
    }

    if (!function_exists('curl_init')) {
        throw new RuntimeException('Ekstensi PHP cURL diperlukan untuk mengunggah gambar ke Shopify.');
    }

    $postFields = [];
    foreach (($target['parameters'] ?? []) as $param) {
        $postFields[$param['name']] = $param['value'];
    }
    $postFields['file'] = new CURLFile($filePath, $mime, $filename);

    $ch = curl_init($target['url']);
    curl_setopt_array($ch, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_POST => true,
        CURLOPT_POSTFIELDS => $postFields,
        CURLOPT_TIMEOUT => 30,
        CURLOPT_SSL_VERIFYPEER => true,
    ]);
    curl_exec($ch);
    $uploadStatus = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
    $uploadErr = curl_error($ch);
    curl_close($ch);

    if ($uploadStatus < 200 || $uploadStatus >= 300) {
        throw new RuntimeException('Gagal mengirim file gambar ke Shopify CDN (HTTP ' . $uploadStatus . ' ' . $uploadErr . ').');
    }

    return (string) $target['resourceUrl'];
}

function shopify_upload_staged_image(array $cfg, array $file): string
{
    $errorCode = (int) ($file['error'] ?? UPLOAD_ERR_NO_FILE);
    if ($errorCode !== UPLOAD_ERR_OK) {
        throw new RuntimeException('File gambar tidak valid (kode: ' . $errorCode . ').');
    }

    $tmpName = (string) ($file['tmp_name'] ?? '');
    if ($tmpName === '' || !is_uploaded_file($tmpName)) {
        throw new RuntimeException('Sumber file gambar tidak valid.');
    }

    $size = (int) ($file['size'] ?? 0);
    if ($size <= 0 || $size > 5242880) {
        throw new RuntimeException('Ukuran gambar maksimal 5MB.');
    }

    $mime = taqi_detect_image_mime($tmpName);
    $allowed = [
        'image/jpeg' => 'jpg',
        'image/png' => 'png',
        'image/gif' => 'gif',
        'image/webp' => 'webp',
    ];
    if (!isset($allowed[$mime])) {
        throw new RuntimeException('Format gambar harus JPG, PNG, GIF, atau WebP.');
    }

    $filename = 'plant_' . bin2hex(random_bytes(6)) . '.' . $allowed[$mime];
    return shopify_upload_staged_file($cfg, $tmpName, $mime, $filename, $size);
}

function shopify_upload_local_image(array $cfg, string $pathOrUrl): ?string
{
    $raw = trim($pathOrUrl);
    if ($raw === '') {
        return null;
    }

    // Jika URL HTTPS eksternal (bukan localhost/.test), gunakan langsung sebagai originalSource
    if (preg_match('#^https?://#i', $raw)) {
        $host = (string) parse_url($raw, PHP_URL_HOST);
        $isLocal = ($host === 'localhost' || $host === '127.0.0.1' || substr($host, -5) === '.test');
        if (!$isLocal && stripos($raw, 'https://') === 0) {
            return $raw;
        }
        $urlPath = (string) parse_url($raw, PHP_URL_PATH);
        $raw = ltrim($urlPath, '/');
    }

    $rel = ltrim(str_replace('\\', '/', $raw), '/');
    $imgRoot = realpath(dirname(__DIR__) . '/img');
    $resolved = realpath(dirname(__DIR__) . '/' . $rel);
    if ($imgRoot === false || $resolved === false) {
        return null;
    }

    $normRoot = rtrim(str_replace('\\', '/', $imgRoot), '/') . '/';
    $normFile = str_replace('\\', '/', $resolved);
    if (stripos($normFile, $normRoot) !== 0 || !is_file($resolved)) {
        return null;
    }

    $size = (int) @filesize($resolved);
    if ($size <= 0 || $size > 5242880) {
        return null;
    }

    $mime = taqi_detect_image_mime($resolved);
    $allowed = [
        'image/jpeg' => 'jpg',
        'image/png' => 'png',
        'image/gif' => 'gif',
        'image/webp' => 'webp',
    ];
    if (!isset($allowed[$mime])) {
        return null;
    }

    $filename = 'legacy_' . bin2hex(random_bytes(5)) . '.' . $allowed[$mime];
    return shopify_upload_staged_file($cfg, $resolved, $mime, $filename, $size);
}

function shopify_publish_to_channels(array $cfg, string $productId): array
{
    if ($productId === '') {
        return ['published' => false, 'note' => 'Product ID kosong'];
    }

    $pubQuery = <<<'GQL'
query ListPublications {
  publications(first: 20) {
    edges {
      node {
        id
        name
      }
    }
  }
}
GQL;
    $pubRes = shopify_admin_graphql_raw($cfg, $pubQuery);
    if (empty($pubRes['ok'])) {
        return [
            'published' => false,
            'note' => 'Produk tersimpan, tetapi perlu centang channel Headless manual di Shopify Admin (butuh scope read_publications & write_publications).'
        ];
    }

    $edges = $pubRes['data']['publications']['edges'] ?? [];
    $targetIds = [];
    $allIds = [];
    foreach ($edges as $edge) {
        $id = (string) ($edge['node']['id'] ?? '');
        $name = strtolower((string) ($edge['node']['name'] ?? ''));
        if ($id === '') {
            continue;
        }
        $allIds[] = $id;
        if (strpos($name, 'headless') !== false || strpos($name, 'online store') !== false) {
            $targetIds[] = $id;
        }
    }

    $selectedIds = !empty($targetIds) ? $targetIds : $allIds;
    if (empty($selectedIds)) {
        return ['published' => false, 'note' => 'Sales channel publikasi tidak ditemukan.'];
    }

    $pubInputs = array_map(function ($id) {
        return ['publicationId' => $id];
    }, $selectedIds);

    $pubMutation = <<<'GQL'
mutation PublishablePublish($id: ID!, $input: [PublicationInput!]!) {
  publishablePublish(id: $id, input: $input) {
    publishable {
      availablePublicationsCount {
        count
      }
    }
    userErrors {
      field
      message
    }
  }
}
GQL;

    $mutRes = shopify_admin_graphql_raw($cfg, $pubMutation, [
        'id' => $productId,
        'input' => $pubInputs,
    ]);
    if (empty($mutRes['ok']) || !empty($mutRes['data']['publishablePublish']['userErrors'])) {
        return [
            'published' => false,
            'note' => 'Produk tersimpan, tetapi publikasi otomatis belum aktif (centang Headless di Shopify Admin atau tambahkan scope write_publications).'
        ];
    }

    return ['published' => true, 'note' => 'Otomatis tayang di sales channel Headless.'];
}

function shopify_finalize_variant_and_stock(
    array $cfg,
    string $productId,
    string $variantId,
    string $inventoryItemId,
    string $price,
    string $sku,
    $stockRaw,
    string $status,
    string $compareAtPrice = '',
    bool $updateComparePrice = false
): array {
    if ($productId !== '' && $variantId !== '') {
        $variantPayload = [
            'id' => $variantId,
            'price' => number_format((float) $price, 2, '.', ''),
            'inventoryItem' => [
                'tracked' => true,
            ],
        ];
        if ($sku !== '') {
            $variantPayload['inventoryItem']['sku'] = $sku;
        }
        if ($updateComparePrice) {
            if ($compareAtPrice !== '' && is_numeric($compareAtPrice) && (float) $compareAtPrice > (float) $price) {
                $variantPayload['compareAtPrice'] = number_format((float) $compareAtPrice, 2, '.', '');
            } else {
                $variantPayload['compareAtPrice'] = null;
            }
        }

        $variantMutation = <<<'GQL'
mutation ProductVariantsBulkUpdate($productId: ID!, $variants: [ProductVariantsBulkInput!]!) {
  productVariantsBulkUpdate(productId: $productId, variants: $variants) {
    productVariants {
      id
      inventoryItem {
        id
      }
    }
    userErrors {
      field
      message
    }
  }
}
GQL;
        $vData = shopify_admin_graphql($cfg, $variantMutation, [
            'productId' => $productId,
            'variants' => [$variantPayload],
        ]);
        shopify_check_user_errors($vData, 'productVariantsBulkUpdate');

        if ($inventoryItemId === '') {
            $inventoryItemId = (string) ($vData['productVariantsBulkUpdate']['productVariants'][0]['inventoryItem']['id'] ?? '');
        }
    }

    if ($inventoryItemId !== '' && $stockRaw !== null && $stockRaw !== '') {
        shopify_set_inventory($cfg, $inventoryItemId, (int) $stockRaw);
    }

    if ($status === 'ACTIVE' && $productId !== '') {
        return shopify_publish_to_channels($cfg, $productId);
    }

    return ['published' => false, 'note' => ''];
}

function shopify_get_primary_location_id(array $cfg): ?string
{
    $query = <<<'GQL'
query PrimaryLocation {
  locations(first: 1) {
    edges {
      node {
        id
      }
    }
  }
}
GQL;
    $data = shopify_admin_graphql($cfg, $query);
    return $data['locations']['edges'][0]['node']['id'] ?? null;
}

function shopify_set_inventory_batch(array $cfg, array $items): void
{
    if (empty($items)) {
        return;
    }
    $locationId = shopify_get_primary_location_id($cfg);
    if (!$locationId) {
        return;
    }

    $quantities = [];
    foreach ($items as $entry) {
        $invId = trim((string) ($entry['inventoryItemId'] ?? ''));
        if ($invId === '' || !isset($entry['quantity']) || $entry['quantity'] === '') {
            continue;
        }
        $quantities[] = [
            'inventoryItemId' => $invId,
            'locationId' => $locationId,
            'quantity' => max(0, (int) $entry['quantity']),
        ];
    }
    if (empty($quantities)) {
        return;
    }

    $mutation = <<<'GQL'
mutation InventorySetQuantities($input: InventorySetQuantitiesInput!) {
  inventorySetQuantities(input: $input) {
    inventoryAdjustmentGroup {
      reason
    }
    userErrors {
      field
      message
    }
  }
}
GQL;

    $data = shopify_admin_graphql($cfg, $mutation, [
        'input' => [
            'name' => 'available',
            'reason' => 'correction',
            'ignoreCompareQuantity' => true,
            'quantities' => $quantities,
        ],
    ]);
    shopify_check_user_errors($data, 'inventorySetQuantities');
}

function shopify_set_inventory(array $cfg, string $inventoryItemId, int $quantity): void
{
    shopify_set_inventory_batch($cfg, [[
        'inventoryItemId' => $inventoryItemId,
        'quantity' => $quantity,
    ]]);
}

function shopify_map_media_edges(array $mediaEdges): array
{
    $mediaItems = [];
    foreach ($mediaEdges as $mEdge) {
        $mNode = $mEdge['node'] ?? [];
        $mId = (string) ($mNode['id'] ?? '');
        $mType = strtoupper((string) ($mNode['mediaContentType'] ?? ''));
        if ($mId === '') {
            continue;
        }
        $mStatus = strtoupper((string) ($mNode['status'] ?? 'READY'));
        $errors = $mNode['mediaErrors'] ?? [];
        $errorMessages = [];
        if (is_array($errors)) {
            foreach ($errors as $err) {
                $msg = trim((string) ($err['message'] ?? ($err['details'] ?? ($err['code'] ?? ''))));
                if ($msg !== '') {
                    $errorMessages[] = $msg;
                }
            }
        }
        $errorSummary = implode('; ', $errorMessages);

        if ($mType === 'VIDEO') {
            $videoUrl = '';
            foreach (($mNode['sources'] ?? []) as $src) {
                if (!empty($src['url']) && stripos((string) ($src['mimeType'] ?? ''), 'mp4') !== false) {
                    $videoUrl = (string) $src['url'];
                    break;
                }
            }
            if ($videoUrl === '' && !empty($mNode['sources'][0]['url'])) {
                $videoUrl = (string) $mNode['sources'][0]['url'];
            }
            if ($videoUrl === '' && !empty($mNode['originalSource']['url'])) {
                $videoUrl = (string) $mNode['originalSource']['url'];
            }
            $mediaItems[] = [
                'id' => $mId,
                'type' => 'VIDEO',
                'status' => $mStatus,
                'errorMessage' => $errorSummary,
                'thumbUrl' => (string) ($mNode['preview']['image']['url'] ?? ''),
                'previewStatus' => strtoupper((string) ($mNode['preview']['status'] ?? '')),
                'videoUrl' => $videoUrl,
            ];
        } elseif (!empty($mNode['image']['url']) || $mType === 'IMAGE') {
            $mediaItems[] = [
                'id' => $mId,
                'type' => 'IMAGE',
                'status' => $mStatus,
                'errorMessage' => $errorSummary,
                'thumbUrl' => (string) ($mNode['image']['url'] ?? ''),
                'videoUrl' => '',
            ];
        }
    }
    return $mediaItems;
}

$cfg = shopify_admin_config($secrets);
$contentType = $_SERVER['CONTENT_TYPE'] ?? '';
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

$action = trim((string) ($input['action'] ?? ''));

switch ($action) {
    case 'status':
        taqi_json_response([
            'success' => true,
            'configured' => $cfg['configured'],
            'storeDomain' => $cfg['domain'],
        ]);
        break;

    case 'list_products':
        $first = isset($input['first']) ? max(1, min(100, (int) $input['first'])) : 12;
        $last = isset($input['last']) ? max(1, min(100, (int) $input['last'])) : null;
        $after = !empty($input['after']) ? (string) $input['after'] : null;
        $before = !empty($input['before']) ? (string) $input['before'] : null;
        $search = trim((string) ($input['search'] ?? ''));
        $statusFilter = trim((string) ($input['status'] ?? 'ALL'));

        $queryParts = [];
        if ($statusFilter !== '' && $statusFilter !== 'ALL') {
            $queryParts[] = 'status:' . strtolower($statusFilter);
        }
        if ($search !== '') {
            $safeSearch = preg_replace('/["\\\\:()]/', ' ', $search);
            $queryParts[] = '(title:*' . trim((string) $safeSearch) . '* OR product_type:*' . trim((string) $safeSearch) . '*)';
        }
        $queryString = implode(' AND ', $queryParts);

        $gql = <<<'GQL'
query AdminProducts($first: Int, $after: String, $last: Int, $before: String, $query: String) {
  products(first: $first, after: $after, last: $last, before: $before, query: $query, sortKey: UPDATED_AT, reverse: true) {
    pageInfo {
      hasNextPage
      hasPreviousPage
      startCursor
      endCursor
    }
    edges {
      node {
        id
        handle
        title
        descriptionHtml
        productType
        vendor
        status
        tags
        totalInventory
        updatedAt
        featuredImage {
          url
          altText
        }
        media(first: 15) {
          edges {
            node {
              id
              mediaContentType
              status
              mediaErrors {
                code
                details
                message
              }
              ... on MediaImage {
                image {
                  url
                  altText
                }
              }
              ... on Video {
                originalSource {
                  url
                }
                preview {
                  status
                  image {
                    url
                  }
                }
                sources {
                  url
                  mimeType
                }
              }
            }
          }
        }
        options(first: 5) {
          id
          name
          values
        }
        variants(first: 25) {
          edges {
            node {
              id
              title
              price
              compareAtPrice
              sku
              inventoryQuantity
              selectedOptions {
                name
                value
              }
              inventoryItem {
                id
                tracked
              }
            }
          }
        }
      }
    }
  }
}
GQL;

        $vars = ($last && $before)
            ? ['last' => $last, 'before' => $before, 'query' => $queryString !== '' ? $queryString : null]
            : ['first' => $first, 'after' => $after, 'query' => $queryString !== '' ? $queryString : null];

        $data = shopify_admin_graphql($cfg, $gql, $vars);
        $conn = $data['products'] ?? [];
        $items = array_map(function ($edge) {
            $n = $edge['node'];
            $variants = array_map(function ($vEdge) {
                return $vEdge['node'];
            }, $n['variants']['edges'] ?? []);
            $firstVariant = $variants[0] ?? null;

            $mediaItems = shopify_map_media_edges($n['media']['edges'] ?? []);

            $variantsList = [];
            $pricesNum = [];
            foreach ($variants as $v) {
                $vPrice = (string) ($v['price'] ?? '0.00');
                $pricesNum[] = (float) $vPrice;
                $selOpts = $v['selectedOptions'] ?? [];
                $variantsList[] = [
                    'id' => $v['id'] ?? '',
                    'title' => $v['title'] ?? '',
                    'price' => $vPrice,
                    'compareAtPrice' => $v['compareAtPrice'] ?? null,
                    'sku' => $v['sku'] ?? '',
                    'inventoryQuantity' => (int) ($v['inventoryQuantity'] ?? 0),
                    'inventoryItemId' => $v['inventoryItem']['id'] ?? null,
                    'selectedOptions' => $selOpts,
                ];
            }
            $priceMin = !empty($pricesNum) ? min($pricesNum) : (float) ($firstVariant['price'] ?? 0);
            $priceMax = !empty($pricesNum) ? max($pricesNum) : $priceMin;

            return [
                'id' => $n['id'],
                'handle' => $n['handle'],
                'title' => $n['title'],
                'descriptionHtml' => $n['descriptionHtml'] ?? '',
                'productType' => $n['productType'] ?? '',
                'vendor' => $n['vendor'] ?? '',
                'status' => $n['status'] ?? 'DRAFT',
                'tags' => $n['tags'] ?? [],
                'totalInventory' => (int) ($n['totalInventory'] ?? 0),
                'updatedAt' => $n['updatedAt'] ?? '',
                'imageUrl' => $n['featuredImage']['url'] ?? '',
                'mediaItems' => $mediaItems,
                'options' => $n['options'] ?? [],
                'variants' => $variantsList,
                'variantCount' => count($variantsList),
                'priceMin' => number_format($priceMin, 2, '.', ''),
                'priceMax' => number_format($priceMax, 2, '.', ''),
                'variantId' => $firstVariant['id'] ?? null,
                'price' => $firstVariant['price'] ?? '0.00',
                'compareAtPrice' => $firstVariant['compareAtPrice'] ?? null,
                'sku' => $firstVariant['sku'] ?? '',
                'inventoryQuantity' => (int) ($firstVariant['inventoryQuantity'] ?? 0),
                'inventoryItemId' => $firstVariant['inventoryItem']['id'] ?? null,
            ];
        }, $conn['edges'] ?? []);

        taqi_json_response([
            'success' => true,
            'items' => $items,
            'pageInfo' => $conn['pageInfo'] ?? [
                'hasNextPage' => false,
                'hasPreviousPage' => false,
                'startCursor' => null,
                'endCursor' => null,
            ],
        ]);
        break;

    case 'prepare_staged_upload':
        $resource = strtoupper(trim((string) ($input['resource'] ?? 'VIDEO')));
        $filename = preg_replace('/[^A-Za-z0-9._-]/', '_', (string) ($input['filename'] ?? 'media.mp4'));
        $mimeType = strtolower(trim((string) ($input['mimeType'] ?? 'video/mp4')));
        $fileSize = (int) ($input['fileSize'] ?? 0);

        if (!in_array($resource, ['VIDEO', 'IMAGE'], true)) {
            taqi_json_response(['success' => false, 'message' => 'Resource media tidak didukung.'], 400);
        }

        $allowedVideoMimes = ['video/mp4', 'video/quicktime', 'video/webm'];
        $allowedImageMimes = ['image/jpeg', 'image/png', 'image/gif', 'image/webp'];
        if ($resource === 'VIDEO') {
            if (!in_array($mimeType, $allowedVideoMimes, true)) {
                taqi_json_response(['success' => false, 'message' => 'Format video harus MP4, MOV, atau WebM.'], 400);
            }
            if ($fileSize <= 0 || $fileSize > 104857600) {
                taqi_json_response(['success' => false, 'message' => 'Ukuran video harus antara 1 byte hingga 100MB.'], 400);
            }
        } else {
            if (!in_array($mimeType, $allowedImageMimes, true)) {
                taqi_json_response(['success' => false, 'message' => 'Format gambar harus JPG, PNG, GIF, atau WebP.'], 400);
            }
            if ($fileSize <= 0 || $fileSize > 5242880) {
                taqi_json_response(['success' => false, 'message' => 'Ukuran gambar maksimal 5MB.'], 400);
            }
        }

        $stagedMutation = <<<'GQL'
mutation StagedUploadsCreate($input: [StagedUploadInput!]!) {
  stagedUploadsCreate(input: $input) {
    stagedTargets {
      url
      resourceUrl
      parameters {
        name
        value
      }
    }
    userErrors {
      field
      message
    }
  }
}
GQL;
        $sData = shopify_admin_graphql($cfg, $stagedMutation, [
            'input' => [[
                'filename' => $filename !== '' ? $filename : ('upload_' . bin2hex(random_bytes(4)) . '.mp4'),
                'mimeType' => $mimeType,
                'httpMethod' => 'POST',
                'resource' => $resource,
                'fileSize' => (string) $fileSize,
            ]],
        ]);
        shopify_check_user_errors($sData, 'stagedUploadsCreate');
        $target = $sData['stagedUploadsCreate']['stagedTargets'][0] ?? null;
        if (!$target || empty($target['url']) || empty($target['resourceUrl'])) {
            taqi_json_response(['success' => false, 'message' => 'Gagal menyiapkan target upload Shopify.'], 500);
        }

        taqi_json_response([
            'success' => true,
            'target' => $target,
        ]);
        break;

    case 'delete_product_media':
        $productId = trim((string) ($input['productId'] ?? ''));
        $mediaIdsRaw = is_array($input['mediaIds'] ?? null) ? $input['mediaIds'] : [];
        $mediaIds = array_values(array_filter(array_map('strval', $mediaIdsRaw)));
        if ($productId === '' || empty($mediaIds)) {
            taqi_json_response(['success' => false, 'message' => 'ID produk dan media wajib diisi.'], 400);
        }

        $delMediaMutation = <<<'GQL'
mutation ProductDeleteMedia($productId: ID!, $mediaIds: [ID!]!) {
  productDeleteMedia(productId: $productId, mediaIds: $mediaIds) {
    deletedMediaIds
    mediaUserErrors {
      field
      message
    }
  }
}
GQL;
        $delData = shopify_admin_graphql($cfg, $delMediaMutation, [
            'productId' => $productId,
            'mediaIds' => $mediaIds,
        ]);
        $mediaErrors = $delData['productDeleteMedia']['mediaUserErrors'] ?? [];
        if (!empty($mediaErrors)) {
            $msgs = array_map(function ($err) {
                return $err['message'] ?? 'Gagal menghapus media';
            }, $mediaErrors);
            taqi_json_response(['success' => false, 'message' => implode('; ', $msgs)], 400);
        }

        taqi_json_response([
            'success' => true,
            'deletedMediaIds' => $delData['productDeleteMedia']['deletedMediaIds'] ?? [],
        ]);
        break;

    case 'get_product_media_status':
        $productId = trim((string) ($input['productId'] ?? ''));
        if ($productId === '') {
            taqi_json_response(['success' => false, 'message' => 'ID produk wajib diisi.'], 400);
        }

        $mediaStatusGql = <<<'GQL'
query ProductMediaStatus($id: ID!) {
  product(id: $id) {
    id
    featuredImage {
      url
      altText
    }
    media(first: 15) {
      edges {
        node {
          id
          mediaContentType
          status
          mediaErrors {
            code
            details
            message
          }
          ... on MediaImage {
            image {
              url
              altText
            }
          }
          ... on Video {
            originalSource {
              url
            }
            preview {
              status
              image {
                url
              }
            }
            sources {
              url
              mimeType
            }
          }
        }
      }
    }
  }
}
GQL;
        $msData = shopify_admin_graphql($cfg, $mediaStatusGql, ['id' => $productId]);
        $prodNode = $msData['product'] ?? null;
        if (!$prodNode) {
            taqi_json_response(['success' => false, 'message' => 'Produk Shopify tidak ditemukan.'], 404);
        }

        taqi_json_response([
            'success' => true,
            'productId' => $prodNode['id'] ?? $productId,
            'imageUrl' => $prodNode['featuredImage']['url'] ?? '',
            'mediaItems' => shopify_map_media_edges($prodNode['media']['edges'] ?? []),
        ]);
        break;

    case 'save_product':
        $productId = trim((string) ($input['id'] ?? ''));
        $variantId = trim((string) ($input['variantId'] ?? ''));
        $inventoryItemId = trim((string) ($input['inventoryItemId'] ?? ''));
        $title = trim((string) ($input['title'] ?? ''));
        $productType = trim((string) ($input['productType'] ?? ''));
        $vendor = trim((string) ($input['vendor'] ?? 'Taqi Garden'));
        $status = strtoupper(trim((string) ($input['status'] ?? 'ACTIVE')));
        $descriptionHtml = (string) ($input['descriptionHtml'] ?? '');
        $price = trim((string) ($input['price'] ?? '0'));
        $compareAtPriceRaw = trim((string) ($input['compareAtPrice'] ?? ''));
        $sku = trim((string) ($input['sku'] ?? ''));
        $stockRaw = $input['stock'] ?? null;
        $tagsRaw = trim((string) ($input['tags'] ?? ''));

        if ($title === '') {
            taqi_json_response(['success' => false, 'message' => 'Nama produk wajib diisi.'], 400);
        }
        if (!in_array($status, ['ACTIVE', 'DRAFT', 'ARCHIVED'], true)) {
            $status = 'ACTIVE';
        }
        if (!is_numeric($price) || (float) $price < 0) {
            taqi_json_response(['success' => false, 'message' => 'Harga produk tidak valid.'], 400);
        }
        if ($compareAtPriceRaw !== '') {
            if (!is_numeric($compareAtPriceRaw) || (float) $compareAtPriceRaw <= (float) $price) {
                taqi_json_response(['success' => false, 'message' => 'Harga coret (harga asli) harus lebih besar dari harga jual.'], 400);
            }
        }

        $tags = [];
        if ($tagsRaw !== '') {
            $tags = array_values(array_filter(array_map('trim', explode(',', $tagsRaw))));
        }

        // Parse Multi-Variant payload (jika diaktifkan dari Dashboard)
        $hasMultiVariants = false;
        $optionName = trim((string) ($input['optionName'] ?? 'Size'));
        if ($optionName === '') {
            $optionName = 'Size';
        }
        $multiVariantRows = [];
        if (!empty($input['variantsJson'])) {
            $decodedVars = json_decode((string) $input['variantsJson'], true);
            if (is_array($decodedVars) && count($decodedVars) > 0) {
                $seenNames = [];
                foreach ($decodedVars as $vr) {
                    $vName = trim((string) ($vr['name'] ?? ''));
                    $vPrice = trim((string) ($vr['price'] ?? ''));
                    $vCompare = trim((string) ($vr['compareAtPrice'] ?? ''));
                    $vStock = isset($vr['stock']) && $vr['stock'] !== '' ? (int) $vr['stock'] : 0;
                    $vSku = trim((string) ($vr['sku'] ?? ''));
                    $vId = trim((string) ($vr['id'] ?? ''));

                    if ($vName === '') {
                        taqi_json_response(['success' => false, 'message' => 'Nama setiap varian wajib diisi.'], 400);
                    }
                    $lowerKey = strtolower($vName);
                    if (isset($seenNames[$lowerKey])) {
                        taqi_json_response(['success' => false, 'message' => 'Nama varian tidak boleh duplikat: ' . $vName], 400);
                    }
                    $seenNames[$lowerKey] = true;

                    if (!is_numeric($vPrice) || (float) $vPrice < 0) {
                        taqi_json_response(['success' => false, 'message' => 'Harga tidak valid untuk varian: ' . $vName], 400);
                    }
                    if ($vCompare !== '' && (!is_numeric($vCompare) || (float) $vCompare <= (float) $vPrice)) {
                        taqi_json_response(['success' => false, 'message' => 'Harga coret harus lebih besar dari harga jual pada varian: ' . $vName], 400);
                    }

                    $multiVariantRows[] = [
                        'id' => $vId,
                        'name' => $vName,
                        'price' => number_format((float) $vPrice, 2, '.', ''),
                        'compareAtPrice' => $vCompare !== '' ? number_format((float) $vCompare, 2, '.', '') : null,
                        'stock' => max(0, $vStock),
                        'sku' => $vSku,
                    ];
                }
                $hasMultiVariants = true;
            }
        }

        $mediaInput = [];
        if (isset($_FILES['productImages']) && is_array($_FILES['productImages']['name'] ?? null)) {
            $imgCount = min(10, count($_FILES['productImages']['name']));
            for ($i = 0; $i < $imgCount; $i++) {
                if ((int) ($_FILES['productImages']['error'][$i] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK) {
                    continue;
                }
                $singleFile = [
                    'name' => $_FILES['productImages']['name'][$i],
                    'type' => $_FILES['productImages']['type'][$i],
                    'tmp_name' => $_FILES['productImages']['tmp_name'][$i],
                    'error' => $_FILES['productImages']['error'][$i],
                    'size' => $_FILES['productImages']['size'][$i],
                ];
                try {
                    $stagedUrl = shopify_upload_staged_image($cfg, $singleFile);
                    $mediaInput[] = [
                        'originalSource' => $stagedUrl,
                        'mediaContentType' => 'IMAGE',
                        'alt' => $title,
                    ];
                } catch (RuntimeException $e) {
                    taqi_json_response(['success' => false, 'message' => $e->getMessage()], 400);
                }
            }
        } elseif (isset($_FILES['productImage']) && (int) $_FILES['productImage']['error'] === UPLOAD_ERR_OK) {
            try {
                $stagedUrl = shopify_upload_staged_image($cfg, $_FILES['productImage']);
                $mediaInput[] = [
                    'originalSource' => $stagedUrl,
                    'mediaContentType' => 'IMAGE',
                    'alt' => $title,
                ];
            } catch (RuntimeException $e) {
                taqi_json_response(['success' => false, 'message' => $e->getMessage()], 400);
            }
        } elseif (!empty($input['imageUrl']) && filter_var((string) $input['imageUrl'], FILTER_VALIDATE_URL)) {
            $mediaInput[] = [
                'originalSource' => (string) $input['imageUrl'],
                'mediaContentType' => 'IMAGE',
                'alt' => $title,
            ];
        }

        if (!empty($input['stagedMediaJson'])) {
            $stagedList = json_decode((string) $input['stagedMediaJson'], true);
            if (is_array($stagedList)) {
                foreach (array_slice($stagedList, 0, 5) as $sm) {
                    $resUrl = trim((string) ($sm['resourceUrl'] ?? ''));
                    $mType = strtoupper(trim((string) ($sm['mediaContentType'] ?? 'VIDEO')));
                    if ($resUrl !== '' && filter_var($resUrl, FILTER_VALIDATE_URL) && stripos($resUrl, 'https://') === 0 && in_array($mType, ['VIDEO', 'IMAGE'], true)) {
                        $mediaInput[] = [
                            'originalSource' => $resUrl,
                            'mediaContentType' => $mType,
                            'alt' => $title,
                        ];
                    }
                }
            }
        }

        $productFields = [
            'title' => $title,
            'productType' => $productType,
            'vendor' => $vendor !== '' ? $vendor : 'Taqi Garden',
            'status' => $status,
            'descriptionHtml' => $descriptionHtml,
            'tags' => $tags,
        ];

        $isNewProduct = ($productId === '');
        $existingOptions = [];
        $existingVariantIds = [];

        if ($isNewProduct) {
            if ($hasMultiVariants) {
                $optValuesInput = [];
                foreach ($multiVariantRows as $vr) {
                    $optValuesInput[] = ['name' => $vr['name']];
                }
                $productFields['productOptions'] = [[
                    'name' => $optionName,
                    'values' => $optValuesInput,
                ]];
            }
            $createMutation = <<<'GQL'
mutation ProductCreate($product: ProductCreateInput!, $media: [CreateMediaInput!]) {
  productCreate(product: $product, media: $media) {
    product {
      id
      variants(first: 1) {
        edges {
          node {
            id
            inventoryItem {
              id
            }
          }
        }
      }
    }
    userErrors {
      field
      message
    }
  }
}
GQL;
            $createVars = ['product' => $productFields];
            if (!empty($mediaInput)) {
                $createVars['media'] = $mediaInput;
            }
            $data = shopify_admin_graphql($cfg, $createMutation, $createVars);
            shopify_check_user_errors($data, 'productCreate');

            $createdProduct = $data['productCreate']['product'] ?? [];
            $productId = (string) ($createdProduct['id'] ?? '');
            $variantNode = $createdProduct['variants']['edges'][0]['node'] ?? [];
            $variantId = (string) ($variantNode['id'] ?? '');
            $inventoryItemId = (string) ($variantNode['inventoryItem']['id'] ?? '');
        } else {
            $productFields['id'] = $productId;
            $updateMutation = <<<'GQL'
mutation ProductUpdate($product: ProductUpdateInput!, $media: [CreateMediaInput!]) {
  productUpdate(product: $product, media: $media) {
    product {
      id
      options(first: 5) {
        id
        name
        values
      }
      variants(first: 30) {
        edges {
          node {
            id
          }
        }
      }
    }
    userErrors {
      field
      message
    }
  }
}
GQL;
            $updateVars = ['product' => $productFields];
            if (!empty($mediaInput)) {
                $updateVars['media'] = $mediaInput;
            }
            $data = shopify_admin_graphql($cfg, $updateMutation, $updateVars);
            shopify_check_user_errors($data, 'productUpdate');

            $updProduct = $data['productUpdate']['product'] ?? [];
            $existingOptions = $updProduct['options'] ?? [];
            foreach (($updProduct['variants']['edges'] ?? []) as $ve) {
                $vid = (string) ($ve['node']['id'] ?? '');
                if ($vid !== '') {
                    $existingVariantIds[] = $vid;
                }
            }
        }

        if ($hasMultiVariants && $productId !== '') {
            $buildBulkInput = function ($row, $optLabel, $includeId) {
                $item = [
                    'price' => $row['price'],
                    'compareAtPrice' => $row['compareAtPrice'],
                    'optionValues' => [[
                        'optionName' => $optLabel,
                        'name' => $row['name'],
                    ]],
                    'inventoryItem' => [
                        'tracked' => true,
                    ],
                ];
                if ($row['sku'] !== '') {
                    $item['inventoryItem']['sku'] = $row['sku'];
                }
                if ($includeId && $row['id'] !== '') {
                    $item['id'] = $row['id'];
                }
                return $item;
            };

            $bulkCreateRemoveStandaloneGql = <<<'GQL'
mutation ProductVariantsBulkCreateReplace($productId: ID!, $variants: [ProductVariantsBulkInput!]!) {
  productVariantsBulkCreate(productId: $productId, strategy: REMOVE_STANDALONE_VARIANT, variants: $variants) {
    productVariants {
      id
      title
      selectedOptions { name value }
      inventoryItem { id }
    }
    userErrors { field message }
  }
}
GQL;
            $bulkCreateDefaultGql = <<<'GQL'
mutation ProductVariantsBulkCreateAppend($productId: ID!, $variants: [ProductVariantsBulkInput!]!) {
  productVariantsBulkCreate(productId: $productId, variants: $variants) {
    productVariants {
      id
      title
      selectedOptions { name value }
      inventoryItem { id }
    }
    userErrors { field message }
  }
}
GQL;
            $bulkUpdateGql = <<<'GQL'
mutation ProductVariantsBulkUpdateMulti($productId: ID!, $variants: [ProductVariantsBulkInput!]!) {
  productVariantsBulkUpdate(productId: $productId, variants: $variants) {
    productVariants {
      id
      title
      selectedOptions { name value }
      inventoryItem { id }
    }
    userErrors { field message }
  }
}
GQL;

            $invBatch = [];
            $stockByValue = [];
            foreach ($multiVariantRows as $vr) {
                $stockByValue[strtolower($vr['name'])] = $vr['stock'];
            }

            $collectInventory = function ($returnedVariants) use (&$invBatch, $stockByValue) {
                foreach ($returnedVariants as $rv) {
                    $invId = (string) ($rv['inventoryItem']['id'] ?? '');
                    if ($invId === '') {
                        continue;
                    }
                    $optVal = (string) ($rv['selectedOptions'][0]['value'] ?? ($rv['title'] ?? ''));
                    $key = strtolower($optVal);
                    if (isset($stockByValue[$key])) {
                        $invBatch[] = [
                            'inventoryItemId' => $invId,
                            'quantity' => $stockByValue[$key],
                        ];
                    }
                }
            };

            if ($isNewProduct) {
                $createPayload = [];
                foreach ($multiVariantRows as $vr) {
                    $createPayload[] = $buildBulkInput($vr, $optionName, false);
                }
                $bcData = shopify_admin_graphql($cfg, $bulkCreateRemoveStandaloneGql, [
                    'productId' => $productId,
                    'variants' => $createPayload,
                ]);
                shopify_check_user_errors($bcData, 'productVariantsBulkCreate');
                $collectInventory($bcData['productVariantsBulkCreate']['productVariants'] ?? []);
            } else {
                $firstOpt = $existingOptions[0] ?? null;
                $isDefaultOnly = (
                    !$firstOpt ||
                    (count($existingOptions) === 1 && ($firstOpt['name'] ?? '') === 'Title' && ($firstOpt['values'] ?? []) === ['Default Title'])
                );

                if ($isDefaultOnly) {
                    $optCreateGql = <<<'GQL'
mutation ProductOptionsCreate($productId: ID!, $options: [OptionCreateInput!]!) {
  productOptionsCreate(productId: $productId, options: $options) {
    userErrors { field message }
  }
}
GQL;
                    $optVals = [];
                    foreach ($multiVariantRows as $vr) {
                        $optVals[] = ['name' => $vr['name']];
                    }
                    $ocData = shopify_admin_graphql($cfg, $optCreateGql, [
                        'productId' => $productId,
                        'options' => [[
                            'name' => $optionName,
                            'values' => $optVals,
                        ]],
                    ]);
                    shopify_check_user_errors($ocData, 'productOptionsCreate');

                    $createPayload = [];
                    foreach ($multiVariantRows as $vr) {
                        $createPayload[] = $buildBulkInput($vr, $optionName, false);
                    }
                    $bcData = shopify_admin_graphql($cfg, $bulkCreateRemoveStandaloneGql, [
                        'productId' => $productId,
                        'variants' => $createPayload,
                    ]);
                    shopify_check_user_errors($bcData, 'productVariantsBulkCreate');
                    $collectInventory($bcData['productVariantsBulkCreate']['productVariants'] ?? []);
                } else {
                    $activeOptionName = (string) ($firstOpt['name'] ?? $optionName);
                    if ($activeOptionName !== $optionName && !empty($firstOpt['id'])) {
                        $optUpdateGql = <<<'GQL'
mutation ProductOptionUpdate($productId: ID!, $option: OptionUpdateInput!) {
  productOptionUpdate(productId: $productId, option: $option) {
    userErrors { field message }
  }
}
GQL;
                        $ouData = shopify_admin_graphql($cfg, $optUpdateGql, [
                            'productId' => $productId,
                            'option' => [
                                'id' => $firstOpt['id'],
                                'name' => $optionName,
                            ],
                        ]);
                        shopify_check_user_errors($ouData, 'productOptionUpdate');
                        $activeOptionName = $optionName;
                    }

                    $toCreate = [];
                    $toUpdate = [];
                    $keptIds = [];
                    foreach ($multiVariantRows as $vr) {
                        if ($vr['id'] !== '' && in_array($vr['id'], $existingVariantIds, true)) {
                            $keptIds[] = $vr['id'];
                            $toUpdate[] = $buildBulkInput($vr, $activeOptionName, true);
                        } else {
                            $toCreate[] = $buildBulkInput($vr, $activeOptionName, false);
                        }
                    }

                    // Urutan wajib: Create -> Update -> Delete agar produk selalu punya minimal 1 varian
                    if (!empty($toCreate)) {
                        $bcData = shopify_admin_graphql($cfg, $bulkCreateDefaultGql, [
                            'productId' => $productId,
                            'variants' => $toCreate,
                        ]);
                        shopify_check_user_errors($bcData, 'productVariantsBulkCreate');
                        $collectInventory($bcData['productVariantsBulkCreate']['productVariants'] ?? []);
                    }

                    if (!empty($toUpdate)) {
                        $buData = shopify_admin_graphql($cfg, $bulkUpdateGql, [
                            'productId' => $productId,
                            'variants' => $toUpdate,
                        ]);
                        shopify_check_user_errors($buData, 'productVariantsBulkUpdate');
                        $collectInventory($buData['productVariantsBulkUpdate']['productVariants'] ?? []);
                    }

                    $toDeleteIds = array_values(array_diff($existingVariantIds, $keptIds));
                    if (!empty($toDeleteIds) && count($existingVariantIds) - count($toDeleteIds) + count($toCreate) >= 1) {
                        $bulkDelGql = <<<'GQL'
mutation ProductVariantsBulkDelete($productId: ID!, $variantsIds: [ID!]!) {
  productVariantsBulkDelete(productId: $productId, variantsIds: $variantsIds) {
    userErrors { field message }
  }
}
GQL;
                        $bdData = shopify_admin_graphql($cfg, $bulkDelGql, [
                            'productId' => $productId,
                            'variantsIds' => $toDeleteIds,
                        ]);
                        shopify_check_user_errors($bdData, 'productVariantsBulkDelete');
                    }
                }
            }

            shopify_set_inventory_batch($cfg, $invBatch);
            $pubResult = ($isNewProduct && $status === 'ACTIVE')
                ? shopify_publish_to_channels($cfg, $productId)
                : ['published' => false, 'note' => ''];
        } else {
            $pubResult = shopify_finalize_variant_and_stock(
                $cfg,
                $productId,
                $variantId,
                $inventoryItemId,
                $price,
                $sku,
                $stockRaw,
                $isNewProduct ? $status : '',
                $compareAtPriceRaw,
                true
            );
        }

        taqi_json_response([
            'success' => true,
            'message' => 'Produk Shopify berhasil disimpan.',
            'productId' => $productId,
            'published' => $pubResult['published'] ?? false,
            'publishNote' => $pubResult['note'] ?? '',
        ]);
        break;

    case 'import_legacy_product':
        $legacyId = trim((string) ($input['legacyId'] ?? ''));
        $title = trim((string) ($input['name'] ?? ''));
        $category = trim((string) ($input['category'] ?? ''));
        $price = is_numeric($input['price'] ?? null) ? (string) $input['price'] : '0';
        $stock = isset($input['stock']) && is_numeric($input['stock']) ? (int) $input['stock'] : 1;
        $status = strtoupper(trim((string) ($input['status'] ?? 'ACTIVE')));
        if (!in_array($status, ['ACTIVE', 'DRAFT'], true)) {
            $status = 'ACTIVE';
        }

        if ($title === '') {
            taqi_json_response(['success' => false, 'message' => 'Nama tanaman tidak boleh kosong.'], 400);
        }

        // Anti-duplikat: cek tag legacy-id atau judul yang sama persis
        $legacyTag = $legacyId !== '' ? ('legacy-id:' . $legacyId) : '';
        $safeTitleQuery = preg_replace('/["\\\\:()]/', ' ', $title);
        $dupQueryParts = ['title:"' . trim((string) $safeTitleQuery) . '"'];
        if ($legacyTag !== '') {
            $dupQueryParts[] = 'tag:"' . preg_replace('/["\\\\]/', '', $legacyTag) . '"';
        }
        $dupGql = <<<'GQL'
query CheckDuplicate($query: String!) {
  products(first: 5, query: $query) {
    edges {
      node {
        id
        title
        tags
      }
    }
  }
}
GQL;
        $dupData = shopify_admin_graphql($cfg, $dupGql, ['query' => implode(' OR ', $dupQueryParts)]);
        foreach (($dupData['products']['edges'] ?? []) as $edge) {
            $node = $edge['node'];
            $nodeTags = is_array($node['tags'] ?? null) ? $node['tags'] : [];
            $sameTag = ($legacyTag !== '' && in_array($legacyTag, $nodeTags, true));
            $sameTitle = (strcasecmp((string) ($node['title'] ?? ''), $title) === 0);
            if ($sameTag || $sameTitle) {
                taqi_json_response([
                    'success' => true,
                    'skipped' => true,
                    'message' => 'Produk sudah ada di Shopify (dilewati).',
                    'productId' => $node['id'],
                ]);
            }
        }

        // Susun deskripsi HTML rapi termasuk detail perawatan tanaman
        $escHtml = function ($v) {
            return htmlspecialchars((string) $v, ENT_QUOTES, 'UTF-8');
        };
        $descHtmlParts = [];
        $rawDesc = trim((string) ($input['description'] ?? ''));
        if ($rawDesc !== '') {
            $descHtmlParts[] = '<p>' . nl2br($escHtml($rawDesc)) . '</p>';
        }

        $careRows = [
            'Light' => trim((string) ($input['light'] ?? '')),
            'Water' => trim((string) ($input['water'] ?? '')),
            'Humidity' => trim((string) ($input['humidity'] ?? '')),
            'Toxicity' => trim((string) ($input['toxicity'] ?? '')),
        ];
        $careListItems = [];
        foreach ($careRows as $label => $val) {
            if ($val !== '') {
                $careListItems[] = '<li><strong>' . $escHtml($label) . ':</strong> ' . $escHtml($val) . '</li>';
            }
        }
        if (!empty($careListItems)) {
            $descHtmlParts[] = '<p><strong>Plant Care Guide</strong></p><ul>' . implode('', $careListItems) . '</ul>';
        }

        // Unggah hingga 5 gambar lokal ke Shopify CDN
        $mediaInput = [];
        $rawImages = is_array($input['images'] ?? null) ? $input['images'] : [];
        foreach (array_slice($rawImages, 0, 5) as $imgPath) {
            $stagedUrl = shopify_upload_local_image($cfg, (string) $imgPath);
            if ($stagedUrl !== null) {
                $mediaInput[] = [
                    'originalSource' => $stagedUrl,
                    'mediaContentType' => 'IMAGE',
                    'alt' => $title,
                ];
            }
        }

        $tags = [];
        if ($category !== '') {
            $tags[] = $category;
        }
        if ($legacyTag !== '') {
            $tags[] = $legacyTag;
        }

        $createMutation = <<<'GQL'
mutation ImportLegacyProduct($product: ProductCreateInput!, $media: [CreateMediaInput!]) {
  productCreate(product: $product, media: $media) {
    product {
      id
      variants(first: 1) {
        edges {
          node {
            id
            inventoryItem {
              id
            }
          }
        }
      }
    }
    userErrors {
      field
      message
    }
  }
}
GQL;

        $createVars = [
            'product' => [
                'title' => $title,
                'productType' => $category !== '' ? ucwords(str_replace(['_', '-'], ' ', $category)) : 'Plant',
                'vendor' => 'Taqi Garden',
                'status' => $status,
                'descriptionHtml' => implode("\n", $descHtmlParts),
                'tags' => $tags,
            ],
        ];
        if (!empty($mediaInput)) {
            $createVars['media'] = $mediaInput;
        }

        $cData = shopify_admin_graphql($cfg, $createMutation, $createVars);
        shopify_check_user_errors($cData, 'productCreate');

        $created = $cData['productCreate']['product'] ?? [];
        $newProductId = (string) ($created['id'] ?? '');
        $vNode = $created['variants']['edges'][0]['node'] ?? [];
        $newVariantId = (string) ($vNode['id'] ?? '');
        $newInvItemId = (string) ($vNode['inventoryItem']['id'] ?? '');

        $pubResult = shopify_finalize_variant_and_stock(
            $cfg,
            $newProductId,
            $newVariantId,
            $newInvItemId,
            $price,
            '',
            $stock,
            $status
        );

        taqi_json_response([
            'success' => true,
            'skipped' => false,
            'message' => 'Berhasil dimigrasi ke Shopify.',
            'productId' => $newProductId,
            'uploadedImages' => count($mediaInput),
            'published' => $pubResult['published'] ?? false,
            'publishNote' => $pubResult['note'] ?? '',
        ]);
        break;

    case 'delete_product':
        $productId = trim((string) ($input['id'] ?? ''));
        if ($productId === '') {
            taqi_json_response(['success' => false, 'message' => 'ID produk wajib diisi.'], 400);
        }

        $deleteMutation = <<<'GQL'
mutation ProductDelete($input: ProductDeleteInput!) {
  productDelete(input: $input) {
    deletedProductId
    userErrors {
      field
      message
    }
  }
}
GQL;
        $data = shopify_admin_graphql($cfg, $deleteMutation, [
            'input' => ['id' => $productId],
        ]);
        shopify_check_user_errors($data, 'productDelete');

        taqi_json_response([
            'success' => true,
            'message' => 'Produk berhasil dihapus dari Shopify.',
        ]);
        break;

    case 'list_orders':
        $first = isset($input['first']) ? max(1, min(50, (int) $input['first'])) : 15;
        $last = isset($input['last']) ? max(1, min(50, (int) $input['last'])) : null;
        $after = !empty($input['after']) ? (string) $input['after'] : null;
        $before = !empty($input['before']) ? (string) $input['before'] : null;
        $fulfillmentFilter = strtoupper(trim((string) ($input['fulfillmentStatus'] ?? 'ALL')));
        $search = trim((string) ($input['search'] ?? ''));

        $orderQueryParts = [];
        if ($fulfillmentFilter === 'UNFULFILLED') {
            $orderQueryParts[] = 'fulfillment_status:unshipped';
        } elseif ($fulfillmentFilter === 'FULFILLED') {
            $orderQueryParts[] = 'fulfillment_status:shipped';
        }
        if ($search !== '') {
            $safeSearch = preg_replace('/["\\\\:()]/', ' ', $search);
            if (trim((string) $safeSearch) !== '') {
                $orderQueryParts[] = trim((string) $safeSearch);
            }
        }
        $orderQueryStr = implode(' AND ', $orderQueryParts);

        $gql = <<<'GQL'
query AdminOrders($first: Int, $after: String, $last: Int, $before: String, $query: String) {
  orders(first: $first, after: $after, last: $last, before: $before, query: $query, sortKey: CREATED_AT, reverse: true) {
    pageInfo {
      hasNextPage
      hasPreviousPage
      startCursor
      endCursor
    }
    edges {
      node {
        id
        name
        createdAt
        displayFinancialStatus
        displayFulfillmentStatus
        totalPriceSet {
          shopMoney {
            amount
            currencyCode
          }
        }
        fulfillments(first: 3) {
          trackingInfo {
            company
            number
          }
        }
        lineItems(first: 10) {
          edges {
            node {
              title
              quantity
            }
          }
        }
      }
    }
  }
}
GQL;
        $vars = ($last && $before)
            ? ['last' => $last, 'before' => $before, 'query' => $orderQueryStr !== '' ? $orderQueryStr : null]
            : ['first' => $first, 'after' => $after, 'query' => $orderQueryStr !== '' ? $orderQueryStr : null];

        $data = shopify_admin_graphql($cfg, $gql, $vars);
        $conn = $data['orders'] ?? [];
        $items = array_map(function ($edge) {
            $n = $edge['node'];
            $lines = array_map(function ($lEdge) {
                return $lEdge['node']['quantity'] . 'x ' . $lEdge['node']['title'];
            }, $n['lineItems']['edges'] ?? []);
            $money = $n['totalPriceSet']['shopMoney'] ?? ['amount' => '0', 'currencyCode' => 'USD'];
            $trackingNumbers = [];
            foreach (($n['fulfillments'] ?? []) as $ful) {
                foreach (($ful['trackingInfo'] ?? []) as $ti) {
                    if (!empty($ti['number'])) {
                        $trackingNumbers[] = trim((string) (($ti['company'] ?? '') ? ($ti['company'] . ': ' . $ti['number']) : $ti['number']));
                    }
                }
            }

            return [
                'id' => $n['id'],
                'name' => $n['name'],
                'createdAt' => $n['createdAt'],
                'financialStatus' => $n['displayFinancialStatus'] ?? '-',
                'fulfillmentStatus' => $n['displayFulfillmentStatus'] ?? '-',
                'totalAmount' => $money['amount'],
                'currencyCode' => $money['currencyCode'],
                'itemsSummary' => implode(', ', $lines),
                'trackingSummary' => implode(' | ', $trackingNumbers),
            ];
        }, $conn['edges'] ?? []);

        taqi_json_response([
            'success' => true,
            'items' => $items,
            'pageInfo' => $conn['pageInfo'] ?? [
                'hasNextPage' => false,
                'hasPreviousPage' => false,
                'startCursor' => null,
                'endCursor' => null,
            ],
        ]);
        break;

    case 'get_order_detail':
        $orderId = trim((string) ($input['id'] ?? ''));
        if ($orderId === '') {
            taqi_json_response(['success' => false, 'message' => 'ID pesanan wajib diisi.'], 400);
        }

        $detailGqlFull = <<<'GQL'
query OrderDetailFull($id: ID!) {
  order(id: $id) {
    id
    name
    createdAt
    note
    displayFinancialStatus
    displayFulfillmentStatus
    subtotalPriceSet { shopMoney { amount currencyCode } }
    totalShippingPriceSet { shopMoney { amount currencyCode } }
    totalPriceSet { shopMoney { amount currencyCode } }
    customer {
      displayName
      email
      phone
    }
    shippingAddress {
      name
      address1
      address2
      city
      province
      country
      zip
      phone
    }
    lineItems(first: 50) {
      edges {
        node {
          title
          variantTitle
          quantity
          originalTotalSet { shopMoney { amount currencyCode } }
          image { url }
        }
      }
    }
    fulfillments(first: 10) {
      id
      status
      displayStatus
      createdAt
      trackingInfo {
        company
        number
        url
      }
    }
    fulfillmentOrders(first: 10) {
      nodes {
        id
        status
        requestStatus
        lineItems(first: 50) {
          nodes {
            id
            totalQuantity
            remainingQuantity
            lineItem {
              title
              variantTitle
            }
          }
        }
      }
    }
  }
}
GQL;
        $piiRestricted = false;
        $rawRes = shopify_admin_graphql_raw($cfg, $detailGqlFull, ['id' => $orderId]);
        if (empty($rawRes['ok'])) {
            $errMsg = (string) ($rawRes['message'] ?? '');
            if (stripos($errMsg, 'customer') !== false || stripos($errMsg, 'shippingAddress') !== false || stripos($errMsg, 'protected') !== false) {
                $piiRestricted = true;
                $detailGqlBasic = <<<'GQL'
query OrderDetailBasic($id: ID!) {
  order(id: $id) {
    id
    name
    createdAt
    note
    displayFinancialStatus
    displayFulfillmentStatus
    subtotalPriceSet { shopMoney { amount currencyCode } }
    totalShippingPriceSet { shopMoney { amount currencyCode } }
    totalPriceSet { shopMoney { amount currencyCode } }
    lineItems(first: 50) {
      edges {
        node {
          title
          variantTitle
          quantity
          originalTotalSet { shopMoney { amount currencyCode } }
          image { url }
        }
      }
    }
    fulfillments(first: 10) {
      id
      status
      displayStatus
      createdAt
      trackingInfo {
        company
        number
        url
      }
    }
    fulfillmentOrders(first: 10) {
      nodes {
        id
        status
        requestStatus
        lineItems(first: 50) {
          nodes {
            id
            totalQuantity
            remainingQuantity
            lineItem {
              title
              variantTitle
            }
          }
        }
      }
    }
  }
}
GQL;
                $data = shopify_admin_graphql($cfg, $detailGqlBasic, ['id' => $orderId]);
            } else {
                taqi_json_response(['success' => false, 'message' => $errMsg], (int) ($rawRes['status'] ?? 400));
            }
        } else {
            $data = $rawRes['data'] ?? [];
        }

        $ord = $data['order'] ?? null;
        if (!$ord) {
            taqi_json_response(['success' => false, 'message' => 'Pesanan tidak ditemukan di Shopify.'], 404);
        }

        $lineItems = array_map(function ($edge) {
            $n = $edge['node'];
            $money = $n['originalTotalSet']['shopMoney'] ?? ['amount' => '0', 'currencyCode' => 'USD'];
            return [
                'title' => $n['title'] ?? '',
                'variantTitle' => $n['variantTitle'] ?? '',
                'quantity' => (int) ($n['quantity'] ?? 1),
                'amount' => $money['amount'],
                'currencyCode' => $money['currencyCode'],
                'imageUrl' => $n['image']['url'] ?? '',
            ];
        }, $ord['lineItems']['edges'] ?? []);

        $openFulfillmentOrders = [];
        foreach (($ord['fulfillmentOrders']['nodes'] ?? []) as $fo) {
            $foStatus = strtoupper((string) ($fo['status'] ?? ''));
            $remainingTotal = 0;
            foreach (($fo['lineItems']['nodes'] ?? []) as $foLine) {
                $remainingTotal += (int) ($foLine['remainingQuantity'] ?? 0);
            }
            if (in_array($foStatus, ['OPEN', 'IN_PROGRESS'], true) && $remainingTotal > 0) {
                $openFulfillmentOrders[] = [
                    'id' => $fo['id'],
                    'status' => $foStatus,
                    'remainingCount' => $remainingTotal,
                ];
            }
        }

        taqi_json_response([
            'success' => true,
            'piiRestricted' => $piiRestricted,
            'order' => [
                'id' => $ord['id'],
                'name' => $ord['name'],
                'createdAt' => $ord['createdAt'],
                'note' => $ord['note'] ?? '',
                'financialStatus' => $ord['displayFinancialStatus'] ?? '-',
                'fulfillmentStatus' => $ord['displayFulfillmentStatus'] ?? '-',
                'subtotal' => $ord['subtotalPriceSet']['shopMoney'] ?? ['amount' => '0', 'currencyCode' => 'USD'],
                'shipping' => $ord['totalShippingPriceSet']['shopMoney'] ?? ['amount' => '0', 'currencyCode' => 'USD'],
                'total' => $ord['totalPriceSet']['shopMoney'] ?? ['amount' => '0', 'currencyCode' => 'USD'],
                'customer' => $ord['customer'] ?? null,
                'shippingAddress' => $ord['shippingAddress'] ?? null,
                'lineItems' => $lineItems,
                'fulfillments' => $ord['fulfillments'] ?? [],
                'openFulfillmentOrders' => $openFulfillmentOrders,
            ],
        ]);
        break;

    case 'create_fulfillment':
        $orderId = trim((string) ($input['orderId'] ?? ''));
        $trackingCompany = trim((string) ($input['trackingCompany'] ?? ''));
        $trackingNumber = trim((string) ($input['trackingNumber'] ?? ''));
        $trackingUrl = trim((string) ($input['trackingUrl'] ?? ''));
        $notifyCustomer = isset($input['notifyCustomer']) ? (bool) $input['notifyCustomer'] : true;

        if ($orderId === '' || $trackingNumber === '') {
            taqi_json_response(['success' => false, 'message' => 'ID pesanan dan nomor resi wajib diisi.'], 400);
        }

        $foQuery = <<<'GQL'
query OrderFulfillmentOrders($id: ID!) {
  order(id: $id) {
    id
    fulfillmentOrders(first: 10) {
      nodes {
        id
        status
        lineItems(first: 50) {
          nodes {
            id
            remainingQuantity
          }
        }
      }
    }
  }
}
GQL;
        $foData = shopify_admin_graphql($cfg, $foQuery, ['id' => $orderId]);
        $foNodes = $foData['order']['fulfillmentOrders']['nodes'] ?? [];
        $lineItemsByFo = [];
        foreach ($foNodes as $fo) {
            $status = strtoupper((string) ($fo['status'] ?? ''));
            $hasRemaining = false;
            foreach (($fo['lineItems']['nodes'] ?? []) as $line) {
                if ((int) ($line['remainingQuantity'] ?? 0) > 0) {
                    $hasRemaining = true;
                    break;
                }
            }
            if (in_array($status, ['OPEN', 'IN_PROGRESS'], true) && $hasRemaining) {
                $lineItemsByFo[] = [
                    'fulfillmentOrderId' => (string) $fo['id'],
                ];
            }
        }

        if (empty($lineItemsByFo)) {
            taqi_json_response([
                'success' => false,
                'message' => 'Tidak ada item tersisa yang perlu dikirim (pesanan mungkin sudah terkirim atau belum siap fulfillment).'
            ], 400);
        }

        $trackingInfo = ['number' => $trackingNumber];
        if ($trackingCompany !== '') {
            $trackingInfo['company'] = $trackingCompany;
        }
        if ($trackingUrl !== '' && filter_var($trackingUrl, FILTER_VALIDATE_URL) && stripos($trackingUrl, 'https://') === 0) {
            $trackingInfo['url'] = $trackingUrl;
        }

        $fulfillMutation = <<<'GQL'
mutation CreateOrderFulfillment($fulfillment: FulfillmentInput!) {
  fulfillmentCreate(fulfillment: $fulfillment) {
    fulfillment {
      id
      status
      displayStatus
      trackingInfo {
        company
        number
        url
      }
    }
    userErrors {
      field
      message
    }
  }
}
GQL;
        $fData = shopify_admin_graphql($cfg, $fulfillMutation, [
            'fulfillment' => [
                'lineItemsByFulfillmentOrder' => $lineItemsByFo,
                'trackingInfo' => $trackingInfo,
                'notifyCustomer' => $notifyCustomer,
            ],
        ]);
        shopify_check_user_errors($fData, 'fulfillmentCreate');

        taqi_json_response([
            'success' => true,
            'message' => 'Resi pengiriman berhasil disimpan dan status order diperbarui.',
            'fulfillment' => $fData['fulfillmentCreate']['fulfillment'] ?? null,
        ]);
        break;

    case 'list_collections':
        $first = isset($input['first']) ? max(1, min(50, (int) $input['first'])) : 25;
        $last = isset($input['last']) ? max(1, min(50, (int) $input['last'])) : null;
        $after = !empty($input['after']) ? (string) $input['after'] : null;
        $before = !empty($input['before']) ? (string) $input['before'] : null;
        $search = trim((string) ($input['search'] ?? ''));

        $colQueryStr = '';
        if ($search !== '') {
            $safeSearch = preg_replace('/["\\\\:()]/', ' ', $search);
            if (trim((string) $safeSearch) !== '') {
                $colQueryStr = 'title:*' . trim((string) $safeSearch) . '*';
            }
        }

        $gql = <<<'GQL'
query AdminCollections($first: Int, $after: String, $last: Int, $before: String, $query: String) {
  collections(first: $first, after: $after, last: $last, before: $before, query: $query, sortKey: UPDATED_AT, reverse: true) {
    pageInfo {
      hasNextPage
      hasPreviousPage
      startCursor
      endCursor
    }
    edges {
      node {
        id
        title
        handle
        descriptionHtml
        updatedAt
        image {
          url
          altText
        }
        productsCount {
          count
        }
        ruleSet {
          appliedDisjunctively
        }
      }
    }
  }
}
GQL;
        $vars = ($last && $before)
            ? ['last' => $last, 'before' => $before, 'query' => $colQueryStr !== '' ? $colQueryStr : null]
            : ['first' => $first, 'after' => $after, 'query' => $colQueryStr !== '' ? $colQueryStr : null];

        $data = shopify_admin_graphql($cfg, $gql, $vars);
        $conn = $data['collections'] ?? [];
        $items = array_map(function ($edge) {
            $n = $edge['node'];
            return [
                'id' => $n['id'],
                'title' => $n['title'] ?? '',
                'handle' => $n['handle'] ?? '',
                'descriptionHtml' => $n['descriptionHtml'] ?? '',
                'updatedAt' => $n['updatedAt'] ?? '',
                'imageUrl' => $n['image']['url'] ?? '',
                'productsCount' => (int) ($n['productsCount']['count'] ?? 0),
                'isSmart' => !empty($n['ruleSet']),
            ];
        }, $conn['edges'] ?? []);

        taqi_json_response([
            'success' => true,
            'items' => $items,
            'pageInfo' => $conn['pageInfo'] ?? [
                'hasNextPage' => false,
                'hasPreviousPage' => false,
                'startCursor' => null,
                'endCursor' => null,
            ],
        ]);
        break;

    case 'get_collection_detail':
        $colId = trim((string) ($input['id'] ?? ''));
        if ($colId === '') {
            taqi_json_response(['success' => false, 'message' => 'ID collection wajib diisi.'], 400);
        }

        $gql = <<<'GQL'
query AdminCollectionDetail($id: ID!) {
  collection(id: $id) {
    id
    title
    handle
    descriptionHtml
    image {
      url
      altText
    }
    productsCount {
      count
    }
    ruleSet {
      appliedDisjunctively
    }
    products(first: 50) {
      edges {
        node {
          id
          title
          handle
          status
          featuredImage {
            url
          }
          variants(first: 1) {
            edges {
              node {
                price
              }
            }
          }
        }
      }
    }
  }
}
GQL;
        $data = shopify_admin_graphql($cfg, $gql, ['id' => $colId]);
        $col = $data['collection'] ?? null;
        if (!$col) {
            taqi_json_response(['success' => false, 'message' => 'Collection tidak ditemukan di Shopify.'], 404);
        }

        $products = array_map(function ($edge) {
            $n = $edge['node'];
            $vNode = $n['variants']['edges'][0]['node'] ?? null;
            return [
                'id' => $n['id'],
                'title' => $n['title'] ?? '',
                'handle' => $n['handle'] ?? '',
                'status' => $n['status'] ?? 'DRAFT',
                'imageUrl' => $n['featuredImage']['url'] ?? '',
                'price' => $vNode['price'] ?? '0.00',
            ];
        }, $col['products']['edges'] ?? []);

        taqi_json_response([
            'success' => true,
            'collection' => [
                'id' => $col['id'],
                'title' => $col['title'] ?? '',
                'handle' => $col['handle'] ?? '',
                'descriptionHtml' => $col['descriptionHtml'] ?? '',
                'imageUrl' => $col['image']['url'] ?? '',
                'productsCount' => (int) ($col['productsCount']['count'] ?? 0),
                'isSmart' => !empty($col['ruleSet']),
                'products' => $products,
            ],
        ]);
        break;

    case 'save_collection':
        $colId = trim((string) ($input['id'] ?? ''));
        $title = trim((string) ($input['title'] ?? ''));
        $handle = trim((string) ($input['handle'] ?? ''));
        $descriptionHtml = (string) ($input['descriptionHtml'] ?? '');

        if ($title === '') {
            taqi_json_response(['success' => false, 'message' => 'Judul collection wajib diisi.'], 400);
        }

        $colInput = [
            'title' => $title,
            'descriptionHtml' => $descriptionHtml,
        ];
        if ($handle !== '') {
            $cleanHandle = strtolower((string) preg_replace('/[^a-z0-9-]+/i', '-', $handle));
            $cleanHandle = trim($cleanHandle, '-');
            if ($cleanHandle !== '') {
                $colInput['handle'] = $cleanHandle;
            }
        }

        if (isset($_FILES['collectionImage']) && (int) $_FILES['collectionImage']['error'] === UPLOAD_ERR_OK) {
            try {
                $stagedUrl = shopify_upload_staged_image($cfg, $_FILES['collectionImage']);
                $colInput['image'] = [
                    'src' => $stagedUrl,
                    'altText' => $title,
                ];
            } catch (RuntimeException $e) {
                taqi_json_response(['success' => false, 'message' => $e->getMessage()], 400);
            }
        }

        $isNewCol = ($colId === '');
        if ($isNewCol) {
            $createMutation = <<<'GQL'
mutation CollectionCreate($input: CollectionInput!) {
  collectionCreate(input: $input) {
    collection {
      id
      title
      handle
    }
    userErrors {
      field
      message
    }
  }
}
GQL;
            $cData = shopify_admin_graphql($cfg, $createMutation, ['input' => $colInput]);
            shopify_check_user_errors($cData, 'collectionCreate');
            $colId = (string) ($cData['collectionCreate']['collection']['id'] ?? '');
            $pubResult = shopify_publish_to_channels($cfg, $colId);
        } else {
            $colInput['id'] = $colId;
            $updateMutation = <<<'GQL'
mutation CollectionUpdate($input: CollectionInput!) {
  collectionUpdate(input: $input) {
    collection {
      id
      title
      handle
    }
    userErrors {
      field
      message
    }
  }
}
GQL;
            $uData = shopify_admin_graphql($cfg, $updateMutation, ['input' => $colInput]);
            shopify_check_user_errors($uData, 'collectionUpdate');
            $pubResult = ['published' => true, 'note' => ''];
        }

        taqi_json_response([
            'success' => true,
            'message' => 'Collection Shopify berhasil disimpan.',
            'collectionId' => $colId,
            'published' => $pubResult['published'] ?? false,
            'publishNote' => $pubResult['note'] ?? '',
        ]);
        break;

    case 'delete_collection':
        $colId = trim((string) ($input['id'] ?? ''));
        if ($colId === '') {
            taqi_json_response(['success' => false, 'message' => 'ID collection wajib diisi.'], 400);
        }

        $delMutation = <<<'GQL'
mutation CollectionDelete($input: CollectionDeleteInput!) {
  collectionDelete(input: $input) {
    deletedCollectionId
    userErrors {
      field
      message
    }
  }
}
GQL;
        $dData = shopify_admin_graphql($cfg, $delMutation, ['input' => ['id' => $colId]]);
        shopify_check_user_errors($dData, 'collectionDelete');

        taqi_json_response([
            'success' => true,
            'message' => 'Collection berhasil dihapus (produk di dalamnya tetap tersimpan).',
        ]);
        break;

    case 'collection_add_products':
        $colId = trim((string) ($input['collectionId'] ?? ''));
        $rawIds = is_array($input['productIds'] ?? null) ? $input['productIds'] : [];
        $productIds = array_values(array_filter(array_map('strval', $rawIds)));
        if ($colId === '' || empty($productIds)) {
            taqi_json_response(['success' => false, 'message' => 'ID collection dan produk wajib diisi.'], 400);
        }

        $addMutation = <<<'GQL'
mutation CollectionAddProductsV2($id: ID!, $productIds: [ID!]!) {
  collectionAddProductsV2(id: $id, productIds: $productIds) {
    job {
      id
      done
    }
    userErrors {
      field
      message
    }
  }
}
GQL;
        $aData = shopify_admin_graphql($cfg, $addMutation, [
            'id' => $colId,
            'productIds' => $productIds,
        ]);
        shopify_check_user_errors($aData, 'collectionAddProductsV2');

        taqi_json_response([
            'success' => true,
            'message' => count($productIds) . ' produk ditambahkan ke collection.',
        ]);
        break;

    case 'collection_remove_products':
        $colId = trim((string) ($input['collectionId'] ?? ''));
        $rawIds = is_array($input['productIds'] ?? null) ? $input['productIds'] : [];
        $productIds = array_values(array_filter(array_map('strval', $rawIds)));
        if ($colId === '' || empty($productIds)) {
            taqi_json_response(['success' => false, 'message' => 'ID collection dan produk wajib diisi.'], 400);
        }

        $remMutation = <<<'GQL'
mutation CollectionRemoveProducts($id: ID!, $productIds: [ID!]!) {
  collectionRemoveProducts(id: $id, productIds: $productIds) {
    job {
      id
      done
    }
    userErrors {
      field
      message
    }
  }
}
GQL;
        $rData = shopify_admin_graphql($cfg, $remMutation, [
            'id' => $colId,
            'productIds' => $productIds,
        ]);
        shopify_check_user_errors($rData, 'collectionRemoveProducts');

        taqi_json_response([
            'success' => true,
            'message' => count($productIds) . ' produk dikeluarkan dari collection.',
        ]);
        break;

    case 'list_discounts':
        $limit = isset($input['limit']) ? max(5, min(50, (int) $input['limit'])) : 25;
        $search = trim((string) ($input['search'] ?? ''));

        $gql = <<<'GRAPHQL'
query ListDiscounts($first: Int!, $query: String) {
  codeDiscountNodes(first: $first, query: $query, sortKey: UPDATED_AT, reverse: true) {
    edges {
      node {
        id
        codeDiscount {
          __typename
          ... on DiscountCodeBasic {
            title
            status
            startsAt
            endsAt
            asyncUsageCount
            usageLimit
            appliesOncePerCustomer
            codes(first: 5) {
              edges {
                node {
                  id
                  code
                }
              }
            }
            customerGets {
              value {
                __typename
                ... on DiscountPercentage {
                  percentage
                }
                ... on DiscountAmount {
                  amount {
                    amount
                    currencyCode
                  }
                }
              }
            }
            minimumRequirement {
              __typename
              ... on DiscountMinimumSubtotal {
                greaterThanOrEqualToSubtotal {
                  amount
                  currencyCode
                }
              }
            }
          }
          ... on DiscountCodeFreeShipping {
            title
            status
            startsAt
            endsAt
            asyncUsageCount
            usageLimit
            appliesOncePerCustomer
            codes(first: 5) {
              edges {
                node {
                  id
                  code
                }
              }
            }
            minimumRequirement {
              __typename
              ... on DiscountMinimumSubtotal {
                greaterThanOrEqualToSubtotal {
                  amount
                  currencyCode
                }
              }
            }
          }
        }
      }
    }
  }
}
GRAPHQL;

        $variables = [
            'first' => $limit,
        ];
        if ($search !== '') {
            $variables['query'] = $search;
        }

        $data = shopify_admin_graphql($cfg, $gql, $variables);
        $discounts = [];
        foreach (($data['codeDiscountNodes']['edges'] ?? []) as $edge) {
            $node = $edge['node'] ?? [];
            $cd = $node['codeDiscount'] ?? [];
            if (empty($cd)) {
                continue;
            }
            $typename = $cd['__typename'] ?? 'DiscountCodeBasic';
            $codes = [];
            foreach (($cd['codes']['edges'] ?? []) as $ce) {
                $codeStr = $ce['node']['code'] ?? '';
                if ($codeStr !== '') {
                    $codes[] = $codeStr;
                }
            }

            $discountType = 'PERCENTAGE';
            $valueLabel = '-';
            $rawValue = null;
            $currencyCode = 'USD';

            if ($typename === 'DiscountCodeFreeShipping') {
                $discountType = 'FREE_SHIPPING';
                $valueLabel = 'Gratis Ongkir';
            } else {
                $valObj = $cd['customerGets']['value'] ?? [];
                $valType = $valObj['__typename'] ?? '';
                if ($valType === 'DiscountPercentage') {
                    $discountType = 'PERCENTAGE';
                    $pct = isset($valObj['percentage']) ? round((float) $valObj['percentage'] * 100, 2) : 0;
                    $rawValue = $pct;
                    $valueLabel = $pct . '%';
                } elseif ($valType === 'DiscountAmount') {
                    $discountType = 'FIXED_AMOUNT';
                    $amt = $valObj['amount']['amount'] ?? '0';
                    $currencyCode = $valObj['amount']['currencyCode'] ?? 'USD';
                    $rawValue = (float) $amt;
                    $valueLabel = $currencyCode . ' ' . number_format((float) $amt, 2, '.', '');
                }
            }

            $minSubtotal = null;
            $minCurrency = $currencyCode;
            if (!empty($cd['minimumRequirement']['greaterThanOrEqualToSubtotal'])) {
                $minSubtotal = (float) ($cd['minimumRequirement']['greaterThanOrEqualToSubtotal']['amount'] ?? 0);
                $minCurrency = $cd['minimumRequirement']['greaterThanOrEqualToSubtotal']['currencyCode'] ?? $currencyCode;
            }

            $discounts[] = [
                'id' => $node['id'] ?? '',
                'title' => $cd['title'] ?? ($codes[0] ?? 'Promo Code'),
                'code' => $codes[0] ?? '',
                'codes' => $codes,
                'typename' => $typename,
                'discountType' => $discountType,
                'valueLabel' => $valueLabel,
                'rawValue' => $rawValue,
                'currencyCode' => $currencyCode,
                'status' => $cd['status'] ?? 'ACTIVE',
                'startsAt' => $cd['startsAt'] ?? null,
                'endsAt' => $cd['endsAt'] ?? null,
                'usageCount' => (int) ($cd['asyncUsageCount'] ?? 0),
                'usageLimit' => isset($cd['usageLimit']) ? (int) $cd['usageLimit'] : null,
                'appliesOncePerCustomer' => !empty($cd['appliesOncePerCustomer']),
                'minSubtotal' => $minSubtotal,
                'minCurrency' => $minCurrency,
            ];
        }

        taqi_json_response([
            'success' => true,
            'discounts' => $discounts,
        ]);
        break;

    case 'create_discount':
        $code = strtoupper(trim((string) ($input['code'] ?? '')));
        $code = preg_replace('/\s+/', '', $code);
        $title = trim((string) ($input['title'] ?? ''));
        $discountType = strtoupper(trim((string) ($input['discountType'] ?? 'PERCENTAGE')));
        $valueNum = isset($input['value']) ? (float) $input['value'] : 0.0;
        $minSubtotal = isset($input['minSubtotal']) && $input['minSubtotal'] !== '' ? (float) $input['minSubtotal'] : null;
        $usageLimit = isset($input['usageLimit']) && $input['usageLimit'] !== '' ? (int) $input['usageLimit'] : null;
        $oncePerCustomer = !empty($input['appliesOncePerCustomer']);
        $startsAtRaw = trim((string) ($input['startsAt'] ?? ''));
        $endsAtRaw = trim((string) ($input['endsAt'] ?? ''));

        if ($code === '' || !preg_match('/^[A-Z0-9_-]{3,40}$/', $code)) {
            taqi_json_response([
                'success' => false,
                'message' => 'Kode promo wajib diisi (3-40 karakter: huruf kapital, angka, - atau _).',
            ], 400);
        }
        if ($title === '') {
            $title = $code;
        }

        $startsAt = gmdate('c');
        if ($startsAtRaw !== '') {
            $tsStart = strtotime($startsAtRaw);
            if ($tsStart !== false) {
                $startsAt = gmdate('c', $tsStart);
            }
        }
        $endsAt = null;
        if ($endsAtRaw !== '') {
            $tsEnd = strtotime($endsAtRaw);
            if ($tsEnd !== false) {
                $endsAt = gmdate('c', $tsEnd);
            }
        }

        if ($discountType === 'FREE_SHIPPING') {
            $gql = <<<'GRAPHQL'
mutation CreateFreeShippingCode($freeShippingCodeDiscount: DiscountCodeFreeShippingInput!) {
  discountCodeFreeShippingCreate(freeShippingCodeDiscount: $freeShippingCodeDiscount) {
    codeDiscountNode {
      id
      codeDiscount {
        ... on DiscountCodeFreeShipping {
          title
          status
        }
      }
    }
    userErrors {
      field
      message
    }
  }
}
GRAPHQL;

            $discountInput = [
                'title' => $title,
                'code' => $code,
                'startsAt' => $startsAt,
                'appliesOncePerCustomer' => $oncePerCustomer,
                'context' => [
                    'all' => 'ALL',
                ],
                'destination' => [
                    'all' => true,
                ],
            ];
            if ($endsAt !== null) {
                $discountInput['endsAt'] = $endsAt;
            }
            if ($usageLimit !== null && $usageLimit > 0) {
                $discountInput['usageLimit'] = $usageLimit;
            }
            if ($minSubtotal !== null && $minSubtotal > 0) {
                $discountInput['minimumRequirement'] = [
                    'subtotal' => [
                        'greaterThanOrEqualToSubtotal' => number_format($minSubtotal, 2, '.', ''),
                    ],
                ];
            }

            $data = shopify_admin_graphql($cfg, $gql, ['freeShippingCodeDiscount' => $discountInput]);
            shopify_check_user_errors($data, 'discountCodeFreeShippingCreate');
            $res = $data['discountCodeFreeShippingCreate'] ?? [];
        } else {
            if ($discountType === 'PERCENTAGE') {
                if ($valueNum <= 0 || $valueNum > 100) {
                    taqi_json_response([
                        'success' => false,
                        'message' => 'Persentase diskon harus antara 1 sampai 100.',
                    ], 400);
                }
                $customerValue = [
                    'percentage' => round($valueNum / 100, 4),
                ];
            } elseif ($discountType === 'FIXED_AMOUNT') {
                if ($valueNum <= 0) {
                    taqi_json_response([
                        'success' => false,
                        'message' => 'Nominal diskon harus lebih besar dari 0.',
                    ], 400);
                }
                $customerValue = [
                    'discountAmount' => [
                        'amount' => number_format($valueNum, 2, '.', ''),
                        'appliesOnEachItem' => false,
                    ],
                ];
            } else {
                taqi_json_response([
                    'success' => false,
                    'message' => 'Tipe diskon tidak valid.',
                ], 400);
            }

            $gql = <<<'GRAPHQL'
mutation CreateBasicDiscountCode($basicCodeDiscount: DiscountCodeBasicInput!) {
  discountCodeBasicCreate(basicCodeDiscount: $basicCodeDiscount) {
    codeDiscountNode {
      id
      codeDiscount {
        ... on DiscountCodeBasic {
          title
          status
        }
      }
    }
    userErrors {
      field
      message
    }
  }
}
GRAPHQL;

            $discountInput = [
                'title' => $title,
                'code' => $code,
                'startsAt' => $startsAt,
                'appliesOncePerCustomer' => $oncePerCustomer,
                'context' => [
                    'all' => 'ALL',
                ],
                'customerGets' => [
                    'value' => $customerValue,
                    'items' => [
                        'all' => true,
                    ],
                ],
            ];
            if ($endsAt !== null) {
                $discountInput['endsAt'] = $endsAt;
            }
            if ($usageLimit !== null && $usageLimit > 0) {
                $discountInput['usageLimit'] = $usageLimit;
            }
            if ($minSubtotal !== null && $minSubtotal > 0) {
                $discountInput['minimumRequirement'] = [
                    'subtotal' => [
                        'greaterThanOrEqualToSubtotal' => number_format($minSubtotal, 2, '.', ''),
                    ],
                ];
            }

            $data = shopify_admin_graphql($cfg, $gql, ['basicCodeDiscount' => $discountInput]);
            shopify_check_user_errors($data, 'discountCodeBasicCreate');
            $res = $data['discountCodeBasicCreate'] ?? [];
        }

        taqi_json_response([
            'success' => true,
            'message' => 'Kode promo ' . $code . ' berhasil dibuat di Shopify.',
            'id' => $res['codeDiscountNode']['id'] ?? '',
        ]);
        break;

    case 'toggle_discount_status':
        $id = trim((string) ($input['id'] ?? ''));
        $enable = !empty($input['enable']);
        if ($id === '') {
            taqi_json_response(['success' => false, 'message' => 'ID diskon wajib diisi.'], 400);
        }

        if ($enable) {
            $gql = <<<'GRAPHQL'
mutation ActivateDiscount($id: ID!) {
  discountCodeActivate(id: $id) {
    codeDiscountNode {
      id
      codeDiscount {
        __typename
        ... on DiscountCodeBasic { status }
        ... on DiscountCodeFreeShipping { status }
      }
    }
    userErrors {
      field
      message
    }
  }
}
GRAPHQL;
            $data = shopify_admin_graphql($cfg, $gql, ['id' => $id]);
            shopify_check_user_errors($data, 'discountCodeActivate');
        } else {
            $gql = <<<'GRAPHQL'
mutation DeactivateDiscount($id: ID!) {
  discountCodeDeactivate(id: $id) {
    codeDiscountNode {
      id
      codeDiscount {
        __typename
        ... on DiscountCodeBasic { status }
        ... on DiscountCodeFreeShipping { status }
      }
    }
    userErrors {
      field
      message
    }
  }
}
GRAPHQL;
            $data = shopify_admin_graphql($cfg, $gql, ['id' => $id]);
            shopify_check_user_errors($data, 'discountCodeDeactivate');
        }

        taqi_json_response([
            'success' => true,
            'message' => $enable ? 'Kode promo diaktifkan.' : 'Kode promo dinonaktifkan.',
        ]);
        break;

    case 'delete_discount':
        $id = trim((string) ($input['id'] ?? ''));
        if ($id === '') {
            taqi_json_response(['success' => false, 'message' => 'ID diskon wajib diisi.'], 400);
        }

        $gql = <<<'GRAPHQL'
mutation DeleteDiscount($id: ID!) {
  discountCodeDelete(id: $id) {
    deletedCodeDiscountId
    userErrors {
      field
      message
    }
  }
}
GRAPHQL;
        $data = shopify_admin_graphql($cfg, $gql, ['id' => $id]);
        shopify_check_user_errors($data, 'discountCodeDelete');

        taqi_json_response([
            'success' => true,
            'message' => 'Kode promo berhasil dihapus dari Shopify.',
        ]);
        break;

    case 'list_customers':
        $first = isset($input['first']) ? max(1, min(50, (int) $input['first'])) : 20;
        $last = isset($input['last']) ? max(1, min(50, (int) $input['last'])) : null;
        $after = !empty($input['after']) ? (string) $input['after'] : null;
        $before = !empty($input['before']) ? (string) $input['before'] : null;
        $search = trim((string) ($input['search'] ?? ''));

        $custQueryParts = [];
        if ($search !== '') {
            $safeSearch = preg_replace('/["\\\\:()]/', ' ', $search);
            if (trim((string) $safeSearch) !== '') {
                $custQueryParts[] = trim((string) $safeSearch);
            }
        }
        $custQueryStr = implode(' AND ', $custQueryParts);

        $gqlFull = <<<'GRAPHQL'
query AdminCustomersFull($first: Int, $after: String, $last: Int, $before: String, $query: String) {
  customers(first: $first, after: $after, last: $last, before: $before, query: $query, sortKey: UPDATED_AT, reverse: true) {
    pageInfo {
      hasNextPage
      hasPreviousPage
      startCursor
      endCursor
    }
    edges {
      node {
        id
        displayName
        firstName
        lastName
        state
        verifiedEmail
        numberOfOrders
        createdAt
        amountSpent {
          amount
          currencyCode
        }
        defaultEmailAddress {
          emailAddress
        }
        defaultPhoneNumber {
          phoneNumber
        }
        defaultAddress {
          city
          province
          country
          countryCodeV2
        }
        tags
      }
    }
  }
}
GRAPHQL;

        $gqlBasic = <<<'GRAPHQL'
query AdminCustomersBasic($first: Int, $after: String, $last: Int, $before: String, $query: String) {
  customers(first: $first, after: $after, last: $last, before: $before, query: $query, sortKey: UPDATED_AT, reverse: true) {
    pageInfo {
      hasNextPage
      hasPreviousPage
      startCursor
      endCursor
    }
    edges {
      node {
        id
        state
        verifiedEmail
        numberOfOrders
        createdAt
        amountSpent {
          amount
          currencyCode
        }
        tags
      }
    }
  }
}
GRAPHQL;

        $vars = ($last && $before)
            ? ['last' => $last, 'before' => $before]
            : ['first' => $first, 'after' => $after];
        if ($custQueryStr !== '') {
            $vars['query'] = $custQueryStr;
        }

        $piiRestricted = false;
        $rawRes = shopify_admin_graphql_raw($cfg, $gqlFull, $vars);
        if (empty($rawRes['ok'])) {
            $errMsg = (string) ($rawRes['message'] ?? '');
            if (stripos($errMsg, 'protected') !== false || stripos($errMsg, 'not approved') !== false || stripos($errMsg, 'Access denied') !== false) {
                $piiRestricted = true;
                $rawRes = shopify_admin_graphql_raw($cfg, $gqlBasic, $vars);
            }
        }
        if (empty($rawRes['ok'])) {
            taqi_json_response([
                'success' => false,
                'message' => $rawRes['message'] ?? 'Gagal memuat daftar pelanggan Shopify.',
            ], (int) ($rawRes['status'] ?? 400));
        }

        $conn = $rawRes['data']['customers'] ?? [];
        $customers = [];
        foreach (($conn['edges'] ?? []) as $edge) {
            $n = $edge['node'] ?? [];
            if (empty($n['id'])) {
                continue;
            }
            $spent = $n['amountSpent'] ?? ['amount' => '0.00', 'currencyCode' => 'USD'];
            $addr = $n['defaultAddress'] ?? [];
            $fullName = trim((string) ($n['displayName'] ?? trim((string) (($n['firstName'] ?? '') . ' ' . ($n['lastName'] ?? '')))));
            if ($fullName === '') {
                $shortId = preg_replace('/^.*\//', '', (string) $n['id']);
                $fullName = $piiRestricted ? ('Customer #' . $shortId) : 'Guest / No Name';
            }

            $customers[] = [
                'id' => $n['id'],
                'displayName' => $fullName,
                'email' => $n['defaultEmailAddress']['emailAddress'] ?? '',
                'phone' => $n['defaultPhoneNumber']['phoneNumber'] ?? '',
                'state' => $n['state'] ?? 'ENABLED',
                'verifiedEmail' => !empty($n['verifiedEmail']),
                'numberOfOrders' => (int) ($n['numberOfOrders'] ?? 0),
                'amountSpent' => number_format((float) ($spent['amount'] ?? 0), 2, '.', ''),
                'currencyCode' => $spent['currencyCode'] ?? 'USD',
                'city' => $addr['city'] ?? '',
                'province' => $addr['province'] ?? '',
                'country' => $addr['country'] ?? '',
                'countryCode' => $addr['countryCodeV2'] ?? '',
                'tags' => is_array($n['tags'] ?? null) ? $n['tags'] : [],
                'createdAt' => $n['createdAt'] ?? '',
            ];
        }

        taqi_json_response([
            'success' => true,
            'piiRestricted' => $piiRestricted,
            'customers' => $customers,
            'pageInfo' => $conn['pageInfo'] ?? [
                'hasNextPage' => false,
                'hasPreviousPage' => false,
                'startCursor' => null,
                'endCursor' => null,
            ],
        ]);
        break;

    case 'get_customer_detail':
        $custId = trim((string) ($input['id'] ?? ''));
        if ($custId === '') {
            taqi_json_response(['success' => false, 'message' => 'ID pelanggan wajib diisi.'], 400);
        }

        $gqlCustFull = <<<'GRAPHQL'
query CustomerDetailFull($id: ID!) {
  customer(id: $id) {
    id
    displayName
    firstName
    lastName
    state
    verifiedEmail
    note
    numberOfOrders
    createdAt
    amountSpent {
      amount
      currencyCode
    }
    defaultEmailAddress {
      emailAddress
    }
    defaultPhoneNumber {
      phoneNumber
    }
    defaultAddress {
      name
      address1
      address2
      city
      province
      country
      countryCodeV2
      zip
      phone
    }
    tags
    orders(first: 15, sortKey: CREATED_AT, reverse: true) {
      edges {
        node {
          id
          name
          createdAt
          displayFinancialStatus
          displayFulfillmentStatus
          totalPriceSet {
            shopMoney {
              amount
              currencyCode
            }
          }
        }
      }
    }
  }
}
GRAPHQL;

        $gqlCustBasic = <<<'GRAPHQL'
query CustomerDetailBasic($id: ID!) {
  customer(id: $id) {
    id
    state
    verifiedEmail
    numberOfOrders
    createdAt
    amountSpent {
      amount
      currencyCode
    }
    tags
    orders(first: 15, sortKey: CREATED_AT, reverse: true) {
      edges {
        node {
          id
          name
          createdAt
          displayFinancialStatus
          displayFulfillmentStatus
          totalPriceSet {
            shopMoney {
              amount
              currencyCode
            }
          }
        }
      }
    }
  }
}
GRAPHQL;

        $piiRestricted = false;
        $rawRes = shopify_admin_graphql_raw($cfg, $gqlCustFull, ['id' => $custId]);
        if (empty($rawRes['ok'])) {
            $errMsg = (string) ($rawRes['message'] ?? '');
            if (stripos($errMsg, 'protected') !== false || stripos($errMsg, 'not approved') !== false || stripos($errMsg, 'Access denied') !== false) {
                $piiRestricted = true;
                $rawRes = shopify_admin_graphql_raw($cfg, $gqlCustBasic, ['id' => $custId]);
            }
        }
        if (empty($rawRes['ok'])) {
            taqi_json_response([
                'success' => false,
                'message' => $rawRes['message'] ?? 'Gagal memuat detail pelanggan Shopify.',
            ], (int) ($rawRes['status'] ?? 400));
        }

        $c = $rawRes['data']['customer'] ?? null;
        if (!$c) {
            taqi_json_response(['success' => false, 'message' => 'Data pelanggan tidak ditemukan.'], 404);
        }

        $orders = [];
        foreach (($c['orders']['edges'] ?? []) as $oe) {
            $on = $oe['node'] ?? [];
            $m = $on['totalPriceSet']['shopMoney'] ?? ['amount' => '0.00', 'currencyCode' => 'USD'];
            $orders[] = [
                'id' => $on['id'] ?? '',
                'name' => $on['name'] ?? '',
                'createdAt' => $on['createdAt'] ?? '',
                'financialStatus' => $on['displayFinancialStatus'] ?? '-',
                'fulfillmentStatus' => $on['displayFulfillmentStatus'] ?? '-',
                'totalAmount' => $m['amount'] ?? '0.00',
                'currencyCode' => $m['currencyCode'] ?? 'USD',
            ];
        }

        $spent = $c['amountSpent'] ?? ['amount' => '0.00', 'currencyCode' => 'USD'];
        $fullName = trim((string) ($c['displayName'] ?? trim((string) (($c['firstName'] ?? '') . ' ' . ($c['lastName'] ?? '')))));
        if ($fullName === '') {
            $shortId = preg_replace('/^.*\//', '', (string) $c['id']);
            $fullName = $piiRestricted ? ('Customer #' . $shortId) : 'Guest / No Name';
        }

        taqi_json_response([
            'success' => true,
            'piiRestricted' => $piiRestricted,
            'customer' => [
                'id' => $c['id'] ?? '',
                'displayName' => $fullName,
                'email' => $c['defaultEmailAddress']['emailAddress'] ?? '',
                'phone' => $c['defaultPhoneNumber']['phoneNumber'] ?? '',
                'state' => $c['state'] ?? 'ENABLED',
                'verifiedEmail' => !empty($c['verifiedEmail']),
                'note' => $c['note'] ?? '',
                'numberOfOrders' => (int) ($c['numberOfOrders'] ?? 0),
                'amountSpent' => number_format((float) ($spent['amount'] ?? 0), 2, '.', ''),
                'currencyCode' => $spent['currencyCode'] ?? 'USD',
                'defaultAddress' => $c['defaultAddress'] ?? null,
                'tags' => is_array($c['tags'] ?? null) ? $c['tags'] : [],
                'createdAt' => $c['createdAt'] ?? '',
                'orders' => $orders,
            ],
        ]);
        break;

    case 'get_shop_overview':
        $shopGql = <<<'GRAPHQL'
query ShopOverview {
  shop {
    name
    contactEmail
    currencyCode
    myshopifyDomain
    primaryDomain {
      url
    }
  }
}
GRAPHQL;
        $rawShop = shopify_admin_graphql_raw($cfg, $shopGql);
        if (empty($rawShop['ok'])) {
            taqi_json_response([
                'success' => true,
                'storeDomain' => $cfg['domain'],
                'shop' => [
                    'name' => 'Taqi Garden',
                    'currencyCode' => 'USD',
                    'myshopifyDomain' => $cfg['domain'],
                    'contactEmail' => '',
                    'primaryUrl' => '',
                ],
            ]);
        }
        $sNode = $rawShop['data']['shop'] ?? [];
        taqi_json_response([
            'success' => true,
            'storeDomain' => $cfg['domain'],
            'shop' => [
                'name' => $sNode['name'] ?? 'Taqi Garden',
                'currencyCode' => $sNode['currencyCode'] ?? 'USD',
                'myshopifyDomain' => $sNode['myshopifyDomain'] ?? $cfg['domain'],
                'contactEmail' => $sNode['contactEmail'] ?? '',
                'primaryUrl' => $sNode['primaryDomain']['url'] ?? '',
            ],
        ]);
        break;

    default:
        taqi_json_response([
            'success' => false,
            'message' => 'Aksi tidak dikenal.'
        ], 400);
}
