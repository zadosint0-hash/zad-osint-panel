<?php
header('Content-Type: application/json; charset=utf-8');
header('Access-Control-Allow-Origin: *');
header('Access-Control-Allow-Methods: GET, POST, OPTIONS');
header('Access-Control-Allow-Headers: Content-Type, X-API-Key, Key');

if ($_SERVER['REQUEST_METHOD'] === 'OPTIONS') {
    http_response_code(204);
    exit;
}

// ============================================================================
// CONFIG (Env vars supported + Bot/GitHub auto-updatable block + 512MB safe)
// ============================================================================
$API_KEY = getenv('API_KEY') ?: 'mafia';
$DEVELOPER_TAG = getenv('DEVELOPER_TAG') ?: 'SN X MAFIA X H4X';

// Fast DB engine API endpoint (e.g. Render service that queries paired dataN.db from HF / temp)
$SQL_DB_ENGINE_URL = rtrim(
    getenv('SQL_DB_ENGINE_URL') ?: (getenv('DB_ENGINE_URL') ?: 'https://your-sql-db-engine.onrender.com'),
    '/'
);
$SQL_ENGINE_TYPE = getenv('SQL_ENGINE_TYPE') ?: 'paired-sqlite-db'; // paired-sqlite-db | sqlite-indexed | sql-indexed
$KEEP_512MB_FREE = (getenv('KEEP_512MB_FREE') ?: '1') === '1';
$SQL_MAX_DB_MB = floatval(getenv('SQL_MAX_DB_MB') ?: '350');

// Hugging Face repo/bucket config for auto-detecting data1.parquet, data1.db, data2.parquet, data2.db...
$HF_REPO_ID = getenv('HF_REPO_ID') ?: 'Sunnykajaubs/Inddatainonefile-bucket';
$HF_REPO_TYPE = getenv('HF_REPO_TYPE') ?: 'datasets'; // datasets | models | spaces | bucket
$HF_REVISION = getenv('HF_REVISION') ?: 'main';
$HF_TOKEN = getenv('HF_TOKEN') ?: ''; // Optional if private

// Optional GitHub raw index.php URL so moving servers can also pull latest auto-updated list
$GITHUB_RAW_INDEX_URL = getenv('GITHUB_RAW_INDEX_URL') ?: '';

// Optional local disk check (for compatibility / diagnostics)
$MIN_FREE_GB_FOR_DOWNLOAD = floatval(getenv('MIN_FREE_GB_FOR_DOWNLOAD') ?: '100');

// BOT_AUTO_FILES_START
$BOT_PARQUET_FILES = [
    // Auto-updated by bot on GitHub, e.g.:
    // "https://huggingface.co/datasets/Sunnykajaubs/Inddatainonefile-bucket/resolve/main/data1.parquet",
    // "https://huggingface.co/datasets/Sunnykajaubs/Inddatainonefile-bucket/resolve/main/data2.parquet",
];
$BOT_DB_FILES = [
    // Auto-updated by bot on GitHub (or auto-paired from dataN.parquet -> dataN.db), e.g.:
    // "https://huggingface.co/datasets/Sunnykajaubs/Inddatainonefile-bucket/resolve/main/data1.db",
    // "https://huggingface.co/datasets/Sunnykajaubs/Inddatainonefile-bucket/resolve/main/data2.db",
];
// BOT_AUTO_FILES_END

// ============================================================================
// HELPERS
// ============================================================================
function clean_num(?string $raw): string {
    if (!$raw) return '';
    $digits = preg_replace('/\D+/', '', $raw);
    if (!$digits) return '';
    if (strlen($digits) === 12 && str_starts_with($digits, '91')) {
        $digits = substr($digits, 2);
    } elseif (strlen($digits) === 11 && str_starts_with($digits, '0')) {
        $digits = substr($digits, 1);
    }
    return $digits;
}

function get_disk_info(string $dir): array {
    $free = @disk_free_space($dir);
    $total = @disk_total_space($dir);
    $gb = 1024 ** 3;
    $mb = 1024 ** 2;
    return [
        'free_gb' => $free !== false ? round($free / $gb, 2) : 0.0,
        'total_gb' => $total !== false ? round($total / $gb, 2) : 0.0,
        'free_mb' => $free !== false ? round($free / $mb, 2) : 0.0,
        'total_mb' => $total !== false ? round($total / $mb, 2) : 0.0,
    ];
}

