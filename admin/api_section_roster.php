<?php
/**
 * ════════════════════════════════════════════════════════════
 * Section Roster API — ONE endpoint for every department that
 * manages members by section.
 * ════════════════════════════════════════════════════════════
 * Callers: frontend/js/section_roster.js, loaded by the Mezmur,
 * HR and Information dashboards. The department is passed as
 * `dept`, and everything else is identical by design — the roster
 * is one global feature over one set of members, not three
 * independent copies that could drift apart.
 *
 * Why a shared endpoint rather than three:
 *   The sections are MemberCategory's GLOBAL age buckets
 *   (ህጻናት / ማዕከላዊያን / ወጣቶች). If a member is moved in the Mezmur
 *   dashboard, HR and Information must see that immediately. Same
 *   rows, same code, same audit trail. Three copies of this query
 *   would be three chances to disagree.
 *
 * Actions:
 *   GET  section_roster  &dept=&section=&q=&page=&per_page=
 *        → paged members of one section (or the unassigned bucket)
 *   GET  section_ids     &dept=&section=&q=
 *        → every id in the bucket, across ALL pages
 *   GET  section_summary &dept=
 *        → board counts only (cheap refresh)
 *   GET  section_moves   &dept=&limit=
 *        → recent section moves (the shared audit trail)
 *   POST section_assign   {dept, section, expected?, member_ids[], reason?}
 *   POST section_unassign {dept, expected?, member_ids[], reason?}
 *
 * Invariants enforced here:
 *   1. Feature gate: the caller's own dashboard feature must be on.
 *   2. Role gate: only roles listed in SectionRosterService::movingRoles()
 *      may WRITE. Reads are allowed to any role that can see the board.
 *   3. CSRF required on every state-changing POST.
 *   4. The shared ranked search engine is the only search path.
 *   5. A section move never rewrites the member code or the QR.
 */

header('Content-Type: application/json; charset=utf-8');
require_once __DIR__ . '/config.php';

// ── Service loading ───────────────────────────────────────────
// This codebase has NO autoloader: a `use` statement only creates an
// alias, it does not load the class. api_mezmur.php works because it
// requires every service it touches. Omitting these here meant the first
// call to SectionRosterService::DEPARTMENTS threw "Class not found",
// which the exception handler correctly reported as an unexpected
// server fault — the roster never had a chance to run.
require_once __DIR__ . '/backend/services/SectionRosterService.php';
require_once __DIR__ . '/backend/services/MemberCategory.php';
require_once __DIR__ . '/backend/services/MezmurSectionService.php';
require_once __DIR__ . '/backend/services/MemberSearchService.php';
require_once __DIR__ . '/backend/services/DepartmentStatusService.php';
require_once __DIR__ . '/backend/services/SecurityAuditService.php';

use App\Services\FeatureGate;
use App\Services\SectionRosterService;
use App\Services\MemberCategory;

set_exception_handler(static function (\Throwable $e): void {
    $token = bin2hex(random_bytes(3));
    error_log('[section-roster-unhandled #' . $token . '] ' . get_class($e) . ': '
        . $e->getMessage() . ' @ ' . $e->getFile() . ':' . $e->getLine());
    if (!headers_sent()) {
        header('Content-Type: application/json; charset=utf-8');
        http_response_code(200);
    }
    echo json_encode([
        'status'  => 'error',
        'message' => 'Unexpected server fault (log reference ' . $token
                   . '). Please retry; if it persists, ask the administrator to check the error log.',
    ]);
});

/**
 * Server/code version marker present in every response. Clients
 * compare it against what they were built for so a stale deployment
 * produces an actionable "server needs updating" message instead of
 * a generic failure.
 */
if (!defined('SECTION_ROSTER_API_VERSION')) define('SECTION_ROSTER_API_VERSION', 'v1');
define('SECTION_ROSTER_SCHEMA_MIN', 108); // sql/108 = member_section_periods

function section_roster_respond(array $payload, int $code = 200): void
{
    $payload['server_meta'] = [
        'section_roster' => SECTION_ROSTER_API_VERSION,
        'schema'         => SECTION_ROSTER_SCHEMA_MIN,
    ];
    http_response_code($code);
    echo json_encode($payload, JSON_UNESCAPED_UNICODE);
    exit;
}

