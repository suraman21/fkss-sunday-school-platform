<?php
/**
 * ════════════════════════════════════════════════════════════
 * MemberPhotoMediaService — member profile photo storage on R2
 * ════════════════════════════════════════════════════════════
 *   THE BIG RULE (same streaming shape as MezmurMediaService):
 *   photo BYTES are served from Cloudflare R2, never from the
 *   shared-hosting disk on the read path. This service:
 *     1. hands out SHORT-LIVED presigned upload URLs so the
 *        mobile app can PUT a photo DIRECTLY to R2,
 *     2. stores server-received uploads (web forms, the legacy
 *        multipart endpoint, the ZIP airlock) onto R2 with a
 *        signed PUT, and
 *     3. rebuilds public read URLs at display time from the
 *        stored path — the media hostname stays ONE config value.
 *
 *   KEY SCHEME — deliberately identical to the DB value, so the
 *   backfill never rewrites a single row and every legacy display
 *   helper keeps working:
 *     public student photos  stored as uploads/members/photos/{name}
 *                            → R2 key uploads/members/photos/{name}
 *     private guardian photo stored as private://members/guardian_photos/{name}
 *                            → R2 key members/guardian_photos/{name}
 *                            (served through admin/member_file.php)
 *
 *   Public URL  = MEZMUR_MEDIA_PUBLIC_BASE + '/' + key
 *   (same custom domain as hymn audio, e.g.
 *    https://media.fkss.arkeonethiopia.com)
 *
 *   Configuration is the EXISTING MEZMUR_MEDIA_* set from
 *   env.example.php — no new constants. When absent every
 *   operation reports "not configured" and the whole photo
 *   pipeline falls back to local disk exactly as before.
 *
 *   The SigV4 presign core mirrors MezmurMediaService's (hand-rolled,
 *   no AWS SDK — the codebase has no autoloader for app classes).
 *   It is kept local to this service on purpose: audio must never
 *   break because of a photo change, and vice versa.
 * ════════════════════════════════════════════════════════════
 */

namespace App\Services;

final class MemberPhotoMediaService
{
    /** stored paths this service can serve publicly (student photos). */
    public const PUBLIC_PHOTO_PREFIX = 'uploads/members/photos/';

    /** private guardian photo URI prefix (MemberFileService contract). */
    public const GUARDIAN_URI_PREFIX = 'private://members/guardian_photos/';

    /** R2 key prefix for guardian photos (private namespace, no public read). */
    public const GUARDIAN_KEY_PREFIX = 'members/guardian_photos/';

    // ── configuration (fallback-safe, same constants as audio) ──
    private static function cfg(string $name): string
    {
        return defined($name) ? trim((string)constant($name)) : '';
    }

    /** "Is R2 wired up?" gate used by every op. */
    public static function isConfigured(): bool
    {
        return self::cfg('MEZMUR_MEDIA_ACCOUNT_ID') !== ''
            && self::cfg('MEZMUR_MEDIA_ACCESS_KEY_ID') !== ''
            && self::cfg('MEZMUR_MEDIA_SECRET_ACCESS_KEY') !== ''
            && self::cfg('MEZMUR_MEDIA_BUCKET') !== '';
    }

    public static function notConfiguredMessage(): string
    {
        return 'R2 media storage is not configured on this server. Ask the administrator to set the MEZMUR_MEDIA_* values in .fkss_env.php.';
    }

    private static function bucket(): string
    {
        $b = self::cfg('MEZMUR_MEDIA_BUCKET');
        return $b !== '' ? $b : 'fkss-media';
    }

    private static function endpoint(): string
    {
        $id = self::cfg('MEZMUR_MEDIA_ACCOUNT_ID');
        return 'https://' . $id . '.r2.cloudflarestorage.com';
    }

    private static function publicBase(): string
    {
        return rtrim(self::cfg('MEZMUR_MEDIA_PUBLIC_BASE'), '/');
    }

    // ── key mapping ────────────────────────────────────────────

