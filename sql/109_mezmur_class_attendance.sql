-- ════════════════════════════════════════════════════════════════════
-- 109 — Mezmur attendance becomes CLASS-based (+ one-class-per-year)
-- ════════════════════════════════════════════════════════════════════
-- WHY
--   Mezmur attendance was keyed by the age-bucket SECTION
--   (ህጻናት / ማዕከላዊያን / ወጣቶች) — three sheets per day for the whole school.
--   The department actually reasons per CLASS, the same way the takers do
--   for Education. This migration moves the packet key from section to
--   class_id and adds an explicit "Unassigned" bucket for members with no
--   active class enrolment in the current academic year.
--
--   It ALSO closes a structural bug the department reported:
--     1 member must belong to AT MOST ONE class per academic year.
--   `class_enrollments` had
--       UNIQUE (member_id, class_id, academic_year_id)
--   which permits (member=5, class=12, year=3) AND
--                (member=5, class=17, year=3) at the same time — it stops
--   duplicate enrolment in the SAME class, not in TWO classes. Every writer
--   defended against this by hand (six separate "Finding K" patches), which
--   is why it kept regressing. A partial unique index makes the database
--   the defence; the application guards become a backup.
--
-- SAFETY
--   * ADDITIVE. No table or column is dropped. `mezmur_submissions.section`
--     and `mezmur_attendance.attendance_date` are LEFT IN PLACE as the
--     legacy trail; the new code simply stops writing them.
--   * Idempotent: every statement is guarded, and the duplicate repair is
--     a no-op on a clean database (nothing has rn > 1 to close). Re-running
--     the file after a successful apply changes nothing.
--   * The constraint is added ONLY after the repair has run, and only if
--     the repair actually left zero duplicates. If anything is left over
--     the file sets @one_class_ok = 0 and the unique key is skipped with a
--     warning rather than aborting the whole migration — but READ THE
--     VERIFICATION SECTION AT THE BOTTOM before assuming it applied.
--
-- ⚠ ORDERING: this file MUST be applied BEFORE the code that reads
--   `class_id` / `is_unassigned` is deployed. A deployment running the new
--   code against the old schema will fail its packet reads.
-- ════════════════════════════════════════════════════════════════════

SET @db := DATABASE();

-- ════════════════════════════════════════════════════════════════════
-- PART 1 — One class per member per academic year (the structural fix)
-- ════════════════════════════════════════════════════════════════════
--
-- 1a. REPORT the duplicates this database currently holds. This SELECT is
--     deliberately left in the file: run it on its own first and look at
--     the output. A healthy database returns zero rows.
--
--     SELECT member_id, academic_year_id, COUNT(*) AS active_classes,
--            GROUP_CONCAT(CONCAT(id, ':', class_id) ORDER BY id DESC) AS enrollment_id_class_id
--       FROM class_enrollments
--      WHERE status = 'active'
--      GROUP BY member_id, academic_year_id
--     HAVING COUNT(*) > 1;

-- 1b. REPAIR — keep the NEWEST active enrolment (highest id), close the
--     rest as 'transferred'. Owner decision (2026-12): the newest row is
--     the one the most recent promotion/transfer created, so it reflects
--     the member's current class. Nothing is deleted; the closed rows stay
--     readable and the note records that the repair closed them.
--
--     'transferred' (not 'completed') is used on purpose: 'completed'
--     means "finished this class at year end", which would be a lie for a
--     row that was a duplicate. 'transferred' is already a valid status and
--     already excluded from every `status='active'` reader.
--     MySQL cannot UPDATE a table it also reads through a subquery in the
--     same statement (error 1093), so the surviving row is materialised
--     into a temporary table FIRST. The tie-break is explicit: newest id
--     wins, and (member_id, academic_year_id, id) is unique, so "which row
--     survives" is never implementation-defined.
DROP TEMPORARY TABLE IF EXISTS `tmp_109_keep`;
CREATE TEMPORARY TABLE `tmp_109_keep` (
    `member_id` INT UNSIGNED NOT NULL,
    `academic_year_id` INT UNSIGNED NOT NULL,
    `keep_id` INT UNSIGNED NOT NULL,
    PRIMARY KEY (`member_id`, `academic_year_id`)
) ENGINE=InnoDB;

