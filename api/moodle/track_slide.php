<?php
/**
 * api/moodle/track_slide.php
 * Real-time SCORM Slide & Progress Heartbeat Endpoint
 * Receives exact current slide, total slides, and progress percent directly from the player
 */

header('Content-Type: application/json; charset=UTF-8');
header('Cache-Control: no-cache, no-store, must-revalidate, max-age=0');
// Enable CORS strictly for trusted Hexalearn and Moodle LMS domains (Finding C-3)
$origin = $_SERVER['HTTP_ORIGIN'] ?? '';
$allowedPatterns = [
    '/^https:\/\/[a-z0-9\-\.]*hexalearn\.(com|co\.in)(:\d+)?$/i',
    '/^https?:\/\/localhost(:\d+)?$/i',
    '/^https?:\/\/127\.0\.0\.1(:\d+)?$/i',
];
$originAllowed = false;
if (!empty($origin)) {
    foreach ($allowedPatterns as $pattern) {
        if (preg_match($pattern, $origin)) {
            $originAllowed = true;
            break;
        }
    }
}

if ($originAllowed) {
    header("Access-Control-Allow-Origin: $origin");
    header("Access-Control-Allow-Credentials: true");
    header("Access-Control-Allow-Methods: POST, OPTIONS");
    header("Access-Control-Allow-Headers: Content-Type, Authorization, X-Requested-With");
}

if ($_SERVER['REQUEST_METHOD'] === 'OPTIONS') {
    http_response_code(200);
    exit;
}

$NEED_PDO = false;
require_once __DIR__ . '/../db.php';
if (file_exists(__DIR__ . '/../course_helper.php')) {
    require_once __DIR__ . '/../course_helper.php';
}

$input = json_decode(file_get_contents('php://input'), true);
if (!is_array($input)) {
    $input = $_POST;
}

if (session_status() === PHP_SESSION_NONE) {
    session_start();
}

$userId = $_SESSION['user_id'] ?? $_SESSION['id'] ?? null;

// Resolve employee cleanly without cross-user hexa_uid/moodle_user_id collisions
if (!$userId) {
    if (!empty($input['user_id']) && is_numeric($input['user_id'])) {
        $userId = (int)$input['user_id'];
    } elseif (!empty($input['moodle_user_id']) && is_numeric($input['moodle_user_id'])) {
        $mId = (int)$input['moodle_user_id'];
        $chkU = $conn->prepare("SELECT hexa_uid FROM onboard_moodle_users WHERE moodle_user_id = ? LIMIT 1");
        if ($chkU) {
            $chkU->bind_param('i', $mId);
            $chkU->execute();
            $uRow = $chkU->get_result()->fetch_assoc();
            $chkU->close();
            if ($uRow) $userId = (int)$uRow['hexa_uid'];
        }
    } else {
        $rawId = trim((string)($input['student_id'] ?? $input['username'] ?? ''));
        if (!empty($rawId)) {
            if (is_numeric($rawId)) {
                $mId = (int)$rawId;
                $chkU = $conn->prepare("SELECT hexa_uid FROM onboard_moodle_users WHERE moodle_user_id = ? LIMIT 1");
                if ($chkU) {
                    $chkU->bind_param('i', $mId);
                    $chkU->execute();
                    $uRow = $chkU->get_result()->fetch_assoc();
                    $chkU->close();
                    if ($uRow) $userId = (int)$uRow['hexa_uid'];
                }
            } else {
                // Moodle SCORM passes username string as student_id (e.g. "ashisr")
                $chkU = $conn->prepare("SELECT uid AS hexa_uid FROM user WHERE username = ? LIMIT 1");
                if ($chkU) {
                    $chkU->bind_param('s', $rawId);
                    $chkU->execute();
                    $uRow = $chkU->get_result()->fetch_assoc();
                    $chkU->close();
                    if ($uRow) $userId = (int)$uRow['hexa_uid'];
                }
            }
        }
    }
}

if (!$userId) {
    http_response_code(401);
    echo json_encode(['success' => false, 'message' => 'Not authenticated.']);
    exit;
}

$moduleId = isset($input['module_id']) ? (int)$input['module_id'] : 0;
$cmid = isset($input['cmid']) ? (int)$input['cmid'] : 0;
$courseId = isset($input['course_id']) ? (int)$input['course_id'] : 0;

$currentSlide = isset($input['current_slide']) ? (int)$input['current_slide'] : (isset($input['slide']) ? (int)$input['slide'] : 0);
$totalSlides = isset($input['total_slides']) ? (int)$input['total_slides'] : 0;
$progressPercent = isset($input['progress_percent']) ? (int)$input['progress_percent'] : (isset($input['progress']) ? (int)$input['progress'] : null);

// Resolve target module in onboard_modules
// Notice: Storyline Module 6 (POSH) frequently reports module_id = 6 (its curriculum sequence number)
// In onboard_modules, id=6 is inactive Employee Assessment, while id=11 is POSH (20 slides, moodle_course_id=9)
if ($moduleId === 6 && $totalSlides === 20) {
    $moduleId = 11;
}