    /**
     * R2 object key for a stored photo path. Empty for anything that
     * is not a member photo path (documents stay on disk).
     */
    public static function keyFor(string $storedPath): string
    {
        $storedPath = ltrim(trim($storedPath), '/');
        if ($storedPath === '') {
            return '';
        }
        if (strpos($storedPath, self::PUBLIC_PHOTO_PREFIX) === 0) {
            return $storedPath;
        }
        // Private guardian URI → plain object key (never publicly read;
        // member_file.php is the only door and it signs its own GETs).
        if (strpos($storedPath, self::GUARDIAN_URI_PREFIX) === 0) {
            return self::GUARDIAN_KEY_PREFIX . substr($storedPath, strlen(self::GUARDIAN_URI_PREFIX));
        }
        return '';
    }

    /** True when this stored path is a member photo this service owns. */
    public static function isPhotoPath(string $storedPath): bool
    {
        return self::keyFor($storedPath) !== '';
    }

    /**
     * Public CDN URL for a stored path. Empty when R2 is not
     * configured or the path is not a public photo — callers must
     * then fall back to their legacy local-path rendering, so a
     * deployment without R2 behaves exactly like today.
     */
    public static function publicUrl(?string $storedPath): string
    {
        if ($storedPath === null || $storedPath === '' || !self::isConfigured()) {
            return '';
        }
        $key = self::keyFor($storedPath);
        if ($key === '' || strpos($key, self::GUARDIAN_KEY_PREFIX) === 0) {
            return ''; // guardian photos are never public
        }
        $base = self::publicBase();
        if ($base === '') {
            return '';
        }
        return $base . '/' . ltrim($key, '/');
    }

    /**
     * Short-lived signed GET against the R2 S3 API endpoint — used by
     * member_file.php to hand a guardian photo to an authenticated
     * browser without proxying the bytes through PHP.
     */
    public static function signedGetUrl(string $storedPath, int $expiresSeconds = 300): string
    {
        if (!self::isConfigured()) {
            return '';
        }
        $key = self::keyFor($storedPath);
        if ($key === '') {
            return '';
        }
        return self::presign('GET', $key, $expiresSeconds);
    }

    // ── object operations ──────────────────────────────────────

    /** Signed HEAD: does the object exist (and what size)? */
    public static function head(string $storedPath): array
    {
        // returns ['exists' => bool, 'size' => int]
        if (!self::isConfigured()) {
            return ['exists' => false, 'size' => 0];
        }
        $key = self::keyFor($storedPath);
        if ($key === '') {
            return ['exists' => false, 'size' => 0];
        }
        $res = self::http('HEAD', self::presign('HEAD', $key, 120));
        $exists = in_array($res['status'], [200, 206], true);
        $size = (int)($res['headers']['content-length'] ?? 0);
        return ['exists' => $exists, 'size' => $size];
    }

    /**
     * Server-side store: stream a local file to R2 with a signed PUT
     * (content-type signed, body UNSIGNED-PAYLOAD — the same scheme
     * the browser direct-upload uses). Used by the compat paths that
     * still receive bytes in PHP: web forms, the legacy multipart
     * photo endpoint, and the ZIP airlock importer.
     *
     * @return bool true when the object is on R2
     */
    public static function storeFile(string $localPath, string $storedPath, string $contentType = ''): bool
    {
        if (!self::isConfigured() || !is_file($localPath)) {
            return false;
        }
        $key = self::keyFor($storedPath);
        if ($key === '') {
            return false;
        }
        $size = (int)@filesize($localPath);
        if ($size <= 0) {
            return false;
        }
        if ($contentType === '') {
            $contentType = self::contentTypeForPath($storedPath);
        }
        $url = self::presign('PUT', $key, 900, [
            'content-type' => $contentType,
            'content-length' => (string)$size,
        ]);
        return self::putFile($url, $localPath, $contentType, $size);
    }

    /**
     * Download an object to a local temp file (confirm flow +
     * backfill verification). Returns the temp path or ''.
     * $maxBytes guards the download: a hostile object larger than
     * the photo ceiling is truncated-checked and rejected.
     */
    public static function downloadToFile(string $storedPath, int $maxBytes): string
    {
        if (!self::isConfigured()) {
            return '';
        }
        $key = self::keyFor($storedPath);
        if ($key === '') {
            return '';
        }
        $url = self::presign('GET', $key, 300);
        $tmp = tempnam(sys_get_temp_dir(), 'mphoto_');
        if ($tmp === false) {
            return '';
        }
        $ok = self::downloadUrlToFile($url, $tmp, $maxBytes);
        if (!$ok) {
            @unlink($tmp);
            return '';
        }
        return $tmp;
    }