INSERT INTO `tmp_109_keep` (`member_id`, `academic_year_id`, `keep_id`)
SELECT `member_id`, `academic_year_id`, MAX(`id`)
  FROM `class_enrollments`
 WHERE `status` = 'active'
 GROUP BY `member_id`, `academic_year_id`;

UPDATE `class_enrollments` ce
  JOIN `tmp_109_keep` k
    ON k.`member_id` = ce.`member_id`
   AND k.`academic_year_id` = ce.`academic_year_id`
   AND k.`keep_id` <> ce.`id`
   SET ce.`status` = 'transferred',
       ce.`notes`  = CONCAT(
           IFNULL(ce.`notes`, ''),
           ' [Auto-repaired 109: duplicate active enrolment in the same academic year; kept the newest]'
       )
 WHERE ce.`status` = 'active';

-- The repair is done with this snapshot; drop it so a re-run starts clean.
DROP TEMPORARY TABLE IF EXISTS `tmp_109_keep`;

-- 1c. ADD the partial unique index. MySQL has no partial indexes, so a
--     generated column carries the partiality: it is 1 only while the row
--     is active and NULL otherwise, and MySQL never compares NULLs in a
--     unique key. Result: unlimited closed rows, exactly one active row
--     per (member, year).
SET @has_lock := (
    SELECT COUNT(*) FROM information_schema.columns
     WHERE table_schema = @db
       AND table_name = 'class_enrollments'
       AND column_name = 'active_lock'
);
SET @sql := IF(@has_lock = 0,
    'ALTER TABLE `class_enrollments`
       ADD COLUMN `active_lock` TINYINT
         GENERATED ALWAYS AS (IF(`status` = ''active'', 1, NULL)) VIRTUAL
         COMMENT ''1 while active, NULL otherwise — exists only to carry uq_one_active_class_per_year''',
    'SELECT 1');
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;

-- 1d. Only add the key if the repair truly left no duplicates. This keeps
--     the migration from failing outright on a database whose repair hit a
--     constraint we have not seen; the verification query below reports it.
SET @dupes_left := (
    SELECT COUNT(*) FROM (
        SELECT 1 FROM `class_enrollments`
         WHERE `status` = 'active'
         GROUP BY `member_id`, `academic_year_id`
        HAVING COUNT(*) > 1
    ) d
);
SET @one_class_ok := IF(@dupes_left = 0, 1, 0);

SET @has_key := (
    SELECT COUNT(*) FROM information_schema.statistics
     WHERE table_schema = @db
       AND table_name = 'class_enrollments'
       AND index_name = 'uq_one_active_class_per_year'
);
SET @sql := IF(@has_key = 0 AND @one_class_ok = 1,
    'ALTER TABLE `class_enrollments`
       ADD UNIQUE KEY `uq_one_active_class_per_year`
           (`member_id`, `academic_year_id`, `active_lock`)',
    'SELECT 1');
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;

-- ════════════════════════════════════════════════════════════════════
-- PART 2 — mezmur_submissions becomes class-keyed
-- ════════════════════════════════════════════════════════════════════

-- 2a. class_id — the new packet axis. NULL = the Unassigned bucket.
SET @has := (SELECT COUNT(*) FROM information_schema.columns
              WHERE table_schema = @db AND table_name = 'mezmur_submissions'
                AND column_name = 'class_id');
SET @sql := IF(@has = 0,
    'ALTER TABLE `mezmur_submissions`
       ADD COLUMN `class_id` INT UNSIGNED DEFAULT NULL
         COMMENT ''0/NULL = Unassigned bucket; else classes.id''
         AFTER `section`',
    'SELECT 1');
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;

-- 2b. is_unassigned — explicit, so the bucket is a first-class packet and
--     not an inference from a NULL that could also mean "migration not run".
SET @has := (SELECT COUNT(*) FROM information_schema.columns
              WHERE table_schema = @db AND table_name = 'mezmur_submissions'
                AND column_name = 'is_unassigned');
SET @sql := IF(@has = 0,
    'ALTER TABLE `mezmur_submissions`
       ADD COLUMN `is_unassigned` TINYINT(1) NOT NULL DEFAULT 0
         COMMENT ''1 = the Unassigned bucket (no active class enrolment)''
         AFTER `class_id`',
    'SELECT 1');
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;

-- 2c. academic_year_id — a packet belongs to a year, because a class does.
--     Nullable: legacy section packets predate the concept.
SET @has := (SELECT COUNT(*) FROM information_schema.columns
              WHERE table_schema = @db AND table_name = 'mezmur_submissions'
                AND column_name = 'academic_year_id');
SET @sql := IF(@has = 0,
    'ALTER TABLE `mezmur_submissions`
       ADD COLUMN `academic_year_id` INT UNSIGNED DEFAULT NULL
         COMMENT ''academic_years.id at submission time''
         AFTER `is_unassigned`',
    'SELECT 1');
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;

-- 2d. The new uniqueness must EXCLUDE legacy rows, or backfilled section
--     packets would collide with the class packet that replaces them.
--     Same generated-column trick: the lock is 1 only for a genuinely
--     class-keyed packet.
--     The guard below is on the KEY, not on the generated column: a server
--     that already has `class_key_lock` but lost the key would otherwise
--     skip the key for ever. The column itself is created first, guarded on
--     the column.
SET @col := (SELECT COUNT(*) FROM information_schema.columns
              WHERE table_schema = @db AND table_name = 'mezmur_submissions'
                AND column_name = 'class_key_lock');
SET @sql := IF(@col = 0,
    'ALTER TABLE `mezmur_submissions`
       ADD COLUMN `class_key_lock` TINYINT
         GENERATED ALWAYS AS (
             IF(`class_id` IS NULL AND `is_unassigned` = 0, NULL, 1)
         ) VIRTUAL
         COMMENT ''1 = class-keyed packet; NULL = legacy section packet''',
    'SELECT 1');
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;

