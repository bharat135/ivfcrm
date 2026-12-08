@extends('layouts.app')

@section('title', 'Dashboard')

@section('breadcrumb')
    <li class="breadcrumb-item active">Dashboard</li>
@endsection

@push('styles')
<style>
/* The dashboard: a filter bar, KPI tiles and a 12-column grid of chart cards.
   Colours come from the design-system tokens; the chart palette is fixed per
   theme (validated for colour-vision deficiency) and mirrored in dashboard.js. */
.dash{--sf:var(--fui-surface);--mu:var(--fui-surface-muted);--bd:var(--fui-border);--gr:var(--fui-border-subtle);--tx:var(--fui-ink);--t2:var(--fui-ink-muted);
  --acb:#e8f1fd;--act:#1a5fb8;--up:var(--fui-green-700);--dn:var(--fui-red-700);--upb:var(--fui-green-50);--dnb:var(--fui-red-50);--sol:var(--fui-ink);--sot:var(--fui-ink-invert);
  --c1:#257de0;--c2:#f47230;--c3:#00b894;--c4:#f2a600;--c5:#ee7fac;--c6:#008a17;--c7:#6a4ce2;--c8:#ec4647;--c0:#9aa1ac;--sh:var(--fui-shadow-xs);
  font-size:13px;line-height:1.4;display:flex;flex-direction:column;gap:12px;color:var(--tx)}
