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
if ($module_id <= 0) { echo json_encode(['success' => false, 'message' => 'Invalid module']); exit; }

// 1. Synchronize to onboard_employee_courses (Pillar 1)
ensureEmployeeCoursesInitialized($user_id, $conn);
$modStmt = $conn->prepare("SELECT moodle_course_id FROM onboard_modules WHERE id = ?");
if ($modStmt) {
    $modStmt->bind_param("i", $module_id);
    $modStmt->execute();
    $modRes = $modStmt->get_result();
    if ($mRow = $modRes->fetch_assoc()) {
        $mcid = (int)$mRow['moodle_course_id'];
        if ($mcid > 0) {
            $upEc = $conn->prepare("
                UPDATE onboard_employee_courses
                SET status = CASE WHEN is_completed = 1 THEN 'completed' ELSE 'in_progress' END,
                    last_synced_at = NOW()
                WHERE user_id = ? AND moodle_course_id = ? AND is_completed = 0
            ");
            if ($upEc) {
                $upEc->bind_param("ii", $user_id, $mcid);
                $upEc->execute();
                $upEc->close();
            }
        }
    }
    $modStmt->close();
}

echo json_encode(['success' => true]);
$conn->close();
exit;
