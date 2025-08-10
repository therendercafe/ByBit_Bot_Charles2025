<?php

declare(strict_types=1);

require_once __DIR__ . '/common.php';

header('Content-Type: application/json');
header('Cache-Control: no-cache, no-store, must-revalidate');

try {
    $config = ensure_default_config();
    $state = read_state();
    $trades = read_trades();

    $quote = strtoupper((string) $config['quote']);
    $ltOnly = (bool) ($config['onlyLeveragedTokens'] ?? false);
    $ltPatterns = $config['ltPatterns'] ?? [];

    $debugInfo = ['ltOnly' => $ltOnly, 'ltPatterns' => $ltPatterns, 'rawCounts' => []];

    $tickers = [];
    foreach ($config['categories'] as $cat) {
        $cat = strtolower((string) $cat);
        $catTickers = fetch_bybit_tickers($cat);
        $raw = 0; $afterQuote = 0; $afterLt = 0;
        foreach ($catTickers as $t) {
            $raw++;
            if (!str_ends_with($t['symbol'], $quote)) { continue; }
            $afterQuote++;
            $t['category'] = $cat;
            if ($ltOnly) {
                $isLt = false;
                foreach ($ltPatterns as $pat) { if (@preg_match('/' . $pat . '/i', $t['symbol'])) { $isLt = true; break; } }
                if (!$isLt) { continue; }
            }
            $afterLt++;
            $tickers[$t['symbol']] = $t;
        }
        $debugInfo['rawCounts'][$cat] = ['raw' => $raw, 'afterQuote' => $afterQuote, 'afterLt' => $afterLt];
    }
    // Strict LT-only: derive LT symbol set from instruments-info and then join with market tickers
    if ($ltOnly) {
        try {
            $ltSet = build_lt_symbol_set();
            $debugInfo['ltSetCount'] = count($ltSet);
            // Filter tickers to LT symbols only, sourcing from spot market tickers
            $spotTickers = fetch_bybit_tickers('spot');
            $filtered = [];
            foreach ($spotTickers as $t) {
                $sym = $t['symbol'];
                if (!isset($ltSet[$sym])) { continue; }
                if (!str_ends_with($sym, $quote)) { continue; }
                $t['category'] = 'lt';
                $filtered[$sym] = $t;
            }
            $tickers = $filtered;
        } catch (Throwable $e) {
            $debugInfo['ltStrictError'] = $e->getMessage();
            // Do not fallback to full market; strict mode means return what we have (may be few)
        }
    }

    $nowMs = now_ms();
    if (!isset($state['history'])) { $state['history'] = []; }
    foreach ($tickers as $symbol => $t) {
        $price = (float) $t['lastPrice'];
        if (!isset($state['history'][$symbol])) { $state['history'][$symbol] = []; }
        $state['history'][$symbol][] = ['t' => $nowMs, 'p' => $price];
        $maxPts = (int) ($config['maxHistoryPoints'] ?? 120);
        if (count($state['history'][$symbol]) > $maxPts) { $state['history'][$symbol] = array_slice($state['history'][$symbol], -$maxPts); }
    }

    foreach ($tickers as $symbol => &$t) {
        $hist = $state['history'][$symbol] ?? [];
        $t['change60sPct'] = compute_change_pct($hist, 60000);
        $t['change180sPct'] = compute_change_pct($hist, 180000);
        $t['change24hPct'] = (float) $t['price24hPcnt'] * 100.0;
    }
    unset($t);

    [$state, $trades] = run_intelligent_strategy($config, $state, $trades, $tickers, $nowMs);

    save_state($state);
    save_trades($trades);

    $resp = [
        'ok' => true,
        'serverTimeMs' => $nowMs,
        'config' => $config,
        'equityUSDT' => $state['equityUSDT'],
        'positions' => $state['positions'],
        'trades' => $trades,
        'tickers' => array_values($tickers),
    ];
    if (!empty($_GET['debug'])) { $resp['debug'] = $debugInfo; }
    echo json_encode($resp);
} catch (Throwable $e) {
    http_response_code(500);
    echo json_encode(['ok' => false, 'error' => $e->getMessage()]);
}

