# ID Card Designs v2 — Multi-Design System Plan

**Date:** 2026-12-11 · **Branch:** `arena/2b750a19-fkss-sunday-school-platform` (from main `a409041e`)
**Status:** PLAN — awaiting user approval before any code changes.
**Governs:** the major update to the ID-card area described by the user; builds on `docs/audits/id-card-system-deep-analysis.md` (all R1 findings already merged).

---

## 1. Goal

Replace the single global ID-card design with **5 selectable designs**, each defined by an **uploaded prefinal artwork image** (labels, decorations and school text already baked into the image). The system overlays and aligns only the **dynamic member fields** (name, code, photo, QR, dates…) on top of that artwork. Design assignment is rule-driven and re-configurable from the dashboard — future changes require **no code changes**.

### Designs (seeded)

| # | Key | Label (Amharic) | Assignment rule |
|---|-----|-----------------|-----------------|
| 1 | `category_a` | ህጻናት | `age_group` → category letter **A** (7–13) |
| 2 | `category_b` | ማዕከላዊያን | category letter **B** (14–17) |
| 3 | `category_c` | ወጣቶቹ | category letter **C** (18+) |
| 4 | `honorary` | የክብር አባላት | `member_type = 'honorary'` |
| 5 | `leadership` | ኃላፊት / Leadership | **any staff position the admin selects** from the dashboard (e.g. department heads) |

### Non-goals (v1)

