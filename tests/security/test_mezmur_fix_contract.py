"""Regression contract for the sql/109 class-attendance fix batch (BUG-1..7).

Static structure tests, same style as the rest of tests/security: every fix
in the reported issue list is pinned by the exact source shape it must keep,
so a future refactor cannot silently reopen the hole. Run with:

    python3 -m pytest tests/security/test_mezmur_fix_contract.py -q
"""
from pathlib import Path
import re
import unittest

ROOT = Path(__file__).resolve().parents[2]

SVC = (ROOT / 'admin/backend/services/MezmurSubmissionService.php').read_text(encoding='utf-8')
CLASS_SVC = (ROOT / 'admin/backend/services/MezmurClassService.php').read_text(encoding='utf-8')
ATT_SVC = (ROOT / 'admin/backend/services/MezmurAttendanceService.php').read_text(encoding='utf-8')
RECON = (ROOT / 'admin/backend/services/MezmurSchemaReconciler.php').read_text(encoding='utf-8')
NOTIF = (ROOT / 'admin/backend/services/NotificationCenterService.php').read_text(encoding='utf-8')
ROUTES = (ROOT / 'api/v1/routes/mezmur.php').read_text(encoding='utf-8')
WEB_API = (ROOT / 'admin/api_mezmur.php').read_text(encoding='utf-8')
INBOX_VM = (ROOT / 'Mobile/wbws_flutter_app/lib/services/inbox_view_model.dart').read_text(encoding='utf-8')
NOTIF_SCREEN = (ROOT / 'Mobile/wbws_flutter_app/lib/screens/notifications/notification_center_screen.dart').read_text(encoding='utf-8')
ATT_SCREEN = (ROOT / 'Mobile/wbws_flutter_app/lib/screens/mezmur/mezmur_attendance.dart').read_text(encoding='utf-8')
API_DART = (ROOT / 'Mobile/wbws_flutter_app/lib/services/api_service.dart').read_text(encoding='utf-8')

LOCK_MSG = 'This attendance is already submitted. Only administrators can change it.'


class Bug1RecalcPacketAware(unittest.TestCase):
    """BUG-1: approval-time recalculation used the SECTION branch."""

    def test_signature_takes_the_packet(self):
        self.assertRegex(
            SVC,
            r'function recalculateAttendanceWarnings\(\s*\\mysqli\s+\$conn,\s*'
            r'string\s+\$date,\s*string\s+\$section,\s*\?int\s+\$actorId,\s*'
            r'\?array\s+\$packet\s*=\s*null')

    def test_review_packet_passes_its_packet(self):
        # reviewPacket must hand its OWN row (class_id/is_unassigned) to the
        # recalculation; re-walking the section lookup with the class LABEL
        # would match no marks and silently skip the recalculation.
        self.assertRegex(
            SVC,
            r'recalculateAttendanceWarnings\([^;]*\$packet\s*\)')

    def test_records_dispatches_on_class_key(self):
        # packetRecords must branch on class_key_lock and the class branch
        # must resolve members through the packet year's enrolments.
        m = re.search(r'function packetRecords\(.*?\n    \}', SVC, re.S)
        self.assertIsNotNone(m, 'packetRecords() must exist')
        # Dispatches on the packet's class key, then to rowsForClass().
        self.assertIn('is_unassigned', m.group(0))
        self.assertIn('rowsForClass(', m.group(0))
        self.assertRegex(
            SVC,
            r'IN\s*\(\s*SELECT\s+ce\.member_id\s+FROM\s+class_enrollments\s+ce')
        self.assertIn('ce.academic_year_id = ?', SVC)
        self.assertIn("ce.status = 'active'", SVC)  # unassigned branch unchanged

    def test_rows_for_class_year_resolution(self):
        m = re.search(r'function rowsForClass\(.*?\n    \}', SVC, re.S)
        self.assertIsNotNone(m)
        self.assertIn('packetYear', m.group(0))


class Bug2ClassIdOnNotifications(unittest.TestCase):
    """BUG-2: class_id on review notifications (0 vs absent)."""

    def test_notify_payload_includes_packet_class_key(self):
        self.assertIn('self::packetClassKey($packet)', SVC)
        self.assertRegex(SVC, r'function packetClassKey\(')

    def test_center_keeps_absence_distinct_from_zero(self):
        # Presence-based: key present -> int (incl. 0 = Unassigned),
        # key absent -> null (legacy payload).
        self.assertIn(
            "array_key_exists('class_id', $data) ? (int)$data['class_id'] : null",
            NOTIF)
        self.assertNotIn("'class_id' => (int)($data['class_id'] ?? 0)", NOTIF)

    def test_mobile_distinguishes_the_two(self):
        self.assertIn("'hasClassId': rawClass != null", INBOX_VM)
        # Navigation prefers the id when present (0 = Unassigned exactly).
        self.assertIn("sheet['hasClassId'] == true", NOTIF_SCREEN)
        self.assertIn("'${sheet['classId']}'", NOTIF_SCREEN)


