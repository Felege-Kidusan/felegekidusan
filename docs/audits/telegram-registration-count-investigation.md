# Telegram Registration Bot — Count vs List Deep Investigation

**Date:** 2026-12-15 · **Branch:** `arena/ef7c7ff9-fkss-sunday-school-platform` (from main `da0e18d1`)
**Protocol:** `Master_Codebase_Understanding_ _System_Archaeology_Prompt.pdf` + `UNIVERSAL AI SOFTWARE CHANGE, PATCH UPDATE PROTOCOL.md`
**Trigger (user report):** *"I rejected a registration and it counts it, but the member is not on the list."*
**Owner testimony (2026-12-15, verbatim):** *"There is no a clear reject option — it's very confusing; it needs a clear reject option as a button. And last time I was wrong — I accidentally approved the registration, that's why the number goes up."*
**Mode:** audit → owner approved **Fix Option B + Fix Option D** (2026-12-15, custom answer:
*"approved"*) — both implemented on this branch together with this report. Option A and Option C
were **not** approved; undo-approval remains a separate project.

---

## A. Executive summary

The reported symptom is real and reproducible from source. **A rejection changes a row the counts never read and a column the list filters never filter on.**

Root cause in one sentence: **the HR verdict lives only in `telegram_registration_reviews`, while every count and every list filter reads only `telegram_registration_sessions.status` — and the status ENUM has no state for a rejection** (the code says so itself: *"no status exists for it"*, `TelegramApprovalReadinessService.php:100`).

**Co-root cause confirmed by owner testimony — the review dialog's action layout (TG-UI-01/02):** Reject is not a button at all — it is the second option inside a `Choose…` dropdown, while **"Approve and create record" is the primary-styled button in the same action row** as the decision form's plain "Record decision" submit. The owner accidentally approved a registration this way (member created → "the number goes up"), and reports there is *"no clear reject option"*. Both reported incidents — the stale count and the accidental approval — trace back to this dialog.

Consequences (all FACT unless marked):

1. **Counts keep counting rejected drafts as pending — forever.** Overview *"Submitted drafts"* and Analytics *"Pending approval"* are both `SUM(status='submitted')`; `review_decide('rejected'|'duplicate')` never changes `status`, and retention never expires `submitted` (`TelegramRetentionService.php:16-19`).
2. **No list can show "rejected" as a category.** The sessions API filters only `status / profile / duplicate / q / sort` — there is no decision filter, and the status dropdown mirrors the ENUM, which has no `rejected` value. A rejected draft is only findable by visually scanning the *Review* column, 25 rows per page, newest-first.
3. **If "Reject" meant *Request changes*** (status → `collecting`), the draft simultaneously **leaves the HR-queue list** (`status IN ('submitted','approved')`) **and stays counted** in Overview *"Open sessions"* — a literal "counts it, but not on the list" pairing.
4. Secondary: rejected rows **stay selectable** in the list (checkbox keys off `status==='submitted'`), so batch approve offers them, then refuses them every time (Finding F1, E2E-pinned).

The repo already solves this exact problem elsewhere — applications (`sql/013`) and ACM tickets (`sql/079`) both model `rejected`/`changes_requested` **as statuses**. The Telegram subsystem is the outlier.

---

## B. Method & confidence legend

- **FACT** — verified directly in this checkout with `file:line` evidence.
- **INFERENCE** — strongly supported by code structure; runtime not executed (no live DB in sandbox; static test suites + CI are the verification authority).
- **UNKNOWN** — cannot be settled from the repository alone (listed in Section I).

Method: full inventory of every COUNT query and every LIST surface reachable from "Telegram registration" (`admin/api_telegram_registration.php`, `admin/telegram_registration.php`, `Telegram*Service.php`, `api/telegram-webhook.php`, `sql/080–094`), line-by-line trace of the `review_decide` path, and cross-checks against the E2E walkthrough and foundation security tests.

---

## C. The data model (relevant part)

