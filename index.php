<?php
declare(strict_types=1);

const APP_TITLE = '比特币随机排序';
const APP_VERSION = '1.1.0';
const DEFAULT_API_BASE_URLS = [
    'https://blockstream.info/api',
    'https://mempool.space/api',
];
const ALGORITHM_VERSION = 'btc-confirmed-last-block-last-tx-detail-draw-timestamp-extra-seed-sha256-sort-v3';
const DEFAULT_TIMEZONE = 'Asia/Shanghai';
const MAX_PARTICIPANTS = 20000;
const TABLE_PREVIEW_LIMIT = 50;
const DEFAULT_API_TIMEOUT_SECONDS = 45;
const DEFAULT_EXECUTION_TIMEOUT_SECONDS = 120;
const BITCOIN_GENESIS_TIMESTAMP = 1231006505;
const DEFAULT_HTTP_CACHE_TTL_SECONDS = 30;
const DEFAULT_IMMUTABLE_HTTP_CACHE_TTL_SECONDS = 86400;
const DEFAULT_CACHE_DIR = '/tmp/btc-lottery-cache';

final class DrawPendingException extends RuntimeException
{
}

final class InvalidInputException extends RuntimeException
{
}

function h(mixed $value): string
{
    return htmlspecialchars((string) $value, ENT_QUOTES, 'UTF-8');
}

function formatTimestamp(int $timestamp, string $timezone): string
{
    $date = (new DateTimeImmutable('@' . $timestamp))
        ->setTimezone(new DateTimeZone($timezone));

    return sprintf(
        '%s %s (UTC%s)',
        $date->format('Y-m-d H:i:s'),
        $date->format('e'),
        $date->format('P')
    );
}

function timezoneLabel(string $timezone): string
{
    $date = new DateTimeImmutable('now', new DateTimeZone($timezone));

    return sprintf('%s (UTC%s)', $timezone, $date->format('P'));
}

function apiBaseUrls(): array
{
    static $baseUrls = null;

    if ($baseUrls !== null) {
        return $baseUrls;
    }

    $envListValue = getenv('BTC_API_BASE_URLS');
    if (is_string($envListValue) && trim($envListValue) !== '') {
        $items = preg_split('/[\s,]+/', trim($envListValue)) ?: [];
        $baseUrls = [];

        foreach ($items as $item) {
            $item = trim($item);
            if ($item === '') {
                continue;
            }
            $baseUrls[] = rtrim($item, '/');
        }

        $baseUrls = array_values(array_unique($baseUrls));
        if ($baseUrls !== []) {
            return $baseUrls;
        }
    }

    $envValue = getenv('BTC_API_BASE_URL');
    if (is_string($envValue) && trim($envValue) !== '') {
        $baseUrls = [rtrim(trim($envValue), '/')];
        return $baseUrls;
    }

    $baseUrls = DEFAULT_API_BASE_URLS;
    return $baseUrls;
}

function apiBaseUrl(): string
{
    $baseUrls = apiBaseUrls();
    $baseUrl = $baseUrls[0] ?? DEFAULT_API_BASE_URLS[0];
    return $baseUrl;
}

function positiveIntEnv(string $name, int $default): int
{
    $value = getenv($name);
    if (!is_string($value) || trim($value) === '') {
        return $default;
    }

    $value = trim($value);
    if (!ctype_digit($value)) {
        return $default;
    }

    $parsed = (int) $value;
    return $parsed > 0 ? $parsed : $default;
}

function apiTimeoutSeconds(): int
{
    static $timeout = null;

    if ($timeout !== null) {
        return $timeout;
    }

    $timeout = positiveIntEnv('BTC_API_TIMEOUT_SECONDS', DEFAULT_API_TIMEOUT_SECONDS);
    return $timeout;
}

function bitcoinGenesisTimestamp(): int
{
    static $timestamp = null;

    if ($timestamp !== null) {
        return $timestamp;
    }

    $timestamp = positiveIntEnv('BTC_GENESIS_TIMESTAMP', BITCOIN_GENESIS_TIMESTAMP);
    return $timestamp;
}

function executionTimeoutSeconds(): int
{
    static $timeout = null;

    if ($timeout !== null) {
        return $timeout;
    }

    $timeout = positiveIntEnv('BTC_EXECUTION_TIMEOUT_SECONDS', DEFAULT_EXECUTION_TIMEOUT_SECONDS);
    return $timeout;
}

function applyRuntimeSettings(): void
{
    $executionTimeout = executionTimeoutSeconds();
    $apiTimeout = apiTimeoutSeconds();

    @ini_set('default_socket_timeout', (string) $apiTimeout);
    @ini_set('max_execution_time', (string) $executionTimeout);

    if (function_exists('set_time_limit')) {
        @set_time_limit($executionTimeout);
    }
}

function cacheDir(): string
{
    static $dir = null;

    if ($dir !== null) {
        return $dir;
    }

    $envValue = getenv('BTC_CACHE_DIR');
    if (is_string($envValue) && trim($envValue) !== '') {
        $dir = rtrim(trim($envValue), '/');
        return $dir;
    }

    $dir = DEFAULT_CACHE_DIR;
    return $dir;
}

function ensureCacheDir(): void
{
    $dir = cacheDir();
    if (is_dir($dir)) {
        return;
    }

    @mkdir($dir, 0777, true);
}

function cacheFilePath(string $namespace, string $key): string
{
    return cacheDir() . '/' . $namespace . '-' . sha1($key) . '.json';
}

function readCacheValue(string $namespace, string $key, int $ttlSeconds): ?string
{
    if ($ttlSeconds <= 0) {
        return null;
    }

    $path = cacheFilePath($namespace, $key);
    if (!is_file($path)) {
        return null;
    }

    $raw = @file_get_contents($path);
    if ($raw === false) {
        return null;
    }

    try {
        $payload = json_decode($raw, true, 512, JSON_THROW_ON_ERROR);
    } catch (Throwable) {
        return null;
    }

    if (!is_array($payload) || !isset($payload['cached_at'], $payload['value'])) {
        return null;
    }

    if ((time() - (int) $payload['cached_at']) > $ttlSeconds) {
        return null;
    }

    return is_string($payload['value']) ? $payload['value'] : null;
}

