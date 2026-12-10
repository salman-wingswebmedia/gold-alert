(function () {
  const Api = window.AurumApi;
  const User = window.APP_USER || { role: 'staff', name: 'Staff' };
  const isAdmin = User.role === 'admin';

  let currentView = 'overview';
  let cachedOverview = null;
  let dealFilters = {
    q: '', source_id: '', carat: '', confidence: '', workflow: '',
    min_profit: '', hide_plated: '0', sort: 'profit_desc'
  };
  let reviewTab = 'manual_review';
  let pricingHours = 168;
  let autoTimer = null;

  const esc = (v) => String(v ?? '').replace(/[&<>"']/g, (c) => ({
    '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;'
  }[c]));

  const gbp = (v) => v === null || v === undefined || isNaN(Number(v))
    ? '—'
    : '£' + Number(v).toLocaleString('en-GB', { minimumFractionDigits: 2, maximumFractionDigits: 2 });

  const num = (v, d = 2) => v === null || v === undefined || isNaN(Number(v))
    ? '—'
    : Number(v).toLocaleString('en-GB', { minimumFractionDigits: d, maximumFractionDigits: d });

  function toast(msg, type = 'success') {
    const stack = document.getElementById('toast-stack');
    const el = document.createElement('div');
    el.className = 'toast toast-' + type;
    el.textContent = msg;
    stack.appendChild(el);
    setTimeout(() => el.remove(), 4200);
  }

  function openModal(title, html) {
    document.getElementById('modal-title').textContent = title;
    document.getElementById('modal-body').innerHTML = html;
    document.getElementById('modal-backdrop').classList.remove('hidden');
  }

  function closeModal() {
    document.getElementById('modal-backdrop').classList.add('hidden');
    document.getElementById('modal-body').innerHTML = '';
  }

  function confidenceBadge(status, score) {
    const map = {
      explicit: ['badge-green', 'EXPLICIT'],
      parsed: ['badge-blue', 'PARSED'],
      ai_inferred: ['badge-gold', 'AI INFERRED'],
      manual_review: ['badge-amber', 'MANUAL REVIEW'],
    };
    const [cls, label] = map[status] || ['badge-slate', String(status || '').toUpperCase()];
    return `<span class="badge ${cls}">${label}${score ? ` (${score}%)` : ''}</span>`;
  }

  function workflowBadge(wf) {
    const map = {
      new: ['badge-slate', 'New'],
      watchlist: ['badge-blue', 'Watchlist'],
      verified: ['badge-green', 'Verified'],
      purchased: ['badge-gold', 'Purchased'],
      dismissed: ['badge-red', 'Dismissed'],
    };
    const [cls, label] = map[wf] || ['badge-slate', wf];
    return `<span class="badge ${cls}">${label}</span>`;
  }

  function renderTicker(rate) {
    if (!rate) return;
    const bar = document.getElementById('rate-ticker-bar');
    const simBadge = rate.is_simulated
      ? `<span class="badge badge-amber">${esc(rate.provider)}</span>`
      : `<span class="badge badge-green">${esc(rate.provider)}</span>`;
    bar.innerHTML = `
      <span>XAU: <strong class="text-gold">${gbp(rate.xau_gbp_g)}/g</strong> (${gbp(rate.xau_gbp_oz)}/oz)</span>
      <span>XAG: <strong>${gbp(rate.xag_gbp_g)}/g</strong></span>
      <span>GBP/USD: <strong>${num(rate.gbp_usd, 4)}</strong></span>
      <span>GBP/EUR: <strong>${num(rate.gbp_eur, 4)}</strong></span>
      <span>Updated: <strong>${esc(rate.rate_age_label)}</strong></span>
      ${simBadge}
    `;
  }

  function renderSvgLineChart(points, valueKey = 'xau_gbp_oz', label = 'Gold Spot (GBP/oz)') {
    if (!points || points.length < 2) {
      return '<div class="muted tiny" style="padding:24px 0">Not enough historical snapshots yet. Click Refresh Spot to record data points.</div>';
    }
    const vals = points.map((p) => Number(p[valueKey]));
    const min = Math.min(...vals);
    const max = Math.max(...vals);
    const span = (max - min) || 1;
    const w = 720, h = 210, padX = 14, padY = 18;

    const coords = points.map((p, idx) => {
      const x = padX + (idx / (points.length - 1)) * (w - padX * 2);
      const y = h - padY - ((Number(p[valueKey]) - min) / span) * (h - padY * 2);
      return [x, y, p];
    });

    const linePath = coords.map((pt, i) => (i === 0 ? 'M' : 'L') + pt[0].toFixed(1) + ',' + pt[1].toFixed(1)).join(' ');
    const areaPath = `${linePath} L${coords[coords.length - 1][0].toFixed(1)},${h - padY} L${coords[0][0].toFixed(1)},${h - padY} Z`;
    const firstTs = points[0].fetched_at || '';
    const lastTs = points[points.length - 1].fetched_at || '';

    return `
      <div class="svg-chart-wrap">
        <div class="row-wrap" style="justify-content:space-between;margin-bottom:6px">
          <span class="tiny muted">${esc(label)}</span>
          <span class="tiny">Range: <strong>${gbp(min)}</strong> – <strong>${gbp(max)}</strong></span>
        </div>
        <svg viewBox="0 0 ${w} ${h}" style="width:100%;height:auto;display:block">
          <defs>
            <linearGradient id="auGrad" x1="0" y1="0" x2="0" y2="1">
              <stop offset="0%" stop-color="#facc15" stop-opacity="0.35"/>
              <stop offset="100%" stop-color="#facc15" stop-opacity="0.01"/>
            </linearGradient>
          </defs>
          <line x1="${padX}" y1="${padY}" x2="${w - padX}" y2="${padY}" stroke="currentColor" stroke-opacity="0.08"/>
          <line x1="${padX}" y1="${h / 2}" x2="${w - padX}" y2="${h / 2}" stroke="currentColor" stroke-opacity="0.08"/>
          <line x1="${padX}" y1="${h - padY}" x2="${w - padX}" y2="${h - padY}" stroke="currentColor" stroke-opacity="0.12"/>
          <path d="${areaPath}" fill="url(#auGrad)"/>
          <path d="${linePath}" fill="none" stroke="#facc15" stroke-width="2.5" stroke-linejoin="round"/>
          <circle cx="${coords[coords.length - 1][0].toFixed(1)}" cy="${coords[coords.length - 1][1].toFixed(1)}" r="4.5" fill="#facc15"/>
        </svg>
        <div class="row-wrap tiny muted" style="justify-content:space-between">
          <span>${esc(firstTs)}</span>
          <span>${esc(lastTs)}</span>
        </div>
      </div>
    `;
  }

  async function loadView(view) {
    currentView = view;
    document.querySelectorAll('.nav-item').forEach((b) => {
      b.classList.toggle('active', b.dataset.view === view);
    });
    const titleMap = {
      overview: 'Overview Desk',
      deals: 'Live Arbitrage Deals',
      pricing: 'Dynamic Metals & FX Engine',
      review: 'Watchlist & Review Queue',
      refiners: 'Refiner Payouts & Thresholds',
      sources: 'Marketplace Sources & API Logs',
      alerts: 'Alerts & API Integrations',
      users: 'User Management, MFA & Audit',
    };
    document.getElementById('page-title').textContent = titleMap[view] || 'Dashboard';

    const area = document.getElementById('content-area');
    area.innerHTML = '<div class="card muted">Loading...</div>';

    try {
      if (view === 'overview') await renderOverview(area);
      else if (view === 'deals') await renderDeals(area);
      else if (view === 'pricing') await renderPricing(area);
      else if (view === 'review') await renderReviewQueue(area);
      else if (view === 'refiners') await renderRefiners(area);
      else if (view === 'sources') await renderSources(area);
      else if (view === 'alerts') await renderAlerts(area);
      else if (view === 'users') await renderUsers(area);
    } catch (err) {
      area.innerHTML = `<div class="alert alert-danger">${esc(err.message)}</div>`;
    }
  }

  async function renderOverview(area) {
    const data = await Api.get('dashboard/overview');
    if (!data) return;
    cachedOverview = data;
    const { rate, kpis, top_deals, history, recent_alerts, thresholds } = data;
    renderTicker(rate);

    scheduleAutoRefresh(thresholds.refresh_seconds);

    area.innerHTML = `
      <div class="stack-md">
        ${rate.status === 'fallback' || rate.error_message ? `<div class="alert alert-warning"><strong>Pricing Provider Notice:</strong> ${esc(rate.error_message || 'Running in fallback simulation mode.')}</div>` : ''}

        <div class="grid grid-4">
          <div class="card">
            <div class="stat-label">Gold (XAU) Spot</div>
            <div class="stat-value text-gold">${gbp(rate.xau_gbp_g)} <span class="tiny muted">/g</span></div>
            <div class="stat-sub">${gbp(rate.xau_gbp_oz)} / troy oz • ${esc(rate.rate_age_label)}</div>
          </div>
          <div class="card">
            <div class="stat-label">Qualifying Opportunities</div>
            <div class="stat-value text-green">${kpis.qualifying_deals}</div>
            <div class="stat-sub">Min £${thresholds.min_profit_gbp} &amp; ${thresholds.min_margin_pct}% • Total active: ${kpis.active_deals}</div>
          </div>
          <div class="card">
            <div class="stat-label">Profit Pipeline (Active)</div>
            <div class="stat-value">${gbp(kpis.pipeline_profit_gbp)}</div>
            <div class="stat-sub">Pending Manual Review: <strong>${kpis.manual_review_count}</strong></div>
          </div>
          <div class="card">
            <div class="stat-label">FX &amp; Alerts Today</div>
            <div class="stat-value">${kpis.alerts_today} <span class="tiny muted">alerts</span></div>
            <div class="stat-sub">GBP/USD ${num(rate.gbp_usd, 4)} • GBP/EUR ${num(rate.gbp_eur, 4)}</div>
          </div>
        </div>

        <div class="grid grid-6">
          ${Object.entries(rate.carats).map(([k, c]) => `
            <div class="card" style="padding:12px 14px">
              <div class="stat-label">${esc(c.label)}</div>
              <div style="font-size:18px;font-weight:700;margin-top:3px">${gbp(c.per_g)}<span class="tiny muted">/g</span></div>
              <div class="tiny muted">${gbp(c.per_oz)}/oz</div>
            </div>
          `).join('')}
        </div>

        <div class="grid grid-2">
          <div class="card">
            <div class="card-header">
              <h3 class="card-title">XAU/GBP Spot Trend</h3>
              <span class="badge ${rate.is_simulated ? 'badge-amber' : 'badge-green'}">${esc(rate.provider)}</span>
            </div>
            ${renderSvgLineChart(history, 'xau_gbp_oz', '24ct Gold per Troy Ounce (GBP)')}
          </div>

          <div class="card">
            <div class="card-header">
              <h3 class="card-title">Quick Melt &amp; Profit Estimator</h3>
              <span class="tiny muted">Uses live 24ct spot (${gbp(rate.carat_24_gbp_g)}/g)</span>
            </div>
            <form id="quick-calc-form" class="stack-sm">
              <div class="grid grid-3">
                <div class="field">
                  <label>Carat / Purity</label>
                  <select id="qc-carat">
                    <option value="9ct">9ct (375)</option>
                    <option value="14ct">14ct (585)</option>
                    <option value="18ct" selected>18ct (750)</option>
                    <option value="21ct">21ct (875)</option>
                    <option value="22ct">22ct (916)</option>
                    <option value="24ct">24ct (999)</option>
                  </select>
                </div>
                <div class="field">
                  <label>Gross Weight (g)</label>
                  <input id="qc-gross" type="number" step="0.01" value="20.00" required>
                </div>
                <div class="field">
                  <label>Stone Deduction (g)</label>
                  <input id="qc-stone" type="number" step="0.01" value="0.00">
                </div>
              </div>
              <div class="grid grid-3">
                <div class="field">
                  <label>Ask / Bid Price</label>
                  <input id="qc-ask" type="number" step="0.01" value="800.00" required>
                </div>
                <div class="field">
                  <label>Currency</label>
                  <select id="qc-curr">
                    <option value="GBP">GBP (£)</option>
                    <option value="USD">USD ($)</option>
                    <option value="EUR">EUR (€)</option>
                  </select>
                </div>
                <div class="field">
                  <label>Buyer Premium %</label>
                  <input id="qc-prem" type="number" step="0.1" value="0">
                </div>
              </div>
              <div class="row-wrap" style="justify-content:space-between;margin-top:4px">
                <button type="submit" class="btn btn-sm btn-gold">Calculate Profit</button>
                <div id="qc-output" class="tiny muted">Enter values to preview refiner payout &amp; margin.</div>
              </div>
            </form>
          </div>
        </div>

        <div class="card">
          <div class="card-header">
            <h3 class="card-title">Top Arbitrage Deals (Non-Plated)</h3>
            <button class="btn btn-xs btn-ghost" onclick="window.__nav('deals')">View All Deals &rarr;</button>
          </div>
          ${renderDealsTableHtml(top_deals, true)}
        </div>

        <div class="card">
          <div class="card-header">
            <h3 class="card-title">Recent Alert Dispatches</h3>
            <button class="btn btn-xs btn-ghost" onclick="window.__nav('alerts')">Alert History &rarr;</button>
          </div>
          <div class="table-wrap">
            <table>
              <thead><tr><th>Time</th><th>Channel</th><th>Listing</th><th>Profit</th><th>Status</th><th>Response</th></tr></thead>
              <tbody>
                ${recent_alerts.length ? recent_alerts.map((a) => `
                  <tr>
                    <td class="tiny muted">${esc(a.created_at)}</td>
                    <td><span class="badge badge-blue">${esc(a.channel.toUpperCase())}</span></td>
                    <td>${esc(a.listing_title || 'System Test')}</td>
                    <td>${a.profit_gbp_at_alert !== null ? `<strong class="text-green">${gbp(a.profit_gbp_at_alert)}</strong> (${num(a.margin_pct_at_alert, 1)}%)` : '—'}</td>
                    <td><span class="badge ${a.delivery_status === 'sent' ? 'badge-green' : a.delivery_status === 'simulated' ? 'badge-amber' : 'badge-red'}">${esc(a.delivery_status)}</span></td>
                    <td class="tiny muted">${esc((a.provider_response || '').slice(0, 70))}</td>
                  </tr>
                `).join('') : '<tr><td colspan="6" class="muted">No alerts recorded yet.</td></tr>'}
              </tbody>
            </table>
          </div>
        </div>
      </div>
    `;

    bindQuickCalc();
  }

  function bindQuickCalc() {
    const form = document.getElementById('quick-calc-form');
    if (!form) return;
    const run = async () => {
      try {
        const res = await Api.post('pricing/simulate-calc', {
          stated_carat: document.getElementById('qc-carat').value,
          gross_weight_g: document.getElementById('qc-gross').value,
          stone_deduction_g: document.getElementById('qc-stone').value,
          ask_price: document.getElementById('qc-ask').value,
          currency: document.getElementById('qc-curr').value,
          buyer_premium_pct: document.getElementById('qc-prem').value,
          shipping: document.getElementById('qc-ship') ? document.getElementById('qc-ship').value : 0,
          taxes: document.getElementById('qc-tax') ? document.getElementById('qc-tax').value : 0,
          testing_cost_gbp: document.getElementById('qc-test') ? document.getElementById('qc-test').value : 0,
        });
        const r = res.result;
        const cls = (r.estimated_profit_gbp || 0) >= 0 ? 'text-green' : 'text-red';
        document.getElementById('qc-output').innerHTML = `
          Melt: <strong>${gbp(r.melt_value_gbp)}</strong> •
          Payout (${r.refiner_payout_pct}%): <strong>${gbp(r.estimated_payout_gbp)}</strong> •
          Net Profit: <strong class="${cls}">${gbp(r.estimated_profit_gbp)} (${num(r.margin_pct, 1)}%)</strong>
        `;
      } catch (err) {
        document.getElementById('qc-output').textContent = err.message;
      }
    };
    form.addEventListener('submit', (e) => { e.preventDefault(); run(); });
    run();
  }

  function renderDealsTableHtml(deals, compact = false) {
    if (!deals || !deals.length) {
      return '<div class="muted" style="padding:18px 0">No matching listings found.</div>';
    }
    return `
      <div class="table-wrap">
        <table>
          <thead>
            <tr>
              <th>Item</th>
              <th>Source</th>
              <th class="text-right">Ask + Costs</th>
              <th>Weight &amp; Purity</th>
              <th class="text-right">Melt / Payout</th>
              <th class="text-right">Est. Profit</th>
              <th>Confidence / Flags</th>
              ${compact ? '' : '<th>Status</th>'}
              <th class="text-right">Actions</th>
            </tr>
          </thead>
          <tbody>
            ${deals.map((d) => {
              const profit = d.estimated_profit_gbp !== null ? Number(d.estimated_profit_gbp) : null;
              const pCls = profit === null ? 'muted' : (profit >= 50 ? 'text-green' : (profit > 0 ? 'text-gold' : 'text-red'));
              const thumb = d.image_url ? esc(d.image_url) : 'assets/img/gold-scrap.svg';
              const nativeNote = d.native_currency !== 'GBP'
                ? `<div class="tiny muted">${esc(d.native_currency)} ${num(d.ask_price_native, 2)}</div>`
                : '';
              const flags = [];
              if (Number(d.is_plated_suspect) === 1) flags.push('<span class="badge badge-red">PLATED RISK</span>');
              if (Number(d.has_non_gold_components) === 1) flags.push('<span class="badge badge-amber">STONES/MECH</span>');
              if (Number(d.is_manually_overridden) === 1) flags.push('<span class="badge badge-blue">VERIFIED</span>');

              return `
                <tr>
                  <td style="min-width:250px">
                    <div class="row-wrap" style="flex-wrap:nowrap">
                      <img src="${thumb}" class="thumb" alt="">
                      <div>
                        <div style="font-weight:600;line-height:1.3">${esc(d.title)}</div>
                        <div class="tiny muted">
                          ${d.seller_or_house ? esc(d.seller_or_house) + ' • ' : ''}
                          ${d.listing_url ? `<a href="${esc(d.listing_url)}" target="_blank" rel="noopener" class="text-gold">Open Listing &nearr;</a>` : ''}
                        </div>
                      </div>
                    </div>
                  </td>
                  <td>
                    <div style="font-weight:500">${esc(d.source_name)}</div>
                    <div class="tiny muted">${esc(d.external_listing_id)}</div>
                  </td>
                  <td class="text-right">
                    <strong>${gbp(d.ask_price_gbp)}</strong>
                    ${nativeNote}
                    <div class="tiny muted">Total: ${gbp(d.total_cost_gbp)}</div>
                  </td>
                  <td>
                    <div><strong>${esc(d.stated_carat || 'Unknown')}</strong> ${d.fineness_mark ? `(${esc(d.fineness_mark)})` : ''}</div>
                    <div class="tiny muted">Net: ${d.net_gold_weight_g !== null ? num(d.net_gold_weight_g, 2) + 'g' : 'Missing'}</div>
                  </td>
                  <td class="text-right">
                    <div>${gbp(d.melt_value_gbp)}</div>
                    <div class="tiny muted">Pay (${num(d.refiner_payout_pct, 1)}%): ${gbp(d.estimated_payout_gbp)}</div>
                  </td>
                  <td class="text-right">
                    <div class="${pCls}" style="font-weight:700;font-size:14px">${gbp(d.estimated_profit_gbp)}</div>
                    <div class="tiny muted">${d.margin_pct !== null ? num(d.margin_pct, 1) + '% margin' : '—'}</div>
                  </td>
                  <td>
                    <div class="stack-sm" style="gap:4px">
                      ${confidenceBadge(d.confidence_status, d.confidence_score)}
                      <div class="row-wrap" style="gap:4px">${flags.join('')}</div>
                    </div>
                  </td>
                  ${compact ? '' : `<td>${workflowBadge(d.workflow_status)}</td>`}
                  <td class="text-right">
                    <div class="row-wrap" style="justify-content:flex-end;gap:5px">
                      <button class="btn btn-xs btn-outline" onclick="window.__openDeal(${d.id})">Inspect</button>
                      <button class="btn btn-xs btn-ghost" onclick="window.__setWorkflow(${d.id}, 'watchlist')" title="Save to Watchlist">Save</button>
                    </div>
                  </td>
                </tr>
              `;
            }).join('')}
          </tbody>
        </table>
      </div>
    `;
  }

  async function renderDeals(area) {
    const [dealsRes, sourcesRes] = await Promise.all([
      Api.get('deals', dealFilters),
      Api.get('sources')
    ]);
    if (!dealsRes) return;

    area.innerHTML = `
      <div class="stack-md">
        <div class="card">
          <div class="grid grid-4" style="gap:10px">
            <div class="field">
              <label>Search Title / Description</label>
              <input id="f-q" value="${esc(dealFilters.q)}" placeholder="e.g. 18ct, sovereign, bangle...">
            </div>
            <div class="field">
              <label>Source</label>
              <select id="f-source">
                <option value="">All Sources</option>
                ${sourcesRes.sources.map((s) => `<option value="${s.id}" ${String(dealFilters.source_id) === String(s.id) ? 'selected' : ''}>${esc(s.name)}</option>`).join('')}
              </select>
            </div>
            <div class="field">
              <label>Carat / Purity</label>
              <select id="f-carat">
                <option value="">All Carats</option>
                ${['9ct', '14ct', '18ct', '21ct', '22ct', '24ct'].map((c) => `<option value="${c}" ${dealFilters.carat === c ? 'selected' : ''}>${c}</option>`).join('')}
              </select>
            </div>
            <div class="field">
              <label>Confidence</label>
              <select id="f-conf">
                <option value="">All Confidence Levels</option>
                <option value="explicit" ${dealFilters.confidence === 'explicit' ? 'selected' : ''}>Explicit</option>
                <option value="parsed" ${dealFilters.confidence === 'parsed' ? 'selected' : ''}>Parsed</option>
                <option value="ai_inferred" ${dealFilters.confidence === 'ai_inferred' ? 'selected' : ''}>AI Inferred</option>
                <option value="manual_review" ${dealFilters.confidence === 'manual_review' ? 'selected' : ''}>Manual Review</option>
              </select>
            </div>
            <div class="field">
              <label>Min Profit (£)</label>
              <input id="f-minp" type="number" step="5" value="${esc(dealFilters.min_profit)}" placeholder="e.g. 50">
            </div>
            <div class="field">
              <label>Sort Order</label>
              <select id="f-sort">
                <option value="profit_desc" ${dealFilters.sort === 'profit_desc' ? 'selected' : ''}>Highest Est. Profit</option>
                <option value="margin_desc" ${dealFilters.sort === 'margin_desc' ? 'selected' : ''}>Highest Margin %</option>
                <option value="newest" ${dealFilters.sort === 'newest' ? 'selected' : ''}>Newest First</option>
                <option value="price_asc" ${dealFilters.sort === 'price_asc' ? 'selected' : ''}>Lowest Ask Price</option>
              </select>
            </div>
            <div class="field" style="justify-content:flex-end">
              <label style="display:flex;align-items:center;gap:7px;cursor:pointer;padding-top:16px">
                <input id="f-plated" type="checkbox" style="width:auto" ${dealFilters.hide_plated === '1' ? 'checked' : ''}>
                <span>Hide Plated / Filled Suspects</span>
              </label>
            </div>
            <div class="field" style="justify-content:flex-end">
              <div class="row-wrap" style="padding-top:12px">
                <button class="btn btn-sm btn-gold" id="apply-filters-btn">Apply</button>
                <button class="btn btn-sm btn-ghost" id="reset-filters-btn">Reset</button>
              </div>
            </div>
          </div>
        </div>

        <div class="card">
          <div class="card-header">
            <h3 class="card-title">Arbitrage Opportunities (${dealsRes.deals.length})</h3>
            <span class="tiny muted">Decision-support estimates only — verify hallmark &amp; weight physically before buying.</span>
          </div>
          ${renderDealsTableHtml(dealsRes.deals, false)}
        </div>
      </div>
    `;

    document.getElementById('apply-filters-btn').addEventListener('click', () => {
      dealFilters.q = document.getElementById('f-q').value.trim();
      dealFilters.source_id = document.getElementById('f-source').value;
      dealFilters.carat = document.getElementById('f-carat').value;
      dealFilters.confidence = document.getElementById('f-conf').value;
      dealFilters.min_profit = document.getElementById('f-minp').value;
      dealFilters.sort = document.getElementById('f-sort').value;
      dealFilters.hide_plated = document.getElementById('f-plated').checked ? '1' : '0';
      loadView('deals');
    });
    document.getElementById('reset-filters-btn').addEventListener('click', () => {
      dealFilters = { q: '', source_id: '', carat: '', confidence: '', workflow: '', min_profit: '', hide_plated: '0', sort: 'profit_desc' };
      loadView('deals');
    });
  }

  window.__openDeal = async (id) => {
    try {
      const res = await Api.get('deals/' + id);
      const d = res.deal;
      const overrides = res.overrides || [];
      const flagsHtml = [
        Number(d.is_plated_suspect) === 1 ? `<div class="alert alert-danger"><strong>PLATED/FILLED RISK:</strong> ${esc((d.plated_flags || []).join(', '))}</div>` : '',
        Number(d.has_non_gold_components) === 1 ? `<div class="alert alert-warning"><strong>NON-GOLD COMPONENTS DETECTED:</strong> ${esc((d.non_gold_flags || []).join(', '))}. Deduct stone/movement weight before buying.</div>` : '',
        (d.review_reasons || []).length ? `<div class="alert alert-info"><strong>Parser Review Notes:</strong><ul style="margin:4px 0 0 18px">${d.review_reasons.map((r) => `<li>${esc(r)}</li>`).join('')}</ul></div>` : '',
      ].join('');

      openModal('Inspect & Assay Override • #' + d.id, `
        <div class="stack-md">
          <div class="row-wrap" style="justify-content:space-between;align-items:flex-start">
            <div style="flex:1;min-width:240px">
              <div class="tiny muted">${esc(d.source_name)} • ID: ${esc(d.external_listing_id)}</div>
              <h4 style="margin:4px 0 6px;font-size:16px">${esc(d.title)}</h4>
              <div class="row-wrap" style="gap:6px">
                ${confidenceBadge(d.confidence_status, d.confidence_score)}
                ${workflowBadge(d.workflow_status)}
                ${d.listing_url ? `<a href="${esc(d.listing_url)}" target="_blank" rel="noopener" class="btn btn-xs btn-outline">Open Original Listing &nearr;</a>` : ''}
              </div>
            </div>
            <div class="card" style="padding:12px;min-width:200px;background:var(--bg-elev)">
              <div class="tiny muted">Estimated Net Profit</div>
              <div style="font-size:22px;font-weight:700" class="${(d.estimated_profit_gbp || 0) >= 0 ? 'text-green' : 'text-red'}">${gbp(d.estimated_profit_gbp)}</div>
              <div class="tiny muted">Margin: ${d.margin_pct !== null ? num(d.margin_pct, 1) + '%' : '—'} • Payout: ${gbp(d.estimated_payout_gbp)}</div>
            </div>
          </div>

          ${flagsHtml}

          <div class="grid grid-2">
            <div class="card" style="padding:12px;background:var(--bg-elev)">
              <div class="tiny muted" style="font-weight:700;margin-bottom:4px">LISTING DESCRIPTION</div>
              <div class="tiny" style="white-space:pre-wrap;max-height:140px;overflow:auto">${esc(d.description || 'No description provided.')}</div>
            </div>
            <div class="card" style="padding:12px;background:var(--bg-elev)">
              <div class="tiny muted" style="font-weight:700;margin-bottom:4px">PARSER EVIDENCE &amp; COSTS</div>
              <div class="tiny stack-sm" style="gap:4px">
                <div><strong>Purity Evidence:</strong> ${esc(d.purity_evidence || 'None')}</div>
                <div><strong>Weight Evidence:</strong> ${esc(d.weight_evidence || 'None')}</div>
                <div><strong>Cost Breakdown:</strong> Ask ${gbp(d.ask_price_gbp)} + Ship ${gbp(d.shipping_gbp)} + Prem ${gbp(d.buyer_premium_gbp)} + Tax ${gbp(d.taxes_gbp)} + Test ${gbp(d.testing_refining_cost_gbp)} = <strong>${gbp(d.total_cost_gbp)}</strong></div>
                <div><strong>Fine Gold:</strong> ${d.fine_gold_grams !== null ? num(d.fine_gold_grams, 3) + 'g' : '—'} • <strong>Melt Value:</strong> ${gbp(d.melt_value_gbp)}</div>
              </div>
            </div>
          </div>

          <form id="override-form" class="card stack-sm" style="background:var(--bg-elev)">
            <div style="font-weight:700;font-size:13px">Manual Verification &amp; Assay Override (Audited)</div>
            <div class="grid grid-4">
              <div class="field">
                <label>Stated Carat</label>
                <select id="ov-carat">
                  <option value="">-- Select --</option>
                  ${['9ct', '14ct', '18ct', '21ct', '22ct', '24ct'].map((c) => `<option value="${c}" ${d.stated_carat === c ? 'selected' : ''}>${c}</option>`).join('')}
                </select>
              </div>
              <div class="field">
                <label>Gross Weight (g)</label>
                <input id="ov-gross" type="number" step="0.001" value="${esc(d.gross_weight_g ?? '')}">
              </div>
              <div class="field">
                <label>Stone Deduction (g)</label>
                <input id="ov-stone" type="number" step="0.001" value="${esc(d.stone_deduction_g ?? '0')}">
              </div>
              <div class="field">
                <label>Net Gold Weight (g)</label>
                <input id="ov-net" type="number" step="0.001" value="${esc(d.net_gold_weight_g ?? '')}" placeholder="Auto = gross - stone">
              </div>
            </div>
            <div class="grid grid-4">
              <div class="field"><label>Shipping (£)</label><input id="ov-ship" type="number" step="0.01" value="${esc(d.shipping_gbp)}"></div>
              <div class="field"><label>Buyer Premium (£)</label><input id="ov-prem" type="number" step="0.01" value="${esc(d.buyer_premium_gbp)}"></div>
              <div class="field"><label>Taxes / VAT (£)</label><input id="ov-tax" type="number" step="0.01" value="${esc(d.taxes_gbp)}"></div>
              <div class="field"><label>Testing / Refining (£)</label><input id="ov-test" type="number" step="0.01" value="${esc(d.testing_refining_cost_gbp)}"></div>
            </div>
            <div class="grid grid-3">
              <div class="field">
                <label>Confidence Status</label>
                <select id="ov-conf">
                  <option value="explicit" ${d.confidence_status === 'explicit' ? 'selected' : ''}>Explicit (Verified)</option>
                  <option value="parsed" ${d.confidence_status === 'parsed' ? 'selected' : ''}>Parsed</option>
                  <option value="manual_review" ${d.confidence_status === 'manual_review' ? 'selected' : ''}>Manual Review</option>
                </select>
              </div>
              <div class="field">
                <label>Plated / Non-Solid Flag</label>
                <select id="ov-plated">
                  <option value="0" ${Number(d.is_plated_suspect) === 0 ? 'selected' : ''}>Solid Gold Confirmed</option>
                  <option value="1" ${Number(d.is_plated_suspect) === 1 ? 'selected' : ''}>Plated / Filled Suspect</option>
                </select>
              </div>
              <div class="field">
                <label>Override Reason</label>
                <input id="ov-reason" value="Staff verified description &amp; hallmark photos">
              </div>
            </div>
            <div class="field">
              <label>Staff Review Notes</label>
              <textarea id="ov-notes" rows="2">${esc(d.staff_notes || '')}</textarea>
            </div>
            <div class="row-wrap" style="justify-content:space-between">
              <div class="row-wrap">
                <button type="submit" class="btn btn-sm btn-gold">Save Override &amp; Recalculate</button>
                <button type="button" class="btn btn-sm btn-outline" id="ov-send-alert-btn">Send Telegram Alert</button>
              </div>
              <div class="row-wrap">
                <button type="button" class="btn btn-xs btn-ghost" onclick="window.__setWorkflow(${d.id}, 'watchlist', true)">Watchlist</button>
                <button type="button" class="btn btn-xs btn-ghost" onclick="window.__setWorkflow(${d.id}, 'verified', true)">Verify</button>
                <button type="button" class="btn btn-xs btn-ghost" onclick="window.__markPurchased(${d.id}, ${d.ask_price_gbp})">Mark Purchased</button>
                <button type="button" class="btn btn-xs btn-danger" onclick="window.__setWorkflow(${d.id}, 'dismissed', true)">Dismiss</button>
              </div>
            </div>
          </form>

          ${overrides.length ? `
            <div>
              <div class="tiny muted" style="font-weight:700;margin-bottom:6px">OVERRIDE AUDIT HISTORY</div>
              <div class="stack-sm">
                ${overrides.map((o) => `<div class="tiny muted">• <strong>${esc(o.user_name)}</strong> (${esc(o.created_at)}): ${esc(o.reason)} <code class="tiny">${esc(o.field_changes_json)}</code></div>`).join('')}
              </div>
            </div>
          ` : ''}
        </div>
      `);

      document.getElementById('override-form').addEventListener('submit', async (e) => {
        e.preventDefault();
        try {
          await Api.post(`deals/${id}/override`, {
            stated_carat: document.getElementById('ov-carat').value,
            gross_weight_g: document.getElementById('ov-gross').value,
            stone_deduction_g: document.getElementById('ov-stone').value,
            net_gold_weight_g: document.getElementById('ov-net').value,
            shipping_gbp: document.getElementById('ov-ship').value,
            buyer_premium_gbp: document.getElementById('ov-prem').value,
            taxes_gbp: document.getElementById('ov-tax').value,
            testing_refining_cost_gbp: document.getElementById('ov-test').value,
            confidence_status: document.getElementById('ov-conf').value,
            is_plated_suspect: document.getElementById('ov-plated').value === '1',
            reason: document.getElementById('ov-reason').value,
            staff_notes: document.getElementById('ov-notes').value,
          });
          toast('Manual assay override saved and deal recalculated.');
          window.__openDeal(id);
          loadView(currentView);
        } catch (err) {
          toast(err.message, 'error');
        }
      });

      document.getElementById('ov-send-alert-btn').addEventListener('click', async () => {
        try {
          const r = await Api.post(`deals/${id}/alert-test`, {});
          toast('Alert dispatched: ' + (r.dispatch?.status || 'ok'));
        } catch (err) {
          toast(err.message, 'error');
        }
      });
    } catch (err) {
      toast(err.message, 'error');
    }
  };

  window.__setWorkflow = async (id, status, fromModal = false) => {
    try {
      await Api.post(`deals/${id}/workflow`, { workflow_status: status });
      toast(`Listing moved to ${status}.`);
      if (fromModal) closeModal();
      loadView(currentView);
    } catch (err) {
      toast(err.message, 'error');
    }
  };

  window.__markPurchased = async (id, defaultPrice) => {
    const val = prompt('Enter actual purchase price paid (£ GBP):', String(defaultPrice || ''));
    if (val === null) return;
    try {
      await Api.post(`deals/${id}/workflow`, { workflow_status: 'purchased', purchased_price_gbp: val });
      toast('Listing marked as purchased.');
      closeModal();
      loadView(currentView);
    } catch (err) {
      toast(err.message, 'error');
    }
  };

  async function renderPricing(area) {
    const res = await Api.get('pricing', { hours: pricingHours });
    if (!res) return;
    const r = res.latest;
    renderTicker(r);

    area.innerHTML = `
      <div class="stack-md">
        <div class="card">
          <div class="card-header">
            <div>
              <h3 class="card-title">Live Precious Metals &amp; FX Rates (GBP Primary)</h3>
              <div class="tiny muted">Provider: <strong>${esc(r.provider)}</strong> • Last update: ${esc(r.fetched_at)} (${esc(r.rate_age_label)}) • Schedule: every ${res.config.refresh_seconds}s</div>
            </div>
            <div class="row-wrap">
              <button class="btn btn-sm btn-ghost" id="recalc-deals-btn">Recalculate Active Deals</button>
              <button class="btn btn-sm btn-gold" id="refresh-rates-now-btn">Fetch Latest Rates</button>
            </div>
          </div>

          <div class="table-wrap">
            <table>
              <thead><tr><th>Metal / FX</th><th class="text-right">GBP / Troy Oz</th><th class="text-right">GBP / Gram</th><th class="text-right">USD Equivalent / Oz</th><th class="text-right">EUR Equivalent / Oz</th></tr></thead>
              <tbody>
                <tr><td><strong>Gold (XAU)</strong></td><td class="text-right text-gold"><strong>${gbp(r.xau_gbp_oz)}</strong></td><td class="text-right"><strong>${gbp(r.xau_gbp_g)}</strong></td><td class="text-right">$${num(r.xau_gbp_oz * r.gbp_usd, 2)}</td><td class="text-right">€${num(r.xau_gbp_oz * r.gbp_eur, 2)}</td></tr>
                <tr><td><strong>Silver (XAG)</strong></td><td class="text-right">${gbp(r.xag_gbp_oz)}</td><td class="text-right">${gbp(r.xag_gbp_g)}</td><td class="text-right">$${num(r.xag_gbp_oz * r.gbp_usd, 2)}</td><td class="text-right">€${num(r.xag_gbp_oz * r.gbp_eur, 2)}</td></tr>
                <tr><td><strong>Platinum (XPT)</strong></td><td class="text-right">${gbp(r.xpt_gbp_oz)}</td><td class="text-right">${gbp(r.xpt_gbp_g)}</td><td class="text-right">$${num(r.xpt_gbp_oz * r.gbp_usd, 2)}</td><td class="text-right">€${num(r.xpt_gbp_oz * r.gbp_eur, 2)}</td></tr>
                <tr><td><strong>Palladium (XPD)</strong></td><td class="text-right">${gbp(r.xpd_gbp_oz)}</td><td class="text-right">${gbp(r.xpd_gbp_g)}</td><td class="text-right">$${num(r.xpd_gbp_oz * r.gbp_usd, 2)}</td><td class="text-right">€${num(r.xpd_gbp_oz * r.gbp_eur, 2)}</td></tr>
                <tr><td><strong>FX: GBP/USD &amp; GBP/EUR</strong></td><td colspan="4" class="text-right">1 GBP = <strong>${num(r.gbp_usd, 6)} USD</strong> &nbsp;|&nbsp; 1 GBP = <strong>${num(r.gbp_eur, 6)} EUR</strong></td></tr>
              </tbody>
            </table>
          </div>
        </div>

        <div class="grid grid-2">
          <div class="card">
            <div class="card-header">
              <h3 class="card-title">Gold Carat Breakdown</h3>
            </div>
            <div class="table-wrap">
              <table>
                <thead><tr><th>Carat / Fineness</th><th class="text-right">Purity</th><th class="text-right">Spot £ / Gram</th><th class="text-right">Spot £ / Troy Oz</th></tr></thead>
                <tbody>
                  ${Object.values(r.carats).map((c) => `
                    <tr>
                      <td><strong>${esc(c.label)}</strong></td>
                      <td class="text-right">${num(c.purity * 100, 2)}%</td>
                      <td class="text-right text-gold"><strong>${gbp(c.per_g)}</strong></td>
                      <td class="text-right">${gbp(c.per_oz)}</td>
                    </tr>
                  `).join('')}
                </tbody>
              </table>
            </div>
          </div>

          <div class="card">
            <div class="card-header">
              <h3 class="card-title">Historical XAU Rate Trend</h3>
              <div class="row-wrap">
                <button class="btn btn-xs ${pricingHours === 24 ? 'btn-gold' : 'btn-ghost'}" onclick="window.__setPricingHours(24)">24h</button>
                <button class="btn btn-xs ${pricingHours === 168 ? 'btn-gold' : 'btn-ghost'}" onclick="window.__setPricingHours(168)">7d</button>
                <button class="btn btn-xs ${pricingHours === 720 ? 'btn-gold' : 'btn-ghost'}" onclick="window.__setPricingHours(720)">30d</button>
              </div>
            </div>
            ${renderSvgLineChart(res.history, 'xau_gbp_oz', 'XAU GBP / Troy Oz')}
          </div>
        </div>

        <div class="card">
          <div class="card-header">
            <h3 class="card-title">Full Multi-Currency Buying &amp; Melt Calculator</h3>
          </div>
          <form id="quick-calc-form" class="stack-sm">
            <div class="grid grid-4">
              <div class="field"><label>Carat</label><select id="qc-carat"><option value="9ct">9ct (375)</option><option value="14ct">14ct (585)</option><option value="18ct" selected>18ct (750)</option><option value="21ct">21ct (875)</option><option value="22ct">22ct (916)</option><option value="24ct">24ct (999)</option></select></div>
              <div class="field"><label>Gross Weight (g)</label><input id="qc-gross" type="number" step="0.01" value="25.00"></div>
              <div class="field"><label>Stone Deduction (g)</label><input id="qc-stone" type="number" step="0.01" value="0.00"></div>
              <div class="field"><label>Currency</label><select id="qc-curr"><option value="GBP">GBP (£)</option><option value="USD">USD ($)</option><option value="EUR">EUR (€)</option></select></div>
              <div class="field"><label>Ask / Bid Price</label><input id="qc-ask" type="number" step="0.01" value="950.00"></div>
              <div class="field"><label>Shipping (Native)</label><input id="qc-ship" type="number" step="0.01" value="8.50"></div>
              <div class="field"><label>Buyer Premium (%)</label><input id="qc-prem" type="number" step="0.1" value="0"></div>
              <div class="field"><label>Testing / Refining (£)</label><input id="qc-test" type="number" step="0.01" value="0"></div>
            </div>
            <div class="row-wrap" style="justify-content:space-between;padding-top:6px">
              <button type="submit" class="btn btn-sm btn-gold">Recalculate Valuation</button>
              <div id="qc-output" style="font-size:13.5px"></div>
            </div>
          </form>
        </div>

        <div class="card">
          <div class="card-header"><h3 class="card-title">Audit Rate Snapshot Log</h3></div>
          <div class="table-wrap">
            <table>
              <thead><tr><th>Timestamp</th><th>Provider</th><th class="text-right">XAU / oz</th><th class="text-right">24ct / g</th><th class="text-right">18ct / g</th><th class="text-right">9ct / g</th><th class="text-right">GBP/USD</th><th class="text-right">GBP/EUR</th><th>Status</th></tr></thead>
              <tbody>
                ${res.snapshots.map((s) => `
                  <tr>
                    <td class="tiny">${esc(s.fetched_at)}</td>
                    <td>${esc(s.provider)}</td>
                    <td class="text-right">${gbp(s.xau_gbp_oz)}</td>
                    <td class="text-right">${gbp(s.carat_24_gbp_g)}</td>
                    <td class="text-right">${gbp(s.carat_18_gbp_g)}</td>
                    <td class="text-right">${gbp(s.carat_9_gbp_g)}</td>
                    <td class="text-right">${num(s.gbp_usd, 4)}</td>
                    <td class="text-right">${num(s.gbp_eur, 4)}</td>
                    <td><span class="badge ${s.status === 'ok' && !s.is_simulated ? 'badge-green' : 'badge-amber'}">${esc(s.is_simulated ? 'simulated' : s.status)}</span></td>
                  </tr>
                `).join('')}
              </tbody>
            </table>
          </div>
        </div>
      </div>
    `;

    bindQuickCalc();
    document.getElementById('refresh-rates-now-btn').addEventListener('click', async () => {
      const r2 = await Api.post('pricing/refresh', { recalculate: true });
      toast(`Rates updated (${r2.rate.provider}). Recalculated ${r2.recalculated_deals} deals.`);
      loadView('pricing');
    });
    document.getElementById('recalc-deals-btn').addEventListener('click', async () => {
      const r2 = await Api.post('pricing/recalculate', {});
      toast(`Recalculated ${r2.updated} active listings at latest spot.`);
    });
  }

  window.__setPricingHours = (h) => { pricingHours = h; loadView('pricing'); };

  async function renderReviewQueue(area) {
    const params = reviewTab === 'manual_review'
      ? { confidence: 'manual_review' }
      : { workflow: reviewTab };
    const res = await Api.get('deals', params);
    if (!res) return;

    const tabs = [
      ['manual_review', 'Pending Manual Review'],
      ['watchlist', 'Watchlist (Saved)'],
      ['verified', 'Verified Deals'],
      ['purchased', 'Purchased'],
      ['dismissed', 'Dismissed'],
    ];

    area.innerHTML = `
      <div class="card">
        <div class="tabs">
          ${tabs.map(([k, lbl]) => `<button class="tab-btn ${reviewTab === k ? 'active' : ''}" onclick="window.__setReviewTab('${k}')">${lbl}</button>`).join('')}
        </div>
        ${renderDealsTableHtml(res.deals, false)}
      </div>
    `;
  }

  window.__setReviewTab = (t) => { reviewTab = t; loadView('review'); };

  async function renderRefiners(area) {
    const res = await Api.get('refiners');
    if (!res) return;
    const { refiners, rules, thresholds } = res;

    area.innerHTML = `
      <div class="stack-md">
        <div class="card">
          <div class="card-header">
            <h3 class="card-title">Alert &amp; Valuation Thresholds</h3>
            ${!isAdmin ? '<span class="badge badge-slate">Read Only (Admin edits)</span>' : ''}
          </div>
          <form id="thresholds-form" class="grid grid-3">
            <div class="field"><label>Min Net Profit (£)</label><input id="th-profit" type="number" step="1" value="${thresholds.min_profit_gbp}" ${!isAdmin ? 'disabled' : ''}></div>
            <div class="field"><label>Min Margin (%)</label><input id="th-margin" type="number" step="0.5" value="${thresholds.min_margin_pct}" ${!isAdmin ? 'disabled' : ''}></div>
            <div class="field"><label>Fallback Payout (%)</label><input id="th-payout" type="number" step="0.1" value="${thresholds.default_refiner_payout_pct}" ${!isAdmin ? 'disabled' : ''}></div>
            <div class="field"><label>Default Testing Fee (£)</label><input id="th-test" type="number" step="0.5" value="${thresholds.default_testing_fee_gbp}" ${!isAdmin ? 'disabled' : ''}></div>
            <div class="field" style="justify-content:center">
              <label style="display:flex;align-items:center;gap:8px;padding-top:16px">
                <input id="th-excl" type="checkbox" style="width:auto" ${thresholds.alert_exclude_manual_review ? 'checked' : ''} ${!isAdmin ? 'disabled' : ''}>
                <span>Exclude Manual Review / Plated from Auto-Alerts</span>
              </label>
            </div>
            ${isAdmin ? '<div class="field" style="justify-content:flex-end"><button type="submit" class="btn btn-gold">Save Thresholds</button></div>' : ''}
          </form>
        </div>

        <div class="card">
          <div class="card-header">
            <div>
              <h3 class="card-title">Refiner Payout Matrix</h3>
              <div class="tiny muted">Configured payout percentages by refiner, metal, and carat. Updating recalculates active deals.</div>
            </div>
            ${isAdmin ? '<button class="btn btn-sm btn-gold" id="save-rules-btn">Save Payout Schedule</button>' : ''}
          </div>
          <div class="field" style="max-width:340px;margin-bottom:14px">
            <label>Active Default Refiner</label>
            <select id="default-refiner-sel" ${!isAdmin ? 'disabled' : ''}>
              ${refiners.map((rf) => `<option value="${rf.id}" ${Number(rf.is_default) === 1 ? 'selected' : ''}>${esc(rf.name)}</option>`).join('')}
            </select>
          </div>
          <div class="table-wrap">
            <table>
              <thead><tr><th>Refiner</th><th>Metal</th><th>Carat</th><th>Payout (%)</th><th>Testing / Assay Fee (£)</th></tr></thead>
              <tbody>
                ${rules.map((rl, idx) => {
                  const rf = refiners.find((x) => Number(x.id) === Number(rl.refiner_id));
                  return `
                    <tr data-rule-row="${idx}" data-refiner-id="${rl.refiner_id}" data-metal="${esc(rl.metal)}" data-carat="${esc(rl.carat)}">
                      <td>${esc(rf ? rf.name : rl.refiner_id)}</td>
                      <td><strong>${esc(rl.metal)}</strong></td>
                      <td><span class="badge badge-gold">${esc(rl.carat)}</span></td>
                      <td style="max-width:130px"><input class="rl-pct" type="number" step="0.1" value="${rl.payout_pct}" ${!isAdmin ? 'disabled' : ''}></td>
                      <td style="max-width:130px"><input class="rl-fee" type="number" step="0.5" value="${rl.testing_fee_gbp}" ${!isAdmin ? 'disabled' : ''}></td>
                    </tr>
                  `;
                }).join('')}
              </tbody>
            </table>
          </div>
        </div>
      </div>
    `;

    if (isAdmin) {
      document.getElementById('thresholds-form').addEventListener('submit', async (e) => {
        e.preventDefault();
        try {
          await Api.post('refiners/thresholds', {
            min_profit_gbp: document.getElementById('th-profit').value,
            min_margin_pct: document.getElementById('th-margin').value,
            default_refiner_payout_pct: document.getElementById('th-payout').value,
            default_testing_fee_gbp: document.getElementById('th-test').value,
            alert_exclude_manual_review: document.getElementById('th-excl').checked,
          });
          toast('Thresholds saved.');
        } catch (err) { toast(err.message, 'error'); }
      });

      document.getElementById('save-rules-btn').addEventListener('click', async () => {
        const payload = [];
        document.querySelectorAll('[data-rule-row]').forEach((tr) => {
          payload.push({
            refiner_id: tr.dataset.refinerId,
            metal: tr.dataset.metal,
            carat: tr.dataset.carat,
            payout_pct: tr.querySelector('.rl-pct').value,
            testing_fee_gbp: tr.querySelector('.rl-fee').value,
          });
        });
        try {
          const r = await Api.post('refiners/rules', {
            default_refiner_id: document.getElementById('default-refiner-sel').value,
            rules: payload,
          });
          toast(`Refiner rules updated. Recalculated ${r.recalculated} active deals.`);
        } catch (err) { toast(err.message, 'error'); }
      });
    }
  }

  async function renderSources(area) {
    const res = await Api.get('sources');
    if (!res) return;
    const { sources, runs } = res;

    const permBadge = (p) => ({
      approved: '<span class="badge badge-green">Approved API / Feed</span>',
      partner_required: '<span class="badge badge-blue">Partner Onboarding Req.</span>',
      pending_approval: '<span class="badge badge-amber">Pending Written Approval</span>',
      restricted_by_terms: '<span class="badge badge-red">Terms Restrict Scraping</span>',
    }[p] || p);

    area.innerHTML = `
      <div class="stack-md">
        <div class="alert alert-info">
          <strong>Data Governance Policy (Section 5 &amp; 10):</strong> Automated collection runs only on official APIs (eBay Browse API) or authorised Partner Feeds. Candidate sites whose terms prohibit scraping remain disabled until written consent or a commercial feed agreement is configured.
        </div>

        <div class="card">
          <div class="card-header">
            <h3 class="card-title">Marketplace &amp; Auction Source Registry (${sources.length})</h3>
            <div class="row-wrap">
              <button class="btn btn-sm btn-outline" id="open-feed-import-btn">Import Partner Feed (JSON/CSV)</button>
              <button class="btn btn-sm btn-gold" id="run-all-polls-btn">Run Poll Cycle Now</button>
            </div>
          </div>
          <div class="table-wrap">
            <table>
              <thead><tr><th>Source</th><th>Type</th><th>Compliance &amp; Permission</th><th>Status</th><th>Last Run</th><th class="text-right">Listings</th><th class="text-right">Controls</th></tr></thead>
              <tbody>
                ${sources.map((s) => `
                  <tr>
                    <td>
                      <div style="font-weight:600">${esc(s.name)}</div>
                      <div class="tiny muted">${esc(s.country_site)} • <a href="${esc(s.website_url)}" target="_blank" rel="noopener" class="text-gold">${esc(s.website_url)}</a></div>
                      <div class="tiny muted" style="max-width:340px">${esc(s.compliance_notes || '')}</div>
                    </td>
                    <td><span class="badge badge-slate">${esc(s.integration_type)}</span></td>
                    <td>${permBadge(s.permission_status)}</td>
                    <td>
                      <span class="badge ${Number(s.is_enabled) === 1 ? 'badge-green' : 'badge-slate'}">${Number(s.is_enabled) === 1 ? 'Enabled' : 'Disabled'}</span>
                      ${s.last_status !== 'never' ? `<div class="tiny muted" style="margin-top:3px">Run: ${esc(s.last_status)}</div>` : ''}
                    </td>
                    <td class="tiny muted">${esc(s.last_run_at || 'Never')}</td>
                    <td class="text-right"><strong>${s.listings_total}</strong></td>
                    <td class="text-right">
                      <div class="row-wrap" style="justify-content:flex-end;gap:5px">
                        ${isAdmin ? `<button class="btn btn-xs btn-ghost" onclick="window.__toggleSource(${s.id}, ${Number(s.is_enabled) === 1 ? 0 : 1})">${Number(s.is_enabled) === 1 ? 'Disable' : 'Enable'}</button>` : ''}
                        <button class="btn btn-xs btn-outline" onclick="window.__pollSingle(${s.id})">Poll</button>
                      </div>
                    </td>
                  </tr>
                `).join('')}
              </tbody>
            </table>
          </div>
        </div>

        <div class="card">
          <div class="card-header"><h3 class="card-title">Scraper &amp; API Execution Logs</h3></div>
          <div class="table-wrap">
            <table>
              <thead><tr><th>Started</th><th>Source</th><th>Mode</th><th>Status</th><th class="text-right">Fetched</th><th class="text-right">New / Upd</th><th class="text-right">Alerts</th><th class="text-right">Duration</th><th>Message</th></tr></thead>
              <tbody>
                ${runs.map((r) => `
                  <tr>
                    <td class="tiny">${esc(r.started_at)}</td>
                    <td>${esc(r.source_name || 'All')}</td>
                    <td><span class="badge badge-slate">${esc(r.run_type)}</span></td>
                    <td><span class="badge ${r.status === 'success' ? 'badge-green' : r.status === 'warning' ? 'badge-amber' : 'badge-red'}">${esc(r.status)}</span></td>
                    <td class="text-right">${r.listings_fetched}</td>
                    <td class="text-right">${r.listings_created} / ${r.listings_updated}</td>
                    <td class="text-right">${r.alerts_triggered}</td>
                    <td class="text-right">${r.duration_ms}ms</td>
                    <td class="tiny muted">${esc((r.error_message || 'OK').slice(0, 85))}</td>
                  </tr>
                `).join('')}
              </tbody>
            </table>
          </div>
        </div>
      </div>
    `;

    document.getElementById('run-all-polls-btn').addEventListener('click', async () => {
      try {
        const r = await Api.post('sources/poll', {});
        toast('Poll cycle completed across ' + (r.results?.length || 0) + ' enabled source(s).');
        loadView('sources');
      } catch (err) { toast(err.message, 'error'); }
    });

    document.getElementById('open-feed-import-btn').addEventListener('click', () => openFeedImportModal(sources));
  }

  function openFeedImportModal(sources) {
    const partnerSources = sources.filter((s) => s.permission_status !== 'restricted_by_terms');
    openModal('Import Approved Partner Feed (JSON / CSV)', `
      <form id="feed-import-form" class="stack-md">
        <div class="grid grid-2">
          <div class="field">
            <label>Target Approved Source</label>
            <select id="fi-source">
              ${partnerSources.map((s) => `<option value="${s.id}" ${s.code === 'partner_feed' ? 'selected' : ''}>${esc(s.name)}</option>`).join('')}
            </select>
          </div>
          <div class="field">
            <label>Feed Format</label>
            <select id="fi-format">
              <option value="csv">CSV Catalogue Export</option>
              <option value="json">JSON Feed</option>
            </select>
          </div>
        </div>
        <div class="field">
          <div class="row-wrap" style="justify-content:space-between">
            <label>Paste Catalogue Data</label>
            <button type="button" class="btn btn-xs btn-ghost" id="fi-sample-btn">Load Sample Auction CSV</button>
          </div>
          <textarea id="fi-content" rows="9" placeholder="lot_number,title,description,currency,ask_price,shipping,buyer_premium_pct,carat,weight_g,listing_url"></textarea>
        </div>
        <button type="submit" class="btn btn-gold">Parse, Valuate &amp; Ingest Lots</button>
      </form>
    `);

    document.getElementById('fi-sample-btn').addEventListener('click', () => {
      document.getElementById('fi-format').value = 'csv';
      document.getElementById('fi-content').value =
        "lot_number,title,description,currency,ask_price,shipping,buyer_premium_pct,carat,weight_g,listing_url\n" +
        "LOT-901,\"22ct Gold Wedding Band Plain Court Ring Hallmarked 916\",\"Solid 22ct gold ring hallmarked 916, clean weight 11.4g\",GBP,510,12,15,22ct,11.4,https://localhost/gold-alert#lot-901\n" +
        "LOT-902,\"9ct Gold Rolled Gate Bracelet 21g\",\"Rolled gold front and back clasp\",GBP,90,8,15,9ct,21.0,https://localhost/gold-alert#lot-902";
    });

    document.getElementById('feed-import-form').addEventListener('submit', async (e) => {
      e.preventDefault();
      try {
        const res = await Api.post('sources/import-feed', {
          source_id: document.getElementById('fi-source').value,
          format: document.getElementById('fi-format').value,
          content: document.getElementById('fi-content').value,
        });
        toast(`Imported ${res.stats.fetched} lot(s): ${res.stats.created} created, ${res.stats.alerts} alert(s).`);
        closeModal();
        loadView('sources');
      } catch (err) { toast(err.message, 'error'); }
    });
  }

  window.__toggleSource = async (id, enable) => {
    try {
      await Api.post(`sources/${id}/toggle`, { is_enabled: !!enable });
      toast(enable ? 'Source enabled.' : 'Source disabled.');
      loadView('sources');
    } catch (err) { toast(err.message, 'error'); }
  };

  window.__pollSingle = async (id) => {
    try {
      const r = await Api.post('sources/poll', { source_id: id });
      const first = r.results?.[0];
      if (first?.status === 'blocked' || first?.status === 'error') {
        toast(first.error || 'Poll blocked', 'error');
      } else {
        toast(`Poll finished (${first?.status || 'ok'}).`);
      }
      loadView('sources');
    } catch (err) { toast(err.message, 'error'); }
  };

  async function renderAlerts(area) {
    const res = await Api.get('alerts');
    if (!res) return;
    const s = res.settings || {};
    const val = (k, def = '') => s[k]?.value ?? def;

    area.innerHTML = `
      <div class="stack-md">
        ${isAdmin ? `
          <form id="integrations-form" class="card stack-md">
            <div class="card-header">
              <div>
                <h3 class="card-title">API Keys, Pricing Schedule &amp; Notification Channels</h3>
                <div class="tiny muted">Secrets are encrypted at rest with AES-256-GCM and never returned raw to browser code. Leave secret inputs unchanged to preserve stored keys.</div>
              </div>
              <div class="row-wrap">
                <button type="button" class="btn btn-sm btn-outline" id="test-tg-btn">Send Test Telegram Alert</button>
                <button type="submit" class="btn btn-sm btn-gold">Save Settings</button>
              </div>
            </div>

            <div class="grid grid-3">
              <div class="field">
                <label>Metals &amp; FX Provider</label>
                <select id="st-mprov">
                  <option value="simulator" ${val('metals_provider') === 'simulator' ? 'selected' : ''}>Simulator Feed (Demo Mode)</option>
                  <option value="metalpriceapi" ${val('metals_provider') === 'metalpriceapi' ? 'selected' : ''}>MetalpriceAPI</option>
                  <option value="goldapi" ${val('metals_provider') === 'goldapi' ? 'selected' : ''}>GoldAPI.io (+ optional ExchangeRate-API)</option>
                </select>
              </div>
              <div class="field">
                <label>Refresh Schedule (seconds)</label>
                <select id="st-refsec">
                  <option value="60" ${Number(val('pricing_refresh_seconds', 300)) === 60 ? 'selected' : ''}>60s (Requires paid 60s API plan)</option>
                  <option value="300" ${Number(val('pricing_refresh_seconds', 300)) === 300 ? 'selected' : ''}>300s (5 minutes)</option>
                  <option value="900" ${Number(val('pricing_refresh_seconds', 300)) === 900 ? 'selected' : ''}>900s (15 minutes)</option>
                  <option value="3600" ${Number(val('pricing_refresh_seconds', 300)) === 3600 ? 'selected' : ''}>3600s (Hourly)</option>
                </select>
              </div>
              <div class="field"><label>MetalpriceAPI Key</label><input id="st-mpk" type="password" placeholder="${esc(val('metalpriceapi_key') || 'Enter API key')}"></div>
              <div class="field"><label>GoldAPI.io Key</label><input id="st-gak" type="password" placeholder="${esc(val('goldapi_key') || 'Enter GoldAPI key')}"></div>
              <div class="field"><label>ExchangeRate-API Key (Optional)</label><input id="st-fxk" type="password" placeholder="${esc(val('exchangerate_api_key') || 'Optional FX key')}"></div>
              <div class="field">
                <label>eBay Browse Environment</label>
                <select id="st-ebenv">
                  <option value="sandbox" ${val('ebay_environment') === 'sandbox' ? 'selected' : ''}>eBay Sandbox</option>
                  <option value="production" ${val('ebay_environment') === 'production' ? 'selected' : ''}>eBay Production</option>
                </select>
              </div>
              <div class="field"><label>eBay Client ID</label><input id="st-ebid" type="password" placeholder="${esc(val('ebay_client_id') || 'Enter eBay Client ID')}"></div>
              <div class="field"><label>eBay Client Secret</label><input id="st-ebsec" type="password" placeholder="${esc(val('ebay_client_secret') || 'Enter eBay Client Secret')}"></div>
              <div class="field"><label>Telegram Bot Token</label><input id="st-tgtok" type="password" placeholder="${esc(val('telegram_bot_token') || '123456:ABC-...')}"></div>
              <div class="field"><label>Telegram Chat ID</label><input id="st-tgchat" value="${esc(val('telegram_chat_id'))}" placeholder="e.g. -100123456789"></div>
              <div class="field">
                <label>OpenAI Enrichment</label>
                <select id="st-oai-on">
                  <option value="0" ${!val('openai_enrichment_enabled') ? 'selected' : ''}>Disabled (Regex/Rules Only)</option>
                  <option value="1" ${val('openai_enrichment_enabled') ? 'selected' : ''}>Enabled for Ambiguous Listings</option>
                </select>
              </div>
              <div class="field"><label>OpenAI API Key (Optional)</label><input id="st-oaik" type="password" placeholder="${esc(val('openai_api_key') || 'sk-...')}"></div>
            </div>

            <details>
              <summary class="tiny muted" style="cursor:pointer">Optional Channels: WhatsApp Cloud API &amp; Twilio SMS</summary>
              <div class="grid grid-3" style="margin-top:10px">
                <div class="field"><label>WhatsApp Enabled</label><select id="st-wa-on"><option value="0" ${!val('whatsapp_enabled') ? 'selected' : ''}>No</option><option value="1" ${val('whatsapp_enabled') ? 'selected' : ''}>Yes</option></select></div>
                <div class="field"><label>WhatsApp Phone Number ID</label><input id="st-wa-pid" value="${esc(val('whatsapp_phone_number_id'))}"></div>
                <div class="field"><label>WhatsApp Recipient (+44...)</label><input id="st-wa-to" value="${esc(val('whatsapp_recipient'))}"></div>
                <div class="field"><label>WhatsApp Access Token</label><input id="st-wa-tok" type="password" placeholder="${esc(val('whatsapp_access_token') || 'Bearer token')}"></div>
                <div class="field"><label>Twilio SMS Enabled</label><select id="st-tw-on"><option value="0" ${!val('twilio_enabled') ? 'selected' : ''}>No</option><option value="1" ${val('twilio_enabled') ? 'selected' : ''}>Yes</option></select></div>
                <div class="field"><label>Twilio Account SID</label><input id="st-tw-sid" type="password" placeholder="${esc(val('twilio_account_sid') || 'AC...')}"></div>
                <div class="field"><label>Twilio Auth Token</label><input id="st-tw-tok" type="password" placeholder="${esc(val('twilio_auth_token') || 'Auth token')}"></div>
                <div class="field"><label>Twilio From Number</label><input id="st-tw-from" value="${esc(val('twilio_from_number'))}"></div>
                <div class="field"><label>Twilio To Number</label><input id="st-tw-to" value="${esc(val('twilio_to_number'))}"></div>
              </div>
            </details>
          </form>
        ` : '<div class="alert alert-info">API credential management is restricted to Administrators.</div>'}

        <div class="card">
          <div class="card-header"><h3 class="card-title">Alert Delivery History (${res.logs.length})</h3></div>
          <div class="table-wrap">
            <table>
              <thead><tr><th>Time</th><th>Channel</th><th>Recipient</th><th>Listing</th><th class="text-right">Profit / Margin</th><th>Status</th><th>Message / Response</th></tr></thead>
              <tbody>
                ${res.logs.map((a) => `
                  <tr>
                    <td class="tiny">${esc(a.created_at)}</td>
                    <td><span class="badge badge-blue">${esc(a.channel.toUpperCase())}</span></td>
                    <td class="tiny">${esc(a.recipient)}</td>
                    <td>${a.listing_title ? esc(a.listing_title) : 'System Test'}</td>
                    <td class="text-right">${a.profit_gbp_at_alert !== null ? `<strong class="text-green">${gbp(a.profit_gbp_at_alert)}</strong> (${num(a.margin_pct_at_alert, 1)}%)` : '—'}</td>
                    <td><span class="badge ${a.delivery_status === 'sent' ? 'badge-green' : a.delivery_status === 'simulated' ? 'badge-amber' : 'badge-red'}">${esc(a.delivery_status)}</span></td>
                    <td class="tiny muted" style="max-width:300px">${esc(a.provider_response || '')}</td>
                  </tr>
                `).join('')}
              </tbody>
            </table>
          </div>
        </div>
      </div>
    `;

    if (isAdmin) {
      document.getElementById('test-tg-btn').addEventListener('click', async () => {
        try {
          const r = await Api.post('alerts/test-telegram', {});
          toast(`Telegram test (${r.status}): ${r.message}`);
          loadView('alerts');
        } catch (err) { toast(err.message, 'error'); }
      });

      document.getElementById('integrations-form').addEventListener('submit', async (e) => {
        e.preventDefault();
        try {
          await Api.post('settings/integrations', {
            metals_provider: document.getElementById('st-mprov').value,
            pricing_refresh_seconds: document.getElementById('st-refsec').value,
            metalpriceapi_key: document.getElementById('st-mpk').value,
            goldapi_key: document.getElementById('st-gak').value,
            exchangerate_api_key: document.getElementById('st-fxk').value,
            ebay_environment: document.getElementById('st-ebenv').value,
            ebay_client_id: document.getElementById('st-ebid').value,
            ebay_client_secret: document.getElementById('st-ebsec').value,
            telegram_bot_token: document.getElementById('st-tgtok').value,
            telegram_chat_id: document.getElementById('st-tgchat').value,
            openai_enrichment_enabled: document.getElementById('st-oai-on').value === '1',
            openai_api_key: document.getElementById('st-oaik').value,
            whatsapp_enabled: document.getElementById('st-wa-on').value === '1',
            whatsapp_phone_number_id: document.getElementById('st-wa-pid').value,
            whatsapp_recipient: document.getElementById('st-wa-to').value,
            whatsapp_access_token: document.getElementById('st-wa-tok').value,
            twilio_enabled: document.getElementById('st-tw-on').value === '1',
            twilio_account_sid: document.getElementById('st-tw-sid').value,
            twilio_auth_token: document.getElementById('st-tw-tok').value,
            twilio_from_number: document.getElementById('st-tw-from').value,
            twilio_to_number: document.getElementById('st-tw-to').value,
          });
          toast('Integration settings saved securely.');
          loadView('alerts');
        } catch (err) { toast(err.message, 'error'); }
      });
    }
  }

  async function renderUsers(area) {
    const res = await Api.get('users');
    if (!res) return;

    area.innerHTML = `
      <div class="stack-md">
        <div class="card">
          <div class="card-header">
            <h3 class="card-title">Staff &amp; Admin Accounts</h3>
            <button class="btn btn-sm btn-gold" id="new-user-btn">+ Create User</button>
          </div>
          <div class="table-wrap">
            <table>
              <thead><tr><th>Name</th><th>Email</th><th>Role</th><th>MFA</th><th>IP Allowlist</th><th>Status</th><th>Last Login</th><th class="text-right">Actions</th></tr></thead>
              <tbody>
                ${res.users.map((u) => `
                  <tr>
                    <td><strong>${esc(u.name)}</strong></td>
                    <td>${esc(u.email)}</td>
                    <td><span class="badge ${u.role === 'admin' ? 'badge-gold' : 'badge-slate'}">${esc(u.role.toUpperCase())}</span></td>
                    <td><span class="badge ${Number(u.mfa_enabled) === 1 ? 'badge-green' : 'badge-amber'}">${Number(u.mfa_enabled) === 1 ? 'Enrolled' : 'Not Set'}</span></td>
                    <td class="tiny muted">${esc(u.allowed_ips || 'Any IP')}</td>
                    <td><span class="badge ${Number(u.is_active) === 1 ? 'badge-green' : 'badge-red'}">${Number(u.is_active) === 1 ? 'Active' : 'Disabled'}</span></td>
                    <td class="tiny muted">${esc(u.last_login_at || 'Never')} ${u.last_login_ip ? `(${esc(u.last_login_ip)})` : ''}</td>
                    <td class="text-right">
                      <button class="btn btn-xs btn-outline" onclick="window.__editUserById(${u.id})">Manage</button>
                    </td>
                  </tr>
                `).join('')}
              </tbody>
            </table>
          </div>
        </div>

        <div class="card">
          <div class="card-header"><h3 class="card-title">Security &amp; Override Audit Trail</h3></div>
          <div class="table-wrap">
            <table>
              <thead><tr><th>Timestamp</th><th>User</th><th>Action</th><th>Entity</th><th>IP Address</th><th>Details</th></tr></thead>
              <tbody>
                ${res.audit_logs.map((l) => `
                  <tr>
                    <td class="tiny">${esc(l.created_at)}</td>
                    <td class="tiny">${esc(l.user_email || 'System/CLI')}</td>
                    <td><span class="badge badge-blue">${esc(l.action)}</span></td>
                    <td class="tiny muted">${esc((l.entity_type || '') + (l.entity_id ? ' #' + l.entity_id : ''))}</td>
                    <td class="tiny muted">${esc(l.ip_address)}</td>
                    <td class="tiny muted" style="max-width:320px;word-break:break-word">${esc(l.details_json || '')}</td>
                  </tr>
                `).join('')}
              </tbody>
            </table>
          </div>
        </div>
      </div>
    `;

    window.__usersList = res.users;
    document.getElementById('new-user-btn').addEventListener('click', () => {
      openModal('Create Staff / Admin Account', `
        <form id="create-user-form" class="stack-md">
          <div class="grid grid-2">
            <div class="field"><label>Full Name</label><input id="cu-name" required></div>
            <div class="field"><label>Work Email</label><input id="cu-email" type="email" required></div>
            <div class="field"><label>Initial Password (8+ chars)</label><input id="cu-pass" type="password" required minlength="8"></div>
            <div class="field"><label>Role</label><select id="cu-role"><option value="staff">Staff</option><option value="admin">Admin</option></select></div>
          </div>
          <div class="field"><label>Optional IP Allowlist (comma-separated IPs or CIDRs)</label><input id="cu-ips" placeholder="e.g. 127.0.0.1, 192.168.1.0/24"></div>
          <button type="submit" class="btn btn-gold">Create User</button>
        </form>
      `);
      document.getElementById('create-user-form').addEventListener('submit', async (e) => {
        e.preventDefault();
        try {
          await Api.post('users', {
            name: document.getElementById('cu-name').value,
            email: document.getElementById('cu-email').value,
            password: document.getElementById('cu-pass').value,
            role: document.getElementById('cu-role').value,
            allowed_ips: document.getElementById('cu-ips').value,
          });
          toast('User account created.');
          closeModal();
          loadView('users');
        } catch (err) { toast(err.message, 'error'); }
      });
    });
  }

  window.__editUserById = (uid) => {
    const u = (window.__usersList || []).find((x) => Number(x.id) === Number(uid));
    if (u) window.__editUser(u);
  };

  window.__editUser = (u) => {
    openModal('Manage User • ' + u.email, `
      <form id="edit-user-form" class="stack-md">
        <div class="grid grid-2">
          <div class="field"><label>Role</label><select id="eu-role"><option value="staff" ${u.role === 'staff' ? 'selected' : ''}>Staff</option><option value="admin" ${u.role === 'admin' ? 'selected' : ''}>Admin</option></select></div>
          <div class="field"><label>Account Status</label><select id="eu-active"><option value="1" ${Number(u.is_active) === 1 ? 'selected' : ''}>Active</option><option value="0" ${Number(u.is_active) === 0 ? 'selected' : ''}>Disabled</option></select></div>
        </div>
        <div class="field"><label>IP Allowlist (blank = unrestricted)</label><input id="eu-ips" value="${esc(u.allowed_ips || '')}" placeholder="127.0.0.1, 10.0.0.0/24"></div>
        <div class="field"><label>Set New Password (optional)</label><input id="eu-pass" type="password" placeholder="Leave blank to keep unchanged"></div>
        <label style="display:flex;align-items:center;gap:8px">
          <input id="eu-reset-mfa" type="checkbox" style="width:auto">
          <span>Reset TOTP MFA (forces user to re-enroll)</span>
        </label>
        <button type="submit" class="btn btn-gold">Save Changes</button>
      </form>
    `);
    document.getElementById('edit-user-form').addEventListener('submit', async (e) => {
      e.preventDefault();
      try {
        await Api.post('users/' + u.id, {
          role: document.getElementById('eu-role').value,
          is_active: document.getElementById('eu-active').value === '1',
          allowed_ips: document.getElementById('eu-ips').value,
          new_password: document.getElementById('eu-pass').value,
          reset_mfa: document.getElementById('eu-reset-mfa').checked,
        });
        toast('User updated.');
        closeModal();
        loadView('users');
      } catch (err) { toast(err.message, 'error'); }
    });
  };

  async function openMySecurityModal() {
    const me = await Api.get('auth/me');
    const u = me.user;
    openModal('Account Security & Two-Factor MFA', `
      <div class="stack-md">
        <div class="card" style="background:var(--bg-elev)">
          <div class="row-wrap" style="justify-content:space-between">
            <div>
              <div><strong>${esc(u.name)}</strong> (${esc(u.email)})</div>
              <div class="tiny muted">Current IP: ${esc(me.client_ip)} • Role: ${esc(u.role.toUpperCase())}</div>
            </div>
            <span class="badge ${u.mfa_enabled ? 'badge-green' : 'badge-amber'}">${u.mfa_enabled ? 'MFA ENABLED' : 'MFA NOT ENABLED'}</span>
          </div>
        </div>

        <div id="mfa-enroll-area" class="card stack-sm" style="background:var(--bg-elev)">
          <div style="font-weight:700">Authenticator App (TOTP 2FA)</div>
          ${u.mfa_enabled ? `
            <p class="tiny muted">Two-factor authentication is active on your account.</p>
            <form id="disable-mfa-form" class="row-wrap">
              <input id="dis-mfa-pass" type="password" required placeholder="Current password to disable MFA" style="max-width:260px">
              <button type="submit" class="btn btn-sm btn-danger">Disable MFA</button>
            </form>
          ` : `
            <p class="tiny muted">Scan a locally generated QR code with Google Authenticator, Authy, or 1Password to protect dashboard access.</p>
            <div><button type="button" class="btn btn-sm btn-gold" id="gen-mfa-qr-btn">Generate Authenticator QR Code</button></div>
            <div id="mfa-qr-container"></div>
          `}
        </div>

        <form id="change-pass-form" class="card stack-sm" style="background:var(--bg-elev)">
          <div style="font-weight:700">Change Password</div>
          <div class="grid grid-2">
            <div class="field"><label>Current Password</label><input id="cp-curr" type="password" required></div>
            <div class="field"><label>New Password (8+ chars)</label><input id="cp-new" type="password" required minlength="8"></div>
          </div>
          <div><button type="submit" class="btn btn-sm btn-outline">Update Password</button></div>
        </form>
      </div>
    `);

    const genBtn = document.getElementById('gen-mfa-qr-btn');
    if (genBtn) {
      genBtn.addEventListener('click', async () => {
        try {
          const setup = await Api.post('auth/mfa/setup', {});
          document.getElementById('mfa-qr-container').innerHTML = `
            <div class="row-wrap" style="align-items:flex-start;margin-top:12px">
              <div class="qr-wrap">${setup.qr_svg}</div>
              <div class="stack-sm" style="flex:1;min-width:220px">
                <div class="tiny muted">Manual Setup Secret (Base32):</div>
                <code style="font-size:13px;word-break:break-all">${esc(setup.secret)}</code>
                <form id="confirm-mfa-form" class="stack-sm" style="margin-top:8px">
                  <div class="field">
                    <label>Enter 6-digit code from app to activate</label>
                    <input id="cm-code" required placeholder="123456" class="mono-input" style="max-width:180px">
                  </div>
                  <div><button type="submit" class="btn btn-sm btn-gold">Verify &amp; Activate MFA</button></div>
                </form>
              </div>
            </div>
          `;
          document.getElementById('confirm-mfa-form').addEventListener('submit', async (ev) => {
            ev.preventDefault();
            try {
              const conf = await Api.post('auth/mfa/confirm', { code: document.getElementById('cm-code').value });
              document.getElementById('mfa-enroll-area').innerHTML = `
                <div class="alert alert-success"><strong>MFA Activated!</strong> Save these one-time recovery codes in a safe place:</div>
                <div class="grid grid-4" style="gap:8px;margin-top:8px">${conf.recovery_codes.map((c) => `<code class="badge badge-slate" style="justify-content:center;padding:6px">${esc(c)}</code>`).join('')}</div>
              `;
              toast('MFA enabled successfully.');
            } catch (err) { toast(err.message, 'error'); }
          });
        } catch (err) { toast(err.message, 'error'); }
      });
    }

    const disForm = document.getElementById('disable-mfa-form');
    if (disForm) {
      disForm.addEventListener('submit', async (e) => {
        e.preventDefault();
        try {
          await Api.post('auth/mfa/disable', { password: document.getElementById('dis-mfa-pass').value });
          toast('MFA disabled.');
          closeModal();
        } catch (err) { toast(err.message, 'error'); }
      });
    }

    document.getElementById('change-pass-form').addEventListener('submit', async (e) => {
      e.preventDefault();
      try {
        await Api.post('auth/password', {
          current_password: document.getElementById('cp-curr').value,
          new_password: document.getElementById('cp-new').value,
        });
        toast('Password updated.');
        closeModal();
      } catch (err) { toast(err.message, 'error'); }
    });
  }

  function scheduleAutoRefresh(seconds) {
    if (autoTimer) clearInterval(autoTimer);
    const ms = Math.max(30, Number(seconds || 300)) * 1000;
    autoTimer = setInterval(async () => {
      if (currentView === 'overview') {
        await renderOverview(document.getElementById('content-area'));
      }
    }, ms);
  }

  // Navigation & Global Event Bindings
  window.__nav = loadView;
  document.querySelectorAll('.nav-item').forEach((btn) => {
    btn.addEventListener('click', () => {
      document.getElementById('sidebar').classList.remove('open');
      loadView(btn.dataset.view);
    });
  });

  document.getElementById('open-sidebar-btn').addEventListener('click', () => document.getElementById('sidebar').classList.add('open'));
  document.getElementById('close-sidebar-btn').addEventListener('click', () => document.getElementById('sidebar').classList.remove('open'));
  document.getElementById('modal-close-btn').addEventListener('click', closeModal);
  document.getElementById('modal-backdrop').addEventListener('click', (e) => {
    if (e.target.id === 'modal-backdrop') closeModal();
  });

  document.getElementById('toggle-theme-btn').addEventListener('click', () => {
    document.body.classList.toggle('theme-light');
    localStorage.setItem('aurum_theme', document.body.classList.contains('theme-light') ? 'light' : 'dark');
  });
  if (localStorage.getItem('aurum_theme') === 'light') {
    document.body.classList.add('theme-light');
  }

  document.getElementById('global-refresh-rates-btn').addEventListener('click', async () => {
    try {
      const r = await Api.post('pricing/refresh', { recalculate: true });
      renderTicker(r.rate);
      toast(`Spot rates refreshed (${r.rate.provider}).`);
      loadView(currentView);
    } catch (err) { toast(err.message, 'error'); }
  });

  document.getElementById('global-poll-btn').addEventListener('click', async () => {
    try {
      const r = await Api.post('sources/poll', {});
      toast('Source poll cycle completed.');
      loadView(currentView);
    } catch (err) { toast(err.message, 'error'); }
  });

  document.getElementById('open-my-security-btn').addEventListener('click', openMySecurityModal);
  document.getElementById('logout-btn').addEventListener('click', async () => {
    await Api.post('auth/logout', {});
    window.location.reload();
  });

  loadView('overview');
})();
