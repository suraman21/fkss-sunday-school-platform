<?php
/**
 * Validates and stores member photos/documents.
 *
 * Student photos retain their legacy web-path contract for the browser/mobile
 * clients. Guardian photos and identity/supporting documents are private and
 * are only resolved by the authenticated member_file.php controller.
 */

namespace App\Services;

require_once __DIR__ . '/MemberPhotoMediaService.php';

final class MemberFileService
{
    public const MAX_BYTES = 5242880;
    /** Stored master longest-side cap — Telegram-style downscale target. */
    public const STORAGE_MAX_EDGE = 4096;
    public const PRIVATE_PREFIX = 'private://members/';

    private const IMAGE_MIMES = [
        'image/jpeg' => 'jpg',
        'image/png' => 'png',
        'image/gif' => 'gif',
        'image/webp' => 'webp',
        'image/bmp' => 'bmp',
        'image/x-ms-bmp' => 'bmp',
    ];

    private const FIELDS = [
        'student_photo' => ['category' => 'photos', 'private' => false, 'pdf' => false],
        'guardian_photo' => ['category' => 'guardian_photos', 'private' => true, 'pdf' => false],
        'doc_school_records' => ['category' => 'docs', 'private' => true, 'pdf' => true],
        'doc_spiritual' => ['category' => 'docs', 'private' => true, 'pdf' => true],
        'doc_signed_form' => ['category' => 'docs', 'private' => true, 'pdf' => true],
    ];

