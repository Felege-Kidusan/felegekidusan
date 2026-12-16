# ID Card Printing System — End-to-End Plan

Status: **approved 2026-12-14, implemented** · Date: 2026-12-14 · Branch base: `cc80b08e`
Scope decisions (user, 2026-12-14): same-page pairs · full A4 sheet cut by hand · full
tracking + Analytics tab · tabs live only in the existing ID Card section (hr-dept).

> **Scope addendum (owner, 2026-12-14): the multi-design system was rolled back.**
> PRs #134–#138 (5 designs, artwork hub, readiness gates) were reverted to the single
> legacy card design; the printing system above is unchanged except: the readiness
> banner/gates are gone (Generate depends on selection alone), `render_batch` always
> renders, fragments render `id_card_template_layout.php` (side-split via
> `$ID_CARD_SIDE`), the per-design distribution chart/`distribute()` were removed, and
> the OPERATIONS runbook moved `§8.5` → `## 8.`. `sql/110` was removed from the repo;
> `sql/111` (print tracking) is untouched. The body below records the as-approved
> plan; this addendum describes what shipped.

---

## 1. Goal

Turn the current per-member export into a **batch print system**: select members from the
existing server-backed directory, generate a print-ready **A4 sheet PDF** (5 members =
10 card faces per sheet, front + mirrored back side by side), track what was printed, and
see analytics — all as new tabs inside the existing **ID Card Management** section.

## 2. Print engineering (researched)

### 2.1 Card + sheet geometry (single source of truth: `IdCardPrintSheet`)

| Constant | Value | Why |
|---|---|---|
| Card trim | **85.6 × 54.0 mm** (CR80 / ISO 7810 ID-1) | credit-card size; 85.60×53.98 rounded |
| Renderer canvas | 1011 × 638 px | **= CR80 at exactly 300 DPI** (85.6 mm × 300/25.4 = 1011 px) — existing canvas is already print-resolution |
| Page | A4 portrait 210 × 297 mm | user's paper |
| Grid | **2 columns × 5 rows**, each **row = one member: front left, back right** | 5 members = 10 faces = exactly fills 2×5; row = cut strip → flip the right piece → joined card |
| Gutter | 2.5 mm both axes | room for the blade; two passes per gap when hand-cutting |
| Grid size | 2×85.6 + 2.5 = 173.7 mm wide · 5×54 + 4×2.5 = 280 mm tall | |
| Margins | **18.15 mm** left/right · **8.5 mm** top/bottom (centered) | ≥ printer non-printable area (~3 mm on Epson L-series) |
| Bleed | default **1 mm**, options 0/1/2 | uniform art scale ≈1.037 → ≥1 mm on every edge, never reaches the neighbour's trim |
| Cut lines | dashed trim rectangle (2/1.5 mm dash, 0.25 pt, `#111827`) at the exact cut line, drawn in the PDF | visible on every card edge regardless of bleed; the blade follows it and the cut removes most of the hairline |
| Footer | 6 pt in bottom margin: sheet n/N · member codes · "print at 100%" | sheet-to-member matching (manifest) |

**Back mirroring (the alignment core):** the back face is rendered normally, captured,
then flipped **in-canvas** (`ctx.scale(-1, 1)`) — deterministic, no html2canvas CSS-transform quirk, so the printed back is a horizontal mirror.
After cutting, flipping the right-hand piece left-to-right un-mirrors it — it reads
correctly and lands exactly behind its front. Front is always the **left** cell, back
always the **right** cell of the same row.

**Placement:** images placed as `87.6 × 56 mm` bleed boxes centered on each trim cell
(`x − 1.585 mm`, `y − 1.0 mm`), so a ±1 mm cut drift never shows white.

### 2.2 Rasterization → PDF

1. `render_batch` (server) returns per-member front/back HTML fragments from the **same
   `id_card_template_layout.php`** the viewer uses (one side per include via
   `$ID_CARD_SIDE`). Fragments use **local paths only** (photo, QR) — no CDN, so the
   html2canvas canvas can never be tainted.
2. Client captures each fragment at **scale 1 → 1011×638 px = 300 DPI** (documented
   sweet spot for inkjet; QR stays scannable), JPEG q≈0.92.
