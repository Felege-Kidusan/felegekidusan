'use strict';
/* jsdom harness — ID card print pipeline (local verification; CI runs
 * the pytest pins instead). Run: npm i jsdom (anywhere) then
 * NODE_PATH=<that node_modules> node tests/js/id_card_print_harness.js
 * Covers: selection persistence -> readiness gate -> render_batch ->
 * html2canvas stub -> jsPDF stub (slot coords + per-sheet pages +
 * mirror + footer) -> mark_printed ordering -> manifest -> test sheet.
 *
 * jsdom harness — ID card print pipeline
 * selection persistence → readiness gate → render_batch → html2canvas
 * stub → jsPDF stub (slot coords + per-sheet pages + mirror + footer)
 * → mark_printed ordering → manifest CSV → test sheet.
 */
const { JSDOM } = require('jsdom');
const fs = require('fs');
const path = require('path');

const ROOT = path.resolve(__dirname, '..', '..');
const src = fs.readFileSync(path.join(ROOT, 'admin/js/id_card_print.js'), 'utf8');
/* Mirror of IdCardPrintSheet::layout(bleed=1) — the PHP side is pinned
 * separately by PrintGeometryHarnessTests; here the JS must agree. */
const PAGE_W = 210, PAGE_H = 297, TRIM_W = 85.6, TRIM_H = 54,
      COLS = 2, ROWS = 5, GUTTER = 2.5, BLEED = 1;
const GRID_W = COLS * TRIM_W + (COLS - 1) * GUTTER;
const GRID_H = ROWS * TRIM_H + (ROWS - 1) * GUTTER;
const MARGIN_X = (PAGE_W - GRID_W) / 2, MARGIN_Y = (PAGE_H - GRID_H) / 2;
const layout = {
    page: { w: PAGE_W, h: PAGE_H }, trim: { w: TRIM_W, h: TRIM_H },
    cols: COLS, rows: ROWS, members_per_sheet: ROWS, gutter: GUTTER,
    margin_x: MARGIN_X, margin_y: MARGIN_Y, grid: { w: GRID_W, h: GRID_H },
    bleed: BLEED, art_w: TRIM_W + 2 * BLEED, art_h: TRIM_H + 2 * BLEED,
    canvas: { w: 1011, h: 638 }, footer_y: 293, slots: []
};
for (let row = 0; row < ROWS; row++) {
    for (let col = 0; col < COLS; col++) {
        const tx = MARGIN_X + col * (TRIM_W + GUTTER);
        const ty = MARGIN_Y + row * (TRIM_H + GUTTER);
        layout.slots.push({
            row, col, side: col === 0 ? 'front' : 'back',
            trim: { x: tx, y: ty, w: TRIM_W, h: TRIM_H },
            art: { x: tx - BLEED, y: ty - BLEED, w: TRIM_W + 2 * BLEED, h: TRIM_H + 2 * BLEED }
        });
    }
}

let pass = 0, fail = 0;
function chk(cond, msg) {
    if (cond) { pass++; console.log('  ok  ' + msg); }
    else { fail++; console.log('FAIL  ' + msg); }
}

const MARKUP = `<!DOCTYPE html><html><head>
<meta name="csrf-token" content="TESTCSRF">
</head><body>
<div id="idCardTabs">
  <button data-idc-tab="directory" class="text-blue-700 border-blue-600 font-bold">Directory</button>
  <button data-idc-tab="print" class="text-slate-500 border-transparent">Print</button>
  <button data-idc-tab="analytics" class="text-slate-500 border-transparent">Analytics</button>
</div>
<div id="idc-tab-directory"><input id="idCardMemberSearch"><table><tbody id="idCardMembersBody"></tbody></table>
  <div id="idCardMembersPagination"></div></div>
<div id="idc-tab-print" class="hidden">
  <div id="idcPrintBanner" class="hidden"></div>
  <input id="printMemberSearch">
  <select id="printStatusFilter"><option value="">all</option><option value="pending" selected>pending</option><option value="printed">printed</option></select>
  <select id="printCardFilter"><option value="generated" selected>gen</option><option value="all">all</option></select>
  <div id="printTray" class="hidden"><span id="printTrayCount">0</span><button id="printTrayClear"></button></div>
  <input type="checkbox" id="printSelectAll">
  <table><tbody id="printMembersBody"></tbody></table>
  <div id="printMembersPagination"></div>
  <button id="btnGeneratePackage" disabled></button>
  <button id="btnMarkPrinted" disabled></button>
  <button id="btnManifest" disabled></button>
  <button id="btnTestSheet"></button>
  <div id="printProgress" class="hidden"><span id="printProgressLabel"></span><div id="printProgressBar"></div></div>
  <select id="printBleed"><option value="0">0</option><option value="1" selected>1</option><option value="2">2</option></select>
  <input type="checkbox" id="printMarks" checked>
  <input type="checkbox" id="printFooter" checked>
</div>
<div id="idc-tab-analytics" class="hidden">
  <div id="idcKpis"></div>
  <canvas id="idcChartStatus"></canvas><canvas id="idcChartDesigns"></canvas><canvas id="idcChartJobs"></canvas>
  <table><tbody id="idcRecentJobs"></tbody></table>
</div>
</body></html>`;

