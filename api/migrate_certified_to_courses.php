<?php
/**
 * api/migrate_certified_to_courses.php
 * One-time migration script: Migrates all 47 certified employees into onboard_employee_courses.
 * Can be run from CLI (php api/migrate_certified_to_courses.php) or via browser by Admin.
 */

header('Content-Type: application/json; charset=UTF-8');
require_once __DIR__ . '/db.php';
require_once __DIR__ . '/course_helper.php';

if (session_status() === PHP_SESSION_NONE) {
    session_start();
}

// Security: Allow CLI execution, Admin session, or migration token
$isCli = (php_sapi_name() === 'cli');
$currentUid = $_SESSION['user_id'] ?? $_SESSION['id'] ?? 0;
$isAdmin = false;

if ($isCli) {
    $isAdmin = true;
} elseif (isset($_GET['token']) && hash_equals('corhis_migration_2026', (string)$_GET['token'])) {
    $isAdmin = true;
} elseif (in_array((string)$currentUid, ['26', '64', '205'], true)) {
    $isAdmin = true;
} else {
    $roleRes = $conn->query("SELECT user_role FROM user WHERE uid = " . (int)$currentUid);
    if ($roleRes && $rRow = $roleRes->fetch_assoc()) {
        if ((int)($rRow['user_role'] ?? 0) === 1) $isAdmin = true;
    }
}

if (!$isAdmin) {
    http_response_code(403);
    echo json_encode(['success' => false, 'message' => 'Unauthorized: Admin access required.']);
    exit;
}

// 1. Step 1: Ensure onboard_employee_courses table exists with canonical schema (centralized in course_helper.php)
ensureOnboardEmployeeCoursesTable($conn);

// 2. Step 2: Fetch all certified users (passed assessment or issued certificate)
$certifiedUids = [];
$attRes = $conn->query("
    SELECT DISTINCT user_id 
    FROM `onboard_induction_assessment_attempts` 
    WHERE result = 'Passed' OR Quiz_score >= 80 OR is_passed = 1
");
if ($attRes) {
    while ($r = $attRes->fetch_assoc()) {
        $uid = (int)$r['user_id'];
        if ($uid > 0) $certifiedUids[$uid] = true;
    }
}

$certRes = $conn->query("SELECT DISTINCT user_id FROM `user_certificates` WHERE certificate_number IS NOT NULL AND certificate_number != ''");
if ($certRes) {
    while ($r = $certRes->fetch_assoc()) {
        $uid = (int)$r['user_id'];
        if ($uid > 0) $certifiedUids[$uid] = true;
    }
}

$uidsList = array_keys($certifiedUids);
$totalCertified = count($uidsList);
$curriculum = getStandardCurriculumCourses();
$migratedRows = 0;
$migratedUsers = 0;

$stmt = $conn->prepare("
    INSERT INTO `onboard_employee_courses`
        (`user_id`, `course_order`, `moodle_course_id`, `course_name`, `status`, `progress_percent`, `is_completed`, `slides_viewed`, `total_slides`, `completed_at`, `last_synced_at`)
    VALUES
        (?, ?, ?, ?, 'completed', 100, 1, ?, ?, NOW(), NOW())
    ON DUPLICATE KEY UPDATE
        `status` = 'completed',
        `is_completed` = 1,
        `progress_percent` = 100,
        `slides_viewed` = VALUES(`slides_viewed`),
        `total_slides` = VALUES(`total_slides`),
        `completed_at` = COALESCE(`completed_at`, NOW()),
        `last_synced_at` = NOW()
");

foreach ($uidsList as $uid) {
    $userSuccess = true;
    foreach ($curriculum as $order => $course) {
        $cOrder = (int)$order;
        $mId = (int)$course['moodle_course_id'];
        $cName = (string)$course['title'];
        $totSlides = (int)($course['total_slides'] ?? 10);
        $slidesViewed = $totSlides;

        $stmt->bind_param("iiisii", $uid, $cOrder, $mId, $cName, $slidesViewed, $totSlides);
        if ($stmt->execute()) {
            $migratedRows++;
        } else {
            error_log("Migration statement error for user {$uid}, course {$cOrder}: " . $stmt->error);
            $userSuccess = false;
        }
    }
    if ($userSuccess) {
        $migratedUsers++;
    }
}
$stmt->close();

$response = [
    'success' => true,
    'message' => "Successfully migrated {$migratedUsers} certified employees ({$migratedRows} course rows) to onboard_employee_courses.",
    'total_certified_found' => $totalCertified,
    'migrated_users' => $migratedUsers,
    'migrated_course_rows' => $migratedRows,
    'table' => 'onboard_employee_courses'
];

if ($isCli) {
    echo json_encode($response, JSON_PRETTY_PRINT) . PHP_EOL;
} else {
    echo json_encode($response);
}