class Bug3YearDiagnosticNeverEchoed(unittest.TestCase):
    """BUG-3: MezmurClassYearUnavailable must never reach the client raw."""

    def test_routes_choke_point_special_cases_year_faults(self):
        m = re.search(
            r'function mezmurDomainReject\(.*?\n    \}', ROUTES, re.S)
        self.assertIsNotNone(m)
        body = m.group(0)
        self.assertIn('instanceof \\App\\Services\\MezmurClassYearUnavailable', body)
        self.assertIn('getDiagnostic()', body)   # logged only
        self.assertIn('clientMessage()', body)   # echoed
        self.assertIn('getReason()', body)       # machine code

    def test_web_choke_point_special_cases_year_faults(self):
        m = re.search(
            r'function mezmur_domain_error\(.*?\n\}', WEB_API, re.S)
        self.assertIsNotNone(m)
        body = m.group(0)
        self.assertIn('instanceof \\App\\Services\\MezmurClassYearUnavailable', body)
        self.assertIn('getDiagnostic()', body)
        self.assertIn('clientMessage()', body)
        self.assertIn('getReason()', body)

    def test_web_file_end_routes_through_the_helper(self):
        # The file-end DomainException catch must not echo getMessage()
        # inline — it goes through the helper that special-cases year
        # faults while keeping the exact response shape.
        m = re.search(
            r"\} catch \(\\DomainException \$e\) \{\n(.*?)\n\} catch \(\\Throwable",
            WEB_API, re.S)
        self.assertIsNotNone(m)
        self.assertIn('mezmur_domain_error($e);', m.group(1))
        self.assertNotIn('$e->getMessage()', m.group(1))


class Bug4CrossAxisLock(unittest.TestCase):
    """BUG-4: locked packets on one axis must lock the shared marks table."""

    def test_lock_helpers_exist_and_split_the_axes(self):
        for name in ('classLockedForDate', 'sectionLockedForDate', 'dateLocked'):
            self.assertRegex(SVC, rf'function {name}\(')
        # class_key_lock = 1 -> class axis; IS NULL -> legacy section axis.
        self.assertRegex(
            SVC,
            re.compile(
                r"classLockedForDate.*?class_key_lock = 1"
                r".*?status IN \('submitted','approved','rejected'\)",
                re.S))
        self.assertRegex(
            SVC,
            re.compile(
                r"sectionLockedForDate.*?class_key_lock IS NULL"
                r".*?status IN \('submitted','approved','rejected'\)",
                re.S))

    def test_taker_checks_carry_the_other_axis(self):
        m = re.search(r'function takerMayWrite\(.*?\n    \}', SVC, re.S)
        self.assertIn('classLockedForDate', m.group(0))
        m = re.search(r'function classTakerMayWrite\(.*?\n    \}', SVC, re.S)
        self.assertIn('sectionLockedForDate', m.group(0))
        # staffCanOverride still short-circuits before both.
        for fn in ('takerMayWrite', 'classTakerMayWrite'):
            m = re.search(rf'function {fn}\(.*?\n    \}}', SVC, re.S)
            self.assertLess(m.group(0).index('staffCanOverride'),
                            m.group(0).index('LockedForDate'))

    def test_both_upserts_refuse_cross_axis_writes(self):
        # Force-gated: admins keep their write-through.
        m = re.search(r'function upsertClassPacket\(.*?\n    \}', SVC, re.S)
        self.assertIn("empty($opts['force']) && self::sectionLockedForDate", m.group(0))
        self.assertIn(LOCK_MSG, m.group(0))
        m = re.search(r'    public static function upsert\(.*?\n    \}', SVC, re.S)
        self.assertIn("empty($opts['force']) && self::classLockedForDate", m.group(0))
        self.assertIn(LOCK_MSG, m.group(0))

    def test_legacy_lookup_never_matches_class_rows(self):
        self.assertRegex(
            SVC,
            r"SELECT id FROM mezmur_submissions\s+WHERE attendance_date = \? "
            r"AND \(section = \? OR section = \?\)\s+AND class_key_lock IS NULL")

    def test_fetch_flags_include_the_other_axis(self):
        # Read-side: the sheet the taker opens is read-only when the OTHER
        # axis locked the date (admins excepted).
        m = re.search(r'function fetchClassSheet\(.*?\n    \}', ATT_SVC, re.S)
        self.assertIn('sectionLockedForDate($conn, $date)', m.group(0))
        self.assertIn('staffCanOverride', m.group(0))
        m = re.search(r'function fetchSectionSheet\(.*?\n    \}', ATT_SVC, re.S)
        self.assertIn('classLockedForDate($conn, $date)', m.group(0))
        self.assertIn('staffCanOverride', m.group(0))

    def test_save_paths_fast_fail_before_writes(self):
        # Mobile route + web API all refuse BEFORE marks are written.
        self.assertIn('dateLocked($conn, $date)', ROUTES)
        self.assertIn('dateLocked($conn, $date)', WEB_API)
        self.assertEqual(ROUTES.count('dateLocked($conn, $date)'), 1)
        self.assertEqual(WEB_API.count('dateLocked($conn, $date)'), 1)
        self.assertIn('classTakerMayWrite', WEB_API)   # class_save_sheet
        self.assertIn('takerMayWrite', WEB_API)        # save_sheet section branch

    def test_force_stays_web_only(self):
        # Least-privilege contract kept from 2026-08-28: lock overrides
        # live on the web console ONLY. Mobile (taker-side) never carries
        # a force escape — its guards refuse BOTH axes for everyone.
        self.assertNotIn("'force'", ROUTES)
        self.assertIn("'force'         => in_array($mezmurRole, ['super_admin', 'school_admin'], true)",
                      WEB_API)

    def test_rate_limit_runs_before_idempotency(self):
        # A 429 must not leave a reservation behind (OBS-10).
        swapped = ("if (isApiRateLimited('mezmur_sheet_save', 30)) {\n"
                   "            err('Too many sheet saves. Please wait a moment.', 429);\n"
                   "        }\n"
                   "        apiIdempotencyBegin(")
        self.assertEqual(ROUTES.count(swapped), 2,
                         'both save paths must rate-limit first')

    def test_get_submissions_forwards_class_filter(self):
        self.assertIn("'class_id' => (string)($_GET['class_id'] ?? '')", ROUTES)


