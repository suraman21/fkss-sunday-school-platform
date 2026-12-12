/// P74 Phase 3 — inbox UX view-model (pure Dart).
///
/// The rules behind the notification center's "Load older" cursor
/// pagination, the All/Unread filter, optimistic per-item mark-read
/// and the ETag-aware summary poll. Pure functions over the same
/// Map<String, dynamic> JSON the v1 API returns, pinned by
/// test/inbox_parity_test.dart. The web client (admin/js/comm.js) is
/// the reference for every rule here.
library;

// ── Conditional GET (ETag) state machine ───────────────────────────
//
// The web keeps one ETag per conditional surface and only replaces it
// on a full 200 response (which always carries the fresh ETag). A 304
// means "nothing changed" — keep the stored tag, keep the current
// state, touch nothing. Anything else (errors, mutations, empty
// headers) also keeps the stored tag: a stale tag costs one extra
// 200 at worst; a wrong "not modified" would hide real data.

/// The new ETag to store after a response, or [current] to keep.
String? updateEtag(String? current, int statusCode, String? responseEtag) {
  if (statusCode == 200 && responseEtag != null && responseEtag.isNotEmpty) {
    return responseEtag;
  }
  return current;
}

/// The `If-None-Match` header for the next conditional GET, or null
/// when nothing is stored yet (first poll is a plain GET).
Map<String, String>? ifNoneMatchHeader(String? etag) {
  if (etag == null || etag.isEmpty) return null;
  return {'If-None-Match': etag};
}

// ── "Load older" pagination (stable server cursors) ────────────────
//
// Feed pages by `before_id`; announcements by the (before_pin,
// before_id) tuple. Pages APPEND at the end (rows arrive newest-first)
// and must never duplicate a row the window edge already shipped.

/// Append an older page to the current rows, de-duplicated by id.
List<Map<String, dynamic>> mergeOlderRows(
    List<Map<String, dynamic>> current, List<Map<String, dynamic>> older,
    {String idField = 'id'}) {
  final have = <Object?>{};
  for (final m in current) {
    have.add(m[idField]);
  }
  final fresh = <Map<String, dynamic>>[];
  for (final m in older) {
    if (have.contains(m[idField])) continue;
    fresh.add(m);
    have.add(m[idField]);
  }
  return [...current, ...fresh];
}

/// The next cursor value from a response field, or null when the
/// server says there is nothing older (absent / null / 0).
int? nextCursor(Map<String, dynamic>? response, String key) {
  final v = response?[key];
  if (v is num && v > 0) return v.toInt();
  if (v is String) {
    final parsed = int.tryParse(v);
    if (parsed != null && parsed > 0) return parsed;
  }
  return null;
}

/// has_more with a lenient type read (server sends a bool).
bool hasMore(Map<String, dynamic>? response) =>
    response != null && (response['has_more'] == true ||
        response['has_more'] == 1 ||
        response['has_more'] == '1');

// ── Optimistic mark-read (web P73 Phase 4, fixes D7) ───────────────
//
// The unread state clears INSTANTLY, the count is decremented locally
// (floored at zero), the write confirms in the background, and any
// failure reverts by refetching the authoritative list. Read rows stay
// visible in the Unread-filtered view until the next reload (web
// parity — the filter is a query, not a live sieve).

class OptimisticRead {
  const OptimisticRead(this.rows, this.changed);
  final List<Map<String, dynamic>> rows;
  final bool changed;
}

/// Returns a copy of [rows] with the row identified by [id] marked
/// read ([field] set to 0). Original maps are never mutated — the
/// caller can revert by simply not adopting the copy. [changed] is
/// false when the row was missing or already read (no-op, web's
/// "wasUnread" guard).
OptimisticRead applyReadOptimistic(
    List<Map<String, dynamic>> rows, Object? id,
    {String field = 'is_unread', String idField = 'id'}) {
  var changed = false;
  final out = <Map<String, dynamic>>[];
  for (final m in rows) {
    if (!changed && m[idField] == id && (m[field] ?? 0) != 0) {
      out.add({...m, field: 0});
      changed = true;
    } else {
      out.add(m);
    }
  }
  return OptimisticRead(out, changed);
}

/// Local badge decrement with the web's zero floor.
int decrementCount(int current) => current > 0 ? current - 1 : 0;

/// P1 audit C1 — deep-link destination for a feed row. The server
/// (NotificationCenterService::targetFor) attaches an additive
/// `target: {kind, id}` to feed rows; today the only routable kind
/// is 'member' (member detail screen). Returns the member id, or
/// null when the row has no usable target — the caller then just
/// marks it read, exactly like before.
/// Attendance alerting Phase 2 — the server keeps `kind: 'member'` (so
/// older apps still open the profile) and ADDS `warning_id` when the row
/// is an attendance warning. Returns the warning id, or null when the
/// row carries none — the caller then falls back to memberTargetId().
int? warningTargetId(Map<String, dynamic> n) {
  final target = n['target'];
  if (target is! Map) return null;
  final raw = target['warning_id'];
  final id = raw is num ? raw.toInt() : int.tryParse('${raw ?? ''}') ?? 0;
  return id > 0 ? id : null;
}

/// Attendance alerting Phase 3 (Q-2) — a returned / reopened / rejected
/// sheet routes the teacher or taker back to that sheet. The server sends
/// `target: {kind: 'attendance_sheet', id, department, class_id, section,
/// attendance_date}`. Returns null for any other row (callers fall back to
/// the member target / mark-read behaviour).
/// Result keys: department ('edu'|'mezmur'), classId (int, 0 = none),
/// section, date (Gregorian yyyy-MM-dd, '' when missing).
Map<String, Object>? sheetTarget(Map<String, dynamic> n) {
  final target = n['target'];
  if (target is! Map) return null;
  if ((target['kind'] ?? '').toString() != 'attendance_sheet') return null;
  final dept = (target['department'] ?? '').toString();
  if (dept != 'edu' && dept != 'mezmur') return null;
  final rawClass = target['class_id'];
  final classId = rawClass is num ? rawClass.toInt() : int.tryParse('${rawClass ?? ''}') ?? 0;
  final date = (target['attendance_date'] ?? '').toString();
  final validDate = RegExp(r'^\d{4}-\d{2}-\d{2}$').hasMatch(date) ? date : '';
  return {
    'department': dept,
    'classId': classId,
    // sql/109: `class_id` only exists on class-packet payloads. `false`
    // means the payload predates the class axis (resolve by NAME);
    // `true` means the id is authoritative — including 0, the Unassigned
    // bucket, which an `id > 0` test could never tell apart from absent.
    'hasClassId': rawClass != null,
    'section': (target['section'] ?? '').toString(),
    'date': validDate,
  };
}

int? memberTargetId(Map<String, dynamic> n) {
  final target = n['target'];
  if (target is! Map) return null;
  if ((target['kind'] ?? '').toString() != 'member') return null;
  final raw = target['id'];
  final id = raw is num ? raw.toInt() : 0; // lenient: never throw on bad JSON
  return id > 0 ? id : null;
}
