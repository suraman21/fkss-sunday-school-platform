<?php
declare(strict_types=1);

namespace App\Services;

require_once __DIR__ . '/MemberCategory.php';

/**
 * ════════════════════════════════════════════════════════════════
 * Member section periods — point-in-time section membership.
 *
 * WHY THIS EXISTS
 *   `members.current_section` is a single mutable value. Every
 *   section-scoped reader resolves section from it AT READ TIME, so a
 *   move silently re-attributes the member's whole attendance history
 *   to the new section. This service records each contiguous stay in a
 *   section as a row in `member_section_periods` (sql/108) and answers
 *   "which section was this member in on date X?".
 *
 * CONVENTIONS
 *   • Half-open intervals: a period covers [started_at, ended_at).
 *     A mark on the closing date belongs to the NEXT period. This matches
 *     `member_department_periods` (sql/071) and DepartmentStatusService.
 *   • `ended_at IS NULL` = current period.
 *   • A member with no rows is treated as "current section for all time",
 *     so pre-108 data and un-backfilled members keep working.
 *
 * All SQL here is mysqli + prepared statements; the only interpolated
 * values are validated integers and a canonical section name that has
 * passed MemberCategory.
 * ════════════════════════════════════════════════════════════════
 */
final class MemberSectionPeriodService
{
    public const TABLE = 'member_section_periods';

    /** @var array<int,bool> table-presence cache, per connection. */
    private static array $tableCache = [];

    public static function tableExists(\mysqli $conn): bool
    {
        $key = spl_object_id($conn);
        if (!array_key_exists($key, self::$tableCache)) {
            $exists = false;
            try {
                $res = $conn->query("SHOW TABLES LIKE '" . self::TABLE . "'");
                $exists = $res && $res->num_rows > 0;
            } catch (\Throwable $error) {
                $exists = false;
            }
            self::$tableCache[$key] = $exists;
        }
        return self::$tableCache[$key];
    }

    /** Test hook: forget the cached table lookup. */
    public static function resetCache(): void
    {
        self::$tableCache = [];
    }

    /**
     * Start a new period for a member, closing any open one.
     *
     * MUST be called inside the caller's transaction — it is part of the
     * same unit of work as the `members` UPDATE. Returns false (without
     * throwing) when the history table is absent, so a deployment that has
     * not run sql/108 keeps working on current state alone.
     */
    public static function openPeriod(
        \mysqli $conn,
        int $memberId,
        string $sectionName,
        ?string $ageGroupCode,
        string $effectiveFrom,
        ?int $actorId,
        string $source = 'manual',
        ?string $reason = null
    ): bool {
        if (!self::tableExists($conn) || $memberId <= 0) {
            return false;
        }
        // Only real sections get a period. '—' / '' means "no section",
        // which is represented by the ABSENCE of an open period.
        $sectionName = trim($sectionName);
        if ($sectionName === '' || $sectionName === '—') {
            return self::closeOpenPeriod($conn, $memberId, $effectiveFrom);
        }

        // Close the open period the day before the new one starts, so the
        // two intervals never overlap and never leave a gap.
        self::closeOpenPeriod($conn, $memberId, $effectiveFrom);

        $started = self::normaliseDate($effectiveFrom);
        $stmt = $conn->prepare(
            'INSERT INTO ' . self::TABLE . '
                (member_id, section_name, age_group_code, started_at, ended_at, source, changed_by, reason)
             VALUES (?, ?, ?, ?, NULL, ?, ?, ?)'
        );
        if (!$stmt) {
            return false;
        }
        $group = $ageGroupCode !== null ? (string)$ageGroupCode : '';
        $src = in_array($source, ['backfill', 'manual', 'batch', 'import', 'rollout'], true) ? $source : 'manual';
        $why = $reason !== null ? mb_substr(trim($reason), 0, 200) : null;
        $actor = $actorId !== null && $actorId > 0 ? $actorId : null;
        $stmt->bind_param('issssis', $memberId, $sectionName, $group, $started, $src, $actor, $why);
        $ok = $stmt->execute();
        $stmt->close();
        return (bool)$ok;
    }

