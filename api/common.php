<?php

declare(strict_types=1);

// Common helpers for the trading bot backend

const STORAGE_DIR = __DIR__ . '/../storage';

if (!is_dir(STORAGE_DIR)) {
    @mkdir(STORAGE_DIR, 0775, true);
}

function storage_path(string $filename): string {
    return STORAGE_DIR . '/' . $filename;
}

function read_json(string $filename, array $default = []): array {
    $path = storage_path($filename);
    if (!file_exists($path)) {
        return $default;
    }
    $content = @file_get_contents($path);
    if ($content === false || $content === '') {
        return $default;
    }
    $decoded = json_decode($content, true);
    if (!is_array($decoded)) {
        return $default;
    }
    return $decoded;
}

function write_json(string $filename, array $data): void {
    $path = storage_path($filename);
    $tmp = $path . '.tmp';
    $fp = fopen($tmp, 'c+');
    if ($fp === false) {
        throw new RuntimeException('Failed to open temp file for writing: ' . $tmp);
    }
    try {
        if (!flock($fp, LOCK_EX)) {
            throw new RuntimeException('Failed to acquire lock for: ' . $tmp);
        }
        ftruncate($fp, 0);
        fwrite($fp, json_encode($data, JSON_PRETTY_PRINT));
        fflush($fp);
        flock($fp, LOCK_UN);
    } finally {
        fclose($fp);
    }
    @rename($tmp, $path);
}

function http_get_json(string $url, int $timeoutSeconds = 5): array {
    if (function_exists('curl_init')) {
        $ch = curl_init();
        curl_setopt_array($ch, [
            CURLOPT_URL => $url,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_CONNECTTIMEOUT => $timeoutSeconds,
            CURLOPT_TIMEOUT => $timeoutSeconds,
            CURLOPT_HTTPHEADER => [
                'Accept: application/json',
                'User-Agent: GPT5-Bot/1.0 (+local-dev)'
            ],
        ]);
        $raw = curl_exec($ch);
        if ($raw === false) {
            $err = curl_error($ch);
            curl_close($ch);
            throw new RuntimeException('HTTP error: ' . $err);
        }
        $code = curl_getinfo($ch, CURLINFO_HTTP_CODE);
        curl_close($ch);
        if ($code < 200 || $code >= 300) {
            throw new RuntimeException('HTTP status ' . $code . ' from ' . $url);
        }
        $data = json_decode($raw, true);
        return is_array($data) ? $data : [];
    }

    // Fallback to file_get_contents
    $ctx = stream_context_create([
        'http' => [
            'method' => 'GET',
            'timeout' => $timeoutSeconds,
            'header' => "Accept: application/json\r\nUser-Agent: GPT5-Bot/1.0 (+local-dev)\r\n",
        ]
    ]);
    $raw = @file_get_contents($url, false, $ctx);
    if ($raw === false) {
        throw new RuntimeException('HTTP error via fopen');
    }
    $data = json_decode($raw, true);
    return is_array($data) ? $data : [];
}

function now_ms(): int {
    return (int) floor(microtime(true) * 1000);
}