[data-bs-theme="dark"] .dash{--acb:#15304f;--act:#8fc0f8;--c1:#338ced;--c2:#e76624;--c3:#00a888;--c4:#d28e05;--c5:#e24d8b;--c6:#0aac23;--c7:#9887ef;--c8:#eb6263;--c0:#7b828c;--sh:none}
.dash button{font:inherit;color:inherit;cursor:pointer;background:none;border:0;padding:0}
.dash button:focus-visible,.dash input:focus-visible{outline:2px solid var(--c1);outline-offset:1px}
.dash .hv:hover{background:var(--mu)!important}
.dash .mk:hover{filter:brightness(1.08)}
.dash .panel{background:var(--sf);border:1px solid var(--bd);border-radius:12px;box-shadow:var(--sh)}
.dash .btn-ghost{height:32px;padding:0 12px;border:1px solid var(--bd);border-radius:8px;background:var(--sf);font-weight:500;font-size:12.5px;box-shadow:var(--sh);display:inline-flex;align-items:center;gap:6px;white-space:nowrap}
.dash .btn-ghost[aria-pressed="true"]{background:var(--acb);color:var(--act);border-color:var(--acb)}
.dash .btn-solid{height:32px;padding:0 14px;border-radius:8px;background:var(--sol);color:var(--sot);font-weight:600;font-size:12.5px;display:inline-flex;align-items:center;gap:6px;text-decoration:none}
.dash .btn-solid:hover{color:var(--sot);filter:brightness(1.1)}
.dash-head{display:flex;flex-wrap:wrap;gap:10px;align-items:center;justify-content:space-between}
.dash-head h1{margin:0;font-size:20px;font-weight:700;letter-spacing:-.02em}
.dash-head .range{color:var(--t2);font-size:12px;margin-top:2px}
.dash-actions{display:flex;flex-wrap:wrap;gap:8px;align-items:center}
/* Filter bar */
.dash-filters{padding:10px 12px;display:flex;flex-direction:column;gap:8px}
.dash-filters .row1,.dash-filters .row2,.dash-filters .chips{display:flex;flex-wrap:wrap;gap:6px;align-items:center}
.dash-filters .row1{gap:8px}
.seg{display:flex;flex-wrap:wrap;gap:2px;background:var(--mu);border-radius:8px;padding:2px}
.seg button{height:26px;padding:0 10px;border-radius:6px;font-size:12px;font-weight:500;color:var(--t2)}
.seg button[aria-pressed="true"]{background:var(--sf);color:var(--tx);box-shadow:0 1px 2px rgba(0,0,0,.14)}
.dash-filters label.dt{display:flex;gap:6px;align-items:center;font-size:12px;color:var(--t2)}
.dash-filters label.dt input{height:30px;width:112px;box-sizing:border-box;border:1px solid var(--bd);border-radius:7px;background:var(--sf);color:var(--tx);padding:0 8px;font-size:12px}
.dash-filters .match{margin-left:auto;font-size:12px;color:var(--t2)}
.fbtn{height:30px;padding:0 10px;border:1px solid var(--bd);border-radius:7px;background:var(--sf);font-size:12px;font-weight:500;white-space:nowrap;display:inline-flex;align-items:center;gap:5px}
.fbtn.on{border-color:var(--c1);background:var(--acb);color:var(--act)}
.fbtn .car{opacity:.7;font-size:10px}
.dash-filters .lnk{height:30px;padding:0 10px;border-radius:7px;color:var(--act);font-size:12px;font-weight:500}
.chip{height:24px;padding:0 9px;border-radius:99px;background:var(--acb);color:var(--act);font-size:11.5px;font-weight:500;display:inline-flex;align-items:center;gap:4px}
/* Tabs */
.dash-tabs{display:flex;flex-wrap:wrap;gap:3px;padding:3px;align-self:flex-start;border-radius:10px}
.dash-tabs button{height:30px;padding:0 12px;border-radius:7px;font-size:12.5px;font-weight:600;color:var(--t2);display:flex;gap:6px;align-items:center}
.dash-tabs button[aria-pressed="true"]{background:var(--sol);color:var(--sot)}
.dash-tabs .n{font-size:10.5px;font-weight:600;padding:0 5px;border-radius:99px;background:var(--mu);color:var(--t2)}
.dash-tabs button[aria-pressed="true"] .n{background:rgba(128,128,128,.35);color:var(--sot)}
/* KPIs */
.dash-k{display:grid;gap:12px;grid-template-columns:repeat(6,minmax(0,1fr))}
.kpi{text-align:left;background:var(--sf);border:1px solid var(--bd);border-radius:12px;padding:10px 12px;display:flex;flex-direction:column;gap:3px;min-width:0;box-shadow:var(--sh)}
.kpi[aria-pressed="true"]{border-color:var(--c1)}
.kpi .top{display:flex;width:100%;justify-content:space-between;gap:6px;font-size:12px;color:var(--t2)}
.kpi .top .nm{display:flex;gap:6px;align-items:center;min-width:0;white-space:nowrap;overflow:hidden;text-overflow:ellipsis}
.kpi .sw{width:8px;height:8px;border-radius:2px;flex:none}
.kpi .mid{display:flex;width:100%;align-items:flex-end;justify-content:space-between;gap:8px}
.kpi .val{font-size:24px;font-weight:700;letter-spacing:-.03em;line-height:1.15}
.kpi svg{width:46%;height:28px}
.kpi .bot{display:flex;gap:6px;align-items:center;min-height:18px;font-size:11.5px}
.kpi .pill{font-weight:600;padding:1px 6px;border-radius:99px}
.kpi .pill.up{background:var(--upb);color:var(--up)}.kpi .pill.dn{background:var(--dnb);color:var(--dn)}
.kpi .was{color:var(--t2)}
.dash-minis{padding:8px 4px;display:flex;flex-wrap:wrap;row-gap:6px}
.dash-minis .m{flex:1 1 100px;padding:2px 12px;border-left:1px solid var(--bd)}
.dash-minis .m:first-child{border-left-color:transparent}
.dash-minis .l{font-size:11.5px;color:var(--t2);white-space:nowrap}
.dash-minis .v{font-size:15px;font-weight:600}
.dash-minis .v.bad{color:var(--dn)}
/* Cards grid */
.dash-grid{display:grid;gap:12px;grid-template-columns:repeat(12,minmax(0,1fr))}
.s4{grid-column:span 4}.s6{grid-column:span 6}.s8{grid-column:span 8}.s12{grid-column:span 12}
@media(max-width:1180px){.s4,.s6,.s8{grid-column:span 6}.dash-k{grid-template-columns:repeat(3,minmax(0,1fr))}}
@media(max-width:780px){.s4,.s6,.s8,.s12{grid-column:span 12}.dash-k{grid-template-columns:repeat(2,minmax(0,1fr))}}
.dcard{position:relative;padding:12px;display:flex;flex-direction:column;gap:8px;min-width:0;box-sizing:border-box}
.dcard .hd{display:flex;gap:8px;align-items:flex-start;justify-content:space-between}
.dcard h2{margin:0;font-size:13.5px;font-weight:600;letter-spacing:-.01em}
.dcard .dsub{font-size:11.5px;color:var(--t2);min-height:16px}
.dcard .dnote{font-size:11px;color:var(--t2);font-style:italic}
.dcard .tools{display:flex;gap:4px;align-items:center;flex:none}
.tseg{display:flex;background:var(--mu);border-radius:7px;padding:2px}
.tseg button{width:26px;height:24px;border-radius:5px;display:grid;place-items:center;color:var(--t2)}
.tseg button[aria-pressed="true"]{background:var(--sf);color:var(--tx);box-shadow:0 1px 2px rgba(0,0,0,.12)}
.dcard .more{width:28px;height:28px;border-radius:6px;color:var(--t2);display:grid;place-items:center}
.dcard .sels{display:flex;flex-wrap:wrap;gap:5px}
.sbtn{height:26px;padding:0 8px;border-radius:6px;background:var(--mu);color:var(--t2);font-size:11.5px;white-space:nowrap;display:inline-flex;align-items:center;gap:4px}
.sbtn.on{background:var(--acb);color:var(--act)}
.dcard .dlegend{display:flex;flex-wrap:wrap;gap:2px 4px}
.dcard .dlegend:empty{display:none}
.lg{display:inline-flex;gap:6px;align-items:center;height:24px;padding:0 6px;border-radius:6px;font-size:11.5px;color:var(--t2)}
.lg .sw{width:10px;height:10px;border-radius:2px;flex:none}
.lg .sw.ln{height:3px}
.lg.off .sw{background:var(--bd)!important}.lg.off span.t{text-decoration:line-through}
.lg strong{color:var(--tx)}
.dbody{position:relative;min-height:220px;display:flex;flex-direction:column;justify-content:center}
.dbody.loading{opacity:.45;transition:opacity .2s}
.dbody .apexcharts-canvas{margin:0 auto}
.dempty{height:220px;display:flex;flex-direction:column;align-items:center;justify-content:center;gap:6px;color:var(--t2);font-size:12.5px;text-align:center}
.dempty i{font-size:26px;opacity:.5}
/* HTML chart forms */
.brows{display:flex;flex-direction:column;gap:1px}
.brow{display:grid;grid-template-columns:minmax(84px,32%) minmax(0,1fr) 64px;gap:8px;align-items:center;height:26px;padding:0 4px;border-radius:6px;text-align:left;font-size:12px;width:100%}
.brow.on{background:var(--acb)}
.brow.nf{cursor:default}
.brow .lb{white-space:nowrap;overflow:hidden;text-overflow:ellipsis}
.brow .track{display:flex;gap:2px;height:12px}
.brow .track span{border-radius:2px}
.brow .track span.single{border-radius:0 4px 4px 0}
.brow .vl{text-align:right;font-weight:600;font-variant-numeric:tabular-nums}
.ddonut{display:flex;flex-wrap:wrap;gap:14px;align-items:center;justify-content:center}
.ddonut .ring{width:170px;height:170px;flex:none}
.ddonut .slices{flex:1 1 170px;min-width:0;display:flex;flex-direction:column;gap:1px}
.slice{display:flex;gap:8px;align-items:center;height:26px;padding:0 5px;border-radius:6px;font-size:12px;text-align:left;width:100%}
.slice.on{background:var(--acb)}
.slice .sw{width:9px;height:9px;border-radius:2px;flex:none}
.slice .lb{flex:1;min-width:0;white-space:nowrap;overflow:hidden;text-overflow:ellipsis}
.slice .pc{width:34px;text-align:right;color:var(--t2)}
.dfunnel{width:100%;height:auto;display:block;overflow:visible;max-height:260px}
.dfunnel text{font-family:inherit}
.dfunnel polygon:hover{filter:brightness(1.08)}
.dheat{display:flex;flex-direction:column;justify-content:center;gap:3px}
.dheat .hr{display:flex;gap:2px;align-items:center}
.dheat .hl{flex:none;font-size:11px;color:var(--t2);white-space:nowrap;overflow:hidden;text-overflow:ellipsis}
.dheat .hc{flex:1 1 0;height:22px;border-radius:3px}
.dheat .hc:hover{filter:brightness(1.08);outline:1px solid var(--t2)}
.dheat .hx{display:flex;justify-content:space-between;font-size:11px;color:var(--t2)}
.dheat .hs{display:flex;gap:6px;align-items:center;justify-content:flex-end;font-size:11px;color:var(--t2)}
.dheat .hs i{width:90px;height:8px;border-radius:4px;display:block}
.dgauges{display:flex;flex-direction:column;justify-content:space-around;gap:8px;min-height:220px}
.gauge{display:flex;flex-direction:column;gap:4px}
.gauge .r{display:flex;justify-content:space-between;font-size:12px}
.gauge .d{font-size:11px}
.gauge .d.up{color:var(--up)}.gauge .d.dn{color:var(--dn)}
.gauge .bar{height:8px;border-radius:4px;background:var(--acb)}
.gauge .bar i{display:block;height:8px;border-radius:4px;background:var(--c1)}
.dscatter{position:relative;height:220px;padding:18px 70px 24px 42px;box-sizing:border-box}
.dscatter .pl{position:relative;height:100%;border-left:1px solid var(--bd);border-bottom:1px solid var(--bd)}
.dscatter .tk{position:absolute;left:0;right:0;border-top:1px solid var(--gr)}
.dscatter .tk span{position:absolute;right:100%;top:-8px;margin-right:6px;font-size:11px;color:var(--t2)}
.dscatter .dot{position:absolute;width:26px;height:26px;margin:-13px 0 0 -13px;display:grid;place-items:center}
.dscatter .dot i{width:11px;height:11px;border-radius:50%;background:var(--c1);box-shadow:0 0 0 2px var(--sf)}
.dscatter .dot span{position:absolute;left:22px;top:5px;font-size:11px;white-space:nowrap;color:var(--t2)}
.dscatter .ax{position:absolute;top:100%;margin-top:4px;font-size:11px;color:var(--t2)}
.dscatter .ay{position:absolute;left:4px;top:-17px;font-size:11px;color:var(--t2)}
/* Popover + tooltip */
#dashPop{position:fixed;z-index:1060;min-width:180px;max-width:300px;max-height:min(360px,70vh);overflow:auto;background:var(--fui-surface);color:var(--fui-ink);border:1px solid var(--fui-border);border-radius:10px;box-shadow:0 12px 28px rgba(0,0,0,.16);padding:6px;display:flex;flex-direction:column;font-size:12.5px}
#dashPop .pi{display:flex;gap:8px;align-items:center;min-height:30px;padding:4px 8px;border:0;border-radius:6px;background:transparent;font:inherit;color:inherit;text-align:left;cursor:pointer;width:100%}
#dashPop .pi:hover{background:var(--fui-surface-muted)}
#dashPop .pi .mk{width:14px;color:var(--act,#1a5fb8);font-weight:700;flex:none}
#dashPop .pi .t{flex:1;min-width:0}
#dashPop .pi .ct{color:var(--fui-ink-muted);font-size:11.5px}
#dashPop .ph{font-size:11.5px;color:var(--fui-ink-muted);padding:4px 8px 6px}
#dashTip{position:fixed;z-index:1070;pointer-events:none;background:var(--fui-ink);color:var(--fui-ink-invert);border-radius:8px;padding:7px 10px;font-size:11.5px;box-shadow:0 6px 18px rgba(0,0,0,.2);white-space:nowrap;display:none}
#dashTip .tt{opacity:.8;margin-bottom:2px}
#dashTip .tr{display:flex;gap:8px;align-items:center}
#dashTip .tr i{width:10px;height:3px;display:block;flex:none}
#dashTip .tr span{opacity:.85}
.dash .apexcharts-tooltip{font-family:inherit}
/* Segmented measure switch, heat grid, donut pair, follow-ups & talk, tables */
.tseg.sgm button{width:auto;padding:0 10px;font-size:11.5px;font-weight:500}
.dheatg{display:flex;flex-direction:column;gap:3px}
.dheatg .hg{display:grid;gap:3px;align-items:center}
.dheatg .hg.hd span{font-size:10.5px;color:var(--t2);text-align:center}
.dheatg .hg.team{padding-bottom:3px;border-bottom:1px dashed var(--bd);margin-bottom:2px}
.dheatg .hl{min-width:0;padding-right:8px;line-height:1.15}
.dheatg .hl b{display:block;font-size:12px;font-weight:600;white-space:nowrap;overflow:hidden;text-overflow:ellipsis}
.dheatg .hl i{display:block;font-style:normal;font-size:10.5px;color:var(--t2)}
.dheatg .hc{height:26px;border-radius:5px;min-width:0}
.dheatg .hc:hover{filter:brightness(1.08);outline:1px solid var(--t2)}
.dheatg .ft .hv2{font-size:10.5px;color:var(--t2);text-align:center;font-variant-numeric:tabular-nums}
.dheatg .ft{padding-top:3px;border-top:1px dashed var(--bd)}
.dheatg .ft.sm .hv2{font-size:9.5px;letter-spacing:-.02em;overflow:hidden}
.dheatg .hs{display:flex;gap:4px;align-items:center;justify-content:flex-end;font-size:11px;color:var(--t2);margin-top:4px}
.dheatg .hs i{width:14px;height:12px;border-radius:3px;display:block}
.dheatg .hs span:first-child{margin-right:3px}.dheatg .hs span:last-child{margin-left:3px}
.dpair{display:grid;grid-template-columns:repeat(2,minmax(0,1fr));gap:12px;min-height:220px}
.dpair.one{grid-template-columns:minmax(0,1fr);justify-items:center}
.dpair.one .pp{flex-direction:row;align-items:center;gap:18px;width:100%;max-width:360px}
.dpair.one .pl{flex:1}
.dpair .pp{display:flex;flex-direction:column;align-items:center;gap:6px;min-width:0}
.dpair .ring{width:150px;height:150px}
.dpair .pl{display:flex;flex-direction:column;gap:1px;width:100%}
.dpair .slice{height:24px;font-size:11.5px}
.dfut{display:flex;flex-direction:column;gap:10px;min-height:220px}
.dfut .top{display:flex;gap:12px;align-items:center}
.dfut .ringp{width:92px;height:92px;flex:none}
.dfut .tiles{flex:1;display:grid;grid-template-columns:repeat(2,minmax(0,1fr));gap:6px}
.dfut .tile{background:var(--mu);border-radius:8px;padding:7px 10px;display:flex;flex-direction:column;gap:1px}
.dfut .tile b{font-size:17px;font-weight:700;letter-spacing:-.02em;line-height:1.1}
.dfut .tile span{font-size:11px;color:var(--t2)}
.dfut .tile.warn{background:var(--dnb)}.dfut .tile.warn b{color:var(--dn)}
.dfut .talk{border-top:1px solid var(--bd);padding-top:8px}
.dfut .th{display:flex;justify-content:space-between;align-items:baseline}
.dfut .cap{font-size:10.5px;font-weight:700;letter-spacing:.06em;text-transform:uppercase;color:var(--t2)}
.dfut .cap i{font-style:normal;font-weight:500;letter-spacing:0;text-transform:none}
.dfut .th b{font-size:17px;font-weight:700;letter-spacing:-.02em}
.dfut .tm{font-size:11px;color:var(--t2);margin-bottom:2px}
.dtable-wrap{overflow-x:auto}
.dtable{width:100%;border-collapse:collapse;font-size:12.5px}
.dtable th{font-size:10.5px;font-weight:700;letter-spacing:.06em;text-transform:uppercase;color:var(--t2);text-align:left;padding:6px 8px;border-bottom:1px solid var(--bd);white-space:nowrap}
.dtable td{padding:7px 8px;border-bottom:1px solid var(--gr);vertical-align:middle}
.dtable tr:last-child td{border-bottom:0}
.dtable .n{text-align:right;font-variant-numeric:tabular-nums}
.dtable .rk{color:var(--t2);width:28px}
.dtable tr.on td{background:var(--acb)}
.dtable tr.tot td{font-weight:600;border-top:1px solid var(--bd);color:var(--t2)}
.dtable td .sw{display:inline-block;width:9px;height:9px;border-radius:2px;margin-right:6px;vertical-align:-1px}
.dtable .nm{font-weight:600;text-align:left;border-radius:4px;padding:1px 4px;margin:-1px -4px}
.dtable .nm:not(.nf):hover{background:var(--mu)}
.dtable .nm.nf{cursor:default}
.dtable .bar2{display:flex;gap:1px;height:9px;min-width:120px;border-radius:5px;overflow:hidden;background:var(--mu)}
.dtable .bar2 i{display:block;height:100%}
.dtable .bar1{display:inline-block;width:92px;height:9px;border-radius:5px;background:var(--mu);overflow:hidden;vertical-align:middle;margin-right:8px}
.dtable .bar1 i{display:block;height:100%;border-radius:5px}
.dtable.mini{margin-top:8px;font-size:12px}
.dtable.mini td{padding:6px 6px}
.ddonut.compact{gap:10px;min-height:0}
.ddonut.compact .ring{width:120px;height:120px}
.ddonut.compact .slice{height:23px;font-size:11.5px}
.pillv{display:inline-block;padding:1px 7px;border-radius:99px;font-weight:600;font-size:11.5px}
.pillv.good{background:var(--upb);color:var(--up)}.pillv.warn{background:#fdebd6;color:#b54708}
[data-bs-theme="dark"] .pillv.warn{background:#3a2a14;color:#f5b36b}
.pager{display:flex;justify-content:space-between;align-items:center;font-size:11.5px;color:var(--t2);margin-top:6px}
.pager .pg{display:flex;gap:3px}
.pager .pg button{min-width:24px;height:24px;padding:0 6px;border:1px solid var(--bd);border-radius:5px;font-size:11.5px;color:var(--t2)}
.pager .pg button[aria-pressed="true"]{background:var(--act);color:#fff;border-color:var(--act)}
.pager .pg button:disabled{opacity:.4;cursor:default}
/* Every number opens the list behind it. */
.kpi{cursor:pointer}
.kpi .val:hover,.dash-minis button.v:hover{text-decoration:underline;text-decoration-thickness:1.5px;text-underline-offset:3px}
.dash-minis button.v{display:block}
.dtable .cv{border-radius:4px;padding:1px 4px;margin:-1px -4px;font-variant-numeric:tabular-nums}
.dtable .cv:hover{background:var(--mu);text-decoration:underline}
.dtable .bar2[data-act]{cursor:pointer}
.dheatg .hc[data-act],.dheatg .hv2[data-act]{cursor:pointer}
.dheatg .hv2[data-act]:hover{text-decoration:underline}
.dfunnel g[data-act]{cursor:pointer}.dfunnel g[data-act]:hover polygon{filter:brightness(1.08)}
.gauge[data-act]{cursor:pointer;border-radius:6px;padding:3px 6px;margin:-3px -6px}.gauge[data-act]:hover{background:var(--mu)}
.dfut .tile[data-act]{cursor:pointer;text-align:left}.dfut .tile[data-act]:hover{filter:brightness(.96)}
.brow .track span[data-seg]{cursor:pointer}.brow .track span[data-seg]:hover{filter:brightness(1.12)}
/* The modal borrows the dashboard's tokens via the .dash class; Bootstrap must still keep it hidden until shown. */
.modal.dash{display:none;gap:0}
#dashRec .modal-content{background:var(--sf);color:var(--tx);border-color:var(--bd);border-radius:14px}
#dashRec .modal-header{border-bottom-color:var(--bd);align-items:flex-start;gap:12px;padding:14px 18px}
#dashRec .modal-title{font-size:15px;font-weight:700;letter-spacing:-.01em}
#dashRec .modal-footer{border-top-color:var(--bd);padding:8px 18px}
#dashRec .modal-body{padding:0 18px 8px}
#dashRec .dtable td{padding:8px 8px}
#dashRec .dtable a{font-weight:600;color:var(--act);text-decoration:none}#dashRec .dtable a:hover{text-decoration:underline}
#dashRec .dtable .mut{color:var(--t2)}
#dashRec .dtable .st{display:inline-block;padding:1px 7px;border-radius:99px;font-size:11px;font-weight:600;background:var(--mu);text-transform:capitalize}
#dashRec .dempty{min-height:160px}
#dashRec .form-control{font-size:12.5px}
</style>
@endpush

@section('content')
<div class="dash" id="dash">
    <div class="dash-head">
        <div style="min-width:0">
            <h1>Dashboard</h1>
            <div class="range" id="dashRange">Leads created in the last 30 days</div>
        </div>
        <div class="dash-actions">
            <button type="button" class="btn-ghost hv" data-act="cmp" id="dashCmp" aria-pressed="true">Compare <span id="dashCmpWord">on</span></button>
            <button type="button" class="btn-ghost hv" data-act="custom" aria-haspopup="true">Customise cards</button>
            <button type="button" class="btn-ghost hv" data-act="export" title="Download every card on this tab as CSV"><i class="bi bi-download"></i> Export</button>
            <a href="{{ route('leads.create') }}" class="btn-solid mk"><i class="bi bi-plus-lg"></i> New lead</a>
        </div>
    </div>

    <section class="panel dash-filters" aria-label="Filters">
        <div class="row1">
            <div class="seg" id="dashPresets"></div>
            <label class="dt">From <input type="text" id="dashFrom" aria-label="From date"></label>
            <label class="dt">To <input type="text" id="dashTo" aria-label="To date"></label>
            <div class="match"><strong id="dashMatch" style="color:var(--tx)">…</strong> leads match</div>
        </div>
        <div class="row2" id="dashFilterBtns"></div>
        <div class="chips" id="dashChips" hidden></div>
    </section>

    <div class="panel dash-tabs" id="dashTabs" role="tablist"></div>

    <div class="dash-k" id="dashKpis"></div>
    <div class="panel dash-minis" id="dashMinis"></div>

    <div class="dash-grid" id="dashGrid"></div>
    <div id="dashNoCards" class="text-center py-5" style="color:var(--t2)" hidden>Every card on this tab is hidden. Use Customise cards to bring them back.</div>
</div>
<div id="dashTip" role="tooltip"></div>
<div class="modal fade dash" id="dashRec" tabindex="-1" aria-labelledby="dashRecTitle" aria-hidden="true">
    <div class="modal-dialog modal-xl modal-dialog-scrollable">
        <div class="modal-content">
            <div class="modal-header">
                <div style="min-width:0">
                    <h5 class="modal-title" id="dashRecTitle"></h5>
                    <div class="small" id="dashRecSub" style="color:var(--t2)"></div>
                </div>
                <div class="d-flex gap-2 align-items-center ms-auto flex-shrink-0">
                    <input type="search" class="form-control form-control-sm" id="dashRecSearch" placeholder="Search name, mobile, agent…" style="width:220px" aria-label="Search the list">
                    <button type="button" class="btn btn-sm btn-outline-secondary" id="dashRecFilter" hidden>Filter dashboard</button>
                    <button type="button" class="btn btn-sm btn-outline-secondary" id="dashRecCsv">CSV</button>
                    <button type="button" class="btn-close ms-1" data-bs-dismiss="modal" aria-label="Close"></button>
                </div>
            </div>
            <div class="modal-body" id="dashRecBody"></div>
            <div class="modal-footer justify-content-between">
                <span id="dashRecCount" class="small" style="color:var(--t2)"></span>
                <div id="dashRecPager"></div>
            </div>
        </div>
    </div>
</div>
@endsection

@push('scripts')
<script>
window.DASH = {
    config:  @json($config),
    filters: @json($filters),
    options: @json($options),
    urls: {
        summary: @json(route('dashboard.summary')),
        card:    @json(route('dashboard.card', ['id' => '__ID__'])),
        options: @json(route('dashboard.options', ['key' => '__KEY__'])),
        records: @json(route('dashboard.records')),
        lead:    @json(route('leads.show', ['lead' => '__ID__'])),
        page:    @json(route('dashboard')),
    },
};
</script>
<script src="{{ asset('js/dashboard.js') }}?v={{ @filemtime(public_path('js/dashboard.js')) ?: '1' }}"></script>
@endpush
