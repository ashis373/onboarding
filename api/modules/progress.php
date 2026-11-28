<?php
header("Content-Type: application/json; charset=UTF-8");
$NEED_PDO = false;
require_once '../db.php';
require_once __DIR__ . '/../course_helper.php';
if (session_status() === PHP_SESSION_NONE) { session_start(); }

$user_id = $_SESSION['user_id'] ?? $_SESSION['id'] ?? null;
if (!$user_id) { echo json_encode(['success' => false, 'message' => 'Not logged in']); exit; }

$input = json_decode(file_get_contents('php://input'), true) ?: [];
$module_id = intval($input['module_id'] ?? 0);
$progress_pct = isset($input['progress_pct']) ? max(0, min(100, intval($input['progress_pct']))) : null;
$time_spent = isset($input['time_spent_seconds']) ? max(0, intval($input['time_spent_seconds'])) : null;
if ($module_id <= 0) { echo json_encode(['success' => false, 'message' => 'Invalid module']); exit; }

// 1. Authoritative update to onboard_employee_courses (Pillar 1)
ensureEmployeeCoursesInitialized($user_id, $conn);
$modStmt = $conn->prepare("SELECT moodle_course_id FROM onboard_modules WHERE id = ?");
if ($modStmt) {
    $modStmt->bind_param("i", $module_id);
    $modStmt->execute();
    $modRes = $modStmt->get_result();
    if ($mRow = $modRes->fetch_assoc()) {
        $mcid = (int)$mRow['moodle_course_id'];
        if ($mcid > 0 && $progress_pct !== null) {
            if (function_exists('updateEmployeeCourseProgressByMoodleCourseId')) {
                updateEmployeeCourseProgressByMoodleCourseId($user_id, $mcid, $progress_pct, '', '', '', $conn);
            } else {
                updateEmployeeCourseProgress($user_id, $mcid, $progress_pct, '', '', '', $conn);
            }
        }
    }
    $modStmt->close();
}

echo json_encode(['success' => true]);
$conn->close();
exit;