    /**
     * Close the member's open period effective the given date (that date
     * is the first day WITHOUT a section). No-op when none is open.
     */
    public static function closeOpenPeriod(\mysqli $conn, int $memberId, string $effectiveFrom): bool
    {
        if (!self::tableExists($conn) || $memberId <= 0) {
            return false;
        }
        $date = self::normaliseDate($effectiveFrom);
        // If the open period started ON or AFTER the close date, the two
        // describe the same instant — drop the empty period instead of
        // storing a zero-length or inverted interval.
        $del = $conn->prepare(
            'DELETE FROM ' . self::TABLE . '
             WHERE member_id = ? AND ended_at IS NULL AND started_at >= ?'
        );
        if ($del) {
            $del->bind_param('is', $memberId, $date);
            $del->execute();
            $del->close();
        }
        $stmt = $conn->prepare(
            'UPDATE ' . self::TABLE . '
             SET ended_at = ?
             WHERE member_id = ? AND ended_at IS NULL AND started_at < ?'
        );
        if (!$stmt) {
            return false;
        }
        $stmt->bind_param('sis', $date, $memberId, $date);
        $ok = $stmt->execute();
        $stmt->close();
        return (bool)$ok;
    }

    /**
     * Periods for one member, newest first — the profile record.
     *
     * @return list<array{section:string,age_group:string,start:string,end:?string,current:bool,source:string,reason:?string}>
     */
    public static function forMember(\mysqli $conn, int $memberId): array
    {
        if (!self::tableExists($conn)) {
            return [];
        }
        $stmt = $conn->prepare(
            'SELECT section_name, age_group_code, started_at, ended_at, source, reason
             FROM ' . self::TABLE . '
             WHERE member_id = ?
             ORDER BY started_at DESC, id DESC'
        );
        if (!$stmt) {
            return [];
        }
        $stmt->bind_param('i', $memberId);
        $stmt->execute();
        $res = $stmt->get_result();
        $out = [];
        while ($r = $res->fetch_assoc()) {
            $out[] = [
                'section'   => (string)$r['section_name'],
                'age_group' => (string)($r['age_group_code'] ?? ''),
                'start'     => (string)$r['started_at'],
                'end'       => $r['ended_at'] !== null ? (string)$r['ended_at'] : null,
                'current'   => $r['ended_at'] === null,
                'source'    => (string)($r['source'] ?? ''),
                'reason'    => $r['reason'] !== null ? (string)$r['reason'] : null,
            ];
        }
        $stmt->close();
        return $out;
    }

    /**
     * Which section was the member in on $onDate?
     * Returns null when no period covers the date (caller decides whether
     * to fall back to current state — see resolveForDate()).
     */
    public static function sectionOn(\mysqli $conn, int $memberId, string $onDate): ?string
    {
        if (!self::tableExists($conn)) {
            return null;
        }
        $date = self::normaliseDate($onDate);
        $stmt = $conn->prepare(
            'SELECT section_name FROM ' . self::TABLE . '
             WHERE member_id = ?
               AND started_at <= ?
               AND (ended_at IS NULL OR ended_at > ?)
             ORDER BY started_at DESC
             LIMIT 1'
        );
        if (!$stmt) {
            return null;
        }
        $stmt->bind_param('iss', $memberId, $date, $date);
        $stmt->execute();
        $row = $stmt->get_result()->fetch_assoc();
        $stmt->close();
        return $row ? (string)$row['section_name'] : null;
    }

