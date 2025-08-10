/* global d3 */

const state = {
  width: 0,
  height: 0,
  svg: null,
  nodes: [],
  sim: null,
  color: d3.scaleLinear().domain([-10, 0, 10]).range(["#ef4444", "#f3f4f6", "#10b981"]).clamp(true),
  size: d3.scaleSqrt().domain([0, 15]).range([10, 90]).clamp(true),
  pollInterval: 5000,
};

function N(v) { const n = Number(v); return Number.isFinite(n) ? n : 0; }

function rand01FromString(str) {
  // Deterministic 0..1 pseudo-random from string (FNV-1a inspired)
  let h = 2166136261;
  for (let i = 0; i < str.length; i++) {
    h ^= str.charCodeAt(i);
    h = Math.imul(h, 16777619);
  }
  return ((h >>> 0) / 4294967295);
}

function initChart() {
  const container = document.getElementById('bubble-chart');
  state.width = container.clientWidth;
  state.height = Math.max(380, Math.round(window.innerHeight * 0.55));

  state.svg = d3.select('#bubble-chart')
    .append('svg')
    .attr('width', state.width)
    .attr('height', state.height);

  state.sim = d3.forceSimulation()
    .force('charge', d3.forceManyBody().strength(0.5))
    .force('center', d3.forceCenter(state.width / 2, state.height / 2))
    .force('collision', d3.forceCollide().radius(d => d.r + 3).strength(0.9));
}

function formatPct(v) {
  v = N(v);
  const s = (v >= 0 ? '+' : '') + v.toFixed(2) + '%';
  return s;
}

function transformTickersToNodes(tickers, cfg) {
  const isLT = !!(cfg && cfg.onlyLeveragedTokens);
  const base = [...(tickers || [])]
    .filter(t => t && t.symbol && t.symbol.endsWith('USDT'))
    .filter(t => isLT ? true : N(t.lastPrice));

  let top;
  if (isLT) {
    // For LTs, many tickers may report zero/empty turnover; prefer ranking by |24h %|
    top = base
      .map(t => ({...t, pct: N(t.change24hPct ?? (t.price24hPcnt ? N(t.price24hPcnt) * 100 : 0))}))
      .sort((a, b) => Math.abs(a.pct) < Math.abs(b.pct) ? 1 : -1)
      .slice(0, 180);
  } else {
    top = base
      .sort((a, b) => N(b.turnover24h) - N(a.turnover24h))
      .slice(0, 120)
      .map(t => ({...t, pct: N(t.change24hPct ?? (t.price24hPcnt ? N(t.price24hPcnt) * 100 : 0))}));
  }

  const randScale = d3.scaleLinear().domain([0, 1]).range([12, 70]);
  return top.map(t => {
    const pct = N(t.pct);
    const short = N(t.change60sPct);
    const rPct = state.size(Math.abs(pct));
    const rRand = randScale(rand01FromString(t.symbol));
    const r = Math.max(10, Math.round(0.55 * rPct + 0.45 * rRand));
    return {
      id: t.symbol,
      label: t.symbol.replace('USDT', ''),
      pct,
      short,
      last: N(t.lastPrice),
      value: Math.abs(pct),
      r,
      color: state.color(pct),
    };
  });
}

