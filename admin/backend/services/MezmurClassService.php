<?php
/**
 * ════════════════════════════════════════════════════════════════
 * MezmurClassService — class resolution for Mezmur attendance.
 *
 * Mezmur attendance is CLASS-based (sql/109): one sheet per
 * (date, class), exactly the way the takers work for Education,
 * instead of one sheet per age-bucket section.
 *
 * This class owns the "who is on which sheet" question and nothing
 * else. It is deliberately the ONLY place that answers it, so the
 * roster, the packet key and the inbox can never disagree.
 *
 * THE TWO BUCKETS
 *   • a CLASS      — members with an ACTIVE class_enrollments row in
 *                    the CURRENT academic year.
 *   • UNASSIGNED   — every other active member. This is a VIRTUAL
 *                    bucket (no `classes` row): it must be invisible to
 *                    Education's class pickers, timetables and
 *                    gradebook, so it exists only here, as
 *                    class_id = NULL + is_unassigned = 1.
 *
 * One member is on at most ONE class sheet per year — enforced by
 * `uq_one_active_class_per_year` (sql/109), not by this file. The
 * application guards are a backup, not the defence.
 *
 * A member with NO active enrolment is on the Unassigned sheet, not
 * on no sheet: the department must be able to see and mark them,
 * otherwise they accumulate no attendance and never raise an alert.
 *
 * All methods take an open \mysqli and use prepared statements. No
 * autoloader exists in this project — every class this file names is
 * required explicitly below.
 * ════════════════════════════════════════════════════════════════
 */

namespace App\Services;

require_once __DIR__ . '/DepartmentStatusService.php';
require_once __DIR__ . '/MemberPhotoMediaService.php';

/**
 * "Classes cannot be resolved" — fail LOUD, but do not leak schema.
 *
 * Owner decision (2026-12): class attendance depends on the current
 * academic year, so a deployment with no current year must refuse the
 * request instead of silently reporting every member as Unassigned.
 *
 * The distinction that matters for security:
 *   • clientMessage() is a fixed, admin-facing sentence naming the FIX.
 *     It is the only string permitted to reach the client.
 *   • getMessage() carries the diagnostic (which query, which count) and
 *     is for error_log only — it never appears in an HTTP response body.
 *
 * Reason codes are machine-stable so the client can branch (e.g. link
 * straight to the academic-year screen) without parsing prose.
 */
final class MezmurClassYearUnavailable extends \DomainException
{
    /** No academic_years row has is_current = 1. */
    public const NO_CURRENT_YEAR = 'NO_CURRENT_YEAR';
    /** More than one is_current row — the year lifecycle is corrupt. */
    public const MULTIPLE_CURRENT_YEARS = 'MULTIPLE_CURRENT_YEARS';
    /** academic_years is missing or unreadable (migration not applied). */
    public const YEAR_TABLES_MISSING = 'YEAR_TABLES_MISSING';

    /** Admin-facing remedy. Safe to render verbatim. */
    private const REMEDIES = [
        self::NO_CURRENT_YEAR =>
            'No academic year is marked current, so class attendance cannot be opened. '
            . 'Ask an administrator to activate the current academic year.',
        self::MULTIPLE_CURRENT_YEARS =>
            'More than one academic year is marked current, so class attendance cannot be opened. '
            . 'Ask an administrator to check the year lifecycle.',
        self::YEAR_TABLES_MISSING =>
            'This server is not ready for class attendance. '
            . 'Ask an administrator to apply the pending database migrations.',
    ];

    public function __construct(
        public readonly string $reason,
        public readonly string $diagnostic = ''
    ) {
        parent::__construct($diagnostic !== '' ? $diagnostic : $this->reason);
    }

    /** Diagnostic detail for error_log ONLY. Never send this to a client. */
    public function getDiagnostic(): string
    {
        return $this->diagnostic !== '' ? $this->diagnostic : $this->reason;
    }

    /** Machine-stable reason code for the client to branch on. */
    public function getReason(): string
    {
        return $this->reason;
    }

    /** The ONLY message allowed into an HTTP response body. */
    public function clientMessage(): string
    {
        return self::REMEDIES[$this->reason] ?? self::REMEDIES[self::NO_CURRENT_YEAR];
    }
}

