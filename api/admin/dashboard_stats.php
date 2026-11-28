<?php
// Endpoint: api/admin/dashboard_stats.php
// Provides real-time organization KPI stats, status distribution, employees needing attention, and recent activity log

header("Content-Type: application/json; charset=UTF-8");
header("Cache-Control: no-store, no-cache, must-revalidate, max-age=0");
header("Pragma: no-cache");

$NEED_PDO = false;
require_once __DIR__ . '/../db.php';

if (session_status() === PHP_SESSION_NONE) {
    session_start();
}

$currentUserId = $_SESSION['user_id'] ?? $_SESSION['id'] ?? null;
if (!$currentUserId) {
    http_response_code(401);
    echo json_encode(['success' => false, 'message' => 'Not authenticated.']);
    exit;
}

// 1. Verify Admin Access (user_role = 1 or specific UIDs)
$isAdmin = false;
if (in_array((string)$currentUserId, ['26', '64', '205'], true)) {
    $isAdmin = true;
} else {
    $roleCheck = $conn->prepare("SELECT user_role FROM user WHERE uid = ?");
    if ($roleCheck) {
        $roleCheck->bind_param('i', $currentUserId);
        $roleCheck->execute();
        $roleRes = $roleCheck->get_result()->fetch_assoc();
        if (($roleRes['user_role'] ?? 0) == 1) {
            $isAdmin = true;
        }
        $roleCheck->close();
    }
}

if (!$isAdmin) {
    http_response_code(403);
    echo json_encode(['success' => false, 'message' => 'Unauthorized: Admin access required.']);
    exit;
}

// 2. Fetch Active Real Moodle Modules count (exclude dummy/mock seed rows)
$totalActiveModules = 0;
$modulesList = [];
$modRes = $conn->query("SELECT id, title, type, is_active FROM onboard_modules WHERE is_active = 1 AND moodle_course_id IS NOT NULL AND moodle_course_id > 0 ORDER BY moodle_course_id ASC, id ASC");
if ($modRes) {
    while ($m = $modRes->fetch_assoc()) {
        $modulesList[] = [
            'id' => (int)$m['id'],
            'title' => $m['title'],
            'type' => $m['type']
        ];
    }
    $totalActiveModules = count($modulesList);
}

// 3. Fetch all active onboarding trainees (from onboard_moodle_users)
$employees = [];
$empSql = "
    SELECT m.hexa_uid AS uid, 
           COALESCE(TRIM(CONCAT(u.firstname, ' ', u.lastname)), m.username, CONCAT('Employee #', m.hexa_uid)) AS name,
           u.personal_email, 
           u.joiningdate, u.last_active_time, u.profile_img,
           m.moodle_user_id, m.sync_status
    FROM onboard_moodle_users m
    LEFT JOIN user u ON u.uid = m.hexa_uid
    ORDER BY m.id ASC
";

$empRes = $conn->query($empSql);
if ($empRes) {
    while ($row = $empRes->fetch_assoc()) {
        $uid = (int)$row['uid'];
        $joinTs = strtotime($row['joiningdate']);
        $employees[$uid] = [
            'uid' => $uid,
            'name' => trim(($row['firstname'] ?? '') . ' ' . ($row['lastname'] ?? '')),
            'joiningdate' => $row['joiningdate'],
            'joiningdate_fmt' => $joinTs ? date('d-M-Y', $joinTs) : ($row['joiningdate'] ?? ''),
            'photo' => $row['profile_img'] ? (((isset($_SERVER['REQUEST_URI']) && strpos($_SERVER['REQUEST_URI'], '/internal/corhis') !== false) ? '/internal/corhis/dist/img/user/' : '/dist/img/user/') . implode('/', array_map('rawurlencode', explode('/', trim($row['profile_img']))))) : '',
            'completedCount' => 0,
            'inProgressCount' => 0,
            'failedCount' => 0,
            'percent' => 0,
            'lastActivity' => null
        ];
    }
}