function renderBubbles(nodes) {
  state.nodes = nodes;

  const join = state.svg.selectAll('g.node').data(nodes, d => d.id);

  const enter = join.enter().append('g').attr('class', 'node').style('cursor', 'pointer');

  enter.append('circle')
    .attr('r', d => d.r)
    .attr('fill', d => d.color)
    .attr('fill-opacity', 0.9)
    .attr('stroke', '#111827')
    .attr('stroke-opacity', 0.15)
    .attr('stroke-width', 1.5)
    .on('click', (_, d) => showSymbolDetails(d));

  enter.append('text')
    .attr('text-anchor', 'middle')
    .attr('font-family', 'Inter, system-ui, sans-serif')
    .attr('font-weight', 700)
    .attr('fill', '#111827')
    .attr('font-size', d => Math.max(10, Math.min(22, d.r * 0.35)))
    .attr('dy', d => (d.r > 26 ? -2 : 3))
    .text(d => d.label);

  enter.append('text')
    .attr('class', 'pct')
    .attr('text-anchor', 'middle')
    .attr('font-family', 'Inter, system-ui, sans-serif')
    .attr('font-weight', 600)
    .attr('fill', '#1f2937')
    .attr('font-size', d => Math.max(9, Math.min(16, d.r * 0.28)))
    .attr('dy', d => (d.r > 26 ? 16 : 15))
    .text(d => formatPct(d.pct));

  const all = enter.merge(join);

  all.select('circle').transition().duration(600)
    .attr('r', d => d.r)
    .attr('fill', d => d.color);

  all.select('text').transition().duration(600)
    .attr('font-size', d => Math.max(10, Math.min(22, d.r * 0.35)));

  all.select('text.pct').transition().duration(600)
    .text(d => formatPct(d.pct))
    .attr('font-size', d => Math.max(9, Math.min(16, d.r * 0.28)));

  join.exit().remove();

  state.sim.nodes(nodes).on('tick', () => {
    state.svg.selectAll('g.node')
      .attr('transform', d => `translate(${d.x = Math.max(d.r, Math.min(state.width - d.r, d.x || state.width/2))}, ${d.y = Math.max(d.r, Math.min(state.height - d.r, d.y || state.height/2))})`);
  });
  state.sim.alpha(0.7).restart();
}

function showSymbolDetails(d) {
  alert(`${d.label}\nPrice: ${d.last}\n24h: ${formatPct(d.pct)}\n60s: ${formatPct(d.short)}`);
}

async function fetchSnapshot() {
  const res = await fetch('/api/run.php', { cache: 'no-store' });
  if (!res.ok) throw new Error('Failed to fetch snapshot');
  const data = await res.json();
  return data;
}

async function fetchReport() {
  const res = await fetch('/api/report.php', { cache: 'no-store' });
  if (!res.ok) throw new Error('Failed to fetch report');
  return await res.json();
}