function fetch_bybit_tickers(string $category): array {
    $category = strtolower($category);
    $valid = ['spot', 'linear'];
    if (!in_array($category, $valid, true)) {
        $category = 'spot';
    }
    $url = 'https://api.bybit.com/v5/market/tickers?category=' . urlencode($category);
    $json = http_get_json($url, 8);
    $list = $json['result']['list'] ?? [];
    $out = [];
    foreach ($list as $row) {
        $symbol = (string) ($row['symbol'] ?? '');
        if ($symbol === '') { continue; }
        $last = (float) ($row['lastPrice'] ?? 0);
        $pc = (float) ($row['price24hPcnt'] ?? 0); // fraction
        $turnover = (float) ($row['turnover24h'] ?? 0); // USDT
        $volume = (float) ($row['volume24h'] ?? 0);
        $out[] = [
            'category' => $category,
            'symbol' => $symbol,
            'lastPrice' => $last,
            'price24hPcnt' => $pc,
            'turnover24h' => $turnover,
            'volume24h' => $volume,
        ];
    }
    return $out;
}

// Helper: build LT symbol set from instruments-info (spot), using robust suffix regex
function build_lt_symbol_set(): array {
    $url = 'https://api.bybit.com/v5/market/instruments-info?category=spot';
    $json = http_get_json($url, 10);
    $list = $json['result']['list'] ?? [];
    $set = [];
    foreach ($list as $r) {
        $s = (string)($r['symbol'] ?? '');
        if ($s === '') { continue; }
        if (preg_match('/^[A-Z0-9]{2,}((2|3|4|5)L|(2|3|4|5)S|UP|DOWN|BULL|BEAR)USDT$/', $s)) {
            $set[$s] = true;
        }
    }
    return $set;
}

// Fetch Spot Leveraged Token quotes (Bybit v5 spot-lever-token)
function fetch_bybit_spot_lt_quotes(): array {
    // Try quotes endpoint
    $url = 'https://api.bybit.com/v5/spot-lever-token/quotes';
    $json = http_get_json($url, 8);
    $list = $json['result']['list'] ?? [];
    if (!$list) {
        // Fallback: some deployments expose ticker under /tickers
        $alt = http_get_json('https://api.bybit.com/v5/spot-lever-token/tickers', 8);
        $list = $alt['result']['list'] ?? [];
    }
    if (!$list) {
        // Last resort: derive symbols from instruments-info spot, then filter by common LT suffixes and fetch market tickers
        $inst = http_get_json('https://api.bybit.com/v5/market/instruments-info?category=spot', 10);
        $syms = [];
        foreach (($inst['result']['list'] ?? []) as $r) {
            $s = (string)($r['symbol'] ?? '');
            if ($s && preg_match('/((2|3|4|5)L|(2|3|4|5)S|UP|DOWN|BULL|BEAR)USDT$/', $s)) { $syms[$s] = true; }
        }
        $mt = http_get_json('https://api.bybit.com/v5/market/tickers?category=spot', 10);
        $mlist = $mt['result']['list'] ?? [];
        foreach ($mlist as $row) {
            $symbol = (string) ($row['symbol'] ?? '');
            if ($symbol === '' || !isset($syms[$symbol])) { continue; }
            $last = (float) ($row['lastPrice'] ?? 0);
            $pc = (float) ($row['price24hPcnt'] ?? 0);
            $turnover = (float) ($row['turnover24h'] ?? 0);
            $out[] = [
                'symbol' => $symbol,
                'lastPrice' => $last,
                'price24hPcnt' => $pc,
                'turnover24h' => $turnover,
                'volume24h' => (float) ($row['volume24h'] ?? 0),
            ];
        }
        return $out ?? [];
    }
    $out = [];
    foreach ($list as $row) {
        $symbol = (string) ($row['symbol'] ?? '');
        if ($symbol === '') { continue; }
        $last = (float) ($row['latestPrice'] ?? ($row['nav'] ?? ($row['lastPrice'] ?? 0)));
        $pc = (float) ($row['price24hPcnt'] ?? $row['change24h'] ?? 0); // fraction or pct; normalize below
        if ($pc > 1.1) { $pc = $pc / 100.0; }
        $turnover = (float) ($row['turnover24h'] ?? 0);
        $out[] = [
            'symbol' => $symbol,
            'lastPrice' => $last,
            'price24hPcnt' => $pc,
            'turnover24h' => $turnover,
            'volume24h' => (float) ($row['volume24h'] ?? 0),
        ];
    }
    return $out;
}

