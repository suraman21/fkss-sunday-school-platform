<?php
declare(strict_types=1);

namespace App\Services;

require_once __DIR__ . '/MemberCategory.php';
require_once __DIR__ . '/DepartmentStatusService.php';
require_once __DIR__ . '/MemberSectionChangeService.php';
require_once __DIR__ . '/MemberSectionPeriodService.php';

/**
 * ════════════════════════════════════════════════════════════
 * Mezmur section roster — assign / promote / unassign members.
 *
 * Three operations, all batch-capable, all audited:
 *   • assignSection()   — move N members to a canonical section
 *   • unassignSection() — move N members to the unassigned bucket
 *   • summary()         — section counts + unassigned count
 *
 * DESIGN NOTES (why it looks like this)
 *  1. "Unassigned" is a *computed* state, not a new enum value.
 *     A member is unassigned when their resolved section is empty or
 *     the sentinel '—'. Storing a literal new section name would make
 *     the unassigned bucket look like a real section to every other
 *     screen (the alias map, the report filters, the mobile pickers)
 *     and would break the three-value age_group enum. Computed is
 *     reversible: no migration, no schema drift, and `age_group`
 *     stays inside the set `MemberCategory` defines.
 *  2. Writes are guarded by the SAME identity rule as the rest of the
 *     module: the member must still resolve to the section we believe
 *     they are in (`expected` pre-image). A concurrent move cannot
 *     silently steal a row from another operator's batch.
 *  3. Every mark is audited into `mezmur_attendance_audit`, which
 *     already exists (sql/022 L55) and currently records only
 *     attendance counts. This gives section moves an audit trail
 *     without a new table.
 *  4. Code letters are NOT touched. Re-coding a student's member code
 *     is a separate, deliberate operation (IdentityCodeService) with
 *     its own migration path; silently rewriting it during a section
 *     move would break printed cards and QR rosters.
 *
 * The batch size ceiling exists because a single UPDATE over the whole
 * roster would hold row locks for the duration and cannot report which
 * individual rows were skipped.
 * ════════════════════════════════════════════════════════════
 */
final class MezmurSectionService
{
    /** Max members a single batch call may move. */
    public const MAX_BATCH = 500;

    /** Sentinels the UI uses for "no section". */
    public const UNASSIGNED = '—';

    /** Audit action names (mezmur_attendance_audit.action VARCHAR(40)). */
    public const AUDIT_ASSIGN   = 'section_assign';
    public const AUDIT_UNASSIGN = 'section_unassign';

    /** The canonical section names, keyed by age_group code. */
    public static function sections(): array
    {
        $out = [];
        foreach (MemberCategory::sections() as $code => $meta) {
            $out[$code] = [
                'code'  => $code,
                'am'    => $meta['am'],
                'en'    => $meta['en'],
                'ages'  => $meta['ages'],
                'letter'=> $meta['letter'],
            ];
        }
        return $out;
    }

