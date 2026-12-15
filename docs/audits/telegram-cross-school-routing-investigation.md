# Cross-School Telegram Routing Investigation — "registrations on one school, messages from the other"

**Date:** 2026-12-15 · **Branch:** `arena/92051e9f-fkss-sunday-school-platform` (from main `1927c86`)
**Protocol:** `Master_Codebase_Understanding_ _System_Archaeology_Prompt.pdf` + `UNIVERSAL AI SOFTWARE CHANGE, PATCH UPDATE PROTOCOL.md`
**Trigger (user report, verbatim):** *"we have another major problem — also i use this system for different schools and i register a member using the bot on one school but after that the approval and other messages are going to another school. that needs a big attention. it's confusing — 2 different schools and their telegram bots. how does this happen? this needs a deep investigation"*
**Mode:** Analysis — code-level audit, no database or server access in this sandbox. Facts are labeled **(FACT — file:line)**; topology-dependent conclusions are labeled **(INFERENCE)**; runtime state is **(UNKNOWN)** pending owner answers (Section I).

---

## A. Executive summary

The system is **strictly single-tenant by design**: one checkout = one school (`school_config.php`), one database (secrets env file), **one Telegram bot token** (`.telegram_env.php`), one webhook endpoint, and every outbound message — bot replies, approval ✅, review decisions ❌/🔁 — is sent through that single token.

The reported symptom (registration made through school A's bot, subsequent messages arriving from school B's bot) **cannot happen in a correctly separated two-deployment topology** — it requires the two schools' deployments to share something the code assumes is private. Three code-level defects make that sharing silent and self-perpetuating:

1. **The bot credential file has ONE fixed path shared by any sibling checkouts** (`config.php:62`, `TelegramBotConfigService.php:45`): `dirname(checkout)/.telegram_env.php`. Two schools installed side by side under one hosting parent load the **same file** — the last school's `bot_config_save` overwrites the token for **both** sites. **(FACT)**
2. **Replacing a bot never revokes the previous bot's webhook, and reuses the webhook secret** (`TelegramBotConfigService.php:25`; `deleteWebhook` appears **nowhere** in the repository). The old bot keeps feeding the same endpoint with the same secret forever, while all outbound goes through the new token. **(FACT)**
3. **Nothing in the schema or the send path knows which school/bot a session came from** (`sql/080`: `telegram_bot_users` unique on `telegram_user_id` only; sessions have no bot column; `telegram_processed_updates` keyed by `update_id`, which is per-bot). Outbound sends blindly use whatever token is loaded. **(FACT)**

A fourth defect can silently merge the **databases**: the secrets loader tries `.fkss_env.php` **before** `.wbws_env.php` in the same directory (`config.php:40-50`) — two schools under one parent share whichever exists (the docs themselves warn: *"Ensure no higher-priority configuration points at a real school database"*, `docs/DEVELOPMENT_AND_TESTING.md:23`). **(FACT)**

Which of these is actually firing on the owner's server depends on the hosting topology — questions in Section I.

---

## B. How a school and its bot are bound (architecture)

| Concern | Where it lives | Scope | Evidence |
|---|---|---|---|
| School identity/branding | `school_config.php` **in the checkout** ("TO DEPLOY FOR A NEW SCHOOL: copy this file") | per checkout | `school_config.php:8` |
| Database | `.fkss_env.php` (legacy `.wbws_env.php`) searched at `dirname(__DIR__)`, `dirname(__DIR__,2)`, `__DIR__` — **first match wins, `.fkss_env.php` first** | per parent directory, priority-ordered | `config.php:40-58`; `docs/SECURITY.md:18` |
| Bot token + username + webhook secret + feature flag | `.telegram_env.php` at **`dirname(checkout)`** — single fixed filename | per parent directory (**shared by sibling checkouts**) | `config.php:62-65`; `TelegramBotConfigService.php:45` |
| Inbound | one endpoint `api/telegram-webhook.php`, authenticated by `TELEGRAM_WEBHOOK_SECRET` (`hash_equals`) | per checkout, **secret may be shared** | `api/telegram-webhook.php:31-36` |
| Outbound | every send via `TelegramBotApiService` → `TELEGRAM_BOT_TOKEN` (one constant) | per load of the config file | `TelegramBotApiService.php:12-14` |
| Webhook activation | `webhook_set` builds the URL from **this** site's `SITE_URL` and registers it on the **currently loaded** token's bot | per activation | `api_telegram_registration.php:79-80` |