const dom = new JSDOM(MARKUP, { url: 'https://demo.example/admin/dashboards/hr-dept.php?section=idcards', runScripts: 'outside-only', pretendToBeVisual: true });
const { window } = dom;
const { document } = window;

/* ── fixtures ─────────────────────────────────────────────────── */
const FIXTURES = [];
for (let i = 1; i <= 7; i++) {
    FIXTURES.push({
        id: String(i), member_code: 'A-100' + i, student_name: 'Selam' + i, father_name: 'Abebe',
        registration_type: 'direct', member_type: 'regular',
        id_card_status: 'generated', id_card_generated_at: '2026-01-0' + ((i % 9) + 1),
        id_card_printed_at: i === 7 ? '2026-12-01 10:00:00' : null
    });
}
const STATS = {
    status: 'success',
    kpis: {
        eligible: 10, generated: 7, printed: 1, expired: 1, print_rate: 14,
        designs_ready: true, designs_total: 5, designs_with_front: 5, designs_with_back: 5
    },
    charts: {
        status_doughnut: { labels: ['a', 'b', 'c'], values: [3, 3, 1] },
        designs: { labels: ['Children', 'Youth'], values: [4, 3] },
        jobs_by_month: { labels: ['2026-07', '2026-08', '2026-09', '2026-10', '2026-11', '2026-12'], values: [0, 1, 0, 2, 1, 0] }
    },
    recent_jobs: [{ id: 3, member_count: 5, sheet_count: 1, bleed_mm: 1, created_at: '2026-12-01 09:00:00', operator: 'HR One' }]
};

const log = [];           // ordered event log
const imageCalls = [];    // {page,x,y,w,h}
const rectCalls = [];
const textCalls = [];
const saveCalls = [];

/* ── PaginatedList stub ───────────────────────────────────────── */
class PaginatedListStub {
    constructor(opts) { this.opts = opts; this.page = 1; }
    reset() {
        this.page = 1;
        const body = this.opts.bodyElement;
        body.innerHTML = '';
        FIXTURES.forEach((m, i) => {
            const row = this.opts.renderRow(m, i + 1);
            if (row && row.nodeType) body.appendChild(row);
        });
    }
}
window.PaginatedList = PaginatedListStub;

/* ── fetch stub ───────────────────────────────────────────────── */
window.fetch = async function (url, init) {
    const u = String(url);
    const isPost = init && init.method === 'POST';
    let action = '';
    if (isPost) {
        const fd = init.body;
        action = fd.get('action');
        const ids = fd.getAll('ids[]').map(Number);
        log.push('POST:' + action + ':ids=' + ids.join(','));
        if (action === 'render_batch') {
            return ok({
                status: 'success',
                fragments: ids.map(id => ({
                    id, member_code: 'A-100' + id, ready: true, reason: '',
                    front: '<div class="id-card-template id-design id-front">FRONT' + id + '</div>',
                    back: '<div class="id-card-template id-design id-back">BACK' + id + '</div>'
                })),
                readiness: { available: true, ready: true, total: 5, with_front: 5, with_back: 5 }
            });
        }
        if (action === 'mark_printed') {
            return ok({ status: 'success', message: ids.length + ' member card(s) marked printed across ' + Math.ceil(ids.length / 5) + ' sheet(s).', job: { id: 9 } });
        }
        return ok({ status: 'error', message: 'unexpected POST ' + action });
    }
    const q = new URL(u, 'https://demo.example');
    action = q.searchParams.get('action');
    log.push('GET:' + action);
    if (action === 'sheet_layout') return ok({ status: 'success', layout });
    if (action === 'stats') return ok(STATS);
    if (action === 'members') {
        return ok({ status: 'success', members: FIXTURES, total: FIXTURES.length, page: 1, pages: 1, limit: 50 });
    }
    return ok({ status: 'error', message: 'unexpected GET ' + action });
};
function ok(payload) {
    return {
        ok: true, status: 200,
        json: async () => payload,
        text: async () => JSON.stringify(payload)
    };
}

