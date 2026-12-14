/*
 * ID Card Printing System — Print + Analytics tabs
 * (docs/ID_CARD_PRINT_SYSTEM_PLAN.md §3, §6).
 *
 * Print tab: server-backed member list (PaginatedList →
 * api_id_card_print.php?action=members) with a persistent multi-select
 * across pages, sheet settings (bleed / cut marks / footer), the
 * render→rasterize→PDF pipeline (html2canvas scale 1 = 1011×638 px =
 * CR80 @300 DPI → jsPDF unit mm A4), mark-printed, manifest CSV and a
 * plain-paper calibration test sheet.
 *
 * Geometry comes from IdCardPrintSheet::layout() (server) — this file
 * never invents coordinates.
 *
 * Confirmations: DangerConfirm.ask only (no window.confirm/prompt).
 * CDN scripts (html2canvas + jsPDF, same URLs + SRI as view_id_card.php)
 * are injected lazily so the dashboard pays nothing until someone prints.
 */
(function () {
    'use strict';

    var API = '/admin/api_id_card_print.php';
    var LS_SETTINGS = 'fkss_idc_print_settings_v1';

    /* ── state ─────────────────────────────────────────────────────── */
    var selection = new Map();     // member id -> {id, member_code, name}
    var layoutCache = null;        // geometry JSON (per bleed value)
    var designsReady = false;
    var readiness = null;
    var printList = null;
    var statsPromise = null;
    var chartStatus = null;
    var chartDesigns = null;
    var chartJobs = null;
    var captureLibs = null;
    var activeTab = 'directory';

    /* ── tiny helpers ──────────────────────────────────────────────── */
    function $(id) { return document.getElementById(id); }
    function esc(v) {
        return String(v == null ? '' : v).replace(/[&<>"']/g, function (c) {
            return { '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c];
        });
    }
    function csrf() {
        var m = document.querySelector('meta[name="csrf-token"]');
        return m ? m.content : '';
    }
    function toast(msg, kind) {
        if (typeof showToast === 'function') showToast(msg, kind || 'info');
        else console.log('[idc-print]', msg);
    }
    function dcAsk(o) {
        if (window.DangerConfirm && window.DangerConfirm.ask) return window.DangerConfirm.ask(o);
        toast('The confirmation dialog did not load. Reload the page (Ctrl+F5) and try again.', 'error');
        return Promise.resolve(false);
    }
    function get(action, params) {
        var u = new URL(API, window.location.origin);
        u.searchParams.set('action', action);
        Object.keys(params || {}).forEach(function (k) {
            if (params[k] !== undefined && params[k] !== null) u.searchParams.set(k, String(params[k]));
        });
        return fetch(u.toString(), { credentials: 'same-origin', headers: { Accept: 'application/json' } })
            .then(function (r) { return r.json(); });
    }
    function post(action, fields) {
        var fd = new FormData();
        fd.append('action', action);
        fd.append('csrf_token', csrf());
        Object.keys(fields || {}).forEach(function (k) { fd.append(k, String(fields[k])); });
        return fetch(API, { method: 'POST', body: fd, credentials: 'same-origin' })
            .then(function (r) { return r.json(); })
            .then(function (d) {
                if (!d || d.status !== 'success') throw new Error((d && d.message) || 'Request failed.');
                return d;
            });
    }
    function postIds(action, ids, extra) {
        var fd = new FormData();
        fd.append('action', action);
        fd.append('csrf_token', csrf());
        ids.forEach(function (id) { fd.append('ids[]', String(id)); });
        Object.keys(extra || {}).forEach(function (k) { fd.append(k, String(extra[k])); });
        return fetch(API, { method: 'POST', body: fd, credentials: 'same-origin' })
            .then(function (r) { return r.json(); })
            .then(function (d) {
                if (!d || d.status !== 'success') throw new Error((d && d.message) || 'Request failed.');
                return d;
            });
    }
    function memberName(m) {
        return [m.student_name, m.father_name].filter(Boolean).join(' ') || ('#' + m.id);
    }
    function isExpiredGenerated(raw) {
        if (!raw) return false;
        var issued = new Date(String(raw).replace(' ', 'T'));
        if (Number.isNaN(issued.getTime())) return false;
        issued.setFullYear(issued.getFullYear() + 4);
        return issued.getTime() < Date.now();
    }
    function settings() {
        var defaults = { bleed: 1, marks: true, footer: true };
        try {
            var raw = JSON.parse(localStorage.getItem(LS_SETTINGS) || '{}');
            return {
                bleed: [0, 1, 2].indexOf(Number(raw.bleed)) >= 0 ? Number(raw.bleed) : 1,
                marks: raw.marks !== false,
                footer: raw.footer !== false
            };
        } catch (e) { return defaults; }
    }
    function saveSettings(next) {
        try { localStorage.setItem(LS_SETTINGS, JSON.stringify(next)); } catch (e) { /* private mode */ }
    }
    function chunks(arr, size) {
        var out = [];
        for (var i = 0; i < arr.length; i += size) out.push(arr.slice(i, i + size));
        return out;
    }
    function fmtDate(s) {
        if (!s) return '—';
        var d = new Date(String(s).replace(' ', 'T'));
        return Number.isNaN(d.getTime()) ? String(s) : d.toLocaleString();
    }

    /* ── lazy CDN libs (same URLs + SRI as view_id_card.php) ───────── */
    function loadScript(src, integrity) {
        return new Promise(function (resolve, reject) {
            var s = document.createElement('script');
            s.src = src;
            s.integrity = integrity;
            s.crossOrigin = 'anonymous';
            s.onload = resolve;
            s.onerror = function () { reject(new Error('Could not load ' + src.split('/').pop())); };
            document.head.appendChild(s);
        });
    }
    function ensureCaptureLibs() {
        if (captureLibs) return captureLibs;
        captureLibs = Promise.all([
            loadScript(
                'https://cdnjs.cloudflare.com/ajax/libs/html2canvas/1.4.1/html2canvas.min.js',
                'sha384-ZZ1pncU3bQe8y31yfZdMFdSpttDoPmOZg2wguVK9almUodir1PghgT0eY7Mrty8H'
            ),
            loadScript(
                'https://cdnjs.cloudflare.com/ajax/libs/jspdf/2.5.1/jspdf.umd.min.js',
                'sha384-JcnsjUPPylna1s1fvi1u12X5qjY5OL56iySh75FdtrwhO/SWXgMjoVqcKyIIWOLk'
            )
        ]).catch(function (e) {
            captureLibs = null;
            throw e;
        });
        return captureLibs;
    }

    /* ── tabs ──────────────────────────────────────────────────────── */
    function switchTab(name) {
        activeTab = name;
        ['directory', 'print', 'analytics'].forEach(function (tab) {
            var pane = $('idc-tab-' + tab);
            if (pane) pane.classList.toggle('hidden', tab !== name);
            var btn = document.querySelector('[data-idc-tab="' + tab + '"]');
            if (btn) {
                var on = tab === name;
                btn.classList.toggle('text-blue-700', on);
                btn.classList.toggle('border-blue-600', on);
                btn.classList.toggle('font-bold', on);
                btn.classList.toggle('text-slate-500', !on);
                btn.classList.toggle('border-transparent', !on);
                btn.setAttribute('aria-selected', on ? 'true' : 'false');
            }
        });
        if (name === 'print') ensurePrintTab();
        if (name === 'analytics') loadStats(true);
    }

    /* ── readiness gate ────────────────────────────────────────────── */
    function applyReadiness(kpis) {
        designsReady = !!(kpis && kpis.designs_ready && Number(kpis.designs_total) > 0);
        readiness = kpis || null;
        var banner = $('idcPrintBanner');
        var gen = $('btnGeneratePackage');
        if (banner) {
            banner.classList.toggle('hidden', designsReady);
            if (!designsReady && kpis) {
                banner.innerHTML = '<i class="fa-solid fa-triangle-exclamation"></i> '
                    + 'Printing blocked — upload front AND back artwork for every design '
                    + '(' + esc(kpis.designs_with_front) + '/' + esc(kpis.designs_total) + ' front, '
                    + esc(kpis.designs_with_back) + '/' + esc(kpis.designs_total) + ' back). '
                    + 'Super Admin → Branding → ID Card Designs · '
                    + 'ማተም ይቆማል — ሥዕሎቹ እስኪያልቁ ይጠብቁ።';
            }
        }
        if (gen) gen.disabled = !designsReady || selection.size === 0;
        renderTray();
    }

    function ensurePrintTab() {
        if (!printList) {
            var body = $('printMembersBody');
            var host = $('printMembersPagination');
            if (!body) return;
            printList = new PaginatedList({
                endpoint: API,
                bodyElement: body,
                loadMoreHost: host,
                noun: 'printable members',
                renderRow: buildPrintRow,
                getParams: function () {
                    var p = { action: 'members', card_status: 'generated' };
                    var search = $('printMemberSearch');
                    if (search && search.value.trim()) p.q = search.value.trim();
                    var ps = $('printStatusFilter');
                    if (ps && ps.value) p.print_status = ps.value;
                    var cs = $('printCardFilter');
                    if (cs && cs.value) p.card_status = cs.value;
                    return p;
                },
                pageSize: 50
            });
            var search = $('printMemberSearch');
            if (search) search.addEventListener('input', debounce(function () { printList.reset(); }, 300));
            ['printStatusFilter', 'printCardFilter'].forEach(function (id) {
                var el = $(id);
                if (el) el.addEventListener('change', function () { printList.reset(); });
            });
            var selectAll = $('printSelectAll');
            if (selectAll) selectAll.addEventListener('change', function () {
                document.querySelectorAll('#printMembersBody input[data-print-id]').forEach(function (box) {
                    var id = Number(box.getAttribute('data-print-id'));
                    var row = box.closest('tr');
                    var name = row ? (row.getAttribute('data-name') || '') : '';
                    var code = row ? (row.getAttribute('data-code') || '') : '';
                    if (selectAll.checked) selection.set(id, { id: id, member_code: code, name: name });
                    else selection.delete(id);
                    box.checked = selectAll.checked;
                });
                renderTray();
            });
            printList.reset();
        }
        refreshDesignGate();
        renderTray();
        applySettingsInputs();
    }

    function refreshDesignGate() {
        loadStats(false).then(function (d) { applyReadiness(d.kpis); }).catch(function () { /* banner keeps last state */ });
    }

    function debounce(fn, ms) {
        var t;
        return function () {
            var a = arguments, c = this;
            clearTimeout(t);
            t = setTimeout(function () { fn.apply(c, a); }, ms);
        };
    }

    /* ── print-tab rows ────────────────────────────────────────────── */
    function buildPrintRow(m) {
        var id = Number.parseInt(m.id, 10);
        if (!Number.isSafeInteger(id) || id <= 0) return document.createDocumentFragment();
        m.id = id;

        var row = document.createElement('tr');
        row.className = 'hover:bg-slate-50 transition';
        row.setAttribute('data-name', memberName(m));
        row.setAttribute('data-code', String(m.member_code || ''));

        // checkbox cell (only generated cards are printable)
        var tdCheck = document.createElement('td');
        tdCheck.className = 'px-3 py-2';
        var generated = m.id_card_status === 'generated';
        if (generated) {
            var box = document.createElement('input');
            box.type = 'checkbox';
            box.className = 'w-4 h-4 align-middle cursor-pointer';
            box.setAttribute('data-print-id', String(id));
            box.checked = selection.has(id);
            box.addEventListener('change', function () {
                if (box.checked) {
                    selection.set(id, { id: id, member_code: String(m.member_code || ''), name: memberName(m) });
                } else {
                    selection.delete(id);
                }
                renderTray();
            });
            tdCheck.appendChild(box);
        } else {
            var dash = document.createElement('span');
            dash.className = 'text-slate-300 text-xs';
            dash.textContent = '—';
            tdCheck.appendChild(dash);
        }
        row.appendChild(tdCheck);

        function cell(v, cls) {
            var td = document.createElement('td');
            td.className = cls;
            td.textContent = v == null || v === '' ? '—' : String(v);
            return td;
        }
        row.appendChild(cell(memberName(m), 'px-3 py-2 font-medium'));
        row.appendChild(cell(m.member_code || 'Pending', 'px-3 py-2 text-xs font-mono'));
        row.appendChild(cell(m.member_type === 'honorary' ? 'Honorary' : (m.registration_type || '—'), 'px-3 py-2 text-xs font-semibold text-slate-600'));

        var expired = generated && isExpiredGenerated(m.id_card_generated_at);
        var statusTd = document.createElement('td');
        statusTd.className = 'px-3 py-2 text-xs font-semibold ' + (expired ? 'text-red-700' : generated ? 'text-emerald-700' : 'text-amber-700');
        statusTd.textContent = expired ? 'EXPIRED' : generated ? 'Generated' : 'Not Created';
        row.appendChild(statusTd);

        var printed = !!m.id_card_printed_at;
        var printTd = document.createElement('td');
        printTd.className = 'px-3 py-2 text-xs font-semibold ' + (printed ? 'text-blue-700' : 'text-slate-400');
        printTd.textContent = printed ? ('Printed ' + fmtDate(m.id_card_printed_at)) : 'Pending';
        printTd.title = m.id_card_printed_at ? String(m.id_card_printed_at) : 'Never marked printed';
        row.appendChild(printTd);
        return row;
    }

    function renderTray() {
        var count = $('printTrayCount');
        if (count) count.textContent = String(selection.size);
        var tray = $('printTray');
        if (tray) tray.classList.toggle('hidden', selection.size === 0);
        var gen = $('btnGeneratePackage');
        var mark = $('btnMarkPrinted');
        var man = $('btnManifest');
        if (gen) gen.disabled = selection.size === 0 || !designsReady;
        if (mark) mark.disabled = selection.size === 0;
        if (man) man.disabled = selection.size === 0;
    }

    function applySettingsInputs() {
        var s = settings();
        var bleed = $('printBleed');
        if (bleed) bleed.value = String(s.bleed);
        var marks = $('printMarks');
        if (marks) marks.checked = s.marks;
        var footer = $('printFooter');
        if (footer) footer.checked = s.footer;
    }
    function readSettingsInputs() {
        var s = settings();
        var bleed = $('printBleed');
        if (bleed) s.bleed = [0, 1, 2].indexOf(Number(bleed.value)) >= 0 ? Number(bleed.value) : 1;
        var marks = $('printMarks');
        if (marks) s.marks = !!marks.checked;
        var footer = $('printFooter');
        if (footer) s.footer = !!footer.checked;
        saveSettings(s);
        layoutCache = null; // geometry depends on bleed
        return s;
    }

    /* ── progress UI ───────────────────────────────────────────────── */
    function showProgress(label) {
        var p = $('printProgress');
        if (!p) return;
        p.classList.remove('hidden');
        setProgress(0, label || 'Working…');
    }
    function setProgress(done, total, label) {
        var bar = $('printProgressBar');
        var text = $('printProgressLabel');
        var pct = total ? Math.round(done * 100 / total) : 0;
        if (bar) bar.style.width = pct + '%';
        if (text) text.textContent = label || (done + ' / ' + total);
    }
    function hideProgress() {
        var p = $('printProgress');
        if (p) p.classList.add('hidden');
    }

    /* ── geometry ──────────────────────────────────────────────────── */
    function getLayout(bleed) {
        var key = String(bleed);
        if (layoutCache && layoutCache.__bleed === key) return Promise.resolve(layoutCache);
        return get('sheet_layout', { bleed: bleed }).then(function (d) {
            if (!d || d.status !== 'success') throw new Error((d && d.message) || 'Could not read sheet layout.');
            d.layout.__bleed = key;
            layoutCache = d.layout;
            return d.layout;
        });
    }

    /* ── capture → PDF pipeline ────────────────────────────────────── */
    function mirrorCanvas(canvas) {
        var m = document.createElement('canvas');
        m.width = canvas.width;
        m.height = canvas.height;
        var ctx = m.getContext('2d');
        ctx.translate(canvas.width, 0);
        ctx.scale(-1, 1);
        ctx.drawImage(canvas, 0, 0);
        return m;
    }
    function swapArtworkToLocal(doc) {
        Array.prototype.forEach.call(doc.querySelectorAll('.id-design-art[data-local]'), function (img) {
            img.setAttribute('src', img.getAttribute('data-local'));
        });
    }
    function captureSide(host, html) {
        host.innerHTML = html;
        var card = host.querySelector('.id-card-template');
        if (!card) throw new Error('Rendered card fragment is missing its template.');
        return html2canvas(card, {
            scale: 1,                       // 1011×638 px = CR80 @ exactly 300 DPI
            useCORS: true,
            allowTaint: false,
            backgroundColor: '#ffffff',
            logging: false,
            width: 1011,
            height: 638,
            onclone: function (clonedDoc) { swapArtworkToLocal(clonedDoc); }
        });
    }

    function buildPdf(fragments, L, opts, onStep) {
        var jsPDF = window.jspdf.jsPDF;
        var pdf = new jsPDF({ unit: 'mm', format: 'a4', orientation: 'portrait', compress: true });
        var sheets = Math.ceil(fragments.length / L.members_per_sheet);
        for (var p = 1; p < sheets; p++) pdf.addPage('a4', 'portrait');

        var host = document.createElement('div');
        host.style.cssText = 'position:fixed;left:-10000px;top:0;width:1011px;height:638px;overflow:hidden;';
        document.body.appendChild(host);

        var chain = Promise.resolve();
        fragments.forEach(function (frag, index) {
            chain = chain.then(function () {
                var row = index % L.members_per_sheet;
                var frontSlot = L.slots[row * L.cols + 0];
                var backSlot = L.slots[row * L.cols + 1];
                // jsPDF: addPage() leaves the NEW page current — pin the
                // sheet before every draw or everything lands on the last page.
                pdf.setPage(Math.floor(index / L.members_per_sheet) + 1);

                return captureSide(host, frag.front).then(function (frontCanvas) {
                    pdf.addImage(frontCanvas.toDataURL('image/jpeg', 0.92), 'JPEG',
                        frontSlot.art.x, frontSlot.art.y, frontSlot.art.w, frontSlot.art.h);
                    return captureSide(host, frag.back);
                }).then(function (backCanvas) {
                    // Back is printed MIRRORED: flipping the right-hand
                    // cut piece left-to-right un-mirrors it behind its front.
                    var mirrored = mirrorCanvas(backCanvas);
                    pdf.addImage(mirrored.toDataURL('image/jpeg', 0.92), 'JPEG',
                        backSlot.art.x, backSlot.art.y, backSlot.art.w, backSlot.art.h);
                    if (onStep) onStep(index + 1, fragments.length);
                });
            });
        });

        return chain.then(function () {
            host.remove();
            if (opts.marks) drawTrimMarks(pdf, L, fragments.length);
            if (opts.footer) drawFooter(pdf, L, fragments);
            return pdf;
        }, function (err) {
            host.remove();
            throw err;
        });
    }

    function eachUsedSlot(L, memberCount, fn) {
        var sheets = Math.ceil(memberCount / L.members_per_sheet);
        for (var s = 0; s < sheets; s++) {
            var onSheet = Math.min(L.members_per_sheet, memberCount - s * L.members_per_sheet);
            for (var row = 0; row < onSheet; row++) {
                for (var col = 0; col < L.cols; col++) fn(L.slots[row * L.cols + col], s);
            }
        }
    }

    function drawTrimMarks(pdf, L, memberCount) {
        pdf.setDrawColor(17, 24, 39);      // #111827
        pdf.setLineWidth(0.088);           // ≈ 0.25 pt hairline
        if (typeof pdf.setLineDashPattern === 'function') pdf.setLineDashPattern([2, 1.5], 0);
        eachUsedSlot(L, memberCount, function (slot, sheetIndex) {
            pdf.setPage(sheetIndex + 1);   // marks belong to THEIR sheet
            pdf.rect(slot.trim.x, slot.trim.y, slot.trim.w, slot.trim.h, 'S');
        });
        if (typeof pdf.setLineDashPattern === 'function') pdf.setLineDashPattern([], 0);
        pdf.setLineWidth(0.2);
    }

    function drawFooter(pdf, L, fragments) {
        var sheets = Math.ceil(fragments.length / L.members_per_sheet);
        pdf.setTextColor(107, 114, 128);  // slate-500
        pdf.setFontSize(6);
        for (var s = 0; s < sheets; s++) {
            pdf.setPage(s + 1);
            var codes = fragments
                .slice(s * L.members_per_sheet, (s + 1) * L.members_per_sheet)
                .map(function (f) { return f.member_code || ('#' + f.id); });
            var line = 'FKSS ID Cards · Sheet ' + (s + 1) + '/' + sheets
                + ' · ' + codes.join(', ')
                + ' · Print at 100% — Actual Size';
            pdf.text(line, L.page.w / 2, L.footer_y, { align: 'center' });
        }
    }

    /* ── actions ───────────────────────────────────────────────────── */
    function generatePackage() {
        if (selection.size === 0) { toast('Select at least one member first.', 'warning'); return; }
        if (!designsReady) { toast('Printing blocked — upload the remaining card artworks first.', 'error'); return; }

        var ids = Array.from(selection.keys());
        var s = readSettingsInputs();
        var sheetCount = Math.ceil(ids.length / 5);

        dcAsk({
            tier: 'medium',
            title: 'Generate a print package for ' + ids.length + ' member(s)?',
            summary: 'A ' + sheetCount + '-sheet A4 PDF will download, then the members are marked printed.',
            intent: 'I want to print these cards',
            consequences: [
                ids.length + ' member(s) will be marked as PRINTED today (visible in Analytics).',
                'The PDF must be printed at 100% / Actual Size with Margins: None.'
            ],
            keeps: [
                'Nothing on the members changes except the print date.',
                'You can reprint the same members later from the manifest.'
            ],
            phrase: 'PRINT CARDS',
            confirmLabel: 'Generate & mark printed'
        }).then(function (ok) {
            if (!ok) return;
            runPackage(ids, s, sheetCount);
        });
    }

    function runPackage(ids, s, sheetCount) {
        showProgress();
        setProgress(0, ids.length, 'Loading sheet geometry…');
        var fragments = [];

        getLayout(s.bleed)
            .then(function (L) {
                var chain = Promise.resolve();
                chunks(ids, 50).forEach(function (chunk) {
                    chain = chain.then(function () {
                        return postIds('render_batch', chunk);
                    }).then(function (d) {
                        d.fragments.forEach(function (f) {
                            if (!f.ready) {
                                var err = new Error('Member ' + (f.member_code || '#' + f.id)
                                    + ' is not printable (' + (f.reason || 'not ready') + ').');
                                err.abort = true;
                                throw err;
                            }
                            fragments.push(f);
                        });
                    });
                });
                return chain.then(function () { return L; });
            })
            .then(function (L) {
                setProgress(0, fragments.length, 'Capturing cards at 300 DPI…');
                return ensureCaptureLibs().then(function () {
                    // The Ethiopic card font must be loaded before capture.
                    var fonts = (document.fonts && document.fonts.ready)
                        ? document.fonts.ready : Promise.resolve();
                    return fonts.then(function () {
                        return buildPdf(fragments, L, s, function (done, total) {
                            setProgress(done, total, 'Capturing cards at 300 DPI… ' + done + '/' + total);
                        });
                    });
                });
            })
            .then(function (pdf) {
                setProgress(fragments.length, fragments.length, 'Saving PDF…');
                var name = 'FKSS_ID_Cards_' + new Date().toISOString().slice(0, 10) + '.pdf';
                pdf.save(name);
                return postIds('mark_printed', ids, { bleed: s.bleed });
            })
            .then(function (d) {
                toast(d.message || 'Print package ready.', 'success');
                selection.clear();
                renderTray();
                if (printList) printList.reset();
                statsPromise = null;
                if (activeTab === 'analytics') loadStats(true);
            })
            .catch(function (err) {
                toast(err && err.message ? err.message : 'Could not generate the print package.', 'error');
            })
            .then(hideProgress);
    }

    function markPrintedOnly() {
        if (selection.size === 0) { toast('Select at least one member first.', 'warning'); return; }
        var ids = Array.from(selection.keys());
        var s = readSettingsInputs();
        dcAsk({
            tier: 'medium',
            title: 'Mark ' + ids.length + ' card(s) as printed?',
            summary: 'Use this when the cards were printed somewhere else (no PDF is generated).',
            intent: 'I want to mark these cards printed',
            consequences: ['The printed date is stamped on these members and appears in Analytics.'],
            keeps: ['No card files are generated or changed.'],
            phrase: 'MARK PRINTED',
            confirmLabel: 'Mark printed'
        }).then(function (ok) {
            if (!ok) return;
            return postIds('mark_printed', ids, { bleed: s.bleed }).then(function (d) {
                toast(d.message || 'Marked printed.', 'success');
                selection.clear();
                renderTray();
                if (printList) printList.reset();
                statsPromise = null;
            });
        }).catch(function (err) {
            toast(err && err.message ? err.message : 'Could not mark cards printed.', 'error');
        });
    }

    function downloadManifest() {
        if (selection.size === 0) return;
        var ids = Array.from(selection.keys());
        var rows = [['Sheet', 'Row', 'Member Code', 'Member Name']];
        ids.forEach(function (id, index) {
            var m = selection.get(id);
            rows.push([
                String(Math.floor(index / 5) + 1),
                String((index % 5) + 1),
                m.member_code || '',
                m.name || ''
            ]);
        });
        var csv = '\uFEFF' + rows.map(function (r) {
            return r.map(function (c) { return '"' + String(c).replace(/"/g, '""') + '"'; }).join(',');
        }).join('\r\n');
        var blob = new Blob([csv], { type: 'text/csv;charset=utf-8' });
        var a = document.createElement('a');
        a.href = URL.createObjectURL(blob);
        a.download = 'FKSS_ID_Card_Manifest_' + new Date().toISOString().slice(0, 10) + '.csv';
        a.click();
        setTimeout(function () { URL.revokeObjectURL(a.href); }, 5000);
        toast('Manifest downloaded — match sheet numbers to the PDF footer.', 'success');
    }

    function testSheet() {
        var s = readSettingsInputs();
        showProgress();
        setProgress(0, 1, 'Building the test sheet…');
        getLayout(s.bleed)
            .then(function (L) {
                return ensureCaptureLibs().then(function () { return L; });
            })
            .then(function (L) {
                var jsPDF = window.jspdf.jsPDF;
                var pdf = new jsPDF({ unit: 'mm', format: 'a4', orientation: 'portrait' });
                pdf.setDrawColor(17, 24, 39);
                pdf.setLineWidth(0.088);
                if (typeof pdf.setLineDashPattern === 'function') pdf.setLineDashPattern([2, 1.5], 0);
                for (var row = 0; row < L.rows; row++) {
                    for (var col = 0; col < L.cols; col++) {
                        var slot = L.slots[row * L.cols + col];
                        pdf.rect(slot.trim.x, slot.trim.y, slot.trim.w, slot.trim.h, 'S');
                        pdf.setFontSize(9);
                        pdf.setTextColor(60, 60, 60);
                        pdf.text((col === 0 ? 'FRONT' : 'BACK (mirrored)') + '  r' + (row + 1),
                            slot.trim.x + 4, slot.trim.y + 8);
                        pdf.setFontSize(7);
                        pdf.text('trim 85.6 x 54.0 mm', slot.trim.x + 4, slot.trim.y + 14);
                    }
                }
                if (typeof pdf.setLineDashPattern === 'function') pdf.setLineDashPattern([], 0);

                // 100 mm ruler in the bottom margin — the calibration check.
                var y = L.footer_y - 1;
                var x0 = (L.page.w - 100) / 2;
                pdf.setLineWidth(0.3);
                pdf.line(x0, y, x0 + 100, y);
                pdf.line(x0, y - 2, x0, y + 2);
                pdf.line(x0 + 50, y - 1.5, x0 + 50, y + 1.5);
                pdf.line(x0 + 100, y - 2, x0 + 100, y + 2);
                pdf.setFontSize(7);
                pdf.setTextColor(17, 24, 39);
                pdf.text('0', x0 - 1, y + 4.5, { align: 'center' });
                pdf.text('50', x0 + 50, y + 4.5, { align: 'center' });
                pdf.text('100 mm — measure this line; each card must be 85.6 mm wide',
                    x0 + 50, y + 7, { align: 'center' });
                pdf.setFontSize(6);
                pdf.setTextColor(107, 114, 128);
                pdf.text('FKSS test sheet · A4 · bleed ' + L.bleed + ' mm · print at 100% / Actual Size · Margins: None · Background graphics ON',
                    L.page.w / 2, L.page.h - 4, { align: 'center' });

                pdf.save('FKSS_ID_Card_Test_Sheet.pdf');
                setProgress(1, 1, 'Done');
                toast('Test sheet downloaded — print it on plain paper and check the ruler first.', 'success');
            })
            .catch(function (err) {
                toast(err && err.message ? err.message : 'Could not build the test sheet.', 'error');
            })
            .then(hideProgress);
    }

    /* ── Analytics ─────────────────────────────────────────────────── */
    function loadStats(force) {
        if (statsPromise && !force) return statsPromise;
        statsPromise = get('stats').then(function (d) {
            if (!d || d.status !== 'success') throw new Error((d && d.message) || 'Could not load statistics.');
            renderStats(d);
            applyReadiness(d.kpis);
            return d;
        }).catch(function (e) {
            statsPromise = null;
            throw e;
        });
        return statsPromise;
    }

    function kpiTile(icon, label, value, sub, color) {
        return '<div class="panel p-3 text-center">'
            + '<i class="fa-solid ' + icon + ' text-lg text-' + color + '-600"></i>'
            + '<div class="text-2xl font-bold text-slate-800 mt-1">' + esc(value) + '</div>'
            + '<div class="text-[11px] font-semibold uppercase tracking-wide text-slate-500">' + esc(label) + '</div>'
            + '<div class="text-[10px] text-slate-400 mt-0.5">' + esc(sub) + '</div>'
            + '</div>';
    }

    function renderStats(d) {
        var k = d.kpis;
        var host = $('idcKpis');
        if (host) {
            host.innerHTML = [
                kpiTile('fa-users', 'Eligible members', k.eligible, 'active + ID-card eligible', 'slate'),
                kpiTile('fa-id-card', 'Cards generated', k.generated, 'ready to print', 'emerald'),
                kpiTile('fa-print', 'Printed', k.printed, k.print_rate + '% of generated', 'blue'),
                kpiTile('fa-calendar-xmark', 'Expired', k.expired, 'renew before printing', 'rose'),
                kpiTile('fa-palette', 'Designs ready', (k.designs_with_front + k.designs_with_back) + '/' + (k.designs_total * 2),
                    k.designs_ready ? 'front + back complete' : 'artwork missing', 'amber')
            ].join('');
        }

        chartStatus = makeChart(chartStatus, 'idcChartStatus', {
            type: 'doughnut',
            data: {
                labels: d.charts.status_doughnut.labels,
                datasets: [{
                    data: d.charts.status_doughnut.values,
                    backgroundColor: ['#f59e0b', '#3b82f6', '#10b981'],
                    borderWidth: 2
                }]
            },
            options: { plugins: { legend: { position: 'bottom' } }, maintainAspectRatio: true }
        });

        chartDesigns = makeChart(chartDesigns, 'idcChartDesigns', {
            type: 'bar',
            data: {
                labels: d.charts.designs.labels,
                datasets: [{ label: 'Members', data: d.charts.designs.values, backgroundColor: '#6366f1' }]
            },
            options: {
                plugins: { legend: { display: false } },
                scales: { y: { beginAtZero: true, ticks: { precision: 0 } } },
                maintainAspectRatio: true
            }
        });

        chartJobs = makeChart(chartJobs, 'idcChartJobs', {
            type: 'bar',
            data: {
                labels: d.charts.jobs_by_month.labels,
                datasets: [{ label: 'Print jobs', data: d.charts.jobs_by_month.values, backgroundColor: '#0ea5e9' }]
            },
            options: {
                plugins: { legend: { display: false } },
                scales: { y: { beginAtZero: true, ticks: { precision: 0 } } },
                maintainAspectRatio: true
            }
        });

        var recent = $('idcRecentJobs');
        if (recent) {
            if (!d.recent_jobs.length) {
                recent.innerHTML = '<tr><td colspan="5" class="px-3 py-4 text-center text-slate-400 text-xs">No print jobs yet.</td></tr>';
            } else {
                recent.innerHTML = d.recent_jobs.map(function (job) {
                    return '<tr class="border-b border-slate-100 text-xs">'
                        + '<td class="px-3 py-2">' + esc(fmtDate(job.created_at)) + '</td>'
                        + '<td class="px-3 py-2">' + esc(job.operator) + '</td>'
                        + '<td class="px-3 py-2 text-center">' + esc(job.member_count) + '</td>'
                        + '<td class="px-3 py-2 text-center">' + esc(job.sheet_count) + '</td>'
                        + '<td class="px-3 py-2 text-center">' + esc(job.bleed_mm) + ' mm</td>'
                        + '</tr>';
                }).join('');
            }
        }
    }

    function makeChart(existing, canvasId, config) {
        var canvas = $(canvasId);
        if (!canvas || typeof window.Chart === 'undefined') return existing;
        if (existing) existing.destroy();
        return new window.Chart(canvas.getContext('2d'), config);
    }

    /* ── init ──────────────────────────────────────────────────────── */
    function init() {
        document.querySelectorAll('[data-idc-tab]').forEach(function (btn) {
            btn.addEventListener('click', function () { switchTab(btn.getAttribute('data-idc-tab')); });
        });

        var gen = $('btnGeneratePackage');
        if (gen) gen.addEventListener('click', generatePackage);
        var mark = $('btnMarkPrinted');
        if (mark) mark.addEventListener('click', markPrintedOnly);
        var man = $('btnManifest');
        if (man) man.addEventListener('click', downloadManifest);
        var test = $('btnTestSheet');
        if (test) test.addEventListener('click', testSheet);
        var clear = $('printTrayClear');
        if (clear) clear.addEventListener('click', function () {
            selection.clear();
            renderTray();
            document.querySelectorAll('#printMembersBody input[data-print-id]').forEach(function (b) { b.checked = false; });
            var all = $('printSelectAll');
            if (all) all.checked = false;
        });
        ['printBleed', 'printMarks', 'printFooter'].forEach(function (id) {
            var el = $(id);
            if (el) el.addEventListener('change', function () { readSettingsInputs(); });
        });

        renderTray();
        applySettingsInputs();

        // Landing on the section with ?section=idcards still opens Directory;
        // switching is handled by switchTab clicks above.
    }

    if (document.readyState === 'loading') document.addEventListener('DOMContentLoaded', init, { once: true });
    else init();
}());