function renderReportChart(rep) {
  const container = document.getElementById('report-chart');
  const width = container.clientWidth;
  const height = container.clientHeight || 300;

  d3.select('#report-chart').selectAll('*').remove();
  const margin = { top: 16, right: 24, bottom: 26, left: 56 };
  const svg = d3.select('#report-chart').append('svg').attr('width', width).attr('height', height);
  const innerW = width - margin.left - margin.right;
  const innerH = height - margin.top - margin.bottom;
  const g = svg.append('g').attr('transform', `translate(${margin.left},${margin.top})`);

  const data = rep.equitySeries || [];
  const x = d3.scalePoint().domain(data.map(d => d.date)).range([0, innerW]).padding(0.5);
  const y = d3.scaleLinear().domain([
    Math.min(rep.maxLossUSDT || 0, d3.min(data, d => d.equityUSDT) || rep.startEquityUSDT),
    Math.max(rep.profitTargetUSDT || 0, d3.max(data, d => d.equityUSDT) || rep.startEquityUSDT)
  ]).nice().range([innerH, 0]);

  const line = d3.line().x(d => x(d.date)).y(d => y(d.equityUSDT)).curve(d3.curveMonotoneX);

  // Guides
  g.append('line')
    .attr('x1', 0).attr('x2', innerW)
    .attr('y1', y(rep.profitTargetUSDT)).attr('y2', y(rep.profitTargetUSDT))
    .attr('stroke', '#22c55e').attr('stroke-dasharray', '4,4').attr('opacity', 0.7);
  g.append('line')
    .attr('x1', 0).attr('x2', innerW)
    .attr('y1', y(rep.maxLossUSDT)).attr('y2', y(rep.maxLossUSDT))
    .attr('stroke', '#ef4444').attr('stroke-dasharray', '4,4').attr('opacity', 0.7);

  // Equity line
  g.append('path')
    .datum(data)
    .attr('fill', 'none')
    .attr('stroke', '#9ca3af')
    .attr('stroke-width', 2)
    .attr('d', line);

  // Dots
  g.selectAll('circle.dot')
    .data(data)
    .enter()
    .append('circle')
    .attr('class', 'dot')
    .attr('r', 3)
    .attr('cx', d => x(d.date))
    .attr('cy', d => y(d.equityUSDT))
    .attr('fill', '#e5e7eb');

  // Axes
  g.append('g')
    .attr('transform', `translate(0,${innerH})`)
    .call(d3.axisBottom(x))
    .call(g => g.selectAll('text').attr('fill', '#9ca3af').attr('font-size', 11))
    .call(g => g.selectAll('path,line').attr('stroke', 'rgba(255,255,255,0.1)'));
  g.append('g')
    .call(d3.axisLeft(y).ticks(6).tickFormat(d => d3.format('$,.0f')(d)))
    .call(g => g.selectAll('text').attr('fill', '#9ca3af').attr('font-size', 11))
    .call(g => g.selectAll('path,line').attr('stroke', 'rgba(255,255,255,0.1)'));

  // Legend text
  const legend = document.getElementById('report-legend');
  legend.textContent = `Profit Target: ${d3.format('$,.0f')(rep.profitTargetUSDT)}  •  Max Loss Limit: ${d3.format('$,.0f')(rep.maxLossUSDT)}  •  Start Equity: ${d3.format('$,.0f')(rep.startEquityUSDT)}`;
}

function renderReportTable(rep) {
  const rows = rep.daily || [];
  const avg = rep.average || {};
  const el = document.getElementById('report-table');
  const fmt = d3.format('$,.2f');

  const head = `<table><thead><tr>
    <th>Date</th>
    <th class="num">Net P&L</th>
    <th class="num">P&L High</th>
    <th class="num">P&L Low</th>
    <th class="num">Total Trades</th>
    <th class="num">Win %</th>
    <th class="num">Avg. Winning Trade</th>
    <th class="num">Avg. Losing Trade</th>
    <th class="num">Max. Consec. Wins</th>
  </tr></thead><tbody>`;

  const body = rows.map(r => `<tr>
    <td>${r.date}</td>
    <td class="num ${r.netPnlUSDT>=0?'pnl-positive':'pnl-negative'}">${fmt(r.netPnlUSDT)}</td>
    <td class="num">${fmt(r.pnlHighUSDT)}</td>
    <td class="num">${fmt(r.pnlLowUSDT)}</td>
    <td class="num">${r.totalTrades}</td>
    <td class="num">${r.winRatePct.toFixed(2)}%</td>
    <td class="num">${fmt(r.avgWinTradeUSDT)}</td>
    <td class="num">${fmt(r.avgLossTradeUSDT)}</td>
    <td class="num">${r.maxConsecWins}</td>
  </tr>`).join('');

  const foot = `<tr>
    <td><strong>Average</strong></td>
    <td class="num ${avg.netPnlUSDT>=0?'pnl-positive':'pnl-negative'}"><strong>${fmt(avg.netPnlUSDT||0)}</strong></td>
    <td class="num">${fmt(avg.pnlHighUSDT||0)}</td>
    <td class="num">${fmt(avg.pnlLowUSDT||0)}</td>
    <td class="num">${avg.totalTrades||0}</td>
    <td class="num">${(avg.winRatePct||0).toFixed(2)}%</td>
    <td class="num">${fmt(avg.avgWinTradeUSDT||0)}</td>
    <td class="num">${fmt(avg.avgLossTradeUSDT||0)}</td>
    <td class="num">${avg.maxConsecWins||0}</td>
  </tr></tbody></table>`;

  el.innerHTML = head + body + foot;
}

