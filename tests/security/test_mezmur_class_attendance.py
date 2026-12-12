"""Mezmur class-based attendance (sql/109) — contract tests.

Mezmur attendance moved from age-bucket SECTIONS to CLASSES, plus a virtual
Unassigned bucket for members with no active enrolment, and the deployment
gained a structural "one active class per member per academic year" rule.

These are static contract tests: this project has no PHP or MySQL in CI's
Python layer, so they assert the SHAPE of the code and the migration rather
than behaviour. They are deliberately specific about the invariants that
would silently rot:

  * the partial unique index really is partial (generated column carries it)
  * the repair runs BEFORE the constraint, or the ALTER would fail
  * the Unassigned bucket is virtual — never a `classes` row
  * one implementation of the marks lookup, not two
  * class packets can never collide with legacy section packets
"""

from __future__ import annotations

import re
import unittest
from pathlib import Path

ROOT = Path(__file__).resolve().parents[2]
SERVICES = ROOT / "admin" / "backend" / "services"
SQL = ROOT / "sql"


def read(path: Path) -> str:
    return path.read_text(encoding="utf-8", errors="replace")


def strip_php_comments(src: str) -> str:
    src = re.sub(r"(?m)//.*$", "", src)
    src = re.sub(r"/\*.*?\*/", "", src, flags=re.S)
    src = re.sub(r"(?m)^\s*\*.*$", "", src)
    return src


class MigrationContract(unittest.TestCase):
    """sql/109 must be additive, ordered correctly, and idempotent."""

    @classmethod
    def setUpClass(cls):
        cls.sql = read(SQL / "109_mezmur_class_attendance.sql")

    def test_migration_exists_and_is_additive(self):
        self.assertIn("class_id", self.sql)
        # Never destroy: no DROP of a table or column anywhere.
        self.assertNotRegex(
            self.sql, r"DROP\s+TABLE", "sql/109 must not drop a table"
        )
        self.assertNotRegex(
            self.sql, r"DROP\s+COLUMN", "sql/109 must not drop a column"
        )

    def test_partial_unique_index_is_really_partial(self):
        """MySQL has no partial indexes, so a generated column carries it.

        `active_lock` must be 1 only while the row is active and NULL
        otherwise, because MySQL never compares NULLs in a unique key. If
        this ever became `IF(status='active', 1, 0)` the key would permit
        exactly one CLOSED row per member/year too — silently preventing a
        second transfer in the same year.
        """
        self.assertIn("active_lock", self.sql)
        # The DDL sits inside a dynamic-SQL string, so its quotes are
        # DOUBLED ('active' is written ''active''). Accept either form.
        m = re.search(
            r"GENERATED ALWAYS AS\s*\(\s*IF\(`status`\s*=\s*''?active'',?\s*1,\s*NULL\)\s*\)",
            self.sql,
        )
        self.assertIsNotNone(
            m,
            "active_lock must be IF(status='active', 1, NULL) — a 0 fallback "
            "would make the unique key count closed rows too",
        )
        self.assertIn("uq_one_active_class_per_year", self.sql)
        self.assertIn("(`member_id`, `academic_year_id`, `active_lock`)", self.sql)

    def test_repair_runs_before_the_constraint(self):
        """Ordering is load-bearing: the ALTER fails on existing duplicates."""
        repair = self.sql.index("SET ce.`status` = 'transferred'")
        constraint = self.sql.index("uq_one_active_class_per_year")
        self.assertLess(
            repair,
            constraint,
            "the duplicate repair must precede the unique key, or ADD UNIQUE "
            "aborts the whole migration on a production database",
        )

    def test_constraint_is_guarded_when_duplicates_survive(self):
        """A failed repair must skip the ALTER, not kill the migration."""
        self.assertIn("@one_class_ok", self.sql)
        self.assertIn("@dupes_left", self.sql)

    def test_repair_keeps_the_newest_enrolment(self):
        """Owner decision (2026-12): the newest active row survives.

        Was ROW_NUMBER() OVER (… ORDER BY id DESC); now MAX(id) per
        (member, year) materialised into a temp table, because the same
        window expression inside the UPDATE tripped MySQL error 1093.
        The guarantee is identical: highest id survives.
        """
        self.assertIn("MAX(`id`)", self.sql)
        self.assertIn("GROUP BY `member_id`, `academic_year_id`", self.sql)
        self.assertIn("k.`keep_id` <> ce.`id`", self.sql)

    def test_repair_uses_transferred_not_completed(self):
        """'completed' means finished-at-year-end; a duplicate is not that."""
        repair_block = self.sql[self.sql.index("SET ce.`status`"):][:200]
        self.assertIn("'transferred'", repair_block)
        self.assertNotIn("'completed'", repair_block)

    def test_class_packets_cannot_collide_with_legacy_packets(self):
        """The new uniqueness must EXCLUDE legacy section packets."""
        self.assertIn("class_key_lock", self.sql)
        m = re.search(
            r"GENERATED ALWAYS AS\s*\(\s*IF\(`class_id` IS NULL AND `is_unassigned` = 0,"
            r"\s*NULL,\s*1\)\s*\)",
            self.sql,
            re.S,
        )
        self.assertIsNotNone(
            m,
            "class_key_lock must be NULL for legacy packets (class_id NULL and "
            "is_unassigned 0) so backfilled section packets never block a class "
            "packet for the same date",
        )

    def test_no_history_is_rewritten(self):
        """Section-era packets stay exactly as they are.

        class_enrollments is CURRENT-STATE ONLY — there is no enrolment
        history — so mapping an old mark onto "the class they were in on that
        date" would just stamp today's class onto all of history, which is the
        exact bug sql/108 exists to prevent.
        """
        self.assertIn("CURRENT-STATE ONLY", self.sql)
        self.assertNotRegex(
            self.sql,
            r"UPDATE\s+`mezmur_attendance`\s+SET[^;]*class_id",
            "sql/109 must not rewrite mezmur_attendance",
        )

    def test_documents_the_required_verification(self):
        for probe in [
            "uq_one_active_class_per_year",
            "is_current = 1",
            "mezmur_submissions WHERE class_id IS NULL",
        ]:
            self.assertIn(probe, self.sql, "verification query missing: " + probe)

    def test_declares_the_ordering_requirement(self):
        """The file must be applied BEFORE the code that reads it."""
        self.assertIn("MUST be applied BEFORE", self.sql)


