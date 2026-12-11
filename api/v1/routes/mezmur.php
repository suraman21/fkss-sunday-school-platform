<?php
/**
 * School API v1 — Mezmur (መዝሙር ክፍል)
 * DATE-based, section-grouped attendance for the Mezmur department.
 *
 *   GET  /mezmur/days                — list attendance days (paginated)
 *   POST /mezmur/days                — get-or-create a day w/ program label
 *   GET  /mezmur/sheet?date=…        — roster sheet grouped by section
 *   POST /mezmur/sheet               — complete-sheet save (validated)
 *   GET  /mezmur/analytics           — member aggregates (mezmur_dept+)
 *   POST /mezmur/art                 — hymn cover art upload (P66, multipart)
 *   POST /mezmur/art-remove          — drop a hymn's cover art (P66)
 *
 * All domain logic lives in MezmurAttendanceService (single writer,
 * same one the web dashboard uses). Security lives in core/acl.php:
 * every route re-checks the bearer's role; PII shaping is server-side.
 */

$auth = apiRequireAuth();

// Viewing & taking: mezmur staff, admins, and attendance takers.
// Analytics & day labelling (decision data): mezmur staff + admins only.
// Version handshake: every /mezmur/* response carries this marker so
// clients can distinguish a current server from a stale deployment.
if (!defined('MEZMUR_API_VERSION')) define('MEZMUR_API_VERSION', 'phase7-art01');

// mezmur_attendance_taker = department-owned taker (created by the
// mezmur console). 'attendance_taker' stays for legacy accounts during
// migration; edu keeps its own pipeline untouched.
$MEZMUR_ROLES = ['mezmur_dept', 'school_admin', 'super_admin', 'attendance_taker', 'mezmur_attendance_taker'];
$MEZMUR_ANALYTICS_ROLES = ['mezmur_dept', 'school_admin', 'super_admin'];
// Library writes (add/edit/archive hymns, manage categories) keep web
// parity: mezmur staff + admins. Takers read; they do not curate.
$MEZMUR_LIBRARY_WRITE_ROLES = ['mezmur_dept', 'school_admin', 'super_admin'];

if (!apiRoleIs($auth, $MEZMUR_ROLES)) {
    err('You cannot access the Mezmur module.', 403, ['code' => 'FORBIDDEN']);
}

require_once __DIR__ . '/../../../admin/backend/services/MezmurAttendanceService.php';
require_once __DIR__ . '/../../../admin/backend/services/MezmurSubmissionService.php';
require_once __DIR__ . '/../../../admin/backend/services/MezmurClassService.php';
require_once __DIR__ . '/../../../admin/backend/services/MezmurHymnService.php';
require_once __DIR__ . '/../../../admin/backend/services/MezmurMediaService.php';
// P66 hymn art: per-hymn cover images (local-disk renditions). Same
// service the web console uses — one validator, one audit trail.
require_once __DIR__ . '/../../../admin/backend/services/MezmurArtService.php';
// MZ-1: every mezmur write below audits through SecurityAuditService.
// The services also self-load it now, but the route declares the
// dependency explicitly like grades.php does (defense in depth).
require_once __DIR__ . '/../../../admin/backend/services/SecurityAuditService.php';

use App\Services\MezmurAttendanceService;
use App\Services\MezmurSubmissionService;
use App\Services\MezmurHymnService;
use App\Services\MezmurMediaService;
use App\Services\MezmurArtService;

/**
 * Answer a domain refusal our own services raised.
 *
 * DomainException is the project protocol for "refused, for a reason we
 * wrote a sentence for": driver/runtime faults are never DomainExceptions,
 * so this text is safe to show. Kept as one function (rather than a
 * getMessage() inlined into err()) so the safe path stays greppable and
 * the error-disclosure guard keeps its teeth for real leaks.
 */
if (!function_exists('mezmurDomainReject')) {
    function mezmurDomainReject(\DomainException $error, int $code, array $extra = []): void
    {
        // Class-year faults are CONFIGURATION, not ordinary domain
        // refusals: the exception message carries the diagnostic (row
        // counts, driver text) which must only ever be logged. The client
        // gets the fixed remedy sentence and the machine reason code —
        // the same contract the POST /class-sheet and GET /classes
        // handlers already implement (BUG-3).
        if ($error instanceof \App\Services\MezmurClassYearUnavailable) {
            error_log('[mezmur] class year unavailable: ' . $error->getDiagnostic());
            err($error->clientMessage(), 409, ['code' => $error->getReason()]);
        }
        $message = $error->getMessage();
        err($message, $code, $extra);
    }
}

$action = $ROUTE['id'] ?? '';
$method = $ROUTE['method'] ?? 'GET';

/**
 * Emit the stable error contract used by queued hymn/taxonomy operations.
 * A revision conflict is valid only when the service supplied the canonical
 * current item; middleware idempotency 409s use their own codes upstream.
 */
if (!function_exists('mezmurWriteError')) {
    function mezmurWriteError(array $result): void
    {
        $item = $result['item'] ?? null;
        $code = (string)($result['code'] ?? 'VALIDATION_FAILED');
        $isRevisionConflict = $code === 'REVISION_CONFLICT'
            || !empty($result['conflict']);
        if ($isRevisionConflict && !is_array($item)) {
            err('Current hymn state could not be loaded. Please retry.', 500);
        }
        if ($isRevisionConflict) {
            $code = 'REVISION_CONFLICT';
        }
        if (!in_array($code, ['REVISION_CONFLICT', 'VALIDATION_FAILED', 'TARGET_NOT_FOUND'], true)) {
            $code = 'VALIDATION_FAILED';
        }
        $status = $code === 'REVISION_CONFLICT' ? 409
            : ($code === 'TARGET_NOT_FOUND' ? 404 : 422);
        $extra = ['code' => $code];
        if ($code === 'REVISION_CONFLICT') {
            $extra['data'] = ['item' => $item];
        }
        err((string)($result['message'] ?? 'The operation was rejected.'), $status, $extra);
    }
}

