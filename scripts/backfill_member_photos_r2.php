<?php
// CLI-only deployment tooling; deny before loading credentials or data.
if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

/**
 * Member profile photo → Cloudflare R2 backfill.
 *
 * Copies every stored member PHOTO into the R2 media bucket under the
 * SAME key the DB already stores, so no row is ever rewritten and every
 * display helper (apiPhotoUrl, fixPath, view_id_card, Mezmur rosters,
 * member_file.php) can serve from the CDN immediately. Local files are
 * NEVER deleted — they remain the fallback for a deployment where R2 is
 * not configured.
 *
 * What is copied (photos only — documents stay on disk by design):
 *   - admin/uploads/members/photos/*        → key uploads/members/photos/{name}
 *   - {private}/members/guardian_photos/*  → key members/guardian_photos/{name}
 *
 * Safety rules (production-data requirement):
 *   - RE-RUNNABLE: objects are HEAD-checked first; an existing object is
 *     skipped, never overwritten (photos are immutable once stored).
 *   - NON-DESTRUCTIVE: no DB writes, no local file deletes, no overwrites.
 *   - Dry run by default; `--apply` performs the copies.
 *
 * Modes (from the repository root, on the server):
 *   php scripts/backfill_member_photos_r2.php                  # DRY RUN — lists what would upload
 *   php scripts/backfill_member_photos_r2.php --apply          # copy missing objects to R2
 *   php scripts/backfill_member_photos_r2.php --apply --limit=100   # batch by 100 uploads
 *
 * Deploy order: run with --apply BEFORE deploying the R2-aware code,
 * deploy, then run again (idempotent) to pick up photos uploaded by the
 * old code in between.
 */

require_once __DIR__ . '/../config.php';
require_once ROOT_PATH . '/admin/backend/services/MemberPhotoMediaService.php';

use App\Services\MemberPhotoMediaService;

if (!MemberPhotoMediaService::isConfigured()) {
    fwrite(STDERR, "R2 media storage is not configured (MEZMUR_MEDIA_* missing in .fkss_env.php). Nothing to do.\n");
    exit(1);
}

$apply = in_array('--apply', $argv, true);
$limit = 0;
foreach ($argv as $arg) {
    if (strpos($arg, '--limit=') === 0) {
        $limit = max(0, (int)substr($arg, 8));
    }
}

$photoExt = '/\.(jpe?g|png|gif|webp|jfif|bmp)$/i';

// ---- gather targets (local photo files only) ----
$targets = [];

$publicDir = ADMIN_PATH . '/uploads/members/photos';
if (is_dir($publicDir)) {
    foreach (scandir($publicDir) ?: [] as $name) {
        if ($name === '.' || $name === '..') continue;
        $local = $publicDir . '/' . $name;
        if (is_file($local) && preg_match($photoExt, $name)) {
            $targets[] = ['local' => $local, 'stored' => 'uploads/members/photos/' . $name];
        }
    }
}

// Same resolution MemberFileService::privateRoot() uses (kept local so
// this script does not have to touch that class's private API).
$privateRoot = (defined('MEMBER_PRIVATE_STORAGE_PATH') && MEMBER_PRIVATE_STORAGE_PATH !== '')
    ? rtrim(MEMBER_PRIVATE_STORAGE_PATH, '/\\') . '/members'
    : dirname(ROOT_PATH) . '/ssms_private/members';
$guardianDir = $privateRoot . '/guardian_photos';
if (is_dir($guardianDir)) {
    foreach (scandir($guardianDir) ?: [] as $name) {
        if ($name === '.' || $name === '..') continue;
        $local = $guardianDir . '/' . $name;
        if (is_file($local) && preg_match($photoExt, $name)) {
            $targets[] = ['local' => $local, 'stored' => 'private://members/guardian_photos/' . $name];
        }
    }
}

usort($targets, static fn(array $a, array $b) => strcmp($a['stored'], $b['stored']));

printf(
    "%s — %d local photo(s) found.\n",
    $apply ? 'APPLY' : 'DRY RUN',
    count($targets)
);

$uploaded = 0;
$existing = 0;
$failed = 0;
$scanned = 0;

foreach ($targets as $t) {
    $scanned++;
    $head = MemberPhotoMediaService::head($t['stored']);
    if ($head['exists']) {
        $existing++;
        continue;
    }
    if (!$apply) {
        printf("  WOULD UPLOAD  %s (%d bytes)\n", $t['stored'], (int)@filesize($t['local']));
        continue;
    }
    if ($limit > 0 && $uploaded >= $limit) {
        printf("  limit reached after %d upload(s); re-run to continue.\n", $uploaded);
        break;
    }
    if (MemberPhotoMediaService::storeFile($t['local'], $t['stored'])) {
        $uploaded++;
        printf("  UPLOADED      %s\n", $t['stored']);
    } else {
        $failed++;
        printf("  FAILED        %s\n", $t['stored']);
    }
}

printf(
    "\nSummary: scanned=%d existing=%d uploaded=%d failed=%d%s\n",
    $scanned,
    $existing,
    $uploaded,
    $failed,
    $apply ? '' : ' (dry run — nothing was uploaded; re-run with --apply)'
);

exit($failed > 0 ? 1 : 0);
