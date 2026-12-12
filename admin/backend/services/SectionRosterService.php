<?php
declare(strict_types=1);

namespace App\Services;

require_once __DIR__ . '/MemberCategory.php';
require_once __DIR__ . '/DepartmentStatusService.php';
require_once __DIR__ . '/MezmurSectionService.php';
require_once __DIR__ . '/MemberSearchService.php';
require_once __DIR__ . '/MemberPhotoMediaService.php';

/**
 * ════════════════════════════════════════════════════════════
 * Section roster — the ONE implementation shared by every
 * department dashboard that manages members by section.
 *
 * Departments: mezmur, hr, info.
 *
 * WHY THIS CLASS EXISTS
 *   The section roster was born in the Mezmur dashboard, but the
 *   sections it manages are not Mezmur's: MemberCategory::SECTION_META
 *   defines three GLOBAL age buckets (ህጻናት 7–13, ማዕከላዊያን 14–17,
 *   ወጣቶች 18+) that belong to the whole Sunday school. A member moved
 *   from ህጻናት to ማዕከላዊያን is in that section for everyone.
 *
 *   So HR and Information do not get a *copy* of the feature. They get
 *   the same feature, over the same rows, through the same code. There
 *   is exactly one roster: if Mezmur moves a member, HR's board shows
 *   the change on the next load, because it is the same data.
 *
 * WHAT LIVES HERE
 *   • the read path (board counts, paged roster, whole-bucket ids),
 *   • the permission model (which roles may move members),
 *   • a thin write facade.
 *
 * WHAT DOES NOT
 *   The write path itself stays in MezmurSectionService, which is
 *   already department-agnostic: it drives MemberSectionChangeService
 *   for columns + history period + code letter + QR, in one
 *   transaction, with a compare-and-set pre-image and a batch cap.
 *   Re-implementing any of that here would re-create the drift that
 *   service exists to prevent. We delegate, we do not duplicate.
 *
 * INVARIANTS (unchanged, and they apply to all three departments)
 *   • The member code is permanent identity. A section move NEVER
 *     re-letters it; it is printed beside a QR that encodes it.
 *   • "Unassigned" is computed (the sqlSectionExpr() ELSE arm '—'),
 *     never stored as a new enum value.
 *   • The shared core search engine is the ONLY search path. An
 *     unavailable engine is an honest error, never a LIKE substitute.
 *   • Every move is audited.
 * ════════════════════════════════════════════════════════════
 */
final class SectionRosterService
{
    /** Departments that may open the section roster. */
    public const DEPARTMENTS = ['mezmur', 'hr', 'info'];

    /**
     * The admin roles that may MOVE members, per department.
     *
     * super_admin / school_admin may always move — they are the
     * platform owners and the roster is the same global data.
     *
     * The department role is what makes a dashboard's own operators
     * able to do the job for their department. Note these are ROLES,
     * not departments: 'hr' is a department whose managing role is
     * 'hr_dept'. Keeping both spellings explicit here is what stops
     * an HR admin being silently refused by a Mezmur-owned check.
     */
    private const DEPT_ROLES = [
        'mezmur' => ['mezmur_dept'],
        'hr'     => ['hr_dept'],
        'info'   => ['info_dept'],
    ];

    /** Roles that may move members in ANY department. */
    private const GLOBAL_ROLES = ['super_admin', 'school_admin'];

    /** Max rows a single roster page may ask for. */
    public const MAX_PER_PAGE = 200;

    /** Min rows a single roster page may ask for. */
    public const MIN_PER_PAGE = 25;

    /** Default rows per page. */
    public const DEFAULT_PER_PAGE = 50;

    /** Cap on ranked-search ids fed into an IN (...) clause. */
    private const SEARCH_ID_CAP = 500;

    // ── permissions ──────────────────────────────────────────────

    /** Stored student photo path → public/local render URL ('' = none). */
    private static function photoUrlFor(?string $path): string
    {
        $path = trim((string)$path);
        if ($path === '' || strpos($path, 'private://') === 0) {
            return '';
        }
        if (preg_match('#^https?://#i', $path)) {
            return $path;
        }
        $r2 = \App\Services\MemberPhotoMediaService::publicUrl($path);
        if ($r2 !== '') {
            return $r2;
        }
        $p = ltrim($path, '/');
        return strpos($p, 'uploads/') === 0 ? '/admin/' . $p : '/' . $p;
    }

    public static function isDepartment(string $dept): bool
    {
        return in_array($dept, self::DEPARTMENTS, true);
    }