    /** Best-effort object delete (404 = already gone = success). */
    public static function deleteObject(string $storedPath): bool
    {
        if (!self::isConfigured()) {
            return false;
        }
        $key = self::keyFor($storedPath);
        if ($key === '') {
            return false;
        }
        $res = self::http('DELETE', self::presign('DELETE', $key, 120));
        return $res['status'] >= 200 && $res['status'] < 300;
    }

    /**
     * Phase 1 of the direct upload: a presigned PUT for a NEW photo
     * key. Content-type AND content-length are signed, so storage
     * rejects a PUT whose size or type differs from what was
     * reserved (same contract as the audio uploader).
     *
     * @return array{ok:bool,message:string,upload_url?:string,key?:string,
     *               content_type?:string,content_length?:int,expires_in?:int}
     */
    public static function beginDirectUpload(string $storedPath, int $size, string $contentType): array
    {
        if (!self::isConfigured()) {
            return ['ok' => false, 'message' => self::notConfiguredMessage()];
        }
        $key = self::keyFor($storedPath);
        if ($key === '') {
            return ['ok' => false, 'message' => 'That path is not a member photo path.'];
        }
        // 2 MB hard cap — mirrors PhotoUploadService::MAX_BYTES without
        // a class dependency (the two services include each other's
        // storage calls; keeping the ceiling literal breaks the cycle).
        if ($size <= 0 || $size > 2 * 1024 * 1024) {
            return ['ok' => false, 'message' => 'Photos must be between 1 byte and 2 MB.'];
        }
        if ($contentType === '') {
            $contentType = self::contentTypeForPath($storedPath);
        }
        $uploadUrl = self::presign('PUT', $key, 900, [
            'content-type' => $contentType,
            'content-length' => (string)$size,
        ]);
        return [
            'ok' => true,
            'message' => 'Signed upload ready.',
            'upload_url' => $uploadUrl,
            'key' => $key,
            'content_type' => $contentType,
            'content_length' => $size,
            'expires_in' => 900,
        ];
    }

    // ── content types (chosen HERE, never taken from the client) ─
    private static function contentTypeForPath(string $path): string
    {
        $ext = strtolower((string)pathinfo(parse_url($path, PHP_URL_PATH) ?? $path, PATHINFO_EXTENSION));
        $map = [
            'jpg'  => 'image/jpeg',
            'jpeg' => 'image/jpeg',
            'webp' => 'image/webp',
            'png'  => 'image/png',
            'gif'  => 'image/gif',
            'bmp'  => 'image/bmp',
        ];
        return $map[$ext] ?? 'application/octet-stream';
    }

    // ══════════════════════════════════════════════════════════
    // SigV4 (S3-compatible) signing core — mirrors MezmurMediaService
    // ══════════════════════════════════════════════════════════

    private static function hmac(string $key, string $data): string
    {
        return hash_hmac('sha256', $data, $key, true);
    }

    private static function rfc3986(string $s): string
    {
        return rawurlencode($s);
    }

    private static function signingKey(string $secret, string $date): string
    {
        $kDate = self::hmac('AWS4' . $secret, $date);
        $kRegion = self::hmac($kDate, 'auto');            // R2 region is always 'auto'
        $kService = self::hmac($kRegion, 's3');
        return self::hmac($kService, 'aws4_request');
    }

