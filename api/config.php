<?php

declare(strict_types=1);

require_once __DIR__ . '/common.php';

header('Content-Type: application/json');
header('Cache-Control: no-cache, no-store, must-revalidate');

try {
    if ($_SERVER['REQUEST_METHOD'] === 'POST') {
        $body = file_get_contents('php://input') ?: '';
        $json = json_decode($body, true);
        if (!is_array($json)) { throw new RuntimeException('Invalid JSON'); }

        $current = ensure_default_config();
        $allowed = [
            'pollIntervalMs','categories','quote','minTurnover24hUSDT',
            'minChange24hPctLong','minChange60sPctLong','minChange24hPctShort','minChange60sPctShort',
            'enableShorts','riskPerTradePct','maxConcurrentTrades','takeProfitPct','stopLossPct','trailingStopPct',
            'leverage','startingEquityUSDT','maxHistoryPoints',
            'watchlistTopN','observeWindowMs','observeMinSamples','minScoreLong','minScoreShort','cooldownMs',
            'breakoutLookbackPoints','wR60','wR180','wZ','wSlope',
            'fixedPositionUSDT',
            'timeStopMs','timeStopMinGainPct','breakevenTriggerPct','breakevenBufferPct',
            'maxPerCategory','memeKeywords','maxMemePositions',
            // leveraged tokens
            'onlyLeveragedTokens','ltPatterns'
        ];
        foreach ($json as $k => $v) {
            if (in_array($k, $allowed, true)) {
                $current[$k] = $v;
            }
        }
        write_json('config.json', $current);
        echo json_encode(['ok' => true, 'config' => $current]);
        exit;
    }

    $config = ensure_default_config();
    echo json_encode(['ok' => true, 'config' => $config]);
} catch (Throwable $e) {
    http_response_code(500);
    echo json_encode(['ok' => false, 'error' => $e->getMessage()]);
} 