function compute_change_pct(array $history, int $windowMs): float {
    $n = count($history);
    if ($n < 2) { return 0.0; }
    $latest = $history[$n - 1];
    $latestT = (int) $latest['t'];
    $targetT = $latestT - $windowMs;

    $anchor = $history[0];
    for ($i = $n - 2; $i >= 0; $i--) {
        if ((int)$history[$i]['t'] <= $targetT) {
            $anchor = $history[$i];
            break;
        }
    }
    $p0 = (float) $anchor['p'];
    $p1 = (float) $latest['p'];
    if ($p0 <= 0) { return 0.0; }
    return ($p1 - $p0) / $p0 * 100.0;
}

function is_meme_symbol(string $symbol, array $keywords): bool {
    $s = strtoupper($symbol);
    foreach ($keywords as $k) {
        if ($k !== '' && str_contains($s, strtoupper($k))) { return true; }
    }
    return false;
}

function run_intelligent_strategy(array $config, array $state, array $trades, array $tickers, int $nowMs): array {
    $equity = (float) $state['equityUSDT'];
    $openPositions = $state['positions'] ?? [];
    $maxConcurrent = (int) $config['maxConcurrentTrades'];
    $lev = max(1, (int)($config['leverage'] ?? 1));

    // Close/update loop with time-stop and breakeven
    foreach ($openPositions as $posId => $pos) {
        if (!isset($tickers[$pos['symbol']])) { continue; }
        $tkr = $tickers[$pos['symbol']];
        $last = (float) $tkr['lastPrice'];
        $direction = ($pos['side'] === 'LONG') ? 1.0 : -1.0;
        $unleveredPct = ($last - (float)$pos['entryPrice']) / (float)$pos['entryPrice'] * 100.0 * $direction;
        $unrealizedPct = $unleveredPct * (float)($pos['leverage'] ?? $lev);
        $openPositions[$posId]['unrealizedPct'] = $unrealizedPct;

        $takeProfit = (float) $config['takeProfitPct'];
        $stopLoss = (float) ($pos['dynamicStopLossPct'] ?? $config['stopLossPct']);
        $trail = (float) $config['trailingStopPct'];

        // Breakeven: if gain >= trigger, move SL to small profit
        $beTrig = (float) $config['breakevenTriggerPct'];
        $beBuf = (float) $config['breakevenBufferPct'];
        if ($unrealizedPct >= $beTrig) {
            $targetSL = -max(0.0, $beBuf); // ensure minimal positive exit after leverage effect
            if (!isset($pos['breakevenApplied']) || !$pos['breakevenApplied']) {
                $openPositions[$posId]['breakevenApplied'] = true;
                $openPositions[$posId]['dynamicStopLossPct'] = max($targetSL, -((float)$config['stopLossPct']));
                $stopLoss = (float) $openPositions[$posId]['dynamicStopLossPct'];
            } else {
                $stopLoss = (float) ($openPositions[$posId]['dynamicStopLossPct'] ?? $stopLoss);
            }
        }

        // Time stop: if position older than timeStopMs and gain < timeStopMinGainPct, close
        $ageMs = $nowMs - (int) $pos['openTimeMs'];
        $timeStopMs = (int) $config['timeStopMs'];
        $minGain = (float) $config['timeStopMinGainPct'];
        $timeStopTriggered = ($timeStopMs > 0 && $ageMs >= $timeStopMs && $unrealizedPct < $minGain);

        $bestFavorable = (float) ($pos['bestFavorablePct'] ?? 0.0);
        if ($unrealizedPct > $bestFavorable) {
            $bestFavorable = $unrealizedPct;
            $openPositions[$posId]['bestFavorablePct'] = $bestFavorable;
        }

        $shouldClose = false; $closeReason = '';
        if ($unrealizedPct >= $takeProfit) { $shouldClose = true; $closeReason = 'TP'; }
        if ($unrealizedPct <= -$stopLoss) { $shouldClose = true; $closeReason = 'SL'; }
        if ($bestFavorable >= $trail && ($bestFavorable - $unrealizedPct) >= $trail) { $shouldClose = true; $closeReason = 'TRAIL'; }
        if ($timeStopTriggered) { $shouldClose = true; $closeReason = 'TIME'; }

        if ($shouldClose) {
            $pnlUSDT = $pos['positionUSDT'] * ($unleveredPct / 100.0);
            $equity += $pnlUSDT;
            $pos['exitPrice'] = $last;
            $pos['exitTimeMs'] = $nowMs;
            $pos['pnlPct'] = $unrealizedPct;
            $pos['pnlUSDT'] = $pnlUSDT;
            $pos['closeReason'] = $closeReason;
            $trades['closed'][] = $pos;
            unset($openPositions[$posId]);
        }
    }

    // Per-category and meme limits
    $perCatMax = $config['maxPerCategory'] ?? ['spot' => PHP_INT_MAX, 'linear' => PHP_INT_MAX];
    $openCountByCat = [];
    $openMemeCount = 0;
    foreach ($openPositions as $p) {
        $cat = $tickers[$p['symbol']]['category'] ?? 'spot';
        $openCountByCat[$cat] = ($openCountByCat[$cat] ?? 0) + 1;
        if (is_meme_symbol($p['symbol'], $config['memeKeywords'] ?? [])) { $openMemeCount++; }
    }
    $maxMemes = (int) ($config['maxMemePositions'] ?? PHP_INT_MAX);

    // Entry selection with category/meme constraints
    $capacity = $maxConcurrent - count($openPositions);
    if ($capacity > 0) {
        $cands = [];
        $cool = $state['cooldowns'] ?? [];
        $cooldownMs = (int) ($config['cooldownMs'] ?? 180000);
        $minScoreLong = (float) ($config['minScoreLong'] ?? 2.0);
        $minScoreShort = (float) ($config['minScoreShort'] ?? 2.0);
        $ltOnly = (bool) ($config['onlyLeveragedTokens'] ?? false);
        $minTurnLT = (float) ($config['minTurnoverLTUSDT'] ?? 0);

        foreach ($state['watchlist'] as $sym => $meta) {
            if (!isset($tickers[$sym])) { continue; }
            $t = $tickers[$sym];
            $score = (float) ($meta['score'] ?? 0.0);
            $turnover = (float) ($t['turnover24h'] ?? 0.0);
            // Apply LT-specific turnover threshold if LT-only mode is on
            if ($ltOnly) {
                if ($turnover < $minTurnLT) { continue; }
            } else {
                if ($turnover < (float) $config['minTurnover24hUSDT']) { continue; }
            }
            $lastEnter = (int) ($cool[$sym] ?? 0);
            if ($nowMs - $lastEnter < $cooldownMs) { continue; }
            $cat = $t['category'] ?? 'spot';
            if (($openCountByCat[$cat] ?? 0) >= (int) ($perCatMax[$cat] ?? PHP_INT_MAX)) { continue; }
            $isMeme = is_meme_symbol($sym, $config['memeKeywords'] ?? []);
            if ($isMeme && $openMemeCount >= $maxMemes) { continue; }

            $c60 = (float) ($t['change60sPct'] ?? 0);
            if ($c60 >= 0 && $score >= $minScoreLong) {
                $cands[] = ['symbol' => $sym, 'side' => 'LONG', 'score' => $score];
            } elseif ($config['enableShorts'] && $c60 < 0 && $score >= $minScoreShort) {
                $cands[] = ['symbol' => $sym, 'side' => 'SHORT', 'score' => $score];
            }
        }

        usort($cands, function ($a, $b) { return $b['score'] <=> $a['score']; });

        $openSyms = []; foreach ($openPositions as $p) { $openSyms[$p['symbol']] = true; }
        foreach (array_slice($cands, 0, $capacity) as $cand) {
            if (isset($openSyms[$cand['symbol']])) { continue; }
            $sym = $cand['symbol'];
            $t = $tickers[$sym];
            $cat = $t['category'] ?? 'spot';
            if (($openCountByCat[$cat] ?? 0) >= (int) ($perCatMax[$cat] ?? PHP_INT_MAX)) { continue; }
            $isMeme = is_meme_symbol($sym, $config['memeKeywords'] ?? []);
            if ($isMeme && $openMemeCount >= $maxMemes) { continue; }

            $last = (float) $t['lastPrice'];
            if ($last <= 0) { continue; }
            $notionalUSDT = max(5.0, (float) ($config['fixedPositionUSDT'] ?? 100.0));
            $quantity = $notionalUSDT / $last;
            $posId = $sym . '-' . $nowMs;
            $openPositions[$posId] = [
                'id' => $posId,
                'symbol' => $sym,
                'side' => $cand['side'],
                'entryPrice' => $last,
                'quantity' => $quantity,
                'positionUSDT' => $notionalUSDT,
                'leverage' => $lev,
                'openTimeMs' => $nowMs,
                'unrealizedPct' => 0.0,
                'bestFavorablePct' => 0.0
            ];
            $trades['open'][] = $openPositions[$posId];
            $state['cooldowns'][$sym] = $nowMs;
            $openCountByCat[$cat] = ($openCountByCat[$cat] ?? 0) + 1;
            if ($isMeme) { $openMemeCount++; }
        }
    }

    $state['positions'] = $openPositions;
    $state['equityUSDT'] = $equity;
    $state['lastRunMs'] = $nowMs;
    return [$state, $trades];
}