function renderMeta(data) {
  const eq = document.getElementById('equity');
  eq.textContent = `${data.equityUSDT.toFixed(2)} USDT`;
  const st = document.getElementById('server-time');
  const dt = new Date(data.serverTimeMs);
  st.textContent = `${dt.toLocaleTimeString()}`;
  state.pollInterval = data.config?.pollIntervalMs || 5000;
  document.documentElement.style.setProperty('--poll-interval', `${state.pollInterval}ms`);

  // Leverage
  const levInput = document.getElementById('leverage-input');
  if (levInput) {
    const levVal = Number(data.config?.leverage ?? 8) || 8;
    if (!levInput.dataset._init) {
      levInput.value = String(levVal);
      levInput.dataset._init = '1';
    }
  }

  // Open notional (sum of positionUSDT)
  const openNotional = Object.values(data.positions || {}).reduce((s, p) => s + (p.positionUSDT || 0), 0);
  document.getElementById('open-notional').textContent = `${openNotional.toFixed(2)} USDT`;

  // Open Trades count
  const contracts = Object.values(data.positions || {}).reduce((s, p) => s + (p.quantity ? 1 : 0), 0);
  const contractsEl = document.getElementById('contracts-count');
  if (contractsEl) contractsEl.textContent = `${contracts}`;

  // Total Trades Qty in USD (sum of positionUSDT)
  const totalQtyUsdEl = document.getElementById('total-qty-usd');
  if (totalQtyUsdEl) totalQtyUsdEl.textContent = `$${openNotional.toFixed(2)}`;
}

function renderTodayPnl(report) {
  const today = new Date().toISOString().slice(0,10);
  const row = (report.daily || []).find(r => r.date === today);
  const pnlEl = document.getElementById('pnl-today');
  if (row) {
    pnlEl.textContent = `${row.netPnlUSDT >= 0 ? '+' : ''}${row.netPnlUSDT.toFixed(2)} USDT`;
    pnlEl.classList.toggle('pnl-positive', row.netPnlUSDT >= 0);
    pnlEl.classList.toggle('pnl-negative', row.netPnlUSDT < 0);
  } else {
    pnlEl.textContent = '0.00 USDT';
    pnlEl.classList.remove('pnl-positive','pnl-negative');
  }
}

function renderPositionsTable(data) {
  const el = document.getElementById('positions-table');
  if (!el) return;
  const pos = Object.values(data.positions || {});
  pos.sort((a, b) => b.openTimeMs - a.openTimeMs);
  if (pos.length === 0) {
    el.innerHTML = '<div class="muted">No open positions</div>';
    return;
  }
  const head = `<table><thead><tr>
    <th>Symbol</th>
    <th>Side</th>
    <th class="num">Leverage</th>
    <th class="num">Entry</th>
    <th class="num">Price</th>
    <th class="num">Unrealized %</th>
    <th class="num">Open Profit</th>
    <th>Opened</th>
  </tr></thead><tbody>`;
  const body = pos.map(p => {
    const unrealPct = p.unrealizedPct || 0;
    const signCls = unrealPct >= 0 ? 'pnl-positive' : 'pnl-negative';
    const openProfit = (p.positionUSDT || 0) * (unrealPct / 100.0);
    const opened = p.openTimeMs ? new Date(p.openTimeMs).toLocaleString() : '';
    const lastPrice = (data.tickers || []).find(t => t.symbol === p.symbol)?.lastPrice ?? p.entryPrice;
    return `<tr>
      <td>${p.symbol}</td>
      <td>${p.side}</td>
      <td class="num">${p.leverage || (data.config?.leverage || 1)}x</td>
      <td class="num">${(p.entryPrice||0).toFixed(6)}</td>
      <td class="num">${(lastPrice||0).toFixed(6)}</td>
      <td class="num ${signCls}">${unrealPct.toFixed(2)}%</td>
      <td class="num ${signCls}">${d3.format('$,.2f')(openProfit)}</td>
      <td>${opened}</td>
    </tr>`;
  }).join('');
  el.innerHTML = head + body + '</tbody></table>';
}

