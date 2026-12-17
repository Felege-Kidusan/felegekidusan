/// Transport for the P65 update download, behind `AppUpdateService`.
///
/// The production implementation (`background_update_transfer.dart`) runs
/// the WorkManager-backed `background_downloader` package: the transfer
/// survives backgrounding, connection loss and device reboot, and resumes
/// from the last byte against the server's Range/ETag contract instead of
/// restarting from zero. Tests inject a plain temp-directory fake.
///
/// Contract for implementations:
///  * [download] resolves only when the transfer has fully completed.
///  * On failure, any partial file already written MUST be left on disk —
///    the service keeps it so the next attempt can resume (R3). The service
///    itself discards files after a release change or a corrupt-complete
///    verification, so implementations never delete on error.
///  * [shouldAbort] is polled while transferring; when it turns true the
///    implementation should cancel its work and throw (the service then
///    discards the partial).
abstract class UpdateTransfer {
  /// Absolute path of the store file for [filename]. Never creates the
  /// file or its directory by itself.
  Future<String> storePath({required String filename});

  /// Starts package bookkeeping (idempotent, safe on every check): task
  /// tracking plus rescheduling of work killed with the process, so an
  /// interrupted download continues after the phone comes back.
  Future<void> ensureStarted();

  /// Runs one download of [url] to completion as [taskId]/[filename].
  /// [releaseKey] identifies the release the bytes belong to; [onProgress]
  /// reports `(received, total)` bytes as they arrive.
  Future<UpdateTransferResult> download({
    required String taskId,
    required String url,
    required String filename,
    required String releaseKey,
    required bool Function() shouldAbort,
    void Function(int received, int total)? onProgress,
  });

  /// Deletes the stored file for [taskId]/[filename], if present. Used by
  /// the service after a release change or a corrupt complete file.
  Future<void> discard({required String taskId, required String filename});

  /// Removes every stale `fkss-*` update artifact except the current
  /// release's [keepTaskId]/[keepFilename] (older releases' files, and
  /// their tracked background tasks).
  Future<void> discardStale({
    required String keepTaskId,
    required String keepFilename,
  });
}

/// Outcome of a completed [UpdateTransfer.download].
class UpdateTransferResult {
  const UpdateTransferResult({this.servedSha256});

  /// `x-app-sha256` reported by the server for the representation it
  /// actually served — when the transport saw response headers. Null when
  /// it did not (the service then falls back to the release metadata).
  final String? servedSha256;
}

/// Failure raised by an implementation with an already user-facing message
/// (AppUpdateService surfaces it untouched).
class UpdateTransferException implements Exception {
  const UpdateTransferException(this.message);
  final String message;
  @override
  String toString() => message;
}
