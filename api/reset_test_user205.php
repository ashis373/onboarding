<?php
/**
 * 1-Click Test Reset Script for User 205 (Ashis Kumar Rout)
 * Resets Courses 9 and 10 to 0% and clears assessment/certificate for sequential testing.
 *
 * Can be run via browser:
 *   https://corhis.hexalearn.com/onboard/api/reset_test_user205.php
 * Or via SSH CLI:
 *   php api/reset_test_user205.php
 */

header('Content-Type: application/json; charset=UTF-8');
header('Cache-Control: no-store, no-cache, must-revalidate, max-age=0');

$NEED_PDO = false;
$ALLOW_DB_FAILURE = true;

if (file_exists(__DIR__ . '/db.php')) {
    require_once __DIR__ . '/db.php';
} elseif (file_exists(__DIR__ . '/../db.php')) {
    require_once __DIR__ . '/../db.php';
}

if (!isset($conn) || !($conn instanceof mysqli) || $conn->connect_error) {
    http_response_code(500);
    echo json_encode(['success' => false, 'error' => 'Database connection unavailable']);
    exit;
}

$targetUid = isset($_GET['uid']) ? (int)$_GET['uid'] : 205;
if ($targetUid <= 0) $targetUid = 205;

try {
    // 1. Reset Courses 9 and 10 in onboard_employee_courses (clear bookmarks & progress completely)
    $updCourses = $conn->query("
        UPDATE `onboard_employee_courses` 
        SET `status` = 'not_started', 
            `progress_percent` = 0, 
            `is_completed` = 0, 
            `slides_viewed` = 0, 
            `lesson_location` = NULL,
            `suspend_data` = NULL,
            `total_time` = '00:00:00', 
            `completed_at` = NULL, 
            `last_synced_at` = NOW() 
        WHERE `user_id` = {$targetUid} AND `course_order` IN (9, 10)
    ");

    // 1.1 Ensure Courses 1 to 8 are cleanly preserved as 100% completed
    $conn->query("
        UPDATE `onboard_employee_courses`
        SET `status` = 'completed',
            `progress_percent` = 100,
            `is_completed` = 1,
            `slides_viewed` = COALESCE(`total_slides`, 18)
        WHERE `user_id` = {$targetUid} AND `course_order` BETWEEN 1 AND 8
    ");

    // 2. Clear Induction Assessment Attempts for this user
    $delAtt = $conn->query("DELETE FROM `onboard_induction_assessment_attempts` WHERE `user_id` = {$targetUid}");

    // 3. Clear Certificate Records for this user (safely checking table existence)
    $chkCertRec = $conn->query("SHOW TABLES LIKE 'onboard_certificate_records'");
    if ($chkCertRec && $chkCertRec->num_rows > 0) {
        $conn->query("DELETE FROM `onboard_certificate_records` WHERE `user_id` = {$targetUid}");
    }
    $chkCert = $conn->query("SHOW TABLES LIKE 'onboard_certificates'");
    if ($chkCert && $chkCert->num_rows > 0) {
        $conn->query("DELETE FROM `onboard_certificates` WHERE `user_id` = {$targetUid}");
    }

    // 4. Purge cached response files for user 205
    $cacheDir = __DIR__ . '/moodle/cache';
    $filesToPurge = [
        $cacheDir . '/uc_' . $targetUid . '.json',
        $cacheDir . '/admin_emp_prog_' . $targetUid . '.json',
        $cacheDir . '/courses_u' . $targetUid . '.json'
    ];
    foreach ($filesToPurge as $f) {
        if (file_exists($f)) {
            @unlink($f);
        }
    }

    // 5. Fetch updated courses summary for verification
    $resCourses = $conn->query("
        SELECT course_order, course_name, status, is_completed, progress_percent 
        FROM `onboard_employee_courses` 
        WHERE `user_id` = {$targetUid} 
        ORDER BY course_order ASC
    ");
    $coursesList = [];
    if ($resCourses) {
        while ($r = $resCourses->fetch_assoc()) {
            $coursesList[] = $r;
        }
    }

    echo json_encode([
        'success' => true,
        'message' => "User {$targetUid} successfully reset for sequential lock testing!",
        'user_id' => $targetUid,
        'expected_state' => [
            'courses_1_to_8' => 'COMPLETED (100% Locked)',
            'course_9' => 'UNLOCKED 🔓 (0% Ready to study)',
            'course_10' => 'LOCKED 🔒 (Requires Course 9)',
            'final_assessment' => 'LOCKED 🔒 (Requires Course 10 completion)'
        ],
        'courses_summary' => $coursesList
    ], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES);

} catch (\Throwable $e) {
    http_response_code(500);
    echo json_encode([
        'success' => false,
        'error' => $e->getMessage()
    ], JSON_PRETTY_PRINT);
}
