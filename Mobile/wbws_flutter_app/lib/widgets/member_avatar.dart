import 'dart:io';

import 'package:flutter/material.dart';
import 'package:path_provider/path_provider.dart';

/// Telegram-style photo size ladder, mirrored client-side.
///
/// Telegram's servers keep square-crop avatar copies at 160/320/640/1280
/// (their a/b/c/d sizes); clients always render the smallest copy that
/// fits the slot. The backend generates the same ladder as siblings
/// `{stem}@{n}.webp` next to every stored photo, so the client only has
/// to derive the URL — no API contract changes.
class PhotoUrls {
  PhotoUrls._();

  static const List<int> sizes = [160, 320, 640, 1280];

  /// Derives the ladder URL for [url]:
  ///
  ///   .../photos/abc.jpg  + 160 → .../photos/abc@160.webp
  ///   .../abc.png?x=1     + 640 → .../abc@640.webp?x=1
  ///
  /// Returns null when [url] is empty, [size] is off the ladder, or the
  /// URL has no recognizable image extension — callers then keep the
  /// original URL (letter-initial / original photo fallback).
  static String? sized(String? url, int size) {
    if (url == null || url.isEmpty) return null;
    if (!sizes.contains(size)) return null;
    final queryAt = url.indexOf('?');
    final base = queryAt == -1 ? url : url.substring(0, queryAt);
    final query = queryAt == -1 ? '' : url.substring(queryAt);
    final dot = base.lastIndexOf('.');
    if (dot <= 0 || dot == base.length - 1) return null;
    final ext = base.substring(dot + 1).toLowerCase();
    const imageExts = {'jpg', 'jpeg', 'png', 'webp', 'gif', 'jfif', 'bmp'};
    if (!imageExts.contains(ext)) return null;
    return '${base.substring(0, dot)}@$size.webp$query';
  }
}

/// On-disk cache for avatar/preview bytes — the Telegram method: fetch
/// each ladder copy once, then every render is a local read. Bounded by
/// an LRU trim so a long-lived install never grows without limit.
class _PhotoDiskCache {
  _PhotoDiskCache._();

  static const int maxEntries = 600;
  static const int maxBytes = 4 * 1024 * 1024; // photos are ≤2 MB at upload

  static final Map<String, Future<File?>> _inflight = <String, Future<File?>>{};
  static Directory? _dir;

  /// Stable per-URL file name (djb2 of the full URL + the basename so
  /// the file stays human-recognisable in the cache listing).
  static String _keyFor(String url) {
    var hash = 5381;
    for (final code in url.codeUnits) {
      hash = (((hash << 5) + hash) + code) & 0x7fffffff;
    }
    final name = url.split('?').first.split('/').last;
    return '${hash.toRadixString(16)}_$name';
  }

  static Future<Directory> _cacheDir() async {
    if (_dir != null) return _dir!;
    final base = await getTemporaryDirectory();
    _dir = await Directory('${base.path}/photo_ladder').create(recursive: true);
    return _dir!;
  }

  /// Returns the cached file for [url], downloading it once. Concurrent
  /// callers for the same URL share one request; failures return null
  /// (the caller falls back to the letter-initial or the original URL).
  static Future<File?> fileFor(String url) {
    final key = _keyFor(url);
    final pending = _inflight[key];
    if (pending != null) return pending;
    final future = _load(url, key);
    _inflight[key] = future;
    future.whenComplete(() => _inflight.remove(key));
    return future;
  }

  static Future<File?> _load(String url, String key) async {
    try {
      final dir = await _cacheDir();
      final file = File('${dir.path}/$key');
      if (await file.exists()) {
        // Touch for LRU ordering (best effort — failures are harmless).
        await file.setLastModified(DateTime.now());
        return file;
      }
      final client = HttpClient();
      try {
        final request = await client.getUrl(Uri.parse(url));
        final response = await request.close();
        if (response.statusCode != 200) return null;
        final bytes = <int>[];
        await for (final chunk in response) {
          bytes.addAll(chunk);
          if (bytes.length > maxBytes) return null; // never cache junk
        }
        if (bytes.isEmpty) return null;
        await file.writeAsBytes(bytes, flush: true);
      } finally {
        client.close(force: true);
      }
      await _trim(dir);
      return file;
    } catch (_) {
      return null; // offline / DNS / cancelled — caller falls back
    }
  }

  /// LRU trim: keep the newest [maxEntries] files.
  static Future<void> _trim(Directory dir) async {
    try {
      final entries = await dir.list().where((e) => e is File).cast<File>().toList();
      if (entries.length <= maxEntries) return;
      final stamped = <MapEntry<File, DateTime>>[];
      for (final f in entries) {
        stamped.add(MapEntry(f, await f.lastModified()));
      }
      stamped.sort((a, b) => a.value.compareTo(b.value));
      final excess = stamped.length - maxEntries;
      for (var i = 0; i < excess; i++) {
        try {
          await stamped[i].key.delete();
        } catch (_) {}
      }
    } catch (_) {}
  }
}

