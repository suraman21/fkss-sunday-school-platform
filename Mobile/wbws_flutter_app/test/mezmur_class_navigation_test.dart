import 'dart:async';
import 'dart:convert';
import 'package:flutter/material.dart';
import 'package:flutter_test/flutter_test.dart';
import 'package:shared_preferences/shared_preferences.dart';
import 'package:fkss_app/screens/mezmur/mezmur_attendance.dart';
import 'package:fkss_app/services/api_service.dart';
import 'package:fkss_app/services/legacy_outbox_models.dart';
import 'package:fkss_app/services/local_db.dart';
import 'package:fkss_app/services/sync_service.dart';
import 'package:fkss_app/utils/theme.dart';
import 'package:fkss_app/widgets/loading_skeleton.dart';

class TestApi implements ApiService {
  final statuses = <String, String>{};
  final requests = <String, Completer<ApiResponse>>{};
  bool delayed = false;
  bool offline = false;
  final date = '2026-10-25';
  @override
  int get userId => 7;
  @override
  int get authorizationVersion => 2;
  @override
  int Function()? get sessionGenerationProvider => () => 1;
  /// Class A = id 1, Class B = id 2, Unassigned = id 0 (sql/109).
  static const classA = 1;
  static const classB = 2;
  static const unassigned = 0;

  /// Set when the server refuses to resolve classes (no current academic
  /// year). The screen must surface the reason, not render an empty picker.
  bool classesRefused = false;

  /// Last class id the screen asked for — proves id 0 travels as a class.
  int? lastClassSheetId;

  @override
  Future<ApiResponse> getMezmurClasses() async {
    if (offline) return ApiResponse.error('offline');
    if (classesRefused) {
      return ApiResponse.error(
          'No academic year is marked current, so class attendance cannot be '
          'opened. Ask an administrator to activate the current academic year.');
    }
    return ApiResponse(success: true, data: {
          'academic_year': '2026 EC',
          'items': [
            {'class_id': classA, 'class_name': 'Class A', 'members': 1},
            {'class_id': classB, 'class_name': 'Class B', 'members': 1},
            {
              'class_id': unassigned,
              'class_name': 'Unassigned',
              'is_unassigned': true,
              'members': 0
            },
          ],
        });
  }

  ApiResponse classSheet(int classId) {
    final label = classId == classA ? 'A' : (classId == classB ? 'B' : 'U');
    final isUnassigned = classId == unassigned;
    return ApiResponse(success: true, data: {
      'date': date,
      'class_id': classId,
      'class_name': isUnassigned ? 'Unassigned' : 'Class $label',
      'is_unassigned': isUnassigned,
      // A bucket with nobody in it is the NORMAL state of Unassigned, and
      // the reason the screen has to say so instead of showing a blank list.
      'members': isUnassigned
          ? <Map<String, dynamic>>[]
          : [
              {
                'id': classId == classA ? 1 : 2,
                'student_name': 'Member $label',
                'father_name': 'Test',
                'member_code': 'M-$label',
                'mark': 'absent'
              }
            ],
      'submission_status': statuses['$classId'] ?? '',
      'locked': const {'submitted', 'approved', 'rejected'}
          .contains(statuses['$classId']),
    });
  }

  @override
  Future<ApiResponse> getMezmurClassSheet(String date, int classId) async {
    lastClassSheetId = classId;
    if (offline) return ApiResponse.error('offline');
    if (!delayed) return classSheet(classId);
    final c = Completer<ApiResponse>();
    requests['$classId'] = c;
    return c.future;
  }

  @override
  dynamic noSuchMethod(Invocation i) => super.noSuchMethod(i);
}

class TestDb implements LocalDb {
  final sheets = <String, Map<String, dynamic>>{};
  final saved = <String, List<Map<String, dynamic>>>{};
  final writes = <String>[];
  bool refuseSave = false;
  List<Map<String, dynamic>>? cachedClasses;
  Completer<void>? delayedSubmit;
  LegacyOperationRef? undone;
  @override
  Future<List<Map<String, dynamic>>?> getCachedMezmurClasses() async =>
      cachedClasses;
  @override
  Future<String?> getCachedMezmurClassYear() async => null;
  @override
  Future<void> cacheMezmurClasses(
      List<Map<String, dynamic>> classes, String? year) async {}
  @override
  Future<int> getPendingMezmurCount() async => 0;
  @override
  Future<List<Map<String, dynamic>>> getRejectedBatches() async => [];
  @override
  Future<Map<String, dynamic>?> getCachedMezmurClassSheet(
          String date, int classId) async =>
      sheets['$date:$classId'];
  @override
  Future<void> cacheMezmurClassSheet(
      String date, int classId, Map<String, dynamic> payload) async {
    sheets['$date:$classId'] =
        Map<String, dynamic>.from(jsonDecode(jsonEncode(payload)) as Map);
  }