class MezmurClassServiceContract(unittest.TestCase):
    """The class resolver is the single answer to 'who is on which sheet'."""

    @classmethod
    def setUpClass(cls):
        cls.src = read(SERVICES / "MezmurClassService.php")
        cls.body = strip_php_comments(cls.src)

    def test_unassigned_bucket_is_virtual(self):
        """It must NEVER be a `classes` row.

        A real row would surface in Education's class pickers, timetable and
        gradebook — an "Unassigned" class someone could be taught in.
        """
        self.assertIn("UNASSIGNED_ID", self.body)
        self.assertIn("const UNASSIGNED_ID = 0", self.body)
        # The bucket is produced in code, never inserted into classes.
        self.assertNotRegex(
            self.body,
            r"INSERT\s+INTO\s+`?classes`?",
            "the Unassigned bucket must not be inserted into `classes`",
        )

    def test_declares_its_own_dependencies(self):
        """No autoloader: every named class needs an explicit require."""
        self.assertIn("require_once __DIR__ . '/DepartmentStatusService.php';", self.src)

    def test_fails_loudly_without_a_current_year(self):
        """Owner decision (2026-12): fail loudly, never silently empty."""
        self.assertIn("No academic year is marked current", self.body)
        self.assertIn("More than one academic year is marked current", self.body)

    def test_unassigned_definition_matches_the_education_view(self):
        """Same predicate as Education's "unassigned members" screen, so the
        two dashboards can never disagree about who has a class."""
        m = re.search(
            r"NOT EXISTS\s*\(\s*SELECT 1 FROM class_enrollments ce\s*"
            r"WHERE ce\.member_id = m\.id\s*"
            r"AND ce\.academic_year_id = \?\s*"
            r"AND ce\.status = 'active'\s*\)",
            self.body,
        )
        self.assertIsNotNone(
            m, "unassigned must be NOT EXISTS(active enrolment in this year)"
        )

    def test_roster_is_scoped_by_year_and_active_status(self):
        self.assertIn("ce.academic_year_id = ?", self.body)
        self.assertIn("ce.status = 'active'", self.body)

    def test_owns_the_marks_lookup(self):
        self.assertIn("public static function marksForMembers", self.body)