    /**
     * @return array{path:?string,error:?string}
     */
    public static function storeRequestUpload(string $field, bool $deferRenditions = false): array
    {
        if (!isset(self::FIELDS[$field])) {
            return ['path' => null, 'error' => 'Unsupported upload field.'];
        }
        if (!isset($_FILES[$field]) || (int)($_FILES[$field]['error'] ?? UPLOAD_ERR_NO_FILE) === UPLOAD_ERR_NO_FILE) {
            return ['path' => null, 'error' => null];
        }

        $file = $_FILES[$field];
        $error = (int)($file['error'] ?? UPLOAD_ERR_NO_FILE);
        if ($error !== UPLOAD_ERR_OK) {
            return ['path' => null, 'error' => self::uploadError($error)];
        }

        $tmp = (string)($file['tmp_name'] ?? '');
        if ($tmp === '' || !is_uploaded_file($tmp)) {
            return ['path' => null, 'error' => 'The uploaded file could not be verified.'];
        }
        $size = @filesize($tmp);
        if ($size === false || $size <= 0 || $size > self::MAX_BYTES) {
            return ['path' => null, 'error' => 'File must be between 1 byte and 5 MB.'];
        }

        $spec = self::FIELDS[$field];
        $mime = self::detectMime($tmp);
        $extension = self::IMAGE_MIMES[$mime] ?? null;
        $reencodedTmp = null;
        if ($extension !== null) {
            $gis = @getimagesize($tmp);
            if ($gis === false) {
                return ['path' => null, 'error' => 'The file is not a valid image.'];
            }
            // Decompression-bomb guard: reject absurd dimensions before any
            // decode (a small PNG can declare a gigantic canvas).
            if ($gis[0] < 8 || $gis[1] < 8
                || $gis[0] > \App\Services\MemberPhotoMediaService::MAX_DIMENSION
                || $gis[1] > \App\Services\MemberPhotoMediaService::MAX_DIMENSION
                || ($gis[0] * $gis[1]) > \App\Services\MemberPhotoMediaService::MAX_PIXELS) {
                return ['path' => null, 'error' => 'Image dimensions are too large to process.'];
            }
            // Re-encode the image to strip EXIF metadata and any appended
            // payload (polyglot protection). Falls back to the original upload
            // when GD is unavailable or re-encoding fails.
            $reencodedTmp = self::reencodeImage($tmp, $mime, $extension);
            if ($reencodedTmp !== null) {
                $tmp = $reencodedTmp;
            }
        } elseif (!empty($spec['pdf']) && $mime === 'application/pdf' && self::hasPdfHeader($tmp)) {
            $extension = 'pdf';
        } else {
            return ['path' => null, 'error' => 'Only verified JPG, PNG, GIF, WebP, BMP, or PDF files are allowed.'];
        }

        try {
            $random = bin2hex(random_bytes(16));
        } catch (\Throwable $error) {
            if ($reencodedTmp !== null) @unlink($reencodedTmp);
            return ['path' => null, 'error' => 'Secure upload naming is unavailable.'];
        }
        $name = $random . '.' . $extension;

        $saveFile = static function (string $source, string $target): bool {
            // Re-encoded files are our own temp files (not uploads), so use
            // rename/copy instead of move_uploaded_file.
            if (@rename($source, $target)) {
                return true;
            }
            if (@copy($source, $target)) {
                @unlink($source);
                return true;
            }
            return false;
        };

        if (!empty($spec['private'])) {
            // Guardian photos join the R2 read path when configured
            // (member_file.php signs the GET); if the bucket store fails
            // we fall back to local disk, which serving still supports.
            if ($spec['category'] === 'guardian_photos'
                && MemberPhotoMediaService::isConfigured()
                && MemberPhotoMediaService::storeFile($tmp, 'members/guardian_photos/' . $name, $mime)) {
                $storedPath = self::PRIVATE_PREFIX . $spec['category'] . '/' . $name;
                if (!$deferRenditions) {
                    // Square-crop ladder for guardian photos too (served via
                    // member_file.php?size=). Fail-soft, before tmp cleanup.
                    MemberPhotoMediaService::generateRenditions($tmp, $storedPath);
                }
                $cleanupTemp = $reencodedTmp !== null;
                if ($reencodedTmp !== null && !$deferRenditions) @unlink($reencodedTmp);
                return [
                    'path' => $storedPath, 'error' => null,
                    'rendition_source' => $deferRenditions ? $tmp : null,
                    'rendition_cleanup' => $deferRenditions && $cleanupTemp,
                ];
            }
            $base = self::privateRoot();
            $dir = $base . '/' . $spec['category'];
            if (!self::ensureDirectory($dir, 0700)) {
                if ($reencodedTmp !== null) @unlink($reencodedTmp);
                return ['path' => null, 'error' => 'Private document storage is unavailable.'];
            }
            $target = $dir . '/' . $name;
            $ok = ($reencodedTmp !== null)
                ? $saveFile($tmp, $target)
                : move_uploaded_file($tmp, $target);
            if (!$ok) {
                if ($reencodedTmp !== null) @unlink($reencodedTmp);
                return ['path' => null, 'error' => 'The file could not be saved.'];
            }
            @chmod($target, 0600);
            if ($spec['category'] === 'guardian_photos' && !$deferRenditions) {
                MemberPhotoMediaService::generateRenditions(
                    $target, self::PRIVATE_PREFIX . $spec['category'] . '/' . $name
                );
            }
            if ($reencodedTmp !== null) @unlink($reencodedTmp);
            return [
                'path' => self::PRIVATE_PREFIX . $spec['category'] . '/' . $name, 'error' => null,
                'rendition_source' => ($deferRenditions && $spec['category'] === 'guardian_photos') ? $target : null,
                'rendition_cleanup' => false,
            ];
        }

        $publicStored = 'uploads/members/' . $spec['category'] . '/' . $name;
        if (MemberPhotoMediaService::isConfigured()) {
            // R2 is the read path for student photos: no local copy is
            // written, the CDN serves the object under the same key.
            if (!MemberPhotoMediaService::storeFile($tmp, $publicStored, $mime)) {
                if ($reencodedTmp !== null) @unlink($reencodedTmp);
                return ['path' => null, 'error' => 'Cloud storage is unavailable. Please try again.'];
            }
            if ($spec['category'] === 'photos' && !$deferRenditions) {
                // Square-crop ladder — fail-soft, before tmp cleanup.
                MemberPhotoMediaService::generateRenditions($tmp, $publicStored);
            }
            $renditionTemp = $reencodedTmp !== null;
            if ($reencodedTmp !== null && !$deferRenditions) @unlink($reencodedTmp);
            return [
                'path' => $publicStored, 'error' => null,
                'rendition_source' => ($deferRenditions && $spec['category'] === 'photos') ? $tmp : null,
                'rendition_cleanup' => $deferRenditions && $renditionTemp,
            ];
        }
        $dir = self::publicRoot() . '/' . $spec['category'];
        if (!self::ensureDirectory($dir, 0755)) {
            if ($reencodedTmp !== null) @unlink($reencodedTmp);
            return ['path' => null, 'error' => 'Photo storage is unavailable.'];
        }
        $target = $dir . '/' . $name;
        $ok = ($reencodedTmp !== null)
            ? $saveFile($tmp, $target)
            : move_uploaded_file($tmp, $target);
        if (!$ok) {
            if ($reencodedTmp !== null) @unlink($reencodedTmp);
            return ['path' => null, 'error' => 'The photo could not be saved.'];
        }
        @chmod($target, 0644);
        if ($spec['category'] === 'photos' && !$deferRenditions) {
            MemberPhotoMediaService::generateRenditions($target, $publicStored);
        }
        if ($reencodedTmp !== null) @unlink($reencodedTmp);
        return [
            'path' => 'uploads/members/' . $spec['category'] . '/' . $name, 'error' => null,
            'rendition_source' => ($deferRenditions && $spec['category'] === 'photos') ? $target : null,
            'rendition_cleanup' => false,
        ];
    }