    /**
     * SQL expression that resolves the section a mark belongs to, for use
     * in an analytics query that has `a.member_id` and `a.attendance_date`
     * in scope. Falls back to the member's CURRENT section when no period
     * covers the date (pre-108 history, or a member never backfilled).
     *
     * Returns '' when the table does not exist, so callers can splice it
     * inline and degrade to today's behaviour.
     */
    public static function sectionOnDateSql(\mysqli $conn, string $memberIdExpr, string $dateExpr): string
    {
        if (!self::tableExists($conn)) {
            return '';
        }
        // Validated identifiers only — never user input.
        if (!preg_match('/^[A-Za-z_][A-Za-z0-9_]*(\.[A-Za-z_][A-Za-z0-9_]*)?$/', $memberIdExpr)
            || !preg_match('/^[A-Za-z_][A-Za-z0-9_]*(\.[A-Za-z_][A-Za-z0-9_]*)?$/', $dateExpr)) {
            return '';
        }
        // Canonicalise the stored period name through the SAME alias map the
        // live query uses, and return a real NULL (not the '—' sentinel) when
        // the row holds nothing recognisable — otherwise COALESCE would stop
        // at '—' and the member would lose their current-section fallback.
        $periodName = MemberCategory::sqlSectionExpr('p', 'section_name', 'age_group_code', false);
        return "COALESCE(
            (SELECT {$periodName} FROM " . self::TABLE . " p
              WHERE p.member_id = {$memberIdExpr}
                AND p.started_at <= {$dateExpr}
                AND (p.ended_at IS NULL OR p.ended_at > {$dateExpr})
              ORDER BY p.started_at DESC LIMIT 1),
            " . MemberCategory::sqlSectionExpr('m', 'current_section', 'age_group') . "
        )";
    }

    /**
     * Per-section attendance history for one member: how many marks they
     * earned in each section they have belonged to.
     *
     * This is the "profile record" view the department asked for — a
     * member shows ህጻናት: 18/26 and ማዕከላዊያን: 5/8 rather than one lifetime rate.
     *
     * @return list<array{section:string,from:string,to:?string,marks:int,attended:int,rate:?float}>
     */
    public static function attendanceBySection(\mysqli $conn, int $memberId): array
    {
        if (!self::tableExists($conn) || $memberId <= 0) {
            return [];
        }
        $periods = self::forMember($conn, $memberId);
        $out = [];
        foreach ($periods as $p) {
            $from = $p['start'];
            $to = $p['end']; // null = open
            // Count marks that fall inside [from, to).
            $sql = 'SELECT COUNT(*) AS marks,
                           COALESCE(SUM(a.status IN (\'present\',\'late\')), 0) AS attended
                    FROM mezmur_attendance a
                    WHERE a.member_id = ?
                      AND a.attendance_date >= ?';
            if ($to !== null) {
                $sql .= ' AND a.attendance_date < ?';
            }
            $stmt = $conn->prepare($sql);
            if (!$stmt) {
                continue;
            }
            if ($to !== null) {
                $stmt->bind_param('iss', $memberId, $from, $to);
            } else {
                $stmt->bind_param('is', $memberId, $from);
            }
            $stmt->execute();
            $r = $stmt->get_result()->fetch_assoc();
            $stmt->close();
            $marks = (int)($r['marks'] ?? 0);
            $attended = (int)($r['attended'] ?? 0);
            $out[] = [
                'section'  => $p['section'],
                'from'     => $from,
                'to'       => $to,
                'current'  => $p['current'],
                'marks'    => $marks,
                'attended' => $attended,
                'rate'     => $marks > 0 ? round($attended * 100.0 / $marks, 1) : null,
            ];
        }
        return $out;
    }

    /** Today in the app's timezone, as Y-m-d. */
    public static function today(): string
    {
        try {
            $now = new \DateTimeImmutable('now', new \DateTimeZone('Africa/Addis_Ababa'));
            return $now->format('Y-m-d');
        } catch (\Throwable $error) {
            return date('Y-m-d');
        }
    }

    private static function normaliseDate(string $date): string
    {
        $date = trim($date);
        if (preg_match('/^\d{4}-\d{2}-\d{2}$/', $date)
            && checkdate((int)substr($date, 5, 2), (int)substr($date, 8, 2), (int)substr($date, 0, 4))) {
            return $date;
        }
        return self::today();
    }
}
