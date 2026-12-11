"""Regression checks for the member-photo → Cloudflare R2 storage swap.

The contract these pins protect:
  * photo BYTES are read from the R2 media CDN (MEZMUR_MEDIA_*), never
    from shared-hosting disk, once R2 is configured;
  * the DB keeps the exact stored path it already has (zero row rewrites,
    backfill copies bytes under the same key);
  * a deployment WITHOUT R2 behaves exactly like before (local disk is
    the fallback in every service);
  * old app versions keep uploading through the multipart route;
  * guardian photos stay private (signed GET through member_file.php,
    never a public CDN URL);
  * documents stay on local disk — only photos move.
"""
from pathlib import Path
import unittest


ROOT = Path(__file__).resolve().parents[2]


class MemberPhotoR2Tests(unittest.TestCase):
    @classmethod
    def setUpClass(cls):
        def read(relative):
            return (ROOT / relative).read_text(encoding="utf-8")

        cls.media = read("admin/backend/services/MemberPhotoMediaService.php")
        cls.photo_upload = read("admin/backend/services/PhotoUploadService.php")
        cls.member_file_service = read("admin/backend/services/MemberFileService.php")
        cls.member_file = read("admin/member_file.php")
        cls.acl = read("api/v1/core/acl.php")
        cls.members_route = read("api/v1/routes/members.php")
        cls.mezmur_class = read("admin/backend/services/MezmurClassService.php")
        cls.mezmur_attendance = read("admin/backend/services/MezmurAttendanceService.php")
        cls.backfill = read("scripts/backfill_member_photos_r2.php")
        cls.api_service = read("Mobile/wbws_flutter_app/lib/services/api_service.dart")
        cls.sync_worker = read("Mobile/wbws_flutter_app/lib/services/photo_sync_worker.dart")

    # ── storage core ────────────────────────────────────────────────

    def test_media_service_reuses_the_existing_r2_configuration(self):
        for constant in (
            "MEZMUR_MEDIA_ACCOUNT_ID",
            "MEZMUR_MEDIA_ACCESS_KEY_ID",
            "MEZMUR_MEDIA_SECRET_ACCESS_KEY",
            "MEZMUR_MEDIA_BUCKET",
            "MEZMUR_MEDIA_PUBLIC_BASE",
        ):
            self.assertIn(constant, self.media)
        # No new configuration surface: the service only reads constants.
        self.assertNotIn("putenv(", self.media)

    def test_key_scheme_matches_the_stored_db_value(self):
        # Public student photos keep their exact stored path as the key,
        # so the backfill never rewrites a row.
        self.assertIn("public const PUBLIC_PHOTO_PREFIX = 'uploads/members/photos/'", self.media)
        self.assertIn("public const GUARDIAN_URI_PREFIX = 'private://members/guardian_photos/'", self.media)
        self.assertIn("public const GUARDIAN_KEY_PREFIX = 'members/guardian_photos/'", self.media)

    def test_guardian_photos_are_never_public(self):
        # publicUrl must refuse the guardian namespace outright.
        self.assertIn("guardian photos are never public", self.media)
        self.assertIn("signedGetUrl", self.media)
        self.assertIn("presign('GET'", self.media)

    def test_unconfigured_r2_falls_back_to_local_everywhere(self):
        self.assertIn("public static function isConfigured(): bool", self.media)
        # Empty-string sentinel: callers treat '' as "use the legacy path".
        self.assertIn("if ($storedPath === null || $storedPath === '' || !self::isConfigured())", self.media)
        self.assertIn("return '';", self.media)

    def test_direct_upload_ticket_is_size_capped_and_sigv4(self):
        self.assertIn("public static function beginDirectUpload", self.media)
        self.assertIn("2 * 1024 * 1024", self.media)
        self.assertIn("AWS4-HMAC-SHA256", self.media)
        self.assertIn("UNSIGNED-PAYLOAD", self.media)
        self.assertIn("hash_hmac('sha256'", self.media)

    # ── server-side store paths ─────────────────────────────────────

    def test_photo_upload_service_stores_to_r2_with_local_fallback(self):
        self.assertIn("MemberPhotoMediaService::isConfigured()", self.photo_upload)
        self.assertIn("MemberPhotoMediaService::storeFile($tmp, $webPath, $mime)", self.photo_upload)
        # Local branch (R2 off) keeps the exact legacy behaviour.
        self.assertIn("move_uploaded_file($tmp, $targetPath)", self.photo_upload)
        # A rolled-back transaction must drop the R2 object too.
        self.assertIn("MemberPhotoMediaService::deleteObject($webPath)", self.photo_upload)
        # Direct-upload confirm path: bytes already in R2, no second copy.
        self.assertIn("already_stored", self.photo_upload)
        self.assertIn("target_path", self.photo_upload)
        # Public idempotency lookup for the new routes.
        self.assertIn("public static function receiptByClientOpId", self.photo_upload)

    def test_member_file_service_r2_branches(self):
        # Student photo → R2 required when configured; guardian → R2 with
        # local fallback (serving supports both).
        self.assertIn("MemberPhotoMediaService::storeFile($tmp, $publicStored, $mime)", self.member_file_service)
        self.assertIn("MemberPhotoMediaService::storeFile($tmp, 'members/guardian_photos/' . $name, $mime)", self.member_file_service)
        # Rollback discard drops the object as well.
        self.assertIn("MemberPhotoMediaService::deleteObject($storedPath)", self.member_file_service)
        # Legacy pins: validation contract unchanged.
        self.assertIn("is_uploaded_file($tmp)", self.member_file_service)
        self.assertIn("MAX_BYTES = 5242880", self.member_file_service)
        self.assertIn("private://members/", self.member_file_service)

    def test_documents_stay_on_local_disk(self):
        # Exactly two storeFile call sites exist: the guardian branch
        # (gated on its category) and the public student-photo branch.
        # The docs rows in FIELDS never reach either.
        self.assertEqual(self.member_file_service.count("MemberPhotoMediaService::storeFile("), 2)
        self.assertIn("$spec['category'] === 'guardian_photos'", self.member_file_service)
        self.assertIn("'doc_school_records' => ['category' => 'docs', 'private' => true", self.member_file_service)
        self.assertIn("'doc_spiritual' => ['category' => 'docs', 'private' => true", self.member_file_service)
        self.assertIn("'doc_signed_form' => ['category' => 'docs', 'private' => true", self.member_file_service)

    # ── serving paths ───────────────────────────────────────────────

    def test_api_photo_url_prefers_the_cdn(self):
        self.assertIn("MemberPhotoMediaService::publicUrl($path)", self.acl)
        self.assertIn("function apiPhotoUrl", self.acl)
        # Fallback to the legacy SITE_URL-relative rendering.
        self.assertIn("SITE_URL . '/' . ltrim($path, '/')", self.acl)

    def test_private_controller_signs_r2_gets_and_keeps_local_streaming(self):
        self.assertIn("signedGetUrl($storedValue, 300)", self.member_file)
        self.assertIn("header('Location: ' . $signed, true, 302)", self.member_file)
        # Legacy local streaming (and its security headers) stays intact.
        self.assertIn("readfile($path)", self.member_file)
        self.assertIn("Cache-Control: private, no-store", self.member_file)
        self.assertIn("X-Content-Type-Options: nosniff", self.member_file)
        self.assertNotIn("$_GET['path']", self.member_file)

    def test_admin_photo_surfaces_map_to_the_cdn(self):
        for relative in (
            "admin/info_manage_member.php",
            "admin/print_member.php",
            "admin/api_check_duplicate.php",
            "admin/api_photo_candidates.php",
            "admin/id_cards/view_id_card.php",
        ):
            source = (ROOT / relative).read_text(encoding="utf-8")
            self.assertIn("MemberPhotoMediaService::publicUrl", source, relative)

    def test_mezmur_rosters_post_map_photo_url(self):
        for source in (self.mezmur_class, self.mezmur_attendance):
            self.assertIn("private static function mapPhotoUrl", source)
            self.assertIn("MemberPhotoMediaService::publicUrl", source)
            self.assertIn("MemberPhotoMediaService.php", source)  # require_once

    # ── API routes ──────────────────────────────────────────────────

    def test_presign_and_confirm_routes_exist_with_shared_limits(self):
        self.assertIn("$sub === 'photo_presign'", self.members_route)
        self.assertIn("$sub === 'photo_confirm'", self.members_route)
        for route_block in ("photo_presign", "photo_confirm"):
            self.assertIn(route_block, self.members_route)
        self.assertEqual(self.members_route.count("isApiRateLimited('member_photo_upload', 120)"), 3)
        self.assertEqual(self.members_route.count("apiCanManageMembers($auth)"), 3)
        self.assertIn("'DIRECT_UPLOAD_UNAVAILABLE'", self.members_route)
        # Confirm downloads the object server-side before validating.
        self.assertIn("downloadToFile(", self.members_route)
        self.assertIn("'already_stored' => true", self.members_route)

    def test_legacy_multipart_route_is_untouched(self):
        # Old app versions keep posting here; the handler contract stays.
        self.assertIn("$sub === 'photo'", self.members_route)
        self.assertIn("'file_field'        => 'photo'", self.members_route)
        self.assertIn("'photo_hmac_key'", self.members_route)

    # ── backfill script ─────────────────────────────────────────────

    def test_backfill_is_cli_only_idempotent_and_non_destructive(self):
        self.assertIn("PHP_SAPI !== 'cli'", self.backfill)
        self.assertIn("MemberPhotoMediaService::head(", self.backfill)
        self.assertIn("--apply", self.backfill)
        self.assertIn("storeFile(", self.backfill)
        # No deletes, no DB writes — additive only.
        self.assertNotIn("unlink(", self.backfill)
        self.assertNotIn("DELETE FROM", self.backfill)
        self.assertNotIn("->query(", self.backfill)
        self.assertNotIn("->begin_transaction(", self.backfill)

    # ── mobile client ───────────────────────────────────────────────

    def test_mobile_prefers_direct_upload_and_falls_back(self):
        self.assertIn("uploadMemberPhotoDirect", self.api_service)
        self.assertIn("photo_presign", self.api_service)
        self.assertIn("photo_confirm", self.api_service)
        self.assertIn("DIRECT_UPLOAD_UNAVAILABLE", self.api_service)
        # Fallback keeps the proven multipart method alive.
        self.assertIn("Future<ApiResponse> uploadMemberPhoto({", self.api_service)
        self.assertIn("return uploadMemberPhoto(memberId: memberId, payload: payload)", self.api_service)
        self.assertIn("uploadMemberPhotoDirect", self.sync_worker)


if __name__ == "__main__":
    unittest.main()