Design intent is stated twice and both statements are violated by defects D1/D2 below:
- *"each deployment has its own bot token, webhook secret, allowlist, and sql/080 migration"* — `school_config.php` (Section 10 comment).
- Setup confirmation promises **`keeps: ['No token is stored in the database.', 'Other school deployments are unchanged.']`** — `admin/telegram_registration.php:52`.

---

## C. Outbound message inventory (what can come from the wrong bot)

All of these use the **single loaded `TELEGRAM_BOT_TOKEN`** and none checks which bot ingested the session:

| # | Message | Sent to | Evidence |
|---|---|---|---|
| 1 | Bot conversation replies (home menu, questions, /my, /resume) | the session's chat | `TelegramRegistrationService.php:141-142, 566-574, 631, 675` |
| 2 | **"✅ HR approved the registration…"** (single) | `sessions.telegram_chat_id` | `api_telegram_registration.php:113` |
| 3 | **"✅ HR approved…"** (batch) | same | `api_telegram_registration.php:111` |
| 4 | **"HR review: Rejected / Changes requested / Marked as duplicate…"** | same | `api_telegram_registration.php:115` |
| 5 | Failure alerts (`FailureAlertService`) | `MONITOR_TELEGRAM_CHAT_ID` via `MONITOR_TELEGRAM_BOT_TOKEN` — **also from the shared env file** | `FailureAlertService.php:400-405` |
| 6 | Error-monitor alerts | same monitor constants | `monitor/error_monitor.php:446-484` |

`NotificationCenterService` is **in-app only** (no Telegram) — not a cross-school channel. **(FACT)**

The bot texts do not embed the school name (no `SCHOOL_NAME`/`SITE_NAME` references in `TelegramBotMessages`/`TelegramMessageService`/`TelegramRegistrationService`) — so "wrong school" in the user's report means **the wrong bot account / wrong school's people**, not wrong branding text. **(FACT)**

---

## D. Inbound binding

- Webhook auth = shared-secret comparison only (`api/telegram-webhook.php:33-36`). The endpoint does not — and cannot — know **which bot** posted an update; the secret is the only binding. A secret reused across schools (D1/D2) accepts updates from **both** bots. **(FACT)**
- Users are keyed globally: `telegram_bot_users` lookup/insert by `telegram_user_id` alone (`TelegramRegistrationService.php:1594-1602`; `sql/080:26` UNIQUE `uniq_tg_user_id`). **Telegram user IDs are the same across bots** — in any shared-database topology, one person is one row for both schools, and their sessions intermix. **(FACT + platform fact)**
- `telegram_processed_updates` PRIMARY KEY `update_id` (`sql/080:109`) — `update_id` is unique **per bot**, not globally: two bots feeding one endpoint can collide, and `INSERT IGNORE` then **silently drops** the second update (`api/telegram-webhook.php:66-73`, `$owned=false` → 200/ignored). **(FACT)**

---

## E. Findings register

