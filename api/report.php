<?php

declare(strict_types=1);

require_once __DIR__ . '/common.php';

header('Content-Type: application/json');
header('Cache-Control: no-cache, no-store, must-revalidate');

try {
    $config = ensure_default_config();
    $state = read_state();
    $trades = read_trades();

    $startEquity = (float) ($config['startingEquityUSDT'] ?? 10000.0);
    $profitTargetPct = (float) ($config['profitTargetPct'] ?? 6.0); // of start equity
    $maxLossPct = (float) ($config['maxLossPct'] ?? 3.0); // of start equity

    $closed = $trades['closed'] ?? [];

    // Group closed trades by calendar day (local server time)
    $byDay = [];
    foreach ($closed as $t) {
        $ms = (int) ($t['exitTimeMs'] ?? $t['openTimeMs'] ?? now_ms());
        $day = date('Y-m-d', (int) floor($ms / 1000));
        if (!isset($byDay[$day])) {
            $byDay[$day] = [
                'date' => $day,
                'trades' => [],
            ];
        }
        $byDay[$day]['trades'][] = $t;
    }
    ksort($byDay);

    // Build daily metrics and equity curve
    $rows = [];
    $equitySeries = [];
    $equity = $startEquity;

    foreach ($byDay as $day => $bucket) {
        $list = $bucket['trades'];
        $net = 0.0; $high = -INF; $low = INF;
        $wins = 0; $losses = 0; $sumWin = 0.0; $sumLoss = 0.0;
        $durations = [];
        $maxConsecWins = 0; $currentStreak = 0;

        foreach ($list as $t) {
            $pnl = (float) ($t['pnlUSDT'] ?? 0.0);
            $net += $pnl;
            $high = max($high, $pnl);
            $low = min($low, $pnl);
            $dur = 0;
            if (isset($t['exitTimeMs']) && isset($t['openTimeMs'])) {
                $dur = max(0, (int)$t['exitTimeMs'] - (int)$t['openTimeMs']);
            }
            $durations[] = $dur;
            if ($pnl >= 0) { $wins++; $sumWin += $pnl; $currentStreak++; } else { $losses++; $sumLoss += $pnl; $currentStreak = 0; }
            $maxConsecWins = max($maxConsecWins, $currentStreak);
        }
        if ($high === -INF) { $high = 0.0; }
        if ($low === INF) { $low = 0.0; }

        $numTrades = count($list);
        $avgWinTrade = $wins > 0 ? $sumWin / $wins : 0.0;
        $avgLossTrade = $losses > 0 ? $sumLoss / $losses : 0.0;
        $winRate = $numTrades > 0 ? ($wins / $numTrades) * 100.0 : 0.0;
        $avgDurationMs = count($durations) > 0 ? (int) array_sum($durations) / count($durations) : 0;

        $equity += $net;
        $rows[] = [
            'date' => $day,
            'netPnlUSDT' => $net,
            'pnlHighUSDT' => $high,
            'pnlLowUSDT' => $low,
            'totalTrades' => $numTrades,
            'wins' => $wins,
            'losses' => $losses,
            'winRatePct' => $winRate,
            'avgWinTradeUSDT' => $avgWinTrade,
            'avgLossTradeUSDT' => $avgLossTrade,
            'maxConsecWins' => $maxConsecWins,
            'avgDurationMs' => $avgDurationMs,
            'equityUSDT' => $equity,
        ];
        $equitySeries[] = [ 'date' => $day, 'equityUSDT' => $equity ];
    }

    // Aggregates (Average row)
    $agg = [
        'netPnlUSDT' => 0.0,
        'pnlHighUSDT' => 0.0,
        'pnlLowUSDT' => 0.0,
        'totalTrades' => 0,
        'wins' => 0,
        'losses' => 0,
        'winRatePct' => 0.0,
        'avgWinTradeUSDT' => 0.0,
        'avgLossTradeUSDT' => 0.0,
        'maxConsecWins' => 0,
        'avgDurationMs' => 0,
    ];
    $nDays = max(1, count($rows));
    $sumDur = 0; $sumWinRate = 0.0;

    foreach ($rows as $r) {
        $agg['netPnlUSDT'] += $r['netPnlUSDT'];
        $agg['pnlHighUSDT'] += $r['pnlHighUSDT'];
        $agg['pnlLowUSDT'] += $r['pnlLowUSDT'];
        $agg['totalTrades'] += $r['totalTrades'];
        $agg['wins'] += $r['wins'];
        $agg['losses'] += $r['losses'];
        $sumWinRate += $r['winRatePct'];
        $agg['avgWinTradeUSDT'] += $r['avgWinTradeUSDT'];
        $agg['avgLossTradeUSDT'] += $r['avgLossTradeUSDT'];
        $agg['maxConsecWins'] = max($agg['maxConsecWins'], $r['maxConsecWins']);
        $sumDur += $r['avgDurationMs'];
    }
    $agg['netPnlUSDT'] /= $nDays;
    $agg['pnlHighUSDT'] /= $nDays;
    $agg['pnlLowUSDT'] /= $nDays;
    $agg['avgWinTradeUSDT'] /= $nDays;
    $agg['avgLossTradeUSDT'] /= $nDays;
    $agg['winRatePct'] = $nDays > 0 ? ($sumWinRate / $nDays) : 0.0;
    $agg['avgDurationMs'] = $nDays > 0 ? (int) ($sumDur / $nDays) : 0;

    // Lines for chart
    $profitTargetUSDT = $startEquity * (1.0 + $profitTargetPct / 100.0);
    $maxLossUSDT = $startEquity * (1.0 - $maxLossPct / 100.0);

    echo json_encode([
        'ok' => true,
        'startEquityUSDT' => $startEquity,
        'profitTargetPct' => $profitTargetPct,
        'maxLossPct' => $maxLossPct,
        'profitTargetUSDT' => $profitTargetUSDT,
        'maxLossUSDT' => $maxLossUSDT,
        'equitySeries' => $equitySeries,
        'daily' => $rows,
        'average' => $agg,
    ]);
} catch (Throwable $e) {
    http_response_code(500);
    echo json_encode(['ok' => false, 'error' => $e->getMessage()]);
} 