- No change to member codes, QR payload, generation/renewal flow, eligibility, rate limits, or the public verification page.
- No per-member design freeze (design resolves live at render time — same semantics as today's global layout edits).
- No editing of baked-in static text (invocation, titles, captions) in artwork mode — the legacy designer keeps that capability.
- Legacy template/designer remain fully functional (kept as **Legacy**, per decision D4).

---

## 2. Decisions (confirmed with user)

| ID | Decision |
|----|----------|
| **D1 — Precedence** | **Position → Honorary → Category.** A member holding a mapped leadership position gets design #5 even if honorary or in category C; honorary beats category; category is the default axis. Ties inside one rule type: lowest rule id wins (deterministic). |
| **D2 — Back side** | **Front + Back artwork per design.** Each design may have its own back artwork; **back is optional** — until uploaded, the current shared back template renders (progressive per-design activation for backs). |
| **D3 — Rollout** | **Hard block.** Generation (create + renew) returns a clear 422 "design not configured yet — upload artwork for: …" until **every active design has front artwork**. Additionally the viewer's PNG/PDF export buttons stay disabled with a readiness banner until the same condition holds, so **no card can be printed** before full setup. Viewing an already-generated card still works (legacy render during setup). |
| **D4 — Legacy designer** | Keep the slider-based designer and `_id_card_settings`, shown under a **"Legacy design"** label; it drives the fallback card used until artwork exists / for pre-existing cards. Removal is a later cleanup. |

---

## 3. Current state (verified)

- **Single template** `admin/id_cards/id_card_template_layout.php` (125 lines) renders front (logo, invocation, parish, titles, bar, photo, name, christian name, gender, age, code, 2 signature blocks, seal, footer) and back (titles, bar label, phone, address, emergency heading/name/phone, issue/expiry, QR + hint, footer) — labels baked in PHP, positioned by CSS vars.
- **Global settings** `IdCardLayout` → `system_branding._id_card_settings` (MEDIUMTEXT JSON), canvas **1011×638**, export via html2canvas `scale: 2` (→ 2022×1276 px) + jsPDF; `id-card-directory.js` and tests pin `width: 1011 / height: 638`.
- **Designer** `id_card_designer.js` + `preview.php` (dummy data, postMessage `id-layout`/`id-pick`) hosted in super-admin **Branding** section (`super-admin.php:1179`).
- **Upload machinery** `api_branding.php upload_asset` (279–400): 5 MB cap, finfo+getimagesize double MIME check, no SVG, ≤8000×8000 — reuse this validation pattern, do **not** modify `api_branding.php` (its test pins stay untouched).
- **Auth:** branding/designer = `super_admin`, `school_admin` (`access_control:231` + in-file); `preview.php` same in-file.
- **Category letters:** `MemberCategory::letterFor(age_group)` — A/B/C map exactly to ህጻናት/ማዕከላዊያን/ወጣቶቹ (`sql/017`).
- **Honorary:** `member_type ∈ {regular, special_regular, honorary}` (`MemberTypeService::KEYS`, `sql/019`).
- **Positions:** `member_staff_positions` ↔ `staff_positions` (sql/017), editable via `api_identity.php` (super_admin).
- **Migration numbering:** next free = **`sql/110_…`** (109 is the last).
- **Repo conventions:** no JSON column types ("shared-hosting safe" — use **MEDIUMTEXT**); asset dirs gitignored except tracked `.htaccess` (qr pattern); graceful feature-detection for pre-migration deployments (`hasLegacyFlag` pattern).

---

## 4. Target architecture

```
                       ┌──────────────────────────────┐
 member ──resolve──►   │ IdCardDesignService          │
 (id, member_type,     │  resolve()  pos→hon→cat→def  │
  age_group,           │  assertReady()  hard block D3│
  positions)           │  sanitizeFields()            │
                       └──────┬───────────────────────┘
                              │ design row (artwork URLs + fields JSON)
                              ▼
                       ┌──────────────────────────────┐
                       │ id_card_design_renderer.php  │  ← ONE renderer used by:
                       │ 1011×638 overlay contract    │   • view_id_card (real card)
                       └──────────────────────────────┘   • preview_design.php (editor preview)
                                                          → pixel-identical WYSIWYG, zero drift

 UI (super-admin Branding):  ID Card Designs manager
   • 5 design cards (front/back thumbs, ready badge, rule summary)
   • Artwork editor: upload front/back → canvas with draggable field chips (fake data)
   • Leadership design: searchable multi-select of active staff positions
   • Readiness banner: "N/5 designs ready — card printing is blocked"
   • Legacy designer below, labelled "Legacy design"
```

### 4.1 Coordinate & rendering contract

- **Canonical canvas: 1011×638 CSS px** (unchanged — export pipeline, html2canvas pins and directory UI keep working).
- Field configs stored as **px in 1011×638 space**: `{x, y, w?, h?, size, color, align, weight?, enabled}`.
- Artwork stored **resized server-side to exactly 2022×1276** (2× → crisp `scale:2` export), displayed at 1011×638.
- Overlay markup:

```html
<div class="id-card-template id-design id-front" style="position:relative;width:1011px;height:638px">
  <img class="id-design-art" src="/admin/id_cards/assets/designs/…" style="position:absolute;left:0;top:0;width:1011px;height:638px">
  <div class="id-design-field" style="position:absolute;left:…px;top:…px;width:…px;font-size:…px;color:#…;text-align:…">value</div>
  …
</div>
```

- Keeping class **`id-card-template`** means the existing export JS (`getExportElement` → `.id-card-template` cards[0]/cards[1]) works **unchanged**; view includes the renderer twice (preview + export container) exactly like today.
- All values through `htmlspecialchars`; member code through `MemberCodeFormat::html` (escapes internally); photo path resolved (R2 `publicUrl` first) **before** render — view already does this; renderer receives the resolved path.

### 4.2 Field registry (v1)

**Front:** `photo`, `full_name`, `christian_name`, `gender`, `age`, `member_code` (defaults **enabled**) · `logo`, `seal`, `sig_head`, `sig_admin` (image overlays, defaults **disabled** — artwork usually bakes them) · `sig_head_text`, `sig_admin_text` (text, disabled).
**Back:** `phone`, `address`, `emergency_name`, `emergency_phone`, `issue_date`, `expiry_date`, `qr` (enabled) · `qr_hint`, `foot_back` (text, disabled).

Every field per design/side: `enabled` toggle + geometry. First upload seeds a sensible default layout (centered column grid) so the editor is never empty. Static school texts (invocation, parish, titles, bar labels) are **not** registry fields in artwork mode — they live in the image.

### 4.3 Artwork upload validation (new endpoint, branding pattern)

| Check | Rule |
|-------|------|
| Method | PNG, JPEG, WebP only (**GIF rejected** — first-frame re-encode risk) |
| Size | 1 byte … 5 MB (same as branding) |
| MIME | finfo + getimagesize double-check, must agree (branding pattern) |
| Min source | ≥ 1011×638 |
| Aspect ratio | \|w/h − 1011/638\| ≤ **2%** (1.5846 ± 0.0317) — else reject with message stating the required ratio |
| Resize | imagecopyresampled → exactly **2022×1276**, same format (jpeg q90 / png / webp q90) |
| Storage | `admin/id_cards/assets/designs/design_{id}_{front\|back}.{ext}`, web path `/admin/id_cards/assets/designs/…` |
| Replace | unlink old file on replace/clear |
| Dir hardening | tracked `.htaccess` (`Options -ExecCGI -Indexes` + script-extension deny) + `.gitignore` `admin/id_cards/assets/designs/*` + `!…​/.htaccess` — **mirror the qr dir pattern exactly** (test-pinned shape) |

---

## 5. Data model — `sql/110_id_card_designs.sql` (idempotent, repo style)

```sql
CREATE TABLE IF NOT EXISTS `id_card_designs` (
    `id` INT UNSIGNED NOT NULL AUTO_INCREMENT,
    `design_key` VARCHAR(32) NOT NULL,            -- category_a/b/c, honorary, leadership
    `label_am` VARCHAR(100) NOT NULL,
    `label_en` VARCHAR(100) NOT NULL,
    `front_image_path` VARCHAR(255) DEFAULT NULL, -- /admin/id_cards/assets/designs/…
    `back_image_path` VARCHAR(255) DEFAULT NULL,
    `front_fields` MEDIUMTEXT DEFAULT NULL,       -- JSON string (no JSON type — repo convention)
    `back_fields` MEDIUMTEXT DEFAULT NULL,
    `is_active` TINYINT(1) NOT NULL DEFAULT 1,
    `is_default` TINYINT(1) NOT NULL DEFAULT 0,
    `sort_order` SMALLINT UNSIGNED NOT NULL DEFAULT 0,
    `created_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    `updated_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (`id`),
    UNIQUE KEY `uq_id_card_designs_key` (`design_key`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `id_card_design_rules` (
    `id` INT UNSIGNED NOT NULL AUTO_INCREMENT,
    `design_id` INT UNSIGNED NOT NULL,
    `rule_type` ENUM('position','honorary','category') NOT NULL,
    `position_id` INT UNSIGNED DEFAULT NULL,      -- rule_type='position'
    `category_letter` CHAR(1) DEFAULT NULL,       -- rule_type='category' (A|B|C)
    `created_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (`id`),
    UNIQUE KEY `uq_rule_position` (`rule_type`, `position_id`),
    UNIQUE KEY `uq_rule_category` (`rule_type`, `category_letter`),
    KEY `idx_rules_design` (`design_id`),
    CONSTRAINT `fk_rules_design` FOREIGN KEY (`design_id`)
        REFERENCES `id_card_designs` (`id`) ON DELETE CASCADE,
    CONSTRAINT `fk_rules_position` FOREIGN KEY (`position_id`)
        REFERENCES `staff_positions` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
```

**Seeds (guarded `WHERE NOT EXISTS`):** 5 design rows (labels above, `sort_order` 1–5); rules: `category A→1, B→2, C→3`, `honorary→4`; **no** position rules (admin selects them); `is_default = 0` everywhere (resolver-null is handled explicitly, §6).

**Pre-migration behaviour:** `IdCardDesignService` feature-detects the table (`tableExists()`, `hasLegacyFlag` pattern) → all calls no-op → system behaves exactly as today. Nothing breaks if code ships before the migration runs.

---

## 6. Resolution algorithm (`IdCardDesignService::resolve`)

Inputs: member row (`member_id`, `member_type`, `age_group`) + held position ids.

```
1. POSITION   active rule rule_type='position' whose position_id ∈ member's held positions
              (JOIN active designs; ORDER BY rule.id ASC LIMIT 1)      ← D1 first
2. HONORARY   if member_type === 'honorary' → active 'honorary' rule's design
3. CATEGORY   letter = MemberCategory::letterFor(age_group)
              → active 'category' rule with category_letter = letter
4. DEFAULT    active design with is_default = 1
5. NULL       no match
```

- Each step filters `d.is_active = 1`; memoized per request.
- **At generate:** after the readiness gate, `resolve() === null` → `DomainException` 422 *"No ID card design matches this member — map a position, category rule, or set a default design."* (reachable only for members with a code but no category — the code-allocation step already blocks most such members; this is the belt-and-braces branch).
- **At view:** `resolve() === null` or design has no front artwork → **legacy template render** (pre-existing cards stay viewable, D3).
- **Not stored on the member** — live resolution (consistent with today's "layout edits apply to all cards" semantics). Freezing the design per card is listed as a future option (§12).

### Readiness gate (D3) — `assertReady()`

```php
// table missing → no-op (pre-migration)
// else: every is_active=1 design must have front_image_path
// else → DomainException 422:
//   "ID card designs are not ready. Upload front artwork for: ህጻናት, ማዕከላዊያን, …
//    (Super Admin → Branding → ID Card Designs)"
```

- Wired into **`generate_id_card.php`** (both `generate` and `renew`) after eligibility, **before any write** (fail fast, no side effects).
- Viewer: same condition drives a readiness banner + **disabled PNG/PDF export buttons** (page itself still renders — legacy path — so the directory, self-heal and reference views keep working).

---

## 7. API — new endpoint `admin/api_id_card_designs.php`

**Access:** new `ROLE_MAP` entry `'api_id_card_designs.php' => ['super_admin', 'school_admin']` in `access_control.php` + in-file session/role re-check + in-file `FeatureGate::isEnabled('id_cards')` + `validateCsrf` on POST + `SecurityAuditService::record` on every mutation (all patterns proven in `api_identity.php` / `api_qr_roster.php`).

| Action | Method | Payload | Notes |
|--------|--------|---------|-------|
| `list` | GET | — | designs (paths, decoded fields, rules grouped, position rule summaries), readiness `{ready, missing[]}`, active positions for the picker (or reuse `api_identity list_positions`) |
| `save_fields` | POST | `design_id, side, fields` | `sanitizeFields()`: per-field clamp to 1011×638, `size` 8–120, `color ^#[0-9A-Fa-f]{6}$`, `align ∈ {left,center,right}`, `enabled` bool, unknown keys stripped, ≤200 fields |
| `upload_artwork` | POST | `design_id, side, file` | §4.3 validation + resize + store + unlink old + audit |
| `clear_artwork` | POST | `design_id, side` | null path + unlink + audit |
| `save_positions` | POST | `design_id, position_ids[]` | replace the design's `position` rules (validate ids exist+active; empty list clears) + audit |
| `set_active` | POST | `design_id, is_active` | toggle + audit |
| `set_default` | POST | `design_id` | clears other defaults (single default) + audit |

`api_branding.php` is **not modified** (upload lives here; branding test pins untouched).

---

## 8. Editor UX (super-admin → Branding section)

New block **"ID Card Designs"** above the existing designer (which gets a **"Legacy design (background + sliders)"** sub-heading):

1. **Design grid (5 cards):** label, front/back thumbnail (or upload placeholder), readiness badge (✓ front / back optional), rule summary ("A · 7–13", "honorary", "3 positions"), Edit button.
2. **Design editor (inline panel or modal):**
   - **Artwork tab:** upload/replace/clear front & back (client-side ratio hint before upload; server errors surfaced verbatim).
   - **Fields tab:** canvas = artwork + **draggable field chips rendered with fake sample data** (መስፍን መስፍን መስፍን, sample code `A-76392`, sample gender/age/dates, QR placeholder box, photo outline box — same dummy set as `preview.php`). Drag = move; corner handles = resize (photo/QR/box fields); arrow keys = 1 px nudge (precision); side panel per field: enable toggle, X/Y/W/H/size numeric inputs, color, align. Live numeric ↔ drag sync.
   - **WYSIWYG guarantee:** the editor's preview iframe loads **`preview_design.php`** — session/role gated, renders the *actual* renderer with the *actual* draft fields + sample values, debounced ~250 ms via `fetch` → inject same-origin HTML. Because both the editor and the real card call the same PHP renderer, **what you align is what prints** (no second implementation to drift).
   - Save → `save_fields` (single-flight `busy()` pattern, toast, CSRF from meta tag — copy `identity_codes_section` UX contracts: no `confirm()`/`prompt()`, DangerConfirm only if destructive).
3. **Leadership design → Positions sub-tab:** searchable multi-select checklist of active `staff_positions` (data from `api_identity.php?action=list_positions` — read-only reuse), showing dept + title; Save → `save_positions`. Seeded later positions need re-selection only if newly created (list always live) — **updating the mapping later is a dashboard action, zero code** (user requirement).
4. **Readiness banner** at section top: "X/5 designs ready — card printing is blocked until all front artworks are uploaded" (green when ready).
5. Category/honorary rules are **display-only** in v1 (seeded; reassignable later if ever needed).

---

## 9. File-by-file change map

### New

| File | Purpose |
|------|---------|
| `sql/110_id_card_designs.sql` | Tables + seeds (idempotent) |
| `admin/backend/services/IdCardDesignService.php` | resolve / assertReady / sanitizeFields / artwork validate+resize+store / feature detection |
| `admin/id_cards/id_card_design_renderer.php` | Single overlay renderer (front/back), escaping, `id-card-template` class |
| `admin/id_cards/preview_design.php` | Role-gated draft renderer for the editor iframe |
| `admin/api_id_card_designs.php` | Endpoint (§7) |
| `admin/js/id_card_designs.js` | Manager grid + artwork/fields/positions editor |
| `admin/id_cards/assets/designs/.htaccess` | Tracked dir hardening (qr pattern) |
| `tests/security/test_id_card_designs_v2.py` | Contract pins (§10) |
| `docs/ID_CARD_DESIGNS_V2_DESIGN.md` | This plan, promoted to design doc |

### Modified

| File | Change |
|------|--------|
| `admin/access_control.php` | +1 ROLE_MAP entry (additive only) |
| `admin/id_cards/view_id_card.php` | resolve → renderer branch / legacy fallback; readiness banner + export-button gating |
| `admin/id_cards/generate_id_card.php` | `assertReady()` gate + resolver-null DomainException (after eligibility, before writes) |
| `admin/dashboards/super-admin.php` | Designs manager block + readiness banner + `<script id_card_designs.js>` boot in branding section |
| `admin/css/id_card.css` (or new `id_card_design.css`) | Overlay + editor canvas styles |
| `.gitignore` | `admin/id_cards/assets/designs/*` + `!…​/.htaccess` |
| `docs/OPERATIONS.md` | Artwork spec (ratio, min size, 2022×1276), upload dir permissions, hard-block note |

### Untouched (explicitly)

`id_card_template_layout.php`, `id_card_designer.js`, `preview.php`, `IdCardLayout.php`, `api_branding.php`, `_id_card_settings` — the entire legacy path (D4) plus all R1-pinned files.

---

## 10. Test plan

### New pins — `tests/security/test_id_card_designs_v2.py`

1. **Schema:** sql/110 has both tables `IF NOT EXISTS`, 5 design seeds with exact keys, 3 category rules + 1 honorary rule, `MEDIUMTEXT` (no `JSON` type), FK cascade.
2. **Precedence:** service code pins step order — position query before honorary before category (token order), `ORDER BY r.id` determinism, `is_active` filter present in each step.
3. **Gate:** `generate_id_card` contains the `assertReady` call *before* the first `UPDATE`/QR write (token index order); DomainException message contains "front artwork"; `view_id_card` contains both renderer include **and** legacy template include (fallback branch); export-gating token present.
4. **Renderer:** every member value passes `htmlspecialchars` (negative pin: no bare `<?= $full_name`); `MemberCodeFormat::html` used for code; class `id-card-template` present (export-JS contract); canvas `1011px`/`638px` literals.
5. **API:** ROLE_MAP entry exists; `validateCsrf` present; `FeatureGate::isEnabled('id_cards')` present; aspect constant `1.5846`-family token; 5 MB cap; `SecurityAuditService::record` on mutations; no SVG accepted.
6. **Upload dir:** `.htaccess` tracked with `Options -ExecCGI -Indexes` + script deny; gitignore `designs/*` + exception line (mirror qr test shape).
7. **Legacy preserved:** `id_card_designer.js`, `preview.php`, `IdCardLayout::designerSchema` still exist and keep their key tokens (D4).
8. **`php -l`** over every touched/new PHP file (CI authority).

### Existing suites that must stay green (regression review)

| Suite | Why safe / watch-outs |
|-------|----------------------|
| `test_id_card_subsystem_hardening` | Template file untouched (drift harness ✓); view/generate changes are **additive** — all `assertIn` tokens preserved; ROLE_MAP additions are `assertIn` ✓. Watch: keep absolute requires, no `debug` params, canonical QR filename tokens. |
| `test_identity_management` | No identity file modified. |
| `test_qr_attendance_hardening` | `generate` payload `'/member.php?code='` untouched. |
| `test_branding_logo_pipeline` | `api_branding.php` untouched. |
| `test_member_photo_r2` / photo pins | Photo files untouched; view's R2 resolution order preserved before render. |
| Feature-gate / structure pins | `FeatureGate.php` untouched; only additive `access_control` entry — re-grep `ROLE_MAP` pins during implementation for any exact-list assertions. |
| Full suite | **110 env baseline / zero regressions** before PR. |

---

## 11. Delivery plan (standing workflow: branch → PR → CI all-green → merge)

### PR A — Backend, inert (schema + service + API + tests)
1. `sql/110` migration + seeds.
2. `IdCardDesignService` (feature-detected: table missing → no-op everywhere).
3. `api_id_card_designs.php` + ROLE_MAP entry.
4. Upload dir `.htaccess` + gitignore.
5. `test_id_card_designs_v2.py` (schema/API/service pins; gate pins reference service, not yet wired).
6. Full suite → PR → CI green → merge. **Deployable with zero behavioural change** (gate not wired yet; migration applied per repo convention via phpMyAdmin).

### PR B — Render + editor + gate activation
1. Renderer + `preview_design.php`.
2. `view_id_card` branch (renderer/legacy fallback + banner + export gating) and `generate` gate wiring.
3. Super-admin manager UI + `id_card_designs.js` (artwork upload, field alignment editor, positions multi-select, readiness banner, Legacy label).
4. Gate/parity/UX pins; `docs/OPERATIONS.md` + design doc promotion.
5. Full suite → PR → CI green → merge.

**Post-merge rollout (ops):** deploy → run `sql/110` (if PR A deploy happened earlier, already applied) → **card printing blocked** → admin uploads 5 front artworks (ratio 1.5846, ≥1011×638), aligns fields with sample data, selects leadership positions → banner green → generation and exports unlock with the new designs. Back artwork optional per design (D2). Release note must call out the hard-block window (D3).

**Estimated effort:** PR A ≈ small–medium; PR B ≈ medium–large (editor UI is the bulk).

---

## 12. Risks & mitigations

| Risk | Mitigation |
|------|------------|
| Hard-block surprises production right after PR B merge | Readiness banner in dashboard + explicit 422 message listing missing designs + release note; PR A deploys inert beforehand so only PR B flips the switch |
| Editor preview drifts from printed card | Single shared PHP renderer for preview **and** real card (`preview_design.php` injects server HTML — no second JS implementation) |
| Bad artwork aspect ratios rejected late | Client-side ratio hint before upload + server error states exact required ratio (1011:638 ≈ 1.5846) |
| html2canvas fidelity with absolutely-positioned overlay | Same element classes/structure as today; artwork is same-origin `<img>` (no CORS); QR keeps `crossOrigin="anonymous"` |
| `sql/110` not applied on a host | Feature detection → total no-op → legacy behaviour (repo's proven pattern) |
| Existing test pins broken by view/generate edits | Additive-only edits; token-by-token regression review (§10) + full suite at 110 baseline |
| Members resolving to no design (code but no category) | Explicit 422 at generate with actionable text; legacy fallback at view for pre-existing cards |
| Upload dir missing on SFTP deploys (2026-10-23 incident class) | Tracked `.htaccess` guarantees dir exists on clone; OPERATIONS entry for manual deploys; generate gate message distinguishes "artwork missing" from "directory unavailable" (existing directory errors unchanged) |

## 13. Future options (explicitly out of v1)

- Freeze resolved design per card at generation (`members.id_card_design_id`) for print integrity.
- Additional designs / category re-assignment UI (schema already general: any design ↔ any rule).
- Overlay text fields for editable captions in artwork mode.
- Retire legacy designer + `_id_card_settings` once all deployments are artwork-driven.