final class MezmurClassService
{
    /** Enrolment status that puts a member on a class sheet. */
    public const ENROLLED_STATUS = 'active';

    /** The virtual bucket's wire value. Never a classes.id. */
    public const UNASSIGNED_ID = 0;

    /** Sort/label helpers reused from the section era so a class still
     *  reports the section it belongs to (classes.section). */
    private static ?string $photoColumnCache = null;

    // ── academic year ────────────────────────────────────────────

    /**
     * The ONE current academic year.
     *
     * Owner decision (2026-12): class attendance depends on the active
     * year, so a deployment with no current year must fail LOUDLY rather
     * than silently showing every member as Unassigned. AcademicYearActivation
     * already guarantees at most one is_current row, so "more than one" means
     * the lifecycle is corrupt and is worth reporting too.
     *
     * @return array{id:int,year_name:string,start_date:?string,end_date:?string}
     * @throws MezmurClassYearUnavailable when there is not exactly one current year
     */
    public static function currentYear(\mysqli $conn): array
    {
        $res = $conn->query(
            "SELECT id, year_name, start_date, end_date
               FROM academic_years
              WHERE is_current = 1
              ORDER BY id DESC"
        );
        if (!$res) {
            throw new MezmurClassYearUnavailable(
                MezmurClassYearUnavailable::YEAR_TABLES_MISSING,
                'academic_years unreadable: ' . (string)($conn->error ?? 'unknown')
            );
        }
        $rows = [];
        while ($r = $res->fetch_assoc()) {
            $rows[] = $r;
        }
        $res->free();

        if ($rows === []) {
            throw new MezmurClassYearUnavailable(
                MezmurClassYearUnavailable::NO_CURRENT_YEAR,
                'academic_years has zero is_current=1 rows'
            );
        }
        if (count($rows) > 1) {
            throw new MezmurClassYearUnavailable(
                MezmurClassYearUnavailable::MULTIPLE_CURRENT_YEARS,
                'academic_years has ' . count($rows) . ' is_current=1 rows'
            );
        }
        $y = $rows[0];
        return [
            'id'         => (int)$y['id'],
            'year_name'  => (string)($y['year_name'] ?? ''),
            'start_date' => $y['start_date'] !== null ? (string)$y['start_date'] : null,
            'end_date'   => $y['end_date'] !== null ? (string)$y['end_date'] : null,
        ];
    }

    /** Non-throwing probe for read-only screens that must degrade. */
    public static function currentYearOrNull(\mysqli $conn): ?array
    {
        try {
            return self::currentYear($conn);
        } catch (\Throwable $e) {
            return null;
        }
    }

    // ── photo column defence (same incident as MezmurAttendanceService) ──


    /**
     * R2 media-CDN absolute URL for a `photo_url` row value when the
     * media storage is configured; the value untouched otherwise, so a
     * deployment without R2 renders exactly as before. The DB keeps the
     * relative path in every case (backfill copies bytes, never rows).
     */
    private static function mapPhotoUrl(?string $photoUrl): ?string
    {
        if ($photoUrl === null || $photoUrl === '' || preg_match('#^https?://#i', $photoUrl)) {
            return $photoUrl;
        }
        $r2 = \App\Services\MemberPhotoMediaService::publicUrl($photoUrl);
        return $r2 !== '' ? $r2 : $photoUrl;
    }

    private static function photoSelectExpr(\mysqli $conn): string
    {
        if (self::$photoColumnCache === null) {
            $col = '';
            foreach (['photo_url', 'student_photo_path'] as $candidate) {
                try {
                    $r = $conn->query("SHOW COLUMNS FROM members LIKE '" . $candidate . "'");
                    if ($r && $r->fetch_assoc()) {
                        $col = $candidate;
                        $r->close();
                        break;
                    }
                    if ($r) {
                        $r->close();
                    }
                } catch (\Throwable $e) {
                    // keep probing
                }
            }
            self::$photoColumnCache = $col;
        }
        return self::$photoColumnCache !== ''
            ? self::$photoColumnCache . ' AS photo_url'
            : 'NULL AS photo_url';
    }

    // ── the class list ([Class ▾]) ───────────────────────────────

