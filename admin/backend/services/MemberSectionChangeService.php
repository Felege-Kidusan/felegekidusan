<?php
declare(strict_types=1);

namespace App\Services;

require_once __DIR__ . '/MemberCategory.php';
require_once __DIR__ . '/IdentityCodeService.php';
require_once __DIR__ . '/PositionSyncService.php';
require_once __DIR__ . '/MemberSectionPeriodService.php';

/**
 * ════════════════════════════════════════════════════════════════
 * The ONE place a member's section changes.
 *
 * A section change is not a single column write. It has four
 * consequences, and doing only the first is what this codebase got
 * wrong before:
 *
 *   1. STATE      members.current_section / age_group
 *   2. HISTORY    close the open member_section_periods row, open a new
 *                 one — so past attendance stays with the old section and
 *                 future attendance accrues to the new one
 *   3. IDENTITY   a student's code letter must follow the section
 *                 (A ⇄ B ⇄ C). Staff/prefix codes are left alone: their
 *                 letter encodes position, not section.
 *   4. ARTEFACTS  the QR payload embeds the code, so the tile must be
 *                 regenerated or a printed card scans to a dead code.
 *
 * Must be called inside the caller's transaction.
 * ════════════════════════════════════════════════════════════════
 */
final class MemberSectionChangeService
{
    /**
     * Apply a section change to one member.
     *
     * @param string      $toSection  canonical Amharic section name, or '' / '—' to unassign
     * @param string|null $effectiveFrom Y-m-d; defaults to today
     * @return array{
     *   ok:bool,
     *   old_section:string,
     *   new_section:string,
     *   code_before:?string,
     *   code_after:?string,
     *   code_changed:bool,
     *   qr_regenerated:bool,
     *   period_written:bool,
     *   message:string
     * }
     */
    public static function apply(
        \mysqli $conn,
        int $memberId,
        string $toSection,
        ?string $effectiveFrom,
        int $actorId,
        string $source = 'manual',
        ?string $reason = null
    ): array {
        $result = [
            'ok' => false, 'old_section' => '', 'new_section' => '',
            'code_before' => null, 'code_after' => null, 'code_changed' => false,
            'qr_regenerated' => false, 'period_written' => false, 'message' => '',
        ];
        if ($memberId <= 0) {
            $result['message'] = 'Invalid member.';
            return $result;
        }

        // ── pre-image ─────────────────────────────────────────
        $stmt = $conn->prepare(
            'SELECT id, member_code, full_name_am, current_section, age_group, member_type, is_teacher
             FROM members WHERE id = ? AND status = \'active\' LIMIT 1'
        );
        if (!$stmt) {
            $result['message'] = 'Could not read the member.';
            return $result;
        }
        $stmt->bind_param('i', $memberId);
        $stmt->execute();
        $row = $stmt->get_result()->fetch_assoc();
        $stmt->close();
        if (!$row) {
            $result['message'] = 'Member not found or not active.';
            return $result;
        }

        $oldSection = MemberCategory::canonicalizeSection(
            (string)($row['current_section'] ?? ''),
            (string)($row['age_group'] ?? '')
        );
        $result['old_section'] = $oldSection;
        $result['code_before'] = $row['member_code'] !== null ? (string)$row['member_code'] : null;

        $unassign = ($toSection === '' || $toSection === '—');
        $newSection = $unassign ? '' : (MemberCategory::normalizeSectionAm($toSection) ?? '');
        $newGroup = $unassign ? null : MemberCategory::ageGroupForSectionAm($newSection);

        if (!$unassign && ($newSection === '' || $newGroup === null)) {
            $result['message'] = 'That is not a valid section.';
            return $result;
        }
        $result['new_section'] = $unassign ? '—' : $newSection;

        $when = $effectiveFrom !== null && preg_match('/^\d{4}-\d{2}-\d{2}$/', $effectiveFrom)
            ? $effectiveFrom
            : MemberSectionPeriodService::today();

        // ── 1. state ──────────────────────────────────────────
        // NULL, never '' — age_group is an ENUM (see MezmurSectionService).
        $secVal = $unassign ? null : $newSection;
        $grpVal = $unassign ? null : $newGroup;
        $upd = $conn->prepare('UPDATE members SET current_section = ?, age_group = ? WHERE id = ?');
        if (!$upd) {
            $result['message'] = 'Could not prepare the update.';
            return $result;
        }
        $upd->bind_param('ssi', $secVal, $grpVal, $memberId);
        $ok = $upd->execute();
        $upd->close();
        if (!$ok) {
            $result['message'] = 'Could not save the new section.';
            return $result;
        }

        // ── 2. history ────────────────────────────────────────
        $result['period_written'] = MemberSectionPeriodService::openPeriod(
            $conn, $memberId, $unassign ? '' : $newSection, $newGroup,
            $when, $actorId > 0 ? $actorId : null, $source, $reason
        );

        // ── 3. identity ───────────────────────────────────────
        if (!$unassign) {
            $identity = self::rederiveCodeIfStudent($conn, $memberId, $row, $newGroup, $actorId);
            $result['code_after'] = $identity['code'];
            $result['code_changed'] = $identity['changed'];
            if ($identity['changed'] && $identity['code'] !== null) {
                // ── 4. artefacts ──────────────────────────────────
                $result['qr_regenerated'] = self::regenerateQrQuietly($conn, $memberId);
            }
        } else {
            $result['code_after'] = $result['code_before'];
        }

        $result['ok'] = true;
        $result['message'] = $unassign
            ? 'Member unassigned.'
            : 'Member moved to ' . $newSection . '.';
        return $result;
    }

