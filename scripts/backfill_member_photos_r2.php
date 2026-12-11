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
 * Ladder renditions (Telegram's a/b/c/d avatar sizes): with --renditions
 * the run also ensures every photo has its square-crop WebP siblings
 * {stem}@160/320/640/1280.webp — HEAD-checked first (existing renditions
 * are never overwritten), generated from the local original, and for
 * R2-only originals (uploaded while R2 was already the write path) the
 * original is downloaded to a temp file first. Never deletes anything.
 *
 * Modes (from the repository root, on the server):
 *   php scripts/backfill_member_photos_r2.php                  # DRY RUN — lists what would upload
 *   php scripts/backfill_member_photos_r2.php --apply          # copy missing objects to R2
 *   php scripts/backfill_member_photos_r2.php --apply --limit=100   # batch by 100 uploads
 *   php scripts/backfill_member_photos_r2.php --renditions     # DRY RUN — lists missing ladder steps
 *   php scripts/backfill_member_photos_r2.php --apply --renditions  # originals + ladder steps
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
$renditions = in_array('--renditions', $argv, true);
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
$rendExisting = 0;
$rendWould = 0;
$rendGenerated = 0;
$rendFailed = 0;

foreach ($targets as $t) {
    $scanned++;
    $head = MemberPhotoMediaService::head($t['stored']);
    if ($head['exists']) {
        $existing++;
    } elseif (!$apply) {
        printf("  WOULD UPLOAD  %s (%d bytes)\n", $t['stored'], (int)@filesize($t['local']));
    } else {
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

    if ($renditions) {
        $missing = [];
        foreach (MemberPhotoMediaService::RENDITION_SIZES as $size) {
            $rKey = MemberPhotoMediaService::renditionKey($t['stored'], $size);
            if ($rKey !== '' && !MemberPhotoMediaService::headKey($rKey)) {
                $missing[] = $size;
            }
        }
        if ($missing === []) {
            $rendExisting++;
        } elseif (!$apply) {
            printf("  WOULD RENDITION %s → @%s\n", $t['stored'], implode('/@', $missing));
            $rendWould++;
        } else {
            $written = MemberPhotoMediaService::generateRenditions($t['local'], $t['stored'], $missing);
            if (count($written) === count($missing)) {
                $rendGenerated++;
                printf("  RENDITION     %s → @%s\n", $t['stored'], implode('/@', $written));
            } else {
                $rendFailed++;
                printf("  RENDITION FAIL %s (wrote @%s)\n", $t['stored'], implode('/@', $written));
            }
        }
    }
}

// ---- ladder renditions for R2-only originals: photos uploaded while R2
// was already the write path have no local file to scan above, so their
// renditions are generated from a temporary download of the original.
// Prepared statement only (this script never runs ad-hoc queries). ----
$dbScanned = 0;
$dbExisting = 0;
$dbWould = 0;
$dbGenerated = 0;
$dbFailed = 0;
$dbNoOriginal = 0;
if ($renditions) {
    $stmt = $conn->prepare(
        'SELECT stored_path FROM member_photo_candidates
          WHERE archived = 0 AND stored_path <> \'\'
          ORDER BY stored_path'
    );
    if ($stmt && $stmt->execute()) {
        $res = $stmt->get_result();
        while ($row = $res->fetch_assoc()) {
            $path = (string)($row['stored_path'] ?? '');
            if ($path === '') {
                continue;
            }
            $local = null;
            if (strpos($path, 'uploads/members/photos/') === 0) {
                $local = ADMIN_PATH . '/' . $path;
            } elseif (strpos($path, 'private://members/guardian_photos/') === 0) {
                $local = $guardianDir . '/' . basename($path);
            }
            if ($local !== null && is_file($local)) {
                continue; // already covered by the local scan above
            }
            $dbScanned++;
            $missing = [];
            foreach (MemberPhotoMediaService::RENDITION_SIZES as $size) {
                $rKey = MemberPhotoMediaService::renditionKey($path, $size);
                if ($rKey !== '' && !MemberPhotoMediaService::headKey($rKey)) {
                    $missing[] = $size;
                }
            }
            if ($missing === []) {
                $dbExisting++;
                continue;
            }
            if (!MemberPhotoMediaService::head($path)['exists']) {
                $dbNoOriginal++;
                printf("  NO ORIGINAL   %s\n", $path);
                continue;
            }
            if (!$apply) {
                printf("  WOULD RENDITION %s → @%s\n", $path, implode('/@', $missing));
                $dbWould++;
                continue;
            }
            $tmp = MemberPhotoMediaService::downloadToFile($path, 6 * 1024 * 1024);
            if ($tmp === '') {
                $dbFailed++;
                printf("  DOWNLOAD FAIL %s\n", $path);
                continue;
            }
            // $deleteSource=true: the service removes the temp download.
            $written = MemberPhotoMediaService::generateRenditions($tmp, $path, $missing, true);
            if (count($written) === count($missing)) {
                $dbGenerated++;
                printf("  RENDITION     %s → @%s\n", $path, implode('/@', $written));
            } else {
                $dbFailed++;
                printf("  RENDITION FAIL %s (wrote @%s)\n", $path, implode('/@', $written));
            }
        }
        $stmt->close();
    }
}

if ($renditions) {
    printf(
        "Renditions: local existing=%d generated=%d failed=%d | r2-only scanned=%d existing=%d generated=%d failed=%d no-original=%d%s\n",
        $rendExisting,
        $rendGenerated,
        $rendFailed,
        $dbScanned,
        $dbExisting,
        $dbGenerated,
        $dbFailed,
        $dbNoOriginal,
        $apply ? '' : sprintf(' | would-generate=%d', $rendWould + $dbWould)
    );
}

printf(
    "\nSummary: scanned=%d existing=%d uploaded=%d failed=%d%s\n",
    $scanned,
    $existing,
    $uploaded,
    $failed,
    $apply ? '' : ' (dry run — nothing was uploaded; re-run with --apply)'
);

exit(($failed + $rendFailed + $dbFailed) > 0 ? 1 : 0);