| Table | Role | Verdict-relevant columns |
|---|---|---|
| `telegram_registration_sessions` | the draft; **drives ALL counts and ALL list filters** | `status` ENUM (see below), `revision_number`, `duplicate_state`, `created_member_id` |
| `telegram_registration_reviews` | append-only HR verdicts (history) | `decision ENUM('approved','rejected','changes_requested','duplicate')` (`sql/080:116`), `session_revision` |
| `telegram_candidate_decisions` | bot-side duplicate verdicts (same/different/uncertain/viewed) | unrelated to HR reject |

**Current `sessions.status` ENUM** (`sql/091:48-52`, extended over `sql/083:12`):
`choosing, collecting, review, submitted, approved, cancelled, expired, failed, duplicate_search, duplicate_review, identity_verification, final_validation, completed, escalated`
→ **no `rejected`, no `duplicate`, no `changes_requested`.** (FACT)

The design gap is acknowledged in code:
> *"A current-revision rejected/duplicate HR verdict is terminal: approval must refuse even though the row stays `status='submitted'` (**no status exists for it**)."*
> — `TelegramApprovalReadinessService.php:99-101` (FACT)

---

## D. Trace — what "Reject" actually does

Entry: `admin/api_telegram_registration.php` `case 'review_decide'` (line 114-115). UI: review dialog, options `Request changes / Reject / Mark duplicate` (`telegram_registration.php`, review form).

```
HR clicks "Record decision" (decision='rejected' | 'duplicate' | 'changes_requested')
  → POST review_decide (CSRF ✓, role = hr_dept only ✓)
  → SELECT ... WHERE id=? AND status='submitted' FOR UPDATE   (must be submitted)
  → idempotency check: prior review at THIS revision?
  → INSERT telegram_revision_reviews(session_id, session_revision, decision, note)   ← verdict written HERE only
  → IF decision='changes_requested':
        UPDATE sessions SET status='collecting', revision_number+1, submitted_at=NULL, expires_at=+24h
    IF decision='rejected' | 'duplicate':
        *** NO UPDATE TO sessions AT ALL ***                  ← the defect
  → commit → audit row → Telegram message to the operator
```

What is **never** touched on reject: `sessions.status`, `duplicate_state`, any counter, any list index. (FACT — `api_telegram_registration.php:115` contains exactly one `UPDATE`, inside the `changes_requested` branch.)

What the verdict DOES feed (so the system half-works):

| Consumer | How it sees the verdict | Evidence |
|---|---|---|
| Approval preflight | reads latest review **at current revision** → blocks approve (Finding F1 closed) | `TelegramApprovalReadinessService.php:96-103` |
| Session **detail** dialog | shows "Decision: rejected — note" + history table | `telegram_registration.php:35` |
| Sessions list **Review column** | shows `review_decision` only when `review_revision == revision_number` | `telegram_registration.php:33` |
| Bot "my registrations" | special-case: status submitted + current-revision verdict → `❌ ውድቅ ተደርጓል` | `TelegramRegistrationService.php:892-898` |
| **Every COUNT** | **nothing — status only** | Section E |
| **Every LIST FILTER** | **nothing — status/profile/duplicate only** | Section F |

---

## E. Count inventory (all verdict-blind)

| # | Surface | Exact predicate | After `Reject` | Evidence |
|---|---|---|---|---|
| C1 | Overview metric **"Submitted drafts"** | `SUM(status='submitted')` | **still counts it** | `api:65` |
| C2 | Overview metric **"Open sessions"** | `SUM(status IN ('choosing','collecting','review','duplicate_search','duplicate_review','identity_verification','final_validation'))` | not counted (reject); **counts it if "Request changes" was used** (→`collecting`) | `api:65` |
| C3 | Analytics **"Pending approval"** | `SUM(status='submitted')` over window | **still counts it** | `api:103` |
| C4 | Analytics **"Registrations"** total | `COUNT(*)` over window | counts it (correct — it exists) | `api:103` |
| C5 | Analytics **"Approved"** | `SUM(status='approved')` | not counted | `api:103` |
| C6 | Analytics **"Duplicate attention"** | `SUM(duplicate_state IN ('possible','likely'))` | **may NOT count a draft HR marked `duplicate`** — `review_decide` never sets `duplicate_state` (finding TG-COUNT-05) | `api:115` |
| C7 | Bot daily-limit counter | `COUNT(*) WHERE bot_user_id=? AND created_at>=CURRENT_DATE AND status<>'failed'` | rejected drafts consume the operator's daily quota until midnight (minor, self-resetting) | `TelegramRegistrationService.php:739` |