$targetModId = $moduleId;
if ($targetModId <= 0) {
    if ($cmid > 0) {
        $chk = $conn->prepare("SELECT id, total_slides FROM onboard_modules WHERE moodle_cmid = ? LIMIT 1");
        if ($chk) {
            $chk->bind_param('i', $cmid);
            $chk->execute();
            $r = $chk->get_result()->fetch_assoc();
            $chk->close();
            if ($r) {
                $targetModId = (int)$r['id'];
                if ($totalSlides <= 0 && !empty($r['total_slides'])) {
                    $totalSlides = (int)$r['total_slides'];
                }
            }
        }
    }
    if ($targetModId <= 0 && $courseId > 0) {
        $chk = $conn->prepare("SELECT id, total_slides FROM onboard_modules WHERE moodle_course_id = ? LIMIT 1");
        if ($chk) {
            $chk->bind_param('i', $courseId);
            $chk->execute();
            $r = $chk->get_result()->fetch_assoc();
            $chk->close();
            if ($r) {
                $targetModId = (int)$r['id'];
                if ($totalSlides <= 0 && !empty($r['total_slides'])) {
                    $totalSlides = (int)$r['total_slides'];
                }
            }
        }
    }
}

if ($targetModId <= 0) {
    http_response_code(400);
    echo json_encode(['success' => false, 'message' => 'Module could not be identified.']);
    exit;
}

// Automatically sync detected total_slides into onboard_modules if verified from player (e.g. 17)
if ($totalSlides > 0) {
    $updMod = $conn->prepare("UPDATE onboard_modules SET total_slides = ?, updated_at = NOW() WHERE id = ?");
    if ($updMod) {
        $updMod->bind_param('ii', $totalSlides, $targetModId);
        $updMod->execute();
        $updMod->close();
    }
}

// Compute progress percent if not provided explicitly (capped at 99; completion comes only from Moodle LMS)
if ($progressPercent === null && $currentSlide > 0 && $totalSlides > 0) {
    $progressPercent = min(95, max(5, (int)round(($currentSlide / $totalSlides) * 100)));
}
$progressPercent = $progressPercent !== null ? min(99, max(0, (int)$progressPercent)) : 0;
$effTotalSlides = $totalSlides > 0 ? $totalSlides : 10;

// Resolve target Moodle course ID
$targetCourseId = $courseId;
if ($targetCourseId <= 0 && $targetModId > 0) {
    $cLookup = $conn->query("SELECT moodle_course_id FROM onboard_modules WHERE id = " . (int)$targetModId . " LIMIT 1");
    if ($cLookup && $cRow = $cLookup->fetch_assoc()) {
        $targetCourseId = (int)$cRow['moodle_course_id'];
    }
}

// Check completion authority from Single Source of Truth: onboard_employee_courses
$alreadyCompleted = false;
if ($targetCourseId > 0 && $userId > 0) {
    $chk = $conn->query("SELECT is_completed, status FROM onboard_employee_courses WHERE user_id = {$userId} AND moodle_course_id = {$targetCourseId} LIMIT 1");
    if ($chk && $row = $chk->fetch_assoc()) {
        $alreadyCompleted = ((int)$row['is_completed'] === 1 || $row['status'] === 'completed');
    }
}

if ($alreadyCompleted) {
    $serverProgressPercent = 100;
    $isCompleted = 1;
    $statusStr = 'completed';
    $locStr = "Page {$effTotalSlides}/{$effTotalSlides}";
    $uniqueCount = $effTotalSlides;
    $visitedList = range(1, $effTotalSlides);
} else {
    $slideRatio = ($effTotalSlides > 0) ? (int)round(($currentSlide / $effTotalSlides) * 100) : 0;
    $serverProgressPercent = min(99, max(0, $slideRatio));
    $isCompleted = 0;
    $statusStr = $serverProgressPercent > 0 ? 'in_progress' : 'not_started';
    $locStr = "Page {$currentSlide}/{$effTotalSlides}";
    $uniqueCount = max(1, $currentSlide);
    $visitedList = range(1, $uniqueCount);
}

// Sync with Single Source of Truth Pillar 1 (onboard_employee_courses)
// CRITICAL RULE: track_slide strictly tracks slide bookmarks and progress (capped at 99%).
// Official course completion is NEVER declared here — only Moodle LMS confirms completion.
if ($userId > 0 && $targetCourseId > 0 && !$alreadyCompleted) {
    if (function_exists('updateEmployeeCourseProgressByMoodleCourseId')) {
        updateEmployeeCourseProgressByMoodleCourseId($userId, $targetCourseId, $serverProgressPercent, $locStr, null, null, $conn);
    } elseif (function_exists('updateEmployeeCourseProgress')) {
        updateEmployeeCourseProgress($userId, $targetCourseId, $serverProgressPercent, $locStr, null, null, $conn);
    }
}

// Invalidate launch authorization immediately once course completes
if ($isCompleted) {
    if (!empty($cmid) && isset($_SESSION["sso_auth_{$userId}_{$cmid}"])) {
        unset($_SESSION["sso_auth_{$userId}_{$cmid}"]);
    }
}

echo json_encode([
    'success' => true,
    'message' => 'Slide progress tracked successfully.',
    'module_id' => $targetModId,
    'current_slide' => $currentSlide,
    'total_slides' => $effTotalSlides,
    'unique_slides_viewed' => $uniqueCount,
    'visited_slides' => $visitedList,
    'progress_percent' => $serverProgressPercent,
    'is_completed' => (bool)$isCompleted,
    'status' => $statusStr
], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES);

$conn->close();
?>