// keep compact card renderer deprecated
function renderPositions(_) { /* replaced by table view */ }

// Render Watchlist (top scores)
function renderWatchlist(data) {
  try {
    const box = document.getElementById('watchlist-table');
    if (!box) return;
    const isLT = !!(data.config && data.config.onlyLeveragedTokens);
    const rowsRaw = (data.tickers || []).map(t => ({ symbol: t.symbol, pct: N(t.change24hPct ?? (t.price24hPcnt ? N(t.price24hPcnt) * 100 : 0)), r60: N(t.change60sPct), r180: N(t.change180sPct), turnover: N(t.turnover24h), last: N(t.lastPrice) }));
    let rows;
    if (isLT) {
      rows = rowsRaw.sort((a,b) => Math.abs(b.pct) - Math.abs(a.pct)).slice(0, 30);
    } else {
      rows = rowsRaw.sort((a,b) => (b.turnover) - (a.turnover)).slice(0, 30);
    }
    const head = `<table><thead><tr>
      <th>Symbol</th>
      <th class="num">Score</th>
      <th class="num">R60</th>
      <th class="num">R180</th>
      <th class="num">24h %</th>
      <th class="num">Turnover</th>
      <th class="num">Price</th>
    </tr></thead><tbody>`;

    const body = rows.map(r => `<tr>
      <td>${r.symbol}</td>
      <td class="num">${N(0.6*Math.max(0,r.r60) + 0.3*Math.max(0,r.r180) + 0.4*Math.max(0, Math.abs(r.r60 - r.r180))).toFixed(2)}</td>
      <td class="num ${r.r60>=0?'pnl-positive':'pnl-negative'}">${r.r60.toFixed(2)}%</td>
      <td class="num ${r.r180>=0?'pnl-positive':'pnl-negative'}">${r.r180.toFixed(2)}%</td>
      <td class="num ${r.pct>=0?'pnl-positive':'pnl-negative'}">${r.pct.toFixed(2)}%</td>
      <td class="num">${r.turnover.toLocaleString(undefined,{maximumFractionDigits:0})}</td>
      <td class="num">${r.last}</td>
    </tr>`).join('');

    box.innerHTML = head + body + '</tbody></table>';

    const legend = document.getElementById('watchlist-legend');
    if (legend) legend.textContent = isLT ? 'Ranking by |24h %| (LT)' : 'Ranking by 24h turnover';
  } catch (e) { console.error(e); showToast('Watchlist render error'); }
}

// Render Closed Trades table
function renderClosedTable(data) {
  const el = document.getElementById('closed-table');
  if (!el) return;
  const closed = (data.trades?.closed || []).slice(-100).reverse();
  const fmt = d3.format('$,.2f');

  if (closed.length === 0) {
    el.innerHTML = '<div class="muted" style="padding:12px;">No closed trades yet</div>';
    return;
  }

  const head = `<table><thead><tr>
    <th>Time</th>
    <th>Symbol</th>
    <th>Side</th>
    <th class="num">Entry</th>
    <th class="num">Exit</th>
    <th class="num">PNL %</th>
    <th class="num">PNL USDT</th>
    <th>Reason</th>
  </tr></thead><tbody>`;

  const body = closed.map(t => {
    const dt = t.exitTimeMs ? new Date(t.exitTimeMs) : new Date();
    const pct = t.pnlPct || 0;
    const signCls = pct >= 0 ? 'pnl-positive' : 'pnl-negative';
    return `<tr>
      <td>${dt.toLocaleString()}</td>
      <td>${t.symbol}</td>
      <td>${t.side}</td>
      <td class="num">${(t.entryPrice||0).toFixed(6)}</td>
      <td class="num">${(t.exitPrice||0).toFixed(6)}</td>
      <td class="num ${signCls}">${pct.toFixed(2)}%</td>
      <td class="num ${signCls}">${fmt(t.pnlUSDT||0)}</td>
      <td>${t.closeReason||''}</td>
    </tr>`;
  }).join('');

  el.innerHTML = head + body + '</tbody></table>';
}