// ── 1. Session gate ───────────────────────────────────────────
if (empty($_SESSION['admin_logged_in'])) {
    section_roster_respond([
        'status'  => 'session_expired',
        'message' => 'Please log in to continue.',
        'action'  => 'reload',
    ]);
}

// ── 2. Department + role gate ─────────────────────────────────
$rosterRole = (string)($_SESSION['admin_role'] ?? '');

$dept = strtolower(trim((string)($_REQUEST['dept'] ?? '')));
if (!in_array($dept, SectionRosterService::DEPARTMENTS, true)) {
    section_roster_respond([
        'status'  => 'error',
        'message' => 'Unknown department for the section roster.',
        'code'    => 'UNKNOWN_DEPARTMENT',
    ]);
}

// The caller must be allowed onto their own dashboard. This mirrors
// the central ROLE_MAP but is re-checked here (defense in depth).
$maySee = in_array($rosterRole, ['super_admin', 'school_admin'], true)
    || in_array($rosterRole, SectionRosterService::movingRoles($dept), true);
if (!$maySee) {
    section_roster_respond([
        'status'  => 'error',
        'message' => 'You do not have permission to view the section roster.',
        'code'    => 'FORBIDDEN',
    ]);
}
// Who may actually move a member is decided in ONE place.
$mayMove = SectionRosterService::canMove($dept, $rosterRole);

// ── 3. Feature gate (fail-closed, where a gate exists) ────────
// The roster rides on the caller's own module being enabled, so
// turning a department off turns its roster off with it.
//
// Only gate on features that FeatureGate actually knows about.
// 'hr' and 'info' are not feature flags, and isEnabled() returns
// false for any name it cannot resolve — gating on the raw dept
// name would therefore disable the roster for those departments
// forever. Mezmur does have a flag, and it still fails closed.
if (in_array($dept, FeatureGate::names(), true) && !FeatureGate::isEnabled($dept)) {
    section_roster_respond([
        'status'  => 'error',
        'message' => 'This module is not enabled for this deployment.',
        'code'    => 'FEATURE_DISABLED',
    ]);
}

// ── 4. CSRF for all state-changing requests ───────────────────
requireCsrfForPost();

$action  = (string)($_REQUEST['action'] ?? '');
$adminId = (int)($_SESSION['admin_id'] ?? 0);

$__postActions = ['section_assign', 'section_unassign'];
if (in_array($action, $__postActions, true) && $_SERVER['REQUEST_METHOD'] !== 'POST') {
    section_roster_respond([
        'status'  => 'error',
        'message' => 'Use POST for this action.',
        'code'    => 'POST_REQUIRED',
    ]);
}

/**
 * Parse `member_ids` from every shape a client can legitimately
 * produce. Silently dropping them makes the UI report "Select at
 * least one member" while a selection is on screen.
 *   • member_ids[]=1&member_ids[]=2   (array)
 *   • member_ids=[1,2,3]              (JSON string — what the UI sends)
 *   • member_ids=1,2,3                (FormData flattening an array)
 *   • member_ids=1                    (one member)
 *
 * @return list<int>
 */
function section_roster_parse_ids($raw): array
{
    if (is_string($raw)) {
        $trimmed = trim($raw);
        $decoded = null;
        $firstChar = $trimmed === '' ? '' : $trimmed[0];
        if ($firstChar === '[' || ctype_digit($trimmed)) {
            $decoded = json_decode($trimmed, true);
        }
        if (is_array($decoded)) {
            $raw = $decoded;
        } else {
            $raw = preg_split('/[^0-9]+/', $trimmed, -1, PREG_SPLIT_NO_EMPTY) ?: [];
        }
    }
    if (!is_array($raw)) {
        $raw = [];
    }
    $ids = [];
    foreach ($raw as $id) {
        if (is_array($id) || is_object($id)) { continue; }
        $id = (int)$id;
        if ($id > 0) { $ids[] = $id; }
    }
    return array_values(array_unique($ids));
}

