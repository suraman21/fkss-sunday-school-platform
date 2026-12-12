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
  * documents stay on local disk — only photos move;
  * the Telegram-style square-crop ladder (160/320/640/1280 WebP
    siblings, immutable cache headers) is generated fail-soft on every
    upload and backfilled with --renditions; print and ID-card
    surfaces keep the original full-resolution file.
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
        # Local-disk mode maps the DB path (uploads/…) onto the admin
        # tree — the same mapping the web fixPath() applies. Without it
        # every photo_url points at the site-root /uploads/ tree (only
        # gallery/teachers placeholders live there) and the mobile app
        # 404s on every member photo in local mode.
        self.assertIn("preg_match('#^uploads/#'", self.acl)
        self.assertIn("'admin/' . $path", self.acl)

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


class TelegramLadderTests(unittest.TestCase):
    """The Telegram-style size ladder, end to end.

    Telegram's servers keep square-crop avatar copies at 160/320/640/1280
    and clients always render the smallest copy that fits. These pins
    hold every half of that pipeline:

      * MemberPhotoMediaService generates {stem}@{n}.webp siblings
        (center-crop, never upscale, fail-soft) and signs immutable
        Cache-Control on every photo PUT;
      * upload paths (web forms, multipart, airlock, direct-upload
        confirm) call the generator AFTER the store succeeds;
      * small display slots emit ladder URLs (info_manage photoSrc,
        duplicate warning @160, candidate review @640, guardian
        member_file.php?size=);
      * print_member.php and view_id_card.php NEVER use the ladder —
        print/ID keep the original full-resolution file;
      * the backfill gains a re-runnable --renditions pass with the
        same no-delete / no-query safety pins;
      * Flutter derives ladder URLs client-side (PhotoUrls.sized) and
        renders MemberAvatar with the letter-initial underneath.
    """

    @classmethod
    def setUpClass(cls):
        def read(relative):
            return (ROOT / relative).read_text(encoding="utf-8")

        cls.media = read("admin/backend/services/MemberPhotoMediaService.php")
        cls.photo_upload = read("admin/backend/services/PhotoUploadService.php")
        cls.member_file_service = read("admin/backend/services/MemberFileService.php")
        cls.member_file = read("admin/member_file.php")
        cls.info_manage = read("admin/info_manage_member.php")
        cls.dup = read("admin/api_check_duplicate.php")
        cls.candidates = read("admin/api_photo_candidates.php")
        cls.backfill = read("scripts/backfill_member_photos_r2.php")
        cls.print_member = read("admin/print_member.php")
        cls.view_id_card = read("admin/id_cards/view_id_card.php")
        cls.avatar = read("Mobile/wbws_flutter_app/lib/widgets/member_avatar.dart")
        cls.member_list_screen = read(
            "Mobile/wbws_flutter_app/lib/screens/members/member_list_screen.dart"
        )
        cls.member_detail_screen = read(
            "Mobile/wbws_flutter_app/lib/screens/members/member_detail_screen.dart"
        )
        cls.capture_screen = read(
            "Mobile/wbws_flutter_app/lib/screens/members/member_photo_capture_screen.dart"
        )
        cls.avatar_test = read(
            "Mobile/wbws_flutter_app/test/photo_url_sized_test.dart"
        )

    # ── ladder core ────────────────────────────────────────────────

    def test_ladder_constants_match_telegram_avatar_sizes(self):
        self.assertIn("RENDITION_SIZES = [160, 320, 640, 1280]", self.media)
        self.assertIn(
            "IMMUTABLE_CACHE = 'public, max-age=31536000, immutable'", self.media
        )
        self.assertIn("public static function generateRenditions(", self.media)
        self.assertIn("public static function renditionKey(", self.media)
        self.assertIn("public static function publicUrlSized(", self.media)
        self.assertIn("signedGetKey", self.media)
        self.assertIn("headKey", self.media)

    def test_every_photo_put_is_immutable_cacheable(self):
        # Server-side PUT (curl + stream contexts) signs Cache-Control.
        self.assertEqual(
            2, self.media.count("'Cache-Control: ' . self::IMMUTABLE_CACHE")
        )
        # The direct-upload ticket RETURNS the value for the mobile PUT
        # but must NOT sign it — released APKs PUT without that header
        # and a signed header they omit would break their signature.
        self.assertEqual(
            1, self.media.count("'cache-control' => self::IMMUTABLE_CACHE")
        )
        self.assertEqual(
            1, self.media.count("'cache_control' => self::IMMUTABLE_CACHE")
        )
        self.assertIn(
            "deliberately NOT part of SignedHeaders", self.media
        )
        # Route passes it through; mobile sends it UNSIGNED.
        route = (ROOT / "api/v1/routes/members.php").read_text(encoding="utf-8")
        self.assertIn("'cache_control' => $ticket['cache_control'] ?? null", route)
        api_service = (
            ROOT / "Mobile/wbws_flutter_app/lib/services/api_service.dart"
        ).read_text(encoding="utf-8")
        self.assertIn("'Cache-Control': cacheControl", api_service)
        self.assertIn("'content-type' => $contentType", self.media)
        self.assertIn("'content-length' => (string)$size", self.media)

    def test_rendition_key_is_a_sibling_of_the_stored_path(self):
        # uploads/members/photos/abc.jpg + 160 → …/abc@160.webp
        self.assertIn(". '@' . $size . '.webp'", self.media)
        # Never public for guardian photos.
        self.assertIn("strpos($key, self::GUARDIAN_KEY_PREFIX) === 0", self.media)

    # ── upload triggers (fail-soft, after the store succeeded) ─────

    def test_upload_paths_generate_renditions_fail_soft(self):
        # Web form ingest + ZIP airlock importer.
        self.assertEqual(
            2, self.photo_upload.count("MemberPhotoMediaService::generateRenditions(")
        )
        self.assertIn("FAIL-SOFT", self.photo_upload)
        # Multipart path: guardian R2, guardian local, photo R2, photo local.
        self.assertEqual(
            4, self.member_file_service.count("MemberPhotoMediaService::generateRenditions(")
        )
        # The exact storeFile contract pins stay untouched.
        self.assertIn(
            "MemberPhotoMediaService::storeFile($tmp, $webPath, $mime)",
            self.photo_upload,
        )
        self.assertIn(
            "MemberPhotoMediaService::storeFile($tmp, $publicStored, $mime)",
            self.member_file_service,
        )

    # ── display slots use the ladder ───────────────────────────────

    def test_info_manage_small_slots_use_ladder_urls(self):
        self.assertIn("function photoSrc(", self.info_manage)
        self.assertIn(
            "publicUrlSized((string)$storedPath, (int)$size)", self.info_manage
        )
        # Guardian display slots ask member_file.php for @160…
        self.assertEqual(
            3,
            self.info_manage.count(
                "memberFileUrl($m['id'], 'guardian_photo_path', 160)"
            ),
        )
        # …fullscreen zoom clicks keep the original (no size param).
        self.assertEqual(
            2, self.info_manage.count("photoSrc($m['student_photo_path'], 1280)")
        )
        # Student display boxes render @640.
        self.assertEqual(
            3, self.info_manage.count("photoSrc($m['student_photo_path'], 640)")
        )
        self.assertGreaterEqual(self.info_manage.count('loading="lazy"'), 3)

    def test_member_file_serves_allowlisted_ladder_steps(self):
        self.assertIn("$_GET['size']", self.member_file)
        self.assertIn("RENDITION_SIZES, true", self.member_file)
        self.assertIn("renditionKey($storedValue, $size)", self.member_file)
        self.assertIn("headKey($rendKey)", self.member_file)
        self.assertIn("signedGetKey($rendKey, 300)", self.member_file)
        self.assertIn("PATHINFO_FILENAME", self.member_file)
        # Existing privacy contract untouched.
        self.assertNotIn("$_GET['path']", self.member_file)
        self.assertIn("signedGetUrl($storedValue, 300)", self.member_file)

    def test_warning_and_review_cards_use_ladder_urls(self):
        # Duplicate warning card → @160 (zero JS change).
        self.assertIn("publicUrlSized($path, 160)", self.dup)
        # Photo-review cards → @640 for both stored and current photo.
        self.assertIn(
            "publicUrlSized((string)($row['stored_path'] ?? ''), 640)", self.candidates
        )
        self.assertIn(
            "publicUrlSized((string)$row['current_path'], 640)", self.candidates
        )

    def test_print_and_id_card_keep_the_original_photo(self):
        # High resolution is reserved for print/ID only: neither surface
        # may ever render a ladder rendition.
        self.assertNotIn("publicUrlSized", self.print_member)
        self.assertNotIn("publicUrlSized", self.view_id_card)
        self.assertIn("MemberPhotoMediaService::publicUrl", self.print_member)
        self.assertIn("MemberPhotoMediaService::publicUrl", self.view_id_card)

    # ── backfill --renditions ──────────────────────────────────────

    def test_backfill_renditions_pass_stays_additive(self):
        self.assertIn("--renditions", self.backfill)
        self.assertIn("MemberPhotoMediaService::RENDITION_SIZES", self.backfill)
        self.assertIn("MemberPhotoMediaService::headKey(", self.backfill)
        self.assertIn("MemberPhotoMediaService::downloadToFile(", self.backfill)
        # Local scan + R2-only (no local file) pass.
        self.assertEqual(
            2, self.backfill.count("MemberPhotoMediaService::generateRenditions(")
        )
        # Safety pins still hold: no deletes, no ad-hoc queries.
        self.assertNotIn("unlink(", self.backfill)
        self.assertNotIn("DELETE FROM", self.backfill)
        self.assertNotIn("->query(", self.backfill)
        self.assertNotIn("->begin_transaction(", self.backfill)

    # ── Flutter client ─────────────────────────────────────────────

    def test_flutter_derives_ladder_urls_client_side(self):
        self.assertIn("static String? sized(String? url, int size)", self.avatar)
        self.assertIn("sizes = [160, 320, 640, 1280]", self.avatar)
        self.assertIn("@$size.webp", self.avatar)
        # Decode-at-display-size guard + bounded disk cache.
        self.assertIn("cacheWidth", self.avatar)
        self.assertIn("maxEntries", self.avatar)
        self.assertIn("never an empty box", self.avatar)
        # Ladder → original → letter-initial, mirroring the web
        # photoFallbackAttrs chain: photos uploaded before the rendition
        # ladder existed must still show in the member list.
        self.assertIn("fallbackUrl", self.avatar)
        self.assertIn("ladder → original", self.avatar)
        # Zero new dependencies (lockfile CI pin depends on this).
        pubspec = (ROOT / "Mobile/wbws_flutter_app/pubspec.yaml").read_text(
            encoding="utf-8"
        )
        for forbidden in ("cached_network_image", "extended_image"):
            self.assertNotIn(forbidden, pubspec)

    def test_flutter_screens_render_ladder_avatars(self):
        self.assertIn("MemberAvatar(", self.member_list_screen)
        self.assertIn("photoUrl: member['photo_url']", self.member_list_screen)
        self.assertIn("MemberAvatar(", self.member_detail_screen)
        self.assertIn("radius: 36", self.member_detail_screen)
        self.assertIn("PhotoUrls.sized(photoUrl, 640)", self.capture_screen)
        # Capture preview falls back to the original URL before empty.
        self.assertIn("errorBuilder: (_, __, ___) => Image.network(", self.capture_screen)
        # The unit test exists and pins the derivation.
        self.assertIn("PhotoUrls.sized", self.avatar_test)
        self.assertIn("MemberAvatar.bucketFor", self.avatar_test)

    # ── fail-soft upload contract (a save must never die) ─────────────

    def test_rendition_generation_never_fails_the_upload(self):
        # A GD build without imagewebp — or any runtime problem inside the
        # ladder writer — must skip renditions, never throw into the save.
        self.assertIn("function_exists('imagewebp')", self.media)
        self.assertIn("catch (\\Throwable $rendError)", self.media)
        self.assertIn("rendition generation failed (fail-soft)", self.media)

    def test_image_reencode_falls_back_to_the_original(self):
        self.assertIn("catch (\\Throwable $reencError)", self.member_file_service)
        self.assertIn("image re-encode failed (fail-soft)", self.member_file_service)

    def test_member_edit_errors_carry_a_log_reference(self):
        # Both POST failure paths report a reference that error.log also has.
        self.assertEqual(
            2, self.info_manage.count("Unable to update the member. (ref SSMS:")
        )
        self.assertIn("Member upload failed (", self.info_manage)

    def test_photo_slots_retry_the_original_before_giving_up(self):
        # photoSrc emits structural @N URLs; every slot falls back to the
        # stored original onerror (header + two lazy imgs).
        self.assertIn("function photoFallbackAttrs(", self.info_manage)
        self.assertEqual(
            3, self.info_manage.count("photoFallbackAttrs($m['student_photo_path'])")
        )
        # Duplicate-warning cards and the review queue retry too.
        self.assertIn("'photo_original'", self.dup)
        self.assertIn("'path_original'", self.candidates)
        self.assertIn("'current_original'", self.candidates)

    def test_viewer_says_no_image_instead_of_broken_icon(self):
        # The fullscreen viewer takes the stored original as fallback and
        # shows an explicit placeholder when there is nothing to show.
        for rel in ("admin/dashboards/hr-dept.php", "admin/dashboards/info-dept.php"):
            src = (ROOT / rel).read_text(encoding="utf-8")
            self.assertIn("function openDocFullscreen(src, fb)", src, rel)
            self.assertIn('id="viewer-empty"', src, rel)
            self.assertIn("No image is uploaded", src, rel)
            self.assertIn("img.onerror", src, rel)
        # Both student photo tiles pass the original as the viewer's fb.
        self.assertEqual(
            2,
            self.info_manage.count(
                "openDocFullscreen('<?= photoSrc($m['student_photo_path'], 1280) ?>', "
                "'<?= fixPath($m['student_photo_path']) ?>')"
            ),
        )
        # 4 empty slots + 2 helper placeholders (+ wording in comments).
        self.assertEqual(
            6, self.info_manage.count("<span>No image is uploaded</span>")
        )
        # Guardian imgs retry the unsized member_file URL, then placeholder.
        self.assertIn("function memberFileFallbackAttrs(", self.info_manage)
        self.assertEqual(
            3,
            self.info_manage.count(
                "memberFileFallbackAttrs($m['id'], 'guardian_photo_path')"
            ),
        )

    def test_member_edit_shows_progress_and_live_preview(self):
        self.assertIn('id="mm-progress"', self.info_manage)
        self.assertIn("mm-progress-bar", self.info_manage)
        self.assertIn('.mm-progress[hidden]{display:none!important;}', self.info_manage)
        for rel in ("admin/dashboards/hr-dept.php", "admin/dashboards/info-dept.php"):
            src = (ROOT / rel).read_text(encoding="utf-8")
            self.assertIn("xhr.upload.onprogress", src, rel)
            self.assertIn("XMLHttpRequest", src, rel)
            self.assertIn("createObjectURL", src, rel)
            # client-side cap mirrors MemberFileService::MAX_BYTES (5 MB)
            self.assertIn("MAX_BYTES = 5242880", src, rel)
            self.assertIn("#editMemberForm", src, rel)


if __name__ == "__main__":
    unittest.main()