class NoDuplicatedMarksLookup(unittest.TestCase):
    """Reuse, don't copy: one implementation of the marks query."""

    def test_marksForMembers_is_implemented_once(self):
        owners = []
        for path in sorted(SERVICES.glob("*.php")):
            body = strip_php_comments(read(path))
            if re.search(r"function marksForMembers\s*\(", body):
                owners.append(path.name)
        self.assertEqual(
            ["MezmurClassService.php"],
            owners,
            "marksForMembers must live in ONE place (its callers cannot require "
            "each other without creating a cycle)",
        )

    def test_both_consumers_delegate(self):
        for name in ("MezmurAttendanceService.php", "MezmurSubmissionService.php"):
            body = strip_php_comments(read(SERVICES / name))
            if "marksForMembers" not in body:
                continue
            self.assertIn("MezmurClassService::marksForMembers", body, name)


class ClassPacketContract(unittest.TestCase):
    """Class packets and legacy section packets must stay separable."""

    @classmethod
    def setUpClass(cls):
        cls.src = read(SERVICES / "MezmurSubmissionService.php")
        cls.body = strip_php_comments(cls.src)

    def test_keeps_the_section_readers(self):
        """Legacy section history must remain reviewable."""
        for method in (
            "public static function packetStatus",
            "public static function resolvedStatus",
            "public static function review",
        ):
            self.assertIn(method, self.body, method + " was removed")

    def test_adds_the_class_readers(self):
        for method in (
            "public static function classPacketStatus",
            "public static function classResolvedStatus",
            "public static function classReview",
            "public static function classTakerMayWrite",
            "public static function upsertClassPacket",
        ):
            self.assertIn(method, self.body, method + " is missing")

    def test_class_readers_filter_legacy_rows_out(self):
        """Every class-keyed read must assert class_key_lock = 1."""
        for method in ("classPacketStatus", "classReview", "upsertClassPacket"):
            i = self.body.index("function " + method)
            # 4000: upsertClassPacket grew BUG-4/BUG-5 guards ahead of its
            # UPDATE; the filter itself is unchanged.
            chunk = self.body[i:i + 4000]
            self.assertIn(
                "class_key_lock = 1", chunk,
                method + " must filter on class_key_lock = 1 so a legacy section "
                         "packet (class_id NULL, is_unassigned 0) can never be "
                         "read as an Unassigned packet",
            )

    def test_lock_guard_survives_the_port(self):
        """The maker-checker guard must not have been dropped in the copy."""
        i = self.body.index("function upsertClassPacket")
        chunk = self.body[i:i + 9000]
        self.assertIn("AND status IN ('draft','incomplete','revision_needed')", chunk)
        self.assertIn("review_notes = NULL", chunk)
        self.assertIn("Only administrators can change it.", chunk)


class AttendanceServiceContract(unittest.TestCase):
    @classmethod
    def setUpClass(cls):
        cls.src = read(SERVICES / "MezmurAttendanceService.php")
        cls.body = strip_php_comments(cls.src)

    def test_adds_class_sheet_io(self):
        for method in (
            "public static function fetchClassSheet",
            "public static function saveClassSheet",
            "public static function classListWithCounts",
        ):
            self.assertIn(method, self.body, method + " is missing")

    def test_complete_save_validates_against_the_live_roster(self):
        """Same protection as the section path: reload-and-retry, never drop."""
        i = self.body.index("function saveClassSheet")
        chunk = self.body[i:i + 5000]
        self.assertIn("array_diff(array_keys($submitted), $roster)", chunk)
        self.assertIn("count($submitted) !== count($roster)", chunk)
        self.assertIn("Reload and try again", chunk)

    def test_rejects_future_dates(self):
        i = self.body.index("function saveClassSheet")
        chunk = self.body[i:i + 1500]
        self.assertIn("$date > date('Y-m-d')", chunk)

    def test_declares_the_class_resolver(self):
        self.assertIn("require_once __DIR__ . '/MezmurClassService.php';", self.src)