function extract_key(): string {
    if (!empty($_GET['key'])) {
        return trim((string)$_GET['key']);
    }
    $headers = function_exists('getallheaders') ? getallheaders() : [];
    foreach ($headers as $k => $v) {
        $lk = strtolower((string)$k);
        if ($lk === 'x-api-key' || $lk === 'key') {
            return trim((string)$v);
        }
    }
    $rawQuery = $_SERVER['QUERY_STRING'] ?? '';
    $normalized = str_replace('?', '&', $rawQuery);
    foreach (explode('&', $normalized) as $part) {
        $part = trim($part);
        if ($part === '') continue;
        if (str_starts_with($part, 'key-')) {
            return trim(substr($part, 4));
        }
        if (str_starts_with($part, 'key=')) {
            return trim(urldecode(substr($part, 4)));
        }
    }
    return '';
}

function extract_number(): string {
    foreach (['number', 'mobile', 'num', 'q'] as $param) {
        if (!empty($_GET[$param])) {
            $c = clean_num((string)$_GET[$param]);
            if ($c !== '') return $c;
        }
    }

    $uri = $_SERVER['REQUEST_URI'] ?? '';
    $path = parse_url($uri, PHP_URL_PATH) ?: '';
    if (preg_match('/num=([0-9+\-\s]+)/i', $path, $m)) {
        $c = clean_num($m[1]);
        if ($c !== '') return $c;
    }

    $rawQuery = $_SERVER['QUERY_STRING'] ?? '';
    $normalized = str_replace('?', '&', $rawQuery);
    foreach (explode('&', $normalized) as $part) {
        $val = str_contains($part, '=') ? substr($part, strpos($part, '=') + 1) : $part;
        $c = clean_num(urldecode($val));
        if (strlen($c) >= 10) return $c;
    }

    if (preg_match('/num=([0-9+\-\s]+)/i', $normalized, $m2)) {
        $c = clean_num($m2[1]);
        if ($c !== '') return $c;
    }

    return '';
}

function http_request(string $url, int $timeout = 15, string $method = 'GET', ?string $postBody = null, array $extraHeaders = []): array {
    $headers = array_merge([
        'User-Agent: ZAD-OSINT-PairedDB-Gateway/2.3',
        'Accept: application/json',
    ], $extraHeaders);

    if (function_exists('curl_init')) {
        $ch = curl_init($url);
        $opts = [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_FOLLOWLOCATION => true,
            CURLOPT_TIMEOUT => $timeout,
            CURLOPT_CONNECTTIMEOUT => 8,
            CURLOPT_HTTPHEADER => $headers,
        ];
        if ($method === 'POST') {
            $opts[CURLOPT_POST] = true;
            $opts[CURLOPT_POSTFIELDS] = $postBody ?? '';
            $opts[CURLOPT_HTTPHEADER][] = 'Content-Type: application/json';
        }
        curl_setopt_array($ch, $opts);
        $body = curl_exec($ch);
        $err = curl_error($ch);
        $code = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
        curl_close($ch);

        if ($body === false || $err) {
            return ['ok' => false, 'code' => $code ?: 502, 'error' => $err ?: 'HTTP request failed', 'body' => ''];
        }
        return ['ok' => ($code >= 200 && $code < 300), 'code' => $code, 'error' => ($code >= 200 && $code < 300) ? '' : "HTTP $code", 'body' => (string)$body];
    }

    $ctx = stream_context_create([
        'http' => [
            'method' => $method,
            'timeout' => $timeout,
            'header' => implode("\r\n", $headers) . ($method === 'POST' ? "\r\nContent-Type: application/json" : ""),
            'content' => $postBody ?? '',
            'ignore_errors' => true,
        ],
    ]);
    $body = @file_get_contents($url, false, $ctx);
    if ($body === false) {
        return ['ok' => false, 'code' => 502, 'error' => 'Stream request failed', 'body' => ''];
    }
    return ['ok' => true, 'code' => 200, 'error' => '', 'body' => (string)$body];
}