/* ── DangerConfirm / toast stubs ──────────────────────────────── */
const asks = [];
window.DangerConfirm = {
    ask(o) { asks.push(o); return Promise.resolve({ phrase: o.phrase, choice: true }); }
};
window.showToast = function (msg, kind) { log.push('TOAST:' + kind + ':' + String(msg).slice(0, 60)); };

/* ── CDN script loader interception ───────────────────────────── */
const origAppend = document.head.appendChild.bind(document.head);
document.head.appendChild = function (node) {
    if (node && node.tagName === 'SCRIPT' && String(node.src).includes('cdnjs')) {
        log.push('CDN:' + (String(node.src).includes('html2canvas') ? 'html2canvas' : 'jspdf'));
        queueMicrotask(() => node.onload && node.onload());
        return node;
    }
    return origAppend(node);
};

/* ── html2canvas stub (scale/width contract recorder) ─────────── */
const captureCalls = [];
window.html2canvas = function (el, opts) {
    captureCalls.push({ scale: opts.scale, width: opts.width, height: opts.height, hasSwap: typeof opts.onclone === 'function' });
    return Promise.resolve({
        width: opts.width, height: opts.height,
        toDataURL: () => 'data:image/jpeg;base64,STUB'
    });
};

/* ── canvas 2D context stub (mirror recorder) ─────────────────── */
const scaleCalls = [];
const FakeCtx = {
    translate() {}, drawImage() {},
    scale(x, y) { scaleCalls.push([x, y]); }
};
document.createElement = (function (orig) {
    return function (tag) {
        const el = orig.call(document, tag);
        if (String(tag).toLowerCase() === 'canvas') {
            el.getContext = () => FakeCtx;
            el.toDataURL = () => 'data:image/jpeg;base64,STUB';
        }
        return el;
    };
})(document.createElement.bind(document));

/* ── jsPDF stub ───────────────────────────────────────────────── */
class FakeJsPDF {
    constructor(opts) { this.opts = opts; this.page = 1; log.push('JSPDF:' + JSON.stringify({ unit: opts.unit, format: opts.format })); }
    addPage() { this.page++; }
    setPage(p) { this.page = p; }
    addImage(data, fmt, x, y, w, h) { imageCalls.push({ page: this.page, x, y, w, h, fmt }); }
    rect(x, y, w, h, style) { rectCalls.push({ page: this.page, x, y, w, h, style }); }
    text(s, x, y, o) { textCalls.push({ page: this.page, s: String(s), x, y, o }); }
    line() {} setDrawColor() {} setLineWidth() {} setLineDashPattern() {}
    setFontSize() {} setTextColor() {}
    save(name) { saveCalls.push(name); log.push('SAVE:' + name); }
}
window.jspdf = { jsPDF: FakeJsPDF };

/* ── URL blob stubs (manifest) ────────────────────────────────── */
const blobUrls = [];
window.URL.createObjectURL = (b) => { blobUrls.push(b); return 'blob:stub-' + blobUrls.length; };
window.URL.revokeObjectURL = () => {};

/* ── load the app ─────────────────────────────────────────────── */
window.eval(src);

function click(el) { el.dispatchEvent(new window.Event('click', { bubbles: true })); }
function change(el) { el.dispatchEvent(new window.Event('change', { bubbles: true })); }
const tick = () => new Promise(r => setTimeout(r, 0));
async function waitFor(pred, ms = 3000) {
    const t0 = Date.now();
    while (!pred()) {
        if (Date.now() - t0 > ms) throw new Error('timeout waiting');
        await new Promise(r => setTimeout(r, 10));
    }
}