/// Loads one ladder copy from disk/network and decodes it at a bounded
/// size. Renders nothing on failure — the letter-initial behind it in
/// the [MemberAvatar] stack stays visible ("never an empty box").
class _LadderImage extends StatefulWidget {
  const _LadderImage({
    required this.url,
    required this.cacheWidth,
    this.fallbackUrl,
    this.fit = BoxFit.cover,
  });

  final String url;

  /// Original (unsized) photo URL, tried once when the ladder copy is
  /// missing — the web photoFallbackAttrs chain: ladder → original →
  /// letter-initial. Old photos predate the rendition ladder, so a
  /// missing `{stem}@{n}.webp` must never hide a photo that exists.
  final String? fallbackUrl;
  final int cacheWidth;
  final BoxFit fit;

  @override
  State<_LadderImage> createState() => _LadderImageState();
}

class _LadderImageState extends State<_LadderImage> {
  Future<File?>? _future;

  @override
  void initState() {
    super.initState();
    _future = _resolve();
  }

  @override
  void didUpdateWidget(_LadderImage old) {
    super.didUpdateWidget(old);
    if (old.url != widget.url || old.fallbackUrl != widget.fallbackUrl) {
      _future = _resolve();
    }
  }

  /// Ladder copy first (Telegram method), then the original URL — the
  /// same chain the web photoFallbackAttrs() renders into its <img>.
  Future<File?> _resolve() async {
    final file = await _PhotoDiskCache.fileFor(widget.url);
    if (file != null) return file;
    final fallback = widget.fallbackUrl;
    if (fallback == null || fallback == widget.url) return null;
    return _PhotoDiskCache.fileFor(fallback);
  }

  @override
  Widget build(BuildContext context) {
    return FutureBuilder<File?>(
      future: _future,
      builder: (context, snapshot) {
        final file = snapshot.data;
        if (snapshot.connectionState != ConnectionState.done || file == null) {
          return const SizedBox.shrink();
        }
        return Image.file(
          file,
          fit: widget.fit,
          // Decode at display size, not intrinsic size: a 4032×3024
          // original would otherwise cost ~46 MB of image memory in a
          // 42 px circle (cacheWidth keeps it at ~0.06 MB).
          cacheWidth: widget.cacheWidth,
          gaplessPlayback: true,
          frameBuilder: (context, child, frame, wasSync) {
            if (wasSync) return child;
            return AnimatedOpacity(
              opacity: frame == null ? 0 : 1,
              duration: const Duration(milliseconds: 180),
              child: child,
            );
          },
          errorBuilder: (_, __, ___) => const SizedBox.shrink(),
        );
      },
    );
  }
}

/// A Telegram-style member avatar: the letter-initial is painted first
/// (instant, never an empty box), the ladder copy fades in on top.
///
/// - [photoUrl] is the ORIGINAL photo URL from the API (`photo_url`).
/// - The ladder step is picked from [radius] (160 for list rows, 320
///   for detail headers, …).
/// - Any failure (offline, rendition missing, bad URL) leaves the
///   letter-initial visible — identical to today's behavior.
class MemberAvatar extends StatelessWidget {
  const MemberAvatar({
    super.key,
    required this.photoUrl,
    required this.radius,
    required this.letter,
    this.backgroundColor = const Color(0x265A1212),
    this.letterColor = const Color(0xFF5A1212),
    this.fontSize,
    this.fit = BoxFit.cover,
  });

  final String? photoUrl;
  final double radius;
  final String letter;
  final Color backgroundColor;
  final Color letterColor;
  final double? fontSize;
  final BoxFit fit;

  /// Smallest ladder step that fits a circle of this radius.
  static int bucketFor(double radius) {
    if (radius <= 24) return 160;
    if (radius <= 48) return 320;
    if (radius <= 96) return 640;
    return 1280;
  }

  @override
  Widget build(BuildContext context) {
    final dim = radius * 2;
    final dpr = MediaQuery.of(context).devicePixelRatio;
    final sizedUrl = PhotoUrls.sized(photoUrl, bucketFor(radius));
    // Ladder copy when derivable, otherwise the original URL directly
    // (web photoSrc() behaves the same in local mode) — and always keep
    // the original around as the second attempt when a ladder step was
    // derived but the rendition does not exist yet.
    final original = (photoUrl != null && photoUrl!.isNotEmpty) ? photoUrl : null;
    final primaryUrl = sizedUrl ?? original;
    return ClipOval(
      child: SizedBox(
        width: dim,
        height: dim,
        child: Stack(
          fit: StackFit.expand,
          children: [
            // Letter-initial: instant paint, survives every photo failure.
            ColoredBox(
              color: backgroundColor,
              child: Center(
                child: Text(
                  letter,
                  style: TextStyle(
                    color: letterColor,
                    fontWeight: FontWeight.w700,
                    fontSize: fontSize ?? radius * 0.75,
                  ),
                ),
              ),
            ),
            if (primaryUrl != null)
              Positioned.fill(
                child: _LadderImage(
                  url: primaryUrl,
                  fallbackUrl: sizedUrl != null ? original : null,
                  // Decode at device pixels for this circle, never at the
                  // photo's intrinsic size (memory guard).
                  cacheWidth: (dim * dpr).round(),
                  fit: fit,
                ),
              ),
          ],
        ),
      ),
    );
  }
}