**Why the stale count never self-heals:** retention only expires in-flight states; `submitted` is explicitly terminal (`TelegramRetentionService.php:16-19`: *"Terminal states (submitted/approved/completed/escalated/cancelled/failed) are never auto-expired"*), and cleanup deletes only `cancelled/expired/failed`. A rejected draft therefore sits in `submitted` **indefinitely** (FACT).

---

## F. List inventory (no rejected view exists)

| # | List | Filter capability | Sees the rejected draft? |
|---|---|---|---|
| L1 | Sessions table, default dropdown = **"All statuses"** (first `<option>`) | `status` (ENUM mirror — **no rejected value**), `profile`, `duplicate_state`, `q` (name/baptismal/public_id only), `sort` | row present (status still `submitted`), Review column shows `rejected` — but **cannot be filtered/isolated** |
| L2 | Sessions table, **"HR queue (submitted + approved)"** (`status=''` → `IN ('submitted','approved')`) | same | row present (status unchanged) |
| L3 | Status dropdown (`telegram_registration.php:21`) | mirrors ENUM | **no "rejected" option exists** |
| L4 | Search box | `full_name_am` / `baptismal_name` / `public_id` LIKE | finds it only if you already know the name/public id |
| L5 | **Members directory** | `members` table | **never** — rejection creates no member (correct by design) |
| L6 | Session detail dialog | n/a | ✓ shows decision notice + full review history |
| L7 | Audit tab | event log | ✓ `review_decided` rows |
| L8 | Bot `/my` registrations | status + verdict special-case | ✓ `❌ ውድቅ ተደርጓል` |

Pagination: 25 rows/page, default sort **newest first** (`api:104-107`) — an older rejected draft is on page ≥2 with no way to jump to it except search-by-name (FACT). The row renderer and empty-state are `telegram_registration.php:33` + `rows()` helper line 28.

---

## G. Root cause & the two readings of the report

### Root cause (single statement — FACT)

> **Two sources of truth.** The verdict is stored in `telegram_registration_reviews`; every count and every list filter reads only `telegram_registration_sessions.status`; and the status ENUM has no rejected/duplicate state (`sql/091:48-52`; acknowledged at `TelegramApprovalReadinessService.php:100`). A rejection therefore changes nothing any count or list can see: pending counts keep counting the decided draft forever, and no list can present it as decided.

### Reading A — the option was literally **"Reject"**

- **"It counts it"** → C1 + C3 still count the draft as pending/submitted — FOREVER (verified above).
- **"The member is not on the list"** → the draft has **no list identity as a rejected item**: no decision filter (F1), no rejected status option (L3), Review column is the only signal across 25-row newest-first pages (L1/L4). It is also absent from every list a user would *expect* a finished decision to appear in (no "Rejected" view anywhere; the members list is empty because no member is created — correct). (FACT that no filter exists; INFERENCE high that this is what "not on the list" refers to.)

### Reading T — the owner's testimony (settles intent, adds incident 2)

The owner later clarified (verbatim in the header): the reject option is not clear, and **last time they accidentally APPROVED a registration — "that's why the number goes up"**. Two incidents are now on record:

- **Incident 1 (original report):** a rejection whose count/list pairing looked wrong — mechanics covered by Readings A/B above (both remain valid code-level analyses of what each decision does to each surface).
- **Incident 2 (testimony):** **accidental approval.** The approve button is the only `btn primary` in the dialog's action row (`telegram_registration.php`, review form actions: `Close | Approve and create record | Record decision`), the reject path is `dropdown + required note + plain button`, and **approve shares the very same note field** — a user composing their rejection note has the hero approve button one click away. The high-tier DangerConfirm fires, but the owner reports confirming through it. Effects (FACT): session → `status='approved'`, a real member row is created (`TelegramMemberApprovalService::approve`), Overview "Submitted" decrements, Analytics "Approved" and the **members count go up**, audit records `review_approved`. **There is no undo in this UI** — reversal requires deleting the created member through the guarded member-deletion flows.

### Reading B — the option was **"Request changes"** (users call any negative verdict "reject")

- `status` → `collecting` (`api:115`).
- **"It counts it"** → Overview **"Open sessions"** includes `collecting` (C2) — the draft still shows up in a count.
- **"The member is not on the list"** → the draft **left the HR queue** (`L2`, `status IN ('submitted','approved')`) — literally absent from the queue the user just used.
- Mechanics fully verified; whether the user clicked *Reject* or *Request changes* is the one open question (Section I).

Both readings are the same defect seen from different angles: **counts and lists do not share a notion of "decided".**

---

## H. Findings register

| ID | Severity | Finding | Evidence |
|---|---|---|---|
| **TG-COUNT-01** | **Root** | `review_decide('rejected'\|'duplicate')` writes only the review row; `sessions.status` never transitions; ENUM has no value for it | `api:115` (single UPDATE is changes-only); `sql/091:48-52`; readiness comment `:100` |
| **TG-COUNT-02** | High | "Submitted drafts" / "Pending approval" count decided drafts indefinitely (submitted is retention-terminal) | `api:65`, `api:103`; `TelegramRetentionService.php:16-19` |
| **TG-COUNT-03** | High | No decision filter on any list; no rejected status option; decided drafts unfindable as a category | `api:104-107` (params: status/profile/duplicate/q/sort only); `telegram_registration.php:21` |
| **TG-COUNT-04** | Medium | Rejected rows stay **selectable** (checkbox keys off `status==='submitted'`); batch approve offers them, then skips them every time (F1) | `telegram_registration.php:33`; `TelegramApprovalReadinessService.php:96-103`; E2E `telegram_bot_walkthrough.php:450-455` |
| **TG-COUNT-05** | Medium | `decision='duplicate'` does not set `duplicate_state` → Analytics "Duplicate attention" can miss HR-marked duplicates | `api:115` (no such UPDATE); `api:103` |
| **TG-COUNT-06** | Medium | `changes_requested` creates a count/list pairing gap: counted in "Open sessions", absent from the HR queue | `api:65` vs `api:106` |
| **TG-COUNT-07** | Low | Three surfaces disagree after one rejection: admin counts say *pending*, admin list says *submitted + Review=rejected*, bot says *❌ rejected* | `api:65` / `telegram_registration.php:33` / `TelegramRegistrationService.php:892-898` |
| **TG-COUNT-08** | Info | Super Admin's Overview shows "Submitted drafts" but the role has no Sessions tab at all — by design (and `review_decide` is HR-only), not this bug | `api:50` (hrActions), `telegram_registration.php:13` |
| **TG-COUNT-09** | Low | Bot daily-limit counter includes rejected drafts for the rest of the creation day | `TelegramRegistrationService.php:739` |
| **TG-UI-01** | **High** | **Accidental-approval hazard:** in the review dialog the action row is `Close · [Approve and create record] (primary) · Record decision (plain)`; approve is the visually dominant button, sits inside the same form as the reject flow, requires only the shared note field (not the Decision selection), and creates a permanent member behind one confirm dialog | `telegram_registration.php` review form (`#approveReview` `class="btn primary"`, `#saveReview` `class="btn"`); `approveReview` handler reads only `note`; E2E/owner testimony |
| **TG-UI-02** | **High** | **No clear Reject button:** Reject/Request changes/Mark duplicate live inside a `<select>` starting at `Choose…` — a 3-step path (open dropdown → pick → type note → click plain submit) vs approve's 1 click. Owner: *"there is no a clear reject option… it needs a clear reject option as a button"* | `telegram_registration.php` `<select name="decision"><option value="">Choose…</option>…` |
| **TG-UI-03** | Medium | No undo/guardrail after an accidental approval in this console: the created member must be removed via the separate member-deletion flow; the session is locked `approved` (idempotent re-approve returns the same member) | `TelegramMemberApprovalService.php:27-29` (`already_approved` short-circuit); no un-approve action in `api:110-113` |