    /** Resolve only private URI paths or the two protected legacy directories. */
    public static function resolvePrivatePath(string $storedPath): ?string
    {
        if (preg_match('#^private://members/(docs|guardian_photos)/([a-f0-9]{32}\.(?:jpg|png|gif|webp|bmp|pdf))$#D', $storedPath, $match)) {
            $candidate = self::privateRoot() . '/' . $match[1] . '/' . $match[2];
            return is_file($candidate) ? $candidate : null;
        }

        $legacy = str_replace('\\', '/', trim($storedPath));
        $legacy = ltrim($legacy, '/');
        if (strpos($legacy, 'admin/') === 0) {
            $legacy = substr($legacy, 6);
        }
        if (!preg_match('#^uploads/members/(docs|guardian_photos)/([^/]+)$#D', $legacy, $match)) {
            return null;
        }
        if ($match[2] !== basename($match[2])) {
            return null;
        }
        $candidate = self::publicRoot() . '/' . $match[1] . '/' . $match[2];
        $root = realpath(self::publicRoot() . '/' . $match[1]);
        $real = realpath($candidate);
        if ($root === false || $real === false || strpos($real, $root . DIRECTORY_SEPARATOR) !== 0 || !is_file($real)) {
            return null;
        }
        return $real;
    }

    public static function mimeForPath(string $path): ?string
    {
        $mime = self::detectMime($path);
        if (isset(self::IMAGE_MIMES[$mime])) {
            return @getimagesize($path) !== false ? $mime : null;
        }
        if ($mime === 'application/pdf' && self::hasPdfHeader($path)) {
            return $mime;
        }
        return null;
    }

    public static function discard(?string $storedPath): void
    {
        if (!$storedPath) {
            return;
        }
        // R2-backed photo → drop the object too (its bytes never touched
        // disk). deleteObject is a no-op for keys that were never stored.
        if (MemberPhotoMediaService::isConfigured()
            && MemberPhotoMediaService::isPhotoPath($storedPath)) {
            MemberPhotoMediaService::deleteObject($storedPath);
        }
        $path = self::resolvePrivatePath($storedPath);
        if ($path === null && preg_match('#^uploads/members/photos/([a-f0-9]{32}\.(?:jpg|png|gif|webp|bmp))$#D', $storedPath, $match)) {
            $path = self::publicRoot() . '/photos/' . $match[1];
        }
        if ($path !== null && is_file($path)) {
            @unlink($path);
        }
    }

    private static function publicRoot(): string
    {
        return defined('ADMIN_PATH') ? ADMIN_PATH . '/uploads/members' : dirname(__DIR__, 2) . '/uploads/members';
    }

    private static function privateRoot(): string
    {
        if (defined('MEMBER_PRIVATE_STORAGE_PATH') && MEMBER_PRIVATE_STORAGE_PATH !== '') {
            return rtrim(MEMBER_PRIVATE_STORAGE_PATH, '/\\') . '/members';
        }
        $projectRoot = defined('ROOT_PATH') ? ROOT_PATH : dirname(__DIR__, 3);
        return dirname($projectRoot) . '/ssms_private/members';
    }

    private static function ensureDirectory(string $dir, int $mode): bool
    {
        return (is_dir($dir) || @mkdir($dir, $mode, true)) && is_dir($dir) && is_writable($dir);
    }

