import 'dart:io';

import 'package:fkss_app/services/update_transfer.dart';

/// Arguments handed to a scripted download in [FakeUpdateTransfer.onDownload].
class FakeDownloadContext {
  FakeDownloadContext({
    required this.fake,
    required this.taskId,
    required this.url,
    required this.filename,
    required this.releaseKey,
    required this.shouldAbort,
    required this.onProgress,
  });

  final FakeUpdateTransfer fake;
  final String taskId;
  final String url;
  final String filename;
  final String releaseKey;
  final bool Function() shouldAbort;
  final void Function(int received, int total)? onProgress;
}

/// Scripted [UpdateTransfer] for tests: plain file I/O into a temp
/// directory, no package involved. Default behavior writes [payload] and
/// reports [servedSha256]; tests replace [onDownload] to simulate
/// interruptions, slow links, or a release changing mid-transfer.
class FakeUpdateTransfer implements UpdateTransfer {
  FakeUpdateTransfer(this.root, {this.payload = const [], this.servedSha256});

  final Directory root;
  final List<int> payload;
  final String? servedSha256;

  /// Replacement script for a download call (counted via [downloadCalls]).
  Future<UpdateTransferResult> Function(FakeDownloadContext ctx)? onDownload;

  int downloadCalls = 0;
  final List<String> discarded = <String>[];
  String? lastTaskId;
  String? lastUrl;
  String? lastFilename;

  @override
  Future<String> storePath({required String filename}) async =>
      '${root.path}/$filename';

  @override
  Future<void> ensureStarted() async {}

  @override
  Future<UpdateTransferResult> download({
    required String taskId,
    required String url,
    required String filename,
    required String releaseKey,
    required bool Function() shouldAbort,
    void Function(int received, int total)? onProgress,
  }) async {
    downloadCalls++;
    lastTaskId = taskId;
    lastUrl = url;
    lastFilename = filename;
    final ctx = FakeDownloadContext(
      fake: this,
      taskId: taskId,
      url: url,
      filename: filename,
      releaseKey: releaseKey,
      shouldAbort: shouldAbort,
      onProgress: onProgress,
    );
    if (onDownload != null) return onDownload!(ctx);
    final file = File(await storePath(filename: filename));
    await file.writeAsBytes(payload, flush: true);
    onProgress?.call(payload.length, payload.length);
    if (shouldAbort()) {
      throw StateError('aborted by release change');
    }
    return UpdateTransferResult(servedSha256: servedSha256);
  }

  @override
  Future<void> discard({
    required String taskId,
    required String filename,
  }) async {
    discarded.add(filename);
    final file = File(await storePath(filename: filename));
    if (await file.exists()) await file.delete();
  }

  @override
  Future<void> discardStale({
    required String keepTaskId,
    required String keepFilename,
  }) async {
    if (!await root.exists()) return;
    await for (final entity in root.list()) {
      if (entity is! File) continue;
      final name = entity.uri.pathSegments.last;
      if (name.startsWith('fkss-') &&
          name.endsWith('.apk') &&
          name != keepFilename) {
        discarded.add(name);
        await entity.delete();
      }
    }
  }

  /// Filenames currently stored (sorted for stable assertions).
  Future<List<String>> storedFiles() async {
    if (!await root.exists()) return <String>[];
    final names = <String>[];
    await for (final entity in root.list()) {
      if (entity is File) names.add(entity.uri.pathSegments.last);
    }
    return names..sort();
  }
}
