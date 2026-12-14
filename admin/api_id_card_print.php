<?php
/**
 * ID Card Printing API — super_admin / school_admin / hr_dept
 * (docs/ID_CARD_PRINT_SYSTEM_PLAN.md §5).
 *
 * Actions
 *   GET  stats         KPIs + chart series + recent jobs (Analytics tab)
 *   GET  sheet_layout  IdCardPrintSheet::layout() JSON (geometry contract)
 *   GET  members       Print-tab list (PaginatedList-compatible shape)
 *   POST render_batch  ≤50 ids → front/back HTML fragments (local paths)
 *   POST mark_printed  ≤150 ids → id_card_printed_at + job + manifest rows
 *
 * Security posture mirrors api_id_card_designs.php: session auth +
 * role re-check (same three roles as view_id_card / generate_id_card),
 * CSRF on every POST, prepared statements only, bounded ids, audit
 * logging on the mutation, DomainException → 422 / Throwable → 500
 * with $safeMessage.
 */
header('Content-Type: application/json; charset=utf-8');
require_once __DIR__ . '/config.php';
require_once __DIR__ . '/backend/services/SecurityAuditService.php';
require_once __DIR__ . '/backend/services/IdCardDesignService.php';
require_once __DIR__ . '/backend/services/IdCardPrintSheet.php';
require_once __DIR__ . '/backend/services/MemberDirectoryService.php';
require_once __DIR__ . '/backend/services/MemberCategory.php';
require_once __DIR__ . '/id_cards/render_card_fragments.php';

use App\Services\IdCardDesignService;
use App\Services\IdCardPrintSheet;
use App\Services\MemberCategory;
use App\Services\MemberDirectoryService;
use App\Services\SecurityAuditService;

/* ── Auth: session + the ID-card roles (ROLE_MAP parity) ──────────── */
if (empty($_SESSION['admin_id'])) {
    http_response_code(401);
    echo json_encode(['status' => 'error', 'message' => 'Unauthorized'], JSON_UNESCAPED_UNICODE);
    exit;
}
$userRole = (string)($_SESSION['admin_role'] ?? '');
if (!in_array($userRole, ['super_admin', 'school_admin', 'hr_dept'], true)) {
    http_response_code(403);
    echo json_encode(
        ['status' => 'error', 'message' => 'Access denied — only Super Admin, School Admin and HR can print ID cards.'],
        JSON_UNESCAPED_UNICODE
    );
    exit;
}

$rawAction = $_REQUEST['action'] ?? '';
$action = is_scalar($rawAction) ? (string)$rawAction : '';
if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST') {
    if (!validateCsrf($_POST['csrf_token'] ?? '')) {
        http_response_code(403);
        echo json_encode(['status' => 'error', 'message' => 'Security token expired. Please refresh.']);
        exit;
    }
}