    private static function reencodeImage(string $source, string $mime, string $extension): ?string
    {
        if (!extension_loaded('gd')) {
            error_log('MemberFileService: GD not available; skipping image re-encode.');
            return null;
        }
        try {
            $img = null;
            switch ($mime) {
                case 'image/jpeg': $img = @imagecreatefromjpeg($source); break;
                case 'image/png':  $img = @imagecreatefrompng($source); break;
                case 'image/gif':  $img = @imagecreatefromgif($source); break;
                case 'image/webp': $img = function_exists('imagecreatefromwebp') ? @imagecreatefromwebp($source) : null; break;
                case 'image/bmp':
                case 'image/x-ms-bmp': $img = function_exists('imagecreatefrombmp') ? @imagecreatefrombmp($source) : null; break;
            }
            if (!($img instanceof \GdImage)) {
                return null;
            }
            // Phone photos carry an EXIF rotation tag that re-encoding
            // strips — bake the orientation into the pixels first.
            $img = \App\Services\MemberPhotoMediaService::applyExifOrientation($img, $source);
            // Telegram-style master cap: keep the stored original light —
            // the ladder only serves ≤1280 and prints stop at 4096.
            $edge = max(imagesx($img), imagesy($img));
            if ($edge > self::STORAGE_MAX_EDGE) {
                $scale = self::STORAGE_MAX_EDGE / $edge;
                $nw = max(8, (int)round(imagesx($img) * $scale));
                $nh = max(8, (int)round(imagesy($img) * $scale));
                $scaled = imagecreatetruecolor($nw, $nh);
                if ($scaled instanceof \GdImage) {
                    if ($extension === 'png' || $extension === 'webp') {
                        imagealphablending($scaled, false);
                        imagesavealpha($scaled, true);
                        imagefill($scaled, 0, 0, imagecolorallocatealpha($scaled, 255, 255, 255, 127));
                    } else {
                        imagefill($scaled, 0, 0, imagecolorallocate($scaled, 255, 255, 255));
                    }
                    imagecopyresampled($scaled, $img, 0, 0, 0, 0, $nw, $nh, imagesx($img), imagesy($img));
                    imagedestroy($img);
                    $img = $scaled;
                }
            }
            $tmp = tempnam(sys_get_temp_dir(), 'reenc_');
            if ($tmp === false) {
                imagedestroy($img);
                return null;
            }
            $ok = false;
            switch ($extension) {
                case 'jpg':  $ok = @imagejpeg($img, $tmp, 90); break;
                case 'png':  $ok = @imagepng($img, $tmp, 6); break;
                case 'gif':  $ok = @imagegif($img, $tmp); break;
                case 'webp': $ok = function_exists('imagewebp') ? @imagewebp($img, $tmp, 90) : false; break;
                case 'bmp':  $ok = function_exists('imagebmp') ? @imagebmp($img, $tmp) : false; break;
            }
            imagedestroy($img);
            if (!$ok || !is_file($tmp) || filesize($tmp) <= 0) {
                @unlink($tmp);
                return null;
            }
            return $tmp;
        } catch (\Throwable $reencError) {
            // Contract: a re-encode problem falls back to the ORIGINAL
            // upload — it never fails the save that triggered it.
            error_log('MemberFileService: image re-encode failed (fail-soft): ' . $reencError->getMessage());
            return null;
        }
    }

    private static function detectMime(string $path): string
    {
        if (!class_exists('finfo')) {
            return '';
        }
        $finfo = new \finfo(FILEINFO_MIME_TYPE);
        return strtolower((string)$finfo->file($path));
    }

    private static function hasPdfHeader(string $path): bool
    {
        $handle = @fopen($path, 'rb');
        if (!$handle) {
            return false;
        }
        $header = fread($handle, 5);
        fclose($handle);
        return $header === '%PDF-';
    }

    private static function uploadError(int $error): string
    {
        $messages = [
            UPLOAD_ERR_INI_SIZE => 'File exceeds the server upload limit.',
            UPLOAD_ERR_FORM_SIZE => 'File exceeds the form upload limit.',
            UPLOAD_ERR_PARTIAL => 'Upload was interrupted. Please try again.',
            UPLOAD_ERR_NO_TMP_DIR => 'Temporary upload storage is unavailable.',
            UPLOAD_ERR_CANT_WRITE => 'The server could not write the upload.',
            UPLOAD_ERR_EXTENSION => 'The upload was blocked by the server.',
        ];
        return $messages[$error] ?? 'The upload could not be completed.';
    }
}