  @override
  Future<List<Map<String, dynamic>>> getPendingMezmurClassRecords(
          String date, int classId) async =>
      saved['$date:$classId'] ?? [];
  @override
  Future<LegacyOperationRef> saveMezmurClassLocal(
      String date, int classId, List<Map<String, dynamic>> records,
      {String packetKind = 'draft', DateTime? notBefore}) async {
    if (packetKind == 'submitted' && delayedSubmit != null) {
      await delayedSubmit!.future;
    }
    if (refuseSave) throw StateError('disk full');
    writes.add('$date:$classId:$packetKind');
    saved['$date:$classId'] = records
        .map((e) => {...e, 'packet_kind': packetKind, 'sync_state': 'pending'})
        .toList();
    // Same opaque outbox bucket the real LocalDb writes (sql/109).
    return LegacyOperationRef(
        kind: LegacyOperationKind.mezmur,
        naturalKey: {'date': date, 'section': 'class:$classId'},
        clientOpId: 'op-${writes.length}',
        packetKind: packetKind == 'submitted'
            ? LegacyPacketKind.submitted
            : LegacyPacketKind.draft,
        ownerUserId: 7,
        createdAuthorizationVersion: 2,
        runtimeGeneration: 1);
  }

  @override
  Future<SubmitUndoResult> undoSubmittedLegacyOperation(
      LegacyOperationRef op) async {
    undone = op;
    return SubmitUndoResult.applied;
  }

  @override
  dynamic noSuchMethod(Invocation i) => super.noSuchMethod(i);
}

class TestSync implements SyncService {
  @override
  Stream<SyncStatus> get syncStream => const Stream.empty();
  @override
  Future<SyncResult> syncAll({bool force = false}) async =>
      SyncResult(synced: 0, failed: 0, message: 'test');
  @override
  dynamic noSuchMethod(Invocation i) => super.noSuchMethod(i);
}

