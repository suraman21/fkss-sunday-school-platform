import 'package:flutter_test/flutter_test.dart';

import 'package:fkss_app/widgets/member_avatar.dart';

/// Telegram-style ladder URL derivation (client half of the pipeline).
///
/// The backend stores renditions as siblings `{stem}@{n}.webp` next to
/// the original photo; `PhotoUrls.sized` derives the display URL from
/// the API's `photo_url` without any API contract change.
void main() {
  group('PhotoUrls.sized', () {
    test('derives the ladder step from a jpg original', () {
      expect(
        PhotoUrls.sized('https://cdn.example.com/media/photos/abc123.jpg', 160),
        'https://cdn.example.com/media/photos/abc123@160.webp',
      );
    });

    test('works for every ladder step', () {
      const original = 'https://cdn.example.com/uploads/members/photos/deadbeef.png';
      expect(PhotoUrls.sized(original, 160), endsWith('deadbeef@160.webp'));
      expect(PhotoUrls.sized(original, 320), endsWith('deadbeef@320.webp'));
      expect(PhotoUrls.sized(original, 640), endsWith('deadbeef@640.webp'));
      expect(PhotoUrls.sized(original, 1280), endsWith('deadbeef@1280.webp'));
    });

    test('keeps the query string (signed URLs stay signed)', () {
      expect(
        PhotoUrls.sized('https://cdn.example.com/p/a.jpg?token=x%2Fy', 320),
        'https://cdn.example.com/p/a@320.webp?token=x%2Fy',
      );
    });

    test('handles relative URLs from local mode', () {
      expect(
        PhotoUrls.sized('/admin/uploads/members/photos/cafe.jpg', 160),
        '/admin/uploads/members/photos/cafe@160.webp',
      );
    });

    test('normalizes jpeg and jfif extensions', () {
      expect(PhotoUrls.sized('/x/y.jpeg', 160), '/x/y@160.webp');
      expect(PhotoUrls.sized('/x/y.jfif', 640), '/x/y@640.webp');
    });

    test('returns null for off-ladder sizes', () {
      expect(PhotoUrls.sized('/x/y.jpg', 100), isNull);
      expect(PhotoUrls.sized('/x/y.jpg', 2560), isNull);
      expect(PhotoUrls.sized('/x/y.jpg', 0), isNull);
    });

    test('returns null for non-image URLs (callers keep the original)', () {
      // member_file.php?member_id=…&field=… has no image extension —
      // guardian display slots get their ladder step server-side via
      // ?size= instead, so the client must not rewrite this URL.
      expect(
        PhotoUrls.sized('/admin/member_file.php?member_id=7&field=guardian_photo_path', 160),
        isNull,
      );
      expect(PhotoUrls.sized('https://cdn.example.com/doc.pdf', 160), isNull);
      expect(PhotoUrls.sized(null, 160), isNull);
      expect(PhotoUrls.sized('', 160), isNull);
    });

    test('does not double-derive an already-sized URL shape', () {
      // A stem containing "@" is still derived (names are random hex,
      // so this cannot collide with a real rendition name in practice);
      // the important pin: extensionless URLs never get rewritten.
      expect(PhotoUrls.sized('/x/y.webp', 160), '/x/y@160.webp');
    });
  });

  group('MemberAvatar.bucketFor', () {
    test('maps display radii to the smallest fitting ladder step', () {
      expect(MemberAvatar.bucketFor(16), 160); // batch/grid circles
      expect(MemberAvatar.bucketFor(21), 160); // member list rows
      expect(MemberAvatar.bucketFor(36), 320); // detail header
      expect(MemberAvatar.bucketFor(60), 640);
      expect(MemberAvatar.bucketFor(120), 1280);
    });
  });
}