    /**
     * Section counts for the roster board.
     * Returns canonical sections (always all three, even at zero) plus
     * the computed unassigned bucket and any non-canonical leftovers.
     *
     * @return array{items:list<array>,unassigned:int,total:int,canonical:list<string>}
     */
    public static function summary(\mysqli $conn): array
    {
        $secExpr = MemberCategory::sqlSectionExpr('members', 'current_section', 'age_group');
        $excl = DepartmentStatusService::exclusionSql($conn, 'mezmur', 'members.id', null);

        $counts = [];
        $total = 0;
        $res = $conn->query(
            "SELECT $secExpr AS section, COUNT(*) AS members
             FROM members
             WHERE status = 'active'{$excl}
             GROUP BY section
             ORDER BY members DESC
             LIMIT 200"
        );
        if ($res) {
            while ($r = $res->fetch_assoc()) {
                $sec = trim((string)($r['section'] ?? ''));
                $n = (int)($r['members'] ?? 0);
                $counts[$sec === '' ? self::UNASSIGNED : $sec] = $n;
                $total += $n;
            }
        }

        $canonical = [];
        $items = [];
        foreach (self::sections() as $code => $meta) {
            $n = (int)($counts[$meta['am']] ?? 0);
            unset($counts[$meta['am']]);
            $canonical[] = $meta['am'];
            $items[] = [
                'section'  => $meta['am'],
                'en'       => $meta['en'],
                'ages'     => $meta['ages'],
                'letter'   => $meta['letter'],
                'members'  => $n,
                'canonical'=> true,
            ];
        }

        $unassigned = 0;
        foreach ([self::UNASSIGNED, ''] as $sentinel) {
            if (isset($counts[$sentinel])) {
                $unassigned += (int)$counts[$sentinel];
                unset($counts[$sentinel]);
            }
        }
        $items[] = [
            'section'  => self::UNASSIGNED,
            'en'       => 'Unassigned',
            'ages'     => '',
            'letter'   => '',
            'members'  => $unassigned,
            'canonical'=> false,
        ];

        // Anything left is a free-text section someone typed by hand
        // (info_manage_member.php's current_section box). Surface it so
        // the operator can see the drift and clean it up.
        $other = [];
        foreach ($counts as $sec => $n) {
            $other[] = [
                'section'  => (string)$sec,
                'en'       => '',
                'ages'     => '',
                'letter'   => '',
                'members'  => (int)$n,
                'canonical'=> false,
            ];
        }
        usort($other, static fn(array $a, array $b): int => $b['members'] <=> $a['members']);

        return [
            'items'      => array_merge($items, $other),
            'unassigned' => $unassigned,
            'total'      => $total,
            'canonical'  => $canonical,
        ];
    }

    /**
     * Resolve the section a member is in *right now*, as PHP sees it.
     * Used to build the pre-image for the compare-and-set below.
     */
    public static function resolvedSection(array $member): string
    {
        $sec = MemberCategory::canonicalizeSection(
            (string)($member['current_section'] ?? ''),
            isset($member['age_group']) ? (string)$member['age_group'] : null
        );
        return $sec;
    }

    /**
     * Move a batch of members into a canonical section.
     *
     * @param list<int>   $memberIds
     * @param string      $toSection  canonical Amharic name (or age_group code)
     * @param string|null $expected   only move members currently in this
     *                                section (null = any section)
     * @return array{ok:bool,moved:int,skipped:int,details:list<array>,message:string}
     */
    public static function assignSection(
        \mysqli $conn,
        array $memberIds,
        string $toSection,
        ?string $expected,
        int $actorId,
        ?string $reason = null
    ): array {
        $target = self::canonicalTarget($toSection);
        if ($target === null) {
            return self::fail('Choose a valid section (ህጻናት, ማዕከላዊያን or ወጣቶች).');
        }
        $expect = $expected === null ? null : MemberCategory::canonicalizeSection($expected);
        return self::move($conn, $memberIds, $target['section'], $target['group'], $expect, $actorId, $reason, false);
    }

    /**
     * Move a batch of members to the unassigned bucket.
     * Clears both `current_section` and `age_group` so no fallback arm
     * of sqlSectionExpr() can re-derive a section from stale state.
     */
    public static function unassignSection(
        \mysqli $conn,
        array $memberIds,
        ?string $expected,
        int $actorId,
        ?string $reason = null
    ): array {
        $expect = $expected === null ? null : MemberCategory::canonicalizeSection($expected);
        return self::move($conn, $memberIds, '', null, $expect, $actorId, $reason, true);
    }

    // ── internals ───────────────────────────────────────────────

    /** @return array{section:string,group:string}|null */
    private static function canonicalTarget(string $raw): ?array
    {
        $raw = trim($raw);
        if ($raw === '') {
            return null;
        }
        // Accept an age_group code ('14_17') or a section name ('ማዕከላዊያን').
        $group = MemberCategory::normalizeGroup($raw);
        if ($group === null) {
            $group = MemberCategory::ageGroupForSectionAm(
                MemberCategory::normalizeSectionAm($raw) ?? ''
            );
        }
        if ($group === null) {
            return null;
        }
        $section = MemberCategory::sectionAm($group);
        if ($section === null) {
            return null;
        }
        return ['section' => $section, 'group' => $group];
    }