Precedent (shows the in-repo idiom for the missing state): applications `sql/013:254` and ACM `sql/079:67` both carry `rejected`/`changes_requested` **in the status ENUM**.

**Status after approval (2026-12-15):** fixed by Option B — TG-COUNT-02, TG-COUNT-03,
TG-COUNT-04, TG-COUNT-06 (filterable); fixed by Option D — TG-UI-01, TG-UI-02. Remaining open:
TG-COUNT-05, TG-COUNT-07, TG-COUNT-09, TG-UI-03 (Option C / Option A / undo — not approved);
TG-COUNT-01 is the underlying model gap (Option A not approved); TG-COUNT-08 is by design.

---

## H2. Fix options — B + D APPROVED AND IMPLEMENTED (2026-12-15)

### Option B — APPROVED & IMPLEMENTED — decision-aware counts + decision filter (minimum change)

No schema change; bot state machine, retention, and readiness untouched.

1. **Counts** (`api:65` C1, `api:103` C3): exclude drafts whose *current-revision* latest review is `rejected`/`duplicate` — e.g. `status='submitted' AND NOT EXISTS (SELECT 1 FROM telegram_registration_reviews r WHERE r.session_id=s.id AND r.session_revision=s.revision_number AND r.decision IN ('rejected','duplicate'))`. *(Optionally add a "Rejected" KPI so decided drafts stay visible somewhere.)*
2. **Sessions list** (`api:104-107`): new `decision` filter param — values `awaiting | rejected | duplicate | changes_requested | approved` — resolved against the latest review (current revision for terminal verdicts; latest row overall for `changes_requested`, which bumps the revision).
3. **UI** (`telegram_registration.php`): a *Decision* dropdown (All / Awaiting decision / Rejected / Changes requested / Duplicate / Approved) beside the existing filters; **checkbox disabled** when the current-revision verdict is `rejected`/`duplicate` (fixes TG-COUNT-04).
4. **Tests:** extend `tests/security/test_telegram_registration_foundation.py` with pins for the new filter, count predicates, and checkbox rule; run full suite for env-baseline parity.

 Blast radius: 1 API file + 1 page file + 1 test file. Zero migration. E2E untouched (it exercises approve/refusal via the review table, which does not change).

### Option A — NOT APPROVED — model the verdict as a status (schema change; "correct model", larger blast radius)