class Bug5UpsertErrorsAreHonest(unittest.TestCase):
    """BUG-5: raw duplicate-key failures / silent success."""

    def test_duplicate_key_helper_exists(self):
        self.assertRegex(SVC, r'function isDuplicateKeyValue\(')

    def test_class_insert_race_maps_to_friendly_sentence(self):
        m = re.search(r'function upsertClassPacket\(.*?\n    \}', SVC, re.S)
        body = m.group(0)
        self.assertIn('isDuplicateKeyValue($e)', body)
        self.assertIn('in progress. Please try again.', body)
        # UPDATE execute() failure must not be reported as success.
        self.assertIn('Could not save the attendance packet. Please try again.', body)

    def test_legacy_insert_race_maps_to_friendly_sentence(self):
        m = re.search(r'    public static function upsert\(.*?\n    \}', SVC, re.S)
        body = m.group(0)
        self.assertIn('isDuplicateKeyValue($e)', body)
        self.assertIn('in progress. Please try again.', body)
        self.assertIn('Could not save the attendance packet. Please try again.', body)

    def test_label_collision_is_refused_with_a_sentence(self):
        m = re.search(r'function upsertClassPacket\(.*?\n    \}', SVC, re.S)
        body = m.group(0)
        self.assertIn('MemberCategory::sections()', body)
        self.assertIn('collides with a section label', body)
        # Friendly pre-check before the INSERT (same-label packet today).
        self.assertIn('already exists on this date', body)

    def test_audit_call_counts_unchanged(self):
        # 4 call sites (2 class + 2 legacy) + 1 definition — the audit
        # trail must not gain or lose writers.
        self.assertEqual(SVC.count('self::auditPacket('), 4)
        self.assertEqual(SVC.count('private static function auditPacket('), 1)

    def test_class_review_bind_types_match_parameters(self):
        # 5 binds ($date, $yearId, $isUnassigned, $classParam, $classParam).
        self.assertEqual(SVC.count("bind_param('siiii', $date, $yearId, $isUnassigned, $classParam, $classParam)"), 3)