(async function main() {
    // jsdom keeps readyState 'loading' briefly — wait for the app's init.
    await new Promise(r => {
        if (document.readyState !== 'loading') return r();
        document.addEventListener('DOMContentLoaded', () => r());
        setTimeout(r, 1000);
    });
    await tick();

    console.log('— init + tabs —');
    chk(document.querySelectorAll('[data-idc-tab]').length === 3, 'three tab buttons present');

    click(document.querySelector('[data-idc-tab="print"]'));
    await tick();
    chk(!document.getElementById('idc-tab-print').classList.contains('hidden'), 'print pane visible after click');
    chk(document.getElementById('idc-tab-directory').classList.contains('hidden'), 'directory pane hidden');
    chk(document.querySelector('[data-idc-tab="print"]').classList.contains('text-blue-700'), 'active tab styled');

    await tick(); await tick(); await tick();

    console.log('— rows + selection —');
    const boxes = [...document.querySelectorAll('#printMembersBody input[data-print-id]')];
    chk(boxes.length === 7, 'seven fixture rows rendered, got ' + boxes.length);
    chk(document.getElementById('idcPrintBanner').classList.contains('hidden'), 'readiness banner hidden when designs ready');
    chk(document.getElementById('btnGeneratePackage').disabled, 'generate disabled while selection is empty');

    // select members 1..7 (one is already printed — still selectable)
    boxes.forEach(b => { b.checked = true; change(b); });
    chk(document.getElementById('printTrayCount').textContent === '7', 'tray shows 7 selected');
    chk(!document.getElementById('printTray').classList.contains('hidden'), 'tray visible');
    chk(!document.getElementById('btnGeneratePackage').disabled, 'generate enabled with selection');

    // selection persists across a list re-render (filter change)
    change(document.getElementById('printStatusFilter'));
    await tick();
    const boxes2 = [...document.querySelectorAll('#printMembersBody input[data-print-id]')];
    chk(boxes2.length === 7 && boxes2.every(b => b.checked), 'selection persists across list reset');

    // select-all + clear
    const sa = document.getElementById('printSelectAll');
    sa.checked = false; change(sa);
    chk(document.getElementById('printTrayCount').textContent === '0', 'select-all off clears selection');
    sa.checked = true; change(sa);
    chk(document.getElementById('printTrayCount').textContent === '7', 'select-all on selects visible');
    click(document.getElementById('printTrayClear'));
    chk(document.getElementById('printTrayCount').textContent === '0', 'clear empties tray');
    // re-select for the package run
    [...document.querySelectorAll('#printMembersBody input[data-print-id]')].forEach(b => { b.checked = true; change(b); });

    console.log('— generate package —');
    const before = log.length;
    click(document.getElementById('btnGeneratePackage'));
    await waitFor(() => saveCalls.length === 1, 5000);
    await tick(); await tick(); await tick();

    chk(asks.length === 1 && asks[0].tier === 'medium', 'dcAsk medium confirmation used');
    chk(log.includes('CDN:html2canvas') && log.includes('CDN:jspdf'), 'lazy CDN libs injected with interception');
    chk(captureCalls.length === 14, '14 captures (7 members × 2 sides), got ' + captureCalls.length);
    chk(captureCalls.every(c => c.scale === 1 && c.width === 1011 && c.height === 638), 'every capture at scale 1 / 1011×638 (300 DPI)');
    chk(captureCalls.every(c => c.hasSwap), 'every capture swaps artwork to local in onclone');
    chk(scaleCalls.length === 7 && scaleCalls.every(([x, y]) => x === -1 && y === 1), '7 back-side canvas mirrors scale(-1,1)');

    chk(imageCalls.length === 14, '14 addImage calls, got ' + imageCalls.length);
    // sheet math: 7 members → 2 pages, page1 = 5 members (10 imgs), page2 = 2 (4 imgs)
    const p1 = imageCalls.filter(i => i.page === 1).length;
    const p2 = imageCalls.filter(i => i.page === 2).length;
    chk(p1 === 10 && p2 === 4, 'images distributed per sheet (10 + 4), got ' + p1 + ' + ' + p2);
    // exact geometry: row0 front art = (17.15, 7.5, 87.6, 56); row0 back = (105.25, 7.5)
    const f0 = imageCalls[0], b0 = imageCalls[1];
    chk(Math.abs(f0.x - 17.15) < 0.01 && Math.abs(f0.y - 7.5) < 0.01 && Math.abs(f0.w - 87.6) < 0.01 && Math.abs(f0.h - 56) < 0.01,
        'row0 front placed at bleed box (17.15, 7.5, 87.6, 56)');
    chk(Math.abs(b0.x - 105.25) < 0.01 && Math.abs(b0.y - 7.5) < 0.01, 'row0 back placed at right column (105.25, 7.5)');
    // row4 front y = 8.5 + 4*56.5 - 1 = 233.5
    const f4 = imageCalls[8];
    chk(Math.abs(f4.y - 233.5) < 0.01, 'row4 front y = 233.5 (fifth row), got ' + f4.y);
    chk(imageCalls.every(i => i.fmt === 'JPEG'), 'JPEG payloads');

    chk(rectCalls.length === 14, '14 dashed trim rects, got ' + rectCalls.length);
    chk(rectCalls.every(r => r.style === 'S' && Math.abs(r.w - 85.6) < 0.01 && Math.abs(r.h - 54) < 0.01), 'trim rects are exact CR80 outlines');
    const rp1 = rectCalls.filter(r => r.page === 1).length, rp2 = rectCalls.filter(r => r.page === 2).length;
    chk(rp1 === 10 && rp2 === 4, 'trim rects per sheet (10 + 4), got ' + rp1 + ' + ' + rp2);

    const footers = textCalls.filter(t => t.s.includes('FKSS ID Cards'));
    chk(footers.length === 2, 'footer on both sheets, got ' + footers.length);
    chk(footers[0].s.includes('Sheet 1/2') && footers[0].s.includes('A-1001') && footers[0].s.includes('Print at 100%'), 'footer carries sheet n/N + codes + 100%');
    chk(footers[0].page === 1 && footers[1].page === 2, 'each footer on its own page');

    chk(saveCalls[0] === 'FKSS_ID_Cards_' + new Date().toISOString().slice(0, 10) + '.pdf', 'PDF filename dated: ' + saveCalls[0]);

    const saveIdx = log.indexOf('SAVE:' + saveCalls[0]);
    const markIdx = log.findIndex(l => l.startsWith('POST:mark_printed'));
    chk(markIdx > saveIdx, 'mark_printed happens AFTER pdf.save (order in log)');
    chk(log.slice(markIdx).some(l => l.startsWith('TOAST:success')), 'success toast after marking printed');
    chk(document.getElementById('printTrayCount').textContent === '0', 'selection cleared after package');

    console.log('— manifest CSV —');
    // re-select two members for the manifest
    const boxes3 = [...document.querySelectorAll('#printMembersBody input[data-print-id]')];
    boxes3[0].checked = true; change(boxes3[0]);
    boxes3[1].checked = true; change(boxes3[1]);
    click(document.getElementById('btnManifest'));
    await tick();
    chk(blobUrls.length === 1, 'manifest Blob created');
    chk(log.some(l => l.startsWith('TOAST:success') && l.includes('Manifest')), 'manifest toast shown');

    console.log('— test sheet —');
    click(document.getElementById('btnTestSheet'));
    await waitFor(() => saveCalls.length === 2, 5000);
    await tick();
    chk(saveCalls[1] === 'FKSS_ID_Card_Test_Sheet.pdf', 'test sheet saved: ' + saveCalls[1]);
    const testRects = rectCalls.slice(14);
    chk(testRects.length === 10, 'test sheet draws all 10 trim frames, got ' + testRects.length);
    chk(textCalls.some(t => t.s.includes('100 mm') && t.s.includes('85.6')), 'test sheet carries the 100 mm ruler label + 85.6 check');
    chk(log.some(l => l.startsWith('TOAST:success') && l.includes('Test sheet')), 'test sheet toast');

    console.log('— analytics tab —');
    click(document.querySelector('[data-idc-tab="analytics"]'));
    await tick(); await tick();
    const kpis = document.getElementById('idcKpis').innerHTML;
    chk(kpis.includes('Eligible members') && kpis.includes('Printed'), 'KPI tiles rendered');
    chk(document.getElementById('idcRecentJobs').innerHTML.includes('HR One'), 'recent jobs row rendered');
    chk(log.includes('GET:stats'), 'stats fetched for analytics');

    console.log('\n' + pass + ' passed, ' + fail + ' failed');
    process.exit(fail ? 1 : 0);
})().catch(e => { console.error('HARNESS ERROR:', e); process.exit(1); });