| ID | Severity | Finding | Evidence |
|---|---|---|---|
| **TG-SCHOOL-01** | **Root** | **One fixed bot-config path for every sibling checkout.** `.telegram_env.php` lives at `dirname(checkout)` with a single filename — two schools under one hosting parent read/write the SAME token, username, secret, and feature flag. The second school's `bot_config_save` silently re-points **both** sites' outbound messages at the second school's bot, while the first bot's webhook (still registered, secret still matches) keeps ingesting registrations. This alone reproduces the reported symptom exactly. | `config.php:62-65`; `TelegramBotConfigService.php:41,45`; `api_telegram_registration.php:72` |
| **TG-SCHOOL-02** | **High** | **Token replacement never revokes the old bot's webhook, and the webhook secret is reused.** `save()` keeps the existing secret when valid; `deleteWebhook` is absent from the entire repository. After a re-setup: old bot → same URL + same secret → accepted; outbound → new token only. Two bots, one deployment, one-way cross-routing. The setup dialog even claims *"The webhook must use the matching generated secret"* — the code reuses the old one instead. | `TelegramBotConfigService.php:25`; repo-wide `deleteWebhook` grep = 0 hits; `admin/telegram_registration.php:52` |
| **TG-SCHOOL-03** | **High** | **No school/bot identity anywhere in the Telegram data model.** Sessions store `bot_user_id`/`telegram_chat_id` only; bot users unique by `telegram_user_id` (global across bots); processed updates keyed by per-bot `update_id` (cross-bot collisions drop updates). No column records which bot/school created a session, and no send-time guard binds the outbound token to the originating bot. | `sql/080:26,66-67,109`; `api_telegram_registration.php:111,113,115` |
| **TG-SCHOOL-04** | **High (topology-triggered)** | **Secrets-loader priority can silently share one DATABASE across two schools.** `.fkss_env.php` beats `.wbws_env.php` in the same directory; both are searched in the shared parent first. Two sibling checkouts load the same first match → school B may be running on school A's DB. The repo docs already warn about exactly this. Shared DB → both consoles see all sessions → approval in either console notifies through that console's token → cross-school messages. | `config.php:40-50`; `docs/DEVELOPMENT_AND_TESTING.md:23`; `docs/SECURITY.md:18` |
| **TG-SCHOOL-05** | Medium | **Outbound sends have no identity guard.** All approval/decision/batch/bot-reply sends use whatever token is loaded; a mismatch is only observable as a Telegram 403 (recipient never started that bot) which is swallowed into `notified=false` / a soft warning. When the recipient *has* started both bots (the owner runs both schools), the wrong-school message is delivered without any error. | `api_telegram_registration.php:111-115`; `TelegramBotApiService.php:71-77` |
| **TG-SCHOOL-06** | Medium | **Monitor/failure alerts share the same env chain.** `MONITOR_TELEGRAM_BOT_TOKEN/CHAT_ID` come from the secrets env file — shared env (D4) sends school A's error alerts into school B's chat. | `FailureAlertService.php:402-403`; `monitor/error_monitor.php:35-36` |
| **TG-SCHOOL-07** | Low | **The setup UI asserts isolation it doesn't have.** *"Other school deployments are unchanged"* is only true when checkouts do not share a parent directory; no warning is shown when a token change affects a shared file, and the audit always logs `token_changed=true` without a diff. | `admin/telegram_registration.php:52`; `api_telegram_registration.php:72` |
| **TG-SCHOOL-08** | Info | **No detection surface.** `webhook_status` shows the current bot's URL/pending count but cannot reveal that *another* bot still points at this endpoint (per-bot API, old token already gone from the file). | `api_telegram_registration.php:78-80`; `TelegramBotApiService.php:96-101` |

---

## F. How this happens — ranked hypotheses

Each hypothesis is sufficient on its own to produce the reported symptom.

### H1 — Sibling deployments under one hosting account (most likely) **(INFERENCE)**
Both schools live as folders/subdomains under ONE account (e.g. `/home/…/fkss` and `/home/…/wbss`, or `public_html/fkss` + `public_html/wbss`). Both load the **same** `.telegram_env.php` (TG-SCHOOL-01) and possibly the same `.fkss_env.php` DB (TG-SCHOOL-04).
*Sequence:* school A set up first (bot A, webhook A → site A). School B configured later from site B → shared file now holds **bot B** (secret unchanged, TG-SCHOOL-02). Bot A's webhook still posts to site A with the matching secret → school A registrations still arrive; **every** reply/approval from **either** site now goes out via **bot B**. Owner (who has started both bots) registers on bot A, receives the ✅ from bot B. ✓ matches testimony exactly.

### H2 — One install, bot re-setup (token swap) **(INFERENCE)**
Single deployment whose `.telegram_env.php` was re-saved with the second school's token (or vice versa). Bot A's webhook survives (TG-SCHOOL-02) → registrations ingested via bot A, all outbound via bot B. No shared DB needed.

### H3 — Shared database, separate installs **(INFERENCE)**
Two checkouts with independent bot files but one DB (TG-SCHOOL-04 priority collision, or copied config). Both consoles show the same drafts; whichever HR approves sends via their own token → school A's registrar gets school B's bot message. *Telltale:* both admin consoles show the same members/drafts.

