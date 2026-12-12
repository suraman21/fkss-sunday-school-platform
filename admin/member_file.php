<?php
/**
 * Authenticated controller for private guardian photos and member documents.
 */

require_once __DIR__ . '/config.php';
require_once __DIR__ . '/backend/services/MemberFileService.php';
require_once __DIR__ . '/backend/services/MemberPhotoMediaService.php';

requireAuth();
if (!hasRole(['super_admin', 'school_admin', 'info_dept', 'hr_dept'])) {
    http_response_code(403);
    exit('Access denied.');
}

$memberId = (int)($_GET['member_id'] ?? 0);
$field = (string)($_GET['field'] ?? '');
$allowedFields = [
    'guardian_photo_path' => 'guardian_photo',
    'doc_school_records_path' => 'school_records',
    'doc_spiritual_path' => 'spiritual_document',
    'doc_signed_form_path' => 'signed_form',
];
if ($memberId <= 0 || !isset($allowedFields[$field])) {
    http_response_code(404);
    exit('File not found.');
}

$stmt = $conn->prepare("SELECT `{$field}` AS stored_path FROM members WHERE id=? LIMIT 1");
if (!$stmt) {
    reportInternalError('Private member file lookup prepare failed', $conn->error);
    http_response_code(503);
    exit('File is temporarily unavailable.');
}
$stmt->bind_param('i', $memberId);
$stmt->execute();
$row = $stmt->get_result()->fetch_assoc();
$stmt->close();

$storedValue = (string)($row['stored_path'] ?? '');

// Telegram-style ladder step for small display slots: ?size=160|320|640|1280
// (allowlisted ints only). Anything else — and any missing rendition —
// falls through to the original file below, so a slot never 404s just
// because a ladder step has not been generated yet.
$size = (int)($_GET['size'] ?? 0);
if (!in_array($size, \App\Services\MemberPhotoMediaService::RENDITION_SIZES, true)) {
    $size = 0;
}

// R2-backed guardian photo: hand the browser a short-lived signed GET
// instead of streaming the bytes through PHP (same idea as hymn audio).
// head() first, so a not-yet-backfilled object falls through to the
// local-disk path below — serving works in both worlds.
if ($row && \App\Services\MemberPhotoMediaService::isConfigured()) {
    if ($size > 0) {
        $rendKey = \App\Services\MemberPhotoMediaService::renditionKey($storedValue, $size);
        if ($rendKey !== '' && \App\Services\MemberPhotoMediaService::headKey($rendKey)) {
            $signed = \App\Services\MemberPhotoMediaService::signedGetKey($rendKey, 300);
            if ($signed !== '') {
                header('Location: ' . $signed, true, 302);
                exit;
            }
        }
    }
    $signed = \App\Services\MemberPhotoMediaService::signedGetUrl($storedValue, 300);
    if ($signed !== '' && \App\Services\MemberPhotoMediaService::head($storedValue)['exists']) {
        header('Location: ' . $signed, true, 302);
        exit;
    }
}

$path = $row ? \App\Services\MemberFileService::resolvePrivatePath($storedValue) : null;
if ($path !== null && $size > 0) {
    // Local ladder rendition sitting next to the original file.
    $rendLocal = dirname($path) . '/' . pathinfo(basename($path), PATHINFO_FILENAME) . '@' . $size . '.webp';
    if (is_file($rendLocal)) {
        $path = $rendLocal;
    }
}
$mime = $path ? \App\Services\MemberFileService::mimeForPath($path) : null;
if ($path === null || $mime === null) {
    http_response_code(404);
    exit('File not found.');
}

$extensionByMime = [
    'image/jpeg' => 'jpg',
    'image/png' => 'png',
    'image/gif' => 'gif',
    'image/webp' => 'webp',
    'image/bmp' => 'bmp',
    'image/x-ms-bmp' => 'bmp',
    'application/pdf' => 'pdf',
];
$downloadName = $allowedFields[$field] . '_' . $memberId . '.' . ($extensionByMime[$mime] ?? 'bin');

if (session_status() === PHP_SESSION_ACTIVE) {
    session_write_close();
}
header('Content-Type: ' . $mime);
header('Content-Length: ' . (string)filesize($path));
if ($mime === 'application/pdf') {
    header('Content-Disposition: attachment; filename="' . $downloadName . '"');
} else {
    header('Content-Disposition: inline; filename="' . $downloadName . '"');
}
header('Cache-Control: private, no-store, max-age=0');
header('Pragma: no-cache');
header('X-Content-Type-Options: nosniff');
header('Cross-Origin-Resource-Policy: same-origin');
header("Content-Security-Policy: default-src 'none'; sandbox");
readfile($path);
exit;