    /**
     * Active classes with their roster size for the current year, plus the
     * Unassigned bucket as one more entry so the picker never hides it.
     *
     * Returns the SAME entry shape for a class and for the bucket:
     *   {class_id, class_name, class_code, section, level_order,
     *    is_unassigned, members}
     * class_id = 0 and is_unassigned = true identify the bucket.
     *
     * @return list<array<string,mixed>>
     */
    public static function classListWithCounts(\mysqli $conn): array
    {
        $year = self::currentYear($conn);
        $yearId = (int)$year['id'];
        $excl = DepartmentStatusService::exclusionSql($conn, 'mezmur', 'm.id', null);

        $out = [];
        $stmt = $conn->prepare(
            "SELECT c.id, c.class_name, c.class_code, c.section, c.level_order,
                    COUNT(m.id) AS members
               FROM classes c
               LEFT JOIN class_enrollments ce
                      ON ce.class_id = c.id
                     AND ce.academic_year_id = ?
                     AND ce.status = 'active'
               LEFT JOIN members m
                      ON m.id = ce.member_id
                     AND m.status = 'active'{$excl}
              WHERE c.is_active = 1
              GROUP BY c.id, c.class_name, c.class_code, c.section, c.level_order
              ORDER BY c.level_order, c.class_name
              LIMIT 200"
        );
        if ($stmt) {
            $stmt->bind_param('i', $yearId);
            $stmt->execute();
            $r = $stmt->get_result();
            while ($row = $r->fetch_assoc()) {
                $out[] = [
                    'class_id'      => (int)$row['id'],
                    'class_name'    => (string)($row['class_name'] ?? ''),
                    'class_code'    => (string)($row['class_code'] ?? ''),
                    'section'       => (string)($row['section'] ?? ''),
                    'level_order'   => (int)($row['level_order'] ?? 0),
                    'is_unassigned' => false,
                    'members'       => (int)$row['members'],
                ];
            }
            $stmt->close();
        }

        $out[] = [
            'class_id'      => self::UNASSIGNED_ID,
            'class_name'    => self::unassignedLabel(),
            'class_code'    => 'UNASSIGNED',
            'section'       => '',
            'level_order'   => 999999,
            'is_unassigned' => true,
            'members'       => self::unassignedCount($conn, $yearId),
        ];

        return $out;
    }

    /** Display name for the virtual bucket. */
    public static function unassignedLabel(): string
    {
        return 'Unassigned';
    }

    /** Active, department-eligible members with NO active enrolment. */
    public static function unassignedCount(\mysqli $conn, ?int $yearId = null): int
    {
        try {
            if ($yearId === null) {
                $yearId = (int)self::currentYear($conn)['id'];
            }
        } catch (\Throwable $e) {
            return 0;
        }
        $excl = DepartmentStatusService::exclusionSql($conn, 'mezmur', 'm.id', null);
        $stmt = $conn->prepare(
            "SELECT COUNT(*) AS c
               FROM members m
              WHERE m.status = 'active'{$excl}
                AND NOT EXISTS (
                        SELECT 1 FROM class_enrollments ce
                         WHERE ce.member_id = m.id
                           AND ce.academic_year_id = ?
                           AND ce.status = 'active')"
        );
        if (!$stmt) {
            return 0;
        }
        $stmt->bind_param('i', $yearId);
        $stmt->execute();
        $row = $stmt->get_result()->fetch_assoc();
        $stmt->close();
        return (int)($row['c'] ?? 0);
    }

    // ── rosters ──────────────────────────────────────────────────

    /**
     * Members on one class's sheet.
     *
     * $onDate scopes the department-eligibility exclusion to that date
     * (Attendance alerting §11: a member inactive in Mezmur on the sheet
     * date is not on the sheet).
     *
     * @return list<array<string,mixed>>
     */
    public static function classRoster(\mysqli $conn, int $classId, ?string $onDate = null, ?int $yearId = null): array
    {
        if ($classId <= 0) {
            return self::unassignedRoster($conn, $onDate, $yearId);
        }
        if ($yearId === null) {
            $yearId = (int)self::currentYear($conn)['id'];
        }
        $photo = self::photoSelectExpr($conn);
        $excl = DepartmentStatusService::exclusionSql($conn, 'mezmur', 'm.id', $onDate);

        $stmt = $conn->prepare(
            "SELECT m.id, m.member_code, m.student_name, m.father_name, $photo
               FROM members m
               JOIN class_enrollments ce
                 ON ce.member_id = m.id
                AND ce.academic_year_id = ?
                AND ce.status = 'active'
               JOIN classes c ON c.id = ce.class_id AND c.is_active = 1
              WHERE m.status = 'active'{$excl}
                AND ce.class_id = ?
              ORDER BY m.student_name, m.father_name"
        );
        if (!$stmt) {
            return [];
        }
        $stmt->bind_param('ii', $yearId, $classId);
        $stmt->execute();
        $r = $stmt->get_result();
        $rows = [];
        while ($row = $r->fetch_assoc()) {
            $row['id'] = (int)$row['id'];
            $row['photo_url'] = self::mapPhotoUrl($row['photo_url'] ?? null);
            $rows[] = $row;
        }
        $stmt->close();
        return $rows;
    }