function build_hf_resolve_url(string $repoId, string $repoType, string $rev, string $path): string {
    $cleanPath = ltrim($path, '/');
    if ($repoType === 'datasets') {
        return "https://huggingface.co/datasets/{$repoId}/resolve/{$rev}/{$cleanPath}";
    }
    if ($repoType === 'spaces') {
        return "https://huggingface.co/spaces/{$repoId}/resolve/{$rev}/{$cleanPath}";
    }
    return "https://huggingface.co/{$repoId}/resolve/{$rev}/{$cleanPath}";
}

function natural_data_sort(array $urls, string $extRegex): array {
    usort($urls, function ($a, $b) use ($extRegex) {
        preg_match($extRegex, basename(parse_url($a, PHP_URL_PATH) ?: $a), $ma);
        preg_match($extRegex, basename(parse_url($b, PHP_URL_PATH) ?: $b), $mb);
        $na = isset($ma[1]) ? (int)$ma[1] : PHP_INT_MAX;
        $nb = isset($mb[1]) ? (int)$mb[1] : PHP_INT_MAX;
        if ($na !== $nb) return $na <=> $nb;
        return strcmp($a, $b);
    });
    return array_values(array_unique($urls));
}

function parse_urls_from_php_block(string $phpCode, string $ext): array {
    $urls = [];
    if (preg_match('/\/\/\s*BOT_AUTO_FILES_START(.*?)\/\/\s*BOT_AUTO_FILES_END/s', $phpCode, $block)) {
        $qExt = preg_quote($ext, '/');
        if (preg_match_all('/https?:\/\/[^\s"\']+' . $qExt . '/i', $block[1], $m)) {
            foreach ($m[0] as $u) {
                $urls[] = trim($u);
            }
        }
    }
    return $urls;
}

function auto_detect_hf_assets(
    string $repoId,
    string $repoType,
    string $rev,
    string $token,
    array $seedParquet,
    array $seedDb,
    string $githubRawUrl
): array {
    $parquetFound = $seedParquet;
    $dbFound = $seedDb;

    $cacheFile = sys_get_temp_dir() . '/hf_paired_assets_' . md5($repoId . '|' . $repoType . '|' . $rev) . '.json';
    $cacheTtl = 60;

    if (file_exists($cacheFile) && (time() - filemtime($cacheFile)) < $cacheTtl) {
        $cached = json_decode((string)file_get_contents($cacheFile), true);
        if (is_array($cached) && isset($cached['parquet'], $cached['db'])) {
            return [
                'parquet' => natural_data_sort(array_merge($parquetFound, $cached['parquet'])),
                'db' => natural_data_sort(array_merge($dbFound, $cached['db'])),
            ];
        }
    }

    if ($githubRawUrl !== '') {
        $ghRes = http_request($githubRawUrl, 8);
        if ($ghRes['ok'] && $ghRes['body'] !== '') {
            $parquetFound = array_merge($parquetFound, parse_urls_from_php_block($ghRes['body'], '.parquet'));
            $dbFound = array_merge($dbFound, parse_urls_from_php_block($ghRes['body'], '.db'));
        }
    }

    $extraHeaders = [];
    if ($token !== '') {
        $extraHeaders[] = 'Authorization: Bearer ' . $token;
    }

    if ($repoType === 'datasets') {
        $apiUrl = "https://huggingface.co/api/datasets/{$repoId}/tree/{$rev}?recursive=1";
    } elseif ($repoType === 'spaces') {
        $apiUrl = "https://huggingface.co/api/spaces/{$repoId}/tree/{$rev}?recursive=1";
    } else {
        $apiUrl = "https://huggingface.co/api/models/{$repoId}/tree/{$rev}?recursive=1";
    }

    $res = http_request($apiUrl, 10, 'GET', null, $extraHeaders);
    if ($res['ok'] && $res['body'] !== '') {
        $tree = json_decode($res['body'], true);
        if (is_array($tree)) {
            foreach ($tree as $entry) {
                $path = is_array($entry) ? (string)($entry['path'] ?? '') : '';
                if ($path === '') continue;
                if (preg_match('/(^|\/)data\d*\.parquet$/i', $path)) {
                    $pUrl = build_hf_resolve_url($repoId, $repoType, $rev, $path);
                    $parquetFound[] = $pUrl;
                    // Also infer matching dataN.db URL on Hugging Face if present or expected
                    $dbPath = preg_replace('/\.parquet$/i', '.db', $path);
                    $dbFound[] = build_hf_resolve_url($repoId, $repoType, $rev, $dbPath);
                } elseif (preg_match('/(^|\/)data\d*\.db$/i', $path)) {
                    $dbFound[] = build_hf_resolve_url($repoId, $repoType, $rev, $path);
                }
            }
        }
    }

    $sortedParquet = natural_data_sort($parquetFound, '/data(\d+)\.parquet/i');
    $sortedDb = natural_data_sort($dbFound, '/data(\d+)\.db/i');

    $out = [
        'parquet' => $sortedParquet,
        'db' => $sortedDb,
    ];
    if (!empty($sortedParquet) || !empty($sortedDb)) {
        @file_put_contents($cacheFile, json_encode($out));
    }
    return $out;
}