class Bug6ReconcilerParity(unittest.TestCase):
    """BUG-6: schema drift report must know sql/109."""

    def test_columns_know_the_packet_and_enrolment_columns(self):
        for col in ('class_id', 'is_unassigned', 'academic_year_id',
                    'class_key_lock', 'packet_key_val'):
            self.assertIn(f"'{col}'", RECON, col)
        self.assertIn("'active_lock'", RECON)
        # Generated definitions mirror sql/109 byte-for-byte in shape.
        self.assertIn('GENERATED ALWAYS AS (IF(`class_id` IS NULL AND `is_unassigned` = 0, NULL, 1)) VIRTUAL', RECON)
        self.assertIn('GENERATED ALWAYS AS (IFNULL(`class_id`, 0)) STORED', RECON)
        self.assertIn("GENERATED ALWAYS AS (IF(`status` = 'active', 1, NULL)) VIRTUAL", RECON)

    def test_indexes_list_the_three_sql109_keys(self):
        for key in ('uq_mezmur_packet_class', 'idx_mezmur_packet_class_date',
                    'uq_one_active_class_per_year'):
            self.assertIn(f"'{key}'", RECON, key)

    def test_apply_repairs_then_creates_the_one_active_key(self):
        # Production data: duplicate active enrolments are repaired with
        # 109's owner-approved keep-newest rule BEFORE the unique key.
        self.assertIn('SHOW INDEX FROM class_enrollments', RECON)
        self.assertIn('tmp_mz109_keep', RECON)
        self.assertIn("ce.`status` = 'transferred'", RECON)
        self.assertIn('uq_one_active_class_per_year', RECON)
        # Both class-packet keys are guarded with SHOW INDEX first.
        self.assertIn("SHOW INDEX FROM mezmur_submissions WHERE Key_name = 'uq_mezmur_packet_class'", RECON)
        self.assertIn("SHOW INDEX FROM mezmur_submissions WHERE Key_name = 'idx_mezmur_packet_class_date'", RECON)


class Bug7BackdatedSheets(unittest.TestCase):
    """BUG-7: roster moves vanish from historical sheets."""

    def test_former_roster_is_year_scoped_and_flagged(self):
        m = re.search(r'function formerRoster\(.*?\n    \}', CLASS_SVC, re.S)
        self.assertIsNotNone(m, 'formerRoster() must exist')
        body = m.group(0)
        self.assertIn('JOIN class_enrollments ce', body)
        self.assertIn('ce.academic_year_id = ?', body)
        self.assertIn('ce.class_id = ?', body)
        self.assertIn("$row['outside_roster'] = true;", body)

    def test_fetch_class_sheet_appends_former_members(self):
        m = re.search(r'function fetchClassSheet\(.*?\n    \}', ATT_SVC, re.S)
        body = m.group(0)
        self.assertIn('formerRoster(', body)
        # Only members actually marked that day are appended (the flag
        # itself is set by formerRoster()).
        self.assertIn('if ($mark === null)', body)

    def test_write_roster_unchanged(self):
        # saveClassSheet keeps the ACTIVE roster as the write roster —
        # two sheets must never fight over one mark.
        m = re.search(r'function saveClassSheet\(.*?\n    \}', ATT_SVC, re.S)
        body = m.group(0)
        # The write roster is the live ACTIVE roster, re-read from the
        # service — no historical rows, no roster bypass.
        self.assertIn('MezmurClassService::roster(', body)
        self.assertIn('not on this class roster', body)
        self.assertNotIn('formerRoster', body)

    def test_mobile_rows_are_read_only_and_never_saved(self):
        self.assertIn("m['outside_roster'] != true", ATT_SCREEN)   # _records filter
        self.assertIn("m['outside_roster'] == true", ATT_SCREEN)   # QR + readOnly
        self.assertIn('readOnly = _locked || m[\'outside_roster\'] == true', ATT_SCREEN)
        self.assertIn('enabled: !readOnly', ATT_SCREEN)

    def test_mobile_cache_preserves_the_flag(self):
        # _applySheet copies the whole server row — outside_roster rides
        # along into cache and pending merges untouched.
        self.assertIn('final row = Map<String, dynamic>.from(m);', ATT_SCREEN)


class ObsFollowUps(unittest.TestCase):
    """Observations accepted into the fix batch."""

    def test_review_query_can_scope_to_one_class(self):
        self.assertIn("params['class_id'] = '$classId'", API_DART)
        self.assertIn('int? classId', API_DART)

    def test_reader_class_status_still_isolated(self):
        # listPackets' section filter stays the legacy axis.
        self.assertIn("'ms.section = ? AND ms.class_key_lock IS NULL'", SVC)


if __name__ == '__main__':
    unittest.main()