    /**
     * May this role move members inside this department?
     *
     * This is the single answer to "who is allowed to re-section a
     * member". It is deliberately explicit rather than a prefix match,
     * so a typo'd or unexpected role string fails closed.
     */
    public static function canMove(string $dept, string $role): bool
    {
        if (!self::isDepartment($dept)) {
            return false;
        }
        if (in_array($role, self::GLOBAL_ROLES, true)) {
            return true;
        }
        return in_array($role, self::DEPT_ROLES[$dept] ?? [], true);
    }

    /**
     * The role strings that may move members in this department —
     * exposed so the client can hide controls it could not use.
     *
     * @return list<string>
     */
    public static function movingRoles(string $dept): array
    {
        $roles = self::GLOBAL_ROLES;
        foreach (self::DEPT_ROLES[$dept] ?? [] as $r) {
            $roles[] = $r;
        }
        return array_values(array_unique($roles));
    }

    // ── read: board ──────────────────────────────────────────────

    /**
     * Section counts for the roster board, scoped to the department's
     * eligibility rules. Canonical sections always appear (even at
     * zero) alongside the computed unassigned bucket.
     *
     * @return array{items:list<array>,unassigned:int,total:int,canonical:list<string>}
     */
    public static function summary(\mysqli $conn, string $dept): array
    {
        $dept = self::normalizeDept($dept);
        $secExpr = MemberCategory::sqlSectionExpr('members', 'current_section', 'age_group');
        // exclusionSql() returns '' for departments it does not know
        // (hr, info) — which is correct: those departments do not gate
        // member participation, so every active member is eligible.
        $excl = DepartmentStatusService::exclusionSql($conn, $dept, 'members.id', null);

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
                $counts[$sec === '' ? MezmurSectionService::UNASSIGNED : $sec] = $n;
                $total += $n;
            }
        }

        $canonical = [];
        $items = [];
        foreach (MezmurSectionService::sections() as $code => $meta) {
            $n = (int)($counts[$meta['am']] ?? 0);
            unset($counts[$meta['am']]);
            $canonical[] = $meta['am'];
            $items[] = [
                'section'   => $meta['am'],
                'en'        => $meta['en'],
                'ages'      => $meta['ages'],
                'letter'    => $meta['letter'],
                'members'   => $n,
                'canonical' => true,
            ];
        }

        $unassigned = 0;
        foreach ([MezmurSectionService::UNASSIGNED, ''] as $sentinel) {
            if (isset($counts[$sentinel])) {
                $unassigned += (int)$counts[$sentinel];
                unset($counts[$sentinel]);
            }
        }
        $items[] = [
            'section'   => MezmurSectionService::UNASSIGNED,
            'en'        => 'Unassigned',
            'ages'      => '',
            'letter'    => '',
            'members'   => $unassigned,
            'canonical' => false,
        ];

        // Free-text sections typed by hand surface so drift is visible.
        $other = [];
        foreach ($counts as $sec => $n) {
            $other[] = [
                'section'   => (string)$sec,
                'en'        => '',
                'ages'      => '',
                'letter'    => '',
                'members'   => (int)$n,
                'canonical' => false,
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

    // ── read: paged roster ───────────────────────────────────────

    /**
     * One page of the roster for a section (or the unassigned bucket).
     *
     * Returns either a success payload identical in shape to the
     * Mezmur roster (items/total/page/pages/summary/engine/stages) or
     * an error payload with a stable `code`. It never responds
     * directly — each API endpoint owns its own response envelope.
     *
     * @return array<string,mixed>
     */
    public static function roster(
        \mysqli $conn,
        string $dept,
        string $section,
        string $q,
        int $page,
        int $perPage
    ): array {
        $dept = self::normalizeDept($dept);
        $page = max(1, $page);
        $perPage = max(self::MIN_PER_PAGE, min(self::MAX_PER_PAGE, $perPage));

        $summary = self::summary($conn, $dept);
        $built = self::buildFilter($conn, $dept, $section, $q, $page, $perPage);
        if (isset($built['error'])) {
            $built['error']['summary'] = $summary;
            return $built['error'];
        }

        $whereSql = $built['whereSql'];
        $types    = $built['types'];
        $params   = $built['params'];
        $engine   = $built['engine'];
        $stages   = $built['stages'];
        $ranked   = $built['ranked'];
        $secExpr  = $built['secExpr'];

        $total = 0;
        $cst = $conn->prepare("SELECT COUNT(*) AS c FROM members WHERE $whereSql");
        if ($cst) {
            if ($types !== '') { $cst->bind_param($types, ...$params); }
            $cst->execute();
            $total = (int)($cst->get_result()->fetch_assoc()['c'] ?? 0);
            $cst->close();
        }
        if ($total === 0) {
            return [
                'status'   => 'success',
                'engine'   => $engine,
                'stages'   => $stages,
                'section'  => $section,
                'items'    => [],
                'total'    => 0,
                'page'     => 1,
                'per_page' => $perPage,
                'pages'    => 1,
                'summary'  => $summary,
            ];
        }

        $offset = ($page - 1) * $perPage;
        $stmt = $conn->prepare(
            "SELECT id, member_code, student_name, father_name, full_name_am,
                    current_section, age_group, age, gender, phone_number,
                    student_photo_path,
                    date_of_birth, dob_ec_year, dob_ec_month, dob_ec_day,
                    $secExpr AS section
             FROM members
             WHERE $whereSql
             ORDER BY member_code IS NULL, member_code, student_name
             LIMIT ? OFFSET ?"
        );
        $items = [];
        if ($stmt) {
            $allTypes = $types . 'ii';
            $allParams = array_merge($params, [$perPage, $offset]);
            $stmt->bind_param($allTypes, ...$allParams);
            $stmt->execute();
            $res = $stmt->get_result();
            while ($r = $res->fetch_assoc()) {
                $items[] = [
                    'id'          => (int)$r['id'],
                    'member_code' => (string)($r['member_code'] ?? ''),
                    'name'        => trim((string)($r['student_name'] ?? '') . ' ' . (string)($r['father_name'] ?? '')),
                    'photo_url'   => self::photoUrlFor($r['student_photo_path'] ?? null),
                    'full_name'   => (string)($r['full_name_am'] ?? ''),
                    'section'     => (string)($r['section'] ?? MezmurSectionService::UNASSIGNED),
                    'age_group'   => (string)($r['age_group'] ?? ''),
                    'age'         => $r['age'] !== null ? (int)$r['age'] : null,
                    'gender'      => (string)($r['gender'] ?? ''),
                    'phone'       => (string)($r['phone_number'] ?? ''),
                ];
            }
            $stmt->close();
        }

        // SQL cannot express the engine's rank order — restore it.
        if ($engine === 'ranked' && $ranked !== null) {
            $rank = [];
            foreach ($ranked['ids'] as $pos => $id) { $rank[(int)$id] = $pos; }
            usort($items, static fn(array $a, array $b): int
                => ($rank[$a['id']] ?? PHP_INT_MAX) <=> ($rank[$b['id']] ?? PHP_INT_MAX));
        }

        return [
            'status'   => 'success',
            'engine'   => $engine,
            'stages'   => $stages,
            'section'  => $section,
            'items'    => $items,
            'total'    => $total,
            'page'     => $page,
            'per_page' => $perPage,
            'pages'    => max(1, (int)ceil($total / $perPage)),
            'summary'  => $summary,
        ];
    }

    /**
     * Every member id in the current bucket, across ALL pages.
     * "Select all in this section" needs real ids, not an assumption
     * about what happens to be on screen.
     *
     * @return array{status:string,ids:list<int>,total:int,code?:string,message?:string}
     */
    public static function bucketIds(\mysqli $conn, string $dept, string $section, string $q): array
    {
        $dept = self::normalizeDept($dept);
        $built = self::buildFilter($conn, $dept, $section, $q, 1, self::MAX_PER_PAGE);
        if (isset($built['error'])) {
            return [
                'status'  => 'error',
                'code'    => (string)($built['error']['code'] ?? 'ROSTER_ERROR'),
                'message' => (string)($built['error']['message'] ?? ''),
                'ids'     => [],
                'total'   => 0,
            ];
        }
        // buildFilter rewrites the where clause with an IN (...) list
        // when a search is active; that is discarded here because this
        // path only needs the raw predicate plus the engine ids.
        $whereSql = $built['whereSql'];
        $stmt = $conn->prepare("SELECT id FROM members WHERE $whereSql");
        $out = [];
        if ($stmt) {
            if ($built['types'] !== '') {
                $stmt->bind_param($built['types'], ...$built['params']);
            }
            $stmt->execute();
            $res = $stmt->get_result();
            while ($r = $res->fetch_assoc()) { $out[] = (int)$r['id']; }
            $stmt->close();
        }
        return ['status' => 'success', 'ids' => $out, 'total' => count($out)];
    }

    // ── write facade ─────────────────────────────────────────────

    /**
     * Move a batch of members into a canonical section.
     *
     * @param list<int> $memberIds
     * @return array{ok:bool,moved:int,skipped:int,details:list<array>,message:string}
     */
    public static function assign(
        \mysqli $conn,
        string $dept,
        array $memberIds,
        string $toSection,
        ?string $expected,
        int $actorId,
        ?string $reason = null
    ): array {
        $dept = self::normalizeDept($dept);
        return MezmurSectionService::assignSection(
            $conn, $memberIds, $toSection, $expected, $actorId, $reason
        );
    }

    /**
     * Move a batch of members to the unassigned bucket.
     *
     * @param list<int> $memberIds
     * @return array{ok:bool,moved:int,skipped:int,details:list<array>,message:string}
     */
    public static function unassign(
        \mysqli $conn,
        string $dept,
        array $memberIds,
        ?string $expected,
        int $actorId,
        ?string $reason = null
    ): array {
        $dept = self::normalizeDept($dept);
        return MezmurSectionService::unassignSection(
            $conn, $memberIds, $expected, $actorId, $reason
        );
    }

    /** Recent section moves — one audit trail, shared by all departments. */
    public static function recentMoves(\mysqli $conn, int $limit = 50): array
    {
        return MezmurSectionService::recentMoves($conn, $limit);
    }

    // ── internals ────────────────────────────────────────────────

    private static function normalizeDept(string $dept): string
    {
        $dept = strtolower(trim($dept));
        return self::isDepartment($dept) ? $dept : 'mezmur';
    }

    /**
     * Build the WHERE clause for a roster query.
     *
     * @return array<string,mixed> either ['error'=>array] or the built filter
     */
    private static function buildFilter(
        \mysqli $conn,
        string $dept,
        string $section,
        string $q,
        int $page,
        int $perPage
    ): array {
        $secExpr = MemberCategory::sqlSectionExpr('members', 'current_section', 'age_group');
        $excl = DepartmentStatusService::exclusionSql($conn, $dept, 'members.id', null);

        // Which bucket? '' / '—' = unassigned; else a canonical name.
        $where = ["status = 'active'{$excl}"];
        $types = '';
        $params = [];
        if ($section === '' || $section === MezmurSectionService::UNASSIGNED) {
            // NOTE: sqlSectionExpr() always yields a non-NULL string —
            // its last arm is `ELSE '—'` — so an `IS NULL` test alone
            // would match nothing and the bucket would look empty even
            // when it is full. The fallback covers installations where
            // the helper is older and does return NULL.
            $where[] = "($secExpr = '—' OR $secExpr IS NULL)";
        } else {
            $canonical = MemberCategory::canonicalizeSection($section);
            $where[] = "($secExpr = ? OR current_section = ?)";
            $types .= 'ss';
            $params[] = $canonical;
            $params[] = $section;
        }

        // ── the shared core search engine is THE search path ──
        // This module has no bespoke matcher: if the engine is not
        // deployed we say so instead of quietly serving a worse
        // substring match that would make the same query behave
        // differently here than in the member directory.
        $engine = 'none';
        $ranked = null;
        $stages = [];
        if ($q !== '') {
            $engine = 'ranked';
            $ranked = MemberSearchService::searchRanked($q, self::SEARCH_ID_CAP, []);
            if ($ranked === null || !isset($ranked['ids'])) {
                return [
                    'error' => [
                        'status'  => 'error',
                        'code'    => 'SEARCH_ENGINE_UNAVAILABLE',
                        'message' => 'The member search index is not available on this server. '
                                   . 'Ask an administrator to build it (Admin → Search index), '
                                   . 'or narrow the list by section instead.',
                        'engine'  => 'unavailable',
                        'items'   => [],
                        'total'   => 0,
                        'page'    => 1,
                        'pages'   => 1,
                    ],
                ];
            }
            $stages = (array)($ranked['stages'] ?? []);
            $ids = array_values(array_map('intval', $ranked['ids']));
            if ($ids === []) {
                // Honest empty result: never fall through to an
                // unfiltered listing when the engine found nothing.
                return [
                    'error' => [
                        'status'  => 'success',
                        'engine'  => $engine,
                        'stages'  => $stages,
                        'section' => $section,
                        'items'   => [],
                        'total'   => 0,
                        'page'    => 1,
                        'pages'   => 1,
                    ],
                ];
            }
            // Intersect with the section filter via SQL, then restore
            // the engine's rank order in PHP (SQL cannot express it).
            $ph = implode(',', array_fill(0, count($ids), '?'));
            $where[] = "id IN ($ph)";
            $types .= str_repeat('i', count($ids));
            foreach ($ids as $id) { $params[] = $id; }
        }

        return [
            'whereSql' => implode(' AND ', $where),
            'types'    => $types,
            'params'   => $params,
            'engine'   => $engine,
            'stages'   => $stages,
            'ranked'   => $ranked,
            'secExpr'  => $secExpr,
        ];
    }
}
