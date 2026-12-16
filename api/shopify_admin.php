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

function shopify_admin_graphql(array $cfg, string $query, array $variables = [], bool $retried = false): array
{
    if (!$cfg['configured']) {
        taqi_json_response([
            'success' => false,
            'code' => 'NOT_CONFIGURED',
            'message' => 'Konfigurasi Shopify Admin di config/secrets.php belum diisi.'
        ], 400);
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

    // Jika token kadaluarsa (401) dan memakai Client Credentials, refresh otomatis 1x
    if ($res['status'] === 401 && !empty($cfg['has_client_creds']) && !$retried) {
        return shopify_admin_graphql($cfg, $query, $variables, true);
    }

    if ($res['status'] < 200 || $res['status'] >= 300) {
        $detail = $res['error'] ? (' (' . $res['error'] . ')') : '';
        taqi_json_response([
            'success' => false,
            'message' => 'Shopify Admin API HTTP ' . $res['status'] . $detail
        ], $res['status'] >= 400 ? $res['status'] : 502);
    }

    $decoded = json_decode($res['body'], true);
    if (!is_array($decoded)) {
        taqi_json_response([
            'success' => false,
            'message' => 'Respons Shopify Admin API bukan JSON yang valid.'
        ], 502);
    }

    if (!empty($decoded['errors'])) {
        $msgs = array_map(function ($err) {
            return is_array($err) ? ($err['message'] ?? json_encode($err)) : (string) $err;
        }, $decoded['errors']);
        $combined = implode('; ', $msgs);

        if (stripos($combined, 'Access denied') !== false) {
            $activeScopes = shopify_inspect_active_scopes($cfg, $activeToken);
            $scopeHint = $activeScopes !== '' ? (' | Scope aktif pada token ini: [' . $activeScopes . ']') : '';
            taqi_json_response([
                'success' => false,
                'message' => 'Shopify GraphQL error: ' . $combined . $scopeHint . '. Pastikan di Dev Dashboard sudah Release versi terbaru dan App sudah di-Install/Update di toko.'
            ], 400);
        }

        taqi_json_response([
            'success' => false,
            'message' => 'Shopify GraphQL error: ' . $combined
        ], 400);
    }

    return $decoded['data'] ?? [];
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
    $postFields['file'] = new CURLFile($tmpName, $mime, $filename);

    $ch = curl_init($target['url']);
    curl_setopt_array($ch, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_POST => true,
        CURLOPT_POSTFIELDS => $postFields,
        CURLOPT_TIMEOUT => 30,
        CURLOPT_SSL_VERIFYPEER => true,
    ]);
    $uploadResp = curl_exec($ch);
    $uploadStatus = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
    $uploadErr = curl_error($ch);
    curl_close($ch);

    if ($uploadStatus < 200 || $uploadStatus >= 300) {
        throw new RuntimeException('Gagal mengirim file gambar ke Shopify CDN (HTTP ' . $uploadStatus . ' ' . $uploadErr . ').');
    }

    return (string) $target['resourceUrl'];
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

function shopify_set_inventory(array $cfg, string $inventoryItemId, int $quantity): void
{
    $locationId = shopify_get_primary_location_id($cfg);
    if (!$locationId) {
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
            'quantities' => [[
                'inventoryItemId' => $inventoryItemId,
                'locationId' => $locationId,
                'quantity' => max(0, $quantity),
            ]],
        ],
    ]);
    shopify_check_user_errors($data, 'inventorySetQuantities');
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
        $first = isset($input['first']) ? max(1, min(50, (int) $input['first'])) : 12;
        $last = isset($input['last']) ? max(1, min(50, (int) $input['last'])) : null;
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
        variants(first: 10) {
          edges {
            node {
              id
              title
              price
              sku
              inventoryQuantity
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
                'variantId' => $firstVariant['id'] ?? null,
                'price' => $firstVariant['price'] ?? '0.00',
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

        $tags = [];
        if ($tagsRaw !== '') {
            $tags = array_values(array_filter(array_map('trim', explode(',', $tagsRaw))));
        }

        $mediaInput = [];
        if (isset($_FILES['productImage']) && (int) $_FILES['productImage']['error'] === UPLOAD_ERR_OK) {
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

        $productFields = [
            'title' => $title,
            'productType' => $productType,
            'vendor' => $vendor !== '' ? $vendor : 'Taqi Garden',
            'status' => $status,
            'descriptionHtml' => $descriptionHtml,
            'tags' => $tags,
        ];

        if ($productId === '') {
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
        }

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

        taqi_json_response([
            'success' => true,
            'message' => 'Produk Shopify berhasil disimpan.',
            'productId' => $productId,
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

        $gql = <<<'GQL'
query AdminOrders($first: Int, $after: String, $last: Int, $before: String) {
  orders(first: $first, after: $after, last: $last, before: $before, sortKey: CREATED_AT, reverse: true) {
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
            ? ['last' => $last, 'before' => $before]
            : ['first' => $first, 'after' => $after];

        $data = shopify_admin_graphql($cfg, $gql, $vars);
        $conn = $data['orders'] ?? [];
        $items = array_map(function ($edge) {
            $n = $edge['node'];
            $lines = array_map(function ($lEdge) {
                return $lEdge['node']['quantity'] . 'x ' . $lEdge['node']['title'];
            }, $n['lineItems']['edges'] ?? []);
            $money = $n['totalPriceSet']['shopMoney'] ?? ['amount' => '0', 'currencyCode' => 'USD'];

            return [
                'id' => $n['id'],
                'name' => $n['name'],
                'createdAt' => $n['createdAt'],
                'financialStatus' => $n['displayFinancialStatus'] ?? '-',
                'fulfillmentStatus' => $n['displayFulfillmentStatus'] ?? '-',
                'totalAmount' => $money['amount'],
                'currencyCode' => $money['currencyCode'],
                'itemsSummary' => implode(', ', $lines),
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

    default:
        taqi_json_response([
            'success' => false,
            'message' => 'Aksi tidak dikenal.'
        ], 400);
}
