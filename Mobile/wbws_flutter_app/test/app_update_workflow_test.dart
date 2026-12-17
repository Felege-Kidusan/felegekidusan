import 'dart:async';
import 'dart:io';

import 'package:crypto/crypto.dart';
import 'package:flutter/services.dart';
import 'package:flutter_test/flutter_test.dart';
import 'package:shared_preferences/shared_preferences.dart';

import 'package:fkss_app/services/api_service.dart';
import 'package:fkss_app/services/app_update_service.dart';
import 'package:fkss_app/services/update_transfer.dart';
import 'package:fkss_app/utils/config.dart';

import 'support/fake_update_transfer.dart';

const updater = MethodChannel('fkss.app/updater');
final payload = List<int>.generate(1024, (i) => i % 251);
String get digest => sha256.convert(payload).toString();

Map<String, dynamic> metadata({
  String version = '9.0.0',
  int build = 900,
  String? sha,
}) =>
    {
      'latest_version': version,
      'latest_build': build,
      'min_version': '0.0.0',
      'min_build': 0,
      'force_update': false,
      'download_available': true,
      'apk_sha256': sha ?? digest,
      'apk_size_bytes': payload.length,
    };

void main() {
  TestWidgetsFlutterBinding.ensureInitialized();
  late Directory directory;
  late List<String> nativeCalls;

  setUp(() async {
    SharedPreferences.setMockInitialValues({});
    directory = await Directory.systemTemp.createTemp('fkss-update-test-');
    nativeCalls = [];
    TestDefaultBinaryMessengerBinding.instance.defaultBinaryMessenger
        .setMockMethodCallHandler(updater, (call) async {
      nativeCalls.add(call.method);
      switch (call.method) {
        case 'canRequestPackageInstalls':
          return true;
        case 'installApk':
          return true;
        case 'openInstallPermissionSettings':
          return true;
      }
      return null;
    });
  });

  tearDown(() async {
    TestDefaultBinaryMessengerBinding.instance.defaultBinaryMessenger
        .setMockMethodCallHandler(updater, null);
    await directory.delete(recursive: true);
  });

  AppUpdateService service({
    Future<ApiResponse> Function()? fetch,
    UpdateTransfer? transfer,
  }) =>
      AppUpdateService.forTesting(
        fetchConfig:
            fetch ?? () async => ApiResponse(success: true, data: metadata()),
        transfer: transfer ??
            FakeUpdateTransfer(directory,
                payload: payload, servedSha256: digest),
      );

  /// Default happy-path fake: writes [payload], reports [digest].
  FakeUpdateTransfer happyTransfer() =>
      FakeUpdateTransfer(directory, payload: payload, servedSha256: digest);

  test('unknown is not up to date; successful current check is', () async {
    final svc = service(
        fetch: () async => ApiResponse(
            success: true,
            data: metadata(
              version: AppConfig.appVersion,
              build: AppConfig.appBuild,
            )));
    expect(svc.statusLabel, 'Check for updates');
    await svc.check();
    expect(svc.statusLabel, 'Up to date');
    expect(svc.lastSuccessfulCheck, isNotNull);
    expect(svc.checkFailed, isFalse);
  });

  test('check failures never imply up to date or update freshness', () async {
    var fail = false;
    final svc = service(
        fetch: () async => fail
            ? ApiResponse(success: false)
            : ApiResponse(success: true, data: metadata()));
    await svc.check();
    final checked = svc.lastSuccessfulCheck;
    final cfg = svc.config;
    fail = true;
    await svc.check();
    expect(svc.checkFailed, isTrue);
    expect(svc.config, same(cfg));
    expect(svc.lastSuccessfulCheck, checked);
    expect(svc.statusLabel, 'Update available · Could not refresh status');
    expect(svc.isChecking, isFalse);
    expect(svc.backgroundDrainsEnabled, isTrue);
  });

  test('initial failure has no fabricated successful timestamp', () async {
    final svc =
        service(fetch: () async => throw const SocketException('private URL'));
    await svc.check();
    expect(svc.lastSuccessfulCheck, isNull);
    expect(svc.statusLabel, 'Could not check · Try again');
    expect(svc.revision.value, 0);
  });

  test(
      'simultaneous metadata checks coalesce and release gates before revision',
      () async {
    final response = Completer<ApiResponse>();
    var requests = 0;
    final svc = service(fetch: () {
      requests++;
      return response.future;
    });
    var gateAtRevision = false;
    svc.revision
        .addListener(() => gateAtRevision = svc.backgroundDrainsEnabled);
    final first = svc.check();
    final second = svc.check();
    expect(identical(first, second), isTrue);
    expect(svc.isChecking, isTrue);
    expect(svc.backgroundDrainsEnabled, isFalse);
    response.complete(ApiResponse(success: true, data: metadata()));
    await first;
    expect(requests, 1);
    expect(gateAtRevision, isTrue);
  });

  test('two entry points share one download and do not launch installer',
      () async {
    final fake = happyTransfer();
    final svc = service(transfer: fake);
    await svc.check();
    final first = svc.downloadApk();
    final second = svc.downloadApk();
    expect(identical(first, second), isTrue);
    expect(svc.downloadPhase, AppDownloadPhase.downloading);
    final path = await first;
    expect(fake.downloadCalls, 1);
    expect(await File(path).readAsBytes(), payload);
    expect(svc.hasReadyDownload, isTrue);
    expect(svc.downloadProgress, 1.0);
    expect(nativeCalls, isNot(contains('installApk')));
    await svc.installReadyApk();
    expect(nativeCalls.where((c) => c == 'installApk').length, 1);
    expect(svc.hasReadyDownload, isTrue);
    expect(svc.installMessage, contains('Finish in Android’s installer'));
  });

  test('missing and wrong digests never produce a ready APK', () async {
    for (final sha in ['', '0' * 64]) {
      final fake = FakeUpdateTransfer(directory, payload: payload);
      final svc = service(
        fetch: () async => ApiResponse(success: true, data: metadata(sha: sha)),
        transfer: fake,
      );
      await svc.check();
      await expectLater(svc.downloadApk(), throwsA(isA<AppUpdateFailure>()));
      expect(svc.hasReadyDownload, isFalse);
      expect(svc.downloadPhase, AppDownloadPhase.failed);
      // '' fails before any transfer starts; a wrong digest's complete
      // file is deleted after verification fails.
      expect(await fake.storedFiles(), isEmpty);
    }
  });

  test('served universal fallback uses its digest, not a different ABI size',
      () async {
    final svc = service(
      fetch: () async => ApiResponse(success: true, data: {
        ...metadata(sha: '0' * 64),
        'apk_size_bytes': 7,
      }),
      transfer: happyTransfer(),
    );
    await svc.check();
    await svc.downloadApk();
    expect(svc.hasReadyDownload, isTrue);
    expect(svc.receivedBytes, payload.length);
  });

  test('transport exception is safe and retry is explicit restart', () async {
    var fail = true;
    final fake = happyTransfer()
      ..onDownload = (ctx) async {
        if (fail) {
          throw const SocketException('https://secret.invalid/token');
        }
        final file = File(await ctx.fake.storePath(filename: ctx.filename));
        await file.writeAsBytes(payload, flush: true);
        ctx.onProgress?.call(payload.length, payload.length);
        if (ctx.shouldAbort()) throw StateError('aborted by release change');
        return UpdateTransferResult(servedSha256: digest);
      };
    final svc = service(transfer: fake);
    await svc.check();
    await expectLater(svc.downloadApk(), throwsA(isA<AppUpdateFailure>()));
    expect(svc.downloadError, contains('download again'));
    expect(svc.downloadError, isNot(contains('secret.invalid')));
    fail = false;
    await svc.downloadApk();
    expect(svc.hasReadyDownload, isTrue);
    expect(svc.downloadError, isNull);
  });

  test('changed or missing ready file disables installation', () async {
    final svc = service();
    await svc.check();
    final path = await svc.downloadApk();
    await File(path).writeAsBytes(List.filled(payload.length, 0));
    await svc.installReadyApk();
    expect(nativeCalls, isNot(contains('installApk')));
    expect(svc.hasReadyDownload, isFalse);
    expect(svc.downloadError, contains('verified'));
  });

  test('a different release cannot reuse an older ready artifact', () async {
    var build = 900;
    final svc = service(
        fetch: () async =>
            ApiResponse(success: true, data: metadata(build: build)));
    await svc.check();
    await svc.downloadApk();
    expect(svc.hasReadyDownload, isTrue);
    build = 901;
    await svc.check();
    expect(svc.hasReadyDownload, isFalse);
    await svc.installReadyApk();
    expect(nativeCalls, isNot(contains('installApk')));
  });

  test('permission is rechecked, not assumed granted after settings opens',
      () async {
    var permitted = false;
    final fake = happyTransfer();
    TestDefaultBinaryMessengerBinding.instance.defaultBinaryMessenger
        .setMockMethodCallHandler(updater, (call) async {
      nativeCalls.add(call.method);
      switch (call.method) {
        case 'canRequestPackageInstalls':
          return permitted;
        default:
          return true;
      }
    });
    final svc = service(transfer: fake);
    await svc.check();
    await svc.downloadApk();
    await svc.installReadyApk();
    expect(nativeCalls, contains('openInstallPermissionSettings'));
    expect(nativeCalls, isNot(contains('installApk')));
    expect(svc.hasReadyDownload, isTrue);
    permitted = true;
    await svc.installReadyApk();
    expect(nativeCalls, contains('installApk'));
    // The install-only retry never redownloads (R1 within a session).
    expect(fake.downloadCalls, 1);
  });

  test('release change during transfer retains identity and rejects old bytes',
      () async {
    var build = 900;
    final gate = Completer<void>();
    final fake = happyTransfer()
      ..onDownload = (ctx) async {
        await gate.future;
        final file = File(await ctx.fake.storePath(filename: ctx.filename));
        await file.writeAsBytes(payload, flush: true);
        ctx.onProgress?.call(payload.length, payload.length);
        if (ctx.shouldAbort()) throw StateError('aborted by release change');
        return UpdateTransferResult(servedSha256: digest);
      };
    final svc = service(
      fetch: () async =>
          ApiResponse(success: true, data: metadata(build: build)),
      transfer: fake,
    );
    await svc.check();
    final downloading = svc.downloadApk();
    build = 901;
    await svc.check();
    expect(svc.transferConfig!.latestBuild, 900);
    expect(svc.config!.latestBuild, 901);
    expect(svc.downloadTargetsCurrentRelease, isFalse);
    final rejected = expectLater(downloading, throwsA(isA<AppUpdateFailure>()));
    gate.complete();
    await rejected;
    expect(svc.hasReadyDownload, isFalse);
    expect(svc.downloadError, contains('different release'));
    expect(await fake.storedFiles(), isEmpty);
  });

  test('opening settings failure retains the verified APK', () async {
    final svc = service();
    await svc.check();
    await svc.downloadApk();
    TestDefaultBinaryMessengerBinding.instance.defaultBinaryMessenger
        .setMockMethodCallHandler(updater, (call) async {
      if (call.method == 'canRequestPackageInstalls') return false;
      throw PlatformException(code: 'settings_unavailable');
    });
    await svc.installReadyApk();
    expect(svc.hasReadyDownload, isTrue);
    expect(svc.installMessage,
        contains('Could not open Android install settings'));
  });

  test('a dropped connection keeps a resumable partial, never installable',
      () async {
    // R3: unlike the pre-P65 client (which deleted the partial), the
    // failed transfer's bytes stay on disk for the next attempt to
    // resume — but they can never reach the installer.
    final fake = happyTransfer()
      ..onDownload = (ctx) async {
        final file = File(await ctx.fake.storePath(filename: ctx.filename));
        await file.writeAsBytes(payload.sublist(0, 10), flush: true);
        ctx.onProgress?.call(10, payload.length);
        throw const SocketException('connection closed with private diagnostic');
      };
    final svc = service(transfer: fake);
    await svc.check();
    await expectLater(svc.downloadApk(), throwsA(isA<AppUpdateFailure>()));
    expect(svc.hasReadyDownload, isFalse);
    expect(svc.downloadError, contains('Connection interrupted'));
    expect(await fake.storedFiles(), isNotEmpty);
    expect(svc.downloadPhase, AppDownloadPhase.failed);
  });

  test('malformed version metadata is not shown as up to date', () async {
    final svc = service(
        fetch: () async => ApiResponse(
            success: true, data: metadata(version: 'not-a-version', build: 0)));
    await svc.check();
    expect(svc.statusLabel, 'Version information unavailable');
  });

  test('truncated transfer is rejected and its partial removed', () async {
    // The transfer reports completion but delivered fewer bytes than the
    // release promises: verification fails, so the unverifiable file is
    // deleted (never installable) and the attempt is marked failed.
    final fake = happyTransfer()
      ..onDownload = (ctx) async {
        final file = File(await ctx.fake.storePath(filename: ctx.filename));
        await file.writeAsBytes(payload.sublist(0, 10), flush: true);
        ctx.onProgress?.call(10, payload.length);
        return UpdateTransferResult(servedSha256: digest);
      };
    final svc = service(transfer: fake);
    await svc.check();
    await expectLater(svc.downloadApk(), throwsA(isA<AppUpdateFailure>()));
    expect(svc.hasReadyDownload, isFalse);
    expect(svc.downloadPhase, AppDownloadPhase.failed);
    expect(await fake.storedFiles(), isEmpty);
  });

  test('permission-channel failure is not treated as permission granted',
      () async {
    TestDefaultBinaryMessengerBinding.instance.defaultBinaryMessenger
        .setMockMethodCallHandler(updater, (call) async {
      if (call.method == 'canRequestPackageInstalls') {
        throw PlatformException(code: 'unavailable');
      }
      return null;
    });
    expect(await service().canRequestPackageInstalls(), isFalse);
  });

  test('a completed download is ready after restart without redownloading',
      () async {
    // R1 headline: finished download + failed/deferred install must not
    // cost a second download — a fresh service over the same store finds
    // the verified file and goes straight to "Ready to install".
    final fake = happyTransfer();
    final svc = service(transfer: fake);
    await svc.check();
    await svc.downloadApk();
    expect(svc.hasReadyDownload, isTrue);
    expect(fake.downloadCalls, 1);

    final restarted = service(transfer: fake);
    await restarted.check();
    expect(restarted.hasReadyDownload, isTrue);
    expect(restarted.statusLabel, 'Ready to install');
    expect(fake.downloadCalls, 1); // no re-download across the restart
    await restarted.installReadyApk();
    expect(nativeCalls.where((c) => c == 'installApk').length, 1);
    expect(restarted.hasReadyDownload, isTrue);
  });

  test('stored files of other releases are swept on check', () async {
    final fake = happyTransfer();
    await File('${directory.path}/fkss-deadbeef0000.apk')
        .writeAsBytes(payload);
    final svc = service(transfer: fake);
    await svc.check();
    expect(await fake.storedFiles(),
        isNot(contains('fkss-deadbeef0000.apk')));
    expect(fake.discarded, contains('fkss-deadbeef0000.apk'));
  });
}