    /**
     * Build a presigned URL (PUT upload / GET read / HEAD / DELETE).
     *
     * @param array<string,string> $extraHeaders header-name => value to sign
     */
    private static function presign(string $method, string $key, int $expiresSeconds, array $extraHeaders = []): string
    {
        $expiresSeconds = max(1, min($expiresSeconds, 604800));
        $host = parse_url(self::endpoint(), PHP_URL_HOST);
        $canonicalUri = '/' . self::bucket() . '/' . implode('/', array_map(
            static fn ($seg) => self::rfc3986($seg),
            explode('/', ltrim($key, '/'))
        ));

        $now = gmdate('Ymd\THis\Z');
        $date = substr($now, 0, 8);
        $scope = $date . '/auto/s3/aws4_request';
        $access = self::cfg('MEZMUR_MEDIA_ACCESS_KEY_ID');
        $secret = self::cfg('MEZMUR_MEDIA_SECRET_ACCESS_KEY');

        $query = [
            'X-Amz-Algorithm' => 'AWS4-HMAC-SHA256',
            'X-Amz-Credential' => $access . '/' . $scope,
            'X-Amz-Date' => $now,
            'X-Amz-Expires' => (string)$expiresSeconds,
            'X-Amz-SignedHeaders' => 'host',
        ];

        $signed = ['host' => $host];
        foreach ($extraHeaders as $name => $value) {
            $name = strtolower(trim((string)$name));
            if ($name === '' || $value === '') { continue; }
            $signed[$name] = $value;
        }
        ksort($signed, SORT_STRING);
        $signedHeaders = implode(';', array_keys($signed));
        $query['X-Amz-SignedHeaders'] = $signedHeaders;

        ksort($query, SORT_STRING);
        $canonicalQuery = implode('&', array_map(
            static fn ($k, $v) => self::rfc3986($k) . '=' . self::rfc3986($v),
            array_keys($query),
            array_values($query)
        ));

        $canonicalHeaders = '';
        foreach ($signed as $name => $value) {
            $canonicalHeaders .= $name . ':' . trim((string)$value) . "\n";
        }
        $canonicalRequest = $method . "\n"
            . $canonicalUri . "\n"
            . $canonicalQuery . "\n"
            . $canonicalHeaders . "\n"
            . $signedHeaders . "\n"
            . 'UNSIGNED-PAYLOAD'; // presigned bodies are unsigned by design

        $stringToSign = "AWS4-HMAC-SHA256\n"
            . $now . "\n"
            . $scope . "\n"
            . hash('sha256', $canonicalRequest);

        $signature = hash_hmac('sha256', $stringToSign, self::signingKey($secret, $date));

        return self::endpoint() . $canonicalUri . '?' . $canonicalQuery . '&X-Amz-Signature=' . $signature;
    }

    /** Minimal HTTPS client (cURL when present, stream fallback). */
    private static function http(string $method, string $url): array
    {
        $headers = ['Expect:'];
        $responseHeaders = [];
        if (function_exists('curl_init')) {
            $ch = curl_init($url);
            curl_setopt_array($ch, [
                CURLOPT_CUSTOMREQUEST => $method,
                CURLOPT_RETURNTRANSFER => true,
                CURLOPT_HTTPHEADER => $headers,
                CURLOPT_TIMEOUT => 60,
                CURLOPT_CONNECTTIMEOUT => 15,
                CURLOPT_FOLLOWLOCATION => false,
                CURLOPT_HEADER => true,
                CURLOPT_NOBODY => ($method === 'HEAD'),
            ]);
            $raw = (string)curl_exec($ch);
            $status = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
            $headerSize = (int)curl_getinfo($ch, CURLINFO_HEADER_SIZE);
            curl_close($ch);
            $headBlock = $headerSize > 0 ? substr($raw, 0, $headerSize) : $raw;
            $body = $headerSize > 0 ? substr($raw, $headerSize) : '';
            return [
                'status' => $status,
                'headers' => self::parseHeaders($headBlock),
                'body' => (string)$body,
            ];
        }
        $ctx = stream_context_create(['http' => [
            'method' => $method,
            'header' => implode("\r\n", $headers) . "\r\n",
            'ignore_errors' => true,
            'timeout' => 60,
        ]]);
        $body = @file_get_contents($url, false, $ctx);
        $status = 0;
        $rawHeaders = $http_response_header ?? [];
        foreach ($rawHeaders as $line) {
            if (preg_match('#^HTTP/\S+\s+(\d+)#', $line, $m)) { $status = (int)$m[1]; }
        }
        return [
            'status' => $status,
            'headers' => self::parseHeaders(implode("\r\n", $rawHeaders)),
            'body' => (string)$body,
        ];
    }