    /**
     * The Unassigned sheet: active, eligible members with no active
     * enrolment in the current year.
     *
     * @return list<array<string,mixed>>
     */
    public static function unassignedRoster(\mysqli $conn, ?string $onDate = null, ?int $yearId = null): array
    {
        if ($yearId === null) {
            $yearId = (int)self::currentYear($conn)['id'];
        }
        $photo = self::photoSelectExpr($conn);
        $excl = DepartmentStatusService::exclusionSql($conn, 'mezmur', 'm.id', $onDate);

        $stmt = $conn->prepare(
            "SELECT m.id, m.member_code, m.student_name, m.father_name, $photo
               FROM members m
              WHERE m.status = 'active'{$excl}
                AND NOT EXISTS (
                        SELECT 1 FROM class_enrollments ce
                         WHERE ce.member_id = m.id
                           AND ce.academic_year_id = ?
                           AND ce.status = 'active')
              ORDER BY m.student_name, m.father_name"
        );
        if (!$stmt) {
            return [];
        }
        $stmt->bind_param('i', $yearId);
        $stmt->execute();
        $r = $stmt->get_result();
        $rows = [];
        while ($row = $r->fetch_assoc()) {
            $row['id'] = (int)$row['id'];
            $row['photo_url'] = self::mapPhotoUrl($row['photo_url'] ?? null);
            $rows[] = $row;
        }
        $stmt->close();
        return $rows;
    }

    /** Roster for either bucket. $classId = 0 means Unassigned. */
    public static function roster(\mysqli $conn, int $classId, ?string $onDate = null): array
    {
        return $classId > 0
            ? self::classRoster($conn, $classId, $onDate)
            : self::unassignedRoster($conn, $onDate);
    }

    // ── marks ────────────────────────────────────────────────────

    /**
     * Marks for a set of members on one date: memberId => [status, notes].
     *
     * ONE implementation, deliberately here rather than in either packet
     * service: MezmurAttendanceService and MezmurSubmissionService both need
     * it, and neither may require the other (that would be a cycle). This
     * class already owns "who is on the sheet", so "what did they get" sits
     * naturally beside it.
     *
     * Notes are always a string ('' when NULL) so callers never have to
     * distinguish null from empty in the UI.
     *
     * @param list<int|string> $memberIds
     * @return array<int,array{status:string,notes:string}>
     */
    public static function marksForMembers(\mysqli $conn, string $date, array $memberIds): array
    {
        $memberIds = array_values(array_unique(array_filter(
            array_map('intval', $memberIds),
            static fn($i) => $i > 0
        )));
        if ($memberIds === []) {
            return [];
        }
        $placeholders = implode(',', array_fill(0, count($memberIds), '?'));
        $types  = 's' . str_repeat('i', count($memberIds));
        $params = array_merge([$date], $memberIds);
        $stmt = $conn->prepare(
            "SELECT member_id, status, notes FROM mezmur_attendance
              WHERE attendance_date = ? AND member_id IN ($placeholders)"
        );
        if (!$stmt) {
            return [];
        }
        $stmt->bind_param($types, ...$params);
        $stmt->execute();
        $r = $stmt->get_result();
        $out = [];
        while ($row = $r->fetch_assoc()) {
            $out[(int)$row['member_id']] = [
                'status' => (string)$row['status'],
                'notes'  => (string)($row['notes'] ?? ''),
            ];
        }
        $stmt->close();
        return $out;
    }