// override old vertical closed renderer by doing nothing
function renderClosed(_) { /* deprecated in table view */ }

function renderSettings(data) {
  const cfg = data.config || {};
  const box = document.getElementById('settings');
  const kv = [
    ['Quote', cfg.quote],
    ['Min 24h turnover', (cfg.minTurnover24hUSDT||0).toLocaleString()],
    ['24h Long threshold', `${cfg.minChange24hPctLong}%`],
    ['60s Long threshold', `${cfg.minChange60sPctLong}%`],
    ['TP / SL / Trail', `${cfg.takeProfitPct}% / ${cfg.stopLossPct}% / ${cfg.trailingStopPct}%`],
    ['Leverage', `${cfg.leverage || 1}x`],
    ['Max concurrent', cfg.maxConcurrentTrades],
    ['Shorts enabled', cfg.enableShorts ? 'Yes' : 'No'],
  ];
  box.innerHTML = kv.map(([k, v]) => `<div class="row small"><span>${k}</span><span>${v}</span></div>`).join('');
}

function populateRiskInputs(cfg) {
  const sl = document.getElementById('sl-input');
  const tp = document.getElementById('tp-input');
  const tr = document.getElementById('trail-input');
  const lt = document.getElementById('lt-only');
  if (sl && tp && tr && cfg) {
    sl.value = (cfg.stopLossPct ?? 0).toString();
    tp.value = (cfg.takeProfitPct ?? 0).toString();
    tr.value = (cfg.trailingStopPct ?? 0).toString();
  }
  if (lt && cfg && typeof cfg.onlyLeveragedTokens !== 'undefined') {
    lt.checked = !!cfg.onlyLeveragedTokens;
  }
}

async function tick() {
  try {
    const data = await fetchSnapshot();
    renderMeta(data);
    populateRiskInputs(data.config);
    renderPositionsTable(data);
    renderClosedTable(data);
    renderWatchlist(data);

    const nodes = transformTickersToNodes(data.tickers || [], data.config);
    renderBubbles(nodes);

    window.__lastTickers = data.tickers || [];
    renderTopGainers(window.__lastTickers);

    const report = await fetchReport();
    if (report?.ok) {
      renderReportChart(report);
      renderReportTable(report);
      renderTodayPnl(report);
    }
  } catch (e) {
    console.error(e);
    showToast('Render error: ' + (e?.message || e));
  } finally {
    setTimeout(tick, state.pollInterval);
  }
}

function init() {
  initChart();
  tick();
  window.addEventListener('resize', () => {
    const container = document.getElementById('bubble-chart');
    const w = container.clientWidth;
    const h = Math.max(380, Math.round(window.innerHeight * 0.55));
    state.svg.attr('width', w).attr('height', h);
    state.width = w; state.height = h;
    state.sim.force('center', d3.forceCenter(w/2, h/2));
    state.sim.alpha(0.5).restart();
  });
}

function showToast(message) {
  let el = document.getElementById('toast');
  if (!el) {
    el = document.createElement('div');
    el.id = 'toast';
    el.className = 'toast';
    document.body.appendChild(el);
  }
  el.textContent = message;
  el.classList.add('show');
  setTimeout(() => el.classList.remove('show'), 1800);
}