    /** Fold a raw header block into a lowercased name => value map. */
    private static function parseHeaders(string $block): array
    {
        $out = [];
        foreach (preg_split("/\r\n|\n|\r/", $block) ?: [] as $line) {
            if (strpos($line, ':') === false) { continue; }
            [$name, $value] = explode(':', $line, 2);
            $out[strtolower(trim($name))] = trim($value);
        }
        return $out;
    }

    /** Signed PUT of a local file body (server-side compat uploads). */
    private static function putFile(string $url, string $localPath, string $contentType, int $size): bool
    {
        if (function_exists('curl_init')) {
            $fh = fopen($localPath, 'rb');
            if ($fh === false) {
                return false;
            }
            $ch = curl_init($url);
            curl_setopt_array($ch, [
                CURLOPT_CUSTOMREQUEST => 'PUT',
                CURLOPT_RETURNTRANSFER => true,
                CURLOPT_UPLOAD => true,
                CURLOPT_INFILE => $fh,
                CURLOPT_INFILESIZE => $size,
                CURLOPT_HTTPHEADER => [
                    'Expect:',
                    'Content-Type: ' . $contentType,
                    'Content-Length: ' . $size,
                ],
                CURLOPT_TIMEOUT => 120,
                CURLOPT_CONNECTTIMEOUT => 15,
            ]);
            curl_exec($ch);
            $status = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
            curl_close($ch);
            fclose($fh);
            return $status >= 200 && $status < 300;
        }
        // Stream-wrapper fallback.
        $ctx = stream_context_create(['http' => [
            'method' => 'PUT',
            'header' => 'Expect:' . "\r\n"
                . 'Content-Type: ' . $contentType . "\r\n"
                . 'Content-Length: ' . $size . "\r\n",
            'content' => (string)@file_get_contents($localPath),
            'ignore_errors' => true,
            'timeout' => 120,
        ]]);
        @file_get_contents($url, false, $ctx);
        $status = 0;
        foreach ($http_response_header ?? [] as $line) {
            if (preg_match('#^HTTP/\S+\s+(\d+)#', $line, $m)) { $status = (int)$m[1]; }
        }
        return $status >= 200 && $status < 300;
    }

    /** Download a URL to a file with a hard byte ceiling. */
    private static function downloadUrlToFile(string $url, string $target, int $maxBytes): bool
    {
        if (function_exists('curl_init')) {
            $fh = fopen($target, 'wb');
            if ($fh === false) {
                return false;
            }
            $received = 0;
            $tooBig = false;
            $ch = curl_init($url);
            curl_setopt_array($ch, [
                CURLOPT_RETURNTRANSFER => true,
                CURLOPT_WRITEFUNCTION => static function ($ch, $chunk) use ($fh, &$received, &$tooBig, $maxBytes): int {
                    $received += strlen($chunk);
                    if ($received > $maxBytes) {
                        $tooBig = true;
                        return 0; // abort the transfer
                    }
                    return fwrite($fh, $chunk);
                },
                CURLOPT_TIMEOUT => 120,
                CURLOPT_CONNECTTIMEOUT => 15,
                CURLOPT_FOLLOWLOCATION => false,
            ]);
            curl_exec($ch);
            $status = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
            curl_close($ch);
            fclose($fh);
            if ($tooBig || $status < 200 || $status >= 300 || $received <= 0) {
                return false;
            }
            return true;
        }
        $ctx = stream_context_create(['http' => ['timeout' => 120, 'ignore_errors' => true]]);
        $data = @file_get_contents($url, false, $ctx);
        $status = 0;
        foreach ($http_response_header ?? [] as $line) {
            if (preg_match('#^HTTP/\S+\s+(\d+)#', $line, $m)) { $status = (int)$m[1]; }
        }
        if ($status < 200 || $status >= 300 || $data === false || $data === '' || strlen($data) > $maxBytes) {
            return false;
        }
        return @file_put_contents($target, $data) !== false;
    }
}