3. **jsPDF** (`unit:'mm', format:'a4'` — already proven on the viewer page, same CDN +
   SRI) assembles pages: bleed-box images, dashed trim lines, footer text. PDF preserves mm
   exactly; viewers can't silently rescale it like PNG/JPG.
4. Job cap: **150 members (30 sheets)** per package; larger batches = successive jobs.

### 2.3 Operator runbook (bilingual, shown in the tab + OPERATIONS §8)

1. **Test on plain paper first** with the *Test sheet* button (grid + marks + numbers +
   a 100 mm ruler line) — measure the card: must be 85.6 mm wide.
2. Print dialog: **A4 · Portrait · Scale 100 % / Actual size · Margins None ·
   Background graphics ON · never "Fit to page"** (Chrome's own dialog prints 1:1; some
   system dialogs shrink).
3. Single-sided print on the **inkjet-coated side** of the PVC sheet; paper type
   *Photo/Thick*, quiet mode on, print density −20 % if ink smears (Epson L-series).
4. Dry 10–15 min (24 h before stacking/laminating).
5. Cut on the corner marks (guillotine: all cuts one way first, then rotate).
6. Join: flip the **right-hand (back) piece left-to-right** onto its front; laminate
   (125 µ pouch) or fold-mount; round corners 3 mm; punch top-centre for lanyards.

## 3. Product design — the three tabs

`section-idcards` (hr-dept, roles super_admin / school_admin / hr_dept — same as
view/generate today) becomes:

```
[ Directory ]  [ Print ]  [ Analytics ]
```

- **Directory** — the existing table, untouched (search, pagination, generate/renew).
- **Print** — search/filters + multi-select + settings + generate.
- **Analytics** — KPIs + charts (Chart.js `chart.umd.min.js`, already loaded).

### 3.1 Print tab

- **Search backend = the same engine and eligibility predicate**: the shared
  `PaginatedList` component → `api_id_card_print.php?action=members` (id_cards
  columns + `MemberDirectoryService::idCardEligibilitySql()`), because the
  print-status filter (`pending`/`printed`) is server-side — the Directory keeps
  `api_list_members.php` untouched.
- **Filters:** card status (`has card` default ON — only generated cards are printable),
  print status (all / pending / printed), member type.
- **Selection:** checkbox per row, select-all-visible, persistent selection across
  pages (id → {code,name} map), tray with count + Clear. Only `generated` rows checkable.
- **Gate:** none beyond selection — Generate is enabled as soon as ≥1 member is
  selected (the designs-readiness gate was rolled back with the multi-design system).
- **Settings** (persisted in `localStorage`): bleed 0/1/2 mm, cut marks on/off, footer
  on/off (persisted in localStorage).
- **Actions:**
  - `Generate print package (N members · S sheets)` → `dcAsk` MEDIUM confirm →
    batch render → rasterize → jsPDF download → **mark printed** (part of the confirm)
    → toast + stats refresh.
  - `Mark selected as printed` (no PDF — printed elsewhere) → dcAsk MEDIUM.
  - `Download manifest CSV` (member code, name, sheet, row, side).
  - `Test sheet` (no member art — calibration page).
- **Instructions** accordion, bilingual (runbook above).

### 3.2 Analytics tab ("beta data visualizer")

- **KPI tiles:** eligible members · cards generated · printed (of generated) · expired.
- **Doughnut:** generated cards → printed vs pending (plus not-generated slice).
- **Bar:** print jobs per month (last 6 months).
- **Table:** recent 10 jobs (date, operator, members, sheets).

## 4. Data model — `sql/111_id_card_print_jobs.sql`

```sql
ALTER TABLE members ADD COLUMN id_card_printed_at DATETIME NULL;   -- guarded
CREATE TABLE IF NOT EXISTS id_card_print_jobs (
  id INT AUTO_INCREMENT PRIMARY KEY,
  printed_by INT NOT NULL, member_count INT NOT NULL, sheet_count INT NOT NULL,
  bleed_mm DECIMAL(3,1) NOT NULL DEFAULT 1.0, note VARCHAR(255) NULL,
  created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP
);
CREATE TABLE IF NOT EXISTS id_card_print_job_members (
  job_id INT NOT NULL, member_id INT NOT NULL,
  sheet_no INT NOT NULL, slot_row TINYINT NOT NULL,   -- 0..4
  PRIMARY KEY (job_id, member_id), KEY (member_id)
);
```

