<?php

declare(strict_types=1);

require_once __DIR__ . '/common.php';

header('Content-Type: application/json');
header('Cache-Control: no-cache, no-store, must-revalidate');

try {
    if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
        http_response_code(405);
        echo json_encode(['ok' => false, 'error' => 'Use POST']);
        exit;
    }

    $config = ensure_default_config();

    // Remove files if exist
    @unlink(storage_path('state.json'));
    @unlink(storage_path('trades.json'));

    // Recreate clean state and trades
    $state = [
        'equityUSDT' => (float) ($config['startingEquityUSDT'] ?? 10000.0),
        'positions' => [],
        'history' => [],
        'lastRunMs' => 0,
        'cooldowns' => [],
        'watchlist' => []
    ];
    $trades = [ 'open' => [], 'closed' => [] ];

    save_state($state);
    save_trades($trades);

    echo json_encode(['ok' => true, 'message' => 'State reset complete']);
} catch (Throwable $e) {
    http_response_code(500);
    echo json_encode(['ok' => false, 'error' => $e->getMessage()]);
} 