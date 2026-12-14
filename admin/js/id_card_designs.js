/**
 * ID Card Designs v2 manager — super-admin → Branding section.
 * Plan: docs/ID_CARD_DESIGNS_V2_DESIGN.md (§8 editor UX).
 *
 * Boots via window.bootIdDesigns (called by the super-admin branding
 * switch hook; DOMContentLoaded fallback below — both idempotent).
 * Uses the shared PHP renderer through preview_design.php so the canvas
 * is pixel-identical to the printed card (single implementation).
 */
(function () {
    'use strict';

    // Registry order — mirrors IdCardDesignService::FIELD_KEYS (parity is
    // test-pinned). Front first, back second.
    var FRONT_FIELDS = ['photo', 'full_name', 'christian_name', 'gender', 'age', 'member_code',
        'logo', 'seal', 'sig_head', 'sig_admin', 'sig_head_text', 'sig_admin_text'];
    var BACK_FIELDS = ['phone', 'address', 'emergency_name', 'emergency_phone', 'issue_date',
        'expiry_date', 'qr', 'qr_hint', 'foot_back'];
    var FIELD_LABELS = {
        photo: 'Photo', full_name: 'Full name', christian_name: 'Christian name', gender: 'Gender',
        age: 'Age', member_code: 'Member code', logo: 'Logo', seal: 'Seal',
        sig_head: 'Head signature', sig_admin: 'Director signature',
        sig_head_text: 'Head caption', sig_admin_text: 'Director caption',
        phone: 'Phone', address: 'Address', emergency_name: 'Emergency name',
        emergency_phone: 'Emergency phone', issue_date: 'Issue date', expiry_date: 'Expiry date',
        qr: 'QR code', qr_hint: 'QR hint', foot_back: 'Back footer'
    };
    // Fields sized in both axes (everything else is text: width only).
    var BOX_FIELDS = { photo: 1, qr: 1, logo: 1, seal: 1, sig_head: 1, sig_admin: 1 };
    var CANVAS_W = 1011, CANVAS_H = 638;
    var ASPECT = 1.5846, ASPECT_TOLERANCE = 0.02; // mirrors IdCardDesignService
    var MAX_BYTES = 5 * 1024 * 1024;

    var CSRF = (window.ID_DESIGNS && window.ID_DESIGNS.csrf) || '';
    var S = {
        built: false, booted: false, busy: false,
        designs: [], readiness: null, defaults: null, positions: null,
        cur: null, side: 'front', tab: 'art',
        fields: { front: {}, back: {} }, dirty: false,
        selected: null, previewTimer: null, scale: 0.6
    };

    function $(id) { return document.getElementById(id); }
    function esc(s) {
        return String(s == null ? '' : s).replace(/[&<>"']/g, function (c) {
            return { '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c];
        });
    }
    function toast(msg, ok) {
        if (typeof window._toast === 'function') { window._toast(msg, ok ? 'ok' : 'err'); }
        else { alert(msg); }
    }
    function fieldsOf(side) { return side === 'front' ? FRONT_FIELDS : BACK_FIELDS; }
    function deepCopy(o) { return JSON.parse(JSON.stringify(o)); }

    /* ── Transport ─────────────────────────────────────── */

    function post(path, fd) {
        fd.append('csrf_token', CSRF);
        return fetch(path, { method: 'POST', body: fd, credentials: 'same-origin' })
            .then(function (r) { return r.text().then(function (t) { return { r: r, t: t }; }); })
            .then(function (x) {
                var d;
                try { d = JSON.parse(x.t); }
                catch (e) { throw new Error('Server error (HTTP ' + x.r.status + ')'); }
                if (d.status === 'error') { throw new Error(d.message || 'Request failed.'); }
                return d;
            });
    }
    function apiPost(action, data) {
        var fd = new FormData();
        fd.append('action', action);
        Object.keys(data || {}).forEach(function (k) { fd.append(k, data[k]); });
        return post('/admin/api_id_card_designs.php', fd);
    }
    function guard(fn) {
        if (S.busy) { return Promise.resolve(null); }
        S.busy = true;
        return fn().catch(function (e) { toast(e.message || 'Request failed.', false); return null; })
            .finally(function () { S.busy = false; });
    }

    /* ── Data ──────────────────────────────────────────── */

    function refresh() {
        return fetch('/admin/api_id_card_designs.php?action=list&_t=' + Date.now(), { credentials: 'same-origin' })
            .then(function (r) { return r.json(); })
            .then(function (d) {
                if (d.status !== 'success') { throw new Error(d.message || 'Could not load designs.'); }
                S.designs = d.designs || [];
                S.readiness = d.readiness || { ready: false, total: 0, with_front: 0, missing: [], available: false };
                S.defaults = d.default_fields || { front: {}, back: {} };
                renderBanner(); renderGrid();
                if (S.cur) {
                    var fresh = S.designs.filter(function (x) { return String(x.id) === String(S.cur.id); })[0];
                    if (fresh) { S.cur = fresh; }
                }
                return d;
            });
    }

    function ruleSummary(d) {
        var bits = [];
        (d.rules.category || []).forEach(function (c) { bits.push('Category ' + esc(c)); });
        if (d.rules.honorary) { bits.push('Honorary'); }
        var n = (d.rules.positions || []).length;
        if (n > 0) { bits.push(n + ' position' + (n === 1 ? '' : 's')); }
        if (!bits.length) { bits.push('No rules — fallback only'); }
        return bits.join(' · ');
    }

    /* ── Banner + grid ─────────────────────────────────── */

    function renderBanner() {
        var b = $('idcDesignsBanner'); if (!b) { return; }
        var r = S.readiness;
        if (!r.available) {
            b.className = 'idc-d-banner blocked';
            b.style.display = '';
            b.innerHTML = '<i class="fa-solid fa-triangle-exclamation"></i> The ID card designs tables are not installed yet — run sql/110_id_card_designs.sql (see docs/OPERATIONS.md).';
            return;
        }
        if (r.ready) {
            b.className = 'idc-d-banner ready';
            b.style.display = '';
            b.innerHTML = '<i class="fa-solid fa-circle-check"></i> All ' + r.total + ' designs ready — card printing is enabled.';
        } else {
            b.className = 'idc-d-banner blocked';
            b.style.display = '';
            b.innerHTML = '<i class="fa-solid fa-triangle-exclamation"></i> ' + r.with_front + '/' + r.total + ' front · ' +
                (r.with_back || 0) + '/' + r.total + ' back — card printing is blocked until EVERY design has front AND back artwork. Missing: ' +
                esc((r.missing || []).join(', '));
        }
    }

    // Browser-side safety net: when the src is the CDN copy, an onerror
    // swap loads the local file — a broken image can never be shown.
    function fbAttr(path, local) {
        if (!local || local === path) { return ''; }
        return ' data-local="' + esc(local) + '"' +
            ' onerror="this.onerror=null;this.src=this.getAttribute(\'data-local\');"';
    }

    function thumb(path, tag, tagClass, local) {
        var inner = path
            ? '<img src="' + esc(path) + '"' + fbAttr(path, local) + ' alt="">'
            : '<span class="none">No artwork</span>';
        return '<div class="idc-d-thumb">' + inner + '<span class="tag ' + tagClass + '">' + tag + '</span></div>';
    }

    function renderGrid() {
        var g = $('idcDesignsGrid'); if (!g) { return; }
        g.innerHTML = S.designs.map(function (d) {
            var frontOk = !!d.front_image_path, backOk = !!d.back_image_path;
            var state = !d.is_active ? 'inactive' : (frontOk && backOk ? 'ready' : (!frontOk ? 'needs front' : 'needs back'));
            return '<div class="idc-d-card" data-id="' + d.id + '">' +
                '<div class="head"><b>' + esc(d.label_am) + '</b><span>' + esc(d.label_en) +
                (d.is_default ? ' · default' : '') + ' · ' + state + '</span></div>' +
                '<div class="idc-d-thumbs">' +
                thumb(d.front_image_path, frontOk ? 'Front ✓' : 'Front ✗', frontOk ? 'ok' : 'bad', d.front_image_local) +
                thumb(d.back_image_path, backOk ? 'Back ✓' : 'Back ✗', backOk ? 'ok' : 'bad', d.back_image_local) +
                '</div>' +
                '<div class="idc-d-meta"><div class="rules">' + ruleSummary(d) + '</div></div>' +
                '<div class="idc-d-actions">' +
                '<button type="button" class="idc-d-btn primary" data-act="edit">Edit</button>' +
                '<button type="button" class="idc-d-btn ' + (d.is_default ? 'on' : 'ghost') + '" data-act="default"' +
                (d.is_default || !d.is_active ? ' disabled' : '') + ' title="Resolver fallback design">Default</button>' +
                '<button type="button" class="idc-d-btn ' + (d.is_active ? 'on' : 'ghost') + '" data-act="active">' +
                (d.is_active ? 'Active' : 'Inactive') + '</button>' +
                '</div></div>';
        }).join('');
    }

    /* ── Editor shell ──────────────────────────────────── */

    function skeleton() {
        return '' +
            '<div id="idcDesignsBanner" class="idc-d-banner blocked" style="display:none"></div>' +
            '<div id="idcDesignsGrid" class="idc-d-grid"></div>' +
            '<div id="idcDesignsEditor" class="idc-d-editor" style="display:none">' +
            '<div class="idc-d-ed-head">' +
            '<button type="button" class="idc-d-btn ghost" id="idcEdBack" style="flex:0 0 auto">← All designs</button>' +
            '<h3 id="idcEdTitle"></h3>' +
            '<div class="idc-d-tabs">' +
            '<button type="button" class="idc-d-tab" data-tab="art">Artwork</button>' +
            '<button type="button" class="idc-d-tab" data-tab="fields">Fields</button>' +
            '<button type="button" class="idc-d-tab" data-tab="pos">Positions</button>' +
            '</div></div>' +

            '<div id="idcTabArt" class="idc-d-tabpane">' +
            '<div class="idc-d-upgrid">' + upCard('front') + upCard('back') + '</div>' +
            '<div class="idc-d-savebar"><span class="status">Both front AND back artwork are required — each design must be fully configured before printing unlocks.</span></div>' +
            '</div>' +

            '<div id="idcTabFields" class="idc-d-tabpane" style="display:none">' +
            '<div class="idc-d-sidewitch">' +
            '<button type="button" class="idc-d-tab" data-side="front">Front</button>' +
            '<button type="button" class="idc-d-tab" data-side="back">Back</button>' +
            '</div>' +
            '<div class="idc-d-workspace">' +
            '<div class="idc-d-canvaswrap" id="idcCanvasWrap">' +
            '<div class="idc-d-canvas" id="idcCanvas"></div>' +
            '<div class="idc-d-chips" id="idcChips"></div>' +
            '</div>' +
            '<div class="idc-d-panel">' +
            '<div class="idc-d-panel-title">Fields — <span id="idcPanelSide">front</span></div>' +
            '<div id="idcFieldList"></div>' +
            '</div></div>' +
            '<div class="idc-d-savebar">' +
            '<span class="status" id="idcDirty"></span>' +
            '<button type="button" class="idc-d-btn primary" id="idcSaveFields">Save layout</button>' +
            '</div></div>' +

            '<div id="idcTabPos" class="idc-d-tabpane" style="display:none">' +
            '<input type="search" id="idcPosSearch" class="idc-d-possearch" placeholder="Search positions…">' +
            '<div id="idcPosList" class="idc-d-poslist"></div>' +
            '<div class="idc-d-savebar">' +
            '<span class="status">A member holding any mapped position gets this design (precedence: position → honorary → category).</span>' +
            '<button type="button" class="idc-d-btn primary" id="idcSavePos">Save positions</button>' +
            '</div></div>' +

            '</div>';
    }

    function upCard(side) {
        var label = side === 'front' ? 'Front artwork' : 'Back artwork';
        return '<div class="idc-d-upcard" data-side="' + side + '">' +
            '<h4>' + label + '</h4>' +
            '<div class="hint">PNG, JPG or WebP · ratio 1011:638 (≈1.5846 ±2%) · min 1011×638 px · max 5 MB. ' +
            'Stored resized to 2022×1276 and served from the CDN for fast loading.</div>' +
            '<div class="idc-d-upprev" id="idcUpPrev_' + side + '" title="Drop an image here or click to browse"><span class="none">Drop image here<br>or click to browse</span></div>' +
            '<div class="idc-d-upprog" data-prog style="display:none"><i></i><span>0%</span></div>' +
            '<div class="idc-d-uperr" data-err style="display:none"></div>' +
            '<div class="idc-d-uprow">' +
            '<button type="button" class="idc-d-btn primary" data-up="' + side + '">Upload…</button>' +
            '<button type="button" class="idc-d-btn ghost" data-clear="' + side + '">Clear</button>' +
            '<input type="file" accept="image/png,image/jpeg,image/webp" style="display:none" data-file="' + side + '">' +
            '</div></div>';
    }

    /* ── Open / close editor ───────────────────────────── */

    function openEditor(d) {
        S.cur = d;
        S.side = 'front';
        S.tab = 'art';
        S.dirty = false;
        S.selected = null;
        S.fields.front = mergeFields('front', d);
        S.fields.back = mergeFields('back', d);
        $('idcDesignsGrid').style.display = 'none';
        $('idcDesignsEditor').style.display = '';
        $('idcEdTitle').textContent = 'Editing: ' + d.label_am + ' (' + d.label_en + ')';
        showTab('art');
        renderUpThumbs();
    }
    function closeEditor() {
        S.cur = null;
        $('idcDesignsEditor').style.display = 'none';
        $('idcDesignsGrid').style.display = '';
        refresh();
    }
    function mergeFields(side, d) {
        var stored = (side === 'front' ? d.front_fields : d.back_fields) || {};
        var merged = deepCopy(S.defaults[side] || {});
        Object.keys(stored).forEach(function (k) { merged[k] = stored[k]; });
        return merged;
    }
    function showTab(tab) {
        S.tab = tab;
        Array.prototype.forEach.call(document.querySelectorAll('#idcDesignsEditor .idc-d-ed-head .idc-d-tab'), function (b) {
            b.classList.toggle('active', b.getAttribute('data-tab') === tab);
        });
        $('idcTabArt').style.display = tab === 'art' ? '' : 'none';
        $('idcTabFields').style.display = tab === 'fields' ? '' : 'none';
        $('idcTabPos').style.display = tab === 'pos' ? '' : 'none';
        if (tab === 'fields') { loadFieldsPane(); }
        if (tab === 'pos') { loadPositionsPane(); }
    }

    /* ── Artwork tab ───────────────────────────────────── */

    function renderUpThumbs() {
        if (!S.cur) { return; }
        ['front', 'back'].forEach(function (side) {
            var box = $('idcUpPrev_' + side); if (!box) { return; }
            var path = side === 'front' ? S.cur.front_image_path : S.cur.back_image_path;
            var local = side === 'front' ? S.cur.front_image_local : S.cur.back_image_local;
            box.innerHTML = path
                ? '<img src="' + esc(path) + '"' + fbAttr(path, local) + ' alt="">'
                : '<span class="none">Drop image here<br>or click to browse</span>';
        });
    }

    function checkArtwork(file) {
        return new Promise(function (resolve) {
            if (file.size > MAX_BYTES) { resolve('Artwork must be 5 MB or smaller. / ሥዕሉ 5 MB ወይም ከዚያ በታች መሆን አለበት።'); return; }
            var url = URL.createObjectURL(file);
            var img = new Image();
            img.onload = function () {
                URL.revokeObjectURL(url);
                var w = img.naturalWidth, h = img.naturalHeight, r = w / h;
                if (w < CANVAS_W || h < CANVAS_H) {
                    resolve('Artwork must be at least ' + CANVAS_W + '×' + CANVAS_H + ' pixels (yours: ' + w + '×' + h + '). / ቢያንስ 1011×638 ፒክስል ያስፈልጋል።');
                    return;
                }
                if (Math.abs(r - ASPECT) > ASPECT_TOLERANCE) {
                    resolve('Artwork aspect ratio is ' + r.toFixed(4) + ' (' + w + '×' + h + '). Upload an image matching the ID-card ratio 1011:638 (≈1.5846, ±2%). / የ1011:638 መጠን ያሟል የሚሆን ሥዕል ይምረጡ።');
                    return;
                }
                resolve(null);
            };
            img.onerror = function () {
                URL.revokeObjectURL(url);
                resolve('Invalid or corrupted image file. Use a valid PNG, JPG, or WebP image. / ትክክለኛ የምስል ፋይል ይምረጡ።');
            };
            img.src = url;
        });
    }

    function slotEl(side, sel) {
        return document.querySelector('.idc-d-upcard[data-side="' + side + '"] ' + sel);
    }
    function setSlotErr(side, msg) {
        var el = slotEl(side, '[data-err]'); if (!el) { return; }
        el.textContent = msg || '';
        el.style.display = msg ? '' : 'none';
    }
    function setSlotProg(side, pct) {
        var el = slotEl(side, '[data-prog]'); if (!el) { return; }
        if (pct === null) { el.style.display = 'none'; return; }
        el.style.display = '';
        el.querySelector('i').style.width = pct + '%';
        el.querySelector('span').textContent = pct + '%';
    }
    function showLocalPreview(side, file) {
        var box = $('idcUpPrev_' + side); if (!box) { return; }
        var url = URL.createObjectURL(file);
        box.innerHTML = '<img src="' + url + '" alt="">';
        setTimeout(function () { URL.revokeObjectURL(url); }, 30000);
    }

    // XHR (not fetch) so the browser reports upload progress; the same
    // JSON contract as post(): status/error + readiness + message.
    function xhrUpload(side, file) {
        return new Promise(function (resolve, reject) {
            var fd = new FormData();
            fd.append('csrf_token', CSRF);
            fd.append('action', 'upload_artwork');
            fd.append('design_id', String(S.cur.id));
            fd.append('side', side);
            fd.append('file', file);
            var xhr = new XMLHttpRequest();
            xhr.open('POST', '/admin/api_id_card_designs.php');
            xhr.upload.onprogress = function (e) {
                if (e.lengthComputable) { setSlotProg(side, Math.min(99, Math.round(e.loaded / e.total * 100))); }
            };
            xhr.onload = function () {
                var d;
                try { d = JSON.parse(xhr.responseText); }
                catch (e) { reject(new Error('Server error (HTTP ' + xhr.status + ')')); return; }
                if (xhr.status < 200 || xhr.status >= 300 || d.status === 'error') {
                    reject(new Error(d.message || ('Upload failed (HTTP ' + xhr.status + ')')));
                    return;
                }
                resolve(d);
            };
            xhr.onerror = function () { reject(new Error('Network error — check your connection and try again.')); };
            xhr.send(fd);
        });
    }

    function uploadArtwork(side, file) {
        if (!S.cur || !file) { return; }
        guard(function () {
            return checkArtwork(file).then(function (err) {
                if (err) {
                    setSlotErr(side, err + ' / እባክዎ ትክክለኛ ሥዕል ይምረጡ።');
                    toast(err, false);
                    return null;
                }
                setSlotErr(side, '');
                showLocalPreview(side, file);
                setSlotProg(side, 0);
                return xhrUpload(side, file).then(function (d) {
                    setSlotProg(side, 100);
                    toast(d.message || 'Artwork uploaded.', true);
                    if (d.readiness) { S.readiness = d.readiness; renderBanner(); }
                    return refresh().then(function () {
                        var fresh = S.designs.filter(function (x) { return String(x.id) === String(S.cur.id); })[0];
                        if (fresh) { S.cur = fresh; }
                        renderUpThumbs(); renderGrid();
                    });
                }).catch(function (e) {
                    setSlotErr(side, (e.message || 'Upload failed.') + ' / ስህተት — እንደገና ይሞክሩ።');
                    renderUpThumbs();
                    throw e;
                }).finally(function () { setSlotProg(side, null); });
            });
        });
    }

    function clearArtwork(side) {
        if (!S.cur) { return; }
        // Native popups are banned repo-wide (test_danger_confirm) — without
        // the shared dialog we abort loudly instead of guessing.
        if (typeof window.dcAsk !== 'function') {
            toast('The confirmation dialog did not load. Reload the page and try again.', false);
            return;
        }
        window.dcAsk({
            tier: 'medium',
            title: 'Clear the ' + side + ' artwork?',
            object: S.cur.label_en,
            summary: 'The uploaded artwork image is deleted. This design stops being print-ready — card printing stays blocked until new artwork is uploaded.',
            intent: 'I want to clear this artwork',
            consequences: ['The artwork file is removed from the server and the CDN copy is deleted.',
                'Card printing remains blocked until ' + side + ' artwork is uploaded again.'],
            keeps: ['Field layout is kept.', 'Other designs are not touched.'],
            irreversible: true, phrase: 'CLEAR ARTWORK', confirmLabel: 'Clear artwork'
        }).then(function (ok) {
            if (!ok) { return; }
            guard(function () {
                return apiPost('clear_artwork', { design_id: String(S.cur.id), side: side })
                    .then(function (d) {
                        toast(d.message || 'Artwork cleared.', true);
                        if (d.readiness) { S.readiness = d.readiness; renderBanner(); }
                        return refresh();
                    }).then(function () {
                        var fresh = S.designs.filter(function (x) { return String(x.id) === String(S.cur.id); })[0];
                        if (fresh) { S.cur = fresh; }
                        renderUpThumbs(); renderGrid();
                    });
            });
        });
    }

    /* ── Fields tab ────────────────────────────────────── */

    function loadFieldsPane() {
        if (!S.cur) { return; }
        Array.prototype.forEach.call(document.querySelectorAll('#idcTabFields .idc-d-sidewitch .idc-d-tab'), function (b) {
            b.classList.toggle('active', b.getAttribute('data-side') === S.side);
        });
        $('idcPanelSide').textContent = S.side;
        renderFieldList();
        loadPreview();
        scheduleChips();
    }

    function schedulePreview() {
        clearTimeout(S.previewTimer);
        S.previewTimer = setTimeout(loadPreview, 250); // debounced draft render
    }

    function loadPreview() {
        if (!S.cur || S.tab !== 'fields') { return; }
        var canvas = $('idcCanvas'); if (!canvas) { return; }
        var fd = new FormData();
        fd.append('design_id', String(S.cur.id));
        fd.append('side', S.side);
        fd.append('fields', JSON.stringify(S.fields[S.side]));
        fetch('/admin/id_cards/preview_design.php', { method: 'POST', body: fd, credentials: 'same-origin' })
            .then(function (r) {
                if (!r.ok) { throw new Error('Preview failed (HTTP ' + r.status + ').'); }
                return r.text();
            })
            .then(function (html) {
                var artPath = S.side === 'front' ? S.cur.front_image_path : S.cur.back_image_path;
                var hint = '';
                if (!artPath && S.side === 'front') {
                    hint = '<div class="idc-d-noart">Front artwork not uploaded yet<div style="font-size:14px;font-weight:600">Upload it in the Artwork tab — alignment can start now</div></div>';
                } else if (!artPath && S.side === 'back') {
                    hint = '<div class="idc-d-noart" style="font-size:16px">No back artwork — the shared back template prints<div style="font-size:13px;font-weight:600">Upload back artwork to align fields on it (optional)</div></div>';
                }
                canvas.innerHTML = html + hint;
                fitCanvas();
                scheduleChips();
            })
            .catch(function () { /* keep last good preview */ });
    }

    function fitCanvas() {
        var wrap = $('idcCanvasWrap'); if (!wrap) { return; }
        var avail = Math.max(320, Math.min(760, wrap.clientWidth - 12));
        S.scale = Math.min(1, avail / CANVAS_W);
        var canvas = $('idcCanvas'), chips = $('idcChips');
        if (canvas) { canvas.style.transform = 'scale(' + S.scale + ')'; }
        if (chips) { chips.style.transform = 'scale(' + S.scale + ')'; chips.style.transformOrigin = 'top left'; }
        wrap.style.width = Math.round(CANVAS_W * S.scale + 12) + 'px';
        wrap.style.height = Math.round(CANVAS_H * S.scale + 12) + 'px';
    }

    function chipBox(key, cfg) {
        var w = cfg.w != null ? cfg.w : (BOX_FIELDS[key] ? 140 : 320);
        var h = cfg.h != null ? cfg.h : (BOX_FIELDS[key] ? 140 : Math.max(24, (cfg.size || 24) + 10));
        return { x: cfg.x || 0, y: cfg.y || 0, w: w, h: h };
    }

    function scheduleChips() {
        // chips derive from S.fields — rebuild after any state change
        var layer = $('idcChips'); if (!layer) { return; }
        layer.innerHTML = '';
        if (S.tab !== 'fields') { return; }
        fieldsOf(S.side).forEach(function (key) {
            var cfg = S.fields[S.side][key];
            if (!cfg) { return; }
            var box = chipBox(key, cfg);
            var chip = document.createElement('div');
            chip.className = 'idc-d-chip' + (cfg.enabled ? '' : ' off') + (S.selected === key ? ' sel' : '');
            chip.setAttribute('data-key', key);
            chip.tabIndex = 0;
            chip.style.left = box.x + 'px';
            chip.style.top = box.y + 'px';
            chip.style.width = box.w + 'px';
            chip.style.height = box.h + 'px';
            chip.innerHTML = '<span class="lbl">' + esc(FIELD_LABELS[key] || key) + (cfg.enabled ? '' : ' (off)') + '</span>' +
                (BOX_FIELDS[key] ? '<span class="hnd" data-hnd="1"></span>' : '');
            layer.appendChild(chip);
            wireChip(chip, key, cfg);
        });
    }

    function syncRendered(key, cfg) {
        var el = $('idcCanvas') && $('idcCanvas').querySelector('[data-idc="' + key + '"]');
        if (!el) { return; }
        el.style.left = (cfg.x || 0) + 'px';
        el.style.top = (cfg.y || 0) + 'px';
        if (cfg.w != null && el.style.width !== undefined) { el.style.width = cfg.w + 'px'; }
        if (cfg.h != null && BOX_FIELDS[key]) { el.style.height = cfg.h + 'px'; }
    }

    function clamp(v, min, max) { return Math.max(min, Math.min(max, v)); }

    function wireChip(chip, key, cfg) {
        chip.addEventListener('pointerdown', function (e) {
            e.preventDefault();
            e.stopPropagation();
            selectField(key);
            var resizing = e.target.hasAttribute('data-hnd');
            var startX = e.clientX, startY = e.clientY;
            var orig = { x: cfg.x || 0, y: cfg.y || 0, w: cfg.w, h: cfg.h };
            var scale = S.scale || 1;
            chip.setPointerCapture(e.pointerId);

            function move(ev) {
                var dx = (ev.clientX - startX) / scale;
                var dy = (ev.clientY - startY) / scale;
                if (resizing) {
                    var w = clamp(Math.round(orig.w + dx), 20, CANVAS_W - orig.x);
                    cfg.w = w;
                    if (BOX_FIELDS[key] && orig.h != null) {
                        cfg.h = clamp(Math.round(orig.h + dy), 20, CANVAS_H - orig.y);
                    }
                    chip.style.width = w + 'px';
                    if (cfg.h != null) { chip.style.height = cfg.h + 'px'; }
                } else {
                    cfg.x = clamp(Math.round(orig.x + dx), 0, CANVAS_W - 10);
                    cfg.y = clamp(Math.round(orig.y + dy), 0, CANVAS_H - 10);
                    chip.style.left = cfg.x + 'px';
                    chip.style.top = cfg.y + 'px';
                }
                syncRendered(key, cfg);
                syncPanelValues(key);
            }
            function up(ev) {
                chip.removeEventListener('pointermove', move);
                chip.removeEventListener('pointerup', up);
                chip.removeEventListener('pointercancel', up);
                try { chip.releasePointerCapture(ev.pointerId); } catch (ignore) { /* already released */ }
                markDirty();
                schedulePreview();
            }
            chip.addEventListener('pointermove', move);
            chip.addEventListener('pointerup', up);
            chip.addEventListener('pointercancel', up);
        });

        chip.addEventListener('keydown', function (e) {
            var step = e.shiftKey ? 10 : 1, moved = true;
            if (e.key === 'ArrowLeft') { cfg.x = clamp((cfg.x || 0) - step, 0, CANVAS_W - 10); }
            else if (e.key === 'ArrowRight') { cfg.x = clamp((cfg.x || 0) + step, 0, CANVAS_W - 10); }
            else if (e.key === 'ArrowUp') { cfg.y = clamp((cfg.y || 0) - step, 0, CANVAS_H - 10); }
            else if (e.key === 'ArrowDown') { cfg.y = clamp((cfg.y || 0) + step, 0, CANVAS_H - 10); }
            else { moved = false; }
            if (!moved) { return; }
            e.preventDefault();
            chip.style.left = cfg.x + 'px';
            chip.style.top = cfg.y + 'px';
            syncRendered(key, cfg);
            syncPanelValues(key);
            markDirty();
            schedulePreview();
        });

        chip.addEventListener('click', function (e) { e.stopPropagation(); selectField(key); });
    }

    function selectField(key) {
        S.selected = key;
        Array.prototype.forEach.call(document.querySelectorAll('#idcChips .idc-d-chip'), function (c) {
            c.classList.toggle('sel', c.getAttribute('data-key') === key);
        });
        Array.prototype.forEach.call(document.querySelectorAll('#idcFieldList .idc-d-fitem'), function (it) {
            it.classList.toggle('sel', it.getAttribute('data-key') === key);
        });
        syncPanelValues(key);
    }

    function renderFieldList() {
        var list = $('idcFieldList'); if (!list) { return; }
        list.innerHTML = fieldsOf(S.side).map(function (key) {
            var cfg = S.fields[S.side][key] || {};
            var isBox = !!BOX_FIELDS[key];
            var isText = !isBox;
            return '<div class="idc-d-fitem' + (S.selected === key ? ' sel' : '') + '" data-key="' + key + '">' +
                '<div class="fhead">' +
                '<input type="checkbox" data-en="' + key + '"' + (cfg.enabled ? ' checked' : '') + ' title="Show this field on the card">' +
                '<span class="name">' + esc(FIELD_LABELS[key] || key) + '</span>' +
                '</div>' +
                '<div class="ctrls">' +
                num('X', key, 'x', cfg.x) + num('Y', key, 'y', cfg.y) +
                num('W', key, 'w', cfg.w) + (isBox ? num('H', key, 'h', cfg.h) : num('Size', key, 'size', cfg.size)) +
                (isText ? '<label class="wide">Color<div class="colorrow"><input type="color" data-f="color" data-k="' + key + '" value="' + esc(normalizeColor(cfg.color)) + '">' +
                    '<input type="text" data-f="color" data-k="' + key + '" value="' + esc(cfg.color || '#111827') + '"></div></label>' : '') +
                (isText ? '<label class="alignrow-w" style="grid-column:span 4">Align<div class="alignrow">' +
                    ['left', 'center', 'right'].map(function (a) {
                        return '<button type="button" data-align="' + a + '" data-k="' + key + '" class="' + ((cfg.align || 'left') === a ? 'on' : '') + '">' + a.charAt(0).toUpperCase() + a.slice(1) + '</button>';
                    }).join('') + '</div></label>' : '') +
                '</div></div>';
        }).join('');

        list.onclick = function (e) {
            var t = e.target;
            var item = t.closest ? t.closest('.idc-d-fitem') : null;
            if (!item) { return; }
            var key = item.getAttribute('data-key');
            if (t.hasAttribute('data-en')) {
                S.fields[S.side][key].enabled = t.checked;
                markDirty(); scheduleChips(); schedulePreview();
                return;
            }
            if (t.hasAttribute('data-align')) {
                S.fields[S.side][key].align = t.getAttribute('data-align');
                markDirty(); schedulePreview();
                renderFieldList(); selectField(key);
                return;
            }
            selectField(key);
        };
        list.oninput = function (e) {
            var t = e.target;
            var f = t.getAttribute('data-f');
            if (f === 'color') {
                var k = t.getAttribute('data-k');
                var cfg = S.fields[S.side][k];
                if (t.type === 'color') { cfg.color = t.value.toUpperCase(); }
                else if (/^#[0-9A-Fa-f]{6}$/.test(t.value)) { cfg.color = t.value.toUpperCase(); }
                else { return; }
                markDirty(); schedulePreview();
                return;
            }
            var key = t.getAttribute('data-k');
            var fld = t.getAttribute('data-f');
            if (!key || !fld) { return; }
            var n = parseInt(t.value, 10);
            if (isNaN(n)) { return; }
            var cfg2 = S.fields[S.side][key];
            if (fld === 'x') { cfg2.x = clamp(n, 0, CANVAS_W); }
            else if (fld === 'y') { cfg2.y = clamp(n, 0, CANVAS_H); }
            else if (fld === 'w') { cfg2.w = clamp(n, 10, CANVAS_W); }
            else if (fld === 'h') { cfg2.h = clamp(n, 10, CANVAS_H); }
            else if (fld === 'size') { cfg2.size = clamp(n, 8, 120); }
            markDirty(); scheduleChips(); schedulePreview();
        };
    }

    function num(label, key, field, val) {
        return '<label>' + label + '<input type="number" data-k="' + key + '" data-f="' + field + '" value="' +
            (val != null ? val : '') + '"></label>';
    }
    function normalizeColor(c) { return /^#[0-9A-Fa-f]{6}$/.test(c || '') ? c : '#111827'; }

    function syncPanelValues(key) {
        var cfg = S.fields[S.side][key]; if (!cfg) { return; }
        var item = document.querySelector('#idcFieldList .idc-d-fitem[data-key="' + key + '"]');
        if (!item) { return; }
        ['x', 'y', 'w', 'h', 'size'].forEach(function (f) {
            var input = item.querySelector('input[data-f="' + f + '"]');
            if (input && cfg[f] != null) { input.value = cfg[f]; }
        });
    }

    function markDirty() {
        S.dirty = true;
        var d = $('idcDirty');
        if (d) { d.textContent = 'Unsaved changes'; d.classList.add('dirty'); }
    }
    function clearDirty() {
        S.dirty = false;
        var d = $('idcDirty');
        if (d) { d.textContent = 'Layout saved'; d.classList.remove('dirty'); }
    }

    function saveFields() {
        if (!S.cur) { return; }
        guard(function () {
            var btn = $('idcSaveFields'); if (btn) { btn.disabled = true; }
            return apiPost('save_fields', {
                design_id: String(S.cur.id),
                side: S.side,
                fields: JSON.stringify(S.fields[S.side])
            }).then(function (d) {
                toast(d.message || 'Field layout saved.', true);
                clearDirty();
                return refresh();
            }).finally(function () { if (btn) { btn.disabled = false; } });
        });
    }

    /* ── Positions tab ─────────────────────────────────── */

    function loadPositionsPane() {
        if (!S.cur) { return; }
        var render = function () {
            var selected = {};
            (S.cur.rules.positions || []).forEach(function (p) { selected[p.position_id] = true; });
            var q = (($('idcPosSearch') && $('idcPosSearch').value) || '').toLowerCase();
            var rows = (S.positions || []).filter(function (p) { return p.is_active == 1; }).filter(function (p) {
                if (!q) { return true; }
                return (p.title_am + ' ' + p.title_en + ' ' + (p.dept_code || '') + ' ' + p.role_code).toLowerCase().indexOf(q) >= 0;
            });
            $('idcPosList').innerHTML = rows.length ? rows.map(function (p) {
                return '<label class="idc-d-positem" data-id="' + p.id + '">' +
                    '<input type="checkbox" data-pos="' + p.id + '"' + (selected[p.id] ? ' checked' : '') + '>' +
                    '<span class="t">' + esc(p.title_am || p.title_en || p.role_code) + '</span>' +
                    '<span class="d">' + esc((p.dept_code ? p.dept_code + ' · ' : '') + (p.title_en || p.role_code)) + '</span>' +
                    '</label>';
            }).join('') : '<div style="padding:1rem;color:#7c8aa5;font-size:.75rem">No active positions match.</div>';
        };
        if (S.positions) { render(); return; }
        fetch('/admin/api_identity.php?action=list_positions&_t=' + Date.now(), { credentials: 'same-origin' })
            .then(function (r) { return r.json(); })
            .then(function (d) {
                S.positions = (d.status === 'success' && d.positions) ? d.positions : [];
                render();
            })
            .catch(function () { toast('Could not load staff positions.', false); });
        $('idcPosSearch').oninput = function () { if (S.positions) { render(); } };
    }

    function savePositions() {
        if (!S.cur) { return; }
        var ids = Array.prototype.map.call(
            document.querySelectorAll('#idcPosList input[data-pos]:checked'),
            function (c) { return c.value || c.getAttribute('data-pos'); }
        );
        guard(function () {
            var fd = new FormData();
            fd.append('action', 'save_positions');
            fd.append('design_id', String(S.cur.id));
            ids.forEach(function (id) { fd.append('position_ids[]', id); });
            return post('/admin/api_id_card_designs.php', fd).then(function (d) {
                toast(d.message || 'Position mapping saved.', true);
                return refresh();
            }).then(function () {
                var fresh = S.designs.filter(function (x) { return String(x.id) === String(S.cur.id); })[0];
                if (fresh) { S.cur = fresh; }
            });
        });
    }

    /* ── Wiring ────────────────────────────────────────── */

    function build() {
        if (S.built) { return; }
        var root = $('idcDesigns'); if (!root) { return; }
        S.built = true;
        root.innerHTML = skeleton();

        $('idcEdBack').onclick = closeEditor;

        Array.prototype.forEach.call(document.querySelectorAll('#idcDesignsEditor .idc-d-ed-head .idc-d-tab'), function (b) {
            b.onclick = function () { showTab(b.getAttribute('data-tab')); };
        });
        Array.prototype.forEach.call(document.querySelectorAll('#idcTabFields .idc-d-sidewitch .idc-d-tab'), function (b) {
            b.onclick = function () {
                S.side = b.getAttribute('data-side');
                S.selected = null;
                loadFieldsPane();
            };
        });

        $('idcDesignsGrid').onclick = function (e) {
            var btn = e.target.closest('button[data-act]');
            if (!btn) { return; }
            var card = e.target.closest('.idc-d-card');
            var id = String(card.getAttribute('data-id'));
            var d = S.designs.filter(function (x) { return String(x.id) === id; })[0];
            if (!d) { return; }
            var act = btn.getAttribute('data-act');
            if (act === 'edit') { openEditor(d); return; }
            if (act === 'default') {
                guard(function () {
                    return apiPost('set_default', { design_id: String(id) })
                        .then(function (x) { toast(x.message || 'Default design updated.', true); return refresh(); });
                });
                return;
            }
            if (act === 'active') {
                guard(function () {
                    return apiPost('set_active', { design_id: String(id), is_active: d.is_active ? '0' : '1' })
                        .then(function (x) { toast(x.message || 'Design updated.', true); return refresh(); });
                });
            }
        };

        Array.prototype.forEach.call(document.querySelectorAll('.idc-d-upcard'), function (card) {
            var side = card.getAttribute('data-side');
            var picker = card.querySelector('[data-file]');
            var box = card.querySelector('.idc-d-upprev');
            card.querySelector('[data-up]').onclick = function () { picker.click(); };
            picker.onchange = function () {
                var f = this.files && this.files[0];
                this.value = '';
                if (f) { uploadArtwork(side, f); }
            };
            card.querySelector('[data-clear]').onclick = function () { clearArtwork(side); };
            if (box) {
                box.onclick = function () { picker.click(); };
                box.addEventListener('dragover', function (e) { e.preventDefault(); card.classList.add('drag'); });
                box.addEventListener('dragleave', function () { card.classList.remove('drag'); });
                box.addEventListener('drop', function (e) {
                    e.preventDefault();
                    card.classList.remove('drag');
                    var f = e.dataTransfer && e.dataTransfer.files && e.dataTransfer.files[0];
                    if (f) { uploadArtwork(side, f); }
                });
            }
        });

        $('idcSaveFields').onclick = saveFields;
        $('idcSavePos').onclick = savePositions;

        window.addEventListener('resize', function () { if (S.tab === 'fields') { fitCanvas(); scheduleChips(); } });
    }

    function boot() {
        if (S.booted) { return; }
        S.booted = true;
        build();
        refresh().catch(function (e) { toast(e.message || 'Could not load ID card designs.', false); });
    }
    window.bootIdDesigns = boot;

    // Fallback boot when the branding section is already on screen.
    document.addEventListener('DOMContentLoaded', function () {
        var sec = document.getElementById('section-branding');
        if (sec && !sec.hasAttribute('hidden')) { boot(); }
    });
})();
