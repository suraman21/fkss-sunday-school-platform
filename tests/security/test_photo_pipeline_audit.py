"""
End-to-end audit contract for the member-photo pipeline.

Guards the fixes from the 2026-12 security + image-processing audit:

 SECURITY
  - photo paths cannot break out of HTML/JS attribute sinks (keyFor/fixPath
    reject the tgAvatarSafeSrc character set at the source);
  - every state-changing photo API validates the session CSRF token
    (candidates decide, ZIP import) and its clients send it;
  - error.log / .env are never web-readable (.htaccess).

 IMAGE PROCESSING (Telegram-style speed/size)
  - decompression-bomb caps: dimensions are checked before ANY decode,
    both at upload and in the shared ladder;
  - EXIF orientation is baked into pixels before every re-encode/ladder
    pass (re-encoding strips the tag — phone photos must stay upright);
  - the stored master is downscaled to ≤4096px longest side;
  - the rendition ladder can be deferred past the JSON response so the
    save stays instant (fail-soft + temp cleanup on every path).
"""

import unittest
from pathlib import Path

ROOT = Path(__file__).resolve().parents[2]


def read(rel: str) -> str:
    return (ROOT / rel).read_text(encoding="utf-8")


class PhotoPipelineAuditTests(unittest.TestCase):
    def test_photo_paths_cannot_break_attribute_sinks(self):
        media = read("admin/backend/services/MemberPhotoMediaService.php")
        manage = read("admin/info_manage_member.php")
        # Same reject set as tgAvatarSafeSrc: quotes, <>, backtick, controls.
        self.assertIn("\\x00-\\x1F\\x7F", media)
        self.assertIn("\\x00-\\x1F\\x7F", manage)
        self.assertIn("reject at the source", media)

    def test_state_changing_photo_apis_require_csrf(self):
        candidates = read("admin/api_photo_candidates.php")
        zip_import = read("admin/api_photo_zip_import.php")
        review = read("admin/photo_review.php")
        importer = read("admin/photo_import.php")
        self.assertIn("validateCsrf($csrfToken)", candidates)
        self.assertIn("validateCsrf(", zip_import)
        # Clients actually send the token.
        self.assertIn('meta name="csrf-token"', review)
        self.assertIn("'X-CSRF-Token'", review)
        self.assertIn("X-CSRF-Token', CSRF_TOKEN", importer)

    def test_zip_upload_limits_fail_with_actionable_errors_before_csrf(self):
        api = read("admin/api_photo_zip_import.php")
        page = read("admin/photo_import.php")
        # PHP clears both superglobals when CONTENT_LENGTH exceeds post_max_size;
        # check and explain that case before CSRF, whose form token was discarded.
        detect = api.index("$requestBytes = (int)($_SERVER['CONTENT_LENGTH']")
        csrf = api.index("if (!validateCsrf(")
        self.assertLess(detect, csrf)
        for needle in (
            "empty($_POST)", "empty($_FILES)", "post_max_size",
            "photoImportIniBytes($postMax)", "], 413);",
            "UPLOAD_ERR_INI_SIZE", "UPLOAD_ERR_PARTIAL", "upload_max_filesize",
        ):
            self.assertIn(needle, api)
        self.assertIn("without an error message (HTTP '+xhr.status+')", page)
        self.assertNotIn("j.message||'unknown error'", page)

    def test_logs_and_env_are_never_web_readable(self):
        htaccess = read(".htaccess")
        self.assertIn('.log$', htaccess)
        self.assertIn("Deny from all", htaccess)

    def test_decompression_bomb_guards_before_any_decode(self):
        media = read("admin/backend/services/MemberPhotoMediaService.php")
        files = read("admin/backend/services/MemberFileService.php")
        self.assertIn("MAX_DIMENSION = 16000", media)
        self.assertIn("MAX_PIXELS = 64000000", media)
        # Ladder: declared size checked before imagecreatefrom*.
        self.assertIn("source image dimensions out of bounds", media)
        self.assertIn("@getimagesize($sourcePath)", media)
        # Upload: same caps before re-encoding.
        self.assertIn("Image dimensions are too large to process.", files)
        self.assertIn("MemberPhotoMediaService::MAX_DIMENSION", files)

    def test_exif_orientation_is_baked_in_before_reencode(self):
        media = read("admin/backend/services/MemberPhotoMediaService.php")
        files = read("admin/backend/services/MemberFileService.php")
        self.assertIn("function applyExifOrientation", media)
        # Called from BOTH decode paths: the stored master and the ladder.
        self.assertIn("applyExifOrientation($img, $source)", files)
        self.assertIn("applyExifOrientation($img, $sourcePath)", media)
        # Full 8-orientation EXIF mapping present.
        for case in ("case 2:", "case 3:", "case 4:", "case 5:",
                     "case 6:", "case 7:", "case 8:"):
            self.assertIn(case, media)

    def test_stored_master_is_downscaled_telegram_style(self):
        files = read("admin/backend/services/MemberFileService.php")
        self.assertIn("STORAGE_MAX_EDGE = 4096", files)
        self.assertIn("self::STORAGE_MAX_EDGE", files)
        # Transparency survives the downscale for PNG/WebP masters.
        self.assertIn("imagecolorallocatealpha($scaled", files)

    def test_ladder_can_be_deferred_past_the_response(self):
        files = read("admin/backend/services/MemberFileService.php")
        manage = read("admin/info_manage_member.php")
        # Signature keeps a default so registration stays inline.
        self.assertIn(
            "storeRequestUpload(string $field, bool $deferRenditions = false): array",
            files,
        )
        # 4 ladder call-site gates + 2 temp-unlink gates (branches A and C
        # only unlink the re-encode temp when the ladder ran inline).
        self.assertEqual(6, files.count("!$deferRenditions"))
        self.assertIn("rendition_source", files)
        # info_manage defers, runs the ladder after the response, and
        # cleans temps on EVERY exit path (success + 3 failure catches).
        self.assertIn("storeRequestUpload($field, true)", manage)
        self.assertIn("fastcgi_finish_request", manage)
        self.assertEqual(4, manage.count("$cleanupDeferred();"))
        self.assertIn("Deferred photo renditions failed", manage)

    def test_ladder_crops_keep_png_transparency(self):
        media = read("admin/backend/services/MemberPhotoMediaService.php")
        self.assertIn("imagecolorallocatealpha($canvas", media)
        self.assertIn("Keep PNG/WebP transparency", media)


if __name__ == "__main__":
    unittest.main()
