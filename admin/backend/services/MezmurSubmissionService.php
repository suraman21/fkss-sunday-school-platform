<?php
/**
 * ════════════════════════════════════════════════════════════
 * MezmurSubmissionService — submission packets for mezmur
 * attendance (መዝሙር ክፍል). Exact workflow clone of
 * SubmissionService (teachers → education), scoped by
 * (attendance_date, section) instead of (class, date):
 *
 *   taker app → save/submit packet → mezmur dept reviews
 *   (approve / reject / return-with-note) → taker edits &
 *   resubmits.
 *
 * Status vocabulary mirrors grade_submissions exactly:
 *   draft / incomplete / submitted / approved / rejected /
 *   revision_needed.
 *
 * All methods take an open \mysqli and use prepared statements;
 * exceptions never leak internals (callers translate).
 * ════════════════════════════════════════════════════════════
 */

namespace App\Services;

require_once __DIR__ . '/ReviewTransitionPolicy.php';

// MZ-1: review decisions are audited after the packet UPDATE commits; on
// the mobile path this class was never loaded, so the audit call threw
// "Class not found" AFTER the state change (failed request, mutated row,
// no trail). The service declares its own dependency — see
// MezmurHymnService for the same hardening.
require_once __DIR__ . '/SecurityAuditService.php';
require_once __DIR__ . '/MemberCategory.php';
require_once __DIR__ . '/AttendanceSubmissionEventService.php';
// sql/109: class-keyed packets. The section readers above stay for the
// legacy section-era history; the class readers below need this resolver.
require_once __DIR__ . '/MezmurClassService.php';

final class MezmurSubmissionService
{
    public const STATUS_INCOMPLETE = 'incomplete';
    public const STATUS_SUBMITTED = 'submitted';
    public const STATUS_APPROVED = 'approved';
    public const STATUS_REJECTED = 'rejected';
    public const STATUS_REVISION = 'revision_needed';
    public const STATUS_DRAFT = 'draft';

    /** Mezmur dept + admins review/override (edu_dept analogue). */
    private const REVIEW_ROLES = ['mezmur_dept', 'school_admin', 'super_admin'];

    /**
     * Least privilege (audit 2026-08-28): REVIEWING a packet stays open
     * to the whole department, but OVERRIDING a locked packet (writing
     * through an approved/rejected state) is an admin power only — the
     * lock is what makes maker-checker meaningful.
     */
    private const WRITE_OVERRIDE_ROLES = ['school_admin', 'super_admin'];

    private const SECTION_MAX = 80;

    public static function normalizeStatus(?string $status): string
    {
        $status = strtolower(trim((string)$status));
        $ok = [
            self::STATUS_INCOMPLETE,
            self::STATUS_SUBMITTED,
            self::STATUS_APPROVED,
            self::STATUS_REJECTED,
            self::STATUS_REVISION,
            self::STATUS_DRAFT,
        ];
        return in_array($status, $ok, true) ? $status : self::STATUS_INCOMPLETE;
    }

    /** draft / incomplete / needs-revision can be changed by the taker. */
    public static function statusIsOpen(?string $status): bool
    {
        $status = self::normalizeStatus($status);
        return in_array($status, [self::STATUS_DRAFT, self::STATUS_INCOMPLETE, self::STATUS_REVISION], true)
            || $status === '';
    }

    public static function staffCanOverride(array $auth): bool
    {
        $role = (string)($auth['rol'] ?? $auth['role'] ?? '');
        return in_array($role, self::WRITE_OVERRIDE_ROLES, true);
    }

    public static function canReview(array $auth): bool
    {
        // Reviewing (approve / return / reject a packet) is a department
        // capability — REVIEW_ROLES includes mezmur_dept. This is NOT the
        // same as staffCanOverride(), which stays admin-only and only
        // governs re-editing sheets that are already locked.
        // (Fixed 2026-08-28: previously delegated to staffCanOverride,
        // which locked mezmur_dept out of its own review inbox.)
        $role = (string)($auth['rol'] ?? $auth['role'] ?? '');
        return in_array($role, self::REVIEW_ROLES, true);
    }

    public static function isLockedForTaker(?string $status, array $auth): bool
    {
        if (self::staffCanOverride($auth)) {
            return false;
        }
        return $status !== null && $status !== '' && !self::statusIsOpen($status);
    }

    public static function statusLabel(string $status): string
    {
        switch (self::normalizeStatus($status)) {
            case self::STATUS_INCOMPLETE:
            case self::STATUS_DRAFT:
                return 'Incomplete';
            case self::STATUS_SUBMITTED:
                return 'Complete';
            case self::STATUS_APPROVED:
                return 'Approved';
            case self::STATUS_REJECTED:
                return 'Rejected';
            case self::STATUS_REVISION:
                return 'Needs revision';
            default:
                return $status;
        }
    }

    public static function validateSection(string $section): string
    {
        $section = trim($section);
        if ($section === '' || mb_strlen($section) > self::SECTION_MAX) {
            throw new \DomainException('A valid section is required.');
        }
        return $section;
    }