class ApiContract(unittest.TestCase):
    """Both entry points must expose and load the class actions."""

    def test_web_console_exposes_class_actions(self):
        src = read(ROOT / "admin" / "api_mezmur.php")
        for action in ("case 'classes':", "case 'class_sheet':", "case 'class_save_sheet':"):
            self.assertIn(action, src, action + " missing from admin/api_mezmur.php")
        self.assertIn(
            "require_once __DIR__ . '/backend/services/MezmurClassService.php';", src
        )

    def test_mobile_api_exposes_class_actions(self):
        src = read(ROOT / "api" / "v1" / "routes" / "mezmur.php")
        self.assertIn("$action === 'classes'", src)
        self.assertIn("$action === 'class-sheet'", src)
        self.assertIn(
            "require_once __DIR__ . '/../../../admin/backend/services/MezmurClassService.php';",
            src,
        )

    def test_mobile_save_uses_idempotency_and_the_lock(self):
        src = read(ROOT / "api" / "v1" / "routes" / "mezmur.php")
        i = src.index("POST /mezmur/class-sheet")
        chunk = src[i:i + 4000]
        self.assertIn("apiIdempotencyBegin", chunk)
        self.assertIn("classTakerMayWrite", chunk)
        self.assertIn("ALREADY_SUBMITTED", chunk)


class FailLoudYearContract(unittest.TestCase):
    """A deployment with no current academic year must refuse, not lie.

    Silently returning an empty class list would render every member as
    Absent-with-no-class and the department would never notice. The
    refusal must also stay non-diagnostic: the remedy sentence may reach
    the client, the schema/driver detail may not.
    """

    def setUp(self):
        self.svc = read(SERVICES / "MezmurClassService.php")
        self.admin = read(ROOT / "admin" / "api_mezmur.php")
        self.route = read(ROOT / "api" / "v1" / "routes" / "mezmur.php")

    def test_three_distinct_reasons_are_named(self):
        for reason in ("NO_CURRENT_YEAR", "MULTIPLE_CURRENT_YEARS", "YEAR_TABLES_MISSING"):
            self.assertIn(f"public const {reason}", self.svc, reason)

    def test_currentYear_throws_for_every_failure_mode(self):
        body = self.svc.split("public static function currentYear(")[1].split(
            "public static function currentYearOrNull(")[0]
        self.assertEqual(body.count("MezmurClassYearUnavailable("), 3, body[:200])
        self.assertNotIn("return [];", body)
        self.assertNotIn("return null;", body)

    def test_client_never_receives_the_diagnostic(self):
        # getDiagnostic() exists solely for error_log; clientMessage() is
        # the only string that may be echoed.
        self.assertIn("public function clientMessage()", self.svc)
        self.assertIn("public function getDiagnostic()", self.svc)

        # The YEAR REFUSAL must never echo getMessage(): its message is
        # the diagnostic. (The file-level `catch (\DomainException $e)`
        # that predates this work is a different, project-wide protocol
        # for messages our services deliberately wrote for users; it is
        # out of scope here and pinned elsewhere.)
        for name, src in (("admin", self.admin), ("route", self.route)):
            for m in re.finditer(r"catch\s*\(\s*\\\\?App\\\\Services\\\\MezmurClassYearUnavailable", src):
                window = src[m.start():m.start() + 300]
                self.assertNotIn("getMessage()", window,
                                 name + ": year refusal echoed its diagnostic")
                self.assertIn("clientMessage()", window, name)

        # The year refusal specifically: log the diagnostic, echo the remedy.
        for name, src in (("admin", self.admin), ("route", self.route)):
            self.assertGreaterEqual(src.count("getDiagnostic()"), 2, name)
            self.assertIn("clientMessage()", src, name)

    def test_remedy_text_names_the_fix(self):
        self.assertIn("activate the current academic year", self.svc)
        self.assertIn("check the year lifecycle", self.svc)

    def test_no_current_year_is_never_an_empty_success(self):
        # The picker must not answer "success" with zero classes.
        for name, src in (("admin", self.admin), ("route", self.route)):
            calls = list(re.finditer(r"currentYear\(\$conn\)", src))
            self.assertTrue(calls, name)
            for m in calls:
                window = src[m.end():m.end() + 400]
                self.assertIn("catch", window,
                              name + ": every currentYear() call must handle the refusal")