function pair_parquet_and_db(array $parquetUrls, array $dbUrls): array {
    $dbByKey = [];
    foreach ($dbUrls as $dUrl) {
        $base = strtolower(basename(parse_url($dUrl, PHP_URL_PATH) ?: $dUrl));
        $key = preg_replace('/\.db$/', '', $base);
        $dbByKey[$key] = $dUrl;
    }

    $pairs = [];
    foreach ($parquetUrls as $pUrl) {
        $base = strtolower(basename(parse_url($pUrl, PHP_URL_PATH) ?: $pUrl));
        $key = preg_replace('/\.parquet$/', '', $base);
        $pairs[] = [
            'dataset' => $key,
            'parquet_url' => $pUrl,
            'db_url' => $dbByKey[$key] ?? preg_replace('/\.parquet(\?.*)?$/i', '.db$1', $pUrl),
        ];
    }
    return $pairs;
}

// ============================================================================
// ROUTING
// ============================================================================
$uriPath = parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH) ?: '/';
$disk = get_disk_info(__DIR__);
$assets = auto_detect_hf_assets(
    $HF_REPO_ID,
    $HF_REPO_TYPE,
    $HF_REVISION,
    $HF_TOKEN,
    $BOT_PARQUET_FILES,
    $BOT_DB_FILES,
    $GITHUB_RAW_INDEX_URL
);
$parquetFiles = $assets['parquet'];
$dbFiles = $assets['db'];
$pairedDatasets = pair_parquet_and_db($parquetFiles, $dbFiles);

