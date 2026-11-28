<?php
header("Content-Type: application/json; charset=UTF-8");
$NEED_PDO = false;
require_once '../db.php';
require_once __DIR__ . '/../course_helper.php';
if (session_status() === PHP_SESSION_NONE) { session_start(); }

$user_id = $_SESSION['user_id'] ?? $_SESSION['id'] ?? null;
if (!$user_id) { echo json_encode(['success' => false, 'message' => 'Not logged in']); exit; }

$module_id = isset($_POST['module_id']) ? intval($_POST['module_id']) : 0;
if ($module_id <= 0) { echo json_encode(['success' => false, 'message' => 'Invalid module']); exit; }

// 1. Authoritative update to onboard_employee_courses (Pillar 1)
// Note: Official course completion is strictly verified by Moodle LMS.
// Client-side requests only record progress (capped at 99%) and slide bookmarks.
ensureEmployeeCoursesInitialized($user_id, $conn);
$modStmt = $conn->prepare("SELECT moodle_course_id FROM onboard_modules WHERE id = ?");
if ($modStmt) {
    $modStmt->bind_param("i", $module_id);
    $modStmt->execute();
    $modRes = $modStmt->get_result();
    if ($mRow = $modRes->fetch_assoc()) {
        $mcid = (int)$mRow['moodle_course_id'];
        if ($mcid > 0) {
            if (function_exists('updateEmployeeCourseProgressByMoodleCourseId')) {
                updateEmployeeCourseProgressByMoodleCourseId($user_id, $mcid, 99, null, null, null, $conn);
            } elseif (function_exists('updateEmployeeCourseProgress')) {
                updateEmployeeCourseProgress($user_id, $mcid, 99, null, null, null, $conn);
            }
        }
    }
    $modStmt->close();
}

echo json_encode(['success' => true, 'message' => 'Slide bookmark updated. Official completion requires Moodle confirmation.']);
$conn->close();
exit;

echo json_encode(['success' => true]);
$conn->close();
?>
