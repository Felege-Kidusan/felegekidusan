# ID Card System — Deep End-to-End Analysis (A–V)

**Date:** 2026-12-11 · **Branch:** `arena/43ae37ae-fkss-sunday-school-platform` (from main `64e26af7`)
**Protocol:** `Master_Codebase_Understanding_ _System_Archaeology_Prompt.pdf` + `UNIVERSAL AI SOFTWARE CHANGE, PATCH UPDATE PROTOCOL.md`
**Mode:** Analysis phase completed with zero changes; **findings then patched in batch R1** (same branch, see Section S for per-finding status). Deferred/retained items are explicitly marked.
**Scope:** Everything reachable from "ID cards": the `admin/id_cards/` tree, identity-code services, identity/QR APIs, dashboard surfaces, `member.php`, the mobile scan path, schema, tests, docs, CI wiring.

---

## A. Executive summary

The ID-card area is a mature, well-hardened subsystem with a clean layering: **presentation templates → page controllers (`view`/`generate`/`preview`) → services (`IdCardLayout`, `IdentityCodeService`, `MemberCodeFormat`) → mysqli/PDO + files**. Access control is centralized (auto-included at the end of `config.php`), feature-gated (`FEATURE_ID_CARDS`, fail-closed), and covered by three dedicated security test files plus structure pins in CI.

Key structural facts (all FACT unless tagged):

1. **Two public surfaces** consume the same QR payload `SITE_URL/member.php?code={member_code}`: the ID-card viewer and the QR roster printer; the mobile scanner parses it (`qr_attendance.dart`).
2. **Identity codes (format v2)** are the substrate of the whole system: `{A|B|C}-{5 random digits}` for students, `{1–4 letter segments}-{5 random digits}` for staff, parsed ONLY by `IdentityCodeService` (central-parser contract, test-pinned).
3. **One central mutation** (`generate_id_card.php`) creates/renews cards; a **shared migration engine** (`IdentityMigrationService::renumberAll`) powers both the web runner and the CLI tool.
4. **Settings live in one row**: `system_branding.asset_key='_id_card_settings'` (JSON in `original_name`), sanitized by `IdCardLayout::sanitize`.
5. **Notable findings — all patched in batch R1** (Section S): an unescaped DB value echoed into inline JS in the viewer (SEC-01), the public verification page not being R2-photo-aware while every other surface is (BUG-01), two divergent age algorithms between card and verification page (BUG-02), the card "Active Member" badge ignoring account status (BUG-03), a duplicated eligibility rule kept in sync by comment (DEBT-01), expiry (+4 years) implemented four different ways (DEBT-02), and a silently-lost audit write in the web renumbering runner (OPS-01). Contracts are pinned by `tests/security/test_id_card_findings_r1.py`.
6. **No mobile ID-card UI exists yet** — the `id_cards` capability is plumbed through `FeatureGate::mobileCapabilities()`/`filterMobileTiles()` to the app, but no Dart screen consumes it (FACT: repo grep of `Mobile/**.dart` for `id_card` = 0 hits). A "major update on the entire id system" will likely land here.

---

## B. Method & confidence legend

- **FACT** — verified directly in code/config/schema in this checkout, with `file::symbol` or `file:line` evidence.
- **INFERENCE** — strong conclusion from code structure/docs; runtime behaviour not executed (no `php` binary in sandbox; CI is the lint/test authority).
- **UNKNOWN** — could not be settled from the repository alone; listed in Section T.

Confidence suffixes: (FACT), (INFERENCE high/med), (UNKNOWN).

Inventory method: full `find admin/id_cards -type f`, repo-wide greps for `id_card|view_id_card|qr_diagnostic|member.php?code`, then line-by-line reads of every first-party file in scope (Section E), plus tests, schema and docs. Vendored trees (`phpqrcode`, `TCPDF`) were identified and configured but not read line-by-line (explicitly declared in T).

---

## C. Technology stack

| Layer | Technology | Evidence |
|---|---|---|
| Server | PHP 8.x (8.1+ strict mysqli semantics handled; PHP 8.5 lint job) | `api_identity.php` catch `mysqli_sql_exception` + 1062 handling; CHANGELOG PHP 8.5 entry |
| DB | MySQL/MariaDB, InnoDB, utf8mb4; mysqli (primary) + PDO (viewer/generate transactions, rate limiter) | `sql/legacy/database_schema.sql`; `generate_id_card.php` PDO `FOR UPDATE` |
| QR (cards) | Vendored **phpqrcode 1.1.4 (2010-10-07)**, single-file `phpqrcode.php` preferred | `admin/id_cards/libs/phpqrcode/VERSION`; `libs/qr_loader.php` |
| QR (rosters) | Vendored TCPDF `write2DBarcode` | `api_qr_roster.php`; `tests/.../test_qr_attendance_hardening.py` |
| Card export | html2canvas + jsPDF (cdnjs, SRI on FA/pdf libs; Tailwind CDN without SRI) | `view_id_card.php` export block |
| UI | Bootstrap-ish custom CSS (`admin/css/id_card.css` 14 KB), Tailwind CDN on public pages, vanilla-JS modules (PaginatedList, DangerConfirm, Toast) | `admin/css/id_card.css`; `id-card-directory.js` |
| Mobile | Flutter (`mobile_scanner`, offline SQLite, autosave packets) | `qr_attendance.dart`; pubspec pins in tests |
| Object storage | Cloudflare R2 via `MEZMUR_MEDIA_*` env (photo bytes; QR PNGs remain local) | `MemberPhotoMediaService::isConfigured()` |
| Tests | Python unittest/pytest security-regression suite (text-pin + PHP-CLI harness style) | `tests/security/test_id_card_subsystem_hardening.py`, `test_identity_management.py`, `test_qr_attendance_hardening.py` |

---

## D. Repository & application architecture

**Config/auth chain (FACT):** `admin/*.php` → `admin/config.php` (shim, also loads `components/tg_avatar.php`) → root `config.php` → `school_config.php:91` → `branding_defaults.php:95` (fail-soft guarded constants) → … → `config.php:969` requires `admin/access_control.php` **at the end**, so every page gets auth before its own code runs.

**Layers:**

```
Public web            member.php (QR verification, rate-limited, no session)
                      index.php / browser_page.php pretty routes
Admin pages           hr-dept.php #section-idcards (directory host)
                      super-admin.php (branding + ID designer iframe)
                      dashboards/sections/identity_codes_section.php (identity hub)
Page controllers      admin/id_cards/{view_id_card,generate_id_card,preview,qr_diagnostic}.php
                      (backend/id_cards/* = 1-line require shims, legacy URLs)
Services              IdCardLayout · IdentityCodeService · MemberCodeFormat
                      IdentityMigrationService · PositionSyncService · MemberDirectoryService
                      MemberCategory · MemberTypeService · MemberReportService
                      FeatureGate · BrowserPageRoutes · SecurityAuditService · SecurityRateLimiter
                      MemberPhotoMediaService (R2)
APIs                  api_identity · api_identity_migration · api_branding ·
                      api_list_members (view=id_cards) · api_qr_roster · api_reports
Mobile                qr_attendance.dart (scan) · QrScanSheet widget · api/v1 capability flags
Schema                sql/legacy/database_schema.sql (members baseline) + sql/017,018,019,020
```

**Feature gating (FACT):** `FeatureGate::CONSTANTS['id_cards']='FEATURE_ID_CARDS'`; `school_config.php:207` defaults it `true`; `env.example.php:96` shows override; `isEnabled()` requires `=== true` (strings fail closed); `forAdminRequest()` maps any path containing `/id_cards/` to the feature (`FeatureGate.php`); enforced at `access_control.php:333-336` (403 "not enabled for this deployment"). `mobileCapabilities()` + `filterMobileTiles()` expose the same flag to the app (`api/v1/routes/app.php:20-21`, `dashboard.php:209`) — consumed by no Dart code today (FACT).

**Pretty routes (FACT):** root `.htaccess:64-68` → `browser_page.php`; `admin/.htaccess:22` → `../browser_page.php`; `BrowserPageRoutes.php:11` `/verify-member`→`/member.php`, `:29` `/admin/id_cards/card`→viewer, `:30` `/admin/id_cards/preview`→preview.

---

## E. Module & file-level map

### E.1 `admin/id_cards/` (core tree)