// Health / Auto-Detect Status Endpoint
if ($uriPath === '/' || $uriPath === '/health' || $uriPath === '/index.php') {
    $sqlHealth = ['status' => false, 'error' => 'SQL_DB_ENGINE_URL not configured'];
    if ($SQL_DB_ENGINE_URL !== '' && !str_contains($SQL_DB_ENGINE_URL, 'your-sql-db-engine.onrender.com')) {
        $hRes = http_request($SQL_DB_ENGINE_URL . '/health', 8);
        if ($hRes['ok']) {
            $decoded = json_decode($hRes['body'], true);
            $sqlHealth = is_array($decoded) ? $decoded : ['status' => true, 'raw' => substr($hRes['body'], 0, 200)];
        } else {
            $sqlHealth = ['status' => false, 'error' => $hRes['error']];
        }
    }

    echo json_encode([
        'status' => true,
        'mode' => 'paired-hf-parquet-db-gateway',
        'version' => '2.3.0',
        'developer' => $DEVELOPER_TAG,
        'sql_engine_type' => $SQL_ENGINE_TYPE,
        'keep_512mb_free' => $KEEP_512MB_FREE,
        'sql_max_db_mb' => $SQL_MAX_DB_MB,
        'hf_repo' => $HF_REPO_ID,
        'detected_parquet_count' => count($parquetFiles),
        'detected_db_count' => count($dbFiles),
        'detected_parquet_files' => $parquetFiles,
        'detected_db_files' => $dbFiles,
        'paired_datasets' => $pairedDatasets,
        'disk' => $disk,
        'min_free_gb_for_download' => $MIN_FREE_GB_FOR_DOWNLOAD,
        'sql_db_engine_url' => $SQL_DB_ENGINE_URL,
        'sql_db_engine_health' => $sqlHealth,
    ], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    exit;
}

// Lookup Endpoint (/api/num, /api/num=..., /lookup, etc.)
if (stripos($uriPath, 'num') !== false || stripos($uriPath, 'lookup') !== false) {
    $keyVal = extract_key();
    if ($keyVal !== $API_KEY) {
        http_response_code(401);
        echo json_encode([
            'status' => false,
            'success' => false,
            'developer' => $DEVELOPER_TAG,
            'error' => 'Invalid API key',
            'data' => [],
        ], JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE);
        exit;
    }

    $numVal = extract_number();
    if ($numVal === '') {
        http_response_code(400);
        echo json_encode([
            'status' => false,
            'success' => false,
            'developer' => $DEVELOPER_TAG,
            'error' => 'Valid number required',
            'data' => [],
        ], JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE);
        exit;
    }

    if (empty($pairedDatasets)) {
        http_response_code(404);
        echo json_encode([
            'status' => false,
            'success' => false,
            'developer' => $DEVELOPER_TAG,
            'number' => $numVal,
            'detected_parquet_count' => 0,
            'detected_db_count' => 0,
            'error' => 'No data*.parquet / data*.db files detected yet',
            'data' => [],
        ], JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE);
        exit;
    }

    if ($SQL_DB_ENGINE_URL === '' || str_contains($SQL_DB_ENGINE_URL, 'your-sql-db-engine.onrender.com')) {
        http_response_code(503);
        echo json_encode([
            'status' => false,
            'success' => false,
            'developer' => $DEVELOPER_TAG,
            'number' => $numVal,
            'sql_engine_type' => $SQL_ENGINE_TYPE,
            'keep_512mb_free' => $KEEP_512MB_FREE,
            'sql_max_db_mb' => $SQL_MAX_DB_MB,
            'detected_parquet_count' => count($parquetFiles),
            'detected_db_count' => count($dbFiles),
            'paired_datasets' => $pairedDatasets,
            'error' => 'SQL_DB_ENGINE_URL is not configured yet.',
            'data' => [],
        ], JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE);
        exit;
    }

    $payloadIn = json_encode([
        'number' => $numVal,
        'key' => $keyVal,
        'engine' => $SQL_ENGINE_TYPE,
        'keep_512mb_free' => $KEEP_512MB_FREE,
        'sql_max_db_mb' => $SQL_MAX_DB_MB,
        'parquet_files' => $parquetFiles,
        'db_files' => $dbFiles,
        'paired_datasets' => $pairedDatasets,
    ]);

    $qRes = http_request($SQL_DB_ENGINE_URL . '/lookup', 20, 'POST', $payloadIn);
    if (!$qRes['ok']) {
        $fallbackUrl = $SQL_DB_ENGINE_URL . '/api/num?number=' . urlencode($numVal) . '&key=' . urlencode($keyVal);
        $qRes = http_request($fallbackUrl, 20, 'GET');
    }

    if (!$qRes['ok']) {
        http_response_code(502);
        echo json_encode([
            'status' => false,
            'success' => false,
            'developer' => $DEVELOPER_TAG,
            'number' => $numVal,
            'sql_engine_type' => $SQL_ENGINE_TYPE,
            'detected_parquet_count' => count($parquetFiles),
            'detected_db_count' => count($dbFiles),
            'error' => 'SQL DB engine error: ' . $qRes['error'],
            'data' => [],
        ], JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE);
        exit;
    }

    $decoded = json_decode($qRes['body'], true);
    if (!is_array($decoded)) {
        http_response_code(502);
        echo json_encode([
            'status' => false,
            'success' => false,
            'developer' => $DEVELOPER_TAG,
            'number' => $numVal,
            'sql_engine_type' => $SQL_ENGINE_TYPE,
            'detected_parquet_count' => count($parquetFiles),
            'detected_db_count' => count($dbFiles),
            'error' => 'Invalid JSON response from SQL DB engine',
            'data' => [],
        ], JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE);
        exit;
    }

    $decoded['developer'] = $DEVELOPER_TAG;
    $decoded['engine'] = $SQL_ENGINE_TYPE;
    $decoded['detected_parquet_count'] = count($parquetFiles);
    $decoded['detected_db_count'] = count($dbFiles);
    echo json_encode($decoded, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE);
    exit;
}

http_response_code(404);
echo json_encode([
    'status' => false,
    'success' => false,
    'developer' => $DEVELOPER_TAG,
    'error' => 'Endpoint not found. Use /health or /api/num?number=...&key=mafia',
    'data' => [],
], JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE);