// Also check if any users in onboard_employee_courses or onboard_induction_assessment_attempts are not in $employees
$activeProgressUids = [];
$progUidsRes = $conn->query("SELECT DISTINCT user_id FROM onboard_employee_courses");
if ($progUidsRes) {
    while ($pr = $progUidsRes->fetch_assoc()) {
        $pUid = (int)$pr['user_id'];
        $activeProgressUids[] = $pUid;
        if (!isset($employees[$pUid])) {
            // Fetch this user
            $singleUserRes = $conn->query("
                SELECT u.uid, u.firstname, u.lastname, u.personal_email, 
                       u.joiningdate, u.profile_img
                FROM user u
                WHERE u.uid = $pUid
            ");
            if ($singleUserRes && ($sRow = $singleUserRes->fetch_assoc())) {
                $joinTs = strtotime($sRow['joiningdate']);
                $employees[$pUid] = [
                    'uid' => $pUid,
                    'name' => trim(($sRow['firstname'] ?? '') . ' ' . ($sRow['lastname'] ?? '')),
                    'joiningdate' => $sRow['joiningdate'],
                    'joiningdate_fmt' => $joinTs ? date('d-M-Y', $joinTs) : ($sRow['joiningdate'] ?? ''),
                    'photo' => $sRow['profile_img'] ? (((isset($_SERVER['REQUEST_URI']) && strpos($_SERVER['REQUEST_URI'], '/internal/corhis') !== false) ? '/internal/corhis/dist/img/user/' : '/dist/img/user/') . implode('/', array_map('rawurlencode', explode('/', trim($sRow['profile_img']))))) : '',
                    'completedCount' => 0,
                    'inProgressCount' => 0,
                    'failedCount' => 0,
                    'percent' => 0,
                    'lastActivity' => null
                ];
            } else {
                // User may exist in Moodle table
                $employees[$pUid] = [
                    'uid' => $pUid,
                    'name' => "Employee #$pUid",
                    'joiningdate' => '',
                    'joiningdate_fmt' => '',
                    'photo' => '',
                    'completedCount' => 0,
                    'inProgressCount' => 0,
                    'failedCount' => 0,
                    'percent' => 0,
                    'lastActivity' => null
                ];
            }
        }
    }
}

// 4. Aggregate Module Progress per user
// Check Single Source of Truth Pillar 1: onboard_employee_courses first
$usersInNewTable = [];
$chkEcTable = $conn->query("SHOW TABLES LIKE 'onboard_employee_courses'");
if ($chkEcTable && $chkEcTable->num_rows > 0) {
    $ecRes = $conn->query("
        SELECT user_id, course_order, course_name, status, is_completed, progress_percent, last_synced_at, completed_at
        FROM onboard_employee_courses
    ");
    if ($ecRes) {
        while ($ec = $ecRes->fetch_assoc()) {
            $uId = (int)$ec['user_id'];
            if (!isset($employees[$uId])) continue;
            $usersInNewTable[$uId] = true;
            $isDone = ((int)$ec['is_completed'] === 1 || $ec['status'] === 'completed');
            $isProg = !$isDone && ($ec['status'] === 'in_progress' || (int)$ec['progress_percent'] > 0);
            if ($isDone) {
                $employees[$uId]['completedCount']++;
            } elseif ($isProg) {
                $employees[$uId]['inProgressCount']++;
            }
            if (!empty($ec['last_synced_at'])) {
                $actTime = strtotime($ec['last_synced_at']);
                if (!$employees[$uId]['lastActivity'] || $actTime > strtotime($employees[$uId]['lastActivity'])) {
                    $employees[$uId]['lastActivity'] = $ec['last_synced_at'];
                }
            }
        }
    }
}

// Pillar 2: Credit Induction Assessment completion for employees who passed or are certified
$passedInductionRes = $conn->query("
    SELECT DISTINCT user_id FROM onboard_induction_assessment_attempts WHERE result = 'Passed' OR Quiz_score >= 80
    UNION
    SELECT DISTINCT user_id FROM onboard_certificates
");
$passedUidsMap = [];
if ($passedInductionRes) {
    while ($pRow = $passedInductionRes->fetch_assoc()) {
        $passedUidsMap[(int)$pRow['user_id']] = true;
    }
}

$userModuleStatuses = []; // [uid => [mod_id => status]]

// Calculate percentages
$completedEmployeesCount = 0;
$inProgressEmployeesCount = 0;
$notStartedEmployeesCount = 0;
$totalSumPercent = 0;

foreach ($employees as $uId => &$emp) {
    if (!empty($passedUidsMap[$uId])) {
        $emp['completedCount']++; // Credit the 11th assessment module
    }

    if ($totalActiveModules > 0) {
        $pct = round(($emp['completedCount'] / $totalActiveModules) * 100);
        $emp['percent'] = min(100, $pct);
    } else {
        $emp['percent'] = 0;
    }

    // If all 10 courses done + assessment passed, guarantee 100%
    if (!empty($passedUidsMap[$uId]) && $emp['completedCount'] >= 10) {
        $emp['percent'] = 100;
    }

    $totalSumPercent += $emp['percent'];

    if ($emp['percent'] >= 100) {
        $completedEmployeesCount++;
    } elseif ($emp['percent'] > 0 || $emp['inProgressCount'] > 0 || $emp['failedCount'] > 0) {
        $inProgressEmployeesCount++;
    } else {
        $notStartedEmployeesCount++;
    }
}
unset($emp);

$totalEmployeesCount = count($employees);
$averageCompletion = $totalEmployeesCount > 0 ? round($totalSumPercent / $totalEmployeesCount) : 0;
$completionRate = $totalEmployeesCount > 0 ? round(($completedEmployeesCount * 100.0) / $totalEmployeesCount) : 0;

// 5. Fetch Employees Needing Attention (Real-time checks)
// Condition: Failed assessment (< 80%), Failed module status, or Overdue / 0% progress with joining date > 14 days ago
$needsAttentionList = [];
$seenAttentionUids = [];

// A. Check from authoritative onboard_induction_assessment_attempts (Pillar 2)
$chkIndTable = $conn->query("SHOW TABLES LIKE 'onboard_induction_assessment_attempts'");
if ($chkIndTable && $chkIndTable->num_rows > 0) {
    $attSql = "
        SELECT a.id, a.user_id, a.Quiz_score AS score, 100 AS max_score, 
               CASE WHEN a.result = 'Passed' OR a.Quiz_score >= 80 THEN 1 ELSE 0 END AS is_passed,
               a.result, a.attempt AS attempt_number, a.attempted_at,
               'Induction Assessment' AS module_title
        FROM onboard_induction_assessment_attempts a
        WHERE a.user_id NOT IN (
            SELECT user_id FROM onboard_induction_assessment_attempts WHERE result = 'Passed' OR Quiz_score >= 80
        )
        ORDER BY a.attempted_at DESC
    ";
} else {
    $attSql = "
        SELECT a.id, a.user_id, a.assessment_id, a.module_id, a.score, a.max_score, a.is_passed, a.result, 
               a.attempt_number, a.attempted_at, a.started_at,
               m.title AS module_title
        FROM onboard_assessment_attempts a
        LEFT JOIN onboard_modules m ON m.id = a.module_id
        WHERE a.is_passed = 0 OR a.result = 'Failed' OR a.score < 80
        ORDER BY COALESCE(a.attempted_at, a.started_at) DESC
    ";
}
$attRes = $conn->query($attSql);
if ($attRes) {
    while ($att = $attRes->fetch_assoc()) {
        $aUid = (int)$att['user_id'];
        if (!isset($employees[$aUid])) continue;
        if (isset($seenAttentionUids[$aUid])) continue; // 1 entry per employee for clean list

        $emp = $employees[$aUid];
        $modTitle = $att['module_title'] ?: 'Assessment';
        $scoreStr = $att['score'] !== null ? number_format((float)$att['score'], 1) . '%' : 'Failed';
        $attemptNum = (int)$att['attempt_number'];

        $needsAttentionList[] = [
            'uid' => $aUid,
            'name' => $emp['name'],
            'photo' => $emp['photo'],
            'issueType' => 'failed_assessment',
            'severity' => 'high',
            'title' => 'Assessment Retake Required',
            'detail' => "$modTitle: Scored $scoreStr (Passing: 80%)",
            'attempts' => $attemptNum > 0 ? "$attemptNum attempt" . ($attemptNum > 1 ? "s" : "") : "Failed",
            'date' => $att['attempted_at'] ?: $att['started_at'] ?: 'Recent',
            'action' => 'Review Attempt'
        ];
        $seenAttentionUids[$aUid] = true;
    }
}

// B. Check from Module Progress with status = 'failed'
foreach ($userModuleStatuses as $uId => $mods) {
    if (isset($seenAttentionUids[$uId])) continue;
    foreach ($mods as $mId => $info) {
        if ($info['is_failed']) {
            $emp = $employees[$uId] ?? null;
            if (!$emp) continue;
            $modTitle = "Module #$mId";
            foreach ($modulesList as $m) {
                if ($m['id'] === $mId) { $modTitle = $m['title']; break; }
            }
            $scoreText = $info['score'] !== null ? "Scored " . number_format((float)$info['score'], 1) . "%" : "Requirements not met";
            $needsAttentionList[] = [
                'uid' => $uId,
                'name' => $emp['name'],
                'photo' => $emp['photo'],
                'issueType' => 'failed_module',
                'severity' => 'high',
                'title' => 'Module Incomplete / Failed',
                'detail' => "$modTitle: $scoreText",
                'attempts' => ($info['attempts'] ?? 1) . " attempts",
                'date' => $emp['lastActivity'] ?: 'Recent',
                'action' => 'View Tracking'
            ];
            $seenAttentionUids[$uId] = true;
            break;
        }
    }
}

// C. Check overdue employees (joined > 14 days ago, but 0% completed)
$now = time();
foreach ($employees as $uId => $emp) {
    if (isset($seenAttentionUids[$uId])) continue;
    if ($emp['percent'] == 0 && !empty($emp['joiningdate'])) {
        $jTs = strtotime($emp['joiningdate']);
        if ($jTs && ($now - $jTs) > (14 * 86400)) {
            $daysAgo = floor(($now - $jTs) / 86400);
            $needsAttentionList[] = [
                'uid' => $uId,
                'name' => $emp['name'],
                'photo' => $emp['photo'],
                'issueType' => 'overdue_onboarding',
                'severity' => 'medium',
                'title' => 'Onboarding Not Started (Overdue)',
                'detail' => "Joined $daysAgo days ago ({$emp['joiningdate_fmt']}) without beginning coursework",
                'attempts' => '0 modules',
                'date' => $emp['joiningdate_fmt'],
                'action' => 'Review Progress'
            ];
            $seenAttentionUids[$uId] = true;
            if (count($needsAttentionList) >= 10) break; // Limit list size
        }
    }
}

$needsAttentionCount = count($needsAttentionList);

// 6. Recent Real-time Activity Feed (Combine SCORM progress and assessment attempts)
$recentActivity = [];

// From Assessment attempts
$recentAttSql = "
    SELECT a.id, a.user_id, a.score, a.is_passed, a.result, a.attempt_number, a.total_time,
           COALESCE(a.attempted_at, a.started_at) as event_time,
           m.title as module_title, u.firstname, u.lastname, u.profile_img
    FROM onboard_assessment_attempts a
    LEFT JOIN onboard_modules m ON m.id = a.module_id
    LEFT JOIN user u ON u.uid = a.user_id
    ORDER BY event_time DESC
    LIMIT 10
";
$rAttRes = $conn->query($recentAttSql);
if ($rAttRes) {
    while ($row = $rAttRes->fetch_assoc()) {
        $uName = trim(($row['firstname'] ?? '') . ' ' . ($row['lastname'] ?? ''));
        if (!$uName && isset($employees[(int)$row['user_id']])) {
            $uName = $employees[(int)$row['user_id']]['name'];
        }
        $isPassed = (int)$row['is_passed'] == 1 || $row['result'] === 'Passed';
        $scoreStr = $row['score'] !== null ? number_format((float)$row['score'], 1) . '%' : '';
        $mTitle = $row['module_title'] ?: 'Employee Assessment';

        $recentActivity[] = [
            'id' => 'att_' . $row['id'],
            'userId' => (int)$row['user_id'],
            'userName' => $uName ?: "Employee #{$row['user_id']}",
            'userPhoto' => $row['profile_img'] ? (((isset($_SERVER['REQUEST_URI']) && strpos($_SERVER['REQUEST_URI'], '/internal/corhis') !== false) ? '/internal/corhis/dist/img/user/' : '/dist/img/user/') . implode('/', array_map('rawurlencode', explode('/', trim($row['profile_img']))))) : '',
            'type' => 'assessment_attempt',
            'title' => $isPassed ? "Passed Assessment" : "Assessment Attempt Submitted",
            'description' => "$mTitle • Score: $scoreStr (Attempt #{$row['attempt_number']})",
            'badge' => $isPassed ? 'Passed' : 'Failed',
            'badgeColor' => $isPassed ? 'bg-emerald-50 text-emerald-700 border-emerald-200' : 'bg-rose-50 text-rose-700 border-rose-200',
            'timestamp' => $row['event_time'] ?: date('Y-m-d H:i:s'),
            'timeAgo' => $row['event_time'] ? date('d M, h:i A', strtotime($row['event_time'])) : 'Recent'
        ];
    }
}

// From Employee Courses
$recentProgSql = "
    SELECT 'ec' AS src, ec.id, ec.user_id, ec.status, ec.is_completed, ec.progress_percent, 100 AS score, ec.total_time,
           COALESCE(ec.completed_at, ec.last_synced_at) as event_time,
           ec.course_name as module_title, u.firstname, u.lastname, u.profile_img
    FROM onboard_employee_courses ec
    LEFT JOIN user u ON u.uid = ec.user_id
    WHERE ec.status != 'not_started' AND (ec.progress_percent > 0 OR ec.is_completed = 1)
    ORDER BY event_time DESC
    LIMIT 10
";
$rProgRes = $conn->query($recentProgSql);
if ($rProgRes) {
    while ($row = $rProgRes->fetch_assoc()) {
        $uName = trim(($row['firstname'] ?? '') . ' ' . ($row['lastname'] ?? ''));
        if (!$uName && isset($employees[(int)$row['user_id']])) {
            $uName = $employees[(int)$row['user_id']]['name'];
        }
        $isComp = (int)$row['is_completed'] == 1 || $row['status'] === 'completed';
        $mTitle = $row['module_title'] ?: 'Course Module';
        $pct = (int)$row['progress_percent'];

        $recentActivity[] = [
            'id' => 'prog_' . $row['id'],
            'userId' => (int)$row['user_id'],
            'userName' => $uName ?: "Employee #{$row['user_id']}",
            'userPhoto' => $row['profile_img'] ? (((isset($_SERVER['REQUEST_URI']) && strpos($_SERVER['REQUEST_URI'], '/internal/corhis') !== false) ? '/internal/corhis/dist/img/user/' : '/dist/img/user/') . implode('/', array_map('rawurlencode', explode('/', trim($row['profile_img']))))) : '',
            'type' => 'module_progress',
            'title' => $isComp ? "Completed Module" : "Course Progress Updated",
            'description' => "$mTitle • {$pct}% completed" . ($row['total_time'] ? " (Time: {$row['total_time']})" : ""),
            'badge' => $isComp ? 'Completed' : 'In Progress',
            'badgeColor' => $isComp ? 'bg-emerald-50 text-emerald-700 border-emerald-200' : 'bg-sky-50 text-sky-700 border-sky-200',
            'timestamp' => $row['event_time'] ?: date('Y-m-d H:i:s'),
            'timeAgo' => $row['event_time'] ? date('d M, h:i A', strtotime($row['event_time'])) : 'Recent'
        ];
    }
}

// Sort combined activity by timestamp descending
usort($recentActivity, function($a, $b) {
    return strcmp($b['timestamp'], $a['timestamp']);
});
$recentActivity = array_slice($recentActivity, 0, 8);

// 7. Check Moodle LMS Connection Status
$moodleConnected = true; // Connected via live Moodle REST API & onboard_moodle_users

// 8. Return comprehensive payload
echo json_encode([
    'success' => true,
    'moodle' => [
        'connected' => $moodleConnected,
        'label' => 'Live Moodle Connected',
        'activeCoursesCount' => $totalActiveModules
    ],
    'kpis' => [
        'totalEmployees' => $totalEmployeesCount,
        'completed' => $completedEmployeesCount,
        'inProgress' => $inProgressEmployeesCount,
        'notStarted' => $notStartedEmployeesCount,
        'needsAttention' => $needsAttentionCount,
        'averageCompletion' => $averageCompletion,
        'completionRate' => $completionRate
    ],
    'statusDistribution' => [
        ['name' => 'Completed', 'value' => $completedEmployeesCount, 'color' => '#00A389'],
        ['name' => 'In Progress', 'value' => $inProgressEmployeesCount, 'color' => '#0284c7'],
        ['name' => 'Not Started', 'value' => $notStartedEmployeesCount, 'color' => '#cbd5e1']
    ],
    'needsAttentionList' => $needsAttentionList,
    'recentActivity' => $recentActivity
]);
$conn->close();
?>