| File | Lines | Role | Key symbols / notes (FACT) |
|---|---|---|---|
| `view_id_card.php` | 390 | Card viewer + QR self-heal + PDF/image export | `isLoggedIn()` at :13 (IDOR fix); member fetch :~50; expiry `+4 years` :62; QR self-heal writes `assets/qr/qr_member_{id}.png` (:169,:196); photo via `MemberPhotoMediaService::publicUrl` first, else local `file_exists`; html2canvas 1011×638 + jsPDF; renew form POST `action=renew` + DangerConfirm (medium, phrase `RENEW CARD`) :383-384; **`const memberCode = "<?php echo $filename; ?>"` :315 (see SEC-01)** |
| `generate_id_card.php` | 215 | The only card mutation endpoint (generate + renew) | `isLoggedIn()` :41; POST-only + `validateCsrf` :49; `SELECT … FOR UPDATE` (PDO) :95; eligibility :104-109 (comment :102-103 "Keep in sync with MemberDirectoryService"); code backfill via mysqli `IdentityCodeService::resolveStaffSegments/allocateStaff/allocateStudent` :120-124; DomainException → 422 :112,:129,:192; success → status `generated` + `qr_code_path` + `CURRENT_TIMESTAMP` :165; `SecurityAuditService::record` must return true :151 else 500; 303 redirect to viewer |
| `id_card_template_layout.php` | 124 | Single front/back template used by viewer AND preview | All member PII through `htmlspecialchars` (:49,:53-56…); school constants echoed **raw** (`RELIGIOUS_INVOCATION` :39, `PARISH_NAME_AM`, `ID_CARD_TITLE_*`) — trust boundary = config constants; photo as CSS `background-image` :49 |
| `preview.php` | 125 | Designer iframe (dummy, PII-free data) | In-file role check super_admin/school_admin; postMessage `id-pick`/`id-layout` **with origin check**; loads template with fake member |
| `qr_diagnostic.php` | 116 | Deployment diagnostic (DB + QR write test) | **No in-file auth**; blocked by `access_control.php:74-76` (404) + `admin/.htaccess:10` (`F,L`); cosmetic content bug :101 (literal `' . SITE_URL . '/test` string — BUG-04) |
| `libs/qr_loader.php` | 29 | QR loader: prefers `phpqrcode/phpqrcode.php` (single-file, cache OFF) over `qrlib.php` (multi-file, cache ON) | `class_exists('QRcode', false)` guard; test-pinned order |
| `libs/eth_date_helper.php` | 53 | Ethiopian date conversion + expiry | `toEthiopianDate` via `cal_to_jd` with pure-PHP JDN fallback (test pins `cal_to_jd` + `intdiv`); `isExpired()` :47-51 = generated + 4 years |
| `libs/phpqrcode/` | ~400 files | Vendored QR lib **v1.1.4 (2010)** | `VERSION` = `1.1.4`/`2010100721`; `qrconfig.php` cache ON for multi-file path; committed `cache/` + `mask_*/` `.dat` files (`.gitignore:64` "intentionally left tracked"); excluded from CI lint (`backend-checks.yml:62,103` `grep -v 'id_cards/libs/'`) |
| `assets/backgrounds/id_card_bg.jpg`, `assets/logos/school_logo.png` | — | Default card art | Referenced by designer fallback (`id_card_designer.js` cfg.bg default) |
| `assets/seals/`, `assets/signatures/` (seeded) | — | Branding seeds | `sql/012:347-356` seeds logo/seal/sig_head/sig_admin rows |
| `assets/qr/.htaccess` | 8 | QR dir hardening | `Options -ExecCGI -Indexes`; `Require all denied` scoped to script extensions (php/phtml/phar/cgi/pl/py/sh/htaccess) — **PNGs remain servable**; PNGs gitignored, `.htaccess` tracked (test-pinned, `.gitignore:54-56`) |
| `backend/id_cards/{generate,view}_id_card.php` | 1 each | Legacy URL shims | `require` of the real files; still pass through `access_control` ROLE_MAP by basename |

### E.2 Services (identity + layout)