    private static function validDate(string $date): bool
    {
        if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $date)) {
            return false;
        }
        // Calendar-real dates only (rejects 2026-02-31, 9999-99-99...).
        [$y, $m, $d] = array_map('intval', explode('-', $date));
        return checkdate($m, $d, $y);
    }

    /** Immutable module trail for packet lifecycle (draft/submit/lock overrides). */
    private static function auditPacket(\mysqli $conn, string $date, string $section, int $takerId, string $status, int $count): void
    {
        try {
            $details = mb_substr("section=$section status=$status marked=$count", 0, 500);
            $stmt = $conn->prepare("INSERT INTO mezmur_attendance_audit (session_id, actor_id, action, details) VALUES (?,?,?,?)");
            if (!$stmt) {
                return;
            }
            $sessionId = null;
            $action = 'packet_upsert';
            $stmt->bind_param('iiss', $sessionId, $takerId, $action, $details);
            $stmt->execute();
            $stmt->close();
        } catch (\Throwable $e) {
            error_log('[mezmur-audit] ' . $e->getMessage());
        }
    }

    // ── class-keyed packets (sql/109) ───────────────────────────
    //
    // Mezmur attendance moved from SECTION to CLASS. The packet key is now
    //   (attendance_date, academic_year_id, class_id, is_unassigned)
    // with class_id = NULL + is_unassigned = 1 for the virtual Unassigned
    // bucket. The section methods above stay: they still read the legacy
    // section-era packets, which are never rewritten and remain reviewable
    // as a separate "Section history (legacy)" view.
    //
    // Every class-keyed reader filters on `class_key_lock = 1`, the generated
    // column added by sql/109, so legacy packets (NULL class_id, is_unassigned
    // = 0) can never be confused with an Unassigned packet.

    /**
     * Status of one (date, year, class) packet. $classId = 0 is the
     * Unassigned bucket. Null when no packet exists.
     */
    public static function classPacketStatus(\mysqli $conn, string $date, int $classId, int $yearId): ?string
    {
        if (!self::validDate($date) || $yearId <= 0 || $classId < 0) {
            return null;
        }
        $isUnassigned = $classId === MezmurClassService::UNASSIGNED_ID ? 1 : 0;
        $classParam = $classId > 0 ? $classId : null;
        try {
            $stmt = $conn->prepare(
                "SELECT status FROM mezmur_submissions
                  WHERE attendance_date = ?
                    AND academic_year_id = ?
                    AND class_key_lock = 1
                    AND is_unassigned = ?
                    AND ((? IS NULL AND class_id IS NULL) OR class_id = ?)
                  ORDER BY id DESC LIMIT 1"
            );
            if (!$stmt) {
                return null;
            }
            $stmt->bind_param('siiii', $date, $yearId, $isUnassigned, $classParam, $classParam);
            $stmt->execute();
            $row = $stmt->get_result()->fetch_assoc();
            $stmt->close();
            return $row ? self::normalizeStatus($row['status'] ?? '') : null;
        } catch (\Throwable $e) {
            // Migration not run yet, or an unready table: no packet, never 500.
            return null;
        }
    }

    /** True when any mark exists for this class on this date. */
    public static function classPacketHasRows(\mysqli $conn, string $date, int $classId, ?string $onDate = null): bool
    {
        if (!self::validDate($date)) {
            return false;
        }
        try {
            $rows = MezmurClassService::roster($conn, $classId, $onDate ?? $date);
            if ($rows === []) {
                return false;
            }
            $ids = array_map(static fn($r) => (int)$r['id'], $rows);
            $marks = MezmurClassService::marksForMembers($conn, $date, $ids);
            return $marks !== [];
        } catch (\Throwable $e) {
            return false;
        }
    }


    /**
     * Status, or "submitted" for class sheets that have marks but no packet
     * yet (mirrors resolvedStatus()'s legacy tolerance).
     */
    public static function classResolvedStatus(\mysqli $conn, string $date, int $classId, int $yearId): ?string
    {
        $status = self::classPacketStatus($conn, $date, $classId, $yearId);
        if ($status !== null) {
            return $status;
        }
        return self::classPacketHasRows($conn, $date, $classId) ? self::STATUS_SUBMITTED : null;
    }

    /** Reviewer feedback for a class-keyed packet, only while revision_needed. */
    public static function classReview(\mysqli $conn, string $date, int $classId, int $yearId): ?array
    {
        if (!self::validDate($date) || $yearId <= 0) {
            return null;
        }
        $isUnassigned = $classId === MezmurClassService::UNASSIGNED_ID ? 1 : 0;
        $classParam = $classId > 0 ? $classId : null;
        try {
            $stmt = $conn->prepare(
                "SELECT ms.review_notes, ms.reviewed_at, COALESCE(u.full_name, '') AS reviewer_name
                   FROM mezmur_submissions ms
                   LEFT JOIN users u ON ms.reviewed_by = u.id
                  WHERE ms.attendance_date = ?
                    AND ms.academic_year_id = ?
                    AND ms.class_key_lock = 1
                    AND ms.is_unassigned = ?
                    AND ((? IS NULL AND ms.class_id IS NULL) OR ms.class_id = ?)
                    AND ms.status = 'revision_needed'
                  ORDER BY ms.id DESC LIMIT 1"
            );
            if (!$stmt) {
                return null;
            }
            $stmt->bind_param('siiii', $date, $yearId, $isUnassigned, $classParam, $classParam);
            $stmt->execute();
            $row = $stmt->get_result()->fetch_assoc();
            $stmt->close();
            if (!$row) {
                return null;
            }
        } catch (\Throwable $e) {
            return null;
        }
        return [
            'review_notes'  => (string)($row['review_notes'] ?? ''),
            'reviewed_at'   => (string)($row['reviewed_at'] ?? ''),
            'reviewer_name' => (string)($row['reviewer_name'] ?? ''),
        ];
    }

    /**
     * A LOCKED (submitted/approved/rejected) CLASS packet exists for this
     * date (BUG-4): the section axis must not write into a date the class
     * workflow has already handed to review — the two axes share one marks
     * table, and a section complete-save deletes by section expression.
     */
    public static function classLockedForDate(\mysqli $conn, string $date): bool
    {
        if (!self::validDate($date)) {
            return false;
        }
        try {
            $stmt = $conn->prepare(
                "SELECT 1 FROM mezmur_submissions
                  WHERE attendance_date = ? AND class_key_lock = 1
                    AND status IN ('submitted','approved','rejected')
                  LIMIT 1"
            );
            if (!$stmt) {
                return false;
            }
            $stmt->bind_param('s', $date);
            $stmt->execute();
            $has = (bool)$stmt->get_result()->fetch_assoc();
            $stmt->close();
            return $has;
        } catch (\Throwable $e) {
            // sql/109 not applied yet -> no class packets can exist.
            return false;
        }
    }

    /**
     * A LOCKED LEGACY section packet exists for this date (BUG-4): the
     * class axis must not silently rewrite marks a reviewer already
     * decided, unless an admin writes through with force.
     */
    public static function sectionLockedForDate(\mysqli $conn, string $date): bool
    {
        if (!self::validDate($date)) {
            return false;
        }
        try {
            $stmt = $conn->prepare(
                "SELECT 1 FROM mezmur_submissions
                  WHERE attendance_date = ? AND class_key_lock IS NULL
                    AND status IN ('submitted','approved','rejected')
                  LIMIT 1"
            );
            if (!$stmt) {
                return false;
            }
            $stmt->bind_param('s', $date);
            $stmt->execute();
            $has = (bool)$stmt->get_result()->fetch_assoc();
            $stmt->close();
            return $has;
        } catch (\Throwable $e) {
            return false;
        }
    }

    /** Either axis locked for this date — guards the legacy whole-day save. */
    public static function dateLocked(\mysqli $conn, string $date): bool
    {
        return self::classLockedForDate($conn, $date)
            || self::sectionLockedForDate($conn, $date);
    }

    /** May this actor still write this class packet? */
    public static function classTakerMayWrite(\mysqli $conn, array $auth, string $date, int $classId, int $yearId): bool
    {
        if (self::staffCanOverride($auth)) {
            return true;
        }
        $status = self::classResolvedStatus($conn, $date, $classId, $yearId);
        if ($status !== null && !self::statusIsOpen($status)) {
            return false;
        }
        // Cross-axis guard: a locked LEGACY packet for this date locks the
        // whole date against class writes too (same marks table).
        return !self::sectionLockedForDate($conn, $date);
    }

    /**
     * Create or update one (date, year, class) packet.
     *
     * Mirrors upsert() exactly — same lock guard, same stale-review clearing
     * on entering the queue, same re-assert inside the UPDATE — but keyed by
     * class instead of section. Both keys are handled separately for the same
     * reason: a section-era packet must not be silently converted into a class
     * packet, because its members were grouped by an axis that no longer
     * exists.
     *
     * @param array{taker_id:int,date:string,class_id:int,year_id:int,status:string,
     *              member_count?:int,present?:int,late?:int,absent?:int,excused?:int,
     *              client_op_id?:?string,force?:bool,channel?:string} $opts
     * @return array{ok:bool,id:int,status:string,message:string}
     */
    public static function upsertClassPacket(\mysqli $conn, array $opts): array
    {
        $takerId = (int)($opts['taker_id'] ?? 0);
        $date    = trim((string)($opts['date'] ?? ''));
        $yearId  = (int)($opts['year_id'] ?? 0);
        $classId = (int)($opts['class_id'] ?? 0);
        $status  = self::normalizeStatus($opts['status'] ?? self::STATUS_INCOMPLETE);
        if ($status === self::STATUS_DRAFT) {
            $status = self::STATUS_INCOMPLETE;
        }
        $isUnassigned = $classId === MezmurClassService::UNASSIGNED_ID ? 1 : 0;
        $count   = max(0, min(1000000, (int)($opts['member_count'] ?? 0)));
        $present = max(0, min(1000000, (int)($opts['present'] ?? 0)));
        $late    = max(0, min(1000000, (int)($opts['late'] ?? 0)));
        $absent  = max(0, min(1000000, (int)($opts['absent'] ?? 0)));
        $excused = max(0, min(1000000, (int)($opts['excused'] ?? 0)));
        $opId    = isset($opts['client_op_id']) ? mb_substr((string)$opts['client_op_id'], 0, 64) : null;
        if ($opId === '') {
            $opId = null;
        }

        if ($takerId <= 0 || !self::validDate($date) || $yearId <= 0 || $classId < 0) {
            return ['ok' => false, 'id' => 0, 'status' => $status,
                    'message' => 'Class, year, taker and date are required.'];
        }

        $ident = MezmurClassService::identity($conn, $classId);
        if ($ident === null) {
            return ['ok' => false, 'id' => 0, 'status' => $status,
                    'message' => 'That class does not exist or is no longer active.'];
        }
        $sectionLabel = $ident['is_unassigned'] ? MezmurClassService::unassignedLabel() : (string)$ident['class_name'];
        $classParam = $classId > 0 ? $classId : null;

        // The class LABEL is stored in the legacy `section` column, which
        // still carries UNIQUE (attendance_date, section) from sql/024. A
        // class named exactly like a section would silently fight the
        // section workflow for every date — refuse with a sentence instead.
        if (!$isUnassigned) {
            foreach (MemberCategory::sections() as $meta) {
                if ($sectionLabel === (string)($meta['am'] ?? '')) {
                    return ['ok' => false, 'id' => 0, 'status' => $status,
                            'message' => 'The class name "' . $sectionLabel . '" collides with a section label used by legacy sheets. Rename the class first.'];
                }
            }
        }

        // Cross-axis guard (BUG-4): a LOCKED legacy section packet owns
        // this date; writing a class packet on top would rewrite marks a
        // reviewer already decided. Admins write through with force.
        if (empty($opts['force']) && self::sectionLockedForDate($conn, $date)) {
            return ['ok' => false, 'id' => 0, 'status' => $status,
                    'message' => 'This attendance is already submitted. Only administrators can change it.'];
        }

        $existingId = 0;
        $curStatus = '';
        try {
            $stmt = $conn->prepare(
                "SELECT id, status FROM mezmur_submissions
                  WHERE attendance_date = ?
                    AND academic_year_id = ?
                    AND class_key_lock = 1
                    AND is_unassigned = ?
                    AND ((? IS NULL AND class_id IS NULL) OR class_id = ?)
                  ORDER BY id DESC LIMIT 1"
            );
            if ($stmt) {
                $stmt->bind_param('siiii', $date, $yearId, $isUnassigned, $classParam, $classParam);
                $stmt->execute();
                $row = $stmt->get_result()->fetch_assoc();
                $stmt->close();
                $existingId = (int)($row['id'] ?? 0);
                $curStatus  = (string)($row['status'] ?? '');
            }
        } catch (\Throwable $e) {
            return ['ok' => false, 'id' => 0, 'status' => $status,
                    'message' => 'The submission tables are not ready on this server. '
                               . 'Ask the administrator to run sql/024_mezmur_submissions.sql and sql/109_mezmur_class_attendance.sql.'];
        }

        $submittedAt = $status === self::STATUS_SUBMITTED ? date('Y-m-d H:i:s') : null;

        if ($existingId > 0) {
            if (!self::statusIsOpen($curStatus) && empty($opts['force'])) {
                return ['ok' => false, 'id' => $existingId, 'status' => self::normalizeStatus($curStatus),
                        'message' => 'This attendance is already submitted. Only administrators can change it.'];
            }
            // Same rule as upsert(): clear the PREVIOUS review decision when the
            // packet re-enters the queue, or the reviewer's stale note reappears
            // on a fresh submission and the inbox cannot tell them apart.
            $entersReviewQueue = $status === self::STATUS_SUBMITTED
                && self::normalizeStatus($curStatus) !== self::STATUS_SUBMITTED;
            $clearReviewSql = $entersReviewQueue
                ? ', review_notes = NULL, reviewed_by = NULL, reviewed_at = NULL'
                : '';
            // Re-assert the precondition in the write itself: the SELECT above is
            // a plain read, so a reviewer could decide the packet in between.
            $lockGuard = empty($opts['force'])
                ? " AND status IN ('draft','incomplete','revision_needed')"
                : '';
            try {
                $up = $conn->prepare(
                    "UPDATE mezmur_submissions
                        SET status = ?, taker_id = ?, member_count = ?, present_count = ?,
                            late_count = ?, absent_count = ?, excused_count = ?,
                            client_op_id = COALESCE(?, client_op_id),
                            submitted_at = COALESCE(?, submitted_at)" . $clearReviewSql . "
                      WHERE id = ?" . $lockGuard
                );
            } catch (\Throwable $e) {
                $up = false;
            }
            if (!$up) {
                return ['ok' => false, 'id' => $existingId, 'status' => $status,
                        'message' => 'Could not update the attendance packet.'];
            }
            $up->bind_param('siiiiiissi', $status, $takerId, $count, $present, $late, $absent, $excused, $opId, $submittedAt, $existingId);
            $ok = $up->execute();
            $changed = $up->affected_rows;
            $up->close();
            if (!$ok) {
                // execute() failed (e.g. mysqli REPORT_OFF returning false):
                // never claim success from the status alone.
                return ['ok' => false, 'id' => $existingId, 'status' => $status,
                        'message' => 'Could not save the attendance packet. Please try again.'];
            }
            if ($ok && $changed === 0 && empty($opts['force'])) {
                $verify = $conn->prepare("SELECT status FROM mezmur_submissions WHERE id = ? LIMIT 1");
                if ($verify) {
                    $verify->bind_param('i', $existingId);
                    $verify->execute();
                    $vStatus = (string)(($verify->get_result()->fetch_assoc() ?: [])['status'] ?? '');
                    $verify->close();
                    if ($vStatus !== '' && !self::statusIsOpen($vStatus)) {
                        return ['ok' => false, 'id' => $existingId, 'status' => self::normalizeStatus($vStatus),
                                'message' => 'This attendance is already submitted. Only administrators can change it.'];
                    }
                }
            }
            if ($ok) {
                self::auditPacket($conn, $date, $sectionLabel, $takerId, $status, $count);
                if ($changed > 0 && $entersReviewQueue) {
                    AttendanceSubmissionEventService::record(
                        $conn, 'mezmur', $existingId, self::normalizeStatus($curStatus), self::STATUS_SUBMITTED,
                        $takerId, '', (string)($opts['channel'] ?? 'web')
                    );
                }
            }
            return [
                'ok' => (bool)$ok,
                'id' => $existingId,
                'status' => $status,
                'message' => $status === self::STATUS_SUBMITTED
                    ? 'Attendance submitted to the Mezmur department.'
                    : 'Saved as a draft for the Mezmur department.',
            ];
        }

        // Friendly pre-check for the legacy (attendance_date, section)
        // unique key: another same-named class, a legacy section packet or
        // the Unassigned bucket may already own this label today. A clear
        // sentence beats a raw 1062 (BUG-5).
        try {
            $dup = $conn->prepare(
                'SELECT 1 FROM mezmur_submissions
                  WHERE attendance_date = ? AND section = ?
                  LIMIT 1'
            );
            if ($dup) {
                $dup->bind_param('ss', $date, $sectionLabel);
                $dup->execute();
                $taken = (bool)$dup->get_result()->fetch_assoc();
                $dup->close();
                if ($taken) {
                    return ['ok' => false, 'id' => 0, 'status' => $status,
                            'message' => 'A sheet for "' . $sectionLabel . '" already exists on this date. '
                                       . 'If two active classes share that name, rename one of them first.'];
                }
            }
        } catch (\Throwable $e) {
            // Fall through to the INSERT: its duplicate-key backstop still applies.
        }

        try {
            $ins = $conn->prepare(
                "INSERT INTO mezmur_submissions
                    (attendance_date, section, class_id, is_unassigned, academic_year_id,
                     taker_id, status, member_count, present_count, late_count,
                     absent_count, excused_count, submitted_at, client_op_id)
                 VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?,?)"
            );
        } catch (\Throwable $e) {
            $ins = false;
        }
        if (!$ins) {
            return ['ok' => false, 'id' => 0, 'status' => $status,
                    'message' => 'The submission tables are not ready on this server. '
                               . 'Ask the administrator to run sql/024_mezmur_submissions.sql and sql/109_mezmur_class_attendance.sql.'];
        }
        $ins->bind_param(
            'ssiisissiiiiis',
            $date, $sectionLabel, $classParam, $isUnassigned, $yearId,
            $takerId, $status, $count, $present, $late, $absent, $excused, $submittedAt, $opId
        );
        try {
            $ok = $ins->execute();
            $id = (int)$ins->insert_id;
        } catch (\Throwable $e) {
            $ins->close();
            if (self::isDuplicateKeyValue($e)) {
                // Concurrent first-writers on uq_mezmur_packet_class: the
                // migration header warns about exactly this race. Same
                // friendly sentence Education uses (BUG-5).
                return ['ok' => false, 'id' => 0, 'status' => $status,
                        'message' => 'Another save for this class and date is in progress. Please try again.'];
            }
            throw $e;
        }
        $ins->close();
        if (!$ok) {
            return ['ok' => false, 'id' => 0, 'status' => $status,
                    'message' => 'Could not save the attendance packet. Please try again.'];
        }
        if ($ok) {
            self::auditPacket($conn, $date, $sectionLabel, $takerId, $status, $count);
            if ($id > 0 && $status === self::STATUS_SUBMITTED) {
                AttendanceSubmissionEventService::record(
                    $conn, 'mezmur', $id, '', self::STATUS_SUBMITTED, $takerId, '', (string)($opts['channel'] ?? 'web')
                );
            }
        }
        return [
            'ok' => (bool)$ok,
            'id' => $id,
            'status' => $status,
            'message' => $status === self::STATUS_SUBMITTED
                ? 'Attendance submitted to the Mezmur department.'
                : 'Saved as a draft for the Mezmur department.',
        ];
    }

    /**
     * Duplicate-key detection for the packet writers (BUG-5): both mysqli
     * modes must map to one friendly sentence — flagged return value
     * (REPORT_OFF) and mysqli_sql_exception (PHP 8.1+ default). Same
     * pattern MezmurHymnService uses for its storage-level UNIQUE.
     */
    private static function isDuplicateKeyValue(\Throwable $e): bool
    {
        return (int)$e->getCode() === 1062 || stripos($e->getMessage(), 'duplicate entry') !== false;
    }

    // ── packet reads ────────────────────────────────────────────

    public static function packetStatus(\mysqli $conn, string $date, string $section): ?string
    {
        if (!self::validDate($date) || trim($section) === '') {
            return null;
        }
        try {
            $stmt = $conn->prepare(
                "SELECT status FROM mezmur_submissions
                 WHERE attendance_date = ? AND section = ?
                   AND class_key_lock IS NULL
                 ORDER BY id DESC LIMIT 1"
            );
            if (!$stmt) {
                return null;
            }
            $stmt->bind_param('ss', $date, $section);
            $stmt->execute();
            $row = $stmt->get_result()->fetch_assoc();
            $stmt->close();
            return $row ? self::normalizeStatus($row['status'] ?? '') : null;
        } catch (\Throwable $e) {
            // Missing/unready packet table (migration not run yet) must
            // degrade to "no packet", never a 500.
            return null;
        }
    }

    public static function packetHasRows(\mysqli $conn, string $date, string $section): bool
    {
        if (!self::validDate($date)) {
            return false;
        }
        $canonical = MemberCategory::canonicalizeSection($section);
        $secExpr = MemberCategory::sqlSectionExpr('m', 'current_section', 'age_group');
        try {
            $stmt = $conn->prepare(
                "SELECT 1
                 FROM mezmur_attendance a
                 JOIN members m ON m.id = a.member_id
                 WHERE a.attendance_date = ?
                   AND ($secExpr = ? OR m.current_section = ?)
                 LIMIT 1"
            );
            if (!$stmt) {
                return false;
            }
            $stmt->bind_param('sss', $date, $canonical, $section);
            $stmt->execute();
            $ok = $stmt->get_result()->num_rows > 0;
            $stmt->close();
            return $ok;
        } catch (\Throwable $e) {
            return false;
        }
    }

    /**
     * Packet status, or "submitted" for older sheets that already have
     * marks but never got a packet. Empty sections stay open.
     */
    public static function resolvedStatus(\mysqli $conn, string $date, string $section): ?string
    {
        $status = self::packetStatus($conn, $date, $section);
        if ($status !== null) {
            return $status;
        }
        return self::packetHasRows($conn, $date, $section) ? self::STATUS_SUBMITTED : null;
    }

    /**
     * Reviewer feedback attached to the packet, delivered only while the
     * packet is revision_needed — the taker's key back to editing.
     *
     * @return array{review_notes:string,reviewed_at:string,reviewer_name:string}|null
     */
    public static function review(\mysqli $conn, string $date, string $section): ?array
    {
        if (!self::validDate($date) || trim($section) === '') {
            return null;
        }
        try {
            $stmt = $conn->prepare(
                "SELECT ms.review_notes, ms.reviewed_at, COALESCE(u.full_name, '') AS reviewer_name
                 FROM mezmur_submissions ms
                 LEFT JOIN users u ON ms.reviewed_by = u.id
                 WHERE ms.attendance_date = ? AND ms.section = ? AND ms.status = 'revision_needed'
                   AND ms.class_key_lock IS NULL
                 ORDER BY ms.id DESC LIMIT 1"
            );
            if (!$stmt) {
                return null;
            }
            $stmt->bind_param('ss', $date, $section);
            $stmt->execute();
            $row = $stmt->get_result()->fetch_assoc();
            $stmt->close();
            if (!$row) {
                return null;
            }
        } catch (\Throwable $e) {
            return null;
        }
        return [
            'review_notes' => (string)($row['review_notes'] ?? ''),
            'reviewed_at' => (string)($row['reviewed_at'] ?? ''),
            'reviewer_name' => (string)($row['reviewer_name'] ?? ''),
        ];
    }

    public static function takerMayWrite(\mysqli $conn, array $auth, string $date, string $section): bool
    {
        if (self::staffCanOverride($auth)) {
            return true;
        }
        $status = self::resolvedStatus($conn, $date, $section);
        if ($status !== null && !self::statusIsOpen($status)) {
            return false;
        }
        // Cross-axis guard: a locked CLASS packet for this date locks the
        // whole date against section writes too (same marks table).
        return !self::classLockedForDate($conn, $date);
    }

    // ── packet writes ───────────────────────────────────────────

    /**
     * Create or update one (date, section) packet.
     *
     * @param array{taker_id:int,date:string,section:string,status:string,member_count?:int,present?:int,late?:int,absent?:int,excused?:int,client_op_id?:?string} $opts
     * @return array{ok:bool,id:int,status:string,message:string}
     */
    public static function upsert(\mysqli $conn, array $opts): array
    {
        $takerId = (int)($opts['taker_id'] ?? 0);
        $date = trim((string)($opts['date'] ?? ''));
        $rawSection = trim((string)($opts['section'] ?? ''));
        $section = MemberCategory::canonicalizeSection($rawSection);
        $status = self::normalizeStatus($opts['status'] ?? self::STATUS_INCOMPLETE);
        if ($status === self::STATUS_DRAFT) {
            $status = self::STATUS_INCOMPLETE;
        }
        $count = max(0, min(1000000, (int)($opts['member_count'] ?? 0)));
        $present = max(0, min(1000000, (int)($opts['present'] ?? 0)));
        $late = max(0, min(1000000, (int)($opts['late'] ?? 0)));
        $absent = max(0, min(1000000, (int)($opts['absent'] ?? 0)));
        $excused = max(0, min(1000000, (int)($opts['excused'] ?? 0)));
        $opId = isset($opts['client_op_id']) ? mb_substr((string)$opts['client_op_id'], 0, 64) : null;
        if ($opId === '') {
            $opId = null;
        }

        if ($takerId <= 0 || !self::validDate($date) || $section === '' || $section === '—' || mb_strlen($section) > self::SECTION_MAX) {
            return ['ok' => false, 'id' => 0, 'status' => $status, 'message' => 'Section, taker, and date are required.'];
        }

        // Cross-axis guard (BUG-4): a LOCKED class packet owns this date;
        // a section packet on top would fight it for the same marks.
        if (empty($opts['force']) && self::classLockedForDate($conn, $date)) {
            return ['ok' => false, 'id' => 0, 'status' => $status,
                    'message' => 'This attendance is already submitted. Only administrators can change it.'];
        }

        $existingId = 0;
        try {
            $stmt = $conn->prepare(
                "SELECT id FROM mezmur_submissions
                 WHERE attendance_date = ? AND (section = ? OR section = ?)
                   AND class_key_lock IS NULL
                 ORDER BY id DESC LIMIT 1"
            );
        } catch (\Throwable $e) {
            $stmt = false;
        }
        if ($stmt) {
            $stmt->bind_param('sss', $date, $section, $rawSection);
            $stmt->execute();
            $row = $stmt->get_result()->fetch_assoc();
            $stmt->close();
            $existingId = (int)($row['id'] ?? 0);
        }

        $submittedAt = $status === self::STATUS_SUBMITTED ? date('Y-m-d H:i:s') : null;

        if ($existingId > 0) {
            $cur = $conn->prepare("SELECT status FROM mezmur_submissions WHERE id = ? LIMIT 1");
            $curStatus = '';
            if ($cur) {
                $cur->bind_param('i', $existingId);
                $cur->execute();
                $curStatus = (string)($cur->get_result()->fetch_assoc()['status'] ?? '');
                $cur->close();
            }
            if (!self::statusIsOpen($curStatus) && empty($opts['force'])) {
                return [
                    'ok' => false,
                    'id' => $existingId,
                    'status' => self::normalizeStatus($curStatus),
                    'message' => 'This attendance is already submitted. Only administrators can change it.',
                ];
            }
            // Audit 2026-10-02, finding D: a packet re-entering the review
            // queue must not carry the PREVIOUS review decision. Otherwise a
            // returned packet reappears in the reviewer's inbox already
            // stamped with the old reviewer's id, timestamp and "please fix X"
            // note, and the inbox cannot tell a fresh submission from a
            // decided one.
            //
            // Deliberately keyed on "is entering the queue" (status becomes
            // submitted), NOT on "was revision_needed": the real-world path is
            // revision_needed → draft/incomplete (taker edits, note still
            // usefully visible to them) → submitted. Clearing only on the
            // direct revision_needed → submitted hop would miss that. Draft
            // saves and edits of an already-open packet keep the note.
            // Matches the H10 precedent already used by upsertMarklist():
            // clear on ENTERING the submitted state; a correction that keeps
            // the current status leaves the review trail untouched.
            $entersReviewQueue = $status === self::STATUS_SUBMITTED
                && self::normalizeStatus($curStatus) !== self::STATUS_SUBMITTED;
            $clearReviewSql = $entersReviewQueue
                ? ', review_notes = NULL, reviewed_by = NULL, reviewed_at = NULL'
                : '';
            // Finding K (2026-10-02): the open-status check above is a
            // SELECT, so a reviewer could approve this packet between that
            // read and this write, letting a save overwrite approved data
            // and clear the reviewer trail. Re-assert the precondition in
            // the UPDATE itself. An explicit override intentionally skips it.
            $lockGuard = empty($opts['force'])
                ? " AND status IN ('draft','incomplete','revision_needed')"
                : '';
            try {
                $up = $conn->prepare(
                    "UPDATE mezmur_submissions
                     SET status = ?, taker_id = ?, member_count = ?, present_count = ?, late_count = ?,
                         absent_count = ?, excused_count = ?, client_op_id = COALESCE(?, client_op_id),
                         submitted_at = COALESCE(?, submitted_at)" . $clearReviewSql . "
                     WHERE id = ?$lockGuard"
                );
            } catch (\Throwable $e) {
                $up = false;
            }
            if (!$up) {
                return ['ok' => false, 'id' => $existingId, 'status' => $status, 'message' => 'Could not update the attendance packet.'];
            }
            $up->bind_param('siiiiiissi', $status, $takerId, $count, $present, $late, $absent, $excused, $opId, $submittedAt, $existingId);
            $ok = $up->execute();
            $changed = $up->affected_rows;
            $up->close();
            // affected_rows can be 0 for a genuine no-op save, so re-read
            // before blaming the lock (finding K).
            if (!$ok) {
                // execute() failed (e.g. mysqli REPORT_OFF returning false):
                // never claim success from the status alone.
                return ['ok' => false, 'id' => $existingId, 'status' => $status,
                        'message' => 'Could not save the attendance packet. Please try again.'];
            }
            if ($ok && $changed === 0 && empty($opts['force'])) {
                $verify = $conn->prepare("SELECT status FROM mezmur_submissions WHERE id = ? LIMIT 1");
                if ($verify) {
                    $verify->bind_param('i', $existingId);
                    $verify->execute();
                    $vRow = $verify->get_result()->fetch_assoc() ?: [];
                    $verify->close();
                    $vStatus = (string)($vRow['status'] ?? '');
                    if ($vStatus !== '' && !self::statusIsOpen($vStatus)) {
                        return [
                            'ok' => false,
                            'id' => $existingId,
                            'status' => self::normalizeStatus($vStatus),
                            'message' => 'This attendance is already submitted. Only administrators can change it.',
                        ];
                    }
                }
            }
            if ($ok) {
                self::auditPacket($conn, $date, $section, $takerId, $status, $count);
                // Phase 3: durable "who submitted / when" trail (the packet
                // row keeps one taker_id and clears the reviewer columns on
                // resubmission, so append the step here).
                if ($changed > 0 && $entersReviewQueue) {
                    AttendanceSubmissionEventService::record(
                        $conn, 'mezmur', $existingId, self::normalizeStatus($curStatus), self::STATUS_SUBMITTED,
                        $takerId, '', (string)($opts['channel'] ?? 'web')
                    );
                }
            }
            return [
                'ok' => (bool)$ok,
                'id' => $existingId,
                'status' => $status,
                'message' => $status === self::STATUS_SUBMITTED
                    ? 'Attendance submitted to the Mezmur department.'
                    : 'Saved as a draft for the Mezmur department.',
            ];
        }

        try {
            $ins = $conn->prepare(
                "INSERT INTO mezmur_submissions
                    (attendance_date, section, taker_id, status, member_count,
                     present_count, late_count, absent_count, excused_count,
                     submitted_at, client_op_id)
                 VALUES (?,?,?,?,?,?,?,?,?,?,?)"
            );
        } catch (\Throwable $e) {
            $ins = false;
        }
        if (!$ins) {
            return ['ok' => false, 'id' => 0, 'status' => $status,
                'message' => 'The submission tables are not ready on this server. Ask the administrator to run sql/024_mezmur_submissions.sql.'];
        }
        $ins->bind_param(
            'ssisiiiiiss',
            $date,
            $section,
            $takerId,
            $status,
            $count,
            $present,
            $late,
            $absent,
            $excused,
            $submittedAt,
            $opId
        );
        try {
            $ok = $ins->execute();
            $id = (int)$ins->insert_id;
        } catch (\Throwable $e) {
            $ins->close();
            if (self::isDuplicateKeyValue($e)) {
                return ['ok' => false, 'id' => 0, 'status' => $status,
                        'message' => 'Another save for this section and date is in progress. Please try again.'];
            }
            throw $e;
        }
        $ins->close();
        if (!$ok) {
            return ['ok' => false, 'id' => 0, 'status' => $status,
                    'message' => 'Could not save the attendance packet. Please try again.'];
        }
        if ($ok) {
            self::auditPacket($conn, $date, $section, $takerId, $status, $count);
            if ($id > 0 && $status === self::STATUS_SUBMITTED) {
                AttendanceSubmissionEventService::record(
                    $conn, 'mezmur', $id, '', self::STATUS_SUBMITTED, $takerId, '', (string)($opts['channel'] ?? 'web')
                );
            }
        }
        return [
            'ok' => (bool)$ok,
            'id' => $id,
            'status' => $status,
            'message' => $status === self::STATUS_SUBMITTED
                ? 'Attendance submitted to the Mezmur department.'
                : 'Saved as a draft for the Mezmur department.',
        ];
    }

    // ── review (mezmur dept + admins only; callers gate roles) ──

    /**
     * Approve / reject / return-with-note. Returns require a reason of
     * at least 3 characters — otherwise the unlock is meaningless.
     *
     * @return array{ok:bool,message:string}
     */
    /**
     * Roles that may RETURN, REOPEN or REJECT a packet (attendance alerting
     * Phase 3; owner decision Q-1 2026-10-19): every non-approve decision —
     * on a submitted or an approved packet — is a department action only.
     * REVIEW_ROLES admins may still approve a submitted packet; they are
     * otherwise read-only on attendance alerting (Phase 2 rule).
     */
    public const REOPEN_ROLES = ['mezmur_dept'];

    /** Bell type for the taker when a packet is returned, reopened or rejected (Q-2). */
    public const REVIEW_NOTIFICATION_TYPE = 'attendance_submission_review';

    public static function reviewPacket(\mysqli $conn, int $packetId, string $newStatus, string $notes, int $actorId, string $actorRole = '', string $channel = 'web'): array
    {
        if ($packetId <= 0 || !in_array($newStatus, [self::STATUS_APPROVED, self::STATUS_REJECTED, self::STATUS_REVISION], true)) {
            return ['ok' => false, 'message' => 'Invalid review parameters.'];
        }
        $notes = trim($notes);
        if ($newStatus !== self::STATUS_APPROVED && mb_strlen($notes) < 3) {
            return ['ok' => false, 'message' => 'Write a short reason so the taker knows what to fix.'];
        }
        if (mb_strlen($notes) > 500) {
            $notes = mb_substr($notes, 0, 500);
        }

        try {
            $stmt = $conn->prepare(
                "SELECT attendance_date, section, taker_id, status, class_id, is_unassigned
                 FROM mezmur_submissions WHERE id = ? LIMIT 1"
            );
        } catch (\Throwable $e) {
            $stmt = false;
        }
        if (!$stmt) {
            return ['ok' => false, 'message' => 'The submission tables are not ready on this server. Ask the administrator to run sql/024_mezmur_submissions.sql.'];
        }
        $stmt->bind_param('i', $packetId);
        $stmt->execute();
        $packet = $stmt->get_result()->fetch_assoc();
        $stmt->close();
        if (!$packet) {
            return ['ok' => false, 'message' => 'Submission not found.'];
        }
        $previousStatus = (string)($packet['status'] ?? '');

        // Phase 3 (attendance alerting, requirements §5): an APPROVED packet
        // may be reopened (returned) or rejected later — with a reason — by
        // the Mezmur department only. Approving keeps the strict rule.
        $reopen = self::normalizeStatus($previousStatus) === self::STATUS_APPROVED
            && $newStatus !== self::STATUS_APPROVED;
        // Q-1: returning / rejecting a packet (submitted OR approved) is the
        // department's call — admins may only approve.
        if ($newStatus !== self::STATUS_APPROVED && !in_array($actorRole, self::REOPEN_ROLES, true)) {
            return ['ok' => false, 'code' => 'forbidden',
                    'message' => $reopen
                        ? 'Only the Mezmur department can reopen an approved packet.'
                        : 'Only the Mezmur department can return or reject a packet.'];
        }
        if ($reopen) {
            $transitionError = ReviewTransitionPolicy::reopenError($previousStatus, $newStatus, 'packet', 'taker');
        } else {
            // H9 (audit 2026-10-02, finding B): a reviewer decision is valid ONLY
            // on a packet awaiting review. Without this, replaying a review request
            // flipped approved→rejected, rejected→approved or decided a packet the
            // taker had never submitted. Same rule Education enforces.
            $transitionError = ReviewTransitionPolicy::error($previousStatus, $newStatus, 'packet', 'taker');
        }
        if ($transitionError !== null) {
            return ['ok' => false, 'code' => 'invalid_transition', 'message' => $transitionError];
        }

        try {
            // The `status = 'submitted'` predicate closes the check-then-act
            // race: two reviewers deciding at once, only one UPDATE matches.
            // A reopen asserts `status = 'approved'` the same way.
            $up = $reopen
                ? $conn->prepare(
                    "UPDATE mezmur_submissions
                     SET status = ?, reviewed_by = ?, reviewed_at = NOW(), review_notes = ?
                     WHERE id = ? AND status = 'approved'"
                )
                : $conn->prepare(
                    "UPDATE mezmur_submissions
                     SET status = ?, reviewed_by = ?, reviewed_at = NOW(), review_notes = ?
                     WHERE id = ? AND status = 'submitted'"
                );
        } catch (\Throwable $e) {
            $up = false;
        }
        if (!$up) {
            return ['ok' => false, 'message' => 'Could not update the packet.'];
        }
        $up->bind_param('sisi', $newStatus, $actorId, $notes, $packetId);
        $ok = $up->execute();
        $affected = $up->affected_rows;
        $up->close();
        if (!$ok) {
            return ['ok' => false, 'message' => 'Could not update the packet.'];
        }
        if ($affected < 1) {
            // Lost the race — someone else decided it after our SELECT.
            return [
                'ok' => false,
                'code' => 'conflict',
                'message' => $reopen
                    ? 'This packet is no longer approved. Refresh and try again.'
                    : ReviewTransitionPolicy::raceLostMessage('packet'),
            ];
        }

        // Immutable trail: who decided, from which state, and why.
        $auditDetails = [
            'new_status' => $newStatus,
            'previous_status' => $previousStatus,
            'reason' => $notes,
            'section' => (string)($packet['section'] ?? ''),
            'attendance_date' => (string)($packet['attendance_date'] ?? ''),
            'taker_id' => (int)($packet['taker_id'] ?? 0),
        ];
        if ($channel !== 'web') {
            $auditDetails['channel'] = $channel;
        }
        if ($reopen) {
            $auditDetails['reopened'] = true;
        }
        \App\Services\SecurityAuditService::record(
            $conn,
            'Mezmur Submission Reviewed',
            $auditDetails,
            'mezmur_submission',
            $packetId
        );

        // Phase 3: durable per-packet history + attendance warning
        // recalculation (reopened / rejected rows stop counting; open
        // warnings are flagged, never deleted). Never fails the review.
        AttendanceSubmissionEventService::record(
            $conn, 'mezmur', $packetId, self::normalizeStatus($previousStatus), $newStatus, $actorId, $notes, $channel
        );
        // sql/109: pass the whole packet — a class packet's `section`
        // column holds the CLASS LABEL, and re-evaluating through the
        // section lookup would match no marks and silently skip the
        // recalculation (the review path must branch like detail() does).
        $recalc = self::recalculateAttendanceWarnings(
            $conn, (string)($packet['attendance_date'] ?? ''), (string)($packet['section'] ?? ''), $actorId, $packet
        );
        // Q-2: tell the taker (bell, in-app only) when the packet is
        // returned, reopened or rejected — with the reason.
        if ($newStatus !== self::STATUS_APPROVED) {
            self::notifyTakerOfReview($conn, $packet, $packetId, $previousStatus, $newStatus, $notes, $actorId, $reopen);
        }

        $friendly = [
            self::STATUS_APPROVED => 'Approved.',
            self::STATUS_REJECTED => $reopen ? 'Rejected — the packet no longer counts.' : 'Rejected.',
            self::STATUS_REVISION => $reopen ? 'Reopened — returned to the taker for correction.' : 'Returned to the taker for correction.',
        ];
        return ['ok' => true, 'message' => $friendly[$newStatus], 'reopened' => $reopen, 'recalc' => $recalc];
    }

    /**
     * Q-2 (2026-10-19): in-app bell to the taker who owns the packet when
     * the Mezmur department returns, reopens or rejects it. Targets ONE
     * user; never fails the review. EC date in the text; machine date +
     * section in data for the mobile deep-link.
     *
     * @param array<string,mixed> $packet
     */
    public static function notifyTakerOfReview(\mysqli $conn, array $packet, int $packetId, string $previousStatus, string $newStatus, string $reason, ?int $actorId, bool $reopen): void
    {
        try {
            $takerId = (int)($packet['taker_id'] ?? 0);
            $date = (string)($packet['attendance_date'] ?? '');
            $section = (string)($packet['section'] ?? '');
            if ($takerId <= 0 || $date === '') {
                return;
            }
            if (!function_exists('ethio_date_format')) {
                require_once dirname(__DIR__) . '/ethiopian_date.php';
            }
            $dateEc = ethio_date_format(new \DateTime($date), 'F j, Y');
            // Canonical section names (the stored value is a code such as
            // 'children'); fall back to the raw value for unknown codes.
            $sectionAm = MemberCategory::normalizeSectionAm($section) ?? $section;
            $sectionEn = $section;
            foreach (MemberCategory::sections() as $meta) {
                if (($meta['am'] ?? '') === $sectionAm) {
                    $sectionEn = (string)$meta['en'];
                    break;
                }
            }
            $what = $newStatus === self::STATUS_REJECTED
                ? ($reopen ? 'rejected (it was approved)' : 'rejected')
                : ($reopen ? 'reopened for correction (it was approved)' : 'returned for correction');
            $whatAm = $newStatus === self::STATUS_REJECTED ? 'ውድቅ ተደርጓል' : 'ለማስተካከያ ተመልሷል';
            $title = ($newStatus === self::STATUS_REJECTED ? 'Mezmur attendance rejected' : 'Mezmur attendance returned')
                . ' · ' . $whatAm;
            $message = "Your Mezmur attendance for {$sectionEn} on {$dateEc} was {$what}.\nReason: {$reason}\n"
                . "የ{$sectionAm} የ{$dateEc} የመዝሙር ተገኝነት {$whatAm}። ምክንያት፡ {$reason}";
            $data = json_encode([
                'submission_id' => $packetId, 'department' => 'mezmur', 'section' => $section,
                'attendance_date' => $date, 'attendance_date_ec' => $dateEc,
                'previous_status' => $previousStatus, 'new_status' => $newStatus, 'reopened' => $reopen ? 1 : 0,
                'reason' => $reason,
            ] + self::packetClassKey($packet), JSON_UNESCAPED_UNICODE);
            $stmt = $conn->prepare(
                'INSERT INTO notifications (type, title, message, data, priority, source_dept, source_user_id, target_roles, target_user_id)
                 VALUES (?, ?, ?, ?, ?, ?, ?, NULL, ?)'
            );
            if (!$stmt) {
                return;
            }
            $type = self::REVIEW_NOTIFICATION_TYPE;
            $priority = $newStatus === self::STATUS_REJECTED ? 'high' : 'normal';
            $sourceDept = 'mezmur_dept';
            $stmt->bind_param('ssssssii', $type, $title, $message, $data, $priority, $sourceDept, $actorId, $takerId);
            $stmt->execute();
            $stmt->close();
        } catch (\Throwable $e) {
            error_log('Mezmur review notification failed: ' . $e->getMessage());
        }
    }

    /**
     * Re-evaluate attendance warnings for every member on one (date, section)
     * sheet (Phase 2 evaluator; no-op when the feature is off or tables are
     * missing). Best-effort: errors are logged, never thrown.
     *
     * @return array{evaluated:int,actions:int}|null
     */
    public static function recalculateAttendanceWarnings(\mysqli $conn, string $date, string $section, ?int $actorId, ?array $packet = null): ?array
    {
        if (!self::validDate($date)) {
            return null;
        }
        try {
            if (!class_exists('\App\Services\AttendanceWarningService')) {
                require_once __DIR__ . '/AttendanceWarningService.php';
            }
            $records = self::packetRecords($conn, $date, $section, $packet);
            $ids = AttendanceWarningService::memberIdsFromRecords($records);
            return AttendanceWarningService::safeEvaluateMany($conn, 'mezmur', $ids, $date, $actorId);
        } catch (\Throwable $e) {
            error_log('Mezmur attendance warning recalculation failed: ' . $e->getMessage());
            return null;
        }
    }

    /**
     * The marks one packet's review must re-evaluate (BUG-1 fix).
     *
     * A class-keyed packet (sql/109) stores the CLASS LABEL in `section`;
     * passing that to the section lookup matches nothing, so a review
     * silently skipped the recalculation and left stale warnings behind.
     * The axis branch mirrors detail() exactly: legacy packets read by
     * section, class/unassigned packets read by class.
     *
     * @param array<string,mixed>|null $packet raw row (class_id, is_unassigned)
     * @return list<array<string,mixed>>
     */
    private static function packetRecords(\mysqli $conn, string $date, string $section, ?array $packet): array
    {
        if ($packet !== null) {
            $classId = $packet['class_id'] ?? null;
            $unassigned = ((int)($packet['is_unassigned'] ?? 0)) === 1;
            if ($classId !== null || $unassigned) {
                return self::rowsForClass($conn, $date, (int)$classId, $unassigned);
            }
        }
        if (trim($section) === '') {
            return [];
        }
        return self::rows($conn, $date, $section);
    }

    /**
     * Deep-link identity for a review notification (BUG-2 fix): class-keyed
     * packets carry their class id (0 = Unassigned); legacy section packets
     * keep the pre-109 shape with NO class_id key at all, so an old target
     * can never be mistaken for the Unassigned bucket.
     *
     * @param array<string,mixed> $packet
     * @return array<string,int>
     */
    private static function packetClassKey(array $packet): array
    {
        $classId = $packet['class_id'] ?? null;
        $unassigned = ((int)($packet['is_unassigned'] ?? 0)) === 1;
        if ($classId === null && !$unassigned) {
            return [];
        }
        return ['class_id' => $unassigned ? 0 : (int)$classId];
    }

    // ── inbox / detail ──────────────────────────────────────────

    /**
     * Paginated inbox. Scale-safe: clamped page sizes, total count for
     * pagination UI, newest activity first.
     *
     * @param array{status?:string,from?:string,to?:string,section?:string,page?:int|string,per_page?:int|string} $filters
     * @return array{items:list<array<string,mixed>>,total:int,page:int,total_pages:int,per_page:int}
     */
    public static function listPackets(\mysqli $conn, array $filters): array
    {
        $page = max(1, (int)($filters['page'] ?? 1));
        $perPage = (int)($filters['per_page'] ?? 50);
        if ($perPage < 1) $perPage = 50;
        if ($perPage > 100) $perPage = 100;

        $where = ['1=1'];
        $params = [];
        $types = '';

        $status = trim((string)($filters['status'] ?? ''));
        if ($status === 'attention') {
            $where[] = "ms.status IN ('incomplete','draft','submitted','revision_needed')";
        } elseif ($status !== '' && $status !== 'all') {
            $status = self::normalizeStatus($status);
            $where[] = 'ms.status = ?';
            $params[] = $status;
            $types .= 's';
        }
        if (!empty($filters['from']) && preg_match('/^\d{4}-\d{2}-\d{2}$/', (string)$filters['from'])) {
            $where[] = 'ms.attendance_date >= ?';
            $params[] = (string)$filters['from'];
            $types .= 's';
        }
        if (!empty($filters['to']) && preg_match('/^\d{4}-\d{2}-\d{2}$/', (string)$filters['to'])) {
            $where[] = 'ms.attendance_date <= ?';
            $params[] = (string)$filters['to'];
            $types .= 's';
        }
        // FILTERING, post-sql/109.
        //
        // Three shapes can be in the table at once, and a filter must be able
        // to name each of them without pretending the others do not exist:
        //
        //   class_id = N                 a class packet
        //   is_unassigned = 1            the virtual Unassigned bucket
        //   class_id IS NULL, 0 marks    a LEGACY section packet
        //
        // `section` is still honoured because packets taken before sql/109
        // were filed that way and the department still needs to find them.
        $classId = $filters['class_id'] ?? null;
        if ($classId !== null && $classId !== '') {
            if ((int)$classId === 0) {
                // id 0 is how the client spells the Unassigned bucket.
                $where[] = 'ms.is_unassigned = 1';
            } else {
                $where[] = 'ms.class_id = ? AND ms.is_unassigned = 0';
                $params[] = (int)$classId;
                $types .= 'i';
            }
        }
        $section = trim((string)($filters['section'] ?? ''));
        if ($section !== '') {
            // The section filter is the LEGACY axis: never return class
            // packets whose label happens to equal the section value.
            $where[] = 'ms.section = ? AND ms.class_key_lock IS NULL';
            $params[] = mb_substr($section, 0, self::SECTION_MAX);
            $types .= 's';
        }

        $whereSql = implode(' AND ', $where);
        $empty = ['items' => [], 'total' => 0, 'page' => $page, 'total_pages' => 1, 'per_page' => $perPage];

        try {
            $cstmt = $conn->prepare("SELECT COUNT(*) c FROM mezmur_submissions ms WHERE $whereSql");
            if (!$cstmt) {
                return $empty;
            }
            if ($params) {
                $cstmt->bind_param($types, ...$params);
            }
            $cstmt->execute();
            $total = (int)$cstmt->get_result()->fetch_assoc()['c'];
            $cstmt->close();
        } catch (\Throwable $e) {
            return $empty;
        }
        if ($total === 0) {
            return $empty;
        }

        $totalPages = max(1, (int)ceil($total / $perPage));
        if ($page > $totalPages) $page = $totalPages;
        $offset = ($page - 1) * $perPage;

        // sql/109: the packet axis is a CLASS (with `is_unassigned = 1` for the
        // virtual bucket), so the reviewer sees the class a sheet belongs to,
        // not the age-bucket section it used to be filed under. `ms.section` is
        // still selected: legacy packets have no class and must keep rendering
        // their section rather than a blank cell.
        $sql = "SELECT ms.id, ms.attendance_date, ms.section, ms.class_id,
                       ms.is_unassigned, ms.academic_year_id, ms.taker_id, ms.status,
                       ms.member_count, ms.present_count, ms.late_count, ms.absent_count,
                       ms.excused_count, ms.submitted_at, ms.reviewed_by, ms.reviewed_at,
                       ms.review_notes, ms.created_at, ms.updated_at,
                       u.full_name AS taker_name,
                       rv.full_name AS reviewer_name,
                       c.class_name, c.class_code, c.section AS class_section
                FROM mezmur_submissions ms
                LEFT JOIN users u ON ms.taker_id = u.id
                LEFT JOIN users rv ON ms.reviewed_by = rv.id
                LEFT JOIN classes c ON c.id = ms.class_id
                WHERE $whereSql
                ORDER BY ms.updated_at DESC, ms.id DESC
                LIMIT ? OFFSET ?";

        try {
            $stmt = $conn->prepare($sql);
            if (!$stmt) {
                return $empty;
            }
            $stmt->bind_param($types . 'ii', ...array_merge($params, [$perPage, $offset]));
            $stmt->execute();
            $rows = [];
            $r = $stmt->get_result();
            while ($row = $r->fetch_assoc()) {
                $rows[] = self::presentRow($row);
            }
            $stmt->close();
            return ['items' => $rows, 'total' => $total, 'page' => $page, 'total_pages' => $totalPages, 'per_page' => $perPage];
        } catch (\Throwable $e) {
            return $empty;
        }
    }

    /** @return array<string,mixed>|null */
    public static function detail(\mysqli $conn, int $id): ?array
    {
        if ($id <= 0) {
            return null;
        }
        try {
            $stmt = $conn->prepare(
                "SELECT ms.*, c.class_name, c.class_code, c.section AS class_section,
                        u.full_name AS taker_name, rv.full_name AS reviewer_name
                 FROM mezmur_submissions ms
                 LEFT JOIN classes c ON c.id = ms.class_id
                 LEFT JOIN users u ON ms.taker_id = u.id
                 LEFT JOIN users rv ON ms.reviewed_by = rv.id
                 WHERE ms.id = ? LIMIT 1"
            );
            if (!$stmt) {
                return null;
            }
            $stmt->bind_param('i', $id);
            $stmt->execute();
            $raw = $stmt->get_result()->fetch_assoc();
            $stmt->close();
            if (!$raw) {
                return null;
            }
        } catch (\Throwable $e) {
            return null;
        }
        $packet = self::presentRow($raw);
        // Read the marks by the axis the packet was TAKEN on. A class packet
        // whose rows were looked up by section would show a different roster
        // than the one the taker marked — the reviewer would approve numbers
        // nobody ever saw.
        $packet['rows'] = $packet['is_legacy_section']
            ? self::rows($conn, (string)$packet['attendance_date'], (string)$packet['section'])
            : self::rowsForClass($conn, (string)$packet['attendance_date'],
                (int)$packet['class_id'], (bool)$packet['is_unassigned']);
        // Phase 3: durable per-packet history (submitted / returned /
        // reopened / rejected, with actor, reason, EC timestamp).
        $packet['events'] = AttendanceSubmissionEventService::forPacket($conn, 'mezmur', $id);
        $packet['can_reopen'] = ReviewTransitionPolicy::isReopenable((string)($packet['status'] ?? ''));
        return $packet;
    }

    /** Attendance rows for one (date, section) — name, code, status, note. */
    public static function rows(\mysqli $conn, string $date, string $section): array
    {
        if (!self::validDate($date) || trim($section) === '') {
            return [];
        }
        $canonical = MemberCategory::canonicalizeSection($section);
        $secExpr = MemberCategory::sqlSectionExpr('m', 'current_section', 'age_group');
        try {
            $stmt = $conn->prepare(
                "SELECT a.member_id, a.status, a.notes, m.student_name, m.father_name, m.member_code
                 FROM mezmur_attendance a
                 JOIN members m ON m.id = a.member_id
                 WHERE a.attendance_date = ?
                   AND ($secExpr = ? OR m.current_section = ?)
                 ORDER BY m.student_name, m.father_name
                 LIMIT 100000"
            );
            if (!$stmt) {
                return [];
            }
            $stmt->bind_param('sss', $date, $canonical, $section);
            $stmt->execute();
            $rows = [];
            $r = $stmt->get_result();
            while ($row = $r->fetch_assoc()) {
                $rows[] = [
                    'member_id' => (int)$row['member_id'],
                    'student_name' => $row['student_name'] ?? '',
                    'father_name' => $row['father_name'] ?? '',
                    'member_code' => $row['member_code'] ?? '',
                    'status' => $row['status'] ?? '',
                    'notes' => $row['notes'] ?? '',
                ];
            }
            $stmt->close();
            return $rows;
        } catch (\Throwable $e) {
            return [];
        }
    }

    /**
     * The marks of one CLASS packet.
     *
     * Membership is decided by `class_enrollments` — the same table the taker
     * screen's roster comes from — so a reviewer sees the members the taker
     * had on screen. `class_id = 0` (or `is_unassigned`) is the virtual
     * bucket: members with NO active enrolment in the packet's academic year.
     *
     * A member who transferred AFTER the sheet was taken would otherwise drop
     * out of the review entirely (their `ce.class_id` no longer matches) while
     * their mark still exists. So the roster is the UNION of "enrolled now"
     * and "was marked on this sheet", which keeps history intact: the marks
     * are the record, and nothing is re-attributed to today's class.
     */
    public static function rowsForClass(\mysqli $conn, string $date, int $classId,
                                        bool $unassigned = false): array
    {
        if (!self::validDate($date) || ($classId <= 0 && !$unassigned)) {
            return [];
        }
        try {
            if ($unassigned) {
                $year = self::packetYear($conn, $date, true);
                $stmt = $conn->prepare(
                    "SELECT a.member_id, a.status, a.notes,
                            m.student_name, m.father_name, m.member_code
                       FROM mezmur_attendance a
                       JOIN members m ON m.id = a.member_id
                      WHERE a.attendance_date = ?
                        AND NOT EXISTS (
                              SELECT 1 FROM class_enrollments ce
                               WHERE ce.member_id = a.member_id
                                 AND ce.status = 'active'
                                 AND ce.academic_year_id = ?
                            )");
                if (!$stmt) {
                    return [];
                }
                $stmt->bind_param('si', $date, $year);
            } else {
                // Rows on the sheet are keyed by day + member, and the marks
                // table has no class column — so "was on this class's sheet"
                // can only be approximated by the packet's OWN year's
                // enrolments: anyone enrolled in this class during the
                // packet's academic year (any status, so members who have
                // since transferred or completed keep their mark on the
                // review screen). Selecting by "member is in this class
                // TODAY" alone would erase anyone who has since moved; the
                // old EXISTS form was not correlated to the member and let
                // EVERY mark of the date into this class's review.
                $yearId = self::packetYear($conn, $date, false, $classId);
                if ($yearId <= 0) {
                    $yearId = (int)\App\Services\MezmurClassService::currentYear($conn)['id'];
                }
                $stmt = $conn->prepare(
                    "SELECT a.member_id, a.status, a.notes,
                            m.student_name, m.father_name, m.member_code
                       FROM mezmur_attendance a
                       JOIN members m ON m.id = a.member_id
                      WHERE a.attendance_date = ?
                        AND a.member_id IN (
                            SELECT ce.member_id FROM class_enrollments ce
                             WHERE ce.class_id = ?
                               AND ce.academic_year_id = ?)
                      ORDER BY m.student_name, m.father_name
                      LIMIT 100000");
                if (!$stmt) {
                    return [];
                }
                $stmt->bind_param('sii', $date, $classId, $yearId);
            }
            $stmt->execute();
            $rows = [];
            $r = $stmt->get_result();
            while ($row = $r->fetch_assoc()) {
                $rows[] = [
                    'member_id' => (int)$row['member_id'],
                    'student_name' => $row['student_name'] ?? '',
                    'father_name' => $row['father_name'] ?? '',
                    'member_code' => $row['member_code'] ?? '',
                    'status' => $row['status'] ?? '',
                    'notes' => $row['notes'] ?? '',
                ];
            }
            $stmt->close();
            return $rows;
        } catch (\Throwable $e) {
            return [];
        }
    }

    /**
     * The academic year a packet belongs to (0 when unknown).
     *
     * The Unassigned roster is "no active enrolment IN THAT YEAR", so the year
     * is a filter, not decoration — without it the bucket would be computed
     * against whatever year happens to be current when the reviewer looks.
     */
    private static function packetYear(\mysqli $conn, string $date, bool $unassigned, ?int $classId = null): int
    {
        try {
            $sql = "SELECT academic_year_id FROM mezmur_submissions
                  WHERE attendance_date = ? AND is_unassigned = ?";
            $types = 'si';
            $params = [$date, $unassigned ? 1 : 0];
            if (!$unassigned && $classId !== null) {
                // Class packets must resolve THEIR class's year, not the
                // year of whichever packet happens to be newest that date.
                $sql .= ' AND class_id = ?';
                $types .= 'i';
                $params[] = $classId;
            }
            $sql .= ' ORDER BY id DESC LIMIT 1';
            $stmt = $conn->prepare($sql);
            if (!$stmt) {
                return 0;
            }
            $stmt->bind_param($types, ...$params);
            $stmt->execute();
            $row = $stmt->get_result()->fetch_assoc();
            $stmt->close();
            return $row ? (int)$row['academic_year_id'] : 0;
        } catch (\Throwable $e) {
            return 0;
        }
    }

    public static function countsFromRecords(array $records): array
    {
        $out = ['present' => 0, 'absent' => 0, 'late' => 0, 'excused' => 0, 'member_count' => 0];
        foreach ($records as $rec) {
            if (!is_array($rec)) {
                continue;
            }
            $st = strtolower(trim((string)($rec['status'] ?? '')));
            if (isset($out[$st])) {
                $out[$st]++;
                $out['member_count']++;
            }
        }
        return $out;
    }

    /**
     * Inbox insight strip (edu Submissions parity): counts per state
     * plus today's marks. Two bounded queries on indexed columns —
     * safe at scale, computed on demand (no stale caches).
     */
    public static function packetStats(\mysqli $conn): array
    {
        $stats = [
            'drafts' => 0, 'submitted' => 0, 'approved' => 0, 'returned' => 0, 'rejected' => 0,
            'today_packets' => 0, 'today_present' => 0, 'today_absent' => 0, 'today_late' => 0,
        ];
        try {
            $res = $conn->query(
                "SELECT status, COUNT(*) c FROM mezmur_submissions GROUP BY status"
            );
            if ($res) {
                while ($row = $res->fetch_assoc()) {
                    $st = self::normalizeStatus($row['status']);
                    if ($st === self::STATUS_INCOMPLETE) $st = self::STATUS_DRAFT;
                    if ($st === self::STATUS_DRAFT) $stats['drafts'] += (int)$row['c'];
                    elseif ($st === self::STATUS_SUBMITTED) $stats['submitted'] = (int)$row['c'];
                    elseif ($st === self::STATUS_APPROVED) $stats['approved'] = (int)$row['c'];
                    elseif ($st === self::STATUS_REVISION) $stats['returned'] = (int)$row['c'];
                    elseif ($st === self::STATUS_REJECTED) $stats['rejected'] = (int)$row['c'];
                }
            }
            $stmt = $conn->prepare(
                "SELECT COUNT(*) packets,
                        COALESCE(SUM(present_count),0) p,
                        COALESCE(SUM(absent_count),0) a,
                        COALESCE(SUM(late_count),0) l
                 FROM mezmur_submissions WHERE attendance_date = CURDATE()"
            );
            $stmt->execute();
            $row = $stmt->get_result()->fetch_assoc();
            if ($row) {
                $stats['today_packets'] = (int)$row['packets'];
                $stats['today_present'] = (int)$row['p'];
                $stats['today_absent'] = (int)$row['a'];
                $stats['today_late'] = (int)$row['l'];
            }
        } catch (\Throwable $e) {
            // Stats are decorative — a failure must never break the inbox.
        }
        return $stats;
    }

    /**
     * One label for one packet, so no caller has to re-derive it.
     *
     * Three cases, and they must stay visually distinct:
     *   - the Unassigned bucket  → "Unassigned"
     *   - a class packet         → the class name
     *   - a legacy packet        → its section, marked as legacy
     *
     * The legacy marker matters: the department is told which sheets were
     * taken before sql/109 rather than being shown a section name that looks
     * like a class. Marks are never re-attributed, so the label has to say
     * what the record actually is.
     */
    /** Strings a reviewer sees when the data cannot supply one. */
    private const LABEL_UNASSIGNED = 'Unassigned';
    private const LABEL_LEGACY_EMPTY = 'Section (legacy)';
    private const LABEL_CLASS_FALLBACK = 'Class';

    private static function displayLabel(string $className, bool $unassigned,
                                         bool $legacy, string $section): string
    {
        if ($unassigned) {
            return self::LABEL_UNASSIGNED;
        }
        if ($legacy) {
            $name = trim($section);
            return $name === '' ? self::LABEL_LEGACY_EMPTY : $name;
        }
        return $className === '' ? self::LABEL_CLASS_FALLBACK : $className;
    }

    private static function presentRow(array $row): array
    {
        $status = self::normalizeStatus($row['status'] ?? '');
        $uiStatus = ($status === self::STATUS_INCOMPLETE) ? self::STATUS_DRAFT : $status;
        // The class axis (sql/109). `is_unassigned` makes the bucket a real
        // packet rather than "a packet with no class", and `class_id` 0 is the
        // same spelling the client uses so the two can be compared directly.
        $classId = isset($row['class_id']) ? (int)$row['class_id'] : null;
        $unassigned = ((int)($row['is_unassigned'] ?? 0)) === 1;
        $className = (string)($row['class_name'] ?? '');
        if ($className === '' && $unassigned) {
            $className = 'Unassigned';
        }
        // Legacy packets predate classes entirely: they keep their section.
        $legacy = ($classId === null && !$unassigned);
        return [
            'id' => (int)$row['id'],
            'attendance_date' => $row['attendance_date'] ?? null,
            // Kept for the legacy section view and for older clients.
            'section' => $row['section'] ?? '',
            // The axis the department now reads. Never null: a legacy packet
            // reports is_unassigned=0 and class_id=null, which is unambiguous.
            'class_id' => $unassigned ? 0 : $classId,
            'is_unassigned' => $unassigned,
            'is_legacy_section' => $legacy,
            'academic_year_id' => isset($row['academic_year_id'])
                ? (int)$row['academic_year_id'] : null,
            'class_name' => $className,
            'class_code' => (string)($row['class_code'] ?? ''),
            'class_section' => (string)($row['class_section'] ?? ''),
            // What the table's Class column should print, decided on the
            // server so the web console and any other reader cannot disagree.
            //
            // Deliberately NOT named `class_label`: the class LIST response
            // uses class_name/class_code, and a second spelling of the same
            // idea is how the two drift apart. This is a display string for a
            // packet, not a field of a class.
            'display_label' => self::displayLabel($className, $unassigned, $legacy,
                (string)($row['section'] ?? '')),
            'taker_id' => isset($row['taker_id']) ? (int)$row['taker_id'] : null,
            'status' => $uiStatus,
            'status_label' => self::statusLabel($uiStatus),
            'member_count' => (int)($row['member_count'] ?? 0),
            'present_count' => (int)($row['present_count'] ?? 0),
            'late_count' => (int)($row['late_count'] ?? 0),
            'absent_count' => (int)($row['absent_count'] ?? 0),
            'excused_count' => (int)($row['excused_count'] ?? 0),
            'submitted_at' => $row['submitted_at'] ?? null,
            'reviewed_by' => isset($row['reviewed_by']) ? (int)$row['reviewed_by'] : null,
            'reviewed_at' => $row['reviewed_at'] ?? null,
            'review_notes' => $row['review_notes'] ?? null,
            'created_at' => $row['created_at'] ?? null,
            'updated_at' => $row['updated_at'] ?? null,
            'taker_name' => $row['taker_name'] ?? '',
            'reviewer_name' => $row['reviewer_name'] ?? '',
        ];
    }
}