`id_card_printed_at` drives row filters + KPIs; the two tables drive history + charts.
Backfill: none (history before this feature is unknowable — printed_at stays NULL).

## 5. Backend — `admin/api_id_card_print.php`

Roles: `super_admin`, `school_admin`, `hr_dept` (mirrors `view_id_card`/`generate_id_card`
ROLE_MAP). CSRF on every mutation; `SecurityAuditService::record` on `mark_printed`;
all messages via `$safeMessage`; ids bounded (≤150/job), prepared statements only.

| Action | Method | Does |
|---|---|---|
| `stats` | GET | KPIs, chart series (doughnut, jobs/month), recent jobs |
| `sheet_layout` | GET | `IdCardPrintSheet::layout()` JSON (geometry single source for the tab, API and tests) |
| `render_batch` | POST `ids[]` | per-member front/back HTML fragments (legacy template include, local paths) |
| `mark_printed` | POST `ids[]`, meta | sets `id_card_printed_at`, inserts job + job_members (sheet/row computed server-side from ids order), audit |

New service `admin/backend/services/IdCardPrintSheet.php` — geometry constants +
`layout()` (slots, margins, bleed boxes, mark coords).

## 6. Frontend — `admin/js/id_card_print.js` + `hr-dept.php` edits

- Tabs markup in `section-idcards`; Directory markup byte-preserved (pins).
- Includes: `jspdf` + `html2canvas` (exact cdnjs URLs + SRI already proven in
  `view_id_card.php`), `id_card_print.js?v=…`.
- Capture pipeline: sequential (memory-safe) → in-canvas `scale(-1,1)` mirror for
  backs → `addImage` at bleed-box mm coords →
  dashed trim lines + footer via jsPDF primitives → `save()` → then mark printed.
- Native popups banned — all confirmations via `dcAsk` (`DangerConfirm.ask`, MEDIUM
  for generate and mark-printed).

## 7. Tests — `tests/security/test_id_card_print.py`

1. **Geometry (harness):** grid fills A4 exactly with printable margins (18.15 / 8.5 mm);
   10 slots / 5 members; every row pairs front(left)+back(right); partial sheets via
   sheet/slot helpers; 1011 ↔ 85.6 mm @ 300 DPI pin; bleed box grows every edge and
   never covers a neighbour's trim rectangle.
2. **Mirroring contract (source pins):** back mirrored via `mirrorCanvas`
   (`ctx.scale(-1, 1)`); front cell always col 0, back always col 1.
3. **API:** role gate (the three roles, others 403), CSRF required on mutations,
   `render_batch` rejects non-generated members + >150 ids (no design gate — one
   legacy design always renders), `mark_printed` writes `printed_at` + job rows +
   audit, prepared statements.
4. **UI pins:** three tabs exist, Directory preserved, jspdf/html2canvas/chart includes,
  `dcAsk` used, no `window.confirm`, jsPDF `unit:'mm'`, selection-only Generate,
  manifest CSV columns.
5. **Migration:** numbering `111`, DATABASE.md count, guarded ALTER.
6. **Docs:** OPERATIONS §8 runbook pins (100 %, plain-paper test, dry time, mirror flip).

Plus: jsdom harness (selection persistence → sheet assembly with stubbed html2canvas/jsPDF
→ slot coords + mirror + footer assertions), fragment harness, full-suite parity
(env baseline 68/36 subtests), CI all-green.

## 8. Docs

- `docs/OPERATIONS.md` §8 — print runbook + calibration + troubleshooting.
- `docs/DATABASE.md` — migration 111 row (count 110 → 111 numbered files, `001`–`111`).
- This plan file, committed with the implementation PR.

## 9. Out of scope (explicit)

- Auto-duplex two-pass printing (user chose same-page pairs).
- Pre-cut sheets / card-tray geometry (pluggable later — geometry is isolated in
  `IdCardPrintSheet`).
- Server-side PDF generation, print-driver integration, reprint reminders.
- Super-admin copy of the section (user chose hr-dept only).

## 10. Delivery

One PR: `sql/111` + service + API + JS + tabs + tests + docs → full-suite parity →
CI all-green → merge → user pulls, runs a **plain-paper test sheet with a ruler**,
then the first real PVC run.