    /**
     * Re-derive a STUDENT's code letter from their new age group.
     *
     * Staff members are skipped: their prefix encodes held positions, not
     * the section, and PositionSyncService owns that recompute. A student
     * detected as holding a staff position is treated as staff, so the two
     * writers can never fight each other.
     *
     * The old code is preserved in `legacy_member_code` and in
     * `member_code_migrations` — the same contract PositionSyncService and
     * IdentityMigrationService already use, so every existing reader of the
     * code history keeps working.
     *
     * @return array{code:?string,changed:bool}
     */
    private static function rederiveCodeIfStudent(
        \mysqli $conn,
        int $memberId,
        array $row,
        ?string $newGroup,
        int $actorId
    ): array {
        $current = $row['member_code'] !== null ? (string)$row['member_code'] : '';
        $noop = ['code' => $current !== '' ? $current : null, 'changed' => false];

        $letter = MemberCategory::letterFor($newGroup);
        if ($letter === null) {
            return $noop;
        }

        // Does this person hold a staff position? Then the code is theirs
        // to own, not ours. resolveStaffSegments() returns null for
        // members with no positions, which is the common student case.
        try {
            $segments = IdentityCodeService::resolveStaffSegments($conn, $memberId);
        } catch (\Throwable $error) {
            $segments = null;
        }
        if ($segments !== null && $segments !== []) {
            return $noop;
        }

        // Already the right letter? Nothing to do — this is the hot path
        // during a 300-member batch, and re-allocating would burn a new
        // random tail for no reason.
        $parsed = IdentityCodeService::parse($current);
        if (is_array($parsed) && ($parsed['kind'] ?? '') === 'student'
            && strtoupper((string)($parsed['letter'] ?? '')) === $letter) {
            return $noop;
        }

        try {
            $newCode = IdentityCodeService::allocateStudent($conn, $letter);
        } catch (\Throwable $error) {
            error_log('section code re-derive failed for member #' . $memberId . ': ' . $error->getMessage());
            return $noop;
        }

        $upd = $conn->prepare('UPDATE members SET legacy_member_code = ?, member_code = ? WHERE id = ?');
        if (!$upd) {
            return $noop;
        }
        $legacy = $current !== '' ? $current : null;
        $upd->bind_param('ssi', $legacy, $newCode, $memberId);
        $executed = $upd->execute();
        $upd->close();
        if (!$executed) {
            return $noop;
        }

        if ($current !== '') {
            $log = $conn->prepare(
                'INSERT INTO member_code_migrations (member_id, old_code, new_code, reason)
                 VALUES (?, ?, ?, ?)
                 ON DUPLICATE KEY UPDATE old_code = VALUES(old_code),
                                         new_code = VALUES(new_code),
                                         reason   = VALUES(reason)'
            );
            if ($log) {
                $reason = 'section_change';
                $log->bind_param('isss', $memberId, $current, $newCode, $reason);
                $log->execute();
                $log->close();
            }
        }

        return ['code' => $newCode, 'changed' => true];
    }

    private static function regenerateQrQuietly(\mysqli $conn, int $memberId): bool
    {
        try {
            if (method_exists(IdentityCodeService::class, 'regenerateQr')) {
                return (bool)IdentityCodeService::regenerateQr($conn, $memberId);
            }
        } catch (\Throwable $error) {
            error_log('QR regeneration after section change failed for #' . $memberId . ': ' . $error->getMessage());
        }
        return false;
    }

    /**
     * Preview what a batch move would do to codes, without writing.
     * Used by the roster UI to show "18 members will be re-coded" before
     * the operator commits.
     *
     * @param list<int> $memberIds
     * @return array{would_recoded:int,already_correct:int,staff_skipped:int,unassigned_skipped:int}
     */
    public static function previewCodeImpact(\mysqli $conn, array $memberIds, string $toSection): array
    {
        $out = ['would_recoded' => 0, 'already_correct' => 0, 'staff_skipped' => 0, 'unassigned_skipped' => 0];
        $ids = [];
        foreach ($memberIds as $id) {
            $id = (int)$id;
            if ($id > 0) {
                $ids[$id] = $id;
            }
        }
        if ($ids === [] || $toSection === '' || $toSection === '—') {
            return $out;
        }
        $group = MemberCategory::ageGroupForSectionAm(
            MemberCategory::normalizeSectionAm($toSection) ?? ''
        );
        $letter = MemberCategory::letterFor($group);
        if ($letter === null) {
            return $out;
        }
        $ids = array_values($ids);
        $ph = implode(',', array_fill(0, count($ids), '?'));
        $stmt = $conn->prepare(
            "SELECT id, member_code FROM members WHERE id IN ($ph) AND status = 'active'"
        );
        if (!$stmt) {
            return $out;
        }
        $types = str_repeat('i', count($ids));
        $stmt->bind_param($types, ...$ids);
        $stmt->execute();
        $res = $stmt->get_result();
        while ($r = $res->fetch_assoc()) {
            $code = (string)($r['member_code'] ?? '');
            $parsed = IdentityCodeService::parse($code);
            if (!is_array($parsed)) {
                $out['unassigned_skipped']++;
                continue;
            }
            if (($parsed['kind'] ?? '') !== 'student') {
                $out['staff_skipped']++;
                continue;
            }
            if (strtoupper((string)($parsed['letter'] ?? '')) === $letter) {
                $out['already_correct']++;
            } else {
                $out['would_recoded']++;
            }
        }
        $stmt->close();
        return $out;
    }
}