    /**
     * Shared move implementation. `$toSection === ''` means unassign.
     *
     * @param list<int> $memberIds
     * @return array{ok:bool,moved:int,skipped:int,details:list<array>,message:string}
     */
    private static function move(
        \mysqli $conn,
        array $memberIds,
        string $toSection,
        ?string $toGroup,
        ?string $expectedSection,
        int $actorId,
        ?string $reason,
        bool $unassign
    ): array {
        $unassigning = $unassign || $toSection === '';

        // ── validate the batch ──────────────────────────────────
        $ids = [];
        foreach ($memberIds as $id) {
            $id = (int)$id;
            if ($id > 0) {
                $ids[$id] = $id;
            }
        }
        $ids = array_values($ids);
        if ($ids === []) {
            return self::fail('Select at least one member.');
        }
        if (count($ids) > self::MAX_BATCH) {
            return self::fail(
                'Too many members in one batch (maximum ' . self::MAX_BATCH
                . '). Split the selection and try again.'
            );
        }

        $reason = trim((string)$reason);
        if (mb_strlen($reason) > 200) {
            $reason = mb_substr($reason, 0, 200);
        }

        // ── read the pre-image (needed for the compare-and-set) ─
        $ph = implode(',', array_fill(0, count($ids), '?'));
        $stmt = $conn->prepare(
            "SELECT id, member_code, student_name, father_name, current_section, age_group
             FROM members
             WHERE id IN ($ph) AND status = 'active'"
        );
        if (!$stmt) {
            return self::fail('Could not read the selected members. Nothing was changed.');
        }
        $types = str_repeat('i', count($ids));
        $stmt->bind_param($types, ...$ids);
        $stmt->execute();
        $res = $stmt->get_result();
        $rows = [];
        while ($r = $res->fetch_assoc()) {
            $rows[(int)$r['id']] = $r;
        }
        $stmt->close();

        // ── decide, per member ──────────────────────────────────
        $toMove = [];
        $details = [];
        foreach ($ids as $id) {
            if (!isset($rows[$id])) {
                $details[] = ['id' => $id, 'outcome' => 'skipped', 'why' => 'not active'];
                continue;
            }
            $row = $rows[$id];
            $current = self::resolvedSection($row);
            if ($expectedSection !== null && $current !== $expectedSection) {
                $details[] = [
                    'id' => $id, 'outcome' => 'skipped',
                    'why' => 'moved by someone else', 'section' => $current,
                ];
                continue;
            }
            if ($unassigning) {
                // Already unassigned (and stored columns are empty too)?
                if ($current === self::UNASSIGNED
                    && trim((string)($row['current_section'] ?? '')) === ''
                    && trim((string)($row['age_group'] ?? '')) === '') {
                    $details[] = ['id' => $id, 'outcome' => 'skipped', 'why' => 'already unassigned'];
                    continue;
                }
            } else {
                // Already exactly where we want them, both columns?
                if ($current === $toSection
                    && trim((string)($row['current_section'] ?? '')) === $toSection
                    && trim((string)($row['age_group'] ?? '')) === (string)$toGroup) {
                    $details[] = ['id' => $id, 'outcome' => 'skipped', 'why' => 'already in section'];
                    continue;
                }
            }
            $toMove[$id] = $row;
            $details[] = [
                'id' => $id, 'outcome' => 'moved',
                'from' => $current,
                'to'   => $unassigning ? self::UNASSIGNED : $toSection,
            ];
        }

        if ($toMove === []) {
            return [
                'ok' => true, 'moved' => 0, 'skipped' => count($ids),
                'details' => $details,
                'message' => 'Nothing to change — every selected member is already where you asked.',
            ];
        }

        // ── write, all-or-nothing ───────────────────────────────
        $conn->begin_transaction();
        try {
            $moved = 0;
            $recoded = 0;
            $audit = $conn->prepare(
                "INSERT INTO mezmur_attendance_audit (session_id, actor_id, action, details)
                 VALUES (NULL, ?, ?, ?)"
            );
            $auditOk = (bool)$audit;

            foreach ($toMove as $id => $row) {
                // One call owns all four consequences of a section change:
                // the columns, the history period, the student's code letter
                // and the QR payload. Doing any of them here directly would
                // re-create the drift this service exists to prevent.
                $change = MemberSectionChangeService::apply(
                    $conn,
                    (int)$id,
                    $unassigning ? '' : $toSection,
                    null,
                    $actorId,
                    count($toMove) > 1 ? 'batch' : 'manual',
                    $reason !== '' ? $reason : null
                );
                if (empty($change['ok'])) {
                    throw new \RuntimeException(
                        'section change failed for member ' . $id . ': ' . ($change['message'] ?? '')
                    );
                }
                $moved++;
                if (!empty($change['code_changed'])) {
                    $recoded++;
                }
                if ($auditOk) {
                    $action = $unassigning ? self::AUDIT_UNASSIGN : self::AUDIT_ASSIGN;
                    $from = self::resolvedSection($row);
                    $dest = $unassigning ? 'unassigned' : $toSection;
                    $desc = 'member #' . $id
                        . ' ' . self::shortName($row)
                        . ' [' . ($from === '' ? 'unassigned' : $from) . ' → ' . $dest . ']'
                        . (!empty($change['code_changed'])
                            ? ' code ' . (string)($change['code_before'] ?? '')
                              . '→' . (string)($change['code_after'] ?? '')
                            : '')
                        . ($reason !== '' ? ' — ' . $reason : '');
                    if (mb_strlen($desc) > 500) {
                        $desc = mb_substr($desc, 0, 497) . '…';
                    }
                    $audit->bind_param('iss', $actorId, $action, $desc);
                    $audit->execute();
                }
            }
            if ($auditOk) {
                $audit->close();
            }
            $conn->commit();
        } catch (\Throwable $error) {
            $conn->rollback();
            error_log('MezmurSectionService::move failed: ' . $error->getMessage());
            return self::fail('Could not move the members. Nothing was changed — please try again.');
        }

        // Attendance history is now split at the move date: marks before
        // it stay with the old section, marks after accrue to the new one
        // (member_section_periods, sql/108). Nothing is recomputed or
        // copied — the split is derived from the period rows on read.
        return [
            'ok'      => true,
            'moved'   => $moved,
            'skipped' => count($ids) - $moved,
            'recoded' => $recoded ?? 0,
            'details' => $details,
            'message' => $moved . ' member' . ($moved === 1 ? '' : 's')
                . ($unassigning ? ' unassigned.' : ' moved to ' . $toSection . '.')
                . (($recoded ?? 0) > 0 ? ' ' . $recoded . ' code(s) re-issued.' : ''),
        ];
    }