try {
    switch ($action) {

        // GET action=section_roster&dept=&section=&q=&page=&per_page=
        case 'section_roster': {
            $section = trim((string)($_GET['section'] ?? ''));
            $q       = trim((string)($_GET['q'] ?? ''));
            $page    = max(1, (int)($_GET['page'] ?? 1));
            $perPage = (int)($_GET['per_page'] ?? SectionRosterService::DEFAULT_PER_PAGE);

            $payload = SectionRosterService::roster($conn, $dept, $section, $q, $page, $perPage);
            $payload['may_move'] = $mayMove;
            $payload['canonical'] = MemberCategory::sections();
            section_roster_respond($payload);
        }

        // GET action=section_summary&dept=
        case 'section_summary': {
            section_roster_respond(
                ['status' => 'success', 'may_move' => $mayMove]
                + SectionRosterService::summary($conn, $dept)
            );
        }

        // GET action=section_ids&dept=&section=&q=
        case 'section_ids': {
            $section = trim((string)($_GET['section'] ?? ''));
            $q       = trim((string)($_GET['q'] ?? ''));
            $out = SectionRosterService::bucketIds($conn, $dept, $section, $q);
            section_roster_respond($out);
        }

        // GET action=section_moves&dept=&limit=
        case 'section_moves': {
            $limit = (int)($_GET['limit'] ?? 50);
            section_roster_respond([
                'status' => 'success',
                'items'  => SectionRosterService::recentMoves($conn, $limit),
            ]);
        }

        // POST action=section_assign {dept, section, expected?, member_ids[], reason?}
        // POST action=section_unassign {dept, expected?, member_ids[], reason?}
        case 'section_assign':
        case 'section_unassign': {
            if (!$mayMove) {
                section_roster_respond([
                    'status'  => 'error',
                    'message' => 'You do not have permission to move members between sections.',
                    'code'    => 'FORBIDDEN',
                ]);
            }

            $ids = section_roster_parse_ids($_POST['member_ids'] ?? []);
            $reason   = isset($_POST['reason']) ? (string)$_POST['reason'] : '';
            $expected = isset($_POST['expected']) && $_POST['expected'] !== ''
                ? (string)$_POST['expected'] : null;

            if ($action === 'section_assign') {
                $result = SectionRosterService::assign(
                    $conn, $dept, $ids, (string)($_POST['section'] ?? ''), $expected, $adminId, $reason
                );
            } else {
                $result = SectionRosterService::unassign($conn, $dept, $ids, $expected, $adminId, $reason);
            }

            if (!empty($result['ok']) && class_exists('\\App\\Services\\SecurityAuditService')) {
                try {
                    // Signature: record($conn, $action, $details, $entityType, $entityId)
                    \App\Services\SecurityAuditService::record($conn, $action, [
                        'dept'    => $dept,
                        'moved'   => (int)($result['moved'] ?? 0),
                        'to'      => (string)($_POST['section'] ?? ''),
                        'from'    => (string)($expected ?? ''),
                        'role'    => $rosterRole,
                    ], 'members', null);
                } catch (\Throwable $auditError) {
                    error_log('section move audit failed: ' . $auditError->getMessage());
                }
            }

            section_roster_respond([
                'status'  => !empty($result['ok']) ? 'success' : 'error',
                'message' => $result['message'],
                'moved'   => (int)($result['moved'] ?? 0),
                'skipped' => (int)($result['skipped'] ?? 0),
                'recoded' => (int)($result['recoded'] ?? 0),
                'details' => $result['details'] ?? [],
                'summary' => SectionRosterService::summary($conn, $dept),
            ]);
        }

        default:
            section_roster_respond([
                'status'  => 'error',
                'message' => 'Unknown action.',
                'code'    => 'UNKNOWN_ACTION',
            ]);
    }
} catch (\Throwable $e) {
    $token = bin2hex(random_bytes(3));
    error_log('[section-roster #' . $token . '] ' . get_class($e) . ': '
        . $e->getMessage() . ' @ ' . $e->getFile() . ':' . $e->getLine());
    section_roster_respond([
        'status'  => 'error',
        'message' => 'Unexpected server fault (log reference ' . $token . '). Nothing was changed.',
    ]);
}
