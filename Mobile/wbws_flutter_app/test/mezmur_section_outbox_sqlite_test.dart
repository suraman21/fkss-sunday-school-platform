import 'dart:io';
import 'package:flutter_test/flutter_test.dart';
import 'package:sqflite/sqflite.dart' as sqflite;
import 'package:sqflite_common_ffi/sqflite_ffi.dart';
import 'package:fkss_app/services/local_db.dart';
import 'package:fkss_app/services/session_models.dart';
import 'package:fkss_app/services/legacy_outbox_models.dart';

void main() {
  late Directory dir;
  late sqflite.Database raw;
  late LocalDb db;
  setUpAll(() async {
    sqfliteFfiInit();
    dir = await Directory.systemTemp.createTemp('mezmur-sections-');
    await databaseFactoryFfi.setDatabasesPath(dir.path);
    sqflite.databaseFactory = databaseFactoryFfi;
    db = LocalDb();
    raw = await db.database;
    await db.persistLocalSession(
        state: SessionState.active,
        generation: 1,
        ownerUserId: 7,
        authorizationVersion: 2,
        ownerRole: 'mezmur_attendance_taker');
  });
  tearDownAll(() async {
    await raw.close();
    await dir.delete(recursive: true);
  });
  test('two same-day section submissions coexist in the durable outbox',
      () async {
    const date = '2026-10-25';
    final a = await db.saveMezmurLocal(
        date,
        'A',
        [
          {'member_id': 1, 'status': 'present', 'notes': 'section A'}
        ],
        packetKind: 'submitted',
        notBefore: DateTime.now().add(const Duration(minutes: 1)));
    final b = await db.saveMezmurLocal(
        date,
        'B',
        [
          {'member_id': 2, 'status': 'absent', 'notes': 'section B'}
        ],
        packetKind: 'submitted',
        notBefore: DateTime.now().add(const Duration(minutes: 1)));
    expect(a.clientOpId, isNot(b.clientOpId));
    final aRows = await db.getPendingMezmurRecords(date, 'A');
    final bRows = await db.getPendingMezmurRecords(date, 'B');
    expect(aRows.single['status'], 'present');
    expect(aRows.single['packet_kind'], 'submitted');
    expect(bRows.single['status'], 'absent');
    expect(bRows.single['packet_kind'], 'submitted');
    expect(await db.undoSubmittedLegacyOperation(a), SubmitUndoResult.applied);
    final afterB = await db.getPendingMezmurRecords(date, 'B');
    expect(afterB.single['client_op_id'], b.clientOpId);
    expect(afterB.single['packet_kind'], 'submitted');
  });

  test('a class sheet and a legacy section sheet coexist for the same day',
      () async {
    const date = '2026-11-02';
    // A packet an older app version queued: section-scoped, still draining.
    final legacy = await db.saveMezmurLocal(
        date,
        'A',
        [
          {'member_id': 1, 'status': 'present'}
        ],
        packetKind: 'submitted');
    // A class sheet from this version. Same day, same table, different axis.
    final klass = await db.saveMezmurClassLocal(
        date,
        12,
        [
          {'member_id': 2, 'status': 'absent'}
        ],
        packetKind: 'draft');

    expect(klass.clientOpId, isNot(legacy.clientOpId),
        reason: 'the two packets must not collapse into one operation');

    final legacyRows = await db.getPendingMezmurRecords(date, 'A');
    final classRows = await db.getPendingMezmurClassRecords(date, 12);
    expect(legacyRows.single['status'], 'present');
    expect(classRows.single['status'], 'absent');
    expect(classRows.single['packet_kind'], 'draft');

    // The bucket the drain parses, and the reason it can: the column is
    // opaque, so the class key survives a round trip untouched.
    expect(klass.naturalKey['section'], 'class:12');
    expect(LocalDb.mezmurClassBucketKey(0), 'class:0');
    expect(LocalDb.mezmurClassBucketKey(12), 'class:12');

    // Two different classes never share a bucket either.
    final other = await db.saveMezmurClassLocal(
        date,
        13,
        [
          {'member_id': 3, 'status': 'late'}
        ]);
    expect(other.clientOpId, isNot(klass.clientOpId));
    expect((await db.getPendingMezmurClassRecords(date, 13)).single['status'],
        'late');
    expect((await db.getPendingMezmurClassRecords(date, 12)).single['status'],
        'absent', reason: 'saving one class must not disturb another');
  });

  test('a class sheet cache never overwrites a legacy section cache',
      () async {
    const date = '2026-11-03';
    await db.cacheMezmurSheet(date, 'A', {'marker': 'legacy'});
    await db.cacheMezmurClassSheet(date, 12, {'marker': 'class'});
    expect((await db.getCachedMezmurSheet(date, 'A'))?['marker'], 'legacy');
    expect((await db.getCachedMezmurClassSheet(date, 12))?['marker'], 'class');
  });

  test('the class picker cache round-trips and carries its academic year',
      () async {
    await db.cacheMezmurClasses([
      {'class_id': 12, 'class_name': 'Class 3', 'members': 4},
      {
        'class_id': 0,
        'class_name': 'Unassigned',
        'is_unassigned': true,
        'members': 2
      },
    ], '2026 EC');
    final cached = await db.getCachedMezmurClasses();
    expect(cached?.length, 2);
    expect(cached?.last['is_unassigned'], true);
    expect(await db.getCachedMezmurClassYear(), '2026 EC');
    // The section picker cache is a DIFFERENT row and stays untouched.
    expect(await db.getCachedMezmurSections(), isNull);
  });
}
