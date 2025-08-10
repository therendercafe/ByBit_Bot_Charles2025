<?php

declare(strict_types=1);

require_once __DIR__ . '/common.php';

header('Content-Type: application/json');
header('Cache-Control: no-cache, no-store, must-revalidate');

try {
    $trades = read_trades();

    $sort = $_GET['sort'] ?? 'time';
    $dir = strtolower((string)($_GET['dir'] ?? 'desc')) === 'asc' ? 'asc' : 'desc';

    $keyFn = function (array $t) use ($sort) {
        return match ($sort) {
            'pnl' => (float)($t['pnlPct'] ?? 0.0),
            default => (int)($t['openTimeMs'] ?? $t['exitTimeMs'] ?? 0),
        };
    };

    foreach (['open', 'closed'] as $bucket) {
        usort($trades[$bucket], function ($a, $b) use ($keyFn, $dir) {
            $ka = $keyFn($a); $kb = $keyFn($b);
            $cmp = $ka <=> $kb;
            return $dir === 'asc' ? $cmp : -$cmp;
        });
    }

    echo json_encode(['ok' => true, 'trades' => $trades]);
} catch (Throwable $e) {
    http_response_code(500);
    echo json_encode(['ok' => false, 'error' => $e->getMessage()]);
} 