class WebConsoleContract(unittest.TestCase):
    """The department console inspects class sheets; history stays history."""

    def setUp(self):
        self.js = read(ROOT / "frontend" / "js" / "mezmur.js")
        self.php = read(ROOT / "frontend" / "pages" / "mezmur_dept.php")

    def test_class_picker_is_the_axis(self):
        self.assertIn("action=classes", self.js)
        self.assertIn("mzViewClass", self.php)
        self.assertIn("action=class_sheet", self.js)

    def test_unassigned_is_selectable_from_the_picker(self):
        # class_id 0 must survive the picker -> request round trip, or the
        # bucket exists server-side and is unreachable from the console.
        self.assertIn("is_unassigned", self.js)
        self.assertIn("parseInt(raw, 10) || 0", self.js)

    def test_legacy_history_is_a_separate_labelled_path(self):
        self.assertIn("mzViewLegacySection", self.php)
        self.assertIn("Section history (legacy)", self.php)
        self.assertIn("viewLegacySheet", self.js)
        self.assertIn("legacy section packet (as recorded)", self.js)
        # history must never be silently re-mapped onto today's classes
        self.assertNotIn("class_label", self.js)

    def test_missing_academic_year_is_surfaced_not_hidden(self):
        # The picker must show the server's reason instead of an empty list.
        body = self.js.split("function loadClasses(")[1].split("function classOptionsHtml")[0]
        self.assertIn("d.status !== 'success'", body)
        self.assertIn("window.toast(msg, 'e')", body)

    def test_console_never_writes_marks(self):
        # Read-only console: taking attendance stays in the mobile app.
        self.assertNotIn("action=class_save_sheet", self.js)
        self.assertNotIn("Mezmur.setMark(", self.js)



class MySQLRuntimeSafety(unittest.TestCase):
    """Migrations that only fail on a real server are the worst kind.

    Nothing in this repo can execute MySQL, so the two errors that a
    syntax check cannot catch are pinned as text instead.
    """

    def setUp(self):
        self.sql = read(SQL / "109_mezmur_class_attendance.sql")

    def test_repair_cannot_hit_error_1093(self):
        # MySQL refuses "UPDATE t ... WHERE x IN (SELECT ... FROM t)".
        repair = self.sql.split("PART 1 —")[1].split("PART 2 —")[0]
        update = repair.split("UPDATE `class_enrollments` ce")[1].split(";")[0]
        self.assertNotIn("FROM `class_enrollments`", update,
                         "self-referencing subquery in the repair UPDATE (error 1093)")
        # and the surviving row is materialised, with an explicit tie-break
        self.assertIn("CREATE TEMPORARY TABLE `tmp_109_keep`", repair)
        self.assertIn("MAX(`id`)", repair)

    def test_repair_survivor_is_deterministic(self):
        self.assertIn("PRIMARY KEY (`member_id`, `academic_year_id`)", self.sql)
        self.assertIn("k.`keep_id` <> ce.`id`", self.sql)

    def test_temp_table_is_dropped_before_and_after(self):
        repair = self.sql.split("PART 1 —")[1].split("PART 2 —")[0]
        self.assertEqual(repair.count("DROP TEMPORARY TABLE IF EXISTS `tmp_109_keep`"), 2,
                         "a re-run must start clean and finish clean")

    def test_key_guard_does_not_read_an_uncreated_column(self):
        # The class_key_lock guard must check the COLUMN's existence against
        # the column it creates — not against a key that depends on it.
        part = self.sql.split("2d.")[1].split("2e.")[0]
        self.assertIn("@col :=", part)
        self.assertNotIn("column_name = 'class_key_lock');\nSET @sql := IF(@has = 0", part)

    def test_no_column_is_referenced_before_it_is_created(self):
        order = [
            ("2a.", "class_id"),
            ("2b.", "is_unassigned"),
            ("2c.", "academic_year_id"),
        ]
        for marker, column in order:
            self.assertIn(column, self.sql.split(marker)[1].split(";")[0], marker)
        # class_key_lock is generated FROM class_id/is_unassigned, so it must
        # come after both.
        self.assertLess(self.sql.index("`is_unassigned`"), self.sql.index("class_key_lock"))