/** @return array<int,int> validated, unique, order-preserving ids */
function idcp_ids(mixed $raw, int $max): array
{
    if (!is_array($raw)) {
        throw new DomainException('No members selected.');
    }
    $ids = [];
    foreach ($raw as $one) {
        $id = filter_var($one, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
        if ($id === false) {
            throw new DomainException('Invalid member selection.');
        }
        $ids[(int)$id] = (int)$id;
    }
    $ids = array_values($ids);
    if ($ids === []) {
        throw new DomainException('No members selected.');
    }
    if (count($ids) > $max) {
        throw new DomainException('Too many members in one request (max ' . $max . ').');
    }
    return $ids;
}

/** Full eligible+generated member rows for ids, REQUEST ORDER preserved. */
function idcp_printable_members(\mysqli $conn, array $ids): array
{
    $placeholders = implode(',', array_fill(0, count($ids), '?'));
    $stmt = $conn->prepare(
        "SELECT * FROM members
          WHERE id IN ($placeholders)
            AND status = 'active'
            AND id_card_status = 'generated'
            AND " . MemberDirectoryService::idCardEligibilitySql()
    );
    if (!$stmt) {
        throw new RuntimeException('Could not load members for printing.');
    }
    $stmt->bind_param(str_repeat('i', count($ids)), ...$ids);
    $stmt->execute();
    $rows = $stmt->get_result()->fetch_all(MYSQLI_ASSOC);
    $stmt->close();

    $byId = [];
    foreach ($rows as $row) {
        $byId[(int)$row['id']] = $row;
    }
    $ordered = [];
    foreach ($ids as $id) {
        if (isset($byId[$id])) {
            $ordered[] = $byId[$id];
        }
    }
    if (count($ordered) !== count($ids)) {
        $found = array_map(static fn (array $r): int => (int)$r['id'], $ordered);
        $missing = array_values(array_diff($ids, $found));
        throw new DomainException(
            'These members are no longer printable (card not generated or member changed): #' . implode(', #', $missing)
        );
    }
    return $ordered;
}

try {
    switch ($action) {

        /* ── Geometry contract (the Print tab embeds this at render) ── */
        case 'sheet_layout':
            $bleed = (float)($_GET['bleed'] ?? IdCardPrintSheet::BLEED_DEFAULT);
            echo json_encode(
                ['status' => 'success', 'layout' => IdCardPrintSheet::layout($bleed)],
                JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES
            );
            break;

        /* ── Print-tab member list (PaginatedList-compatible) ──────── */
        case 'members':
            $q = trim((string)($_GET['q'] ?? ''));
            $printStatus = (string)($_GET['print_status'] ?? '');      // ''|'pending'|'printed'
            $cardStatus = (string)($_GET['card_status'] ?? 'generated'); // 'generated'|'all'
            $page = max(1, (int)($_GET['page'] ?? 1));
            $limit = min(200, max(1, (int)($_GET['limit'] ?? 50)));
            $includeTotal = (string)($_GET['include_total'] ?? '1') !== '0';

            $where = ["`status` = 'active'", MemberDirectoryService::idCardEligibilitySql()];
            $params = [];
            $types = '';
            if ($cardStatus !== 'all') {
                $where[] = "`id_card_status` = 'generated'";
            }
            if ($printStatus === 'printed') {
                $where[] = '`id_card_printed_at` IS NOT NULL';
            } elseif ($printStatus === 'pending') {
                $where[] = '`id_card_printed_at` IS NULL';
            }
            if ($q !== '') {
                $where[] = '(`student_name` LIKE ? OR `father_name` LIKE ? OR `member_code` LIKE ?)';
                $like = '%' . $q . '%';
                $params[] = $like;
                $params[] = $like;
                $params[] = $like;
                $types .= 'sss';
            }
            $whereSql = implode(' AND ', $where);

            $total = null;
            $pages = null;
            if ($includeTotal) {
                $countStmt = $conn->prepare("SELECT COUNT(*) AS c FROM members WHERE $whereSql");
                if (!$countStmt) {
                    throw new RuntimeException('Could not count print members.');
                }
                if ($types !== '') {
                    $countStmt->bind_param($types, ...$params);
                }
                $countStmt->execute();
                $total = (int)($countStmt->get_result()->fetch_assoc()['c'] ?? 0);
                $countStmt->close();
                $pages = max(1, (int)ceil($total / $limit));
                $page = min($page, $pages);
            }

            $offset = ($page - 1) * $limit;
            $sql = "SELECT id, member_code, student_name, father_name, registration_type, member_type,
                           id_card_status, id_card_generated_at, id_card_printed_at
                      FROM members WHERE $whereSql
                     ORDER BY student_name ASC, id ASC
                     LIMIT $limit OFFSET $offset";
            $stmt = $conn->prepare($sql);
            if (!$stmt) {
                throw new RuntimeException('Could not list print members.');
            }
            if ($types !== '') {
                $stmt->bind_param($types, ...$params);
            }
            $stmt->execute();
            $members = $stmt->get_result()->fetch_all(MYSQLI_ASSOC);
            $stmt->close();

            echo json_encode(
                [
                    'status' => 'success',
                    'members' => $members,
                    'total' => $total,
                    'page' => $page,
                    'pages' => $pages,
                    'limit' => $limit,
                ],
                JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES
            );
            break;

        /* ── Analytics: KPIs + charts + recent jobs ────────────────── */
        case 'stats':
            $readiness = IdCardDesignService::readiness($conn);
            $eligSql = "(`status` = 'active' AND " . MemberDirectoryService::idCardEligibilitySql() . ")";

            $eligible = 0;
            $generated = 0;
            $printed = 0;
            $expired = 0;
            $r = $conn->query("SELECT
                    COUNT(*) AS eligible,
                    SUM(CASE WHEN id_card_status = 'generated' THEN 1 ELSE 0 END) AS generated,
                    SUM(CASE WHEN id_card_status = 'generated' AND id_card_printed_at IS NOT NULL THEN 1 ELSE 0 END) AS printed,
                    SUM(CASE WHEN id_card_status = 'generated'
                              AND DATE_ADD(id_card_generated_at, INTERVAL 4 YEAR) < NOW()
                             THEN 1 ELSE 0 END) AS expired
                  FROM members WHERE $eligSql");
            if ($r) {
                $row = $r->fetch_assoc() ?: [];
                $eligible = (int)($row['eligible'] ?? 0);
                $generated = (int)($row['generated'] ?? 0);
                $printed = (int)($row['printed'] ?? 0);
                $expired = (int)($row['expired'] ?? 0);
                $r->free();
            }

            /* Per-design distribution — 3 queries, then the PURE
             * IdCardPrintSheet::distribute (precedence pinned by tests). */
            $designCounts = [];
            $designLabels = [];
            $membersForDistribution = [];
            $memberPositions = [];
            $positionRules = [];
            $categoryRules = [];
            $honoraryDesignId = null;
            $defaultDesignId = null;

            $designs = $conn->query(
                'SELECT id, label_en, label_am, is_default, is_active FROM id_card_designs ORDER BY sort_order ASC, id ASC'
            );
            $activeDesigns = [];
            if ($designs) {
                while ($d = $designs->fetch_assoc()) {
                    $label = trim((string)($d['label_en'] ?? '')) !== ''
                        ? (string)$d['label_en']
                        : (string)($d['label_am'] ?? '');
                    $designLabels[(int)$d['id']] = $label;
                    if ((int)$d['is_active'] === 1) {
                        $activeDesigns[(int)$d['id']] = true;
                        if ((int)$d['is_default'] === 1 && $defaultDesignId === null) {
                            $defaultDesignId = (int)$d['id'];
                        }
                    }
                }
                $designs->free();
            }

            $mRes = $conn->query(
                "SELECT id, member_type, age_group FROM members WHERE $eligSql"
            );
            if ($mRes) {
                while ($m = $mRes->fetch_assoc()) {
                    $membersForDistribution[] = [
                        'id' => (int)$m['id'],
                        'member_type' => (string)$m['member_type'],
                        'age_group' => (string)$m['age_group'],
                        'category_letter' => MemberCategory::letterFor((string)$m['age_group']) ?? '',
                    ];
                }
                $mRes->free();
            }

            $pRes = $conn->query('SELECT member_id, position_id FROM member_staff_positions');
            if ($pRes) {
                while ($p = $pRes->fetch_assoc()) {
                    $memberPositions[(int)$p['member_id']][] = (int)$p['position_id'];
                }
                $pRes->free();
            }

            $rRes = $conn->query(
                'SELECT id, rule_type, position_id, category_letter, design_id
                   FROM id_card_design_rules ORDER BY id ASC'
            );
            if ($rRes) {
                while ($rule = $rRes->fetch_assoc()) {
                    $designId = (int)$rule['design_id'];
                    if (!isset($activeDesigns[$designId])) {
                        continue; // resolve() only considers active designs
                    }
                    if ($rule['rule_type'] === 'position') {
                        $positionRules[] = [
                            'rule_id' => (int)$rule['id'],
                            'position_id' => (int)$rule['position_id'],
                            'design_id' => $designId,
                        ];
                    } elseif ($rule['rule_type'] === 'honorary' && $honoraryDesignId === null) {
                        $honoraryDesignId = $designId;
                    } elseif ($rule['rule_type'] === 'category' && $rule['category_letter'] !== null) {
                        $categoryRules[(string)$rule['category_letter']] = $designId;
                    }
                }
                $rRes->free();
            }

            $designCounts = IdCardPrintSheet::distribute(
                $membersForDistribution,
                $positionRules,
                $memberPositions,
                $honoraryDesignId,
                $categoryRules,
                $defaultDesignId
            );

            $designChart = ['labels' => [], 'values' => []];
            foreach ($designCounts as $designId => $count) {
                $designChart['labels'][] = $designId === 0
                    ? 'Unassigned'
                    : ($designLabels[$designId] ?? ('Design #' . $designId));
                $designChart['values'][] = (int)$count;
            }

            /* Print jobs per month (last 6 months, zero-filled). */
            $jobsByMonth = [];
            $jRes = $conn->query(
                "SELECT DATE_FORMAT(created_at, '%Y-%m') AS ym, COUNT(*) AS c
                   FROM id_card_print_jobs
                  WHERE created_at >= DATE_SUB(DATE_FORMAT(NOW(), '%Y-%m-01'), INTERVAL 5 MONTH)
                  GROUP BY ym ORDER BY ym ASC"
            );
            if ($jRes) {
                while ($j = $jRes->fetch_assoc()) {
                    $jobsByMonth[(string)$j['ym']] = (int)$j['c'];
                }
                $jRes->free();
            }
            $monthLabels = [];
            $monthValues = [];
            for ($i = 5; $i >= 0; $i--) {
                $ym = date('Y-m', strtotime(date('Y-m-01') . " -$i months"));
                $monthLabels[] = $ym;
                $monthValues[] = $jobsByMonth[$ym] ?? 0;
            }

            /* Recent 10 jobs with operator names (users table). */
            $recent = [];
            $recentRes = $conn->query(
                'SELECT j.id, j.member_count, j.sheet_count, j.bleed_mm, j.created_at,
                        u.full_name, u.username
                   FROM id_card_print_jobs j
                   LEFT JOIN users u ON u.id = j.printed_by
                  ORDER BY j.id DESC LIMIT 10'
            );
            if ($recentRes) {
                while ($job = $recentRes->fetch_assoc()) {
                    $operator = trim((string)($job['full_name'] ?? '')) !== ''
                        ? (string)$job['full_name']
                        : (string)($job['username'] ?? '');
                    $recent[] = [
                        'id' => (int)$job['id'],
                        'member_count' => (int)$job['member_count'],
                        'sheet_count' => (int)$job['sheet_count'],
                        'bleed_mm' => (float)$job['bleed_mm'],
                        'created_at' => (string)$job['created_at'],
                        'operator' => $operator !== '' ? $operator : '—',
                    ];
                }
                $recentRes->free();
            }

            echo json_encode(
                [
                    'status' => 'success',
                    'kpis' => [
                        'eligible' => $eligible,
                        'generated' => $generated,
                        'printed' => $printed,
                        'expired' => $expired,
                        'print_rate' => $generated > 0 ? (int)round($printed * 100 / $generated) : 0,
                        'designs_ready' => (bool)$readiness['ready'],
                        'designs_total' => (int)$readiness['total'],
                        'designs_with_front' => (int)$readiness['with_front'],
                        'designs_with_back' => (int)$readiness['with_back'],
                    ],
                    'charts' => [
                        'status_doughnut' => [
                            'labels' => ['Not generated', 'Generated · not printed', 'Printed'],
                            'values' => [
                                max(0, $eligible - $generated),
                                max(0, $generated - $printed),
                                $printed,
                            ],
                        ],
                        'designs' => $designChart,
                        'jobs_by_month' => ['labels' => $monthLabels, 'values' => $monthValues],
                    ],
                    'recent_jobs' => $recent,
                ],
                JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES
            );
            break;

        /* ── Batch render: front/back HTML fragments ───────────────── */
        case 'render_batch':
            if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
                http_response_code(405);
                header('Allow: POST');
                exit;
            }
            $ids = idcp_ids($_POST['ids'] ?? null, IdCardPrintSheet::MAX_RENDER_BATCH);

            $readiness = IdCardDesignService::readiness($conn);
            if (!$readiness['available'] || (int)$readiness['total'] === 0) {
                throw new DomainException(
                    'The ID card design system is being set up — upload the designs first (Super Admin → Branding → ID Card Designs).'
                );
            }
            if (!$readiness['ready']) {
                throw new DomainException(
                    'Printing blocked: artwork incomplete — '
                    . (int)$readiness['with_front'] . '/' . (int)$readiness['total'] . ' front, '
                    . (int)$readiness['with_back'] . '/' . (int)$readiness['total'] . ' back uploaded.'
                );
            }

            $members = idcp_printable_members($conn, $ids);
            $fragments = [];
            foreach ($members as $member) {
                $fragment = fkssIdCardFragments($conn, $member);
                $fragments[] = [
                    'id' => (int)$member['id'],
                    'member_code' => (string)($member['member_code'] ?? ''),
                    'ready' => $fragment['ready'],
                    'reason' => $fragment['reason'],
                    'front' => $fragment['front'],
                    'back' => $fragment['back'],
                ];
            }

            echo json_encode(
                [
                    'status' => 'success',
                    'fragments' => $fragments,
                    'readiness' => $readiness,
                ],
                JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES
            );
            break;

        /* ── Mark printed: stamped_at + job + sheet manifest ───────── */
        case 'mark_printed':
            if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
                http_response_code(405);
                header('Allow: POST');
                exit;
            }
            $ids = idcp_ids($_POST['ids'] ?? null, IdCardPrintSheet::MAX_MEMBERS_PER_JOB);
            $bleed = IdCardPrintSheet::bleed((float)($_POST['bleed'] ?? IdCardPrintSheet::BLEED_DEFAULT));
            $note = trim((string)($_POST['note'] ?? ''));
            if ($note !== '' && mb_strlen($note) > 255) {
                throw new DomainException('Note is too long (max 255 characters).');
            }

            $members = idcp_printable_members($conn, $ids);
            $memberCount = count($members);
            $sheetCount = IdCardPrintSheet::sheetCount($memberCount);
            $adminId = (int)($_SESSION['admin_id'] ?? 0);

            $conn->begin_transaction();
            try {
                $stamp = date('Y-m-d H:i:s');
                $update = $conn->prepare(
                    'UPDATE members SET id_card_printed_at = ? WHERE id = ?'
                );
                if (!$update) {
                    throw new RuntimeException('Could not update print status.');
                }
                foreach ($ids as $id) {
                    $update->bind_param('si', $stamp, $id);
                    $update->execute();
                }
                $update->close();

                $job = $conn->prepare(
                    'INSERT INTO id_card_print_jobs
                        (printed_by, member_count, sheet_count, bleed_mm, note, created_at)
                     VALUES (?, ?, ?, ?, ?, NOW())'
                );
                if (!$job) {
                    throw new RuntimeException('Could not record the print job.');
                }
                $job->bind_param('iiids', $adminId, $memberCount, $sheetCount, $bleed, $note);
                if (!$job->execute()) {
                    throw new RuntimeException('Could not record the print job.');
                }
                $jobId = (int)$conn->insert_id;
                $job->close();

                $manifest = $conn->prepare(
                    'INSERT INTO id_card_print_job_members (job_id, member_id, sheet_no, slot_row)
                     VALUES (?, ?, ?, ?)'
                );
                if (!$manifest) {
                    throw new RuntimeException('Could not record the sheet manifest.');
                }
                foreach ($ids as $index => $id) {
                    $sheetNo = IdCardPrintSheet::sheetNoForMember($index);
                    $slotRow = IdCardPrintSheet::slotRowForMember($index);
                    $manifest->bind_param('iiii', $jobId, $id, $sheetNo, $slotRow);
                    $manifest->execute();
                }
                $manifest->close();

                $conn->commit();
            } catch (\Throwable $jobError) {
                $conn->rollback();
                throw $jobError;
            }

            SecurityAuditService::record(
                $conn,
                'ID Card Print Job',
                ['member_count' => $memberCount, 'sheet_count' => $sheetCount, 'bleed_mm' => $bleed],
                'id_card_print_job',
                $jobId
            );

            echo json_encode(
                [
                    'status' => 'success',
                    'message' => $memberCount . ' member card(s) marked printed across ' . $sheetCount . ' sheet(s).',
                    'job' => [
                        'id' => $jobId,
                        'member_count' => $memberCount,
                        'sheet_count' => $sheetCount,
                        'bleed_mm' => $bleed,
                    ],
                ],
                JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES
            );
            break;

        default:
            echo json_encode(['status' => 'error', 'message' => 'Unknown action: ' . $action]);
    }
} catch (DomainException $error) {
    http_response_code(422);
    // DomainException messages are authored above and safe to surface
    // (same $safeMessage pattern as api_id_card_designs).
    $safeMessage = $error->getMessage();
    echo json_encode(['status' => 'error', 'message' => $safeMessage], JSON_UNESCAPED_UNICODE);
} catch (Throwable $error) {
    reportInternalError('ID Card Print API error: ' . $action, $error);
    echo json_encode(['status' => 'error', 'message' => 'Unable to complete the ID card print request.'], JSON_UNESCAPED_UNICODE);
}