document.addEventListener('DOMContentLoaded', () => {
  const btn = document.getElementById('reset-btn');
  if (btn) {
    btn.addEventListener('click', async () => {
      if (!confirm('Reset everything? This will delete all trades and restart the simulation.')) return;
      try {
        const res = await fetch('/api/reset.php', { method: 'POST' });
        const json = await res.json();
        if (!json.ok) throw new Error(json.error || 'Reset failed');
        setTimeout(() => window.location.reload(), 400);
      } catch (e) {
        alert('Reset failed: ' + e.message);
      }
    });
  }

  const setBtn = document.getElementById('set-position');
  const input = document.getElementById('position-usd');
  if (setBtn && input) {
    setBtn.addEventListener('click', async () => {
      const v = parseFloat(input.value);
      if (!isFinite(v) || v < 5) { showToast('Enter a valid amount (>= 5 USD)'); return; }
      try {
        const res = await fetch('/api/config.php', {
          method: 'POST',
          headers: { 'Content-Type': 'application/json' },
          body: JSON.stringify({ fixedPositionUSDT: v })
        });
        const json = await res.json();
        if (!json.ok) throw new Error(json.error || 'Failed to set');
        showToast(`Position size set to $${v.toFixed(2)}`);
      } catch (e) {
        showToast('Failed: ' + e.message);
      }
    });
  }

  const setRiskBtn = document.getElementById('set-risk');
  const slInput = document.getElementById('sl-input');
  const tpInput = document.getElementById('tp-input');
  const trailInput = document.getElementById('trail-input');
  if (setRiskBtn) {
    setRiskBtn.addEventListener('click', async () => {
      const payload = {};
      const sl = parseFloat(slInput.value);
      const tp = parseFloat(tpInput.value);
      const tr = parseFloat(trailInput.value);
      if (isFinite(sl) && sl >= 0) payload.stopLossPct = sl;
      if (isFinite(tp) && tp >= 0) payload.takeProfitPct = tp;
      if (isFinite(tr) && tr >= 0) payload.trailingStopPct = tr;
      if (Object.keys(payload).length === 0) { showToast('Nothing to update'); return; }
      try {
        const res = await fetch('/api/config.php', {
          method: 'POST', headers: { 'Content-Type': 'application/json' },
          body: JSON.stringify(payload)
        });
        const json = await res.json();
        if (!json.ok) throw new Error(json.error || 'Failed to set');
        populateRiskInputs(json.config);
        const s = json.config;
        showToast(`Risk updated: SL ${s.stopLossPct}% • TP ${s.takeProfitPct}% • Trail ${s.trailingStopPct}%`);
      } catch (e) { showToast('Failed: ' + e.message); }
    });
  }

  const ltCb = document.getElementById('lt-only');
  if (ltCb) {
    ltCb.addEventListener('change', async () => {
      const v = !!ltCb.checked;
      try {
        const res = await fetch('/api/config.php', {
          method: 'POST', headers: { 'Content-Type': 'application/json' },
          body: JSON.stringify({ onlyLeveragedTokens: v })
        });
        const json = await res.json();
        if (!json.ok) throw new Error(json.error || 'Failed to set');
        // Reflect authoritative value from server
        ltCb.checked = !!json.config.onlyLeveragedTokens;
        showToast(`LT only: ${ltCb.checked ? 'ON' : 'OFF'}`);
        // Quick refresh so filters apply
        setTimeout(() => window.location.reload(), 300);
      } catch (e) {
        // Revert visual state on error
        ltCb.checked = !v;
        showToast('Failed: ' + e.message);
      }
    });
  }

  const levBtn = document.getElementById('set-leverage');
  const levInput = document.getElementById('leverage-input');
  if (levBtn && levInput) {
    levBtn.addEventListener('click', async () => {
      const v = parseInt(levInput.value, 10);
      if (!Number.isFinite(v) || v < 1 || v > 100) { showToast('Enter a valid leverage (1-100)'); return; }
      try {
        const res = await fetch('/api/config.php', {
          method: 'POST', headers: { 'Content-Type': 'application/json' },
          body: JSON.stringify({ leverage: v })
        });
        const json = await res.json();
        if (!json.ok) throw new Error(json.error || 'Failed to set');
        levInput.value = String(json.config.leverage || v);
        showToast(`Leverage set to ${levInput.value}x`);
      } catch (e) { showToast('Failed: ' + e.message); }
    });
  }
});