function writeCacheValue(string $namespace, string $key, string $value): void
{
    ensureCacheDir();

    $path = cacheFilePath($namespace, $key);
    $payload = json_encode([
        'cached_at' => time(),
        'value' => $value,
    ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);

    if (!is_string($payload)) {
        return;
    }

    @file_put_contents($path, $payload, LOCK_EX);
}

function httpCacheTtlSeconds(string $url): int
{
    if (preg_match('#/blocks(?:/tip/(?:height|hash))?$#', $url) === 1) {
        return positiveIntEnv('BTC_HTTP_CACHE_TTL_SECONDS', DEFAULT_HTTP_CACHE_TTL_SECONDS);
    }

    if (preg_match('#/blocks/\d+$#', $url) === 1 || preg_match('#/block-height/\d+$#', $url) === 1) {
        return positiveIntEnv('BTC_HTTP_CACHE_TTL_SECONDS', DEFAULT_HTTP_CACHE_TTL_SECONDS);
    }

    if (preg_match('#/block/[0-9a-f]+(?:/txids)?$#i', $url) === 1) {
        return positiveIntEnv('BTC_IMMUTABLE_HTTP_CACHE_TTL_SECONDS', DEFAULT_IMMUTABLE_HTTP_CACHE_TTL_SECONDS);
    }

    if (preg_match('#/tx/[0-9a-f]+$#i', $url) === 1) {
        return positiveIntEnv('BTC_IMMUTABLE_HTTP_CACHE_TTL_SECONDS', DEFAULT_IMMUTABLE_HTTP_CACHE_TTL_SECONDS);
    }

    return 0;
}

function buildQuery(array $overrides = []): string
{
    $params = [];
    foreach ($_GET as $key => $value) {
        if (!is_scalar($value)) {
            continue;
        }
        $params[$key] = (string) $value;
    }

    foreach ($overrides as $key => $value) {
        if ($value === null || $value === '') {
            unset($params[$key]);
            continue;
        }
        $params[$key] = (string) $value;
    }

    return http_build_query($params);
}

function resolveLocalApiPath(string $url): string
{
    $path = rawurldecode(substr($url, 7));

    if (preg_match('#^(.+)/blocks$#', $path, $matches) === 1) {
        return $matches[1] . '/blocks.json';
    }

    if (preg_match('#^(.+)/blocks/([^/]+)$#', $path, $matches) === 1) {
        return $matches[1] . '/blocks/' . $matches[2] . '.json';
    }

    if (preg_match('#^(.+)/blocks/tip/height$#', $path, $matches) === 1) {
        return $matches[1] . '/blocks_tip_height.txt';
    }

    if (preg_match('#^(.+)/block-height/([^/]+)$#', $path, $matches) === 1) {
        return $matches[1] . '/block-height/' . $matches[2] . '.txt';
    }

    if (preg_match('#^(.+)/block/([^/]+)/txids$#', $path, $matches) === 1) {
        return $matches[1] . '/block/' . $matches[2] . '/txids.json';
    }

    if (preg_match('#^(.+)/tx/([^/]+)$#', $path, $matches) === 1) {
        return $matches[1] . '/tx/' . $matches[2] . '.json';
    }

    if (preg_match('#^(.+)/block/([^/]+)$#', $path, $matches) === 1) {
        return $matches[1] . '/block/' . $matches[2] . '.json';
    }

    return $path;
}

function fetchText(string $url): string
{
    if (str_starts_with($url, 'file://')) {
        $localPath = resolveLocalApiPath($url);
        $body = @file_get_contents($localPath);
        if ($body === false) {
            $lastError = error_get_last();
            throw new RuntimeException('无法读取本地 mock API 数据：' . ($lastError['message'] ?? $localPath));
        }
        return trim($body);
    }

    $cacheTtl = httpCacheTtlSeconds($url);
    $cachedBody = readCacheValue('http', $url, $cacheTtl);
    if ($cachedBody !== null) {
        return $cachedBody;
    }

    $context = stream_context_create([
        'http' => [
            'method' => 'GET',
            'timeout' => apiTimeoutSeconds(),
            'ignore_errors' => true,
            'header' => implode("\r\n", [
                'Accept: application/json',
                'User-Agent: BTC-Lottery-Ranker/' . APP_VERSION,
            ]),
        ],
        'ssl' => [
            'verify_peer' => true,
            'verify_peer_name' => true,
        ],
    ]);

    $body = @file_get_contents($url, false, $context);
    $headers = $http_response_header ?? [];
    $lastErrorMessage = null;

    if ($body !== false) {
        $statusLine = $headers[0] ?? '';
        if (preg_match('/\s(\d{3})\s/', $statusLine, $matches) === 1) {
            $statusCode = (int) $matches[1];
            if ($statusCode < 400) {
                $trimmedBody = trim($body);
                writeCacheValue('http', $url, $trimmedBody);
                return $trimmedBody;
            }
            $lastErrorMessage = sprintf('区块数据服务返回了 HTTP %d：%s', $statusCode, $url);
        } else {
            $trimmedBody = trim($body);
            writeCacheValue('http', $url, $trimmedBody);
            return $trimmedBody;
        }
    } else {
        $lastError = error_get_last();
        $lastErrorMessage = $lastError['message'] ?? '未知错误';
    }

    if (function_exists('exec')) {
        $accept = escapeshellarg('Accept: application/json');
        $userAgent = escapeshellarg('User-Agent: BTC-Lottery-Ranker/' . APP_VERSION);
        $target = escapeshellarg($url);
        $command = sprintf(
            'curl -i -sS --max-time %d -H %s -H %s %s 2>&1',
            apiTimeoutSeconds(),
            $accept,
            $userAgent,
            $target
        );

        $output = [];
        $exitCode = 0;
        @exec($command, $output, $exitCode);
        $response = implode("\n", $output);

        if ($exitCode === 0 && $response !== '') {
            if (preg_match('/HTTP\/[0-9.]+\s+(\d{3})/', $response, $matches) === 1) {
                $statusCode = (int) $matches[1];
                if ($statusCode >= 400) {
                    throw new RuntimeException(sprintf('区块数据服务返回了 HTTP %d：%s', $statusCode, $url));
                }
            }

            $parts = preg_split("/\r?\n\r?\n/", $response, 2);
            if (is_array($parts) && count($parts) === 2) {
                $trimmedBody = trim($parts[1]);
                writeCacheValue('http', $url, $trimmedBody);
                return $trimmedBody;
            }

            $trimmedBody = trim($response);
            writeCacheValue('http', $url, $trimmedBody);
            return $trimmedBody;
        }
    }

    throw new RuntimeException('无法连接区块数据服务：' . ($lastErrorMessage ?? '未知错误'));
}

function fetchJson(string $url): mixed
{
    return json_decode(fetchText($url), true, 512, JSON_THROW_ON_ERROR);
}

function hydrateBlocksIntoCache(array $blocks, array &$cache): void
{
    foreach ($blocks as $block) {
        if (!is_array($block) || !isset($block['height'])) {
            continue;
        }

        $cache['block_by_height'][(int) $block['height']] = $block;
    }
}

function selectApiProvider(): array
{
    $errors = [];

    foreach (apiBaseUrls() as $baseUrl) {
        try {
            $tipBatch = fetchJson($baseUrl . '/blocks');
            if (!is_array($tipBatch) || !isset($tipBatch[0]) || !is_array($tipBatch[0])) {
                throw new RuntimeException('最新区块列表格式无效。');
            }

            $tipBlock = $tipBatch[0];
            if (!isset($tipBlock['height'])) {
                throw new RuntimeException('最新区块缺少高度字段。');
            }

            return [
                'base_url' => $baseUrl,
                'tip_height' => (int) $tipBlock['height'],
                'tip_batch' => $tipBatch,
            ];
        } catch (Throwable $exception) {
            $errors[] = sprintf('%s/blocks -> %s', $baseUrl, $exception->getMessage());
        }
    }

    throw new RuntimeException(
        '无法连接区块数据服务：' . implode('；', $errors)
    );
}

function batchStartHeightFor(int $height, int $tipHeight): int
{
    return min($tipHeight, (intdiv($height, 10) * 10) + 9);
}

function getBlockBatch(int $height, int $tipHeight, string $apiBaseUrl, array &$cache): array
{
    $startHeight = batchStartHeightFor($height, $tipHeight);

    if (!isset($cache['batch_by_start'][$startHeight])) {
        $blocks = fetchJson($apiBaseUrl . '/blocks/' . $startHeight);
        if (!is_array($blocks) || $blocks === []) {
            throw new RuntimeException('区块批次读取失败。');
        }

        $cache['batch_by_start'][$startHeight] = $blocks;
        hydrateBlocksIntoCache($blocks, $cache);
    }

    return $cache['batch_by_start'][$startHeight];
}

function getBlockByHeight(int $height, int $tipHeight, string $apiBaseUrl, array &$cache): array
{
    if (!isset($cache['block_by_height'][$height])) {
        getBlockBatch($height, $tipHeight, $apiBaseUrl, $cache);
    }

    if (!isset($cache['block_by_height'][$height]) || !is_array($cache['block_by_height'][$height])) {
        throw new RuntimeException(sprintf('未找到高度 %d 的区块数据。', $height));
    }

    return $cache['block_by_height'][$height];
}

function findAnchorHeightByMediantime(int $targetTimestamp, int $tipHeight, string $apiBaseUrl, array &$cache): int
{
    $low = 0;
    $high = $tipHeight;
    $anchorHeight = 0;

    while ($low <= $high) {
        if (($high - $low) <= 12) {
            for ($height = $low; $height <= $high; $height++) {
                $block = getBlockByHeight($height, $tipHeight, $apiBaseUrl, $cache);
                if ((int) ($block['mediantime'] ?? 0) <= $targetTimestamp) {
                    $anchorHeight = $height;
                }
            }
            break;
        }

        $mid = intdiv($low + $high, 2);
        $batch = getBlockBatch($mid, $tipHeight, $apiBaseUrl, $cache);
        $filtered = [];

        foreach ($batch as $block) {
            if (!is_array($block) || !isset($block['height'])) {
                continue;
            }

            $height = (int) $block['height'];
            if ($height < $low || $height > $high) {
                continue;
            }

            $filtered[] = $block;
        }

        if ($filtered === []) {
            break;
        }

        usort($filtered, static fn(array $a, array $b): int => ((int) $a['height']) <=> ((int) $b['height']));

        $oldest = $filtered[0];
        $newest = $filtered[count($filtered) - 1];
        $oldestMedianTime = (int) ($oldest['mediantime'] ?? 0);
        $newestMedianTime = (int) ($newest['mediantime'] ?? 0);

        if ($targetTimestamp < $oldestMedianTime) {
            $high = (int) $oldest['height'] - 1;
            continue;
        }

        if ($targetTimestamp >= $newestMedianTime) {
            $anchorHeight = (int) $newest['height'];
            $low = $anchorHeight + 1;
            continue;
        }

        foreach ($filtered as $block) {
            if ((int) ($block['mediantime'] ?? 0) <= $targetTimestamp) {
                $anchorHeight = (int) $block['height'];
                continue;
            }

            break;
        }

        break;
    }

    return $anchorHeight;
}

function resolveSeedFromTimestamp(int $targetTimestamp): array
{
    $cache = [
        'batch_by_start' => [],
        'block_by_height' => [],
    ];

    $provider = selectApiProvider();
    $apiBaseUrl = (string) $provider['base_url'];
    $tipHeight = (int) $provider['tip_height'];
    $tipBatch = is_array($provider['tip_batch'] ?? null) ? $provider['tip_batch'] : [];
    $cache['batch_by_start'][$tipHeight] = $tipBatch;
    hydrateBlocksIntoCache($tipBatch, $cache);
    $tipBlock = getBlockByHeight($tipHeight, $tipHeight, $apiBaseUrl, $cache);

    $tipTimestamp = (int) ($tipBlock['timestamp'] ?? 0);

    if ($targetTimestamp < bitcoinGenesisTimestamp()) {
        throw new InvalidInputException('开奖时间早于比特币创世区块时间，无法计算结果。');
    }

    if ($targetTimestamp > $tipTimestamp) {
        throw new DrawPendingException(sprintf(
            '开奖时间对应的链上种子尚未最终确定。当前最新确认区块时间为 %s（UTC %s）。请在该时间之后再次计算。',
            formatTimestamp($tipTimestamp, DEFAULT_TIMEZONE),
            formatTimestamp($tipTimestamp, 'UTC')
        ));
    }

    $anchorHeight = findAnchorHeightByMediantime($targetTimestamp, $tipHeight, $apiBaseUrl, $cache);

    $windowStart = max(0, $anchorHeight - 10);
    $windowEnd = min($tipHeight, $anchorHeight + 1);
    $resolvedBlock = null;

    // Block timestamps are not strictly monotonic.
    // We use monotonic mediantime to find an anchor, then scan a tight window
    // to locate the last block whose actual timestamp does not exceed the draw time.
    for ($height = $windowStart; $height <= $windowEnd; $height++) {
        $candidate = getBlockByHeight($height, $tipHeight, $apiBaseUrl, $cache);
        $candidateTimestamp = (int) ($candidate['timestamp'] ?? 0);
        if ($candidateTimestamp <= $targetTimestamp) {
            $resolvedBlock = $candidate;
        }
    }

    if (!is_array($resolvedBlock)) {
        throw new RuntimeException('无法在候选区块窗口中定位到开奖种子。');
    }

    $txids = fetchJson($apiBaseUrl . '/block/' . rawurlencode((string) $resolvedBlock['id']) . '/txids');
    if (!is_array($txids) || $txids === []) {
        throw new RuntimeException('无法读取区块交易列表。');
    }

    $seedTxid = (string) end($txids);
    $txCount = count($txids);
    $seedTransaction = fetchJson($apiBaseUrl . '/tx/' . rawurlencode($seedTxid));
    if (!is_array($seedTransaction)) {
        throw new RuntimeException('无法读取种子交易详情。');
    }

    $seedMaterialFields = [
        'txid' => $seedTxid,
        'version' => (int) ($seedTransaction['version'] ?? 0),
        'locktime' => (int) ($seedTransaction['locktime'] ?? 0),
        'size' => (int) ($seedTransaction['size'] ?? 0),
        'weight' => (int) ($seedTransaction['weight'] ?? 0),
        'fee' => (int) ($seedTransaction['fee'] ?? 0),
        'block_hash' => (string) ($resolvedBlock['id'] ?? ''),
        'block_height' => (int) ($resolvedBlock['height'] ?? 0),
        'block_timestamp' => (int) ($resolvedBlock['timestamp'] ?? 0),
        'draw_timestamp_utc' => $targetTimestamp,
    ];
    $seedMaterial = json_encode(
        $seedMaterialFields,
        JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR
    );
    $seedMaterialHash = hash('sha256', $seedMaterial);

    return [
        'api_base_url' => $apiBaseUrl,
        'tip_height' => $tipHeight,
        'tip_hash' => (string) ($tipBlock['id'] ?? ''),
        'tip_timestamp' => $tipTimestamp,
        'anchor_height' => $anchorHeight,
        'search_window_start' => $windowStart,
        'search_window_end' => $windowEnd,
        'block_height' => (int) ($resolvedBlock['height'] ?? 0),
        'block_hash' => (string) ($resolvedBlock['id'] ?? ''),
        'block_timestamp' => (int) ($resolvedBlock['timestamp'] ?? 0),
        'block_mediantime' => (int) ($resolvedBlock['mediantime'] ?? 0),
        'block_tx_count' => $txCount,
        'seed_txid' => $seedTxid,
        'seed_tx_position' => $txCount - 1,
        'seed_tx_version' => $seedMaterialFields['version'],
        'seed_tx_locktime' => $seedMaterialFields['locktime'],
        'seed_tx_size' => $seedMaterialFields['size'],
        'seed_tx_weight' => $seedMaterialFields['weight'],
        'seed_tx_fee' => $seedMaterialFields['fee'],
        'seed_material' => $seedMaterial,
        'seed_material_hash' => $seedMaterialHash,
        'seed_rule' => '先选取 block.timestamp <= 开奖时间 的最后一个区块，并取该区块交易列表中的最后一个 txid；再把该交易详情字段与 draw_timestamp_utc 一起编码后做 sha256，作为基础种子。',
    ];
}

function buildRankingRows(int $participants, string $finalSeed): array
{
    $scores = [];

    for ($i = 1; $i <= $participants; $i++) {
        $scores[$i] = hash('sha256', $finalSeed . ':' . $i);
    }

    asort($scores, SORT_STRING);

    $rows = [];
    $rank = 1;
    foreach ($scores as $participant => $score) {
        $rows[] = [
            'rank' => $rank,
            'participant' => (int) $participant,
            'score' => $score,
        ];
        $rank++;
    }

    return $rows;
}

function deriveEffectiveSeed(string $seedMaterialHash, string $extraSeed): array
{
    if ($extraSeed === '') {
        return [
            'extra_seed' => '',
            'extra_seed_used' => false,
            'extra_seed_hash' => null,
            'effective_seed' => $seedMaterialHash,
            'effective_seed_rule' => '未提供额外种子时，final_seed = seed_material_hash。',
        ];
    }

    $extraSeedHash = hash('sha256', $extraSeed);
    $effectiveSeed = hash('sha256', $seedMaterialHash . ':' . $extraSeedHash);

    return [
        'extra_seed' => $extraSeed,
        'extra_seed_used' => true,
        'extra_seed_hash' => $extraSeedHash,
        'effective_seed' => $effectiveSeed,
        'effective_seed_rule' => '提供额外种子时，先计算 extra_seed_hash = sha256(extra_seed)，再计算 final_seed = sha256(seed_material_hash . ":" . extra_seed_hash)。',
    ];
}

function parseDrawTimeInput(string $drawTimeRaw, string $timezone): DateTimeImmutable
{
    $timezoneObject = new DateTimeZone($timezone);

    foreach (['Y-m-d\TH:i:s', 'Y-m-d\TH:i'] as $format) {
        $drawTime = DateTimeImmutable::createFromFormat($format, $drawTimeRaw, $timezoneObject);
        $errors = DateTimeImmutable::getLastErrors();
        $hasErrors = is_array($errors) && (($errors['warning_count'] ?? 0) > 0 || ($errors['error_count'] ?? 0) > 0);
        if ($drawTime instanceof DateTimeImmutable && !$hasErrors) {
            return $drawTime;
        }
    }

    throw new InvalidInputException('开奖时间格式无效，请使用精确到秒的时间。');
}

function parseInput(): array
{
    $submitted = isset($_GET['participants']) || isset($_GET['draw_time']) || isset($_GET['timezone']) || isset($_GET['extra_seed']);

    $defaultDrawTime = (new DateTimeImmutable('now', new DateTimeZone(DEFAULT_TIMEZONE)))
        ->modify('-2 hours')
        ->format('Y-m-d\TH:i:s');

    $input = [
        'submitted' => $submitted,
        'participants_raw' => is_scalar($_GET['participants'] ?? null) ? trim((string) $_GET['participants']) : '',
        'draw_time_raw' => is_scalar($_GET['draw_time'] ?? null) ? trim((string) $_GET['draw_time']) : $defaultDrawTime,
        'timezone' => is_scalar($_GET['timezone'] ?? null) ? trim((string) $_GET['timezone']) : DEFAULT_TIMEZONE,
        'extra_seed' => is_scalar($_GET['extra_seed'] ?? null) ? (string) $_GET['extra_seed'] : '',
        'format' => is_scalar($_GET['format'] ?? null) ? trim((string) $_GET['format']) : 'html',
    ];

    if (!$submitted) {
        return $input;
    }

    if ($input['participants_raw'] === '' || $input['draw_time_raw'] === '') {
        throw new InvalidInputException('请完整填写参与人数和开奖时间。');
    }

    if (!ctype_digit($input['participants_raw'])) {
        throw new InvalidInputException('参与人数必须是正整数。');
    }

    $participants = (int) $input['participants_raw'];
    if ($participants < 1 || $participants > MAX_PARTICIPANTS) {
        throw new InvalidInputException(sprintf('参与人数需在 1 到 %d 之间。', MAX_PARTICIPANTS));
    }

    if (!in_array($input['timezone'], timezone_identifiers_list(), true)) {
        throw new InvalidInputException('时区无效，请选择有效时区。');
    }

    $drawTime = parseDrawTimeInput($input['draw_time_raw'], $input['timezone']);

    $input['participants'] = $participants;
    $input['draw_local'] = $drawTime;
    $input['draw_utc'] = $drawTime->setTimezone(new DateTimeZone('UTC'));
    $input['draw_timestamp_utc'] = $input['draw_utc']->getTimestamp();

    return $input;
}

function calculateResult(array $input): array
{
    $seed = resolveSeedFromTimestamp((int) $input['draw_timestamp_utc']);
    $effectiveSeedData = deriveEffectiveSeed((string) $seed['seed_material_hash'], (string) $input['extra_seed']);
    $rankingRows = buildRankingRows((int) $input['participants'], (string) $effectiveSeedData['effective_seed']);
    $ranking = array_map(
        static fn(array $row): int => (int) $row['participant'],
        $rankingRows
    );

    $fingerprintPayload = [
        'algorithm_version' => ALGORITHM_VERSION,
        'participants' => (int) $input['participants'],
        'draw_timestamp_utc' => (int) $input['draw_timestamp_utc'],
        'block_height' => (int) $seed['block_height'],
        'block_hash' => (string) $seed['block_hash'],
        'seed_txid' => (string) $seed['seed_txid'],
        'extra_seed_hash' => $effectiveSeedData['extra_seed_hash'],
        'effective_seed' => (string) $effectiveSeedData['effective_seed'],
        'ranking' => $ranking,
    ];

    $resultFingerprint = hash(
        'sha256',
        json_encode($fingerprintPayload, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR)
    );

    $rankingChecksum = hash('sha256', implode(',', $ranking));
    $fullOrder = implode(', ', $ranking);

    $phpSnippet = implode("\n", [
        '$participants = ' . (int) $input['participants'] . ';',
        '$seedMaterialHash = \'' . (string) $seed['seed_material_hash'] . '\';',
        '$extraSeed = ' . var_export((string) $input['extra_seed'], true) . ';',
        '',
        'if ($extraSeed === \'\') {',
        '    $finalSeed = $seedMaterialHash;',
        '} else {',
        '    $extraSeedHash = hash(\'sha256\', $extraSeed);',
        '    $finalSeed = hash(\'sha256\', $seedMaterialHash . \':\' . $extraSeedHash);',
        '}',
        '',
        '$scores = [];',
        'for ($i = 1; $i <= $participants; $i++) {',
        '    $scores[$i] = hash(\'sha256\', $finalSeed . \':\' . $i);',
        '}',
        'asort($scores, SORT_STRING);',
        '$order = array_keys($scores);',
    ]);

    $jsonQuery = buildQuery([
        'participants' => (string) $input['participants'],
        'draw_time' => (string) $input['draw_time_raw'],
        'timezone' => (string) $input['timezone'],
        'extra_seed' => (string) $input['extra_seed'],
        'format' => 'json',
    ]);

    return [
        'algorithm_version' => ALGORITHM_VERSION,
        'source' => [
            'api_base_url' => (string) $seed['api_base_url'],
            'api_base_url_candidates' => apiBaseUrls(),
            'network' => 'Bitcoin Mainnet',
        ],
        'input' => [
            'participants' => (int) $input['participants'],
            'draw_time_local' => $input['draw_local']->format('Y-m-d H:i:s'),
            'draw_timezone' => (string) $input['timezone'],
            'draw_time_utc' => $input['draw_utc']->format('Y-m-d H:i:s'),
            'draw_timestamp_utc' => (int) $input['draw_timestamp_utc'],
            'extra_seed' => (string) $input['extra_seed'],
        ],
        'seed' => array_merge($seed, $effectiveSeedData),
        'ranking' => $ranking,
        'ranking_rows' => $rankingRows,
        'full_order' => $fullOrder,
        'preview_rows' => array_slice($rankingRows, 0, TABLE_PREVIEW_LIMIT),
        'hidden_row_count' => max(count($rankingRows) - TABLE_PREVIEW_LIMIT, 0),
        'ranking_checksum' => $rankingChecksum,
        'result_fingerprint' => $resultFingerprint,
        'php_snippet' => $phpSnippet,
        'json_path' => './?' . $jsonQuery,
        'notes' => [
            '为保证可复现，程序不会调用浏览器随机数，也不会使用服务器 rand()/mt_rand()。',
            '比特币单笔交易没有链上“确认到秒”的共识时间字段，因此这里先定位满足 block.timestamp <= 开奖时间 的最后一个区块中的最后一个 txid，再把该交易详情字段与开奖 UTC 秒级时间一起哈希。',
            '可选额外种子会公开参与计算；如果不公开该字符串，旁观者将无法独立复现结果。',
            '排序公式固定为 score(i) = sha256(final_seed . ":" . i)，再按 score 的字典序升序排列；若极小概率出现同分，则编号较小者在前。',
        ],
    ];
}

$timezoneOptions = [
    'Asia/Shanghai',
    'UTC',
    'Asia/Hong_Kong',
    'Asia/Tokyo',
    'Europe/London',
    'America/New_York',
    'America/Los_Angeles',
];

applyRuntimeSettings();

$input = [];
$result = null;
$errorMessage = null;
$errorType = null;

try {
    $input = parseInput();
    if ($input['submitted']) {
        $result = calculateResult($input);
    }
} catch (Throwable $exception) {
    $errorMessage = $exception->getMessage();
    $errorType = $exception instanceof DrawPendingException ? 'pending' : 'error';
}

$wantsJson = (($input['format'] ?? ($_GET['format'] ?? 'html')) === 'json');

if ($wantsJson) {
    header('Content-Type: application/json; charset=utf-8');

    if ($result !== null) {
        echo json_encode([
            'ok' => true,
            'app_title' => APP_TITLE,
            'app_version' => APP_VERSION,
            'result' => $result,
        ], JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
    } else {
        http_response_code($errorType === 'pending' ? 409 : 422);
        echo json_encode([
            'ok' => false,
            'app_title' => APP_TITLE,
            'app_version' => APP_VERSION,
            'error_type' => $errorType ?? 'error',
            'message' => $errorMessage ?? '请求无效。',
        ], JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
    }
    exit;
}
?>
<!DOCTYPE html>
<html lang="zh-CN">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title><?= h(APP_TITLE) ?></title>
    <style>
        :root {
            --bg: #f6f1e8;
            --bg-soft: #fffaf2;
            --paper: rgba(255, 252, 246, 0.78);
            --paper-strong: rgba(255, 255, 255, 0.9);
            --ink: #16343b;
            --muted: #5f7479;
            --line: rgba(22, 52, 59, 0.12);
            --accent: #f06d4f;
            --accent-2: #17838b;
            --accent-3: #f0bb62;
            --shadow: 0 24px 60px rgba(27, 54, 63, 0.12);
            --radius: 28px;
            --radius-sm: 18px;
            --display: "Iowan Old Style", "Palatino Linotype", "Book Antiqua", Georgia, serif;
            --sans: "Avenir Next", "Trebuchet MS", "Segoe UI", sans-serif;
            --mono: "JetBrains Mono", "SFMono-Regular", Menlo, Consolas, monospace;
        }

        * {
            box-sizing: border-box;
        }

        body {
            margin: 0;
            color: var(--ink);
            font-family: var(--sans);
            background:
                radial-gradient(circle at top left, rgba(240, 109, 79, 0.18), transparent 32%),
                radial-gradient(circle at top right, rgba(23, 131, 139, 0.18), transparent 28%),
                linear-gradient(180deg, #fbf6ed 0%, #f3ede3 100%);
            min-height: 100vh;
        }

        body::before,
        body::after {
            content: "";
            position: fixed;
            inset: auto;
            width: 22rem;
            height: 22rem;
            border-radius: 50%;
            filter: blur(18px);
            opacity: 0.35;
            pointer-events: none;
        }

        body::before {
            top: -6rem;
            right: -5rem;
            background: rgba(240, 187, 98, 0.45);
        }

        body::after {
            bottom: -6rem;
            left: -6rem;
            background: rgba(23, 131, 139, 0.22);
        }

        .container {
            width: min(1180px, calc(100% - 32px));
            margin: 28px auto 56px;
            position: relative;
            z-index: 1;
        }

        .hero {
            display: grid;
            grid-template-columns: 1.25fr 0.95fr;
            gap: 22px;
            margin-bottom: 22px;
        }

        .card {
            background: var(--paper);
            border: 1px solid rgba(255, 255, 255, 0.62);
            border-radius: var(--radius);
            box-shadow: var(--shadow);
            backdrop-filter: blur(18px);
            -webkit-backdrop-filter: blur(18px);
        }

        .hero-card {
            padding: 30px;
            position: relative;
            overflow: hidden;
        }

        .hero-card::before {
            content: "";
            position: absolute;
            inset: auto auto -60px -30px;
            width: 190px;
            height: 190px;
            background: radial-gradient(circle, rgba(240, 109, 79, 0.26), transparent 68%);
            pointer-events: none;
        }

        .eyebrow {
            display: inline-flex;
            align-items: center;
            gap: 8px;
            padding: 8px 12px;
            border-radius: 999px;
            background: rgba(22, 52, 59, 0.06);
            color: var(--accent-2);
            font-size: 13px;
            letter-spacing: 0.04em;
        }

        h1,
        h2,
        h3 {
            margin: 0;
        }

        h1 {
            margin-top: 18px;
            font-family: var(--display);
            font-size: clamp(34px, 5vw, 56px);
            line-height: 1.02;
            letter-spacing: -0.03em;
        }

        .hero-copy {
            margin-top: 16px;
            max-width: 44rem;
            color: var(--muted);
            font-size: 16px;
            line-height: 1.7;
        }

        .badge-row {
            display: flex;
            flex-wrap: wrap;
            gap: 10px;
            margin-top: 22px;
        }

        .badge {
            display: inline-flex;
            align-items: center;
            gap: 8px;
            padding: 10px 14px;
            border-radius: 999px;
            background: rgba(255, 255, 255, 0.72);
            border: 1px solid var(--line);
            color: var(--ink);
            font-size: 13px;
        }

        .side-card {
            padding: 26px;
            display: grid;
            gap: 18px;
            align-content: start;
        }

        .side-card p,
        .section-copy,
        .meta-list,
        .note-list,
        .empty-copy {
            color: var(--muted);
            line-height: 1.7;
        }

        .meta-list,
        .note-list {
            margin: 0;
            padding-left: 18px;
        }

        .form-card,
        .section-card {
            padding: 28px;
            margin-bottom: 22px;
        }

        .section-title {
            display: flex;
            justify-content: space-between;
            align-items: center;
            gap: 16px;
            margin-bottom: 18px;
        }

        .section-title p {
            margin: 0;
            color: var(--muted);
        }

        form {
            display: grid;
            gap: 18px;
        }

        .form-grid {
            display: grid;
            grid-template-columns: repeat(3, minmax(0, 1fr));
            gap: 16px;
        }

        .field {
            display: grid;
            gap: 8px;
        }

        label {
            font-size: 14px;
            color: var(--ink);
            font-weight: 600;
        }

        input,
        select,
        textarea {
            width: 100%;
            border: 1px solid rgba(22, 52, 59, 0.14);
            border-radius: 16px;
            background: rgba(255, 255, 255, 0.88);
            padding: 14px 16px;
            font: inherit;
            color: var(--ink);
            outline: none;
            transition: border-color 0.2s ease, box-shadow 0.2s ease, transform 0.2s ease;
        }

        input:focus,
        select:focus,
        textarea:focus {
            border-color: rgba(23, 131, 139, 0.5);
            box-shadow: 0 0 0 4px rgba(23, 131, 139, 0.12);
        }

        textarea {
            min-height: 120px;
            resize: vertical;
        }

        .hint {
            font-size: 13px;
            color: var(--muted);
        }

        .button-row {
            display: flex;
            flex-wrap: wrap;
            gap: 12px;
            align-items: center;
        }

        .button,
        .ghost-button {
            appearance: none;
            border: 0;
            border-radius: 999px;
            padding: 14px 20px;
            font: inherit;
            cursor: pointer;
            transition: transform 0.2s ease, box-shadow 0.2s ease, background 0.2s ease;
            text-decoration: none;
            display: inline-flex;
            align-items: center;
            justify-content: center;
            gap: 8px;
        }

        .button {
            background: linear-gradient(135deg, var(--accent), #ff8b63);
            color: #fff9f3;
            box-shadow: 0 18px 30px rgba(240, 109, 79, 0.28);
        }

        .ghost-button {
            background: rgba(22, 52, 59, 0.06);
            color: var(--ink);
            border: 1px solid var(--line);
        }

        .button:hover,
        .ghost-button:hover {
            transform: translateY(-1px);
        }

        .status {
            padding: 18px 20px;
            border-radius: 18px;
            margin-bottom: 22px;
            border: 1px solid;
            line-height: 1.7;
        }

        .status.error {
            background: rgba(240, 109, 79, 0.1);
            border-color: rgba(240, 109, 79, 0.25);
        }

        .status.pending {
            background: rgba(240, 187, 98, 0.16);
            border-color: rgba(240, 187, 98, 0.34);
        }

        body.loading-open {
            overflow: hidden;
        }

        .loading-overlay {
            position: fixed;
            inset: 0;
            display: flex;
            align-items: center;
            justify-content: center;
            padding: 20px;
            background: rgba(18, 41, 46, 0.42);
            backdrop-filter: blur(8px);
            -webkit-backdrop-filter: blur(8px);
            z-index: 30;
            opacity: 0;
            visibility: hidden;
            pointer-events: none;
            transition: opacity 0.18s ease, visibility 0.18s ease;
        }

        .loading-overlay.is-visible {
            opacity: 1;
            visibility: visible;
            pointer-events: auto;
        }

        .loading-dialog {
            width: min(100%, 420px);
            padding: 28px 26px;
            border-radius: 28px;
            background: rgba(255, 252, 246, 0.92);
            border: 1px solid rgba(255, 255, 255, 0.72);
            box-shadow: 0 26px 60px rgba(18, 41, 46, 0.18);
            text-align: center;
        }

        .loading-spinner {
            width: 56px;
            height: 56px;
            margin: 0 auto 18px;
            border-radius: 50%;
            border: 4px solid rgba(23, 131, 139, 0.18);
            border-top-color: var(--accent);
            border-right-color: var(--accent-2);
            animation: spin 0.9s linear infinite;
        }

        .loading-title {
            margin: 0 0 10px;
            font-family: var(--display);
            font-size: 30px;
            line-height: 1.1;
        }

        .loading-copy {
            margin: 0;
            color: var(--muted);
            line-height: 1.7;
        }

        @keyframes spin {
            to {
                transform: rotate(360deg);
            }
        }

        .stats-grid {
            display: grid;
            grid-template-columns: repeat(auto-fit, minmax(220px, 1fr));
            gap: 14px;
            margin-bottom: 18px;
        }

        .stat {
            padding: 18px;
            border-radius: 20px;
            background: var(--paper-strong);
            border: 1px solid var(--line);
            min-height: 124px;
            min-width: 0;
            display: grid;
            align-content: start;
            gap: 10px;
        }

        .stat-label {
            font-size: 13px;
            color: var(--muted);
            text-transform: uppercase;
            letter-spacing: 0.08em;
        }

        .stat-value {
            font-size: 18px;
            line-height: 1.4;
            min-width: 0;
            overflow-wrap: anywhere;
            word-break: break-word;
        }

        .mono {
            font-family: var(--mono);
            font-size: 14px;
            overflow-wrap: anywhere;
            word-break: break-word;
        }

        .hint {
            overflow-wrap: anywhere;
            word-break: break-word;
        }

        .result-grid {
            display: grid;
            grid-template-columns: 1.12fr 0.88fr;
            gap: 22px;
            margin-bottom: 22px;
        }

        .subgrid {
            display: grid;
            gap: 14px;
        }

        .rule-box,
        .code-box,
        .copy-box {
            border-radius: 20px;
            border: 1px solid var(--line);
            background: var(--paper-strong);
            padding: 18px;
        }

        .rule-box ol {
            margin: 0;
            padding-left: 20px;
            color: var(--muted);
            line-height: 1.8;
        }

        pre {
            margin: 0;
            white-space: pre-wrap;
            word-break: break-word;
            font-family: var(--mono);
            font-size: 13px;
            line-height: 1.7;
            color: #1b3c44;
        }

        code {
            font-family: var(--mono);
        }

        .table-wrap {
            overflow: auto;
            border-radius: 20px;
            border: 1px solid var(--line);
            background: var(--paper-strong);
        }

        table {
            width: 100%;
            border-collapse: collapse;
            min-width: 620px;
        }

        th,
        td {
            padding: 14px 16px;
            text-align: left;
            border-bottom: 1px solid rgba(22, 52, 59, 0.08);
            vertical-align: top;
        }

        th {
            font-size: 13px;
            color: var(--muted);
            text-transform: uppercase;
            letter-spacing: 0.08em;
            background: rgba(22, 52, 59, 0.04);
        }

        tr:last-child td {
            border-bottom: 0;
        }

        .footer {
            color: var(--muted);
            font-size: 13px;
            text-align: center;
            padding: 12px 0 8px;
        }

        .footer a {
            color: inherit;
            text-underline-offset: 3px;
        }

        .footer a:hover {
            color: var(--accent-2);
        }

        .empty-state {
            display: grid;
            grid-template-columns: 1.05fr 0.95fr;
            gap: 22px;
        }

        @media (max-width: 980px) {
            .hero,
            .result-grid,
            .empty-state {
                grid-template-columns: 1fr;
            }

            .stats-grid {
                grid-template-columns: repeat(2, minmax(0, 1fr));
            }

            .form-grid {
                grid-template-columns: 1fr;
            }
        }

        @media (max-width: 640px) {
            .container {
                width: min(100% - 18px, 100%);
                margin: 12px auto 36px;
            }

            .hero-card,
            .side-card,
            .form-card,
            .section-card {
                padding: 22px;
            }

            .stats-grid {
                grid-template-columns: 1fr;
            }

            h1 {
                font-size: 34px;
            }
        }
    </style>
</head>
<body>
    <main class="container">
        <section class="hero">
            <article class="card hero-card">
                <span class="eyebrow">BTC Mainnet · 可复现 · PHP 单文件</span>
                <h1>用链上哈希当种子，生成可公开复算的抽奖排序</h1>
                <p class="hero-copy">
                    输入参与人数和开奖时间后，程序会在比特币主网上定位该时间点之前可确定的最新种子交易，
                    再把交易详情和开奖 UTC 秒级时间组合成基础种子，并与可选的额外种子字符串生成最终有效种子，按固定公式为参与编号 <code>1..N</code> 生成排序。页面会展示完整规则、区块来源、种子值、校验摘要和可机读 JSON，
                    便于任何人独立复现。
                </p>
                <div class="badge-row">
                    <span class="badge">不使用浏览器随机数</span>
                    <span class="badge">排序规则固定并公开</span>
                    <span class="badge">支持 JSON 校验输出</span>
                </div>
            </article>

            <aside class="card side-card">
                <h2>随机机制说明</h2>
                <p>
                    为了确保不同人复算时得到完全一致的结果，这里把“开奖时间前最新一笔比特币交易”做了严格定义：
                    先找出满足 <code>block.timestamp &lt;= 开奖时间</code> 的最后一个区块，再取该区块交易列表中的最后一个 <code>txid</code>；随后将该交易的 <code>txid/version/locktime/size/weight/fee</code>、所在区块信息和开奖 <code>UTC</code> 秒级时间一起编码并做 <code>sha256</code>，得到基础种子；如果填写了额外种子，再继续组合成最终有效种子。
                </p>
                <ul class="meta-list">
                    <li>链上数据源：<code><?= h(implode(' , ', apiBaseUrls())) ?></code></li>
                    <li>基础种子规则：<code>seed_material_hash = sha256(json_encode(seed_tx_fields + block_fields + draw_timestamp_utc))</code></li>
                    <li>额外种子规则：<code>final_seed = seed_material_hash</code> 或 <code>sha256(seed_material_hash . ":" . sha256(extra_seed))</code></li>
                    <li>排序公式：<code>score(i) = sha256(final_seed . ":" . i)</code></li>
                    <li>排序方式：按 <code>score</code> 升序；若同分，编号小者在前</li>
                    <li>规则版本：<code><?= h(ALGORITHM_VERSION) ?></code></li>
                </ul>
            </aside>
        </section>

        <section class="card form-card">
            <div class="section-title">
                <div>
                    <h2>开奖参数</h2>
                    <p>参数通过 URL 传递，相同输入会得到相同结果，适合直接分享和存档。</p>
                </div>
            </div>

            <form method="get" action="./">
                <div class="form-grid">
                    <div class="field">
                        <label for="participants">参与人数</label>
                        <input
                            id="participants"
                            name="participants"
                            type="number"
                            min="1"
                            max="<?= h((string) MAX_PARTICIPANTS) ?>"
                            required
                            value="<?= h($input['participants_raw'] ?? '') ?>"
                            placeholder="例如 88"
                        >
                        <div class="hint">自动生成参与编号 <code>1</code> 到 <code>N</code>。</div>
                    </div>

                    <div class="field">
                        <label for="draw_time">开奖时间</label>
                        <input
                            id="draw_time"
                            name="draw_time"
                            type="datetime-local"
                            step="1"
                            required
                            value="<?= h($input['draw_time_raw'] ?? '') ?>"
                        >
                        <div class="hint">支持精确到秒；建议填写已经过去的时间，未来时间在链上尚未最终确定时无法出结果。</div>
                    </div>

                    <div class="field">
                        <label for="timezone">时区</label>
                        <select id="timezone" name="timezone">
                            <?php foreach ($timezoneOptions as $timezone): ?>
                                <option value="<?= h($timezone) ?>" <?= (($input['timezone'] ?? DEFAULT_TIMEZONE) === $timezone) ? 'selected' : '' ?>>
                                    <?= h(timezoneLabel($timezone)) ?>
                                </option>
                            <?php endforeach; ?>
                        </select>
                        <div class="hint">开奖时间会先换算为 UTC Unix 时间戳（秒），再用于链上定位。</div>
                    </div>
                </div>

                <div class="field">
                    <label for="extra_seed">额外种子字符串</label>
                    <input
                        id="extra_seed"
                        name="extra_seed"
                        type="text"
                        value="<?= h($input['extra_seed'] ?? '') ?>"
                        placeholder="可选，例如 活动名-2026-第一轮"
                    >
                    <div class="hint">可选。留空时只使用链上种子；填写后会公开参与最终种子计算。该字符串区分大小写和空格，因此如果不公开它，别人将无法复现结果。</div>
                </div>

                <div class="button-row">
                    <button class="button" type="submit" data-loading-submit>生成随机排序</button>
                    <a class="ghost-button" href="./">清空参数</a>
                </div>
            </form>
        </section>

        <?php if ($errorMessage !== null): ?>
            <section class="status <?= h($errorType === 'pending' ? 'pending' : 'error') ?>">
                <strong><?= $errorType === 'pending' ? '尚未到可开奖状态。' : '暂时无法生成结果。' ?></strong><br>
                <?= h($errorMessage) ?>
            </section>
        <?php endif; ?>

        <?php if ($result !== null): ?>
            <section class="card section-card">
                <div class="section-title">
                    <div>
                        <h2>开奖结果概览</h2>
                        <p>下面的所有值都可以作为公开验证材料保存。</p>
                    </div>
                    <a class="ghost-button" href="<?= h($result['json_path']) ?>" data-loading-trigger>查看 JSON 输出</a>
                </div>

                <div class="stats-grid">
                    <article class="stat">
                        <div class="stat-label">开奖 UTC 时间戳</div>
                        <div class="stat-value mono"><?= h((string) $result['input']['draw_timestamp_utc']) ?></div>
                        <div class="hint"><?= h($result['input']['draw_time_local']) ?> (<?= h($result['input']['draw_timezone']) ?>)</div>
                    </article>

                    <article class="stat">
                        <div class="stat-label">链上种子交易哈希</div>
                        <div class="stat-value mono"><?= h($result['seed']['seed_txid']) ?></div>
                        <div class="hint">区块内位置：第 <?= h((string) ($result['seed']['seed_tx_position'] + 1)) ?> / <?= h((string) $result['seed']['block_tx_count']) ?> 笔</div>
                    </article>

                    <article class="stat">
                        <div class="stat-label">额外种子</div>
                        <div class="stat-value"><?= $result['seed']['extra_seed_used'] ? h($result['seed']['extra_seed']) : '未使用' ?></div>
                        <div class="hint mono"><?= $result['seed']['extra_seed_used'] ? h((string) $result['seed']['extra_seed_hash']) : '留空时 final_seed 直接等于链上 txid' ?></div>
                    </article>

                    <article class="stat">
                        <div class="stat-label">最终有效种子</div>
                        <div class="stat-value mono"><?= h($result['seed']['effective_seed']) ?></div>
                        <div class="hint"><?= h($result['seed']['effective_seed_rule']) ?></div>
                    </article>

                    <article class="stat">
                        <div class="stat-label">种子区块</div>
                        <div class="stat-value">高度 <?= h((string) $result['seed']['block_height']) ?></div>
                        <div class="hint mono"><?= h($result['seed']['block_hash']) ?></div>
                    </article>

                    <article class="stat">
                        <div class="stat-label">结果指纹</div>
                        <div class="stat-value mono"><?= h($result['result_fingerprint']) ?></div>
                        <div class="hint">排序校验摘要：<?= h($result['ranking_checksum']) ?></div>
                    </article>
                </div>
            </section>

            <section class="card section-card">
                <div class="section-title">
                    <div>
                        <h2>排序结果</h2>
                        <p>完整顺序可直接复制；下方表格默认预览前 <?= h((string) TABLE_PREVIEW_LIMIT) ?> 名。</p>
                    </div>
                    <button class="ghost-button" type="button" data-copy-target="full-order">复制完整顺序</button>
                </div>

                <div class="subgrid">
                    <div class="copy-box">
                        <label for="full-order" style="margin-bottom: 8px;">完整编号顺序</label>
                        <textarea id="full-order" readonly><?= h($result['full_order']) ?></textarea>
                    </div>

                    <div class="table-wrap">
                        <table>
                            <thead>
                                <tr>
                                    <th>排名</th>
                                    <th>参与编号</th>
                                    <th>score(i)</th>
                                </tr>
                            </thead>
                            <tbody>
                                <?php foreach ($result['preview_rows'] as $row): ?>
                                    <tr>
                                        <td><?= h((string) $row['rank']) ?></td>
                                        <td><?= h((string) $row['participant']) ?></td>
                                        <td class="mono"><?= h($row['score']) ?></td>
                                    </tr>
                                <?php endforeach; ?>
                            </tbody>
                        </table>
                    </div>

                    <?php if ($result['hidden_row_count'] > 0): ?>
                        <p class="section-copy">其余 <?= h((string) $result['hidden_row_count']) ?> 条记录已省略，完整结果以上方“完整编号顺序”为准。</p>
                    <?php endif; ?>
                </div>
            </section>

            <section class="result-grid">
                <article class="card section-card">
                    <div class="section-title">
                        <div>
                            <h2>可复现机制</h2>
                            <p>这一部分明确列出算法规则，别人按相同输入即可复算。</p>
                        </div>
                    </div>

                    <div class="subgrid">
                        <div class="rule-box">
                            <ol>
                                <li>将开奖时间 <code><?= h($result['input']['draw_time_local']) ?></code>（<?= h($result['input']['draw_timezone']) ?>）换算为 UTC Unix 时间戳 <code><?= h((string) $result['input']['draw_timestamp_utc']) ?></code>。</li>
                                <li>使用 Blockstream Esplora 主网接口定位满足 <code>block.timestamp &lt;= <?= h((string) $result['input']['draw_timestamp_utc']) ?></code> 的最后一个区块，即高度 <code><?= h((string) $result['seed']['block_height']) ?></code>。</li>
                                <li>取该区块交易列表中的最后一个 <code>txid</code>：<code><?= h($result['seed']['seed_txid']) ?></code>。</li>
                                <li>将该交易的 <code>txid/version/locktime/size/weight/fee</code>、区块信息以及开奖 <code>UTC</code> 秒级时间编码后做 <code>sha256</code>，得到 <code>seed_material_hash = <?= h($result['seed']['seed_material_hash']) ?></code>。</li>
                                <li>若额外种子为空，则 <code>final_seed = seed_material_hash</code>；若不为空，则先算 <code>extra_seed_hash = sha256(extra_seed)</code>，再算 <code>final_seed = sha256(seed_material_hash . ":" . extra_seed_hash)</code>。</li>
                                <li>本次额外种子为 <code><?= $result['seed']['extra_seed_used'] ? h($result['seed']['extra_seed']) : '(empty)' ?></code>，最终有效种子为 <code><?= h($result['seed']['effective_seed']) ?></code>。</li>
                                <li>对每个参与编号 <code>i</code> 计算 <code>score(i) = sha256(final_seed . ":" . i)</code>。</li>
                                <li>按 <code>score</code> 的字符串字典序从小到大排序，得到最终抽奖顺序。</li>
                            </ol>
                        </div>

                        <div class="code-box">
                            <h3 style="margin-bottom: 12px;">PHP 复算片段</h3>
                            <pre><?= h($result['php_snippet']) ?></pre>
                        </div>

                        <div class="copy-box">
                            <h3 style="margin-bottom: 12px;">实现细节补充</h3>
                            <ul class="note-list">
                                <?php foreach ($result['notes'] as $note): ?>
                                    <li><?= h($note) ?></li>
                                <?php endforeach; ?>
                            </ul>
                            <p class="section-copy" style="margin-top: 12px;">
                                程序内部先用区块的 <code>mediantime</code> 做单调定位，再在紧邻窗口内确认最终 <code>timestamp</code>，
                                这是为了处理比特币区块头时间并非严格单调递增的现实情况，同时保持结果可复核。
                            </p>
                        </div>
                    </div>
                </article>

                <article class="card section-card">
                    <div class="section-title">
                        <div>
                            <h2>公开校验信息</h2>
                            <p>适合贴在开奖公告里，方便旁观者独立验证。</p>
                        </div>
                    </div>

                    <div class="subgrid">
                        <div class="copy-box">
                            <h3 style="margin-bottom: 12px;">链上来源</h3>
                            <pre><?= h(json_encode([
                                'api_base_url' => $result['source']['api_base_url'],
                                'api_base_url_candidates' => $result['source']['api_base_url_candidates'],
                                'network' => $result['source']['network'],
                                'extra_seed' => $result['input']['extra_seed'],
                                'extra_seed_hash' => $result['seed']['extra_seed_hash'],
                                'effective_seed' => $result['seed']['effective_seed'],
                                'tip_height' => $result['seed']['tip_height'],
                                'tip_hash' => $result['seed']['tip_hash'],
                                'tip_timestamp_utc' => $result['seed']['tip_timestamp'],
                                'anchor_height' => $result['seed']['anchor_height'],
                                'search_window' => [
                                    $result['seed']['search_window_start'],
                                    $result['seed']['search_window_end'],
                                ],
                            ], JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)) ?></pre>
                        </div>

                        <div class="copy-box">
                            <h3 style="margin-bottom: 12px;">JSON 校验地址</h3>
                            <pre><?= h($result['json_path']) ?></pre>
                        </div>

                        <div class="copy-box">
                            <h3 style="margin-bottom: 12px;">时间换算</h3>
                            <pre><?= h(json_encode([
                                'draw_time_local' => $result['input']['draw_time_local'],
                                'draw_timezone' => $result['input']['draw_timezone'],
                                'draw_time_utc' => $result['input']['draw_time_utc'],
                                'draw_timestamp_utc' => $result['input']['draw_timestamp_utc'],
                                'seed_block_time_local' => formatTimestamp((int) $result['seed']['block_timestamp'], $result['input']['draw_timezone']),
                                'seed_block_time_utc' => formatTimestamp((int) $result['seed']['block_timestamp'], 'UTC'),
                            ], JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)) ?></pre>
                        </div>
                    </div>
                </article>
            </section>
        <?php else: ?>
            <section class="empty-state">
                <article class="card section-card">
                    <div class="section-title">
                        <div>
                            <h2>开奖后会展示什么</h2>
                            <p>页面不会只给一个结果，而是会把过程一并公开。</p>
                        </div>
                    </div>
                    <ul class="note-list">
                        <li>开奖输入参数：参与人数、开奖时间、时区、可选额外种子、换算后的 UTC 时间戳。</li>
                        <li>链上定位结果：种子区块高度、区块哈希、区块时间、种子交易哈希和最终有效种子。</li>
                        <li>排序规则：对每个编号计算固定 <code>sha256</code> 分数并排序。</li>
                        <li>校验材料：完整编号顺序、结果指纹、JSON 输出地址。</li>
                    </ul>
                </article>

                <article class="card section-card">
                    <div class="section-title">
                        <div>
                            <h2>为什么这样定义种子</h2>
                            <p>重点是“明确且可复现”，而不是模糊的“看起来随机”。</p>
                        </div>
                    </div>
                    <p class="empty-copy">
                        比特币交易本身并没有一个全网统一、可直接查询的“确认到秒”的独立时间字段，
                        但区块有明确的链上时间和交易顺序。因此本程序先定位“满足时间条件的最后一个区块中的最后一个 txid”，
                        再把该交易详情和开奖 UTC 秒级时间一起哈希，既保留链上可复核性，也让同一区块内不同秒数得到不同结果。
                    </p>
                </article>
            </section>
        <?php endif; ?>

        <div class="footer">
            <?= h(APP_TITLE) ?> · Version <?= h(APP_VERSION) ?> · Algorithm <?= h(ALGORITHM_VERSION) ?><br>
            项目地址：<a href="https://github.com/fwerkor/random-order" target="_blank" rel="noopener noreferrer">github.com/fwerkor/random-order</a>
        </div>
    </main>

    <div class="loading-overlay" id="loading-overlay" aria-hidden="true">
        <div class="loading-dialog" role="status" aria-live="polite" aria-atomic="true">
            <div class="loading-spinner" aria-hidden="true"></div>
            <h2 class="loading-title">正在计算</h2>
            <p class="loading-copy">
                正在获取链上种子并生成排序结果。这个过程可能需要十几秒，请稍候，不要重复提交。
            </p>
        </div>
    </div>

    <script>
        (function () {
            var loadingOverlay = document.getElementById('loading-overlay');
            if (!loadingOverlay) {
                return;
            }

            function showLoadingOverlay() {
                document.body.classList.add('loading-open');
                loadingOverlay.classList.add('is-visible');
                loadingOverlay.setAttribute('aria-hidden', 'false');

                document.querySelectorAll('[data-loading-submit], [data-loading-trigger]').forEach(function (element) {
                    if (element.tagName === 'BUTTON') {
                        element.disabled = true;
                    } else {
                        element.setAttribute('aria-disabled', 'true');
                        element.style.pointerEvents = 'none';
                        element.style.opacity = '0.65';
                    }
                });
            }

            var form = document.querySelector('form[action="./"]');
            if (form) {
                form.addEventListener('submit', function () {
                    showLoadingOverlay();
                });
            }

            document.querySelectorAll('[data-loading-trigger]').forEach(function (link) {
                link.addEventListener('click', function (event) {
                    if (
                        event.defaultPrevented ||
                        event.button !== 0 ||
                        event.metaKey ||
                        event.ctrlKey ||
                        event.shiftKey ||
                        event.altKey
                    ) {
                        return;
                    }

                    showLoadingOverlay();
                });
            });

            window.addEventListener('pageshow', function () {
                document.body.classList.remove('loading-open');
                loadingOverlay.classList.remove('is-visible');
                loadingOverlay.setAttribute('aria-hidden', 'true');

                document.querySelectorAll('[data-loading-submit], [data-loading-trigger]').forEach(function (element) {
                    if (element.tagName === 'BUTTON') {
                        element.disabled = false;
                    } else {
                        element.removeAttribute('aria-disabled');
                        element.style.pointerEvents = '';
                        element.style.opacity = '';
                    }
                });
            });
        }());

        document.querySelectorAll('[data-copy-target]').forEach(function (button) {
            button.addEventListener('click', function () {
                var targetId = button.getAttribute('data-copy-target');
                var target = document.getElementById(targetId);
                if (!target) {
                    return;
                }

                var value = target.value || target.textContent || '';
                navigator.clipboard.writeText(value).then(function () {
                    var original = button.textContent;
                    button.textContent = '已复制';
                    window.setTimeout(function () {
                        button.textContent = original;
                    }, 1200);
                }).catch(function () {
                    target.focus();
                    target.select();
                });
            });
        });
    </script>
</body>
</html>