class NullableKeyHole(unittest.TestCase):
    """A NULLable column in a unique key constrains nothing.

    MySQL never compares NULLs, so a key containing a nullable column lets
    every row with NULL there duplicate freely. Both keys in sql/109 must
    therefore carry a generated, NON-NULL expression instead of the nullable
    source column — the difference between a rule and a decoration.
    """

    def setUp(self):
        self.sql = read(SQL / "109_mezmur_class_attendance.sql")

    def key_columns(self, name):
        body = self.sql.split(f"`{name}`")[1]
        cols = body[body.index("("):body.index(")") + 1]
        return [c.strip().strip("`") for c in cols.strip("()").split(",")]

    def test_enrolment_key_uses_the_generated_lock(self):
        cols = self.key_columns("uq_one_active_class_per_year")
        self.assertEqual(cols, ["member_id", "academic_year_id", "active_lock"])
        # active_lock is the generated column, so NULL is guaranteed only for
        # closed rows — which is exactly the partiality MySQL lacks.
        self.assertIn("IF(`status` = ''active'', 1, NULL)", self.sql)

    def test_packet_key_contains_no_nullable_column(self):
        cols = self.key_columns("uq_mezmur_packet_class")
        self.assertNotIn("class_id", cols,
                         "class_id is NULL for the Unassigned bucket — it would "
                         "let duplicate Unassigned packets through")
        self.assertNotIn("academic_year_id", cols,
                         "academic_year_id is nullable — same hole")
        self.assertIn("packet_key_val", cols)

    def test_packet_key_val_is_non_null_for_the_bucket(self):
        self.assertIn("GENERATED ALWAYS AS (IFNULL(`class_id`, 0)) STORED", self.sql)

    def test_bucket_discriminator_is_in_the_key(self):
        # class_id 0 and a real class id must not collide, and both must be
        # distinguishable from a legacy packet (class_key_lock NULL).
        cols = self.key_columns("uq_mezmur_packet_class")
        self.assertIn("is_unassigned", cols)
        self.assertIn("class_key_lock", cols)