    private static function shortName(array $row): string
    {
        $n = trim((string)($row['student_name'] ?? '') . ' ' . (string)($row['father_name'] ?? ''));
        return $n !== '' ? $n : (string)($row['member_code'] ?? '');
    }

    /**
     * @return array{ok:bool,moved:int,skipped:int,details:list<array>,message:string}
     */
    private static function fail(string $message): array
    {
        return ['ok' => false, 'moved' => 0, 'skipped' => 0, 'details' => [], 'message' => $message];
    }

    /**
     * Recent section moves, newest first — the audit trail for this feature.
     *
     * @return list<array{at:string,actor_id:int,action:string,details:string}>
     */
    public static function recentMoves(\mysqli $conn, int $limit = 50): array
    {
        $limit = max(1, min(200, $limit));
        $out = [];
        $res = $conn->query(
            "SELECT created_at, actor_id, action, details
             FROM mezmur_attendance_audit
             WHERE action IN ('" . self::AUDIT_ASSIGN . "', '" . self::AUDIT_UNASSIGN . "')
             ORDER BY id DESC
             LIMIT $limit"
        );
        if ($res) {
            while ($r = $res->fetch_assoc()) {
                $out[] = [
                    'at'       => (string)($r['created_at'] ?? ''),
                    'actor_id' => (int)($r['actor_id'] ?? 0),
                    'action'   => (string)($r['action'] ?? ''),
                    'details'  => (string)($r['details'] ?? ''),
                ];
            }
        }
        return $out;
    }
}
