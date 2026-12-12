-- ════════════════════════════════════════════════════════════════════
-- 108 — Member section periods (attendance history per section)
--
-- WHY
--   `members.current_section` / `members.age_group` are a single mutable
--   value. Every section-scoped report resolves the section from that
--   value AT READ TIME, so when a member moves from ህጻናት to ማዕየከላዊያን their
--   ENTIRE attendance history is re-attributed to the new section and the
--   old section's figures silently change. There is no point-in-time
--   record of which section a member belonged to on a given day.
--
--   This table records that: one row per contiguous stay in a section,
--   with started_at / ended_at (half-open: [started_at, ended_at)).
--   Attendance is then attributed to the period that covers the date.
--
-- DESIGN
--   * `ended_at IS NULL`  = the member's current period.
--   * Half-open interval, matching the convention already used by
--     `member_department_periods` (sql/071) and DepartmentStatusService.
--   * section_name stores the canonical Amharic section name; age_group_code
--     stores the enum code at the time — both, because the enum is the
--     stable key and the name is what the UI shows.
--   * A member with NO row here is treated as "current section, all time"
--     by the readers (backward compatible with pre-108 data).
--
-- SAFETY
--   Creates a new table and backfills it from current state. Touches no
--   existing column. Idempotent: CREATE TABLE IF NOT EXISTS + the backfill
--   is guarded by NOT EXISTS, so re-running cannot duplicate periods.
-- ════════════════════════════════════════════════════════════════════

CREATE TABLE IF NOT EXISTS `member_section_periods` (
    `id`             BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    `member_id`      INT UNSIGNED NOT NULL,
    `section_name`   VARCHAR(80) NOT NULL DEFAULT '',
    `age_group_code` VARCHAR(20) DEFAULT NULL,
    `started_at`     DATE NOT NULL,
    `ended_at`       DATE DEFAULT NULL COMMENT 'NULL = current period (half-open: [started_at, ended_at))',
    `source`         ENUM('backfill','manual','batch','import','rollout') NOT NULL DEFAULT 'manual',
    `changed_by`     INT UNSIGNED DEFAULT NULL,
    `reason`         VARCHAR(200) DEFAULT NULL,
    `created_at`     TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (`id`),
    KEY `idx_msp_member` (`member_id`, `started_at`),
    KEY `idx_msp_member_open` (`member_id`, `ended_at`),
    KEY `idx_msp_section` (`section_name`, `started_at`, `ended_at`),
    -- NOT `fk_msp_member`: sql/017_identity_codes.sql already owns that name
    -- on `member_staff_positions`. InnoDB requires constraint names to be
    -- unique per DATABASE, so reusing it fails with errno 121 ("Duplicate key
    -- on write or update") — which looks like a data problem and is really a
    -- name collision. `fk_msp_period_member` keeps the msp_ prefix (member
    -- section period) without claiming a name another table already has.
    CONSTRAINT `fk_msp_period_member` FOREIGN KEY (`member_id`)
        REFERENCES `members` (`id`) ON DELETE CASCADE ON UPDATE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ── Backfill: one open period per member holding a real section ──────
-- Members with no resolvable section get no row, which readers treat as
-- "unassigned for all time". The '—' sentinel is sqlSectionExpr's
-- fall-through and is not a section, so it is excluded here.
INSERT INTO `member_section_periods`
    (`member_id`, `section_name`, `age_group_code`, `started_at`, `ended_at`, `source`)
SELECT m.`id`,
       CASE
           WHEN m.`age_group` = '7_13'    THEN 'ህጻናት'
           WHEN m.`age_group` = '14_17'   THEN 'ማዕከላዊያን'
           WHEN m.`age_group` IN ('18_plus','18+') THEN 'ወጣቶች'
           WHEN m.`current_section` IN ('ህጻናት','ህፃናት','ልጆች','children','Children','ህጻናት (A)','A') THEN 'ህጻናት'
           WHEN m.`current_section` IN ('ማዕከላዊያን','ማዕከላዊ','ማእከላዊ','ማእከላዊያን','middle','Middle','intermediate','Intermediate','ማዕከላዊያን (B)','B') THEN 'ማዕከላዊያን'
           WHEN m.`current_section` IN ('ወጣቶች','ወጣት','ወጣቶ','ሰበከላ','parish','Parish','youth','Youth','ወጣቶች (C)') THEN 'ወጣቶች'
           ELSE NULL
       END AS section_name,
       CASE
           WHEN m.`age_group` IN ('7_13','14_17','18_plus') THEN m.`age_group`
           WHEN m.`current_section` IN ('ህጻናት','ህፃናት','ልጆች','children','Children','ህጻናት (A)','A') THEN '7_13'
           WHEN m.`current_section` IN ('ማዕከላዊያን','ማዕከላዊ','ማእከላዊ','ማእከላዊያን','middle','Middle','intermediate','Intermediate','ማዕከላዊያን (B)','B') THEN '14_17'
           WHEN m.`current_section` IN ('ወጣቶች','ወጣት','ወጣቶ','ሰበከላ','parish','Parish','youth','Youth','ወጣቶች (C)') THEN '18_plus'
           ELSE NULL
       END AS age_group_code,
       CASE
           WHEN m.`registered_at` IS NOT NULL AND m.`registered_at` <> '0000-00-00' THEN DATE(m.`registered_at`)
           ELSE CURDATE()
       END AS started_at,
       NULL AS ended_at,
       'backfill' AS source
FROM `members` m
WHERE m.`status` = 'active'
  AND (
        m.`age_group` IN ('7_13','14_17','18_plus','18+')
     OR m.`current_section` IN ('ህጻናት','ህፃናት','ልጆች','children','Children','ህጻናት (A)','A',
                                'ማዕከላዊያን','ማዕከላዊ','ማእከላዊ','ማእከላዊያን','middle','Middle',
                                'intermediate','Intermediate','ማዕከላዊያን (B)','B',
                                'ወጣቶች','ወጣት','ወጣቶ','ሰበከላ','parish','Parish',
                                'youth','Youth','ወጣቶች (C)')
  )
  AND NOT EXISTS (
        SELECT 1 FROM `member_section_periods` p WHERE p.`member_id` = m.`id`
  );

-- Verification (optional):
--   SELECT COUNT(*) FROM member_section_periods WHERE ended_at IS NULL;
--   SELECT section_name, COUNT(*) FROM member_section_periods
--    WHERE ended_at IS NULL GROUP BY section_name;
