/* The dashboard page. Reads the card registry the server sends (window.DASH),
   fetches the headline figures and one payload per card, and draws them.
   Filters live in the URL; card choices, hidden cards, the tab and the
   compare switch live in localStorage. */
(function () {
    'use strict';

    const D = window.DASH;
    if (!D) return;

    const CFG = D.config, CARDS = CFG.cards, TABS = CFG.tabs, MS = CFG.measures, DIMS = CFG.dims, DF = CFG.dimFilter;
    const FK = ['center_id', 'assigned_to', 'lead_source_id', 'channel', 'campaign_id', 'stage_id', 'status', 'score_band'];
    const FL = { center_id: 'Centre', assigned_to: 'Agent', lead_source_id: 'Source', channel: 'Channel', campaign_id: 'Campaign', stage_id: 'Stage', status: 'Status', score_band: 'Score' };
    const ALL = { center_id: 'All centres', assigned_to: 'All agents', lead_source_id: 'All sources', channel: 'All channels', campaign_id: 'All campaigns', stage_id: 'Any stage', status: 'Any status', score_band: 'Any score' };
    const H = 220;

    /* Palette, validated for colour-vision deficiency in both themes. Series
       colours follow the series' position in a card, never its rank. */
    const PAL = {
        light: { s: ['#257de0', '#f47230', '#00b894', '#f2a600', '#ee7fac', '#008a17', '#6a4ce2', '#ec4647'], o: '#9aa1ac',
            f: ['#ffb84d', '#06aebf', '#f0716f', '#bf4c79', '#8f57b0', '#3f6fd1'], ft: ['#9a5f0a', '#0a7580', '#b3302e', '#962b58', '#6a3a92', '#2d52a5'] },
        dark:  { s: ['#338ced', '#e76624', '#00a888', '#d28e05', '#e24d8b', '#0aac23', '#9887ef', '#eb6263'], o: '#7b828c',
            f: ['#ffb84d', '#06aebf', '#f0716f', '#bf4c79', '#8f57b0', '#3f6fd1'], ft: ['#ffc46a', '#2fc6d6', '#f58d8b', '#d8679a', '#b07fd0', '#7f9ee8'] },
    };
    const IC = { line: 'M2 12l4-5 3 3 5-7', area: 'M2 13V9l4-4 3 3 5-5v10z', col: 'M3 13V8M8 13V3M13 13V6', bar: 'M3 3h9M3 8h6M3 13h11', donut: 'M8 2a6 6 0 1 0 6 6M8 2v4M14 8h-4', funnel: 'M2 3h12l-4 5v5l-4-2V8z', heat: 'M2 2h5v5H2zM9 2h5v5H9zM2 9h5v5H2zM9 9h5v5H9z', group: 'M2 13V7M5 13V4M10 13V9M13 13V5', stack: 'M2 5h12M2 11h12M6 3v4M10 9v4', gauge: 'M2 12a6 6 0 0 1 12 0M8 12l3-4', scatter: 'M4 11h.01M7 7h.01M11 9h.01M12 4h.01M2 2v12h12', pair: 'M5 13a4 4 0 1 0 0-8 4 4 0 0 0 0 8zM11 11a3 3 0 1 0 0-6 3 3 0 0 0 0 6z', futalk: 'M8 14a6 6 0 1 0 0-12 6 6 0 0 0 0 12zM8 5v3l2 1.5', table: 'M2 3h12v10H2zM2 6.5h12M2 10h12M6 3v10', hstack: 'M3 13V9M3 9V5M8 13V8M8 8V3M13 13V10M13 10V6' };
    const TL = { line: 'Line chart', area: 'Area chart', col: 'Columns', bar: 'Bars', donut: 'Donut', funnel: 'Funnel', heat: 'Heat map', group: 'Grouped columns', stack: 'Stacked bars', gauge: 'Rate meters', scatter: 'Scatter plot', pair: 'Two donuts', futalk: 'Follow-ups and talk time', table: 'Scorecard', hstack: 'Stacked columns by hour' };
    const MON = ['Jan', 'Feb', 'Mar', 'Apr', 'May', 'Jun', 'Jul', 'Aug', 'Sep', 'Oct', 'Nov', 'Dec'];

    // ------------------------------------------------------------------
    // Helpers
    // ------------------------------------------------------------------
    const root = document.getElementById('dash');
    const $root = $(root);
    const dark = () => document.documentElement.getAttribute('data-bs-theme') === 'dark';
    const P = () => dark() ? PAL.dark : PAL.light;
    const css = n => getComputedStyle(root).getPropertyValue(n).trim();
    const esc = s => String(s == null ? '' : s).replace(/[&<>"']/g, c => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c]));
    const num = v => Math.round(+v || 0).toLocaleString('en-IN');
    const fmtOf = k => (MS[k] ? MS[k].fmt : k) || 'count';
    const label = k => MS[k] ? MS[k].label : k;
    function dur(v) {
        v = Math.round(+v || 0);
        if (v < 60) return v + 's';
        const h = Math.floor(v / 3600), m = Math.floor(v % 3600 / 60), sec = v % 60;
        return h ? h + 'h ' + String(m).padStart(2, '0') + 'm' : m + 'm ' + String(sec).padStart(2, '0') + 's';
    }
    const hr = h => (h % 12 || 12) + (h < 12 ? 'a' : 'p');
    const hrLong = h => (h % 12 || 12) + (h < 12 ? ' AM' : ' PM');
    /* Hours worth showing: at least 9a-8p, widened to any hour with activity. */
    function hourRange(arrs) {
        let lo = 9, hi = 20;
        arrs.forEach(a => (a || []).forEach((v, h) => { if (+v) { lo = Math.min(lo, h); hi = Math.max(hi, h); } }));
        return Array.from({ length: hi - lo + 1 }, (_, i) => lo + i);
    }
    function fmt(v, k) {
        if (v === null || v === undefined || v === '') return '—';
        v = +v;
        switch (fmtOf(k)) {
            case 'dur': return dur(v);
            case 'pct': return (Math.round(v * 10) / 10) + '%';
            case 'money': return '₹' + num(v);
            case 'avg': return String(Math.round(v * 10) / 10);
            default: return num(v);
        }
    }
    function axisFmt(v, k) {
        const f = fmtOf(k);
        if (f === 'dur') return v < 60 ? Math.round(v) + 's' : v < 3600 ? Math.round(v / 60) + 'm' : (v / 3600).toFixed(1).replace(/\.0$/, '') + 'h';
        if (f === 'pct') return (Math.round(v * 10) / 10) + '%';
        if (f === 'avg') return String(Math.round(v * 10) / 10);
        const pre = f === 'money' ? '₹' : '';
        const a = Math.abs(v);
        if (a >= 1e7) return pre + (v / 1e7).toFixed(1).replace(/\.0$/, '') + 'Cr';
        if (a >= 1e5) return pre + (v / 1e5).toFixed(1).replace(/\.0$/, '') + 'L';
        if (a >= 1e4) return pre + (v / 1e3).toFixed(0) + 'k';
        return pre + num(v);
    }
    /* A nice axis: 1-2-5 steps, whole numbers, a little headroom. */
    function nice(max) {
        const m = Math.max(max * 1.02, 1), rough = m / 4, pow = Math.pow(10, Math.floor(Math.log10(rough)));
        const step = Math.max([1, 2, 5, 10].map(x => x * pow).find(s => s >= rough), fmtMin(max));
        const top = step * Math.ceil(m / step);
        return { top, step, n: Math.round(top / step) };
    }
    const fmtMin = () => 1;
    const rgba = (hex, a) => { const n = parseInt(hex.slice(1), 16); return 'rgba(' + (n >> 16) + ',' + ((n >> 8) & 255) + ',' + (n & 255) + ',' + a + ')'; };
    const sum = arr => arr.reduce((p, v) => p + (+v || 0), 0);
    const isAdditive = k => ['count', 'money', 'dur'].includes(fmtOf(k)) && !['cpl', 'cpv', 'cpc', 'avgtalk'].includes(k);

    // Dates (local, YYYY-MM-DD)
    const iso = d => d.getFullYear() + '-' + String(d.getMonth() + 1).padStart(2, '0') + '-' + String(d.getDate()).padStart(2, '0');
    const parse = s => { const m = /^(\d{4})-(\d{2})-(\d{2})/.exec(s); return m ? new Date(+m[1], +m[2] - 1, +m[3]) : new Date(); };
    const addDays = (d, n) => { const x = new Date(d); x.setDate(x.getDate() + n); return x; };
    const today = () => { const t = new Date(); t.setHours(0, 0, 0, 0); return t; };
    const dm = s => { const d = parse(s), y = d.getFullYear() !== today().getFullYear() ? ' ' + d.getFullYear() : ''; return d.getDate() + ' ' + MON[d.getMonth()] + y; };
    function presets() {
        const t = today(), som = new Date(t.getFullYear(), t.getMonth(), 1), lm0 = new Date(t.getFullYear(), t.getMonth() - 1, 1), lm1 = new Date(t.getFullYear(), t.getMonth(), 0);
        return [
            ['Today', iso(t), iso(t)], ['Yesterday', iso(addDays(t, -1)), iso(addDays(t, -1))], ['7 days', iso(addDays(t, -6)), iso(t)], ['30 days', iso(addDays(t, -29)), iso(t)],
            ['This month', iso(som), iso(t)], ['Last month', iso(lm0), iso(lm1)], ['90 days', iso(addDays(t, -89)), iso(t)],
        ];
    }

    // ------------------------------------------------------------------
    // State
    // ------------------------------------------------------------------
    let store = {};
    try { store = JSON.parse(localStorage.getItem('crmDash') || '{}') || {}; } catch (e) { store = {}; }
    const S = {
        from: D.filters.from, to: D.filters.to, f: {},
        tab: TABS[store.tab] ? store.tab : Object.keys(TABS)[0],
        cmp: store.cmp !== false, cfg: store.cfg || {}, hide: store.hide || {},
    };
    FK.forEach(k => { if (Array.isArray(D.filters[k]) && D.filters[k].length) S.f[k] = D.filters[k].map(String); });
    function save() {
        try { localStorage.setItem('crmDash', JSON.stringify({ tab: S.tab, cmp: S.cmp, cfg: S.cfg, hide: S.hide })); } catch (e) { /* private mode */ }
    }
    function syncUrl() {
        const q = new URLSearchParams();
        q.set('from', S.from); q.set('to', S.to);
        FK.forEach(k => { if (S.f[k] && S.f[k].length) q.set(k, S.f[k].join(',')); });
        try { history.replaceState(null, '', D.urls.page + '?' + q.toString()); } catch (e) { /* ignore */ }
    }
    const baseParams = () => { const p = { from: S.from, to: S.to }; FK.forEach(k => { if (S.f[k] && S.f[k].length) p[k] = S.f[k].join(','); }); return p; };

    const data = {}, cache = {}, charts = {}, pending = {}, optCache = {}, pageOf = {};
    let summary = null, summaryTok = 0;

    /* The entries of the current tab: card id and base width. */
    const ents = () => (TABS[S.tab].cards || []).map(e => { const [id, w] = String(e).split(':'); return { id, w: w ? +w : CARDS[id].w }; }).filter(x => CARDS[x.id]);
    const hidden = id => !!(S.hide[S.tab] && S.hide[S.tab][id]);
    function cc(id, w) {
        const def = CARDS[id];
        const c = Object.assign({ type: def.types[0], ms: (def.ms || [])[0], dim: (def.dims || [])[0], on: def.on || [], gran: 'auto', sub: '', mode: 'top', w: w }, S.cfg[id] || {});
        // The trend's visits line used to be keyed "visited"; saved layouts keep it switched on.
        if (id === 'trend' && c.on.includes('visited')) c.on = c.on.map(k => k === 'visited' ? 'avisited' : k);
        return c;
    }
    function setCfg(id, patch) {
        S.cfg[id] = Object.assign({}, S.cfg[id] || {}, patch);
        save();
    }

    // ------------------------------------------------------------------
    // Popover, tooltip, toast
    // ------------------------------------------------------------------
    let pop = null, popAnchor = null;
    function closePop() {
        if (pop) { pop.remove(); pop = null; }
        if (popAnchor) { popAnchor.setAttribute('aria-expanded', 'false'); popAnchor = null; }
    }
    /* items: [{v, l, on, count, head}]; onPick(v) returns true to keep the popover open. */
    function openPop(anchor, items, onPick, opts) {
        if (popAnchor === anchor) { closePop(); return; }
        closePop();
        pop = document.createElement('div');
        pop.id = 'dashPop';
        pop.innerHTML = (opts && opts.head ? '<div class="ph">' + esc(opts.head) + '</div>' : '') + items.map((it, i) =>
            '<button type="button" class="pi" data-i="' + i + '" aria-pressed="' + (it.on ? 'true' : 'false') + '"><span class="mk">' + (it.on ? '✓' : '') + '</span><span class="t">' + esc(it.l) + '</span>' + (it.count !== undefined ? '<span class="ct">' + esc(it.count) + '</span>' : '') + '</button>').join('');
        document.body.appendChild(pop);
        const r = anchor.getBoundingClientRect();
        pop.style.top = Math.min(r.bottom + 4, window.innerHeight - pop.offsetHeight - 8) + 'px';
        const left = r.right + pop.offsetWidth > window.innerWidth - 8 ? Math.max(8, r.right - pop.offsetWidth) : r.left;
        pop.style.left = left + 'px';
        popAnchor = anchor; anchor.setAttribute('aria-expanded', 'true');
        pop.addEventListener('click', e => {
            const b = e.target.closest('.pi'); if (!b) return;
            const it = items[+b.dataset.i];
            const keep = onPick(it.v, it);
            if (keep) { // refresh ticks in place
                pop.querySelectorAll('.pi').forEach((el, i) => { const on = !!items[i].on; el.setAttribute('aria-pressed', on ? 'true' : 'false'); el.querySelector('.mk').textContent = on ? '✓' : ''; });
            } else closePop();
        });
    }
    document.addEventListener('mousedown', e => { if (pop && !pop.contains(e.target) && !(popAnchor && popAnchor.contains(e.target))) closePop(); });
    document.addEventListener('keydown', e => { if (e.key === 'Escape') { closePop(); hideTip(); } });
    // The page scrolling away closes the popover; scrolling the popover's own list does not.
    window.addEventListener('scroll', e => { if (pop && !(e.target instanceof Node && pop.contains(e.target))) closePop(); }, true);

    const tipEl = document.getElementById('dashTip');
    function showTip(e, t) {
        if (!t) return;
        tipEl.innerHTML = (t.t ? '<div class="tt">' + esc(t.t) + '</div>' : '') + (t.r || []).map(r => '<div class="tr"><i style="background:' + esc(r[0] || 'transparent') + '"></i><strong>' + esc(r[1]) + '</strong><span>' + esc(r[2]) + '</span></div>').join('');
        tipEl.style.display = 'block';
        moveTip(e);
    }
    function moveTip(e) {
        const w = tipEl.offsetWidth, h = tipEl.offsetHeight;
        let x = e.clientX + 12, y = e.clientY - h - 10;
        if (x + w > window.innerWidth - 8) x = e.clientX - w - 12;
        if (y < 8) y = e.clientY + 14;
        tipEl.style.left = x + 'px'; tipEl.style.top = y + 'px';
    }
    function hideTip() { tipEl.style.display = 'none'; }
    root.addEventListener('mouseover', e => { const el = e.target.closest('[data-tip]'); if (!el) return; try { showTip(e, JSON.parse(el.dataset.tip)); } catch (x) { /* ignore */ } });
    root.addEventListener('mousemove', e => { if (tipEl.style.display === 'block') { if (!e.target.closest('[data-tip]')) hideTip(); else moveTip(e); } });
    root.addEventListener('mouseleave', hideTip);
    const tipAttr = (title, rows) => ' data-tip="' + esc(JSON.stringify({ t: title, r: rows })) + '"';
    const say = (msg, kind) => { if (window.toastr) toastr[kind || 'info'](msg); };

    // ------------------------------------------------------------------
    // Filter bar, tabs, chips
    // ------------------------------------------------------------------
    function renderPresets() {
        document.getElementById('dashPresets').innerHTML = presets().map((p, i) =>
            '<button type="button" data-act="preset" data-i="' + i + '" aria-pressed="' + (S.from === p[1] && S.to === p[2] ? 'true' : 'false') + '">' + p[0] + '</button>').join('');
    }
    function optLabel(key, v) {
        const o = D.options[key] || {};
        return o[v] !== undefined ? o[v] : v;
    }
    function renderFilterBtns() {
        document.getElementById('dashFilterBtns').innerHTML = FK.map(k => {
            const v = S.f[k] || [];
            const text = v.length === 1 ? FL[k] + ': ' + optLabel(k, v[0]) : v.length ? FL[k] + ': ' + v.length + ' selected' : ALL[k];
            return '<button type="button" class="fbtn hv' + (v.length ? ' on' : '') + '" data-act="filter" data-key="' + k + '" aria-haspopup="true" aria-expanded="false">' + esc(text) + ' <span class="car">▼</span></button>';
        }).join('') + '<button type="button" class="lnk hv" data-act="reset">Reset</button>';
        const chips = [];
        FK.forEach(k => (S.f[k] || []).forEach(v => chips.push('<button type="button" class="chip" data-act="chip" data-key="' + k + '" data-v="' + esc(v) + '" aria-label="Remove filter ' + esc(FL[k] + ' ' + optLabel(k, v)) + '">' + esc(FL[k] + ': ' + optLabel(k, v)) + ' ×</button>')));
        const el = document.getElementById('dashChips');
        el.innerHTML = chips.join('');
        el.hidden = chips.length === 0;
    }
    function renderTabs() {
        document.getElementById('dashTabs').innerHTML = Object.keys(TABS).map(k => {
            const n = (TABS[k].cards || []).filter(e => CARDS[String(e).split(':')[0]] && !(S.hide[k] && S.hide[k][String(e).split(':')[0]])).length;
            return '<button type="button" role="tab" data-act="tab" data-k="' + k + '" class="' + (S.tab === k ? '' : 'hv') + '" aria-pressed="' + (S.tab === k ? 'true' : 'false') + '">' + esc(TABS[k].label) + ' <span class="n">' + n + '</span></button>';
        }).join('');
    }
    function toggleFilter(key, v) {
        const cur = S.f[key] || [];
        S.f[key] = cur.includes(v) ? cur.filter(x => x !== v) : cur.concat(v);
        if (!S.f[key].length) delete S.f[key];
        refresh();
    }
    function openFilter(btn, key) {
        const p = baseParams(); delete p[key];
        const ck = key + '|' + JSON.stringify(p);
        const show = list => {
            const sel = S.f[key] || [];
            const items = [{ v: '', l: ALL[key], on: !sel.length, count: '' }].concat(list.map(o => ({ v: String(o.value), l: o.label, on: sel.includes(String(o.value)), count: o.count ? num(o.count) : '' })));
            openPop(btn, items, (v, it) => {
                if (v === '') { if (S.f[key]) { delete S.f[key]; refresh(); } return false; }
                const cur = S.f[key] || [];
                S.f[key] = cur.includes(v) ? cur.filter(x => x !== v) : cur.concat(v);
                if (!S.f[key].length) delete S.f[key];
                items.forEach(x => { x.on = x.v === '' ? !(S.f[key] || []).length : (S.f[key] || []).includes(x.v); });
                it.on = (S.f[key] || []).includes(v);
                refreshSoon();
                return true;
            }, { head: FL[key] + ' — leads in this period' });
        };
        if (optCache[ck]) { show(optCache[ck]); return; }
        $.getJSON(D.urls.options.replace('__KEY__', key), p).done(r => { optCache[ck] = r; show(r); }).fail(() => say('Could not load the ' + FL[key].toLowerCase() + ' list.', 'error'));
    }
    let refreshTimer = null;
    function refreshSoon() { clearTimeout(refreshTimer); refreshTimer = setTimeout(refresh, 450); }

    // ------------------------------------------------------------------
    // Summary: KPIs and the mini strip
    // ------------------------------------------------------------------
    function loadSummary() {
        const tok = ++summaryTok;
        $('#dashKpis, #dashMinis').addClass('loading').css('opacity', .5);
        $.getJSON(D.urls.summary, baseParams()).done(r => {
            if (tok !== summaryTok) return;
            summary = r;
            renderSummary();
        }).fail(() => { if (tok === summaryTok) say('Could not load the headline figures.', 'error'); })
          .always(() => { if (tok === summaryTok) $('#dashKpis, #dashMinis').css('opacity', 1); });
    }
    function trendOn() { return ents().some(x => x.id === 'trend' && !hidden('trend')); }
    function renderSummary() {
        if (!summary) return;
        const r = summary;
        document.getElementById('dashMatch').textContent = num(r.kpis[0].value);
        document.getElementById('dashRange').textContent = 'Leads created ' + (r.range.from === r.range.to ? 'on ' + dm(r.range.from) : dm(r.range.from) + ' to ' + dm(r.range.to))
            + (S.cmp ? ', compared with ' + (r.previous.from === r.previous.to ? dm(r.previous.from) : dm(r.previous.from) + ' to ' + dm(r.previous.to)) : '');
        const KC = [css('--c1'), css('--c2'), css('--c3'), css('--c4'), css('--c5'), css('--c0')];
        const hasTrend = trendOn(), on = cc('trend', 8).on;
        document.getElementById('dashKpis').innerHTML = r.kpis.map((k, i) => {
            const v = +k.value || 0, p = +k.previous || 0, ch = p ? (v - p) / p * 100 : null, good = k.inverse ? ch <= 0 : ch >= 0;
            const sp = k.spark || [], n = sp.length, mx = Math.max(1, ...sp);
            const pt = n > 1 ? sp.map((y, j) => (j ? 'L' : 'M') + (j / (n - 1) * 100).toFixed(1) + ' ' + (26 - y / mx * 23).toFixed(1)).join('') : 'M0 26L100 26';
            const can = hasTrend && CARDS.trend.series.includes(k.key), act = can && on.includes(k.key);
            return '<div class="kpi' + (can ? ' hv' : '') + '" data-act="kpi" data-k="' + k.key + '" role="button" tabindex="0" aria-pressed="' + (act ? 'true' : 'false') + '" title="' + (can ? 'Show or hide this on the trend chart; click the number for the list' : 'Click the number for the list') + '">'
                + '<span class="top"><span class="nm"><span class="sw" style="background:' + KC[i] + '"></span>' + esc(k.label) + '</span><span>' + (k.rate === null ? '' : fmt(k.rate, 'pct')) + '</span></span>'
                + '<span class="mid"><button type="button" class="val"' + drillAttr({ ms: k.key, t: [k.label] }) + ' title="See the list">' + num(v) + '</button><svg aria-hidden="true" viewBox="0 0 100 28" preserveAspectRatio="none"><path d="' + pt + 'L100 28L0 28Z" fill="' + KC[i] + '" opacity=".12"></path><path d="' + pt + '" fill="none" stroke="' + KC[i] + '" stroke-width="1.5" vector-effect="non-scaling-stroke"></path></svg></span>'
                + '<span class="bot">' + (S.cmp && ch !== null ? '<span class="pill ' + (good ? 'up' : 'dn') + '">' + (ch >= 0 ? '▲ ' : '▼ ') + Math.abs(Math.round(ch * 10) / 10) + '%</span><span class="was">from ' + num(p) + '</span>' : (S.cmp && v && !p ? '<span class="was">none in the previous period</span>' : '')) + '</span>'
                + '</div>';
        }).join('');
        document.getElementById('dashMinis').innerHTML = r.minis.map(m => '<div class="m"><div class="l">' + esc(m.label) + '</div><button type="button" class="v' + (m.bad && +m.value > 0 ? ' bad' : '') + '"' + drillAttr({ ms: m.key, t: [m.label] }) + ' title="See the list">' + fmt(m.value, m.fmt) + '</button></div>').join('');
    }

    // ------------------------------------------------------------------
    // Cards: grid, fetch, shell
    // ------------------------------------------------------------------
    function renderGrid() {
        Object.keys(charts).forEach(destroyChart);
        const list = ents().filter(x => !hidden(x.id));
        document.getElementById('dashGrid').innerHTML = list.map(x => shell(x.id, cc(x.id, x.w).w)).join('');
        document.getElementById('dashNoCards').hidden = list.length > 0;
        list.forEach(x => loadCard(x.id, x.w));
    }
    function shell(id, w) {
        const def = CARDS[id];
        return '<section class="panel dcard s' + w + '" data-id="' + id + '" aria-label="' + esc(def.title) + '">'
            + '<div class="hd"><div style="min-width:0"><h2>' + esc(def.title) + '</h2><div class="dsub"></div></div>'
            + '<div class="tools"><div class="tseg">' + def.types.map(t => '<button type="button" data-act="type" data-id="' + id + '" data-v="' + t + '" title="' + TL[t] + '" aria-label="' + TL[t] + '" aria-pressed="false"><svg aria-hidden="true" width="13" height="13" viewBox="0 0 16 16" fill="none" stroke="currentColor" stroke-width="1.6" stroke-linecap="round" stroke-linejoin="round"><path d="' + IC[t] + '"></path></svg></button>').join('') + '</div>'
            + '<button type="button" class="more hv" data-act="menu" data-id="' + id + '" aria-label="Options for ' + esc(def.title) + '" aria-haspopup="true" aria-expanded="false"><svg aria-hidden="true" width="14" height="14" viewBox="0 0 16 16" fill="currentColor"><circle cx="3" cy="8" r="1.4"></circle><circle cx="8" cy="8" r="1.4"></circle><circle cx="13" cy="8" r="1.4"></circle></svg></button></div></div>'
            + '<div class="sels"></div><div class="dlegend"></div><div class="dbody loading"></div></section>';
    }
    const cardEl = id => root.querySelector('.dcard[data-id="' + id + '"]');
    function destroyChart(id) { if (charts[id]) { [].concat(charts[id]).forEach(c => { try { c.destroy(); } catch (e) { /* ignore */ } }); delete charts[id]; } }

    function loadCard(id, w) {
        const el = cardEl(id); if (!el) return;
        const c = cc(id, w), def = CARDS[id];
        const p = Object.assign(baseParams(), { type: c.type, ms: c.ms || '', dim: c.dim || '', gran: c.gran, sub: c.sub || '' });
        const key = id + '|' + JSON.stringify(p);
        renderChrome(id, c);
        delete pageOf[id];
        if (cache[key]) { data[id] = cache[key]; renderBody(id, c); return; }
        pending[id] = key;
        el.querySelector('.dbody').classList.add('loading');
        enqueue(() => {
            if (pending[id] !== key) return $.Deferred().resolve();
            return $.getJSON(D.urls.card.replace('__ID__', id), p).done(r => {
                cache[key] = r;
                if (pending[id] !== key) return;
                data[id] = r;
                renderBody(id, c);
            }).fail(() => {
                if (pending[id] !== key) return;
                const b = cardEl(id) && cardEl(id).querySelector('.dbody');
                if (b) { b.classList.remove('loading'); b.innerHTML = '<div class="dempty"><i class="bi bi-exclamation-circle"></i>Could not load this card. <button type="button" class="lnk" style="color:var(--act)" data-act="retry" data-id="' + id + '">Try again</button></div>'; }
            });
        });
        void def;
    }
    /* At most six card requests in flight: a tab has up to sixteen cards. */
    const queue = []; let inFlight = 0;
    function enqueue(fn) { queue.push(fn); pump(); }
    function pump() {
        while (inFlight < 6 && queue.length) {
            const fn = queue.shift(); inFlight++;
            $.when(fn()).always(() => { inFlight--; pump(); });
        }
    }

    /* Header controls: type toggle, selects. */
    function renderChrome(id, c) {
        const el = cardEl(id), def = CARDS[id];
        el.querySelectorAll('.tseg button').forEach(b => b.setAttribute('aria-pressed', b.dataset.v === c.type ? 'true' : 'false'));
        const sels = [];
        const single = !['group', 'stack', 'scatter'].includes(c.type) && !def.time && !def.funnel && !def.gauge;
        const sb = (key, text, on, title) => '<button type="button" class="sbtn mk' + (on ? ' on' : '') + '" data-act="sel" data-id="' + id + '" data-key="' + key + '" title="' + esc(title) + '" aria-haspopup="true" aria-expanded="false">' + esc(text) + ' <span class="car" style="opacity:.7;font-size:9px">▼</span></button>';
        if (def.ms && def.ms.length > 1 && single && def.seg) sels.push('<div class="tseg sgm">' + def.ms.map(k => '<button type="button" data-act="ms" data-id="' + id + '" data-v="' + k + '" aria-pressed="' + (k === c.ms ? 'true' : 'false') + '">' + esc(label(k)) + '</button>').join('') + '</div>');
        else if (def.ms && def.ms.length > 1 && single) sels.push(sb('ms', label(c.ms), false, 'Measure'));
        if (def.dims && def.dims.length > 1) sels.push(sb('dim', 'By ' + (DIMS[c.dim] || c.dim).toLowerCase(), false, 'Group by'));
        if (def.time) sels.push(sb('gran', { auto: 'Auto interval', day: 'Daily', week: 'Weekly', month: 'Monthly' }[c.gran] || 'Auto interval', false, 'Interval'));
        if (def.funnel) sels.push(sb('mode', c.mode === 'step' ? '% of previous step' : '% of first step', false, 'Rate shown'));
        if (def.sub && DF[def.sub]) {
            const fk = DF[def.sub];
            sels.push(sb('sub', c.sub ? optLabel(fk, c.sub) : ALL[fk], !!c.sub, 'Filter this card only'));
        }
        el.querySelector('.sels').innerHTML = sels.join('');
    }
    function selectOptions(id, c, key) {
        const def = CARDS[id];
        if (key === 'ms') return def.ms.map(k => ({ v: k, l: label(k), on: k === c.ms }));
        if (key === 'dim') return def.dims.map(k => ({ v: k, l: 'By ' + (DIMS[k] || k).toLowerCase(), on: k === c.dim }));
        if (key === 'gran') return [['auto', 'Auto interval'], ['day', 'Daily'], ['week', 'Weekly'], ['month', 'Monthly']].map(x => ({ v: x[0], l: x[1], on: c.gran === x[0] }));
        if (key === 'mode') return [['top', '% of first step'], ['step', '% of previous step']].map(x => ({ v: x[0], l: x[1], on: c.mode === x[0] }));
        if (key === 'sub') {
            const fk = DF[def.sub], o = D.options[fk] || {};
            const list = Object.keys(o).map(v => ({ v: String(v), l: o[v], on: String(v) === String(c.sub) })).sort((a, b) => a.l.localeCompare(b.l));
            return [{ v: '', l: ALL[fk], on: !c.sub }].concat(list);
        }
        return [];
    }

    // ------------------------------------------------------------------
    // Rendering the body
    // ------------------------------------------------------------------
    function renderBody(id, c) {
        const el = cardEl(id); if (!el) return;
        const def = CARDS[id], r = data[id], body = el.querySelector('.dbody'), legend = el.querySelector('.dlegend'), sub = el.querySelector('.dsub');
        destroyChart(id);
        body.classList.remove('loading');
        legend.innerHTML = '';
        const note = r.note ? '<div class="dnote">' + esc(r.note) + '</div>' : '';
        let out;
        try {
            switch (r.kind) {
                case 'time': out = renderTime(id, c, def, r, body); break;
                case 'funnel': out = renderFunnel(id, c, def, r, body); break;
                case 'gauge': out = renderGauge(id, c, def, r, body); break;
                case 'heat': out = renderHeat(id, c, def, r, body); break;
                case 'stack': out = renderStack(id, c, def, r, body); break;
                case 'pair': out = renderPair(id, c, def, r, body); break;
                case 'futalk': out = renderFutalk(id, c, def, r, body); break;
                case 'hstack': out = renderHstack(id, c, def, r, body); break;
                default: out = renderGrouped(id, c, def, r, body);
            }
        } catch (e) {
            console.error(id, e);
            out = { sub: '', empty: 'Could not draw this card' };
        }
        sub.innerHTML = esc(out.sub || '') + note;
        if (out.empty) {
            body.innerHTML = '<div class="dempty"><i class="bi bi-funnel"></i>' + esc(out.empty === true ? 'Nothing to show for these filters' : out.empty) + '</div>';
            legend.innerHTML = '';
        } else if (out.legend) legend.innerHTML = out.legend;
    }
    const legendItem = (lbl, value, color, opts) => {
        opts = opts || {};
        const btn = opts.act ? 'button type="button" data-act="leg" data-id="' + opts.id + '" data-v="' + esc(opts.v) + '" aria-pressed="' + (opts.off ? 'false' : 'true') + '"' : 'span';
        return '<' + btn + ' class="lg' + (opts.act ? ' hv' : '') + (opts.off ? ' off' : '') + '"><span class="sw' + (opts.line ? ' ln' : '') + '" style="background:' + color + '"></span><span class="t">' + esc(lbl) + '</span>' + (value !== '' && value !== undefined ? '<strong>' + esc(value) + '</strong>' : '') + '</' + (opts.act ? 'button' : 'span') + '>';
    };
    function apexBase(type, k) {
        const dk = dark();
        return {
            chart: { type, height: H, background: 'transparent', foreColor: css('--t2'), toolbar: { show: false }, animations: { enabled: true, speed: 250, animateGradually: { enabled: false } }, fontFamily: 'inherit', parentHeightOffset: 0 },
            theme: { mode: dk ? 'dark' : 'light' },
            grid: { borderColor: css('--gr'), strokeDashArray: 0, padding: { left: 6, right: 8, top: 0, bottom: 0 }, xaxis: { lines: { show: false } } },
            tooltip: { theme: dk ? 'dark' : 'light', style: { fontSize: '12px' }, y: { formatter: v => fmt(v, k) } },
            dataLabels: { enabled: false },
            legend: { show: false },
            states: { active: { filter: { type: 'none' } }, hover: { filter: { type: 'lighten', value: .06 } } },
            xaxis: { axisBorder: { show: false }, axisTicks: { show: false }, tooltip: { enabled: false }, labels: { style: { fontSize: '11px' }, rotate: 0, hideOverlappingLabels: true, trim: true } },
        };
    }
    /* Column width as a share of the slot: a lone column must not fill the card. */
    const colW = (n, series) => { const w = n <= 1 ? 14 : n <= 2 ? 24 : n <= 4 ? 36 : n <= 9 ? 52 : 72; return Math.min(80, w + (series > 1 ? 14 : 0)) + '%'; };
    const yAxis = (ax, k) => ({ min: 0, max: ax.top, tickAmount: ax.n, forceNiceScale: false, labels: { style: { fontSize: '11px' }, formatter: v => axisFmt(v, k) } });
    function mount(id, body, opts) {
        body.innerHTML = '<div class="apx"></div>';
        charts[id] = new ApexCharts(body.firstChild, opts);
        charts[id].render();
    }
    function onRowPick(r, key) {
        if (!r.filterKey || key === '__other') return;
        toggleFilter(r.filterKey, String(key));
    }

    // ------------------------------------------------------------------
    // Drill-down: every number opens the records behind it
    // ------------------------------------------------------------------
    /* spec: { ms, dim, key, by, bykey, hour, pf, pt, card, sub, t: [title parts], filterKey, filterVal } */
    const drillAttr = spec => ' data-act="drill" data-spec="' + esc(JSON.stringify(spec)) + '"';
    const specOf = (id, extra) => { const c = id ? cc(id, CARDS[id].w) : {}; return Object.assign({ card: id || '', sub: (c.sub || '') }, extra); };
    /* A row of a card (bar, slice, table line): the measure for that dimension value. */
    function rowDrill(id, r, key, ms, extra) {
        if (key === '__other' || !r) return;
        const c = cc(id, CARDS[id].w), def = CARDS[id];
        ms = ms || (r.kind === 'stack' ? 'leads' : (['group', 'table'].includes(c.type) ? def.series[0] : c.ms));
        const row = (r.rows || []).find(x => String(x.key) === String(key));
        const rl = row ? row.label : String(key);
        const spec = specOf(id, { ms, dim: r.dim, key: String(key), t: [label(ms), rl], filterKey: r.filterKey || '', filterVal: String(key) });
        drill(Object.assign(spec, extra || {}));
    }
    const recEl = () => document.getElementById('dashRec');
    const rec = { spec: null, rows: [], q: '', page: 0, tok: 0, res: null };
    function drill(spec) {
        const p = Object.assign(baseParams(), { ms: spec.ms });
        ['dim', 'key', 'by', 'bykey', 'hour', 'pf', 'pt', 'card', 'sub'].forEach(k => { if (spec[k] !== undefined && spec[k] !== null && spec[k] !== '' || (k === 'key' && spec.dim) || (k === 'bykey' && spec.by)) p[k] = spec[k]; });
        rec.spec = spec; rec.rows = []; rec.q = ''; rec.page = 0; rec.res = null;
        const tok = ++rec.tok;
        document.getElementById('dashRecTitle').textContent = (spec.t || [label(spec.ms)]).join(' · ');
        document.getElementById('dashRecSub').textContent = (S.from === S.to ? dm(S.from) : dm(S.from) + ' to ' + dm(S.to)) + (spec.pf ? ', ' + (spec.pf === spec.pt ? dm(spec.pf) : dm(spec.pf) + ' to ' + dm(spec.pt)) : '');
        document.getElementById('dashRecSearch').value = '';
        const fb = document.getElementById('dashRecFilter');
        fb.hidden = !(spec.filterKey && spec.filterVal !== undefined && spec.filterVal !== '' && FK.includes(spec.filterKey));
        document.getElementById('dashRecBody').innerHTML = '<div class="dempty"><span class="spinner-border spinner-border-sm me-2"></span>Loading…</div>';
        document.getElementById('dashRecCount').textContent = ''; document.getElementById('dashRecPager').innerHTML = '';
        bootstrap.Modal.getOrCreateInstance(recEl()).show();
        $.getJSON(D.urls.records, p).done(r => { if (tok !== rec.tok) return; rec.res = r; rec.rows = r.rows || []; renderRecords(); })
            .fail(() => { if (tok === rec.tok) document.getElementById('dashRecBody').innerHTML = '<div class="dempty"><i class="bi bi-exclamation-circle"></i>Could not load the list.</div>'; });
    }
    function renderRecords() {
        const r = rec.res, body = document.getElementById('dashRecBody'); if (!r) return;
        if (r.note) { body.innerHTML = '<div class="dempty">' + esc(r.note) + '</div>'; return; }
        const q = rec.q.trim().toLowerCase();
        const rows = q ? rec.rows.filter(x => [x.name, x.mobile, x.agent, x.stage, x.status, x.detail].some(v => String(v || '').toLowerCase().includes(q))) : rec.rows;
        const per = 25, pages = Math.max(1, Math.ceil(rows.length / per)), pg = Math.min(rec.page, pages - 1), page = rows.slice(pg * per, pg * per + per);
        const lead = id => D.urls.lead.replace('__ID__', id);
        body.innerHTML = rows.length ? '<div class="dtable-wrap"><table class="dtable"><thead><tr><th>#</th><th>Name</th><th>Mobile</th><th>Agent</th><th>Stage</th><th>Status</th><th>' + esc(r.whenLabel || 'When') + '</th><th>Details</th></tr></thead><tbody>'
            + page.map((x, i) => '<tr><td class="rk">' + (pg * per + i + 1) + '</td><td><a href="' + esc(lead(x.id)) + '" target="_blank" rel="noopener">' + esc(x.name) + '</a></td><td class="mut">' + esc(x.mobile || '—') + '</td><td>' + esc(x.agent || 'Unassigned') + '</td><td>' + esc(x.stage || '—') + '</td><td><span class="st">' + esc(x.status || '—') + '</span></td><td class="mut" style="white-space:nowrap">' + esc(x.at || '—') + '</td><td class="mut">' + esc(x.detail || '') + '</td></tr>').join('')
            + '</tbody></table></div>' : '<div class="dempty"><i class="bi bi-funnel"></i>' + (q ? 'Nothing matches the search' : 'Nothing to show') + '</div>';
        document.getElementById('dashRecCount').textContent = (q ? rows.length + ' of ' : '') + num(r.total) + (r.total === 1 ? ' record' : ' records') + (r.total > rec.rows.length ? ', newest ' + num(rec.rows.length) + ' shown' : '');
        document.getElementById('dashRecPager').innerHTML = pages > 1 ? '<div class="pager"><span class="pg">'
            + '<button type="button" data-act="rpage" data-v="' + (pg - 1) + '"' + (pg === 0 ? ' disabled' : '') + ' aria-label="Previous page">‹</button>'
            + Array.from({ length: pages }, (_, i) => '<button type="button" data-act="rpage" data-v="' + i + '" aria-pressed="' + (i === pg ? 'true' : 'false') + '">' + (i + 1) + '</button>').join('')
            + '<button type="button" data-act="rpage" data-v="' + (pg + 1) + '"' + (pg === pages - 1 ? ' disabled' : '') + ' aria-label="Next page">›</button></span></div>' : '';
    }
    document.getElementById('dashRecSearch').addEventListener('input', e => { rec.q = e.target.value; rec.page = 0; renderRecords(); });
    document.getElementById('dashRecFilter').addEventListener('click', () => { const sp = rec.spec; if (!sp) return; bootstrap.Modal.getOrCreateInstance(recEl()).hide(); toggleFilter(sp.filterKey, String(sp.filterVal)); });
    document.getElementById('dashRecCsv').addEventListener('click', () => {
        const r = rec.res; if (!r) return;
        download(slug((rec.spec.t || ['records']).join('-')) + '-' + stamp() + '.csv', csvText([['Name', 'Mobile', 'Agent', 'Stage', 'Status', r.whenLabel || 'When', 'Details']].concat(rec.rows.map(x => [x.name, x.mobile, x.agent, x.stage, x.status, x.at, x.detail]))));
    });
    recEl().addEventListener('click', e => { const b = e.target.closest('[data-act="rpage"]'); if (b) { rec.page = +b.dataset.v; renderRecords(); } });
    /* The end of a time bucket, for drilling into one point of a trend. */
    function bucketEnd(start, unit) {
        const d = parse(start);
        if (unit === 'week') return iso(addDays(d, 6));
        if (unit === 'month') return iso(new Date(d.getFullYear(), d.getMonth() + 1, 0));
        return start;
    }

    // Time series ---------------------------------------------------------
    function renderTime(id, c, def, r, body) {
        const on = def.series.filter(k => (c.on || []).includes(k));
        const useOn = on.length ? on : def.series.slice(0, 1);
        const line = c.type !== 'col', k0 = useOn[0];
        const colOf = k => P().s[def.series.indexOf(k) % 8];
        const empty = def.series.every(k => !sum(r.series[k] || []));
        const unit = r.unit === 'day' ? 'Daily' : r.unit === 'week' ? 'Weekly' : 'Monthly';
        const sub = unit + (def.series.length > 1 ? ', click a series to show or hide it' : '');
        const prevOn = S.cmp && line;
        let legend = def.series.map(k => { const is = useOn.includes(k); return legendItem(label(k), is ? fmt(r.totals[k], k) : '', colOf(k), { act: true, id, v: k, off: !is, line }); }).join('');
        if (prevOn) legend += legendItem('Previous ' + label(k0).toLowerCase(), isAdditive(k0) ? fmt(sum(r.previous[k0] || []), k0) : '', P().o, { line: true });
        if (empty) return { sub, empty: true };
        const series = useOn.map(k => ({ name: label(k), type: c.type === 'area' ? 'area' : (c.type === 'col' ? 'bar' : 'line'), data: (r.series[k] || []).map(v => v == null ? 0 : +v) }));
        if (prevOn) series.push({ name: 'Previous ' + label(k0).toLowerCase(), type: 'line', data: (r.previous[k0] || []).map(v => v == null ? 0 : +v) });
        const colors = useOn.map(colOf).concat(prevOn ? [P().o] : []);
        const ax = nice(Math.max(1, ...series.flatMap(s => s.data)));
        const n = r.labels.length, single = useOn.length === 1;
        const o = apexBase(c.type === 'col' ? 'bar' : 'line', k0);
        Object.assign(o, {
            series, colors,
            stroke: { curve: 'straight', width: series.map((s, i) => prevOn && i === series.length - 1 ? 1.5 : 2), dashArray: series.map((s, i) => prevOn && i === series.length - 1 ? 4 : 0) },
            fill: { type: 'solid', opacity: series.map(s => s.type === 'area' ? .14 : 1) },
            markers: { size: line && n <= 70 ? 3 : 0, hover: { size: 5 }, strokeWidth: 2, strokeColors: css('--sf') },
            yaxis: yAxis(ax, k0),
            plotOptions: { bar: { columnWidth: colW(n, useOn.length), borderRadius: 3, borderRadiusApplication: 'end' } },
            dataLabels: !line && single && n <= 12 ? { enabled: true, offsetY: -18, formatter: v => fmt(v, k0), style: { fontSize: '10.5px', fontWeight: 600, colors: [css('--t2')] }, background: { enabled: false } } : { enabled: false },
        });
        o.xaxis.categories = r.labels;
        o.xaxis.tickAmount = Math.min(n, c.w >= 8 ? 10 : 6);
        o.xaxis.labels.trim = false;
        o.tooltip.shared = true; o.tooltip.intersect = false;
        if (r.unit === 'week') o.tooltip.x = { formatter: v => 'Week from ' + v };
        if (!line) o.plotOptions.bar.dataLabels = { position: 'top' };
        const pick = (si, di) => { const ms = useOn[si], st = (r.starts || [])[di]; if (!ms || !st) return; setTimeout(() => drill(specOf(id, { ms, pf: st, pt: bucketEnd(st, r.unit), t: [label(ms), (r.unit === 'week' ? 'week from ' : '') + r.labels[di]] })), 0); };
        o.chart.events = { markerClick: (e, ctx, cfg) => pick(cfg.seriesIndex, cfg.dataPointIndex), dataPointSelection: (e, ctx, cfg) => pick(cfg.seriesIndex, cfg.dataPointIndex) };
        mount(id, body, o);
        return { sub: sub + ', click a point for the list', legend };
    }

    // Funnel ----------------------------------------------------------------
    function renderFunnel(id, c, def, r, body) {
        const steps = r.steps, n = steps.length, vs = steps.map(s => +s.count || 0), top = vs[0];
        const rate = i => (c.mode !== 'step' || !i) ? (top ? vs[i] / top * 100 : 0) : (vs[i - 1] ? vs[i] / vs[i - 1] * 100 : 0);
        const sub = c.mode === 'step' ? 'Each step as a share of the one before' : 'Each step as a share of the first';
        if (!top) return { sub, empty: true };
        const pal = P();
        const tip = i => tipAttr(steps[i].label, [[pal.f[i], num(vs[i]) + ' · ' + Math.round(rate(i)) + '%', c.mode === 'step' ? 'of previous step' : 'of first step']].concat(i ? [['transparent', num(Math.max(vs[i - 1] - vs[i], 0)), 'dropped from previous']] : []));
        if (c.type === 'col') {
            const ax = nice(Math.max(...vs, 1));
            const o = apexBase('bar', 'leads');
            Object.assign(o, {
                series: [{ name: 'Leads', data: vs }], colors: pal.f.slice(0, n),
                plotOptions: { bar: { distributed: true, columnWidth: colW(n, 1), borderRadius: 4, borderRadiusApplication: 'end', dataLabels: { position: 'top' } } },
                dataLabels: { enabled: true, offsetY: -18, formatter: (v, ctx) => num(v) + ' · ' + Math.round(rate(ctx.dataPointIndex)) + '%', style: { fontSize: '10.5px', fontWeight: 600, colors: [css('--t2')] }, background: { enabled: false } },
                yaxis: yAxis(ax, 'leads'),
            });
            o.xaxis.categories = steps.map(s => s.label);
            o.tooltip.y = { formatter: (v, ctx) => num(v) + ' · ' + Math.round(rate(ctx.dataPointIndex)) + '%' };
            o.chart.events = { dataPointSelection: (e, ctx, cfg) => { const st = steps[cfg.dataPointIndex]; if (st) setTimeout(() => drill(specOf(id, { ms: st.key, t: [st.label] })), 0); } };
            mount(id, body, o);
            return { sub: sub + '. Click a step for the list' };
        }
        const FX = 128, FW = 202, cx = FX + FW / 2, gap = 3, sh = (232 - gap * (n - 1)) / n;
        const wd = i => Math.max(top ? vs[Math.min(i, n - 1)] / top : 0, .16) * FW;
        let g = '';
        steps.forEach((s, i) => {
            const y = i * (sh + gap), w0 = wd(i), w1 = i === n - 1 ? w0 : wd(i + 1), tt = .52, ly = y + sh * tt, lx = cx - (w0 / 2 - (w0 - w1) / 2 * tt);
            const pts = [[cx - w0 / 2, y], [cx + w0 / 2, y], [cx + w1 / 2, y + sh], [cx - w1 / 2, y + sh]].map(p => p.map(v => v.toFixed(1)).join(',')).join(' ');
            g += '<g' + tip(i) + drillAttr(specOf(id, { ms: s.key, t: [s.label] })) + ' role="button" tabindex="0"><polygon points="' + pts + '" fill="' + pal.f[i] + '"></polygon>'
                + (Math.min(w0, w1) >= 44 ? '<text x="' + cx + '" y="' + (y + sh * .5 + 4).toFixed(1) + '" text-anchor="middle" font-size="12" font-weight="700" fill="#fff">' + Math.round(rate(i) * 10) / 10 + '%</text>'
                    : '<text x="' + (cx + Math.max(w0, w1) / 2 + 5).toFixed(1) + '" y="' + (y + sh * .5 + 4).toFixed(1) + '" font-size="11.5" font-weight="700" fill="' + pal.ft[i] + '">' + Math.round(rate(i) * 10) / 10 + '%</text>')
                + '<line x1="0" y1="' + ly.toFixed(1) + '" x2="' + lx.toFixed(1) + '" y2="' + ly.toFixed(1) + '" stroke="' + pal.f[i] + '" stroke-width="1" opacity=".7"></line>'
                + '<text x="0" y="' + (y + sh * .40).toFixed(1) + '" font-size="11.5" font-weight="600" fill="' + pal.ft[i] + '">' + esc(s.label) + '</text>'
                + '<text x="0" y="' + (y + sh * .86).toFixed(1) + '" font-size="11" fill="' + pal.ft[i] + '">' + num(vs[i]) + '</text></g>';
        });
        body.innerHTML = '<svg class="dfunnel" role="img" aria-label="' + esc(def.title) + '" viewBox="0 0 330 232" xmlns="http://www.w3.org/2000/svg">' + g + '</svg>';
        return { sub: sub + '. Click a step for the list' };
    }

    // Gauges ----------------------------------------------------------------
    function renderGauge(id, c, def, r, body) {
        body.innerHTML = '<div class="dgauges">' + r.items.map(m => {
            const v = +m.value || 0, p = +m.previous || 0, d = Math.round((v - p) * 10) / 10;
            return '<div class="gauge" role="button" tabindex="0"' + drillAttr(specOf(id, { ms: m.key, t: [m.label] })) + '><div class="r"><span>' + esc(m.label) + '</span><span><strong>' + fmt(m.value, m.key) + '</strong> ' + (S.cmp ? '<span class="d ' + (d >= 0 ? 'up' : 'dn') + '">' + (d >= 0 ? '▲ ' : '▼ ') + Math.abs(d) + (fmtOf(m.key) === 'pct' ? ' pts' : '') + '</span>' : '') + '</span></div>'
                + '<div class="bar"><i style="width:' + Math.min(fmtOf(m.key) === 'pct' ? v : v * 10, 100) + '%"></i></div></div>';
        }).join('') + '</div>';
        return { sub: (S.cmp ? 'Change against the previous period' : 'Rates for the period') + '. Click a rate for the list' };
    }

    // Heat map --------------------------------------------------------------
    function renderHeat(id, c, def, r, body) {
        const k = r.ms, wd = r.dim === 'wd';
        let rows = r.rows.filter(x => wd || x.hours.some(v => v));
        const sub = label(k) + ' by ' + (DIMS[r.dim] || r.dim).toLowerCase() + ' and hour of ' + r.hourOf;
        const mx = Math.max(0, ...rows.flatMap(x => x.hours.map(v => +v || 0)));
        if (!rows.length || !mx) return { sub, empty: true };
        const add = isAdditive(k), tot = x => add ? sum(x.hours) : null;
        if (!wd) rows = rows.slice().sort((p, q) => sum(q.hours) - sum(p.hours));
        if (r.team && !wd) rows = [{ label: 'Whole team', hours: r.team, team: true }].concat(rows);
        const hours = hourRange(rows.map(x => x.hours));
        const c1 = css('--c1'), steps = [.12, .28, .46, .66, .9];
        const bg = v => +v ? rgba(c1, steps[Math.min(4, Math.ceil((+v) / mx * 5) - 1)]) : 'var(--mu)';
        /* Narrow cards (half width) get a shorter name column and a compact footer: bare numbers, the % is in the row label. */
        const narrow = !wd && (body.clientWidth - 128) / Math.max(1, hours.length) < 26;
        const lw = wd ? 44 : (narrow ? 96 : 128);
        const cols = 'grid-template-columns:' + lw + 'px repeat(' + hours.length + ',minmax(0,1fr))';
        let h = '<div class="dheatg"><div class="hg hd" style="' + cols + '"><span></span>' + hours.map(x => '<span>' + hr(x) + '</span>').join('') + '</div>';
        rows.forEach(x => {
            h += '<div class="hg' + (x.team ? ' team' : '') + '" style="' + cols + '"><span class="hl" title="' + esc(x.label) + '"><b>' + esc(x.label) + '</b>' + (tot(x) !== null ? '<i>' + fmt(tot(x), k) + '</i>' : '') + '</span>'
                + hours.map(hh => { const v = x.hours[hh]; return '<span class="hc"' + tipAttr(x.label + ', ' + hrLong(hh), [[c1, fmt(v, k), label(k)]]) + (+v ? drillAttr(specOf(id, Object.assign({ ms: k, hour: hh, t: [label(k), x.label, hrLong(hh)] }, x.team ? {} : { dim: r.dim, key: String(x.key) }))) : '') + ' style="background:' + bg(v) + '"></span>'; }).join('') + '</div>';
        });
        if (r.rate) h += '<div class="hg ft' + (narrow ? ' sm' : '') + '" style="' + cols + '"><span class="hl"><b>Connect %</b></span>' + hours.map(hh => '<span class="hv2"' + tipAttr(hrLong(hh), [[c1, (+r.rate[hh] ? Math.round(+r.rate[hh]) + '%' : '—'), 'Connect rate']]) + (+r.rate[hh] ? drillAttr(specOf(id, { ms: 'conn', hour: hh, t: ['Connected', hrLong(hh)] })) : '') + '>' + (+r.rate[hh] ? Math.round(+r.rate[hh]) + (narrow ? '' : '%') : '—') + '</span>').join('') + '</div>';
        h += '<div class="hs"><span>Less</span>' + ['var(--mu)'].concat(steps.map(a => rgba(c1, a))).map(x => '<i style="background:' + x + '"></i>').join('') + '<span>More</span></div></div>';
        body.innerHTML = h;
        return { sub: sub + '. Click a cell for the list' };
    }

    // Two donuts side by side ----------------------------------------------------
    const FIXED_COLORS = () => ({ ansok: P().s[5], npu: P().s[7], ncon: P().o, wrong: P().s[1], hot: P().s[7], warm: P().s[1], cold: P().s[0], '': P().o });
    function renderPair(id, c, def, r, body) {
        const fc = FIXED_COLORS();
        const parts = r.parts.map(p => ({ ...p, rows: p.rows.filter(x => +x.value), tot: sum(p.rows.map(x => x.value)) }));
        const sub = def.note || 'Call outcomes';
        if (!parts.some(p => p.tot)) return { sub, empty: true };
        body.innerHTML = '<div class="dpair' + (parts.length === 1 ? ' one' : '') + '">' + parts.map((p, i) => '<div class="pp"><div class="ring" data-i="' + i + '"></div><div class="pl">'
            + p.rows.map((x, j) => { const col = x.color || fc[x.key] || P().s[j % 8];
                return '<button type="button" class="slice hv"' + drillAttr(specOf(id, { ms: x.key, t: [x.label] })) + '><span class="sw" style="background:' + col + '"></span><span class="lb">' + esc(x.label) + '</span><strong>' + num(x.value) + '</strong></button>'; }).join('')
            + '</div></div>').join('') + '</div>';
        charts[id] = parts.map((p, i) => {
            const el = body.querySelector('.ring[data-i="' + i + '"]');
            if (!p.tot) { el.innerHTML = '<div class="dempty" style="height:150px">No data</div>'; return null; }
            const o = apexBase('donut', 'count');
            Object.assign(o, {
                series: p.rows.map(x => +x.value), labels: p.rows.map(x => x.label), colors: p.rows.map((x, j) => x.color || fc[x.key] || P().s[j % 8]),
                chart: Object.assign(o.chart, { height: 150, width: 150, events: { dataPointSelection: (e, ctx, cfg) => { const x = p.rows[cfg.dataPointIndex]; if (x) setTimeout(() => drill(specOf(id, { ms: x.key, t: [x.label] })), 0); } } }),
                stroke: { width: 2, colors: [css('--sf')] },
                plotOptions: { pie: { expandOnClick: false, donut: { size: '72%', labels: { show: true, name: { show: true, fontSize: '11px', color: css('--t2'), offsetY: 16 }, value: { show: true, fontSize: '19px', fontWeight: 700, color: css('--tx'), offsetY: -8, formatter: () => fmt(p.center.value, p.center.fmt) },
                    total: { show: true, showAlways: true, label: p.center.label, fontSize: '11px', color: css('--t2'), formatter: () => fmt(p.center.value, p.center.fmt) } } } } },
                grid: { padding: { left: 0, right: 0, top: 0, bottom: 0 } },
            });
            o.tooltip.y = { formatter: v => num(v) + ' · ' + Math.round(v / p.tot * 100) + '%' };
            const ch = new ApexCharts(el, o); ch.render(); return ch;
        }).filter(Boolean);
        return { sub: sub + '. Click an outcome for the list' };
    }

    // Follow-ups and talk time ---------------------------------------------------
    function renderFutalk(id, c, def, r, body) {
        const st = r.stats, pct = Math.max(0, Math.min(100, +st.fuR || 0)), R = 34, C = 2 * Math.PI * R;
        const hours = hourRange([r.hours.conn]);
        const sub = 'Follow-ups due in the period, and how long calls last by hour';
        const tiles = [['Done', st.fudone, '', 'fudone'], ['Due today', st.futoday, 'warn', 'futoday'], ['Pending', st.fupend, '', 'fupend'], ['Overdue', st.fuoverdue, 'warn', 'fuoverdue']];
        body.innerHTML = '<div class="dfut"><div class="top"><svg class="ringp" viewBox="0 0 80 80" role="img" aria-label="Follow-ups done"><circle cx="40" cy="40" r="' + R + '" fill="none" stroke="var(--mu)" stroke-width="7"></circle><circle cx="40" cy="40" r="' + R + '" fill="none" stroke="' + P().s[5] + '" stroke-width="7" stroke-linecap="round" stroke-dasharray="' + (C * pct / 100).toFixed(1) + ' ' + C.toFixed(1) + '" transform="rotate(-90 40 40)"></circle><text x="40" y="45" text-anchor="middle" font-size="16" font-weight="700" fill="' + css('--tx') + '">' + Math.round(pct) + '%</text></svg>'
            + '<div class="tiles">' + tiles.map(t => '<button type="button" class="tile ' + t[2] + '"' + drillAttr(specOf(id, { ms: t[3], t: ['Follow-ups ' + t[0].toLowerCase()] })) + '><b>' + num(t[1]) + '</b><span>' + t[0] + '</span></button>').join('') + '</div></div>'
            + '<div class="talk"><div class="th"><span class="cap">Avg talk time <i>(' + hrLong(hours[0]) + ' – ' + hrLong(hours[hours.length - 1]) + ')</i></span><b>' + dur(st.avgtalk) + '</b></div>'
            + '<div class="tm"><button type="button" class="cv"' + drillAttr(specOf(id, { ms: 'conn', t: ['Connected calls'] })) + '>' + num(st.conn) + ' connected</button> · ' + dur(st.talk) + ' talk</div><div class="apx"></div></div></div>';
        const dataH = hours.map(h => +r.hours.avgtalk[h] || 0);
        if (!sum(dataH)) { body.querySelector('.apx').innerHTML = '<div class="dempty" style="height:120px">No connected calls</div>'; return { sub }; }
        const ax = nice(Math.max(60, ...dataH));
        const o = apexBase('bar', 'avgtalk');
        Object.assign(o, {
            series: [{ name: 'Avg talk time', data: dataH }], colors: [P().s[2]],
            chart: Object.assign(o.chart, { height: 130 }),
            plotOptions: { bar: { columnWidth: '58%', borderRadius: 3, borderRadiusApplication: 'end' } },
            yaxis: { min: 0, max: ax.top, tickAmount: Math.min(ax.n, 3), labels: { style: { fontSize: '10px' }, formatter: v => axisFmt(v, 'avgtalk') } },
            grid: { borderColor: css('--gr'), padding: { left: 0, right: 4, top: -10, bottom: -6 } },
        });
        o.xaxis.categories = hours.map(hr);
        o.tooltip.x = { formatter: (v, ctx) => hrLong(hours[ctx.dataPointIndex]) + ' · ' + num(r.hours.conn[hours[ctx.dataPointIndex]]) + ' connected' };
        o.chart.events = { dataPointSelection: (e, ctx, cfg) => { const h = hours[cfg.dataPointIndex]; if (h !== undefined) setTimeout(() => drill(specOf(id, { ms: 'conn', hour: h, t: ['Connected calls', hrLong(h)] })), 0); } };
        charts[id] = new ApexCharts(body.querySelector('.apx'), o); charts[id].render();
        return { sub };
    }

    // Hourly dispositions: stacked columns ---------------------------------------
    function renderHstack(id, c, def, r, body) {
        const sub = 'Calls by hour, stacked by the outcome recorded';
        const ser = r.series.filter(x => sum(x.data));
        if (!ser.length) return { sub, empty: true };
        const hours = hourRange(ser.map(x => x.data));
        const colors = ser.map((x, i) => x.key === '__other' ? P().o : (x.color || P().s[i % 8]));
        const totals = hours.map(h => sum(ser.map(x => x.data[h])));
        const ax = nice(Math.max(1, ...totals));
        const o = apexBase('bar', 'allcalls');
        Object.assign(o, {
            series: ser.map(x => ({ name: x.label, data: hours.map(h => +x.data[h] || 0) })), colors,
            chart: Object.assign(o.chart, { stacked: true }),
            plotOptions: { bar: { columnWidth: colW(hours.length, 1), borderRadius: 2, borderRadiusApplication: 'end', borderRadiusWhenStacked: 'last' } },
            yaxis: yAxis(ax, 'allcalls'),
            stroke: { width: 1, colors: [css('--sf')] },
        });
        o.xaxis.categories = hours.map(hr);
        o.tooltip.shared = true; o.tooltip.intersect = false;
        o.tooltip.x = { formatter: (v, ctx) => hrLong(hours[ctx.dataPointIndex]) + ' · ' + num(totals[ctx.dataPointIndex]) + ' calls' };
        o.chart.events = { dataPointSelection: (e, ctx, cfg) => { const x = ser[cfg.seriesIndex], h = hours[cfg.dataPointIndex]; if (x && x.key !== '__other' && h !== undefined) setTimeout(() => drill(specOf(id, { ms: 'allcalls', dim: 'outcome', key: String(x.key), hour: h, t: [x.label, hrLong(h)] })), 0); } };
        mount(id, body, o);
        return { sub: sub + '. Click a segment for the list', legend: ser.map((x, i) => legendItem(x.label, num(x.total), colors[i])).join('') };
    }

    /* Lists show five rows a page. Returns the rows of the current page, their offset and the controls. */
    function paged(id, rows, per) {
        per = per || 5;
        const pages = Math.max(1, Math.ceil(rows.length / per)), pg = Math.min(pageOf[id] || 0, pages - 1), start = pg * per;
        const html = pages > 1 ? '<div class="pager"><span>' + (start + 1) + '–' + Math.min(rows.length, start + per) + ' of ' + rows.length + '</span><span class="pg">'
            + '<button type="button" data-act="page" data-id="' + id + '" data-v="' + (pg - 1) + '"' + (pg === 0 ? ' disabled' : '') + ' aria-label="Previous page">‹</button>'
            + Array.from({ length: pages }, (_, i) => '<button type="button" data-act="page" data-id="' + id + '" data-v="' + i + '" aria-pressed="' + (i === pg ? 'true' : 'false') + '">' + (i + 1) + '</button>').join('')
            + '<button type="button" data-act="page" data-id="' + id + '" data-v="' + (pg + 1) + '"' + (pg === pages - 1 ? ' disabled' : '') + ' aria-label="Next page">›</button></span></div>' : '';
        return { rows: rows.slice(start, start + per), start, html };
    }

    // Scorecard table -------------------------------------------------------------
    function renderTable(id, c, def, r, body) {
        if (def.table !== 'scorecard') return renderPlainTable(id, c, def, r, body);
        const rows = r.rows.slice().sort((a, b) => (+b.values.icR || 0) - (+a.values.icR || 0) || (+b.values.calls || 0) - (+a.values.calls || 0));
        const mxCalls = Math.max(1, ...rows.map(x => +x.values.calls || 0)), canF = !!r.filterKey;
        const pal = P(), tc = pal.s[2], nc = pal.s[4], gc = pal.s[5];
        const pgd = paged(id, rows);
        body.innerHTML = '<div class="dtable-wrap"><table class="dtable"><thead><tr><th>#</th><th>Telecaller</th><th class="n">Calls</th><th>Connected / not answered</th><th class="n">Leads</th><th class="n">Int.</th><th>Int. / connect</th><th class="n">SV</th></tr></thead><tbody>'
            + pgd.rows.map((x, i) => { const v = x.values, calls = +v.calls || 0, conn = +v.conn || 0, na = Math.max(0, calls - conn), ic = +v.icR || 0;
                const cv = (ms, text) => '<button type="button" class="cv" data-act="row" data-id="' + id + '" data-k="' + esc(x.key) + '" data-ms="' + ms + '">' + text + '</button>';
                return '<tr' + ((S.f[r.filterKey] || []).includes(String(x.key)) ? ' class="on"' : '') + '><td class="rk">' + (pgd.start + i + 1) + '</td><td><button type="button" class="nm" data-act="row" data-id="' + id + '" data-k="' + esc(x.key) + '" data-ms="leads">' + esc(x.label) + '</button></td><td class="n">' + cv('calls', num(calls)) + '</td>'
                    + '<td><span class="bar2" data-act="row" data-id="' + id + '" data-k="' + esc(x.key) + '" data-ms="conn"' + tipAttr(x.label, [[tc, num(conn), 'connected'], [nc, num(na), 'not answered']]) + '><i style="width:' + (conn / mxCalls * 100) + '%;background:' + tc + '"></i><i style="width:' + (na / mxCalls * 100) + '%;background:' + nc + '"></i></span></td>'
                    + '<td class="n">' + cv('leads', num(v.leads)) + '</td><td class="n">' + cv('interested', num(v.interested)) + '</td><td><span class="bar1"><i style="width:' + Math.min(100, ic) + '%;background:' + gc + '"></i></span><b>' + Math.round(ic) + '%</b></td><td class="n">' + cv('visited', num(v.visited)) + '</td></tr>'; }).join('')
            + '</tbody></table></div>' + pgd.html;
        return { sub: 'Ranked by interested leads per connected call. Click a number for the list', legend: legendItem('Connected', '', tc) + legendItem('Not answered', '', nc) + legendItem('SV = site visits', '', 'transparent') };
    }

    /* A plain measures-by-dimension table: one row per group, one column per series, totals underneath. */
    function renderPlainTable(id, c, def, r, body) {
        const keys = def.series, dl = DIMS[r.dim] || r.dim, canF = !!r.filterKey, rows = r.rows;
        const pgd = paged(id, rows);
        const totals = keys.map(k => fmtOf(k) === 'count' ? sum(rows.map(x => +x.values[k] || 0)) : null);
        body.innerHTML = '<div class="dtable-wrap"><table class="dtable"><thead><tr><th>' + esc(dl) + '</th>' + keys.map(k => '<th class="n">' + esc(label(k)) + '</th>').join('') + '</tr></thead><tbody>'
            + pgd.rows.map(x => '<tr' + (canF && (S.f[r.filterKey] || []).includes(String(x.key)) ? ' class="on"' : '') + '><td>' + (x.color ? '<span class="sw" style="background:' + x.color + '"></span>' : '') + '<button type="button" class="nm" data-act="row" data-id="' + id + '" data-k="' + esc(x.key) + '" data-ms="' + keys[0] + '">' + esc(x.label) + '</button></td>'
                + keys.map(k => '<td class="n">' + (+x.values[k] ? '<button type="button" class="cv" data-act="row" data-id="' + id + '" data-k="' + esc(x.key) + '" data-ms="' + k + '">' + fmt(x.values[k], k) + '</button>' : fmt(x.values[k], k)) + '</td>').join('') + '</tr>').join('')
            + (rows.length > 1 ? '<tr class="tot"><td>All</td>' + totals.map((t, i) => '<td class="n">' + (t === null ? '—' : fmt(t, keys[i])) + '</td>').join('') + '</tr>' : '')
            + '</tbody></table></div>' + pgd.html;
        return { sub: keys.map(label).join(', ') + ' by ' + dl.toLowerCase() + '. Click a number for the list' };
    }

    // Stacked bars ----------------------------------------------------------
    function renderStack(id, c, def, r, body) {
        const sub = (DIMS[r.by] || r.by) + ' split by ' + (DIMS[r.dim] || r.dim).toLowerCase();
        if (!r.rows.length) return { sub, empty: true };
        const pal = P(), col = i => r.legend[i].key === '' ? pal.o : pal.s[i % 8];
        const mx = Math.max(1, ...r.rows.map(x => +x.total));
        const canF = !!r.filterKey, pgd = paged(id, r.rows);
        body.innerHTML = '<div class="brows">' + pgd.rows.map(x => {
            const on = canF && (S.f[r.filterKey] || []).includes(String(x.key));
            return '<button type="button" class="brow hv' + (on ? ' on' : '') + '" data-act="row" data-id="' + id + '" data-k="' + esc(x.key) + '"' + tipAttr(x.label, x.segments.map((s, i) => [col(i), num(s.count), s.label])) + '>'
                + '<span class="lb">' + esc(x.label) + '</span><span class="track">' + x.segments.map((s, i) => s.count ? '<span data-seg="' + i + '" style="width:' + (s.count / mx * 100) + '%;background:' + col(i) + '"></span>' : '').join('') + '</span><span class="vl">' + num(x.total) + '</span></button>';
        }).join('') + '</div>' + pgd.html;
        return { sub: sub + '. Click a bar or a segment for the list', legend: r.legend.map((l, i) => legendItem(l.label, num(l.count), col(i))).join('') };
    }

    // Grouped: bars, columns, grouped columns, donut, scatter -------------------
    const SUBS = { fu: 'Follow-ups by state', appt: 'Appointments by status', lost: 'Reason recorded when the lead was closed', vdays: 'Days from enquiry to the first visit', wa: 'Furthest state of the WhatsApp conversation', talk: 'Connected calls by talk time' };
    function renderGrouped(id, c, def, r, body) {
        const dim = r.dim, dl = (DIMS[dim] || dim).toLowerCase(), canF = !!r.filterKey, pal = P();
        const t = c.type;
        const keys = t === 'group' ? def.series : t === 'scatter' ? def.scatter : [c.ms];
        const rows = r.rows;
        let sub = label(keys[0]) + ' by ' + dl;
        if (SUBS[dim] && t !== 'group') sub = SUBS[dim];
        if (dim === 'lage') sub = label(keys[0]) + ' by days since the lead came in';
        if (t === 'group') sub = 'Compared by ' + dl;
        if (t === 'scatter') sub = label(keys[0]) + ' against ' + label(keys[1]).toLowerCase() + ', one dot per ' + dl;
        if (!rows.length) return { sub, empty: true };
        if (t === 'table') return renderTable(id, c, def, r, body);
        const k = keys[0], f = fmtOf(k);
        const act = key => canF && (S.f[r.filterKey] || []).includes(String(key));
        const clickHint = '. Click one for the list';

        // Horizontal bars (also the fallback for donuts of rates)
        const rateLike = f === 'pct' || f === 'avg' || ['cpl', 'cpv', 'cpc'].includes(k);
        if (t === 'bar' || (t === 'donut' && rateLike)) {
            const mx = Math.max(1e-9, ...rows.map(x => +x.values[k] || 0)), pgd = paged(id, rows);
            body.innerHTML = '<div class="brows">' + pgd.rows.map(x => {
                const v = x.values[k];
                return '<button type="button" class="brow hv' + (act(x.key) ? ' on' : '') + '" data-act="row" data-id="' + id + '" data-k="' + esc(x.key) + '"' + tipAttr(x.label, [[css('--c1'), fmt(v, k), label(k)]]) + '>'
                    + '<span class="lb">' + esc(x.label) + '</span><span class="track"><span class="single" style="width:' + ((+v || 0) / mx * 100) + '%;background:var(--c1);min-width:' + (+v ? 2 : 0) + 'px"></span></span><span class="vl">' + fmt(v, k) + '</span></button>';
            }).join('') + '</div>' + pgd.html;
            return { sub: sub + clickHint };
        }

        if (t === 'col' || t === 'group') {
            const cats = rows.map(x => x.label);
            const series = keys.map((q, j) => ({ name: label(q), data: rows.map(x => x.values[q] == null ? 0 : +x.values[q]) }));
            const ax = nice(Math.max(1, ...series.flatMap(s => s.data)));
            const o = apexBase('bar', k);
            const single = keys.length === 1;
            Object.assign(o, {
                series, colors: single ? [pal.s[0]] : keys.map((q, j) => pal.s[j % 8]),
                plotOptions: { bar: { columnWidth: colW(rows.length, keys.length), borderRadius: 3, borderRadiusApplication: 'end', dataLabels: { position: 'top' } } },
                dataLabels: single && rows.length <= 9 ? { enabled: true, offsetY: -18, formatter: v => fmt(v, k), style: { fontSize: '10.5px', fontWeight: 600, colors: [css('--t2')] }, background: { enabled: false } } : { enabled: false },
                yaxis: yAxis(ax, k),
            });
            o.xaxis.categories = cats;
            o.xaxis.labels.hideOverlappingLabels = false;
            o.xaxis.labels.maxHeight = 44;
            if (!single) o.tooltip.y = { formatter: (v, ctx) => fmt(v, keys[ctx.seriesIndex]) };
            o.tooltip.shared = !single; o.tooltip.intersect = single;
            o.chart.events = { dataPointSelection: (e, ctx, cfg) => { const row = rows[cfg.dataPointIndex]; if (row) setTimeout(() => rowDrill(id, r, row.key, keys[cfg.seriesIndex] || k), 0); } };
            mount(id, body, o);
            const legend = single ? '' : keys.map((q, j) => legendItem(label(q), isAdditive(q) ? fmt(sum(rows.map(x => x.values[q])), q) : '', pal.s[j % 8])).join('');
            return { sub: sub + clickHint, legend };
        }

        if (t === 'donut') {
            const top = rows.slice(0, 7), rest = rows.slice(7), tot = sum(rows.map(x => x.values[k]));
            const slices = top.map((x, i) => ({ key: x.key, label: x.label, v: +x.values[k] || 0, color: x.color || pal.s[i % 8] }));
            if (rest.length) slices.push({ key: '__other', label: 'Other (' + rest.length + ')', v: sum(rest.map(x => x.values[k])), color: pal.o });
            if (!tot) return { sub, empty: true };
            const unit = dim === 'fu' ? 'follow-ups' : dim === 'appt' ? 'appointments' : label(k).toLowerCase();
            const extra = (def.extra || []).filter(q => rows.some(x => x.values[q] !== undefined));
            let table = '';
            if (extra.length) {
                const pgd = paged(id, rows), page = pgd.rows;
                const short = { contactR: 'Ans.', interested: 'Int.', dpl: 'Dials/lead' };
                table = '<table class="dtable mini"><thead><tr><th>' + esc(DIMS[dim] || dim) + '</th>' + extra.map(q => '<th class="n">' + esc(short[q] || label(q)) + '</th>').join('') + '</tr></thead><tbody>'
                    + page.map(x => '<tr' + (act(x.key) ? ' class="on"' : '') + '><td><button type="button" class="nm" data-act="row" data-id="' + id + '" data-k="' + esc(x.key) + '">' + esc(x.label) + '</button></td>'
                        + extra.map(q => '<td class="n">' + (q === 'dpl' ? '<span class="pillv ' + ((+x.values[q] || 0) > 5 ? 'warn' : 'good') + '">' + fmt(x.values[q], q) + '</span>' : '<button type="button" class="cv" data-act="row" data-id="' + id + '" data-k="' + esc(x.key) + '" data-ms="' + q + '">' + fmt(x.values[q], q) + '</button>') + '</td>').join('') + '</tr>').join('')
                    + '</tbody></table>' + pgd.html;
            }
            body.innerHTML = '<div class="ddonut' + (extra.length ? ' compact' : '') + '"><div class="ring"></div><div class="slices">' + slices.map(s =>
                '<button type="button" class="slice' + (s.key !== '__other' ? ' hv' : ' nf') + (act(s.key) ? ' on' : '') + '" data-act="row" data-id="' + id + '" data-k="' + esc(s.key) + '"><span class="sw" style="background:' + s.color + '"></span><span class="lb">' + esc(s.label) + '</span><strong>' + fmt(s.v, k) + '</strong><span class="pc">' + Math.round(s.v / tot * 100) + '%</span></button>').join('') + '</div></div>' + table;
            const ringPx = extra.length ? 120 : 170;
            const o = apexBase('donut', k);
            Object.assign(o, {
                series: slices.map(s => s.v), labels: slices.map(s => s.label), colors: slices.map(s => s.color),
                chart: Object.assign(o.chart, { height: ringPx, width: ringPx, events: { dataPointSelection: (e, ctx, cfg) => { const s = slices[cfg.dataPointIndex]; if (s) setTimeout(() => rowDrill(id, r, s.key, k), 0); } } }),
                stroke: { width: 2, colors: [css('--sf')] },
                plotOptions: { pie: { expandOnClick: false, donut: { size: '68%', labels: { show: true, name: { show: true, fontSize: '11px', color: css('--t2'), offsetY: extra.length ? 14 : 18 }, value: { show: true, fontSize: extra.length ? '16px' : '20px', fontWeight: 700, color: css('--tx'), offsetY: -8, formatter: v => fmt(v, k) },
                    total: { show: true, showAlways: true, label: unit, fontSize: '11px', color: css('--t2'), formatter: () => fmt(tot, k) } } } } },
                grid: { padding: { left: 0, right: 0, top: 0, bottom: 0 } },
            });
            o.tooltip.y = { formatter: v => fmt(v, k) + ' · ' + Math.round(v / tot * 100) + '%' };
            charts[id] = new ApexCharts(body.querySelector('.ring'), o);
            charts[id].render();
            return { sub: sub + clickHint };
        }

        if (t === 'scatter') {
            const [kx, ky] = keys;
            const pts = rows.map(x => ({ l: x.label, x: +x.values[kx] || 0, y: +x.values[ky] || 0 }));
            const ax = nice(Math.max(1, ...pts.map(p => p.y))), xx = nice(Math.max(1, ...pts.map(p => p.x)));
            body.innerHTML = '<div class="dscatter"><div class="pl">'
                + Array.from({ length: ax.n + 1 }, (_, i) => '<div class="tk" style="top:' + (100 - i / ax.n * 100) + '%"><span>' + axisFmt(ax.step * i, ky) + '</span></div>').join('')
                + pts.map(p => '<span class="dot" style="left:' + (p.x / xx.top * 100) + '%;top:' + (100 - p.y / ax.top * 100) + '%"' + tipAttr(p.l, [['transparent', fmt(p.x, kx), label(kx).toLowerCase()], [css('--c1'), fmt(p.y, ky), label(ky).toLowerCase()]]) + '><i></i><span>' + esc(p.l) + '</span></span>').join('')
                + '<span class="ax" style="left:0">0</span><span class="ax" style="right:0">' + axisFmt(xx.top, kx) + ' ' + label(kx).toLowerCase() + '</span><span class="ay">' + esc(label(ky)) + '</span></div></div>';
            return { sub };
        }
        return { sub, empty: 'This view is not available' };
    }

    // ------------------------------------------------------------------
    // Downloads
    // ------------------------------------------------------------------
    function csvRows(id) {
        const r = data[id], def = CARDS[id], c = cc(id, def.w);
        if (!r) return [];
        const cell = v => v === null || v === undefined ? '' : v;
        if (r.kind === 'time') return [['Period'].concat(def.series.map(label)).concat(S.cmp ? ['Previous ' + label(def.series[0])] : [])]
            .concat(r.labels.map((l, i) => [l].concat(def.series.map(k => cell(r.series[k][i]))).concat(S.cmp ? [cell(r.previous[def.series[0]][i])] : [])));
        if (r.kind === 'funnel') return [['Step', 'Count', '% of first']].concat(r.steps.map(s => [s.label, s.count, r.steps[0].count ? Math.round(s.count / r.steps[0].count * 1000) / 10 : 0]));
        if (r.kind === 'gauge') return [['Rate', 'Value', 'Previous period']].concat(r.items.map(m => [m.label, cell(m.value), cell(m.previous)]));
        if (r.kind === 'heat') return [[DIMS[r.dim] || r.dim].concat(Array.from({ length: 24 }, (_, h) => h + ':00'))].concat(r.team ? [['Whole team'].concat(r.team.map(cell))] : []).concat(r.rows.map(x => [x.label].concat(x.hours.map(cell)))).concat(r.rate ? [['Connect %'].concat(r.rate.map(cell))] : []);
        if (r.kind === 'pair') return [['Group', 'Item', 'Value']].concat(r.parts.flatMap(p => p.rows.map(x => [p.label, x.label, cell(x.value)])));
        if (r.kind === 'futalk') return [['Metric', 'Value']].concat(Object.keys(r.stats).map(q => [label(q), cell(r.stats[q])])).concat([[], ['Hour', 'Connected', 'Talk seconds', 'Avg talk seconds']]).concat(Array.from({ length: 24 }, (_, h) => [h + ':00', cell(r.hours.conn[h]), cell(r.hours.talk[h]), cell(r.hours.avgtalk[h])]));
        if (r.kind === 'hstack') return [['Hour'].concat(r.series.map(x => x.label))].concat(Array.from({ length: 24 }, (_, h) => [h + ':00'].concat(r.series.map(x => cell(x.data[h])))));
        if (r.kind === 'stack') return [[DIMS[r.dim] || r.dim, 'Total'].concat(r.legend.map(l => l.label))].concat(r.rows.map(x => [x.label, x.total].concat(x.segments.map(s => s.count))));
        const keys = ['group', 'table'].includes(c.type) ? def.series : c.type === 'scatter' ? def.scatter : [c.ms].concat(def.extra || []);
        return [[DIMS[r.dim] || r.dim].concat(keys.map(label))].concat(r.rows.map(x => [x.label].concat(keys.map(k => cell(x.values[k])))));
    }
    const csvText = rows => rows.map(row => row.map(v => { const s = String(v == null ? '' : v); return /[",\n]/.test(s) ? '"' + s.replace(/"/g, '""') + '"' : s; }).join(',')).join('\r\n');
    function download(name, content, mime) {
        const a = document.createElement('a');
        a.href = typeof content === 'string' && content.startsWith('data:') ? content : URL.createObjectURL(new Blob(['﻿' + content], { type: mime || 'text/csv;charset=utf-8' }));
        a.download = name; document.body.appendChild(a); a.click();
        setTimeout(() => { if (a.href.startsWith('blob:')) URL.revokeObjectURL(a.href); a.remove(); }, 500);
    }
    const slug = s => String(s).toLowerCase().replace(/[^a-z0-9]+/g, '-').replace(/^-|-$/g, '');
    const stamp = () => S.from + '_to_' + S.to;
    function downloadImage(id) {
        const def = CARDS[id], el = cardEl(id);
        if (charts[id]) {
            [].concat(charts[id])[0].dataURI({ scale: 2 }).then(u => download(slug(def.title) + '-' + stamp() + '.png', u.imgURI));
            return;
        }
        const svg = el && el.querySelector('svg.dfunnel');
        if (svg) {
            const clone = svg.cloneNode(true), bg = css('--sf');
            clone.setAttribute('width', 990); clone.setAttribute('height', 696);
            clone.querySelectorAll('text').forEach(t => t.setAttribute('font-family', 'Inter, Arial, sans-serif'));
            const blob = new Blob([new XMLSerializer().serializeToString(clone)], { type: 'image/svg+xml;charset=utf-8' }), url = URL.createObjectURL(blob), img = new Image();
            img.onload = () => {
                const cv = document.createElement('canvas'); cv.width = 1050; cv.height = 756;
                const ctx = cv.getContext('2d'); ctx.fillStyle = bg; ctx.fillRect(0, 0, cv.width, cv.height); ctx.drawImage(img, 30, 30);
                URL.revokeObjectURL(url); download(slug(def.title) + '-' + stamp() + '.png', cv.toDataURL('image/png'));
            };
            img.src = url;
            return;
        }
        say('Image download is available for line, column, donut and funnel charts. Use Download CSV for this one.');
    }
    function exportAll() {
        const list = ents().filter(x => !hidden(x.id) && data[x.id]);
        if (!list.length) { say('Nothing to export yet.'); return; }
        const parts = list.map(x => csvText([[CARDS[x.id].title]].concat(csvRows(x.id))));
        download('dashboard-' + slug(TABS[S.tab].label) + '-' + stamp() + '.csv', parts.join('\r\n\r\n'));
    }

    // ------------------------------------------------------------------
    // Actions
    // ------------------------------------------------------------------
    function refresh() {
        closePop();
        Object.keys(cache).forEach(k => delete cache[k]);
        Object.keys(optCache).forEach(k => delete optCache[k]);
        syncUrl();
        renderPresets(); renderFilterBtns();
        loadSummary();
        renderGrid();
    }
    function openMenu(btn, id) {
        const c = cc(id, (ents().find(x => x.id === id) || { w: CARDS[id].w }).w), baseW = (ents().find(x => x.id === id) || { w: CARDS[id].w }).w;
        openPop(btn, [
            { v: 'w', l: c.w === 12 ? 'Normal width' : 'Full width' },
            { v: 'csv', l: 'Download CSV' },
            { v: 'img', l: 'Download image' },
            { v: 'reset', l: 'Reset this card' },
            { v: 'hide', l: 'Hide card' },
        ], v => {
            if (v === 'w') { setCfg(id, { w: c.w === 12 ? baseW : 12 }); const el = cardEl(id); el.className = 'panel dcard s' + cc(id, baseW).w; if (data[id]) renderBody(id, cc(id, baseW)); }
            if (v === 'csv') { if (data[id]) download(slug(CARDS[id].title) + '-' + stamp() + '.csv', csvText(csvRows(id))); else say('This card has not loaded yet.'); }
            if (v === 'img') downloadImage(id);
            if (v === 'reset') { delete S.cfg[id]; save(); loadCard(id, baseW); }
            if (v === 'hide') { S.hide[S.tab] = S.hide[S.tab] || {}; S.hide[S.tab][id] = true; save(); renderTabs(); renderGrid(); renderSummary(); }
        });
    }
    function openCustomise(btn) {
        const items = ents().map(x => ({ v: x.id, l: CARDS[x.id].title, on: !hidden(x.id) }));
        openPop(btn, items, (v, it) => {
            S.hide[S.tab] = S.hide[S.tab] || {};
            if (S.hide[S.tab][v]) delete S.hide[S.tab][v]; else S.hide[S.tab][v] = true;
            it.on = !hidden(v);
            save(); renderTabs(); renderGrid(); renderSummary();
            return true;
        }, { head: 'Cards shown on this tab' });
    }

    root.addEventListener('click', e => {
        const b = e.target.closest('[data-act]'); if (!b || !root.contains(b)) return;
        const act = b.dataset.act, id = b.dataset.id;
        const baseW = id ? (ents().find(x => x.id === id) || { w: CARDS[id].w }).w : 0;
        switch (act) {
            case 'preset': { const p = presets()[+b.dataset.i]; S.from = p[1]; S.to = p[2]; fpFrom.setDate(S.from, false); fpTo.setDate(S.to, false); refresh(); break; }
            case 'filter': openFilter(b, b.dataset.key); break;
            case 'chip': toggleFilter(b.dataset.key, b.dataset.v); break;
            case 'reset': { S.f = {}; const p = presets()[3]; S.from = p[1]; S.to = p[2]; fpFrom.setDate(S.from, false); fpTo.setDate(S.to, false); refresh(); break; }
            case 'tab': S.tab = b.dataset.k; save(); closePop(); renderTabs(); renderGrid(); renderSummary(); break;
            case 'cmp': S.cmp = !S.cmp; save(); b.setAttribute('aria-pressed', S.cmp ? 'true' : 'false'); document.getElementById('dashCmpWord').textContent = S.cmp ? 'on' : 'off'; renderSummary(); ents().forEach(x => { if (data[x.id] && cardEl(x.id)) renderBody(x.id, cc(x.id, x.w)); }); break;
            case 'custom': openCustomise(b); break;
            case 'export': exportAll(); break;
            case 'kpi': {
                const k = b.dataset.k;
                if (!trendOn() || !CARDS.trend.series.includes(k)) return;
                const on = cc('trend', 8).on, next = on.includes(k) ? on.filter(x => x !== k) : on.concat(k);
                if (!next.length) return;
                setCfg('trend', { on: next }); renderSummary();
                if (data.trend && cardEl('trend')) renderBody('trend', cc('trend', baseW || 8));
                break;
            }
            case 'type': setCfg(id, { type: b.dataset.v }); loadCard(id, baseW); break;
            case 'ms': setCfg(id, { ms: b.dataset.v }); loadCard(id, baseW); break;
            case 'page': pageOf[id] = +b.dataset.v; if (data[id]) renderBody(id, cc(id, baseW)); break;
            case 'sel': {
                const c = cc(id, baseW), key = b.dataset.key;
                openPop(b, selectOptions(id, c, key), v => { setCfg(id, { [key]: v }); if (key === 'mode') { renderChrome(id, cc(id, baseW)); if (data[id]) renderBody(id, cc(id, baseW)); } else loadCard(id, baseW); });
                break;
            }
            case 'leg': {
                const c = cc(id, baseW), k = b.dataset.v, on = CARDS[id].series.filter(x => c.on.includes(x));
                const next = on.includes(k) ? on.filter(x => x !== k) : on.concat(k);
                if (!next.length) return;
                setCfg(id, { on: next }); renderBody(id, cc(id, baseW)); if (id === 'trend') renderSummary();
                break;
            }
            case 'row': {
                const r = data[id]; if (!r) break;
                const seg = e.target.closest('[data-seg]');
                const row = (r.rows || []).find(x => String(x.key) === b.dataset.k);
                const sg = seg && r.kind === 'stack' && row ? row.segments[+seg.dataset.seg] : null;
                rowDrill(id, r, b.dataset.k, b.dataset.ms, sg ? { by: r.by, bykey: String(sg.key), t: ['Leads', row.label, sg.label] } : null);
                break;
            }
            case 'drill': { try { drill(JSON.parse(b.dataset.spec)); } catch (x) { console.error(x); } break; }
            case 'menu': openMenu(b, id); break;
            case 'retry': loadCard(id, baseW); break;
        }
    });

    root.addEventListener('keydown', e => {
        if (e.key !== 'Enter' && e.key !== ' ') return;
        const el = e.target.closest('[role="button"][data-act]'); if (!el || el.tagName === 'BUTTON') return;
        e.preventDefault(); el.click();
    });

    // Theme changes repaint every chart with that theme's palette.
    new MutationObserver(() => { renderSummary(); ents().forEach(x => { if (data[x.id] && cardEl(x.id)) renderBody(x.id, cc(x.id, x.w)); }); })
        .observe(document.documentElement, { attributes: true, attributeFilter: ['data-bs-theme'] });

    // ------------------------------------------------------------------
    // Boot
    // ------------------------------------------------------------------
    const fpOpts = onChange => ({ dateFormat: 'Y-m-d', altInput: true, altFormat: 'd-m-Y', maxDate: 'today', allowInput: true, disableMobile: true, onChange });
    const fpFrom = flatpickr('#dashFrom', fpOpts((d, s) => { if (s && s !== S.from) { S.from = s; if (S.to < S.from) { S.to = S.from; fpTo.setDate(S.to, false); } refresh(); } }));
    const fpTo = flatpickr('#dashTo', fpOpts((d, s) => { if (s && s !== S.to) { S.to = s; if (S.from > S.to) { S.from = S.to; fpFrom.setDate(S.from, false); } refresh(); } }));
    fpFrom.setDate(S.from, false); fpTo.setDate(S.to, false);
    document.getElementById('dashCmp').setAttribute('aria-pressed', S.cmp ? 'true' : 'false');
    document.getElementById('dashCmpWord').textContent = S.cmp ? 'on' : 'off';
    renderPresets(); renderFilterBtns(); renderTabs();
    syncUrl();
    loadSummary();
    renderGrid();
})();