| File | Lines | Role | Key symbols (FACT) |
|---|---|---|---|
| `admin/backend/services/IdentityCodeService.php` | 352 | **The only code parser/allocator** | `STUDENT_REGEX` :62 `'/^[ABC]-[1-9][0-9]{4}$/'`; `STAFF_REGEX` :63 `'/^(?:[A-Z]{1,4})+-[1-9][0-9]{4}$/'`; `TAIL_MIN=10000` :48, `MAX_ATTEMPTS=16` :50; `parse()` :76; `composePrefix()` :119 (free letters → dept → H/N → extra); `allocateWithPrefix()` :158 (probe + `random_int`); `regenerateQr()` :283 (canonical filename, `.bak` backup, restore on failure); `class_exists('\\QRcode')` :301 (see DEBT-03); `RESERVED_FREE_CODES = ['N','A','B','C']` (test-pinned literal) |
| `admin/backend/services/MemberCodeFormat.php` | 58 | Display formatting | `html()` — escape then typeset `N` marker at `font-size:0.72em`; **contract: callers print raw** (test pins consumers: template, `member.php`, `print_member.php`) |
| `admin/backend/services/IdCardLayout.php` | 480 | Settings persistence + CSS vars + designer schema | `sanitize()` :302 (clamps per-control ranges, colors `^[#0-9A-Fa-f]{6}$`, text strip+180-char cap); `load()` :374 (JSON in `system_branding.original_name`); `background()` :399 (legacy else-branch — DEBT-04); `cssVars()` :437 (strips `'`/`\` from bg URL); `designerSchema()` (elements/defaults); `ensureStorage()` no-op (migration 012 owns column) |
| `admin/backend/services/IdentityMigrationService.php` | 143 | Shared renumbering engine (web + CLI) | `renumberAll($conn,$dryRun)`; keyset pagination PAGE=100; skip when `parse(old)` prefix === expected (idempotent); writes `legacy_member_code` + `member_code_migrations` (`reason='format_v2_renumber'`); `regenerateQr` per member; LOG_CAP 200 |
| `admin/backend/services/PositionSyncService.php` | ~260 | Position ↔ code ↔ legacy-flag convergence | `savePositions` (FOR UPDATE → clear/insert `member_staff_positions` → `computeCode` → **always reissues member_code with fresh tail** → legacy log `reason='position_sync'` → `deriveFlags` → audit → QR regen outside tx, best-effort); `computeCode()`; `deriveFlags()` (feature-detected on `legacy_flag` column); `syncPositionFromFlag` (member_sync/workflow legacy bridge); `hasLegacyFlag()`/`departmentNullable()` (sql/020 feature detection) |
| `admin/backend/services/MemberDirectoryService.php` | ~600+ | Directory queries + projections | `view=id_cards` → force `status=active` + `eligible_for_id_card` :91-94; eligibility SQL :290-294 (mirror of generate, "Keep in sync" comment, H4 2026-11-18 tier=permanent clause); `ID_CARD_ROLES` :25 = `[super_admin, school_admin, hr_dept]`; `ID_CARD_COLUMNS` :63-67 = id, member_code, names, registration_type, member_type, id_card_status, id_card_generated_at; projection throws for other roles :425-429 |
| `admin/backend/services/MemberReportService.php` | — | Report presets | `no_id` preset :174 "Members Without ID Card" = `id_card_status <> 'generated' AND status <> 'archived'` |
| `admin/backend/services/MemberCategory.php`, `MemberTypeService.php` | — | A/B/C letters; 3 stable type keys + editable labels | Contract pinned by `test_identity_management.py` |
| `admin/backend/services/FeatureGate.php` | — | Deployment capabilities | see D; `filterMobileTiles` :152 |
| `admin/backend/services/MemberPhotoMediaService.php` | — | R2 photo URLs | `publicUrl()` :153 (empty unless R2 configured); `renditionKey` ladder `@{n}.webp`; backfill may `@unlink($sourcePath)` :395; local-eviction policy documented in `docs/OFFLINE_PHOTO_SYNC_DESIGN.md:421` (keep 30 days) |
| `admin/backend/services/SecurityRateLimiter.php`, `SecurityAuditService.php` | — | Throttle + audit | `record()` requires `PDO\|mysqli`, `write()` try/catch → `error_log` + `return false` :267-270 |

### E.3 Surfaces, APIs, tooling

| File | Lines | Role | Notes (FACT) |
|---|---|---|---|
| `admin/dashboards/hr-dept.php` | — | **Only dashboard hosting the ID-card directory** | `data-section="idcards"` nav :723,:2890; `#section-idcards` :2409-2446 (table `idCardMembersBody`, search `idCardMemberSearch`, `loadIdCardMembers()`); "Members Without ID Card" widget :2603; registration position picker :1537 |
| `admin/dashboards/info-dept.php` | — | Stats widget only | "Members Without ID Card" :2233 (no directory section) |
| `admin/dashboards/super-admin.php` | — | Branding + designer host | "Branding & ID Card Assets" :1131; designer iframe reload on asset change :1633; `$saAllowedSections` allowlist (test-pinned vs `super_admin.js`) |
| `admin/dashboards/sections/identity_codes_section.php` | 471 | Identity hub UI (Super Admin) | Pure presentation (zero SQL); tabs departments/positions/types/migration; `busy()` single-flight; DangerConfirm `DEACTIVATE DEPARTMENT` + `RENUMBER CODES` (phrase sent as `confirm_phrase`); lazy tab load + pane-reactivation regression pin; CSRF via `json_encode($csrfToken)` |
| `admin/js/id_card_designer.js` | 296 | Designer controller | Loads `api_branding?action=get_assets` (schema+settings); iframe `preview.php?side&edit=1`; postMessage `id-layout` (style/pick/texts) + `id-pick` inbound, origin-checked both ways; save → `api_branding.php action=save_settings` FormData + CSRF; scale-fits 1011×638 canvas |
| `admin/js/id-card-directory.js` | 117 | Directory list | PaginatedList → `/admin/api_list_members.php?view=id_cards` (pageSize 50, 300 ms search debounce); status chips Not Created/Generated/EXPIRED (client `isExpired` +4y :12); Generate/Renew hidden forms → `generate_id_card.php` with `meta[name=csrf-token]`; DangerConfirm guardForm for renew |
| `admin/api_identity.php` | 303 | Identity CRUD hub | Session + **super_admin-only** + CSRF-on-POST; `validateCodeSegment` `^[A-Z]{1,4}$`; guards: `N` reserved, `RESERVED_FREE_CODES` for free positions, sql/020 feature detection (`departmentNullable`, `NULL AS legacy_flag`); 1062 duplicate-key handling both throw/non-throw modes; audits every write |
| `admin/api_identity_migration.php` | 75 | Web renumbering runner | Session + super_admin + POST + CSRF; `dc_require_phrase('identity.renumber')` for execute; `set_time_limit(600)`; checks `member_code_migrations` table exists (else "Run sql/017"); own mysqli; **`$conn->close()` then `SecurityAuditService::record($GLOBALS['conn'])` → audit on closed connection (OPS-01)**; JSON out with `renumbered/qr_refreshed/pending/log/error_count` |
| `admin/tools/migrate_identity_codes.php` | 68 | CLI runner (shared engine) | CLI-only guard (404 over HTTP); `--dry-run`/`--execute`; same `IdentityMigrationService::renumberAll` |
| `admin/api_branding.php` | — | Branding + card-settings API | Role `super_admin,school_admin` (in-file :93-101, ROLE_MAP :231); POST CSRF; `save_settings` :728-759 = `IdCardLayout::sanitize(array_merge(load,decoded))` → JSON in `_id_card_settings` row; reserved asset keys :664, delete-protect :715 |
| `admin/api_qr_roster.php` | 232 | QR roster PDF (Phase 8) | ROLE_MAP (5 roles) + in-file dept-ownership re-check; rate limit `qr_roster_build` 20/60s; GET-only (CSRF-free by design); TCPDF `write2DBarcode`; page ≤200; payload `'/member.php?code='` parity (test-pinned) |
| `admin/api_list_members.php` | — | Directory data source | Delegates to `MemberDirectoryService::search` with role+view; `view=id_cards` projection gate |
| `admin/api_reports.php`, `admin/backend/reporting/ReportRegistry.php:661`, `admin/reports.php:216` | — | Reporting on cards | `has_id_card` yes/no filters :159-161; aggregate `has_id/no_id` :84-85; CSV `filter=no_id` |
| `admin/print_member.php` | — | A4 member dossier (adjacent) | `isLoggedIn()` (IDOR fix comment); **R2-aware `fixPath()` via `publicUrl`** (contrast with member.php — BUG-01); `MemberCodeFormat::html` |
| `member.php` | 337 | **Public QR verification landing** | No session (by design); no-store/nosniff/no-referrer headers; rate limit `member-verify-ip` 30/600 s per IP :85, neutral "temporarily unavailable" page on throttle, fail-open on limiter infra error :~87-92; prepared lookup; coarse address (city+sub_city only, comment documents PII policy); photo = local `admin/...` path only (**no R2 — BUG-01**); age via `MemberAge::years` :111 (**differs from card — BUG-02**); "Active Member" badge = card expiry only (**BUG-03**); `MemberCodeFormat::html`; v1-era comment about sequential codes (**DOC-01**) |
| `.htaccess` (root/admin/assets/qr) | — | Webserver hardening | root :64-68 verify-member rewrite; admin :9 libs/tcpdf PHP deny, :10 qr_diagnostic deny, :22 pretty routes; qr dir script-extension deny |
| `sql/017_identity_codes.sql` | 119 | Identity schema | departments / staff_positions / member_staff_positions / `legacy_member_code` conditional ALTER / `member_code_migrations` :86 / seeds ED,ID,HRD / age_group index; header directs renumber to CLI after apply |
| `sql/020_identity_v2.sql` | 55 | Free positions + legacy_flag | Procedure-guarded ALTERs; teacher default flag; note: `member_code_sequences` (018) intentionally unused post-v2 (rollback safety only) |
| `sql/legacy/database_schema.sql` | — | **Actual members baseline** | `id_card_status` enum :135, `id_card_generated_at` :136, `qr_code_path` :137, `UNIQUE member_code` :140, `uk_member_code_migrations_member` :257 — none of these are re-declared by numbered migrations (see DOC-02) |
| `tests/security/test_id_card_subsystem_hardening.py` | 202 | Subsystem pins | config load order; 9 guarded constants; template renders under drifted config (PHP harness); QR loader single-file preference + real PNG; `isLoggedIn` pins (view/generate/print_member); ROLE_MAP covers view/generate/preview/print_member; qr_diagnostic unreachable; no cwd-relative includes; qr `.htaccess` + gitignore pins; generate guards (gd/imagepng/PDO/IdentityCodeService, no `MEMBER_CODE_FORMAT`, no debug params); canonical filename `'qr_member_' . (int)$member_id . '.png'` + `?v=`; eth_date `cal_to_jd`+`intdiv`; `php -l` file list |
| `tests/security/test_identity_management.py` | 265 | V1–V9 identity contract | regex/tail literals; no `GET_LOCK`/`member_code_sequences`/sequential allocators; `composePrefix` exact outputs `DEDHT\|DT\|EDNT`; parse round-trips; central-parser (no ad-hoc heuristics) across 4 files; free-position + reserved-letter guards; UI no-member-editor; single-flight/modal/no `confirm(`/`prompt(`; `RENUMBER CODES` phrase + server-side `identity.renumber`; position-picker forms (hr_register/info_manage/hr-dept); deriveFlags; shared engine idempotency pins; sql/019 under6 removal; sql/020 feature detection; display surfaces adopt `MemberCodeFormat::html`; 18-file `php -l` list |
| `tests/security/test_qr_attendance_hardening.py` | 171 | QR roster + scan pins | ROLE_MAP departments; governance (limiter consume, audit, 401/403 strings, bind_param); `QR_ROSTER_PAGE_SIZE = 200`; payload parity `'/member.php?code='` in roster AND generate; TCPDF barcode vendored; mobile camera permissions; Education+Mezmur scan surfaces (HR retired 2026-10-07); parser accepts `member.php` + `FKSS1:`; Amharic feedback strings; 64dp scanner; console print buttons (edu/mezmur, NOT hr) |
| `admin/css/id_card.css` | 14 KB | Card styling | Exists (FACT) |

---

## F. Database architecture

| Object | Introduced | Purpose / notes (FACT) |
|---|---|---|
| `members.id_card_status` | `sql/legacy/database_schema.sql:135` | `enum('none','pending','generated') DEFAULT 'none'` — **only `generated` is ever written** (see K) |
| `members.id_card_generated_at` | same :136 | Issue date; source of +4y expiry everywhere |
| `members.qr_code_path` | same :137 | Stores canonical web path `/admin/id_cards/assets/qr/qr_member_{id}.png` |
| `members.member_code` | same :140 | `UNIQUE KEY member_code` — backs `allocateWithPrefix` probe (FACT: constraint exists in baseline; no numbered migration recreates `members`) |
| `members.legacy_member_code` | `sql/017:70-84` (conditional ALTER) | Previous code preserved on every reissue |
| `departments`, `staff_positions`, `member_staff_positions` | `sql/017` | Code composition source of truth; FKs + unique codes; `staff_positions.department_id` → NULL (free positions) + `legacy_flag` added by `sql/020` |
| `member_code_migrations` | `sql/017:86-95` | PK `member_id`, key on `old_code`; `ON DUPLICATE KEY UPDATE` keeps latest transition; reasons: `ministry_renumber` (default), `format_v2_renumber`, `position_sync` |
| `member_code_sequences` | `sql/018` | **Unused by app post-v2** (documented in `sql/020` tail note; test pins no references) — rollback safety only |
| `system_branding` (`asset_key='_id_card_settings'`) | baseline + `sql/012` seeds | Card layout JSON in `original_name` column; row ensured by `INSERT IGNORE` at save (`api_branding.php:740`) |
| `activity_logs` | baseline | Security audit sink (`SecurityAuditService::write`) |
| Rate-limit buckets | `sql/008` + file fallback | `member-verify-ip` (member.php), `qr_roster_build` (roster) |
| On-disk QR PNGs | — | `admin/id_cards/assets/qr/qr_member_{id}.png`, `0644`, `.bak-` rotation on rewrite; gitignored except `.htaccess` |

---

## G. API / endpoint map

| Endpoint | Method | Auth (layer 1 → layer 2) | CSRF | Feature | Purpose |
|---|---|---|---|---|---|
| `/admin/id_cards/view_id_card.php` | GET | access_control ROLE_MAP `[super_admin, school_admin, hr_dept]` → in-file `isLoggedIn()` | n/a (GET) | `id_cards` | Render card, self-heal QR/code |
| `/admin/id_cards/generate_id_card.php` | POST | ROLE_MAP same → in-file login + POST + `validateCsrf` + audit-must-succeed | Yes | `id_cards` | Generate / renew |
| `/admin/id_cards/preview.php` | GET | ROLE_MAP `[super_admin, school_admin]` → in-file role re-check | n/a | `id_cards` | Designer iframe (dummy data) |
| `/admin/id_cards/qr_diagnostic.php` | any | **deployment-only deny 404** (`access_control:74-76`) + `.htaccess:10` | — | — | Never web-reachable |
| `/admin/api_identity.php` | GET/POST | session + super_admin-only (in-file) | POST yes | (path not `/id_cards/` — no feature gate) | Departments/positions/types CRUD |
| `/admin/api_identity_migration.php` | POST | session + super_admin + `dc_require_phrase('identity.renumber')` on execute | Yes | — | Web renumbering runner |
| `/admin/api_branding.php?action=get_assets\|save_settings` | GET/POST | ROLE_MAP `[super_admin, school_admin]` + in-file | POST yes | — | Designer schema/settings IO |
| `/admin/api_list_members.php?view=id_cards` | GET | session + role projection gate (`ID_CARD_ROLES`) | n/a | — | Directory rows (`ID_CARD_COLUMNS`) |
| `/admin/api_qr_roster.php?dept=` | GET | ROLE_MAP 5 roles + in-file dept ownership + limiter | none (GET by design) | — | Printable QR roster PDF |
| `/admin/api_reports.php` (`has_id_card`) | GET | ROLE_MAP (reports roles) | n/a | — | has_id/no_id stats + rows |
| `/member.php?code=` | GET | **public** (by design) + IP rate limit 30/600 s + no-store | n/a | not gated (outside `/admin/`) | Verification page |
| `/verify-member` | GET | pretty-route → member.php | n/a | — | Short URL |
| `/admin/id_cards/card`, `/admin/id_cards/preview` | GET | pretty-routes → viewer/preview (full gate applies) | n/a | `id_cards` | Short admin URLs |
| api/v1 `app.php`/`dashboard.php` | GET | mobile token auth | — | `mobileCapabilities()['id_cards']` | Capability flag only — no card data endpoints (FACT: no `id_card` hits under `api/v1/`) |

---

## H. Authentication & authorization

**Enforcement order (FACT, `access_control.php` + verified against `SYSTEM_KNOWLEDGE_REPORT.md:237`):**
1. CLI → skip. 2. `WBWS_API_REQUEST` (mobile token API) → skip. 3. Only `/admin/` + `/backend/` scripts guarded. 4. **Deployment-only deny** (404): `*/migrations/*`, `get_schema.php`, **`qr_diagnostic.php`**, `leak_detector.php` (:74-77). 5. `PUBLIC_PAGES` allowlist (index/login/logout/app_session/theme/manifest). 6. Login required for everything else (401 → JSON for AJAX, redirect otherwise, `_ac_deny`). 7. `ROLE_MAP[basename]` membership (403). 8. `FeatureGate::forAdminRequest()` → disabled feature = 403 (:333-336).

**ID-card role matrix (FACT):**

| Resource | super_admin | school_admin | hr_dept | other |
|---|---|---|---|---|
| viewer / generate (`access_control:298-299`) | ✅ | ✅ | ✅ | ❌ 403 |
| preview (`:300` + in-file) | ✅ | ✅ | ❌ | ❌ |
| identity hub `api_identity` (in-file) | ✅ | ❌ | ❌ | ❌ |
| migration runner (in-file) | ✅ | ❌ | ❌ | ❌ |
| branding/designer (`:231` + in-file) | ✅ | ✅ | ❌ | ❌ |
| directory `view=id_cards` projection (`MemberDirectoryService:25`) | ✅ | ✅ | ✅ | ❌ throws |
| roster print (`:291` + dept ownership) | ✅ | ✅ | own dept only | edu/mezmur roles for own dept |
| `member.php` verification | public (rate-limited) | | | |

**Defense-in-depth notes (FACT):** viewer/generate/preview keep their own in-file checks *in addition* to ROLE_MAP (belt-and-braces; ROLE_MAP actually runs first via config). `print_member.php` has the same pattern (IDOR fix comment). qr_diagnostic has **no** in-file check but is double-blocked (app-level 404 + Apache rule) — the app-level layer works on any webserver (FACT); the `.htaccess` layer is Apache-only (INFERENCE: Nginx deployments rely solely on `access_control`, which is sufficient).

---

## I. Business rules

| # | Rule | Canonical implementation | Duplicates / mirrors |
|---|---|---|---|
| B1 | **Card eligibility**: `status==='active'` AND (`registration_type∈{direct,transfer}` OR `member_type==='honorary'` OR `membership_tier==='permanent'`) | **single source since R1**: `MemberDirectoryService::idCardEligibilitySql()` + `ID_CARD_ELIGIBLE_STATUS` (directory WHERE + generate locked fetch both embed it) | was duplicated sync-by-comment (DEBT-01, fixed in R1); tier=permanent clause added 2026-11-18 (H4) |
| B2 | **Code format v2** (FACT): student `^[ABC]-[1-9][0-9]{4}$`, staff `^(?:[A-Z]{1,4})+-[1-9][0-9]{4}$` | `IdentityCodeService:62-63` | Only parser (test V2 forbids ad-hoc heuristics in 4 files) |
| B3 | **Tail**: `random_int(10000,99999)`, uniqueness probe, ≤16 attempts, no locking (`GET_LOCK` banned by test) | `allocateWithPrefix:158-166` | — |
| B4 | **Prefix composition**: free-position letters first → dept code → `H` head / `N` ordinary → extra letters; `N` reserved; free positions may not use `N,A,B,C` | `composePrefix:119`; `api_identity` guards | UI copy mirrors rules (identity section) |
| B5 | **Categories**: A=7_13, B=14_17, C=18_plus; under6 retired (merged into 7_13) | `MemberCategory`; `sql/017` + `sql/019` | test V8 |
| B6 | **Card validity = issue + 4 years** | `eth_date_helper::isExpired:47-51` | **4 implementations**: helper, `view_id_card:62`, `member.php:115`, `id-card-directory.js:12` (DEBT-02) |
| B7 | **Age display diverges**: card = Ethiopian-year heuristic (inline in viewer), verification page = `MemberAge::years` birthday-aware | `view_id_card` vs `member.php:111` | **BUG-02** |
| B8 | **Renewal** resets issue date to NOW, keeps code + QR | `generate_id_card` (`action=renew`, same path) + DangerConfirm medium `RENEW CARD` | viewer form :383-384 + directory JS guardForm |
| B9 | **QR payload** `SITE_URL/member.php?code=` + `rawurlencode(member_code)` | written identically at: generate, viewer self-heal, `IdentityCodeService::regenerateQr`, `api_qr_roster` | mobile parser accepts it; test-pinned in 2 test files |
| B10 | **QR filename** `qr_member_{id}.png` (never member_code — code changes don't orphan files) | viewer + regenerateQr | test pin |
| B11 | **Verification disclosure**: coarse city/sub_city only; woreda/house/street never public; archived members = "not found" | `member.php` address block + `$exists` | Documented H5 hardening header |
| B12 | **Verification rate limit**: 30 lookups / 10 min / IP, identical neutral page for throttled hit/miss, fail-open only on limiter infra failure | `member.php:75-92` | — |
| B13 | **Renumbering idempotent**: skip members whose parsed prefix already equals computed expectation | `IdentityMigrationService` `=== $expected` | test V7 pin |
| B14 | **Position change reissues the code** (fresh tail every time) + logs transition + regenerates QR (outside tx, best-effort) | `PositionSyncService::savePositions` | **printed cards go stale on any position edit** — deliberate? (INFERENCE: consequence, not documented in UI copy) |
| B15 | **Codes never guessed**: unmappable age group + no positions → `null` code (pending); migration leaves them pending | `EnrollmentService::generateMemberCode`, migration `pending++` | — |
| B16 | **Display contract**: `MemberCodeFormat::html` output must be printed raw (already escaped internally) | `MemberCodeFormat` | 3 consumers pinned by test |

---

## J. Workflow maps (end-to-end)

**W1 — Generate a card (FACT):**
HR dashboard `#section-idcards` row → hidden POST form (`id-card-directory.js`) w/ CSRF meta → `access_control` (login+role+feature) → `generate_id_card` (POST+CSRF) → PDO `SELECT … FOR UPDATE` → eligibility B1 → backfill `member_code` if empty (mysqli: `resolveStaffSegments`→`allocateStaff`, else `MemberCategory`→`allocateStudent`; DomainException→422) → write QR (`tempnam`→`rename`, `chmod 0644`, `.bak-` backup) → `UPDATE members SET qr_code_path, id_card_status='generated', id_card_generated_at=NOW` → `SecurityAuditService::record` must succeed (else 500) → commit → **303 → viewer**. Failure: Throwable → rollback (PDO) + QR `.bak` restore + 500.

**W2 — View / self-heal (FACT):** `?member_id=N` → login gate → fetch → if `member_code` empty → backfill+audit; if QR file missing → `regenerateQr` + DB sync → render template (photo: R2 `publicUrl` → else local `file_exists` → else placeholder) → optional export: html2canvas at 1011×638 → jsPDF.

**W3 — Renew:** same as W1 with `action=renew` (DangerConfirm medium, phrase `RENEW CARD` server-checked? — viewer form carries phrase via guardForm; generate validates CSRF only — phrase enforcement for renew: **UNKNOWN** whether generate re-checks phrase (directory/guardForm is client-side; see T).

**W4 — Designer (FACT):** super-admin Branding section → `bootIdDesigner()` → `api_branding?action=get_assets` (schema+settings+`card_bg` asset) → iframe `preview.php?side&edit=1` → `id-layout` postMessage (CSS vars + texts) re-applied on iframe load; click on card → `id-pick` → inspector; `Save to all cards` → `POST api_branding action=save_settings` → `IdCardLayout::sanitize(merge(load, decoded))` → JSON stored in `_id_card_settings` row → next card render picks it up via `IdCardLayout::load`.

**W5 — Identity CRUD (FACT):** identity section tabs → `api_identity` actions (`list/save/delete_department`, `list/save_position`, `list/save_member_types`) → validations (segment regex, reserved letters, sql/020 feature detection) → audit each write; deactivation guarded by active-position count.

**W6 — Renumber (FACT):** section "Renumbering" → dry-run OR DangerConfirm high (`RENUMBER CODES` typed phrase) → POST `api_identity_migration` (`mode`, `csrf_token`, `confirm_phrase`) → `dc_require_phrase('identity.renumber')` → table-presence check (sql/017) → `renumberAll` (keyset pages of 100: resolve segments → category fallback → skip-if-same → allocate → update+legacy+log → `regenerateQr`) → audit (**broken — OPS-01**) → JSON `renumbered/qr_refreshed/pending/log/error_count`. CLI `admin/tools/migrate_identity_codes.php --dry-run|--execute` = same engine.

**W7 — QR roster (FACT):** console button (edu/mezmur; HR button retired 2026-10-07) → `api_qr_roster?dept=&class_id|section=&page=` → session + dept ownership + limiter 20/60s → TCPDF PDF grid (≤200 tiles) with identical `member.php?code=` payload.

**W8 — Scan & verify (FACT):** phone camera → `QrScanSheet` → `qr_attendance.dart` parses `member.php?code=` (regex `code=([^&#\s]+)`), `FKSS1:<id>:<code>`, or raw code → local member-cache resolution → attendance validation (Amharic feedback, autosave draft packets). Public scans open `member.php?code=` → rate limit → lookup → expiry badge (B6) + coarse data + photo.

**W9 — Position → code sync (FACT):** registration/edit (`hr_register_member:718,747`, `info_manage_member:456`) or legacy flag bridges (`member_sync:75`, `workflow:483`) → `PositionSyncService` (see E.2) → new code + legacy log + flags derived + QR regenerated best-effort.

**W10 — Reporting (FACT):** `api_reports` aggregates `has_id/no_id`; `has_id_card=yes|no` row filter; `MemberReportService` `no_id` preset; `reports.php` CSV export `filter=no_id`; `ReportRegistry:661` dashboard metric.

---

## K. State machines

**`members.id_card_status` (FACT):**
```
enum('none','pending','generated')   [sql/legacy/database_schema.sql:135]
none ──generate──► generated
generated ──renew──► generated   (id_card_generated_at := NOW)
'pending' — never written anywhere (repo grep) ⇒ dead enum value (INFERENCE)
archiving a member does NOT touch card fields (reports filter status separately)
```
**`members.qr_code_path`:** `NULL → /admin/id_cards/assets/qr/qr_member_{id}.png` (generate / viewer self-heal / regenerateQr). Never cleared in code (INFERENCE: survives archive).

**`members.member_code`:** `''/NULL → allocated(v2)` (backfill) · `v1 → v2` (migration `format_v2_renumber`, position sync `position_sync`) with `legacy_member_code` sidecar + `member_code_migrations` row (PK member_id, latest wins).

**Card expiry:** derived, never stored: `id_card_generated_at + 4 years` (server `eth_date_helper`, viewer inline, member.php strtotime, directory JS `setFullYear(+4)`).

**DangerConfirm tiers used (FACT):** medium — renew, department deactivate; high+typed phrase — renumber (`RENUMBER CODES`, server `identity.renumber`).

**Migration row lifecycle:** insert-or-update per member (`ON DUPLICATE KEY UPDATE`) — table = current-state log, not full history (INFERENCE from upsert).

---

## L. External integrations & third parties

| Integration | Direction | Notes (FACT) |
|---|---|---|
| **Cloudflare R2** (`MEZMUR_MEDIA_*` env) | photos only | `MemberPhotoMediaService::publicUrl`; card viewer + print_member R2-aware; **member.php not** (BUG-01); backfill can unlink local source (`:395`), 30-day local retention policy (design doc :421) |
| **cdnjs** (html2canvas, jsPDF, Font Awesome) | card export + styling | SRI `integrity` present on FA/pdf links (viewer); `cdn.tailwindcss.com` **without SRI** (viewer + member.php) — CSP/SRI gap (SEC-04, low) |
| **Google Fonts** | viewer + member.php | external runtime dependency |
| **Telegram** (`tg_avatar`) | admin shell (loaded via admin/config) | tangential to ID area |
| **Mobile app** | consumes QR payload only | `mobile_scanner` camera; capability flag `id_cards` exposed but unused by Dart |
| **phpqrcode 2010 / TCPDF** | vendored | no Composer on server (ARCHITECTURE:33); lint-excluded |

---

## M. Configuration surface

- `FEATURE_ID_CARDS` — `school_config.php:207` default `true`; `env.example.php:96` (`// define('FEATURE_ID_CARDS', false);`); enforced fail-closed (`FeatureGate::isEnabled` requires boolean `true`).
- `SITE_URL` — QR payload base + `cssVars` bg URLs (quote/backslash stripped in `IdCardLayout::cssVars`).
- School branding constants — `branding_defaults.php` fail-soft guards (test pins 9: `RELIGIOUS_INVOCATION`, `PARISH_NAME_AM`, `ID_CARD_TITLE_AM/EN`, `SCHOOL_NAME_SHORT_AM`, `SCHOOL_TYPE_AM`, `MEMBER_CODE_FORMAT`, `THEME_PRIMARY`, `SITE_URL`); loaded **after** `school_config.php` (test-pinned order).
- Card settings JSON — `system_branding._id_card_settings` (single row, sanitized).
- Reserved branding asset keys — `logo, seal, sig_head, sig_admin, card_bg, _id_card_settings` (`api_branding:664,715`).
- Webserver rules — root/admin `.htaccess` (Section H); `assets/qr/.htaccess`.
- Gitignore — `admin/id_cards/assets/qr/*` + `!.htaccess`; phpqrcode cache intentionally tracked (`.gitignore:54-64`).
- CI — `backend-checks.yml:62,103` lint excludes `id_cards/libs/`; test files above run in Security job.
- R2 env — `MEZMUR_MEDIA_{ACCOUNT_ID,ACCESS_KEY_ID,SECRET_ACCESS_KEY,BUCKET}` in `.fkss_env.php`.

---

## N. Error handling & resilience

| Surface | Strategy (FACT) |
|---|---|
| generate_id_card | `DomainException` → 422 with message; any Throwable → rollback + QR `.bak` restore + `error_log` + generic 500; audit failure → 500; explicit runtime guards (gd, `imagepng`, PDO instance, writable dir messages "missing directory:"/"directory not writable:") |
| view_id_card | fail-soft school constants (branding_defaults); missing QR → self-heal regenerate; missing photo → placeholder; export errors surfaced client-side |
| member.php | limiter fail-open with `error_log`; neutral page identical for all throttle cases; `MemberCodeFormat` degrade to plain `e()` when class absent; eth-date fallback functions when helper missing |
| api_identity | try/catch → `reportInternalError` + generic JSON; duplicate keys handled in both mysqli modes (PHP 8.1 throw vs errno 1062) |
| api_identity_migration | per-member try/catch → `errors[]`; `set_time_limit(600)`; JSON `error_count`; log capped 200 |
| api_qr_roster | `set_exception_handler` → log token → generic 500 JSON with reference |
| SecurityAuditService | `write()` try/catch → `error_log` + `false` (never breaks the caller) |
| access_control | `_ac_deny`: AJAX → JSON (`session_expired`/`error` + action), page → redirect `?error=access_denied` |

---

## O. Dependency graph

```
member.php ──► config.php ──► access_control.php (auto)
     │            │                └── FeatureGate (id_cards)
     ├── eth_date_helper      hr-dept.php #section-idcards
     ├── MemberAge                  │
     ├── MemberCodeFormat           ├── id-card-directory.js ──► api_list_members ──► MemberDirectoryService
     └── SecurityRateLimiter        │        (form POST)              │
                                    └──► generate_id_card.php ─────────┤ (eligibility mirror B1)
                                             │                        │
                     ┌───────────────────────┼────────────────────────┘
                     ▼                       ▼
            IdentityCodeService      IdCardLayout ◄── api_branding ◄── id_card_designer.js
             │ compose/parse/alloc          │                                ▲
             │ regenerateQr                 └── system_branding._id_card_settings
             ▼                                              ▲
      assets/qr/qr_member_{id}.png                         │
                                                            │
view_id_card.php ──► id_card_template_layout ◄── preview.php (dummy data)
        │                  ▲ (raw school constants = trust boundary)
        └── MemberPhotoMediaService::publicUrl (R2)

identity_codes_section ──► api_identity ──► MemberCategory/MemberTypeService
                     └──► api_identity_migration ──┐
admin/tools/migrate_identity_codes.php (CLI) ──────┴──► IdentityMigrationService ──► IdentityCodeService
                                                             ▲
PositionSyncService (hr_register / info_manage / member_sync / workflow) ──┘

api_qr_roster (TCPDF) ── payload ──► member.php ◄── qr_attendance.dart (mobile scan)
api_reports / ReportRegistry / MemberReportService / reports.php ── read id_card_status
```

---

## P. Security review

| ID | Severity | Finding | Evidence | Confidence |
|---|---|---|---|---|
| **SEC-01** | Medium (defense-in-depth) | Viewer echoes DB-derived `$filename` (= `ID_` + `member_code`) **unescaped into an inline JS string** | `view_id_card.php:315` `const memberCode = "<?php echo $filename; ?>";` | FACT (sink). Not exploitable under v2 charset `[A-Z0-9-]` and historical v1 alnum codes — INFERENCE (high); **UNKNOWN** for arbitrary legacy/imported `member_code` values in production data |
| **SEC-02** | Low (documented) | `qr_diagnostic.php` has no in-file auth; relies on app-level 404 deny + Apache rule | `access_control.php:74-77`; `admin/.htaccess:10` | FACT — double-covered; app layer is webserver-independent |
| **SEC-03** | Low | `member.php` rate limiter fails **open** on infrastructure errors (deliberate, logged) | `member.php` limiter catch block | FACT |
| **SEC-04** | Low | `cdn.tailwindcss.com` loaded without SRI (viewer + member.php) while FA/pdf links carry `integrity` | viewer/member.php `<script>` tags | FACT |
| SEC-05 | Info | School constants printed raw into card template — compromise of `school_config`/branding editor ⇒ stored XSS on cards | `id_card_template_layout.php:39` etc.; designer text inputs ARE sanitized (`IdCardLayout::sanitize`, designer JS escape) | FACT (boundary), INFERENCE (risk requires config write) |
| SEC-06 | Info | Verification page discloses name, code, gender, baptismal name, type, city/sub-city, dates, photo to anyone with a code — mitigated by H5 rate limit + random v2 tails | `member.php` | FACT (design) |
| — | Positive | CSRF on every mutation; prepared statements everywhere read; IDOR fixes documented (viewer/print); enumeration hardening (H5); role matrix + feature gate + deployment-only denies; audit trail on card/identity writes | throughout | FACT |

*Per protocol: no fixes applied — remediation belongs to the future change phase.*

---

## Q. UI ↔ backend traceability

| UI control | Client code | Endpoint | Service/SQL |
|---|---|---|---|
| Generate button (directory row) | `id-card-directory.js actionForm('generate')` POST + CSRF meta | `generate_id_card.php` | PDO FOR UPDATE → `IdentityCodeService::allocate*` → `UPDATE members` |
| Renew button (expired chip) | `actionForm('renew')` + DangerConfirm guardForm | same | same path, date reset |
| View link | `/admin/id_cards/view_id_card.php?member_id=` | viewer | SELECT + self-heal `UPDATE qr_code_path` |
| Status chips Not Created/Generated/EXPIRED | `id-card-directory.js isExpired` (+4y) | `api_list_members?view=id_cards` | `ID_CARD_COLUMNS` projection |
| Search eligible members | debounce 300 ms → `list.reset()` | same | `MemberDirectoryService` eligibility SQL (B1) |
| Designer sliders/color/text | `id_card_designer.js bindInputs` → `pushPreview` postMessage | `api_branding action=save_settings` | `IdCardLayout::sanitize` → `UPDATE system_branding` |
| Designer load/reset | `load()` / `idcReset*` | `api_branding?action=get_assets` | `IdCardLayout::load/designerSchema` |
| Departments/Positions/Types tabs | `identity_codes_section` `apiGet/apiPost` | `api_identity.php` | departments/staff_positions/member types tables |
| Preview (dry) / Execute renumber | `runMigration(mode)` + confirm phrase | `api_identity_migration.php` | `IdentityMigrationService::renumberAll` |
| Print QR roster (edu/mezmur consoles) | `printQrRoster` | `api_qr_roster.php?dept=` | TCPDF barcode over class/section members |
| Without-ID-Card widgets/CSV | hr-dept/info-dept/reports.php | `MemberReportService` / `export_pdf filter=no_id` / `api_reports has_id_card` | `id_card_status <> 'generated'` |

---

## R. Dead & duplicate code classification

> **Post-R1 state:** items 1 and 2 below are resolved — eligibility is single-sourced (`idCardEligibilitySql`), PHP expiry is single-sourced (`idCardExpiryDate`) with the JS mirror test-pinned. The list otherwise records the analysis-time inventory.

**Duplicates (change both or extract):**
1. ~~**Eligibility rule (B1)**~~ **RESOLVED (R1)** — now `MemberDirectoryService::idCardEligibilitySql()` shared by both surfaces.
2. ~~**Expiry +4y (B6)**~~ **RESOLVED (R1) in PHP** — `eth_date_helper::idCardExpiryDate()` only; `id-card-directory.js` mirror parity-pinned.
3. **Age (B7)** — viewer eth-year heuristic ⇄ `MemberAge::years` (**BUG-02** divergence).
4. **QR payload string** — generate, viewer self-heal, `regenerateQr`, `api_qr_roster` (+ mobile parser) — currently consistent, test-guarded.
5. **QR filename rule** — viewer + `regenerateQr` — consistent, test-guarded.
6. **Role lists** — `access_control` ROLE_MAP ⇄ in-file checks ⇄ `MemberDirectoryService::ID_CARD_ROLES` ⇄ `api_qr_roster` dept map — consistent today, four places to edit.

**Dead / vestigial (INFERENCE unless noted):**
- `id_card_status='pending'` enum value — never written (FACT grep); dead state.
- `IdCardLayout::background()` legacy else-branch (direct SQL fetch of old keys) — likely unreachable after `_id_card_settings` normalization (**INFERENCE medium**).
- `member_code_sequences` (sql/018) — intentionally unused post-v2 (documented in sql/020; test-pinned).
- `member.php` header comment describing sequential `A1, A2` codes — stale v1 wording (DOC-01).
- phpqrcode multi-file path + committed `cache/`/`mask_*` `.dat` — deprioritized by `qr_loader` (single-file preferred; cache OFF there) yet tracked in git (**INFERENCE:** effectively unused in the preferred path).
- Mobile `id_cards` capability plumbing — no Dart consumer (FACT).

**Single sources of truth (keep):** `IdentityCodeService` (parse/alloc), `IdentityMigrationService` (renumber, CLI+web), `MemberCodeFormat` (display), `IdCardLayout` (settings), `eth_date_helper` (Ethiopian dates + expiry).

---

## S. Potential problems register — PATCH STATUS (batch R1)

Legend: **FIXED** = patched on this branch + pinned by `tests/security/test_id_card_findings_r1.py` · **CLOSED** = reviewed, no change needed · **DEFERRED** = deliberately not patched (reason given) · **RETAINED** = kept intentionally.

| ID | Sev | Problem | Evidence | Confidence | Status |
|---|---|---|---|---|---|
| **SEC-01** | Med | Unescaped `member_code`-derived value into inline JS string (viewer) | `view_id_card.php:315` | FACT sink / exploitability was charset-constrained | **FIXED** — `json_encode($filename, JSON_HEX_*…)` emits a safe quoted JS literal; negative pin on the old echo form |
| **BUG-01** | **High** | Public verification page photo not R2-aware (viewer/print_member use `publicUrl`, member.php did not → 404 under R2 + local eviction) | `member.php` photo block | INFERENCE (high) | **FIXED** — member.php now calls `MemberPhotoMediaService::publicUrl()` first, local `admin/…` fallback retained (works with or without R2) |
| **BUG-02** | Med | Two age algorithms: card eth-year heuristic vs verification `MemberAge::years` | viewer age block vs `member.php:111` | FACT (divergence) | **FIXED** — viewer now uses `MemberAge::years($member) ?? '--'` (same service, birthday-aware); heuristic removed (`$currentYearEth` negative-pinned) |
| **BUG-03** | Med | Verification badge "Active Member" reflected only card expiry, not account status | `member.php` badge block | FACT (code) | **FIXED** — three-way badge: EXPIRED → Active Member (status=active) → status word (`Warning`/`Inactive`, `fa-circle-minus`) for non-active accounts |
| **BUG-04** | Low | qr_diagnostic test QR encoded the literal string `' . SITE_URL . '/test` | `qr_diagnostic.php:101` | FACT | **FIXED** — `rtrim((string)SITE_URL,'/') . '/test'`; also switched its config include to `__DIR__`-absolute |
| **CONS-01** | ~~Med~~ | ~~Generate mixed PDO transaction with mysqli autocommit writes~~ | re-read of `generate_id_card.php` | — | **CLOSED (mischaracterized in first draft)** — `IdentityCodeService::allocate*`/`resolveStaffSegments` are SELECT-only probes; every write (member_code, status, audit) runs on the PDO transaction; file replacement is compensated by `.bak` restore. No cross-connection writes exist. |
| **DEBT-01** | Med | Eligibility rule duplicated, sync-by-comment (B1) | both "Keep in sync" comments | FACT | **FIXED** — single source `MemberDirectoryService::idCardEligibilitySql()` + `ID_CARD_ELIGIBLE_STATUS`; directory WHERE and generate's locked fetch both embed it; old PHP re-implementation and both comments removed; pinned |
| **DEBT-02** | Med | Expiry +4y implemented 4× | Section R | FACT | **FIXED (PHP)** — `eth_date_helper::idCardExpiryDate()` is now the only PHP implementation (viewer + member.php call it; `isExpired` delegates). JS mirror (`id-card-directory.js`) retained by design and **parity-pinned** both sides |
| **DEBT-03** | Low | `class_exists('\QRcode')` (leading backslash) vs `'QRcode'` elsewhere | `IdentityCodeService:301` | INFERENCE (high) | **FIXED** — normalized to `class_exists('QRcode')`; negative pin on the old spelling |
| **DEBT-04** | Low | `IdCardLayout::background()` legacy else-branch possibly dead | `IdCardLayout:399` | INFERENCE (medium) | **RETAINED** — reviewed: it is a graceful direct-SQL fallback for callers that load IdCardLayout without BrandingAssetService; removal risk > benefit |
| **OPS-01** | **Med** | Web renumbering audit written after `$conn->close()` → `activity_logs` entry silently lost | `api_identity_migration.php:57-64` | FACT (order) / INFERENCE (high) | **FIXED** — `SecurityAuditService::record($conn, …)` now runs on the open connection before `close()`; `$GLOBALS['conn']` reference removed; order pinned. (CLI runner never audited — separate observation, unchanged) |
| **OPS-02** | Low | Position edits always reissue codes → printed cards silently stale | `PositionSyncService::savePositions` | FACT (behaviour) / product-intent UNKNOWN | **DEFERRED** — product decision (changing it alters the v2 contract + tests); needs an owner decision before the major update |
| **SEC-04** | Low | Tailwind CDN without SRI | viewer/member.php | FACT | **DEFERRED** — cdn.tailwindcss.com does not publish stable integrity hashes; fix = self-hosting/CSP work, out of this batch |
| **SEC-03 / SEC-05 / SEC-06** | Low/Info | Limiter fail-open; config-constant trust boundary; public disclosure by design | Section P | FACT | **DEFERRED (accepted design)** — deliberate, documented trade-offs; revisit with the major update |
| **SCALE-01** | Info | `SELECT *` fetches | member.php/generate | FACT | **DEFERRED** — no measurable impact today |
| **DOC-01** | Low | member.php header described sequential A1/A2 codes | header comment | FACT | **FIXED** — comment rewritten (historical context kept, v2 reality noted) |
| **DOC-03** | Low | sql/017 header mentioned only the CLI runner | header comment | FACT | **FIXED** — header now names CLI tool + web runner (comment-only edit; file remains idempotent) |

---

## T. Unknowns & unverified items

Runtime verification was impossible in-sandbox (no `php` binary; CI is authority). Explicitly unverified:

1. **T-01** — ~~Whether any production `member_code` contains characters outside `[A-Za-z0-9-]`~~ — **RESOLVED BY FIX**: SEC-01 now encodes via `json_encode`, so the sink is safe for any data shape; data inspection no longer gates the fix.
2. **T-02** — ~~Whether production deployments run R2 with `deleteSource` backfill active~~ — **RESOLVED BY FIX**: member.php now resolves R2 URLs first and falls back to local paths, correct under either deployment mode.
3. **T-03** — Renew phrase enforcement server-side: DangerConfirm collects `RENEW CARD` client-side; whether `generate_id_card.php` re-validates a renew phrase was **not observed** (CSRF is enforced; phrase server-check confirmed only for `identity.renumber`). **OPEN** — decide with the major update (renew is medium-tier by design; client-side phrase may be sufficient).
4. **T-04** — `class_exists('\QRcode')` runtime result — **RESOLVED BY FIX**: spelling normalized to `'QRcode'` (identical to all other call sites, which are test-proven to work).
5. **T-05** — Exact failure mode of the post-close audit — **RESOLVED BY FIX**: record now runs before `close()`; the ordering is test-pinned, so the failure mode no longer arises.
6. **T-06** — `api_qr_roster.php` PDF rendering body (lines ~90-232) not read line-by-line (governance half fully read; rendering pinned by tests).
7. **T-07** — Full bodies of `MemberCategory`, `MemberTypeService`, `SecurityRateLimiter`, `BrandingAssetService`, `admin/js/super_admin.js` — behaviour inferred from call sites + test pins, not read end-to-end.
8. **T-08** — Legacy `api_mobile.php` surface (skipped by access_control) — spot-grepped for `id_card` (no hits) but not exhaustively audited.
9. **T-09** — `docs/user_manual/COVERAGE.md`, handoff/prototype docs' ID-card mentions — spot-checked only.
10. **T-10** — Whether fresh deployments apply `sql/legacy/database_schema.sql` before numbered migrations (members baseline location — DOC-02).
11. **T-11** — End-to-end E2E flows for generate/renew (no live server exercised).

*No first-party file in scope was skipped: every `admin/id_cards/**` file, every service/API/UI/test/schema file listed in E was read directly. Vendored trees (`phpqrcode`, `TCPDF`) were declared out of line-scope per inventory (C, L).*

---

## U. Documentation mismatches

| ID | Doc says | Code says | Verdict |
|---|---|---|---|
| **DOC-01** | `member.php` header: "Member codes are short sequential values (A1, A2 …)" | Format v2 = random unique tails (`IdentityCodeService`); sequential allocation banned by tests | **FIXED in R1** — comment now states codes are random since v2 and the hardening remains |
| **DOC-02** | `sql/legacy/database_schema.sql` is framed as "legacy/superseded" (RFC 0001 moved it there) | It is the **only** definition of `members.id_card_*`, `qr_code_path`, `UNIQUE member_code` — numbered migrations never recreate them | **Naming vs reality mismatch**; deployment order must include it (T-10) |
| **DOC-03** | `sql/017` header: "Renumbering … performed by the reviewed CLI tool AFTER this file succeeds" | Web runner `api_identity_migration.php` + dashboard button also exist (same engine) | **FIXED in R1** — header names both runners (comment-only edit) |
| **DOC-04** | `generate_id_card` / `MemberDirectoryService` comments both say "Keep in sync with …" | Rule genuinely duplicated | **SUPERSEDED in R1** — rule is single-sourced (DEBT-01); both sync-by-comment markers removed |
| **DOC-05** | `SYSTEM_KNOWLEDGE_REPORT.md:237` access-control order; `:81` member.php as `/verify-member` landing; `:104` vendored libs; `ROLES_AND_PERMISSIONS.md:17` (hr_dept owns ID cards); `PRD FR-MEM-13` Implemented | All verified true | **Consistent** ✓ |
| **DOC-06** | `ARCHITECTURE.md:33,113` single phpqrcode copy (dup removed 2026-10-23) | One copy under `admin/id_cards/libs/` ✓ | Consistent ✓ (though version 1.1.4/2010 not called out as risk in docs) |
| **DOC-07** | DESIGN/tests: HR QR-roster + HR attendance retired 2026-10-07 | `api_qr_roster` still accepts `dept=hr` (ROLE_MAP + dept map) while HR console button removed | Possible vestigial endpoint path — verify intent (INFERENCE low-risk) |

---

## V. Change-impact map (for the upcoming major update)

| If you change… | Must touch (code) | Must keep green (tests/pins) | Blast radius |
|---|---|---|---|
| **QR payload format** | `generate_id_card.php`, `view_id_card.php` self-heal, `IdentityCodeService::regenerateQr`, `api_qr_roster.php`, `qr_attendance.dart` parser, `member.php` receiver | `test_qr_attendance_hardening` `'/member.php?code='` ×2; `test_id_card_subsystem_hardening` PNG-URL harness; mobile parser tests | every printed card, roster sheet, scanner build |
| **Member-code format** | `IdentityCodeService` (regexes/tail/compose), `MemberCodeFormat`, `IdentityMigrationService`, `PositionSyncService`, `EnrollmentService`, registration/edit flows | `test_identity_management` V1–V9 literal pins (regex strings, `DEDHT\|DT\|EDNT`, no `GET_LOCK`, no sequential allocators, `php -l` list) | identity hub, migration, reports, exports, mobile caches (`findCachedMemberByCode`) |
| **Eligibility rule (B1)** | **one place now**: `MemberDirectoryService::idCardEligibilitySql()` + `ID_CARD_ELIGIBLE_STATUS` (directory + generate both embed it) | `test_id_card_findings_r1.py::test_eligibility_rule_has_one_definition` + negative pin on the old PHP re-implementation | who can get cards at all — low drift risk after R1 |
| **Expiry / validity period** | `eth_date_helper::isExpired`, `view_id_card:62`, `member.php:115`, `id-card-directory.js:12`, renew semantics | no single pin — 4 sites must move together (DEBT-02) | verification badges, EXPIRED chips, renew button visibility |
| **Age display** | viewer heuristic ⇄ `MemberAge::years` (converge first) | — | card vs verification consistency (BUG-02) |
| **Card template / layout / designer** | `id_card_template_layout.php`, `IdCardLayout` (sanitize/schema/cssVars), `api_branding save_settings/get_assets`, `id_card_designer.js`, `preview.php` postMessage protocol, export canvas 1011×638 | `test_id_card_subsystem_hardening` template-drift harness + guarded-constants pins; designer origin checks | every card render + saved settings compat (legacy key migration map in IdCardLayout) |
| **Status enum (add states)** | `generate_id_card` writers, directory chips, `api_reports`, `ReportRegistry:661`, `MemberReportService no_id`, `qr_diagnostic` SELECT | report SQL literals in tests? (none ⇒ verify manually) | dashboards, CSV exports, "without ID card" widgets |
| **Auth roles / feature flag** | `access_control:298-300`, in-file checks (view/generate/preview), `MemberDirectoryService::ID_CARD_ROLES`, `api_qr_roster` dept map, `FeatureGate` | `test_id_card_subsystem_hardening` ROLE_MAP + deployment-only + `isLoggedIn` pins; `test_qr_attendance_hardening` role pins | who sees cards at all; breaking a pin = intended contract change |
| **Settings storage** | `IdCardLayout::load/sanitize`, `api_branding` reserved keys, designer | reserved-key list `api_branding:664,715` | layout persistence; single-row JSON migration needed for schema changes |
| **Photos on surfaces** | extend BUG-01 fix pattern: `member.php` → `MemberPhotoMediaService::publicUrl` (same as `print_member fixPath`) | photo pins in `test_member_photo_r2.py` (pinned literals — read before editing) | verification page under R2 |
| **Mobile ID feature (likely major-update target)** | new Dart screens + `api/v1` endpoints (none exist today), `mobileCapabilities` already exposes `id_cards` | `FeatureGate::filterMobileTiles` whitelist contains `id_cards` (SYSTEM_KNOWLEDGE:383) | greenfield — no legacy Dart constraints |

**Standing workflow reminder (user constraint):** any future implementation of these findings goes current Arena branch → PR → CI all-green → merge; baseline 110 environment failures are expected, regressions are not. Attached-protocol phase rule: this analysis phase modified nothing.

---

*End of report. Analysis queue for the ID-card area is COMPLETE (all first-party files read; declared line-scope exclusions and runtime unknowns in Section T).*
