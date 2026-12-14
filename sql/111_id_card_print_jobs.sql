-- ════════════════════════════════════════════════════════════════════
-- 111 — ID card PRINTING system (batch sheets + print tracking)
-- ════════════════════════════════════════════════════════════════════
-- WHY
--   The viewer could export ONE card at a time (PNG / single-card PDF).
--   The office prints in batches on A4 PVC sheets: 5 members per sheet,
--   front + mirrored back side by side (docs/ID_CARD_PRINT_SYSTEM_PLAN.md).
--   This migration adds the tracking side:
--     * members.id_card_printed_at — "has this card been printed?"
--       (drives the Print-tab filters and the printed% KPI)
--     * id_card_print_jobs          — one row per print action
--       (date, operator, member/sheet counts, bleed used)
--     * id_card_print_job_members   — member → sheet_no + slot_row
--       (manifest: which sheet holds which member, analytics join)
--
-- SAFETY
--   * ADDITIVE only: one nullable column + two new tables. Nothing is
--     dropped or retyped; every statement is guarded (re-run = no-op).
--   * No backfill: cards printed BEFORE this feature have no known print
--     date — id_card_printed_at stays NULL until the first Mark-printed.
--   * Foreign keys: job_members.member_id → members(id) ON DELETE CASCADE
--     (deleting a member cleans the manifest), job_members.job_id →
--     id_card_print_jobs(id) ON DELETE CASCADE.
--
-- ⚠ ORDERING: apply BEFORE deploying the print API (api_id_card_print.php
--   reads id_card_printed_at / id_card_print_jobs on every stats call).
-- ════════════════════════════════════════════════════════════════════

SET @db := DATABASE();

-- ── 1. members.id_card_printed_at ───────────────────────────────────
-- Last time this member's card was marked printed (NULL = never).
SET @has := (SELECT COUNT(*) FROM information_schema.columns
              WHERE table_schema = @db AND table_name = 'members'
                AND column_name = 'id_card_printed_at');
SET @sql := IF(@has = 0,
    'ALTER TABLE `members`
       ADD COLUMN `id_card_printed_at` DATETIME NULL DEFAULT NULL
         COMMENT ''Last print action that included this member (NULL = never printed)''
         AFTER `id_card_generated_at`',
    'SELECT 1');
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;

-- ── 2. id_card_print_jobs — one row per print action ────────────────
CREATE TABLE IF NOT EXISTS `id_card_print_jobs` (
    `id` INT UNSIGNED NOT NULL AUTO_INCREMENT,
    `printed_by` INT UNSIGNED NOT NULL
        COMMENT 'admins.id of the operator who ran the job',
    `member_count` INT UNSIGNED NOT NULL DEFAULT 0,
    `sheet_count` INT UNSIGNED NOT NULL DEFAULT 0
        COMMENT 'A4 sheets at 5 members each',
    `bleed_mm` DECIMAL(3,1) NOT NULL DEFAULT 1.0
        COMMENT 'Bleed used when the package was generated (0 / 1 / 2)',
    `note` VARCHAR(255) DEFAULT NULL,
    `created_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (`id`),
    KEY `idx_id_card_jobs_created` (`created_at`),
    KEY `idx_id_card_jobs_printed_by` (`printed_by`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ── 3. id_card_print_job_members — the sheet manifest ───────────────
-- sheet_no = 1-based A4 sheet index within the job; slot_row = 0..4
-- (the member's row on that sheet — front left / back right).
CREATE TABLE IF NOT EXISTS `id_card_print_job_members` (
    `job_id` INT UNSIGNED NOT NULL,
    `member_id` INT UNSIGNED NOT NULL,
    `sheet_no` INT UNSIGNED NOT NULL,
    `slot_row` TINYINT UNSIGNED NOT NULL,
    PRIMARY KEY (`job_id`, `member_id`),
    KEY `idx_id_card_job_members_member` (`member_id`),
    CONSTRAINT `fk_id_card_jobm_job` FOREIGN KEY (`job_id`)
        REFERENCES `id_card_print_jobs` (`id`) ON DELETE CASCADE,
    CONSTRAINT `fk_id_card_jobm_member` FOREIGN KEY (`member_id`)
        REFERENCES `members` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ════════════════════════════════════════════════════════════════════
-- VERIFICATION (run by hand after apply)
-- ════════════════════════════════════════════════════════════════════
-- SELECT COUNT(*) FROM information_schema.columns
--  WHERE table_schema = DATABASE() AND table_name = 'members'
--    AND column_name = 'id_card_printed_at';          -- expect 1
-- SHOW TABLES LIKE 'id_card_print%';                  -- expect 2 rows
-- Re-running this file must change nothing (all guards).
