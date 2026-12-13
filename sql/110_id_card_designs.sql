-- ============================================================
-- 110_id_card_designs.sql   (IDEMPOTENT / RE-RUNNABLE)
-- Multi-design ID card system (docs/ID_CARD_DESIGNS_V2_DESIGN.md):
--   * five seeded designs — category A/B/C (ህጻናት / ማዕከላዊያን /
--     ወጣቶቹ), honorary (የክብር አባላት) and leadership;
--   * each design carries optional front/back artwork paths and
--     per-side field-alignment JSON stored as MEDIUMTEXT (repo
--     convention: no JSON column type — shared-hosting safe);
--   * rules bind category letters / membership type / staff positions
--     to designs. Category and honorary rules are seeded here; staff
--     position rules are selected later from the Super Admin dashboard
--     (no seeded position rules — updating them is a dashboard action).
-- Apply once during deployment with an authorized DB account.
-- ============================================================

-- ── Design registry ─────────────────────────────────────────
CREATE TABLE IF NOT EXISTS `id_card_designs` (
    `id` INT UNSIGNED NOT NULL AUTO_INCREMENT,
    `design_key` VARCHAR(32) NOT NULL,
    `label_am` VARCHAR(100) NOT NULL,
    `label_en` VARCHAR(100) NOT NULL,
    `front_image_path` VARCHAR(255) DEFAULT NULL,
    `back_image_path` VARCHAR(255) DEFAULT NULL,
    `front_fields` MEDIUMTEXT DEFAULT NULL,
    `back_fields` MEDIUMTEXT DEFAULT NULL,
    `is_active` TINYINT(1) NOT NULL DEFAULT 1,
    `is_default` TINYINT(1) NOT NULL DEFAULT 0,
    `sort_order` SMALLINT UNSIGNED NOT NULL DEFAULT 0,
    `created_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    `updated_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (`id`),
    UNIQUE KEY `uq_id_card_designs_key` (`design_key`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ── Assignment rules: position → honorary → category (D1) ───
CREATE TABLE IF NOT EXISTS `id_card_design_rules` (
    `id` INT UNSIGNED NOT NULL AUTO_INCREMENT,
    `design_id` INT UNSIGNED NOT NULL,
    `rule_type` ENUM('position','honorary','category') NOT NULL,
    `position_id` INT UNSIGNED DEFAULT NULL,
    `category_letter` CHAR(1) DEFAULT NULL,
    `created_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (`id`),
    UNIQUE KEY `uq_id_card_rule_position` (`rule_type`, `position_id`),
    UNIQUE KEY `uq_id_card_rule_category` (`rule_type`, `category_letter`),
    KEY `idx_id_card_rules_design` (`design_id`),
    CONSTRAINT `fk_id_card_rules_design` FOREIGN KEY (`design_id`)
        REFERENCES `id_card_designs` (`id`) ON DELETE CASCADE,
    CONSTRAINT `fk_id_card_rules_position` FOREIGN KEY (`position_id`)
        REFERENCES `staff_positions` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ── Seed the five designs ───────────────────────────────────
INSERT INTO `id_card_designs` (`design_key`, `label_am`, `label_en`, `sort_order`)
SELECT 'category_a', 'ህጻናት', 'Children', 1
WHERE NOT EXISTS (SELECT 1 FROM `id_card_designs` WHERE `design_key` = 'category_a');

INSERT INTO `id_card_designs` (`design_key`, `label_am`, `label_en`, `sort_order`)
SELECT 'category_b', 'ማዕከላዊያን', 'Youth', 2
WHERE NOT EXISTS (SELECT 1 FROM `id_card_designs` WHERE `design_key` = 'category_b');

INSERT INTO `id_card_designs` (`design_key`, `label_am`, `label_en`, `sort_order`)
SELECT 'category_c', 'ወጣቶቹ', 'Young Adults', 3
WHERE NOT EXISTS (SELECT 1 FROM `id_card_designs` WHERE `design_key` = 'category_c');

INSERT INTO `id_card_designs` (`design_key`, `label_am`, `label_en`, `sort_order`)
SELECT 'honorary', 'የክብር አባላት', 'Honorary', 4
WHERE NOT EXISTS (SELECT 1 FROM `id_card_designs` WHERE `design_key` = 'honorary');

INSERT INTO `id_card_designs` (`design_key`, `label_am`, `label_en`, `sort_order`)
SELECT 'leadership', 'ኃላፊት', 'Leadership', 5
WHERE NOT EXISTS (SELECT 1 FROM `id_card_designs` WHERE `design_key` = 'leadership');

-- ── Seed category + honorary rules (positions are dashboard-selected)
INSERT INTO `id_card_design_rules` (`design_id`, `rule_type`, `category_letter`)
SELECT d.`id`, 'category', 'A'
FROM `id_card_designs` d
WHERE d.`design_key` = 'category_a'
  AND NOT EXISTS (
      SELECT 1 FROM `id_card_design_rules` r
      WHERE r.`rule_type` = 'category' AND r.`category_letter` = 'A'
  );

INSERT INTO `id_card_design_rules` (`design_id`, `rule_type`, `category_letter`)
SELECT d.`id`, 'category', 'B'
FROM `id_card_designs` d
WHERE d.`design_key` = 'category_b'
  AND NOT EXISTS (
      SELECT 1 FROM `id_card_design_rules` r
      WHERE r.`rule_type` = 'category' AND r.`category_letter` = 'B'
  );

INSERT INTO `id_card_design_rules` (`design_id`, `rule_type`, `category_letter`)
SELECT d.`id`, 'category', 'C'
FROM `id_card_designs` d
WHERE d.`design_key` = 'category_c'
  AND NOT EXISTS (
      SELECT 1 FROM `id_card_design_rules` r
      WHERE r.`rule_type` = 'category' AND r.`category_letter` = 'C'
  );

INSERT INTO `id_card_design_rules` (`design_id`, `rule_type`)
SELECT d.`id`, 'honorary'
FROM `id_card_designs` d
WHERE d.`design_key` = 'honorary'
  AND NOT EXISTS (
      SELECT 1 FROM `id_card_design_rules` r
      WHERE r.`rule_type` = 'honorary'
  );