class MobileTakerContract(unittest.TestCase):
    """The taker app is class-keyed, and the offline outbox stays compatible.

    The outbox's business key is (date, section) and that column is the F8
    data-loss surface: changing it would strand every packet queued by an older
    app. A class sheet therefore rides the same column under an opaque
    `class:<id>` bucket, which the drain parses in exactly one place.
    """

    def setUp(self):
        base = ROOT / "Mobile" / "wbws_flutter_app" / "lib"
        self.screen = read(base / "screens" / "mezmur" / "mezmur_attendance.dart")
        self.db = read(base / "services" / "local_db.dart")
        self.sync = read(base / "services" / "sync_service.dart")
        self.api = read(base / "services" / "api_service.dart")

    def test_screen_is_class_keyed(self):
        self.assertIn("getMezmurClasses()", self.screen)
        self.assertIn("getMezmurClassSheet(date, classId)", self.screen)
        self.assertIn("_selectedClassId", self.screen)
        # the section axis is gone, not merely unused
        for gone in ("_selectedSection", "getMezmurSheet(date, section:"):
            self.assertNotIn(gone, self.screen, gone)

    def test_unassigned_is_selectable_not_special_cased(self):
        # id 0 must travel through the same call as a real class, and the
        # picker must render it as a bucket with members, not as "no class".
        self.assertIn("is_unassigned", self.screen)
        self.assertIn("int? _selectedClassId", self.screen)
        self.assertIn("Nobody is unassigned", self.screen)

    def test_outbox_reuses_the_business_key_without_a_migration(self):
        self.assertIn("'class:$classId'", self.db)
        self.assertIn("mezmurClassBucketKey", self.db)
        # no schema bump: the version constant is untouched by this change
        self.assertIn("const localDatabaseSchemaVersion = 43;",
                      read(ROOT / "Mobile" / "wbws_flutter_app" / "lib" /
                           "services" / "local_schema_v34.dart"))

    def test_drain_routes_both_shapes(self):
        # A phone updating mid-day can hold a legacy packet beside a new one.
        self.assertIn("kMezmurClassBucketPrefix", self.sync)
        self.assertIn("_mezmurClassIdFromBucket", self.sync)
        self.assertIn("saveMezmurClassSheet", self.sync)
        self.assertIn("saveMezmurSheet(", self.sync)

    def test_no_academic_year_names_the_fix(self):
        self.assertIn("activate the current academic year", self.api + self.screen
                      + read(ROOT / "admin" / "backend" / "services" /
                             "MezmurClassService.php"))

    def test_sheet_cache_buckets_do_not_collide(self):
        # A legacy section cache and a class cache for the same day must not
        # overwrite each other; the class cache uses the opaque bucket key.
        self.assertIn("cacheMezmurClassSheet", self.db)
        self.assertIn("getCachedMezmurClassSheet", self.db)
        self.assertIn("'id': 2", self.db)  # separate picker-cache row



class MobilePickerCacheShape(unittest.TestCase):
    """The class picker lives in row 2 of a table built for row 1.

    This is the kind of defect a screenshot review never catches: the Dart
    compiled, the fake returned the list, and on a real device the INSERT
    would hit `CHECK (id = 1)` and throw — the class picker would vanish
    exactly when the phone was offline, which is when a cached picker
    matters. These tests keep the constraint and the row honest.
    """

    def setUp(self):
        self.db = read(ROOT / "Mobile" / "wbws_flutter_app" / "lib" /
                       "services" / "local_db.dart")

    def test_picker_table_admits_both_axes(self):
        # No `CHECK (id = 1)` may survive on the mezmur picker table.
        for m in re.finditer(r"CREATE TABLE(?: IF NOT EXISTS)? "
                             r"cached_mezmur_sections \((.*?)\n\s*\)",
                             self.db, re.S):
            body = m.group(1)
            self.assertIn("id IN (1, 2)", body, body)
            self.assertNotIn("CHECK (id = 1)", body, body)

    def test_existing_devices_are_repaired_on_open(self):
        # ALTER cannot drop a CHECK, so the repair must rebuild the table,
        # and it must run without a schema-version bump.
        self.assertIn("_relaxMezmurPickerCheck", self.db)
        self.assertIn("await _relaxMezmurPickerCheck(db);", self.db)
        repair = self.db[self.db.find("Future<void> _relaxMezmurPickerCheck("):]
        repair = repair[:repair.find("Future<bool> _tableExists(")]
        self.assertIn("RENAME TO cached_mezmur_sections_pre109", repair)
        self.assertIn("INSERT OR IGNORE INTO cached_mezmur_sections", repair)
        self.assertIn("DROP TABLE cached_mezmur_sections_pre109", repair)

    def test_v9_upgrade_survives_a_cache_without_section(self):
        # A v9 cache created without `section` made the carry-over SELECT
        # throw and aborted the migration; the shape must be probed first.
        branch = self.db[self.db.find("if (oldVersion < 10)"):]
        branch = branch[:branch.find("if (oldVersion < 11)")]
        self.assertIn("PRAGMA table_info(cached_mezmur_sheet)", branch)
        self.assertIn("oldColumns.contains('section')", branch)