New migration (next free number — must respect `scripts/check_migration_numbering.py`; `110` is historically taken by the rolled-back designs migration, so **112**): extend the ENUM with `rejected`,`duplicate` (mirroring `sql/013`/`sql/079`); `review_decide` sets the status; then update **all** of: status dropdown + `$allowed` list, five bot terminal-status queries (`TelegramRegistrationService.php:1627,1839,1841,1849,1851`), bot `/my` display (`:890-898`) and `renderSession` (`:932`), retention terminal lists (never-expire + must NOT join the delete list), readiness status-check ordering (or E2E A7's pinned message `marked "rejected"` breaks), UI gates (`openReview`, checkbox), plus foundation/E2E test updates. Counts then correct themselves for free.

### Option C — NOT APPROVED (deferred) — B + consistency extras

B plus: set `duplicate_state='likely'` (or a dedicated value) when `decision='duplicate'` (fixes TG-COUNT-05), and a "Rejected" KPI tile.

### Option D — APPROVED & IMPLEMENTED — review-dialog UX rebuild (addresses the owner's actual ask; pairs with B)

Owner requirement: *"a clear reject option as a button."* Minimal redesign of the review dialog only (`telegram_registration.php` markup + handlers; API unchanged):

1. **Three distinct decision buttons** — `Reject` / `Request changes` / `Mark duplicate` — each a real `<button>` that pre-selects its decision, with the note field directly above them (note already required). No dropdown.
2. **Demote approve out of the action row:** move `Approve and create record` to its own visually separated zone (top of dialog or warning-styled, e.g. amber/red-outline), or require it to stay disabled until the Decision select is explicitly left on "Approve" — the goal is that a user composing a rejection cannot land on it.
3. Keep the existing high-tier DangerConfirm (never weaken it); optionally add the member name to the confirm title so misclicks are self-checking.
4. Optional hardening (TG-UI-03): a guarded "undo accidental approval" is a larger, separate project — not part of this fix.

**Resolution:** **Option B + Option D approved by the owner and implemented in this branch.**
- B: overview + analytics counts exclude current-revision `rejected`/`duplicate` verdicts; `sessions`
  gained the allowlisted `decision` filter (`awaiting|rejected|duplicate|changes_requested|approved`);
  the queue gained a *Decision* dropdown; checkboxes are disabled on rows whose current-revision
  verdict is `rejected`/`duplicate`.
- D: the review dialog's `<select>` is gone — **Reject / Request changes / Mark duplicate are real
  buttons**; *Record decision* is the primary full-width action; *Approve and create record* moved
  into its own separated warning zone (amber outline + "cannot be undone from this screen" hint);
  approve confirm titles include the member's Amharic name; the high-tier DangerConfirm is kept.
- Tests: foundation suite extended with two new pin tests (48 passed); full suite matches the
  environment baseline exactly (32 `FAILED` + 36 `SUBFAILED` in two consecutive runs).
- Not approved: Option A, Option C; undo-approval out of scope.

---

## I. Open questions / UNKNOWN

1. ~~Which pairing did the user see?~~ **Resolved by testimony (2026-12-15):** the confusing UI is the confirmed complaint, and incident 2 was an **accidental approval** ("the number goes up"). Incident 1's exact on-screen metric remains unconfirmed but is covered by the Option B fix either way. (Was UNKNOWN, now HIGH-CONFIDENCE.)
2. Live-DB confirmation of the exact numbers the user saw (no database in the sandbox) — code predicates are unambiguous (FACT), the specific on-screen values are not observable here (UNKNOWN).
3. Whether the owner wants rejected drafts retained forever (current behavior, audit-friendly) or eventually pruned — affects any Option A design.

## J. Verification performed

- Full read of `review_decide`, `overview`, `analytics`, `sessions` (`admin/api_telegram_registration.php:61-115`).
- Full read of the sessions UI (`admin/telegram_registration.php` rows/dialog/filters), readiness service, retention service, approval service, bot `/my` + terminal-status queries.
- Schema trace: `sql/080/081/082/083/091/094` + preflight.
- Test cross-check: `tests/security/test_telegram_registration_foundation.py` (pins at :365-373, :462-471), `tests/e2e/telegram_bot_walkthrough.php` (F1 :450-455).
- Repo-wide sweep for other count/list surfaces (dashboards, NotificationCenter, failure alerts — none count telegram registrations).

**Implementation verification (2026-12-15, same branch):** `php -l` clean on both edited files;
inline JS block parses (`node --check` with PHP templating neutralized);
`tests/security/test_telegram_registration_foundation.py` → **48 passed** (2 new pin tests added,
existing pins preserved/scoped); full suite ×2 → **32 `FAILED` + 36 `SUBFAILED`** both runs —
exact environment-baseline parity, 3657 passed (+2 from the new tests).