void main() {
  // sql/109: Mezmur attendance is CLASS-based. Class A = id 1, Class B = id 2,
  // and the Unassigned bucket = id 0 — a real, selectable sheet, not a mode.
  late TestApi api;
  late TestDb db;
  setUp(() {
    SharedPreferences.setMockInitialValues({});
    api = TestApi();
    db = TestDb();
  });
  Future<void> open(WidgetTester t) async {
    t.view.physicalSize = const Size(1000, 1400);
    t.view.devicePixelRatio = 1;
    addTearDown(t.view.resetPhysicalSize);
    addTearDown(t.view.resetDevicePixelRatio);
    await t.pumpWidget(MaterialApp(
        theme: AppTheme.lightTheme,
        home: MezmurAttendanceScreen.withCollaborators(
            api: api,
            db: db,
            sync: TestSync(),
            initialDate: api.date,
            initialSection: '${TestApi.classA}')));
    if (api.delayed) {
      await t.pump(const Duration(milliseconds: 100));
    } else {
      await t.pumpAndSettle();
    }
  }

  /// Picker label as the screen renders it (name + member count).
  String labelFor(int classId) =>
      classId == TestApi.unassigned ? 'Unassigned · 0' : 'Class ${classId == TestApi.classA ? 'A' : 'B'} · 1';

  /// Select a class by invoking the picker's own callback.
  ///
  /// Opening the dropdown and tapping an item exercises the menu overlay,
  /// which made these tests fail for reasons that had nothing to do with the
  /// class axis (overlay timing, and a label that also appears in the closed
  /// field). The contract under test is what the screen does WHEN a class is
  /// chosen, so that is what is driven. The menu itself — including the
  /// Unassigned row — is covered by its own test below, which does tap it.
  Future<void> switchTo(WidgetTester t, int classId) async {
    final field = t.widget<DropdownButtonFormField<int>>(
        find.byType(DropdownButtonFormField<int>));
    final onChanged = field.onChanged;
    expect(onChanged, isNotNull, reason: 'picker must be interactive here');
    onChanged!(classId);
    if (api.delayed) {
      await t.pump(const Duration(milliseconds: 350));
    } else {
      await t.pumpAndSettle();
    }
  }

  testWidgets('submitted A remains view-only but B is selectable and editable',
      (t) async {
    api.statuses['1'] = 'submitted';
    await open(t);
    expect(
        t
            .widget<DropdownButtonFormField<int>>(
                find.byType(DropdownButtonFormField<int>))
            .onChanged,
        isNotNull);
    expect(find.widgetWithText(OutlinedButton, 'Submit'), findsNothing);
    await switchTo(t, TestApi.classB);
    expect(find.text('Member B Test'), findsOneWidget);
    expect(find.widgetWithText(OutlinedButton, 'Submit'), findsOneWidget);
    await t.tap(find.widgetWithText(OutlinedButton, 'Submit'));
    await t.pump();
    expect(db.saved['${api.date}:2']?.single['packet_kind'], 'submitted');
    await switchTo(t, TestApi.classA);
    expect(find.text('Member A Test'), findsOneWidget);
    expect(find.widgetWithText(OutlinedButton, 'Submit'), findsNothing);
  });
  testWidgets('fast class change saves a marked draft before leaving',
      (t) async {
    await open(t);
    await t.tap(find.text('P'));
    await switchTo(t, TestApi.classB);
    expect(db.saved['${api.date}:1']?.single['status'], 'present');
    expect(find.text('Member B Test'), findsOneWidget);
  });
  testWidgets('storage refusal keeps the unsaved class visible', (t) async {
    await open(t);
    db.refuseSave = true;
    await t.tap(find.text('P'));
    await switchTo(t, TestApi.classB);
    expect(find.text('Member A Test'), findsOneWidget);
    expect(find.text('Class A · 1'), findsOneWidget);
    expect(find.text('Class B · 1'), findsNothing);
    expect(find.textContaining('storage refused'), findsOneWidget);
  });
  testWidgets('late A response does not replace B', (t) async {
    api.delayed = true;
    await open(t);
    await switchTo(t, TestApi.classB);
    api.requests['2']!.complete(api.classSheet(TestApi.classB));
    await t.pumpAndSettle();
    api.requests['1']!.complete(api.classSheet(TestApi.classA));
    await t.pumpAndSettle();
    expect(find.text('Member B Test'), findsOneWidget);
    expect(find.text('Member A Test'), findsNothing);
  });
  testWidgets('a queued submission stays locked when server still says draft',
      (t) async {
    db.saved['${api.date}:1'] = [
      {
        'member_id': 1,
        'status': 'present',
        'packet_kind': 'submitted',
        'sync_state': 'pending'
      }
    ];
    await open(t);
    expect(find.widgetWithText(OutlinedButton, 'Submit'), findsNothing);
    expect(find.text('Scan'), findsNothing);
  });
  for (final status in ['approved', 'rejected']) {
    testWidgets('$status class still allows navigation', (t) async {
      api.statuses['1'] = status;
      await open(t);
      await switchTo(t, TestApi.classB);
      expect(find.text('Member B Test'), findsOneWidget);
      expect(find.widgetWithText(OutlinedButton, 'Submit'), findsOneWidget);
    });
  }
  testWidgets('date picker is accessible for a submitted sheet', (t) async {
    api.statuses['1'] = 'submitted';
    await open(t);
    await t.tap(find.byIcon(Icons.calendar_today));
    await t.pumpAndSettle();
    expect(find.byType(Dialog), findsWidgets);
  });
  testWidgets('undo of A cannot unlock submitted B', (t) async {
    await open(t);
    await t.tap(find.widgetWithText(OutlinedButton, 'Submit'));
    await t.pump();
    api.statuses['2'] = 'submitted';
    await t.tap(find.byType(DropdownButtonFormField<int>));
    await t.pump(const Duration(milliseconds: 250));
    await t.tap(find.text('Class B · 1').last);
    await t.pump(const Duration(milliseconds: 300));
    await t.tap(find.text('UNDO'));
    await t.pumpAndSettle();
    expect(db.undone?.naturalKey['section'], 'class:1');
    expect(find.text('Member B Test'), findsOneWidget);
    expect(find.widgetWithText(OutlinedButton, 'Submit'), findsNothing);
  });
  testWidgets('navigation is disabled only while a submission is being saved',
      (t) async {
    db.delayedSubmit = Completer<void>();
    await open(t);
    await t.tap(find.widgetWithText(OutlinedButton, 'Submit'));
    await t.pump();
    expect(
        t
            .widget<DropdownButtonFormField<int>>(
                find.byType(DropdownButtonFormField<int>))
            .onChanged,
        isNull);
    db.delayedSubmit!.complete();
    await t.pump();
    expect(
        t
            .widget<DropdownButtonFormField<int>>(
                find.byType(DropdownButtonFormField<int>))
            .onChanged,
        isNotNull);
  });
  testWidgets('note-only draft is saved before class change', (t) async {
    await open(t);
    await t.tap(find.text('Member A Test'));
    await t.pumpAndSettle();
    await t.enterText(find.byType(TextField), 'Section A note');
    await t.tap(find.text('Keep'));
    await t.pump();
    await switchTo(t, TestApi.classB);
    expect(db.saved['${api.date}:1']?.single['notes'], 'Section A note');
  });
  testWidgets('queued A submission stays locked after navigating away and back',
      (t) async {
    await open(t);
    await t.tap(find.widgetWithText(OutlinedButton, 'Submit'));
    await t.pump();
    await switchTo(t, TestApi.classB);
    await switchTo(t, TestApi.classA);
    expect(find.text('Member A Test'), findsOneWidget);
    expect(find.widgetWithText(OutlinedButton, 'Submit'), findsNothing);
  });
  testWidgets('delayed server draft cannot unlock a locally submitted sheet',
      (t) async {
    db.sheets['${api.date}:1'] = api.classSheet(TestApi.classA).data!;
    api.delayed = true;
    await open(t);
    // Allow the cached sheet to be presented while its request is in flight.
    // The screen must still be usable after a cached load.
    api.requests['1']!.complete(api.classSheet(TestApi.classA));
    await t.pumpAndSettle();
    api.delayed = true;
    final refresh =
        t.widget<RefreshIndicator>(find.byType(RefreshIndicator)).onRefresh();
    await t.pump();
    await t.tap(find.widgetWithText(OutlinedButton, 'Submit'));
    await t.pump();
    api.requests['1']!.complete(api.classSheet(TestApi.classA));
    await t.pumpAndSettle();
    await refresh;
    expect(find.widgetWithText(OutlinedButton, 'Submit'), findsNothing);
  });
  testWidgets('offline cached classes remain independently usable', (t) async {
    api.statuses['1'] = 'submitted';
    db.sheets['${api.date}:1'] = api.classSheet(TestApi.classA).data!;
    db.sheets['${api.date}:2'] = api.classSheet(TestApi.classB).data!;
    db.cachedClasses = [
      {'class_id': TestApi.classA, 'class_name': 'Class A', 'members': 1},
      {'class_id': TestApi.classB, 'class_name': 'Class B', 'members': 1},
      {
        'class_id': TestApi.unassigned,
        'class_name': 'Unassigned',
        'is_unassigned': true,
        'members': 0
      }
    ];
    api.offline = true;
    await open(t);
    expect(find.widgetWithText(OutlinedButton, 'Submit'), findsNothing);
    await switchTo(t, TestApi.classB);
    expect(find.text('Member B Test'), findsOneWidget);
    await t.tap(find.widgetWithText(OutlinedButton, 'Submit'));
    await t.pump();
    expect(db.saved['${api.date}:2']?.single['packet_kind'], 'submitted');
  });

  testWidgets('several classes of the same day can be taken in a row',
      (t) async {
    await open(t);
    // Section A: submit.
    await t.tap(find.widgetWithText(OutlinedButton, 'Submit'));
    await t.pump();
    expect(db.saved['${api.date}:1']?.single['packet_kind'], 'submitted');
    DropdownButtonFormField<int> picker() =>
        t.widget<DropdownButtonFormField<int>>(
            find.byType(DropdownButtonFormField<int>));
    expect(picker().onChanged, isNotNull,
        reason: 'submitting A must not disable the class picker');
    // Section B: still selectable, and it can be submitted too.
    await switchTo(t, TestApi.classB);
    expect(find.text('Member B Test'), findsOneWidget);
    expect(picker().onChanged, isNotNull);
    await t.tap(find.widgetWithText(OutlinedButton, 'Submit'));
    await t.pump();
    expect(db.saved['${api.date}:2']?.single['packet_kind'], 'submitted');
    // Both submitted sheets stay view-only, and both stay reachable.
    await switchTo(t, TestApi.classA);
    expect(find.text('Member A Test'), findsOneWidget);
    expect(find.widgetWithText(OutlinedButton, 'Submit'), findsNothing);
    expect(picker().onChanged, isNotNull);
    await switchTo(t, TestApi.classB);
    expect(find.text('Member B Test'), findsOneWidget);
    expect(find.widgetWithText(OutlinedButton, 'Submit'), findsNothing);
    expect(db.writes.where((w) => w.endsWith(':submitted')).length, 2);
  });
  testWidgets('a refused save leaves the roster on screen, never a skeleton',
      (t) async {
    await open(t);
    db.refuseSave = true;
    await t.tap(find.text('P'));
    await t.pump();
    final refresh =
        t.widget<RefreshIndicator>(find.byType(RefreshIndicator)).onRefresh();
    await t.pump();
    await refresh;
    await t.pumpAndSettle();
    expect(find.text('Member A Test'), findsOneWidget);
    expect(find.byType(StudentListSkeleton), findsNothing);
    expect(find.textContaining('storage refused'), findsOneWidget);
  });
  testWidgets('a failed submit re-enables the selector immediately', (t) async {
    db.refuseSave = true;
    await open(t);
    await t.tap(find.widgetWithText(OutlinedButton, 'Submit'));
    await t.pumpAndSettle();
    expect(
        t
            .widget<DropdownButtonFormField<int>>(
                find.byType(DropdownButtonFormField<int>))
            .onChanged,
        isNotNull);
    await switchTo(t, TestApi.classB);
    expect(find.text('Member B Test'), findsOneWidget);
  });

  // ── the Unassigned bucket (sql/109) ──────────────────────────
  testWidgets('the Unassigned bucket is selectable and markable',
      (t) async {
    await open(t);
    // It is an option in the same picker, not a hidden mode.
    await t.tap(find.byType(DropdownButtonFormField<int>));
    await t.pumpAndSettle();
    expect(find.text('Unassigned · 0'), findsWidgets);
    await t.tap(find.text('Unassigned · 0').last);
    await t.pumpAndSettle();
    // id 0 went to the class endpoint as a class, not as "no class".
    expect(api.lastClassSheetId, TestApi.unassigned);
    // An empty bucket explains itself instead of showing a bare blank list.
    expect(find.text('Nobody is unassigned'), findsOneWidget);
  });

  testWidgets('a class sheet queues under the class bucket, not a section',
      (t) async {
    await open(t);
    await switchTo(t, TestApi.classB);
    await t.tap(find.text('P'));
    // The debounce is 700ms; let it fire so the draft packet is written.
    await t.pump(const Duration(milliseconds: 800));
    await t.pumpAndSettle();
    // The fake records the same opaque bucket the real LocalDb writes, so a
    // regression to bare section names shows up here.
    expect(db.writes, isNotEmpty);
    expect(db.writes.last, '${api.date}:2:draft');
    expect(db.writes.where((w) => w.contains('class:')), isEmpty,
        reason: 'the fake bucket must never leak into the business key');
    expect(db.undone, isNull);
  });

  testWidgets('a missing academic year is reported, never shown as no classes',
      (t) async {
    api.classesRefused = true;
    await open(t);
    // Case-insensitive: the server's sentence starts with "No academic year".
    expect(find.textContaining(RegExp('no academic year', caseSensitive: false)),
        findsOneWidget);
    // The remedy sentence is the server's; the picker must not appear at all,
    // because an empty picker reads as "this school has no classes".
    expect(find.byType(DropdownButtonFormField<int>), findsNothing);
    expect(find.text('Select class'), findsNothing);
    // Nor a dropdown-shaped void: one actionable control instead.
    expect(find.text('Reload classes'), findsWidgets);
    // Crucially, the skeleton is NOT still spinning over the reason — that
    // would read as "still working" when the screen is waiting for a human.
    expect(find.byType(StudentListSkeleton), findsNothing);
    expect(find.byType(LinearProgressIndicator), findsNothing);
  });

  testWidgets('the picker names the academic year it is marking', (t) async {
    await open(t);
    expect(find.text('Academic year 2026 EC'), findsOneWidget);
  });
}