try {

    // ── GET /mezmur/days ────────────────────────────────────────
    if ($method === 'GET' && $action === 'days') {
        if (isApiRateLimited('mezmur_api_read', 480)) {
            err('Too many requests. Please wait a moment.', 429);
        }
        $out = MezmurAttendanceService::listDays(
            $conn,
            (string)($_GET['from'] ?? ''),
            (string)($_GET['to'] ?? ''),
            (int)($_GET['page'] ?? 1),
            (int)($_GET['per_page'] ?? 25)
        );
        ok($out);
    }

    // ── POST /mezmur/days ───────────────────────────────────────
    if ($method === 'POST' && $action === 'days') {
        if (!apiRoleIs($auth, $MEZMUR_ANALYTICS_ROLES)) {
            err('Only Mezmur staff and admins can manage attendance days.', 403);
        }
        $input = getBody();
        if (isApiRateLimited('mezmur_day_create', 30)) {
            err('Too many requests. Please wait a moment.', 429);
        }
        $day = MezmurAttendanceService::ensureDay(
            $conn,
            (string)($input['date'] ?? ''),
            (string)($input['program_type'] ?? 'rehearsal'),
            isset($input['title']) ? (string)$input['title'] : null,
            isset($input['notes']) ? (string)$input['notes'] : null,
            (int)$auth['uid']
        );
        ok(['day' => $day], 200);
    }

    // ── GET /mezmur/sections ────────────────────────────────────
    if ($method === 'GET' && $action === 'sections') {
        if (isApiRateLimited('mezmur_api_read', 480)) {
            err('Too many requests. Please wait a moment.', 429);
        }
        ok(['sections' => MezmurAttendanceService::sectionListWithCounts($conn)]);
    }

    // ── GET /mezmur/classes — the class picker (sql/109) ────────
    //  Active classes + the virtual Unassigned bucket (class_id = 0).
    if ($method === 'GET' && $action === 'classes') {
        if (isApiRateLimited('mezmur_api_read', 480)) {
            err('Too many requests. Please wait a moment.', 429);
        }
        try {
            $year = \App\Services\MezmurClassService::currentYear($conn);
        } catch (\App\Services\MezmurClassYearUnavailable $e) {
            // Log the diagnostic, echo the remedy. getMessage() on this
            // exception carries schema detail (row counts, driver text)
            // and must never reach the client.
            error_log('[mezmur] class year unavailable: ' . $e->getDiagnostic());
            err($e->clientMessage(), 409, ['code' => $e->getReason()]);
        }
        ok([
            'academic_year_id' => (int)$year['id'],
            'academic_year'    => $year['year_name'],
            'classes'          => \App\Services\MezmurClassService::classListWithCounts($conn),
        ]);
    }

    // ── GET /mezmur/class-sheet?date=…&class_id=… ───────────────
    //  class_id=0 is the Unassigned sheet.
    if ($method === 'GET' && $action === 'class-sheet') {
        if (isApiRateLimited('mezmur_api_read', 480)) {
            err('Too many requests. Please wait a moment.', 429);
        }
        $date = (string)($_GET['date'] ?? '');
        if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $date)) err('A valid date is required.');
        $classId = (int)($_GET['class_id'] ?? -1);
        if ($classId < 0) err('A class is required.');
        $out = MezmurAttendanceService::fetchClassSheet($conn, $date, $classId, $auth);
        // PII discipline: roster rows carry name/code/photo only.
        foreach ($out['members'] as &$m) {
            unset($m['full_name_am']);
        }
        unset($m);
        ok($out);
    }

    // ── POST /mezmur/class-sheet — class-based save + packet ────
    if ($method === 'POST' && $action === 'class-sheet') {
        $input = getBody();
        $date = (string)($input['date'] ?? '');
        $classId = (int)($input['class_id'] ?? -1);
        $records = $input['records'] ?? [];
        if ($classId < 0) err('A class is required.');
        if (!is_array($records) || $records === []) err('records array is required.');
        if (count($records) > 500000) err('Sheet is too large.');

        // Rate limit FIRST: a 429 must not leave an idempotency
        // reservation behind, or the client's retry gets 409 "still
        // processing" instead of a clean re-attempt (OBS-10).
        if (isApiRateLimited('mezmur_sheet_save', 30)) {
            err('Too many sheet saves. Please wait a moment.', 429);
        }
        apiIdempotencyBegin((int)$auth['uid'], (string)($input['client_op_id'] ?? ''));

        try {
            $year = \App\Services\MezmurClassService::currentYear($conn);
        } catch (\App\Services\MezmurClassYearUnavailable $e) {
            // Log the diagnostic, echo the remedy. getMessage() on this
            // exception carries schema detail (row counts, driver text)
            // and must never reach the client.
            error_log('[mezmur] class year unavailable: ' . $e->getDiagnostic());
            err($e->clientMessage(), 409, ['code' => $e->getReason()]);
        }
        $yearId = (int)$year['id'];

        if (!MezmurSubmissionService::classTakerMayWrite($conn, $auth, $date, $classId, $yearId)) {
            err('This attendance is already submitted. Only administrators can change it.', 409,
                ['code' => 'ALREADY_SUBMITTED']);
        }

        $kind = strtolower(trim((string)($input['kind'] ?? 'draft')));
        $packetStatus = $kind === 'submitted'
            ? MezmurSubmissionService::STATUS_SUBMITTED
            : MezmurSubmissionService::STATUS_DRAFT;
        // Drafts merge partial sheets (autosave reality); submitted sheets must
        // be complete and replace the class's marks.
        $requireComplete = $packetStatus === MezmurSubmissionService::STATUS_SUBMITTED;

        $counts = MezmurSubmissionService::countsFromRecords($records);
        $packet = [];
        $summary = [];
        $conn->begin_transaction();
        try {
            $summary = MezmurAttendanceService::saveClassSheet(
                $conn, $date, $classId, $records, (int)$auth['uid'], false, $requireComplete
            );
            $packet = MezmurSubmissionService::upsertClassPacket($conn, [
                'channel'      => 'mobile',
                'taker_id'     => (int)$auth['uid'],
                'date'         => $date,
                'class_id'     => $classId,
                'year_id'      => $yearId,
                'status'       => $packetStatus,
                'member_count' => $summary['marked'],
                'present'      => $counts['present'],
                'late'         => $counts['late'],
                'absent'       => $counts['absent'],
                'excused'      => $counts['excused'],
                'client_op_id' => (string)($input['client_op_id'] ?? ''),
            ]);
            if (empty($packet['ok'])) {
                throw new \DomainException($packet['message'] ?? 'Could not update the attendance workflow.');
            }
            $conn->commit();
        } catch (\DomainException $error) {
            $conn->rollback();
            mezmurDomainReject($error, 409, ['code' => 'WORKFLOW_REJECTED']);
        } catch (\Throwable $error) {
            $conn->rollback();
            error_log('API mezmur class sheet save failed: ' . $error->getMessage());
            err('Could not save attendance. Nothing was changed. Please try again.', 500);
        }

        if ($packetStatus === MezmurSubmissionService::STATUS_SUBMITTED
            && class_exists('\\App\\Services\\AttendanceWarningService')) {
            \App\Services\AttendanceWarningService::safeEvaluateMany(
                $conn, 'mezmur',
                \App\Services\AttendanceWarningService::memberIdsFromRecords($records),
                $date, (int)$auth['uid']
            );
        }
        ok([
            'saved'             => true,
            'summary'           => $summary,
            'submission_id'     => $packet['id'] ?? 0,
            'submission_status' => $packet['status'] ?? 'draft',
        ]);
    }

    // ── GET /mezmur/sheet?date=…&section=… ──────────────────────
    if ($method === 'GET' && $action === 'sheet') {
        if (isApiRateLimited('mezmur_api_read', 480)) {
            err('Too many requests. Please wait a moment.', 429);
        }
        $date = (string)($_GET['date'] ?? '');
        if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $date)) err('A valid date is required.');
        $section = trim((string)($_GET['section'] ?? ''));

        // Section-scoped sheet (teacher-clone): roster of that section
        // + marks + packet status + the department's review note.
        if ($section !== '') {
            $out = MezmurAttendanceService::fetchSectionSheet($conn, $date, $section, $auth);
            // PII discipline: roster rows carry name/code/photo only.
            foreach ($out['members'] as &$m) {
                unset($m['full_name_am']);
            }
            unset($m);
            ok($out);
        }

        // Legacy full-roster sheet (older clients).
        $out = MezmurAttendanceService::fetchSheet($conn, $date, (int)$auth['uid']);
        // PII discipline: roster rows carry name/code/section/photo only.
        foreach ($out['sections'] as $sec => $members) {
            foreach ($members as &$m) {
                unset($m['full_name_am']);
            }
            unset($m);
        }
        ok($out);
    }

    // ── POST /mezmur/sheet ──────────────────────────────────────
    if ($method === 'POST' && $action === 'sheet') {
        $input = getBody();
        $date = (string)($input['date'] ?? '');
        $records = $input['records'] ?? [];
        $section = trim((string)($input['section'] ?? ''));
        if (!is_array($records) || $records === []) err('records array is required.');
        if (count($records) > 500000) err('Sheet is too large.');

        // Rate limit FIRST: a 429 must not leave an idempotency
        // reservation behind, or the client's retry gets 409 "still
        // processing" instead of a clean re-attempt (OBS-10).
        if (isApiRateLimited('mezmur_sheet_save', 30)) {
            err('Too many sheet saves. Please wait a moment.', 429);
        }
        apiIdempotencyBegin((int)$auth['uid'], (string)($input['client_op_id'] ?? ''));

        // Section-scoped save + submission packet (teacher-clone).
        if ($section !== '') {
            if (!MezmurSubmissionService::takerMayWrite($conn, $auth, $date, $section)) {
                err('This attendance is already submitted. Only administrators can change it.', 409,
                    ['code' => 'ALREADY_SUBMITTED']);
            }
            $kind = strtolower(trim((string)($input['kind'] ?? 'draft')));
            $packetStatus = $kind === 'submitted'
                ? MezmurSubmissionService::STATUS_SUBMITTED
                : MezmurSubmissionService::STATUS_DRAFT;

            $counts = MezmurSubmissionService::countsFromRecords($records);
            $packet = [];
            $conn->begin_transaction();
            try {
                // Caller owns the transaction (rows + packet commit together).
                // Drafts merge partial sheets (autosave reality); submitted
                // sheets must be complete and replace the day's marks.
                $requireComplete = $packetStatus === MezmurSubmissionService::STATUS_SUBMITTED;
                $summary = MezmurAttendanceService::saveSectionSheet($conn, $date, $section, $records, (int)$auth['uid'], false, $requireComplete);
                $packet = MezmurSubmissionService::upsert($conn, [
                    'channel' => 'mobile',
                    'taker_id' => (int)$auth['uid'],
                    'date' => $date,
                    'section' => $section,
                    'status' => $packetStatus,
                    'member_count' => $summary['marked'],
                    'present' => $counts['present'],
                    'late' => $counts['late'],
                    'absent' => $counts['absent'],
                    'excused' => $counts['excused'],
                    'client_op_id' => (string)($input['client_op_id'] ?? ''),
                ]);
                if (empty($packet['ok'])) {
                    throw new \DomainException($packet['message'] ?? 'Could not update the attendance workflow.');
                }
                $conn->commit();
            } catch (\DomainException $error) {
                $conn->rollback();
                mezmurDomainReject($error, 409, ['code' => 'WORKFLOW_REJECTED']);
            } catch (\Throwable $error) {
                $conn->rollback();
                error_log('API mezmur sheet save failed: ' . $error->getMessage());
                err('Could not save attendance. Nothing was changed. Please try again.', 500);
            }
            // Attendance alerting Phase 2: submitted sheets feed the risk engine.
            if ($packetStatus === MezmurSubmissionService::STATUS_SUBMITTED
                && class_exists('\\App\\Services\\AttendanceWarningService')) {
                \App\Services\AttendanceWarningService::safeEvaluateMany(
                    $conn, 'mezmur', \App\Services\AttendanceWarningService::memberIdsFromRecords($records), $date, (int)$auth['uid']
                );
            }
            ok([
                'saved' => true,
                'summary' => $summary,
                'submission_id' => $packet['id'] ?? 0,
                'submission_status' => $packet['status'] ?? 'draft',
            ]);
        }

        // Legacy date-only save (older clients). Whole-day write across
        // every section — refuse when EITHER axis is locked for this date,
        // or an old client could wipe marks a reviewer already decided.
        if (!MezmurSubmissionService::staffCanOverride($auth)
            && MezmurSubmissionService::dateLocked($conn, $date)) {
            err('This attendance is already submitted. Only administrators can change it.', 409,
                ['code' => 'ALREADY_SUBMITTED']);
        }
        $summary = MezmurAttendanceService::saveSheet($conn, $date, $records, (int)$auth['uid']);
        if (class_exists('\\App\\Services\\AttendanceWarningService')) {
            \App\Services\AttendanceWarningService::safeEvaluateMany(
                $conn, 'mezmur', \App\Services\AttendanceWarningService::memberIdsFromRecords($records), $date, (int)$auth['uid']
            );
        }
        ok(['saved' => true, 'summary' => $summary]);
    }

    // ── GET /mezmur/analytics[/sections] ────────────────────────
    if ($method === 'GET' && $action === 'analytics') {
        if (!apiRoleIs($auth, $MEZMUR_ANALYTICS_ROLES)) {
            err('Analytics are available to Mezmur staff and admins only.', 403);
        }
        if (isApiRateLimited('mezmur_api_analytics', 120)) {
            err('Too many requests. Please wait a moment.', 429);
        }
        if (($ROUTE['parts'][2] ?? '') === 'sections') {
            ok(MezmurAttendanceService::analyticsSections($conn, $_GET));
        }
        $out = MezmurAttendanceService::analyticsMembers($conn, $_GET);
        // Strip everything beyond decision fields.
        $out['items'] = array_map(static function (array $r): array {
            unset($r['full_name_am'], $r['photo_url']);
            return $r;
        }, $out['items']);
        ok($out);
    }

    // ── GET /mezmur/hymns ─────────────────────────────────────
    if ($method === 'GET' && $action === 'hymns' && ($ROUTE['sub'] ?? '') === '') {
        if (isApiRateLimited('mezmur_api_read', 480)) {
            err('Too many requests. Please wait a moment.', 429);
        }
        $out = MezmurHymnService::listHymns($conn, $_GET);
        ok($out);
    }

    // ── GET /mezmur/hymn?id=… ─────────────────────────────────
    if ($method === 'GET' && $action === 'hymn') {
        if (isApiRateLimited('mezmur_api_read', 480)) {
            err('Too many requests. Please wait a moment.', 429);
        }
        $item = MezmurHymnService::getHymn($conn, (int)($_GET['id'] ?? 0));
        if ($item === null) err('Hymn not found.', 404);
        ok(['item' => $item]);
    }

    // ── GET /mezmur/hymns/changes — DELTA SYNC ─────────────────
    // Telegram/Drive change-token pattern: the device sends its last
    // cursor and receives only rows changed since (archived rows
    // included — deletions arrive as archived deltas). Metadata only
    // unless include_lyrics=1 (lyrics are heavy blobs pulled lazily).
    // Router shape: id='hymns', sub='changes'.
    if ($method === 'GET' && $action === 'hymns' && ($ROUTE['sub'] ?? '') === 'changes') {
        // Delta pulls are the heavy path (lyrics blobs); tighter bound,
        // halved again when lyrics are included.
        if (isApiRateLimited('mezmur_api_sync', ($_GET['include_lyrics'] ?? '') === '1' ? 60 : 120)) {
            err('Too many requests. Please wait a moment.', 429);
        }
        $out = MezmurHymnService::listChangedSince(
            $conn,
            (string)($_GET['cursor'] ?? ''),
            (int)($_GET['limit'] ?? 200),
            ($_GET['include_lyrics'] ?? '') === '1'
        );
        ok($out);
    }

    // ── GET /mezmur/audio/{hymnId} — fresh signed playback URL ──
    // Audio keys never leave the server. The URL is short-lived and scoped
    // to a verified READY object, so mobile playback does not depend on a
    // public CDN hostname or a stale cached URL.
    if ($method === 'GET' && $action === 'audio') {
        if (isApiRateLimited('mezmur_audio_read', 240)) {
            err('Too many requests. Please wait a moment.', 429);
        }
        $hymnId = (int)($ROUTE['sub'] ?? 0);
        $result = MezmurMediaService::playUrl($conn, $hymnId);
        if (empty($result['ok'])) err($result['message'], 404);
        ok([
            'url' => $result['url'] ?? '',
            'content_type' => $result['content_type'] ?? '',
            'expires_in' => (int)($result['expires_in'] ?? 3600),
        ]);
    }

    // ── POST /mezmur/hymn — create / update (offline outbox) ───
    if ($method === 'POST' && $action === 'hymn') {
        if (!apiRoleIs($auth, $MEZMUR_LIBRARY_WRITE_ROLES)) {
            err('Only Mezmur staff and admins can edit the hymn library.', 403,
                ['code' => 'FORBIDDEN']);
        }
        $input = getBody();
        apiIdempotencyBegin((int)$auth['uid'], (string)($input['client_op_id'] ?? ''));
        if (isApiRateLimited('mezmur_hymn_write', 30)) {
            err('Too many hymn changes. Please wait a moment.', 429);
        }
        // S2/F-20: for the CREATE path saveHymn invokes this hook as the last
        // statement before its COMMIT, so the idempotency record is finalised in
        // the same transaction as the INSERT. Commit => both durable and a retry
        // replays; rollback => neither, and a retry correctly re-runs. The body
        // built here is byte-identical to the one ok() would emit, so a replay is
        // indistinguishable from the original response.
        $atomicComplete = static function (array $pending): void {
            $envelope = ['status' => 'success'];
            $envelope['data'] = [
                'saved' => true,
                'created' => true,
                'item' => $pending['item'],
            ];
            if (defined('MEZMUR_API_VERSION')) {
                $envelope['server_meta'] = ['mezmur' => MEZMUR_API_VERSION];
            }
            $json = json_encode($envelope, JSON_UNESCAPED_UNICODE);
            if ($json !== false) {
                apiIdempotencyCompleteAtomically($json, 201);
            }
        };
        $result = MezmurHymnService::saveHymn($conn, $input, (int)$auth['uid'], $atomicComplete);
        if (empty($result['ok'])) {
            mezmurWriteError($result);
        }
        ok([
            'saved' => true,
            'created' => !empty($result['created']),
            'item' => $result['item'],
        ], !empty($result['created']) ? 201 : 200);
    }

    // ── POST /mezmur/hymn-status — archive / restore ───────────
    if ($method === 'POST' && $action === 'hymn-status') {
        if (!apiRoleIs($auth, $MEZMUR_LIBRARY_WRITE_ROLES)) {
            err('Only Mezmur staff and admins can edit the hymn library.', 403,
                ['code' => 'FORBIDDEN']);
        }
        $input = getBody();
        apiIdempotencyBegin((int)$auth['uid'], (string)($input['client_op_id'] ?? ''));
        if (isApiRateLimited('mezmur_hymn_write', 30)) {
            err('Too many hymn changes. Please wait a moment.', 429);
        }
        $result = MezmurHymnService::setStatusHymn(
            $conn,
            (int)($input['id'] ?? 0),
            (string)($input['status'] ?? ''),
            (int)$auth['uid']
        );
        if (empty($result['ok'])) mezmurWriteError($result);
        ok(['saved' => true, 'item' => $result['item'] ?? null]);
    }

    // ── GET /mezmur/categories ─────────────────────────────────
    if ($method === 'GET' && $action === 'categories') {
        if (isApiRateLimited('mezmur_api_read', 480)) {
            err('Too many requests. Please wait a moment.', 429);
        }
        ok(['items' => MezmurHymnService::listCategories($conn)]);
    }

    // ── POST /mezmur/category — create / rename ─────────────────
    if ($method === 'POST' && $action === 'category') {
        if (!apiRoleIs($auth, $MEZMUR_LIBRARY_WRITE_ROLES)) {
            err('Only Mezmur staff and admins can manage categories.', 403,
                ['code' => 'FORBIDDEN']);
        }
        $input = getBody();
        apiIdempotencyBegin((int)$auth['uid'], (string)($input['client_op_id'] ?? ''));
        if (isApiRateLimited('mezmur_hymn_write', 30)) {
            err('Too many category changes. Please wait a moment.', 429);
        }
        $result = MezmurHymnService::saveCategory($conn, $input, (int)$auth['uid']);
        if (empty($result['ok'])) mezmurWriteError($result);
        ok(['saved' => true, 'item' => $result['item'] ?? null]);
    }

    // ── POST /mezmur/category-image — cover upload (multipart) ──
    // Binary body: fields arrive via $_POST (not the JSON getBody),
    // and the file goes straight into the SAME hardened validator
    // the web manager uses (magic bytes, re-encode, random name).
    if ($method === 'POST' && $action === 'category-image') {
        if (!apiRoleIs($auth, $MEZMUR_LIBRARY_WRITE_ROLES)) {
            err('Only Mezmur staff and admins can manage categories.', 403,
                ['code' => 'FORBIDDEN']);
        }
        if (isApiRateLimited('mezmur_hymn_write', 30)) {
            err('Too many uploads. Please wait a moment.', 429);
        }
        $id = (int)($_POST['id'] ?? 0);
        $file = $_FILES['image'] ?? null;
        if ($id <= 0 || !is_array($file) || !is_uploaded_file($file['tmp_name'] ?? '')) {
            err('Choose an image to upload.', 422);
        }
        $result = MezmurHymnService::uploadCategoryImage($conn, $id, $file, (int)$auth['uid']);
        if (empty($result['ok'])) err($result['message'], 422);
        ok(['saved' => true, 'image_url' => $result['image_url'] ?? null]);
    }

    // ── POST /mezmur/zemarian-image — singer cover (multipart) ──
    if ($method === 'POST' && $action === 'zemarian-image') {
        if (!apiRoleIs($auth, $MEZMUR_LIBRARY_WRITE_ROLES)) {
            err('Only Mezmur staff and admins can manage singers.', 403,
                ['code' => 'FORBIDDEN']);
        }
        if (isApiRateLimited('mezmur_hymn_write', 30)) {
            err('Too many uploads. Please wait a moment.', 429);
        }
        $zid = (int)($_POST['id'] ?? 0);
        $zfile = $_FILES['image'] ?? null;
        if ($zid <= 0 || !is_array($zfile) || !is_uploaded_file($zfile['tmp_name'] ?? '')) {
            err('Choose an image to upload.', 422);
        }
        $zr = MezmurHymnService::uploadZemarianImage($conn, $zid, $zfile, (int)$auth['uid']);
        if (empty($zr['ok'])) err($zr['message'], 422);
        ok(['saved' => true, 'image_url' => $zr['image_url'] ?? null]);
    }

    // ── POST /mezmur/zemarian-image-remove — drop the singer cover ─
    if ($method === 'POST' && $action === 'zemarian-image-remove') {
        if (!apiRoleIs($auth, $MEZMUR_LIBRARY_WRITE_ROLES)) {
            err('Only Mezmur staff and admins can manage singers.', 403,
                ['code' => 'FORBIDDEN']);
        }
        if (isApiRateLimited('mezmur_hymn_write', 30)) {
            err('Too many changes. Please wait a moment.', 429);
        }
        $zin = getBody();
        $zrr = MezmurHymnService::removeZemarianImage($conn, (int)($zin['id'] ?? 0), (int)$auth['uid']);
        if (empty($zrr['ok'])) err($zrr['message'], 422);
        ok(['saved' => true]);
    }

    // ── POST /mezmur/category-image-remove — drop the cover ─────
    if ($method === 'POST' && $action === 'category-image-remove') {
        if (!apiRoleIs($auth, $MEZMUR_LIBRARY_WRITE_ROLES)) {
            err('Only Mezmur staff and admins can manage categories.', 403,
                ['code' => 'FORBIDDEN']);
        }
        if (isApiRateLimited('mezmur_hymn_write', 30)) {
            err('Too many changes. Please wait a moment.', 429);
        }
        $input = getBody();
        $result = MezmurHymnService::removeCategoryImage($conn, (int)($input['id'] ?? 0), (int)$auth['uid']);
        if (empty($result['ok'])) err($result['message'], 422);
        ok(['saved' => true]);
    }

    // ── POST /mezmur/art — hymn cover art upload (multipart) ────
    // P66: every hymn can carry its own cover image (Spotify-style).
    // Mirrors category-image: multipart ($_POST + $_FILES), the SAME
    // hardened validator + rendition pipeline as the web action, and
    // its OWN rate bucket so an art spree cannot starve hymn edits.
    // Renditions are square 160/320/640 JPEGs on local disk; the
    // response carries the full art payload for immediate render.
    if ($method === 'POST' && $action === 'art') {
        if (!apiRoleIs($auth, $MEZMUR_LIBRARY_WRITE_ROLES)) {
            err('Only Mezmur staff and admins can manage hymn art.', 403,
                ['code' => 'FORBIDDEN']);
        }
        if (isApiRateLimited('mezmur_art_write', 30)) {
            err('Too many uploads. Please wait a moment.', 429);
        }
        $artId = (int)($_POST['id'] ?? 0);
        $artFile = $_FILES['image'] ?? null;
        if ($artId <= 0 || !is_array($artFile) || !is_uploaded_file($artFile['tmp_name'] ?? '')) {
            err('Choose an image to upload.', 422);
        }
        $artResult = MezmurArtService::uploadArt($conn, $artId, $artFile, (int)$auth['uid']);
        if (empty($artResult['ok'])) err($artResult['message'], 422);
        ok(['saved' => true, 'art' => $artResult['art'] ?? null]);
    }

    // ── POST /mezmur/art-remove — drop a hymn's cover art ───────
    if ($method === 'POST' && $action === 'art-remove') {
        if (!apiRoleIs($auth, $MEZMUR_LIBRARY_WRITE_ROLES)) {
            err('Only Mezmur staff and admins can manage hymn art.', 403,
                ['code' => 'FORBIDDEN']);
        }
        if (isApiRateLimited('mezmur_art_write', 30)) {
            err('Too many changes. Please wait a moment.', 429);
        }
        $artIn = getBody();
        $artRr = MezmurArtService::removeArt($conn, (int)($artIn['id'] ?? 0), (int)$auth['uid']);
        if (empty($artRr['ok'])) err($artRr['message'], 422);
        ok(['saved' => true]);
    }

    // ── POST /mezmur/category-status — activate / hide ─────────
    if ($method === 'POST' && $action === 'category-status') {
        if (!apiRoleIs($auth, $MEZMUR_LIBRARY_WRITE_ROLES)) {
            err('Only Mezmur staff and admins can manage categories.', 403,
                ['code' => 'FORBIDDEN']);
        }
        $input = getBody();
        apiIdempotencyBegin((int)$auth['uid'], (string)($input['client_op_id'] ?? ''));
        if (isApiRateLimited('mezmur_hymn_write', 30)) {
            err('Too many category changes. Please wait a moment.', 429);
        }
        $result = MezmurHymnService::setCategoryStatus(
            $conn,
            (int)($input['id'] ?? 0),
            !empty($input['active']),
            (int)$auth['uid']
        );
        if (empty($result['ok'])) mezmurWriteError($result);
        ok(['saved' => true]);
    }

    // ── GET /mezmur/zemarians — singer / artist catalogue ──────
    if ($method === 'GET' && $action === 'zemarians') {
        if (isApiRateLimited('mezmur_api_read', 480)) {
            err('Too many requests. Please wait a moment.', 429);
        }
        ok(['items' => MezmurHymnService::listZemarians($conn)]);
    }

    // ── POST /mezmur/zemarian — add / rename a singer ───────────
    if ($method === 'POST' && $action === 'zemarian') {
        if (!apiRoleIs($auth, $MEZMUR_LIBRARY_WRITE_ROLES)) {
            err('Only Mezmur staff and admins can manage singers.', 403,
                ['code' => 'FORBIDDEN']);
        }
        $input = getBody();
        apiIdempotencyBegin((int)$auth['uid'], (string)($input['client_op_id'] ?? ''));
        if (isApiRateLimited('mezmur_hymn_write', 30)) {
            err('Too many singer changes. Please wait a moment.', 429);
        }
        $result = MezmurHymnService::saveZemarian($conn, $input, (int)$auth['uid']);
        if (empty($result['ok'])) mezmurWriteError($result);
        ok(['saved' => true, 'item' => $result['item'] ?? null]);
    }

    // ── POST /mezmur/zemarian-status — activate / hide ──────────
    if ($method === 'POST' && $action === 'zemarian-status') {
        if (!apiRoleIs($auth, $MEZMUR_LIBRARY_WRITE_ROLES)) {
            err('Only Mezmur staff and admins can manage singers.', 403,
                ['code' => 'FORBIDDEN']);
        }
        $input = getBody();
        apiIdempotencyBegin((int)$auth['uid'], (string)($input['client_op_id'] ?? ''));
        if (isApiRateLimited('mezmur_hymn_write', 30)) {
            err('Too many singer changes. Please wait a moment.', 429);
        }
        $result = MezmurHymnService::setZemarianStatus(
            $conn,
            (int)($input['id'] ?? 0),
            !empty($input['active']),
            (int)$auth['uid']
        );
        if (empty($result['ok'])) mezmurWriteError($result);
        ok(['saved' => true]);
    }

    // ════════════════════════════════════════════════════════════
    // AUDIO MEDIA (P0) — two-phase direct-to-R2 upload + synced lyrics
    //  1. POST /mezmur/audio-presign  → short-lived presigned PUT URL
    //  2. client PUTs bytes DIRECTLY to R2 (never through PHP)
    //  3. POST /mezmur/audio-confirm  → signed HEAD verifies, ready
    // Bytes never touch the shared host. Read URLs are rebuilt from
    // MEZMUR_MEDIA_PUBLIC_BASE, so changing the media domain later is
    // a one-line config change (nothing stored in the DB).
    // ════════════════════════════════════════════════════════════

    // ── POST /mezmur/audio-presign — phase 1 ─────────────────────
    if ($method === 'POST' && $action === 'audio-presign') {
        if (!apiRoleIs($auth, $MEZMUR_LIBRARY_WRITE_ROLES)) {
            err('Only Mezmur staff and admins can manage hymn audio.', 403,
                ['code' => 'FORBIDDEN']);
        }
        $input = getBody();
        apiIdempotencyBegin((int)$auth['uid'], (string)($input['client_op_id'] ?? ''));
        if (isApiRateLimited('mezmur_audio_write', 30)) {
            err('Too many uploads. Please wait a moment.', 429);
        }
        $result = MezmurMediaService::beginUpload(
            $conn,
            (int)($input['hymn_id'] ?? 0),
            (string)($input['ext'] ?? ''),
            (int)($input['size'] ?? 0),
            (int)$auth['uid']
        );
        if (empty($result['ok'])) err($result['message'], 422);
        ok([
            'saved' => true,
            'upload_url' => $result['upload_url'],
            'key' => $result['key'],
            'expires_in' => $result['expires_in'],
            // Both are SIGNED into the URL. The client must send
            // Content-Type verbatim; Content-Length is set automatically
            // by every HTTP stack from the real body, so the signature
            // also pins the reserved size.
            'content_type' => $result['content_type'] ?? '',
            'content_length' => $result['content_length'] ?? 0,
        ], 201);
    }

    // ── POST /mezmur/audio-confirm — phase 2 (verifies object) ───
    if ($method === 'POST' && $action === 'audio-confirm') {
        if (!apiRoleIs($auth, $MEZMUR_LIBRARY_WRITE_ROLES)) {
            err('Only Mezmur staff and admins can manage hymn audio.', 403,
                ['code' => 'FORBIDDEN']);
        }
        $input = getBody();
        apiIdempotencyBegin((int)$auth['uid'], (string)($input['client_op_id'] ?? ''));
        if (isApiRateLimited('mezmur_audio_write', 30)) {
            err('Too many confirms. Please wait a moment.', 429);
        }
        $result = MezmurMediaService::confirmUpload(
            $conn,
            (int)($input['hymn_id'] ?? 0),
            (int)$auth['uid']
        );
        if (empty($result['ok'])) err($result['message'], 409);
        // Optional measured duration rides along when the client knew it.
        if (!empty($input['duration_s']) && (int)$input['duration_s'] > 0) {
            MezmurMediaService::setDuration($conn, (int)($input['hymn_id'] ?? 0), (int)$input['duration_s'], (int)$auth['uid']);
        }
        ok(['saved' => true, 'audio' => $result['audio'] ?? null]);
    }

    // ── POST /mezmur/audio-remove — detach + delete object ───────
    if ($method === 'POST' && $action === 'audio-remove') {
        if (!apiRoleIs($auth, $MEZMUR_LIBRARY_WRITE_ROLES)) {
            err('Only Mezmur staff and admins can manage hymn audio.', 403,
                ['code' => 'FORBIDDEN']);
        }
        $input = getBody();
        apiIdempotencyBegin((int)$auth['uid'], (string)($input['client_op_id'] ?? ''));
        if (isApiRateLimited('mezmur_audio_write', 30)) {
            err('Too many changes. Please wait a moment.', 429);
        }
        $result = MezmurMediaService::removeAudio(
            $conn,
            (int)($input['hymn_id'] ?? 0),
            (int)$auth['uid']
        );
        if (empty($result['ok'])) err($result['message'], 422);
        ok(['saved' => true]);
    }

    // ── POST /mezmur/lyrics-synced — store timed LRC ─────────────
    // Empty lrc clears the synced lyrics back to static-only.
    if ($method === 'POST' && $action === 'lyrics-synced') {
        if (!apiRoleIs($auth, $MEZMUR_LIBRARY_WRITE_ROLES)) {
            err('Only Mezmur staff and admins can edit synced lyrics.', 403,
                ['code' => 'FORBIDDEN']);
        }
        $input = getBody();
        apiIdempotencyBegin((int)$auth['uid'], (string)($input['client_op_id'] ?? ''));
        if (isApiRateLimited('mezmur_hymn_write', 30)) {
            err('Too many lyric changes. Please wait a moment.', 429);
        }
        $hymnId = (int)($input['id'] ?? 0);
        $lrc = trim((string)($input['lrc'] ?? ''));
        $result = $lrc === ''
            ? MezmurMediaService::removeSyncedLyrics($conn, $hymnId, (int)$auth['uid'])
            : MezmurMediaService::saveSyncedLyrics($conn, $hymnId, $lrc, (int)$auth['uid']);
        if (empty($result['ok'])) mezmurWriteError($result);
        ok(['saved' => true, 'message' => $result['message']]);
    }

    // ════════════════════════════════════════════════════════════
    // DEPARTMENT REVIEW INBOX (Phase 9) — approve / return / reject
    // submitted attendance packets from the mobile app. Same services
    // the web console uses; role-gated to the department + admins.
    // ════════════════════════════════════════════════════════════

    // ── GET /mezmur/submissions — paginated review queue ─────────
    if ($method === 'GET' && $action === 'submissions') {
        if (!MezmurSubmissionService::canReview($auth)) {
            err('Only the Mezmur department can review packets.', 403);
        }
        if (isApiRateLimited('mezmur_submissions_list', 60)) {
            err('Too many requests. Please wait a moment.', 429);
        }
        $out = MezmurSubmissionService::listPackets($conn, [
            'status'   => (string)($_GET['status'] ?? 'attention'),
            'from'     => (string)($_GET['from'] ?? ''),
            'to'       => (string)($_GET['to'] ?? ''),
            'section'  => (string)($_GET['section'] ?? ''),
            // sql/109: the class filter travels with the section one,
            // matching the web inbox (listPackets understands both).
            'class_id' => (string)($_GET['class_id'] ?? ''),
            'page'     => $_GET['page'] ?? 1,
            'per_page' => $_GET['per_page'] ?? 50,
        ]);
        $out['stats'] = MezmurSubmissionService::packetStats($conn);
        ok($out);
    }

    // ── GET /mezmur/submission?id=N — full packet for review ─────
    if ($method === 'GET' && $action === 'submission') {
        if (!MezmurSubmissionService::canReview($auth)) {
            err('Only the Mezmur department can review packets.', 403);
        }
        if (isApiRateLimited('mezmur_api_read', 480)) {
            err('Too many requests. Please wait a moment.', 429);
        }
        $item = MezmurSubmissionService::detail($conn, (int)($_GET['id'] ?? 0));
        if ($item === null) err('Submission not found.', 404);
        ok(['submission' => $item]);
    }

    // ── POST /mezmur/submission-review — decide a packet ─────────
    if ($method === 'POST' && $action === 'submission-review') {
        if (!MezmurSubmissionService::canReview($auth)) {
            err('Only the Mezmur department can review packets.', 403);
        }
        if (isApiRateLimited('mezmur_submission_review', 30)) {
            err('Too many reviews. Please wait a moment.', 429);
        }
        $input = getBody();
        apiIdempotencyBegin((int)$auth['uid'], (string)($input['client_op_id'] ?? ''));
        $result = MezmurSubmissionService::reviewPacket(
            $conn,
            (int)($input['id'] ?? 0),
            (string)($input['status'] ?? ''),
            (string)($input['notes'] ?? ''),
            (int)$auth['uid'],
            (string)($auth['rol'] ?? $auth['role'] ?? ''),
            'mobile'
        );
        if (empty($result['ok'])) {
            err((string)($result['message'] ?? 'Review failed.'), ($result['code'] ?? '') === 'forbidden' ? 403 : 409);
        }
        ok($result);
    }

} catch (\DomainException $e) {
    // DomainException messages are controlled strings thrown by
    // MezmurAttendanceService (same pattern as class attendance).
    mezmurDomainReject($e, 422, ['code' => 'DOMAIN_REJECTED']);
}

err('Unknown mezmur endpoint.', 404);