document.addEventListener('DOMContentLoaded', init); 

// Draw Top Gainers bar chart
function renderTopGainers(tickers) {
  const container = document.getElementById('gainers-chart');
  const width = container.clientWidth;
  const height = container.clientHeight || 320;

  // Prepare data: keep only positive 24h % and sort desc
  const rows = tickers
    .map(t => ({ symbol: t.symbol, pct: N(t.change24hPct ?? (t.price24hPcnt ? N(t.price24hPcnt) * 100 : 0)) }))
    .filter(r => isFinite(r.pct))
    .sort((a, b) => b.pct - a.pct)
    .slice(0, 25);

  // Clear and create SVG
  d3.select('#gainers-chart').selectAll('*').remove();
  const margin = { top: 8, right: 16, bottom: 28, left: 68 };
  const svg = d3.select('#gainers-chart')
    .append('svg')
    .attr('width', width)
    .attr('height', height);

  const innerW = width - margin.left - margin.right;
  const innerH = height - margin.top - margin.bottom;
  const g = svg.append('g').attr('transform', `translate(${margin.left},${margin.top})`);

  const x = d3.scaleLinear()
    .domain([0, Math.max(5, d3.max(rows, d => d.pct) || 0)])
    .range([0, innerW])
    .nice();

  const y = d3.scaleBand()
    .domain(rows.map(d => d.symbol.replace('USDT','')))
    .range([0, innerH])
    .padding(0.18);

  // Axes
  const xAxis = d3.axisBottom(x).ticks(6).tickFormat(d => `${d}%`);
  const yAxis = d3.axisLeft(y).tickSize(0);

  g.append('g')
    .attr('transform', `translate(0,${innerH})`)
    .attr('class', 'x-axis')
    .call(xAxis)
    .call(g => g.selectAll('text').attr('fill', '#9ca3af').attr('font-size', 11))
    .call(g => g.selectAll('path,line').attr('stroke', 'rgba(255,255,255,0.1)'));

  g.append('g')
    .attr('class', 'y-axis')
    .call(yAxis)
    .call(g => g.selectAll('text').attr('fill', '#e5e7eb').attr('font-size', 11))
    .call(g => g.selectAll('path,line').attr('stroke', 'rgba(255,255,255,0.1)'));

  // Bars
  g.selectAll('rect.bar')
    .data(rows)
    .enter()
    .append('rect')
    .attr('class', 'bar')
    .attr('x', 0)
    .attr('y', d => y(d.symbol.replace('USDT','')))
    .attr('height', y.bandwidth())
    .attr('width', d => x(Math.max(0, d.pct)))
    .attr('fill', '#22c55e')
    .attr('fill-opacity', 0.85)
    .attr('rx', 4);

  // Value labels
  g.selectAll('text.value')
    .data(rows)
    .enter()
    .append('text')
    .attr('class', 'value')
    .attr('x', d => x(Math.max(0, d.pct)) + 6)
    .attr('y', d => (y(d.symbol.replace('USDT','')) || 0) + y.bandwidth()/2 + 4)
    .attr('fill', '#9ca3af')
    .attr('font-size', 11)
    .text(d => `+${d.pct.toFixed(2)}%`);
}

// Adjust on resize
window.addEventListener('resize', () => {
  const svg = d3.select('#gainers-chart svg');
  if (!svg.empty()) {
    // Re-render on next tick with latest data if available
    if (window.__lastTickers) {
      renderTopGainers(window.__lastTickers);
    }
  }
}); 