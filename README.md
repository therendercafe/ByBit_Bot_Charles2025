# GPT-5 Crypto Bubbles Bot (Local PHP + JS)

Paper-trading bot that visualizes fast-rising/falling coins (Bybit 24h tickers) with a bubble chart and simulates trades based on momentum.

## Run locally

- Start PHP dev server at project root and serve the `public/` directory:

```bash
php -S 0.0.0.0:8000 -t public
```

- Open `http://localhost:8000` in your browser

## Endpoints

- `GET /api/run.php` — fetch Bybit tickers, update strategy state, and return snapshot
- `GET /api/trades.php` — list open/closed trades
- `GET /api/config.php` — read config
- `POST /api/config.php` — update config (JSON body)

## Config (storage/config.json)

- `quote`: Quote currency (e.g. `USDT`)
- `categories`: `spot`, `linear`
- `minTurnover24hUSDT`: liquidity filter
- `minChange24hPctLong` / `minChange60sPctLong`: entry thresholds for longs
- `minChange24hPctShort` / `minChange60sPctShort`: thresholds for shorts
- `enableShorts`: enable short trades (default false)
- `takeProfitPct` / `stopLossPct` / `trailingStopPct`
- `riskPerTradePct`: equity risk per trade (used to size position notionals)
- `maxConcurrentTrades`: max simultaneous positions

## Notes

- Data is cached only in-memory via periodic polling and `storage/` JSON files
- Strategy is simplistic momentum + 24h change; tune thresholds for your risk
- This is paper trading, not financial advice 