### Not implicated
Monitoring bot alone (separate constants, only alerts); branding text (not embedded in bot messages); `webhook_set` URL (always built from the site's own `SITE_URL`).

---

## G. Diagnostic checklist (for the owner — runs on the server, no code changes)

1. **Config file identity (H1/H2):** on each school's hosting, run `ls -l <parent-of-checkout>/.telegram_env.php` — if both schools show the **same path** (or the file's mtime changed when you set up the *other* school's bot), TG-SCHOOL-01 is confirmed. Compare `TELEGRAM_BOT_USERNAME` inside (careful: file is 0600 and secret — compare only the username line).
2. **Database identity (H3):** in each school's `.fkss_env.php` (or `.wbws_env.php`), compare `DB_NAME` — identical name/host = shared database.
3. **Webhook identity (H2):** in each bot's chat with @BotFather / via `getWebhookInfo` for each token — check whether **both** bots report the same webhook URL.
4. **Symptom fingerprint:** do **both** admin consoles list the same registration drafts? (yes → H3). Did the crossover begin right after the second bot's setup? (yes → H1/H2.)

---

## H. Fix options (for approval — not yet implemented)

### Option E — Configuration isolation + webhook hygiene (recommended minimum)
1. **Scope the bot-config file per deployment:** derive the filename from the site (e.g. `.telegram_env.<SITE_DOMAIN>.php` or `.telegram_env.<ACTIVE_THEME>.php`), keep the legacy `.telegram_env.php` as a **fallback with a loud warning** when detected (log + setup-page banner: "shared config file detected at `<path>` — sibling deployments will overwrite each other").
2. **Rotate the webhook secret on every token save** (stop reusing `existingSecret`, `TelegramBotConfigService.php:25`) and **call `deleteWebhook` on the OLD token before persisting the new one** (the old token is readable from the file at save time) — closes TG-SCHOOL-02.
3. **Same treatment for the secrets env:** warn (never silently proceed) when `.fkss_env.php` and `.wbws_env.php` both exist in one directory, and log which file + `DB_NAME` was loaded at boot (TG-SCHOOL-04).
4. Setup UI: show the **shared-path warning** and correct the *"Other school deployments are unchanged"* copy to reflect reality.

### Option F — Send-time identity binding (defense in depth)
Store the verified bot id/username at setup; stamp sessions with the ingesting bot (one column, e.g. `bot_username`, or derive from a new constant); **refuse/warn on send when the loaded token's bot ≠ session's bot** (turns silent cross-routing into a visible error), and surface the loaded bot username on the setup/status page. Closes TG-SCHOOL-03/05 without a full tenancy model.

### Option G — Full schema tenancy (large; NOT recommended now)
`school_id`/`bot_id` across all `telegram_*` tables, per-bot `processed_updates` key, per-school operator/message scoping. Correct long-term multi-tenant model, but a big migration touching bot, webhook, retention, readiness, and every list — disproportionate to the incident.

### Option H — Owner runbook
Document the two-school topology rules (one checkout + one DB + one bot per school; never share a parent directory; how to re-setup a bot safely including deleting the old webhook) in `docs/OPERATIONS.md`, plus the Section G diagnostics.

**Recommendation:** **Option E + Option F + Option H** — E fixes the actual cause(s), F makes any future mismatch loud instead of silent, H prevents recurrence operationally. Option G deferred.

---

## I. Open questions (need owner answers)

1. **Topology:** are both schools on ONE hosting account (two folders/subdomains), or two separate accounts/domains? *(determines H1 vs H2/H3)* — **still open**
2. **Database:** separate databases? Definitive check in K5 (compare `DB_NAME` in each site's secrets file; or whether both consoles show the same data). — **still open, owner asked to check first**
3. ~~Wrong-message destination~~ — **resolved by code (K4):** approval messages can only arrive in the registrar's private chat, so the wrong-school appearance means the **other school's bot** sent them (or shared-DB cross-approval).
4. ~~Timeline / which action triggered it~~ — **resolved by testimony (K2):** another bot name + token was saved through the Telegram setup page.

## K. Verification round 2 — testing the owner's hypothesis (2026-12-15)

Owner testimony (verbatim): *"ok i think i get the issue — i use another bot name and another bot token, i think that caused the issue, but still i think the token has to work or anything, but in general the issue may be the bot username — check the current system against this issue and verify it."* Scope answer: **analysis only for now.**

### K1. "The issue may be the bot username" — **REFUTED as a mechanism (FACT)**
Complete inventory of `TELEGRAM_BOT_USERNAME` usages in the repository — exactly three, none of which routes anything:
1. `TelegramBotApiService::verifyIdentity():20` — compares the configured username against `getMe` (only when the Super Admin clicks **Verify bot token**, and as a pre-step of webhook activation).
2. `TelegramBotConfigService::status():15` — displayed in the setup form.
3. `TelegramBotConfigService::save():33,41` — format-validated and persisted.

Every outbound call builds its URL from **`TELEGRAM_BOT_TOKEN` alone** (`TelegramBotApiService::call():99` → `https://api.telegram.org/bot{token}/…`). `sendMessage` performs **no** identity check at send time (no `getMe`, no username comparison). The username is a display label; **the token decides which bot speaks.**

### K2. "I used another bot name and another bot token" — **CONFIRMED as the trigger (FACT)**
That action is `bot_config_save` → `TelegramBotConfigService::save()`, which:
1. Rewrites the **single** `.telegram_env.php` with the new token + new username (`:41`) — the old token is **gone from the file**; from the next request on, every send uses the new bot.
2. **Reuses the existing webhook secret** when one is present (`:25`) — the old bot's webhook, registered against the same URL + same secret, **keeps passing `hash_equals`** (`api/telegram-webhook.php:33-36`) and keeps delivering updates.
3. **Never calls `deleteWebhook`** (0 hits repo-wide) — the old bot cannot be unregistered from Telegram because its token no longer exists in the file.
4. Does **not** re-register any webhook — `webhook_set` is a separate manual click.

**Resulting states:**
- *State A (saved new token, did not re-activate webhook):* **inbound = old bot, outbound = new bot.** Maximum crossover — registrations still arrive through the old school's bot, every reply/✅/❌ leaves through the new school's bot. This is the reported symptom verbatim.
- *State B (re-activated webhook after save):* **inbound = both bots** (old webhook never deleted + new webhook registered, same reused secret), **outbound = new bot only.**

### K3. "The token has to work" — the asymmetry (FACT)
The old token does still "work" at Telegram — but the system never uses it again. The inbound/outbound halves of the binding are governed by **different inputs**: inbound auth = **webhook secret (kept/reused)**, outbound identity = **token (replaced)**. A swap therefore desynchronizes them by design of the current code. Nothing is broken at Telegram's side; the crossover is created locally.

### K4. Where approval messages can physically go (FACT)
Approval/decision messages are sent **only** to `sessions.telegram_chat_id` — the private chat of the account that created the registration (`api_telegram_registration.php:111,113,115`). There is no code path that delivers them to an admin or group chat. Therefore, for *"approval messages going to another school"* the only code-consistent variant is: **the same person's private chat receives them from the other school's bot** (wrong token, K2) — or, in a shared-database topology (H3), the other school's HR approved the draft and their console's token sent it. The owner, operating both schools, has started both bots, so delivery succeeds without any Telegram error.

### K5. Shared-database check — **cannot be performed from this sandbox (UNKNOWN)**
Verified: this workspace is a fresh clone — no `.fkss_env.php`, `.wbws_env.php`, or `.telegram_env.php` exists anywhere near it, and there is no database. The check must run on the hosting (two minutes):
1. **Definitive:** open the secrets file **above the public folder of each school** (`.fkss_env.php`, or legacy `.wbws_env.php`) and compare `DB_HOST` + `DB_NAME`. Identical = shared database = hypothesis H3 active.
2. **Quick UI test:** open both admin consoles — if they show the *same* members and the *same* registration drafts, the database is shared.
3. (Optional) `admin/tools/health_check.php` on each site with its `HEALTH_KEY` confirms each site boots and its env file loads, though it does not print the DB name.

### K6. Verdict
The owner's recollection is the trigger (**another token was saved** — K2); the *"bot username"* is the visible label of the new sending bot, not the routing cause (K1). The code defects that turn a normal re-setup into cross-school routing remain TG-SCHOOL-01 (shared file path), TG-SCHOOL-02 (secret reuse + no `deleteWebhook`), TG-SCHOOL-03 (no send-time identity binding), TG-SCHOOL-04 (env priority / shared DB). Fix options E/F/G/H in Section H remain on the table; owner selected **analysis only** this round.

---

## J. Verification performed (this audit)

- Full reads: `config.php` env loader (lines 40-110), `school_config.php`, `TelegramBotConfigService.php`, `TelegramBotApiService.php`, `api/telegram-webhook.php` (all 129 lines), webhook/setup cases of `api_telegram_registration.php`, approval/decision send sites (111/113/115).
- Repo-wide greps: `deleteWebhook` (0 hits), `TELEGRAM_BOT_TOKEN` senders (6 files, inventoried §C), `SCHOOL_NAME` in bot text (0 hits), tenant/school columns in `sql/080` (none), test pins on secret reuse (none).
- Doc cross-check: `docs/SECURITY.md:18`, `docs/DEVELOPMENT_AND_TESTING.md:23`, `docs/ARCHITECTURE.md`, `docs/OPERATIONS.md`.
- **No code was modified in this investigation.**