function compute_symbol_score(array $config, array $history, array $t): float {
    // Inputs
    $r60 = (float) ($t['change60sPct'] ?? 0.0);
    $r180 = (float) ($t['change180sPct'] ?? 0.0);

    // Z-score of last 60s move vs recent history
    $values = array_map(fn($x) => (float) $x['p'], $history);
    $n = count($values);
    $z = 0.0;
    if ($n >= 10) {
        $returns = [];
        for ($i = max(1, $n - 20); $i < $n; $i++) {
            $p0 = (float)$values[$i - 1]; $p1 = (float)$values[$i];
            if ($p0 > 0) { $returns[] = ($p1 - $p0) / $p0 * 100.0; }
        }
        if (count($returns) >= 2) {
            $mean = array_sum($returns) / count($returns);
            $var = 0.0; foreach ($returns as $r) { $var += ($r - $mean) * ($r - $mean); }
            $std = sqrt(max(1e-9, $var / (count($returns) - 1)));
            $z = $std > 0 ? ($r60 - $mean) / $std : 0.0;
        }
    }

    // Linear regression slope over last N points (normalized)
    $look = (int) ($config['breakoutLookbackPoints'] ?? 20);
    $slope = 0.0;
    if ($n >= $look) {
        $ys = array_slice($values, -$look);
        $xs = range(0, count($ys) - 1);
        $mx = array_sum($xs) / count($xs);
        $my = array_sum($ys) / count($ys);
        $num = 0.0; $den = 0.0;
        for ($i = 0; $i < count($ys); $i++) { $num += ($xs[$i] - $mx) * ($ys[$i] - $my); $den += ($xs[$i] - $mx) ** 2; }
        $slope = $den > 0 ? $num / $den : 0.0;
        // normalize by price to express as pct per step
        $slope = $my > 0 ? ($slope / $my) * 100.0 : 0.0;
    }

    $wR60 = (float) ($config['wR60'] ?? 0.6);
    $wR180 = (float) ($config['wR180'] ?? 0.3);
    $wZ = (float) ($config['wZ'] ?? 0.7);
    $wSlope = (float) ($config['wSlope'] ?? 0.4);

    // Combined score (higher is better)
    $score = $wR60 * max(0, $r60) + $wR180 * max(0, $r180) + $wZ * max(0, $z) + $wSlope * max(0, $slope);
    // For shorts, caller will check sign via r60 < 0 and same score threshold
    return $score;
}

if (!function_exists('str_ends_with')) {
function str_ends_with(string $haystack, string $needle): bool {
    $len = strlen($needle);
    if ($len === 0) { return true; }
    return substr($haystack, -$len) === $needle;
}
} 