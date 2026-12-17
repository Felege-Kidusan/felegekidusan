import 'dart:async';
import 'dart:io';

import 'package:background_downloader/background_downloader.dart' as bd;
import 'package:path_provider/path_provider.dart';

import 'update_transfer.dart';

/// [UpdateTransfer] backed by the `background_downloader` package (pinned
/// 9.5.9 in pubspec): a WorkManager-driven transfer that keeps running when
/// the app is backgrounded, retries with backoff on network drops, and
/// resumes with `Range: bytes=N-` + If-Range against the server instead of
/// restarting from zero.
///
/// Storage: `<applicationSupport>/updates/<filename>` — the directory the
/// Android FileProvider now exposes, so the file survives cache sweeps and
/// an interrupted install never triggers a re-download.
class BackgroundUpdateTransfer implements UpdateTransfer {
  BackgroundUpdateTransfer._();

  static final BackgroundUpdateTransfer instance = BackgroundUpdateTransfer._();

  static const _group = 'fkss_update';
  static const _storeDir = 'updates';

  bool _started = false;

  /// Starts task tracking once per process and reschedules work that was
  /// killed with the app (swipe-away, reboot), so an interrupted download
  /// continues when the phone comes back. The guard makes repeated calls
  /// cheap — AppUpdateService invokes it on every check.
  Future<void> ensureStarted() async {
    if (_started) return;
    await bd.FileDownloader().start(doTrackTasks: true);
    _started = true;
  }

  @override
  Future<String> storePath({required String filename}) async {
    final support = await getApplicationSupportDirectory();
    return '${support.path}/$_storeDir/$filename';
  }

  @override
  Future<UpdateTransferResult> download({
    required String taskId,
    required String url,
    required String filename,
    required String releaseKey,
    required bool Function() shouldAbort,
    void Function(int received, int total)? onProgress,
  }) async {
    await ensureStarted();
    final task = bd.DownloadTask(
      taskId: taskId,
      url: url,
      filename: filename,
      directory: _storeDir,
      baseDirectory: bd.BaseDirectory.applicationSupport,
      group: _group,
      updates: bd.Updates.statusAndProgress,
      requiresWiFi: false,
      retries: 5,
      allowPause: true,
      metaData: releaseKey,
    );

    var expectedSize = 0;
    var aborted = shouldAbort();

    // Byte-level progress and abort polling live on the updates stream;
    // the download() future below resolves on the task's final status.
    final sub = bd.FileDownloader().updates.listen((update) {
      if (update.task.taskId != taskId) return;
      if (update is bd.TaskProgressUpdate &&
          update.progress > 0 &&
          update.progress <= 1 &&
          update.hasExpectedFileSize &&
          update.expectedFileSize > 0) {
        expectedSize = update.expectedFileSize;
        onProgress?.call((update.progress * expectedSize).round(),
            expectedSize);
      }
      if (!aborted && shouldAbort()) {
        aborted = true;
        unawaited(bd.FileDownloader().cancelTaskWithId(taskId));
      }
    });

    try {
      final status = await bd.FileDownloader().download(
        task,
        onStatus: (_) {
          if (!aborted && shouldAbort()) {
            aborted = true;
            unawaited(bd.FileDownloader().cancelTaskWithId(taskId));
          }
        },
        onProgress: (fraction) {
          if (expectedSize > 0 && fraction > 0 && fraction <= 1) {
            onProgress
                ?.call((fraction * expectedSize).round(), expectedSize);
          }
        },
      );
      // The release moved on while bytes were in flight: surface it as a
      // failure — AppUpdateService discards the partial on identity loss.
      if (aborted || shouldAbort()) {
        throw const UpdateTransferException(
            'A different release is now available. Download the latest update.');
      }
      switch (status.status) {
        case bd.TaskStatus.complete:
          return UpdateTransferResult(
              servedSha256: _headerSha(status.responseHeaders));
        case bd.TaskStatus.notFound:
          throw const UpdateTransferException(
              'The update could not be downloaded. Try again later.');
        default:
          // failed / exhausted retries / paused / canceled — the partial
          // stays on disk (see UpdateTransfer contract), so the next
          // attempt resumes instead of restarting.
          throw const UpdateTransferException(
              'Connection interrupted. Check your connection and download again.');
      }
    } finally {
      await sub.cancel();
    }
  }

  /// Header names arrive lowercased from the package; be case-insensitive
  /// anyway. Returns the trimmed, lowercased digest or null.
  static String? _headerSha(Map<String, String>? headers) {
    if (headers == null) return null;
    for (final entry in headers.entries) {
      if (entry.key.toLowerCase() == 'x-app-sha256') {
        return entry.value.trim().toLowerCase();
      }
    }
    return null;
  }

  @override
  Future<void> discard({required String taskId, required String filename}) async {
    final path = await storePath(filename: filename);
    final file = File(path);
    try {
      if (await file.exists()) await file.delete();
    } catch (_) {
      // A leftover file can never become installable (the service only
      // promotes verified files), so a failed delete is not fatal.
    }
  }

  @override
  Future<void> discardStale({
    required String keepTaskId,
    required String keepFilename,
  }) async {
    // Other releases' tracked tasks (same group, different release id).
    try {
      final tasks = await bd.FileDownloader().allTasks(group: _group);
      for (final task in tasks) {
        if (task.taskId != keepTaskId) {
          unawaited(bd.FileDownloader().cancelTaskWithId(task.taskId));
        }
      }
    } catch (_) {
      // Task bookkeeping is best-effort; files below are authoritative.
    }
    // Other releases' stored files: only our `fkss-*.<slug>.apk` names.
    try {
      final support = await getApplicationSupportDirectory();
      final dir = Directory('${support.path}/$_storeDir');
      if (!await dir.exists()) return;
      await for (final entity in dir.list()) {
        if (entity is! File) continue;
        final name = entity.uri.pathSegments.last;
        if (name.startsWith('fkss-') &&
            name.endsWith('.apk') &&
            name != keepFilename) {
          try {
            await entity.delete();
          } catch (_) {}
        }
      }
    } catch (_) {
      // Stale files are never installable without matching the current
      // release key, so a failed sweep only wastes disk.
    }
  }
}