--     The key CANNOT list class_id or academic_year_id directly. Both are
--     NULLABLE, and MySQL never compares NULLs in a unique index, so an
--     Unassigned packet (class_id NULL) would be completely unconstrained:
--     two concurrent saves could open two Unassigned packets for one
--     class-day. A generated "key value" collapses the pair into one
--     NON-NULL column: 0 for the Unassigned bucket, the class id otherwise.
--     Same trick as active_lock / class_key_lock above.
SET @has_keyval := (SELECT COUNT(*) FROM information_schema.columns
                     WHERE table_schema = @db AND table_name = 'mezmur_submissions'
                       AND column_name = 'packet_key_val');
SET @sql := IF(@has_keyval = 0,
    'ALTER TABLE `mezmur_submissions`
       ADD COLUMN `packet_key_val` INT UNSIGNED
         GENERATED ALWAYS AS (IFNULL(`class_id`, 0)) STORED
         COMMENT ''class_key_lock + this identify a packet; non-NULL so the unique key binds the Unassigned bucket too''',
    'SELECT 1');
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;

SET @has_key := (SELECT COUNT(*) FROM information_schema.statistics
                  WHERE table_schema = @db AND table_name = 'mezmur_submissions'
                    AND index_name = 'uq_mezmur_packet_class');
SET @sql := IF(@has_key = 0,
    'ALTER TABLE `mezmur_submissions`
       ADD UNIQUE KEY `uq_mezmur_packet_class`
           (`attendance_date`, `is_unassigned`, `packet_key_val`, `class_key_lock`)',
    'SELECT 1');
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;

--     Why academic_year_id is not in the key: it is NULLABLE too, so listing
--     it would re-introduce the same hole. The year boundary is enforced by
--     class_key_lock (a class packet is incompatible with a NULL year and the
--     writer always stamps one) and, more importantly, by the reader: every
--     class packet lookup filters on the resolved academic year, so a packet
--     from another year is never selected. If a future column change makes
--     academic_year_id NOT NULL, add it here and drop the note.

-- 2e. Lookup index for the inbox ("this class's packets, newest first").
SET @has_key := (SELECT COUNT(*) FROM information_schema.statistics
                  WHERE table_schema = @db AND table_name = 'mezmur_submissions'
                    AND index_name = 'idx_mezmur_packet_class_date');
SET @sql := IF(@has_key = 0,
    'ALTER TABLE `mezmur_submissions`
       ADD KEY `idx_mezmur_packet_class_date`
           (`academic_year_id`, `class_id`, `attendance_date`)',
    'SELECT 1');
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;

-- ════════════════════════════════════════════════════════════════════
-- PART 3 — Map the existing section-based HISTORY forward onto classes
-- ════════════════════════════════════════════════════════════════════
--
-- ⚠ THIS IS AN APPROXIMATION AND IT IS NOT REVERSIBLE IN THE SENSE OF
--   RECOVERING THE ORIGINAL. Read this before running.
--
--   `class_enrollments` is CURRENT-STATE ONLY: it records enrolled_at and
--   a status, but there is no enrolment-history table, so the system knows
--   which class a member is in TODAY and not which class they were in on
--   2026-08-25. Mapping a mark to "the class they were enrolled in on the
--   mark's date" would therefore attribute the WHOLE history to the
--   member's current class — silently rewriting last year's figures, which
--   is exactly the class of bug sql/108 exists to prevent.
--
--   So this migration does NOT rewrite `mezmur_attendance` at all. The
--   marks stay where they are (member_id + attendance_date) and the
--   historical packets keep their `section` key. What changes is READING:
--     * class_id IS NULL AND is_unassigned = 0  →  LEGACY section packet.
--       Still listed, still reviewable, still counted by the risk engine
--       and the monthly rollup, but shown in a separate "Section history
--       (legacy)" view rather than mixed into the class figures.
--     * Nothing is deleted, so the old numbers remain exactly reproducible
--       for audit.
--
--   This is deliberately conservative: the department gains class-based
--   attendance from the switch-over date, and the section-era figures stay
--   honest instead of being re-labelled with today's enrolments.
--
-- 3a. Tag every pre-existing packet as legacy so the new readers cannot
--     mistake it for an Unassigned packet.
UPDATE `mezmur_submissions`
   SET `is_unassigned` = 0
 WHERE `is_unassigned` IS NULL;

-- (class_id and academic_year_id are intentionally LEFT NULL on legacy
--  rows — that NULL is the marker the readers key on.)

-- ════════════════════════════════════════════════════════════════════
-- VERIFICATION — run these after applying
-- ════════════════════════════════════════════════════════════════════
--
-- 1. Did the one-class-per-year key actually land?
--      SHOW INDEX FROM class_enrollments WHERE Key_name = 'uq_one_active_class_per_year';
--    Expect exactly one row. EMPTY = the key was skipped because duplicates
--    survived the repair; re-run the 1a report and fix by hand.
--
-- 2. Are there still duplicates?
--      SELECT member_id, academic_year_id, COUNT(*) c FROM class_enrollments
--       WHERE status='active' GROUP BY member_id, academic_year_id HAVING c > 1;
--    Expect zero rows.
--
-- 3. Is there exactly one current academic year? (the code now fails loudly
--    without one, so this is required for class attendance to work at all)
--      SELECT id, year_name, start_date, end_date FROM academic_years WHERE is_current = 1;
--    Expect exactly one row.
--
-- 4. How much history is legacy?
--      SELECT COUNT(*) FROM mezmur_submissions WHERE class_id IS NULL AND is_unassigned = 0;
--
-- 5. The new packet key exists?
--      SHOW INDEX FROM mezmur_submissions WHERE Key_name = 'uq_mezmur_packet_class';