class ReviewInboxIsClassKeyed(unittest.TestCase):
    """The department's review inbox after sql/109.

    This was the gap the taker-side conversion left: packets were WRITTEN with
    a class_id, but the inbox still listed and filtered them by `ms.section`.
    On a live install that is exactly what the department sees — a Submissions
    tab whose filter says "All sections" and whose rows show an age bucket for
    a sheet that was taken for Class 3. The write path being right is not the
    feature; the reader has to be right too.
    """

    def setUp(self):
        self.svc = read(ROOT / "admin" / "backend" / "services" /
                        "MezmurSubmissionService.php")
        self.api = read(ROOT / "admin" / "api_mezmur.php")
        self.js = read(ROOT / "frontend" / "js" / "mezmur.js")
        self.php = read(ROOT / "frontend" / "pages" / "mezmur_dept.php")

    def test_list_query_carries_the_class_axis(self):
        body = self.svc[self.svc.find("public static function listPackets"):]
        body = body[:body.find("public static function detail(")]
        self.assertIn("ms.class_id", body)
        self.assertIn("ms.is_unassigned", body)
        # The name has to come from the class table, not be re-derived here.
        self.assertIn("LEFT JOIN classes c ON c.id = ms.class_id", body)
        self.assertIn("c.class_name", body)

    def test_filter_accepts_a_class_and_the_bucket(self):
        body = self.svc[self.svc.find("public static function listPackets"):]
        body = body[:body.find("public static function detail(")]
        # class_id=0 is the client's spelling of Unassigned; it must not be
        # treated as "no filter" (the classic off-by-one that shows everything).
        self.assertIn("(int)$classId === 0", body)
        self.assertIn("ms.is_unassigned = 1", body)
        self.assertIn("ms.class_id = ? AND ms.is_unassigned = 0", body)
        # legacy packets stay findable by the section they were filed under
        self.assertIn("ms.section = ?", body)
        # and the API passes it through
        self.assertIn("'class_id' => isset($_GET['class_id'])", self.api)

    def test_every_packet_reports_an_unambiguous_axis(self):
        body = self.svc[self.svc.find("private static function presentRow"):]
        for field in ("'class_id'", "'is_unassigned'", "'is_legacy_section'",
                      "'display_label'", "'class_name'"):
            self.assertIn(field, body, field)
        # The three cases must be distinguishable, not collapsed into a name.
        label = self.svc[self.svc.find("private static function displayLabel"):]
        label = label[:label.find("private static function presentRow")]
        self.assertIn("LABEL_UNASSIGNED", label)
        self.assertIn("LABEL_LEGACY_EMPTY", label)
        # Never class_label: that spelling belongs to the class LIST response,
        # and two names for one idea is how endpoints drift apart.
        self.assertNotIn("'class_label'", self.svc)

    def test_detail_reads_marks_by_the_axis_the_packet_was_taken_on(self):
        body = self.svc[self.svc.find("public static function detail("):]
        body = body[:body.find("private static function")]
        self.assertIn("is_legacy_section", body)
        self.assertIn("rowsForClass", body)
        # A class packet must never be resolved through the section lookup.
        self.assertIn("? self::rows(", body)
        self.assertIn(": self::rowsForClass(", body)

    def test_unassigned_roster_is_scoped_to_the_packets_year(self):
        body = self.svc[self.svc.find("public static function rowsForClass"):]
        body = body[:body.find("private static function packetYear")]
        # "no active enrolment" is only meaningful against the packet's own
        # year; against "whichever year is current" it silently changes.
        self.assertIn("ce.academic_year_id = ?", body)
        self.assertIn("packetYear", body)
        # A member who has since moved keeps their mark on the review screen.
        self.assertIn("ce.status = 'active'", body)

    def test_console_shows_a_class_not_a_section(self):
        self.assertIn("id=\"mzSubClass\"", self.php)
        self.assertIn("<th>Class</th>", self.php)
        self.assertNotIn("id=\"mzSubSection\"", self.php)
        self.assertIn("All classes", self.php)
        # rows read the server's label so no two readers can disagree
        self.assertIn("p.display_label", self.js)
        self.assertIn("loadSubClassOptions", self.js)
        self.assertIn("&class_id=", self.js)
        self.assertNotIn("function loadSubSectionOptions", self.js)



if __name__ == "__main__":
    unittest.main()