    /**
     * Members who were enrolled in this class during $yearId but are NOT
     * on the active roster now — the backdated-sheet view (BUG-7).
     *
     * The marks table has no class column, so "was on this sheet" can only
     * mean "held an enrolment in this class in the packet's year". They are
     * returned READ-ONLY: the write roster stays the active one, so a
     * transferred member can be SEEN on the historical sheet without two
     * sheets fighting over the same mark.
     *
     * @return list<array<string,mixed>> roster-shaped rows, active members excluded
     */
    public static function formerRoster(\mysqli $conn, int $classId, int $yearId, array $excludeIds = []): array
    {
        if ($classId <= 0 || $yearId <= 0) {
            return [];
        }
        $photo = self::photoSelectExpr($conn);
        $excl = DepartmentStatusService::exclusionSql($conn, 'mezmur', 'm.id', null);
        $stmt = $conn->prepare(
            "SELECT m.id, m.member_code, m.student_name, m.father_name, $photo
               FROM members m
               JOIN class_enrollments ce
                 ON ce.member_id = m.id
                AND ce.academic_year_id = ?
                AND ce.class_id = ?
              WHERE m.status = 'active'{$excl}
              ORDER BY m.student_name, m.father_name"
        );
        if (!$stmt) {
            return [];
        }
        $stmt->bind_param('ii', $yearId, $classId);
        $stmt->execute();
        $r = $stmt->get_result();
        $exclude = array_flip(array_map('intval', $excludeIds));
        $rows = [];
        while ($row = $r->fetch_assoc()) {
            $id = (int)$row['id'];
            if (isset($exclude[$id])) {
                continue; // still actively enrolled -> already on the roster
            }
            $row['id'] = $id;
            $row['outside_roster'] = true;
            $row['photo_url'] = self::mapPhotoUrl($row['photo_url'] ?? null);
            $rows[] = $row;
        }
        $stmt->close();
        return $rows;
    }

    // ── identity helpers ─────────────────────────────────────────

    /**
     * Resolve the class identity used on packets and in the UI. Returns null
     * for an unknown or inactive class, and the bucket identity for 0.
     *
     * @return array{class_id:int,class_name:string,class_code:string,section:string,is_unassigned:bool}|null
     */
    public static function identity(\mysqli $conn, int $classId): ?array
    {
        if ($classId === self::UNASSIGNED_ID) {
            return [
                'class_id'      => self::UNASSIGNED_ID,
                'class_name'    => self::unassignedLabel(),
                'class_code'    => 'UNASSIGNED',
                'section'       => '',
                'is_unassigned' => true,
            ];
        }
        if ($classId <= 0) {
            return null;
        }
        $stmt = $conn->prepare(
            "SELECT id, class_name, class_code, section, is_active
               FROM classes WHERE id = ? LIMIT 1"
        );
        if (!$stmt) {
            return null;
        }
        $stmt->bind_param('i', $classId);
        $stmt->execute();
        $row = $stmt->get_result()->fetch_assoc();
        $stmt->close();
        if (!$row || (int)$row['is_active'] !== 1) {
            return null;
        }
        return [
            'class_id'      => (int)$row['id'],
            'class_name'    => (string)($row['class_name'] ?? ''),
            'class_code'    => (string)($row['class_code'] ?? ''),
            'section'       => (string)($row['section'] ?? ''),
            'is_unassigned' => false,
        ];
    }

    /**
     * Which class a member is enrolled in for the current year, or 0 when
     * they are on the Unassigned bucket. Used by the packet writers to
     * validate that a submitted member really belongs to the sheet.
     */
    public static function classOfMember(\mysqli $conn, int $memberId, ?int $yearId = null): int
    {
        if ($memberId <= 0) {
            return 0;
        }
        if ($yearId === null) {
            try {
                $yearId = (int)self::currentYear($conn)['id'];
            } catch (\Throwable $e) {
                return 0;
            }
        }
        $stmt = $conn->prepare(
            "SELECT class_id FROM class_enrollments
              WHERE member_id = ? AND academic_year_id = ? AND status = 'active'
              ORDER BY id DESC LIMIT 1"
        );
        if (!$stmt) {
            return 0;
        }
        $stmt->bind_param('ii', $memberId, $yearId);
        $stmt->execute();
        $row = $stmt->get_result()->fetch_assoc();
        $stmt->close();
        return (int)($row['class_id'] ?? 0);
    }
}