function ensure_default_config(): array {
    $config = read_json('config.json', []);
    $modified = false;
    if (empty($config)) {
        $config = [
            'pollIntervalMs' => 5000,
            'categories' => ['spot', 'linear'],
            'quote' => 'USDT',
            'minTurnover24hUSDT' => 2000000,
            'minChange24hPctLong' => 3.0,
            'minChange60sPctLong' => 0.3,
            'minChange24hPctShort' => -3.0,
            'minChange60sPctShort' => -0.3,
            'enableShorts' => false,
            'riskPerTradePct' => 1.0,
            'maxConcurrentTrades' => 5,
            'takeProfitPct' => 4.0,
            'stopLossPct' => 2.5,
            'trailingStopPct' => 0.8,
            'leverage' => 8,
            'startingEquityUSDT' => 10000.0,
            'maxHistoryPoints' => 120,
            'watchlistTopN' => 60,
            'observeWindowMs' => 120000,
            'observeMinSamples' => 6,
            'minScoreLong' => 2.0,
            'minScoreShort' => 2.0,
            'cooldownMs' => 180000,
            'breakoutLookbackPoints' => 20,
            'wR60' => 0.6,
            'wR180' => 0.3,
            'wZ' => 0.7,
            'wSlope' => 0.4,
            'fixedPositionUSDT' => 100.0,
            // new risk management and limits
            'timeStopMs' => 900000,
            'timeStopMinGainPct' => 0.5,
            'breakevenTriggerPct' => 5.0,
            'breakevenBufferPct' => 0.2,
            'maxPerCategory' => [ 'spot' => 5, 'linear' => 5, 'lt' => 5 ],
            'memeKeywords' => ['PEPE','DOGE','SHIB','FLOKI','BONK','WIF','PUMP','MOON','TRUMP','BOB','ELON','TURBO','MEME','1000'],
            'maxMemePositions' => 2,
            // leveraged tokens support
            'onlyLeveragedTokens' => false,
            // Robust LT regexes for Bybit-style tickers
            'ltPatterns' => [
                '^[A-Z0-9]{2,}((2|3|4|5)L|(2|3|4|5)S)USDT$'
            ],
            // LT-specific liquidity threshold
            'minTurnoverLTUSDT' => 300000
        ];
        $modified = true;
    } else {
        // Backfill defaults for new keys
        $defaults = [
            'leverage' => 8,
            'fixedPositionUSDT' => 100.0,
            'timeStopMs' => 900000,
            'timeStopMinGainPct' => 0.5,
            'breakevenTriggerPct' => 5.0,
            'breakevenBufferPct' => 0.2,
            'maxPerCategory' => [ 'spot' => 5, 'linear' => 5, 'lt' => 5 ],
            'memeKeywords' => ['PEPE','DOGE','SHIB','FLOKI','BONK','WIF','PUMP','MOON','TRUMP','BOB','ELON','TURBO','MEME','1000'],
            'maxMemePositions' => 2,
            'onlyLeveragedTokens' => false,
            'ltPatterns' => [ '^[A-Z0-9]{2,}((2|3|4|5)L|(2|3|4|5)S)USDT$' ],
            // LT-specific liquidity threshold
            'minTurnoverLTUSDT' => 300000
        ];
        foreach ($defaults as $k => $v) {
            if (!array_key_exists($k, $config)) { $config[$k] = $v; $modified = true; }
        }
        // If patterns include UP/DOWN/BULL/BEAR variants, replace with stricter Bybit-style regex
        if (isset($config['ltPatterns']) && is_array($config['ltPatterns'])) {
            $hasLegacy = false;
            foreach ($config['ltPatterns'] as $p) {
                if (preg_match('/\(UP\|DOWN\)USDT|\(BULL\|BEAR\)USDT|UPUSDT|DOWNUSDT|BULLUSDT|BEARUSDT/i', $p)) { $hasLegacy = true; break; }
            }
            if ($hasLegacy) { $config['ltPatterns'] = $defaults['ltPatterns']; $modified = true; }
        }
    }
    if ($modified) { write_json('config.json', $config); }
    return $config;
}

function read_state(): array {
    $state = read_json('state.json', []);
    if (!isset($state['equityUSDT'])) {
        $config = ensure_default_config();
        $state = [
            'equityUSDT' => (float) $config['startingEquityUSDT'],
            'positions' => [],
            'history' => [],
            'lastRunMs' => 0,
            'cooldowns' => [],
            'watchlist' => []
        ];
        write_json('state.json', $state);
    } else {
        if (!isset($state['cooldowns'])) { $state['cooldowns'] = []; }
        if (!isset($state['watchlist'])) { $state['watchlist'] = []; }
    }
    return $state;
}

function save_state(array $state): void {
    write_json('state.json', $state);
}

function read_trades(): array {
    return read_json('trades.json', [
        'open' => [],
        'closed' => []
    ]);
}

function save_trades(array $trades): void {
    write_json('trades.json', $trades);
} 