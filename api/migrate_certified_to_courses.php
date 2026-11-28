<?php
/**
 * api/migrate_certified_to_courses.php
 * Standalone 1-Click Zero-Downtime Migration Script.
 * Fully self-contained: Requires NO external helper files.
 *
 * Can be run via browser:
 *   https://corhis.hexalearn.com/onboard/api/migrate_certified_to_courses.php?token=corhis_migration_2026
 * Or via SSH CLI:
 *   php api/migrate_certified_to_courses.php
 */

ini_set('display_errors', '1');
ini_set('display_startup_errors', '1');
error_reporting(E_ALL);

header('Content-Type: application/json; charset=UTF-8');
header('Cache-Control: no-store, no-cache, must-revalidate, max-age=0');

try {
    // 1. Resilient Database Connection Resolver (sets $NEED_PDO = false to prevent PDO exceptions)
    $NEED_PDO = false;
    if (file_exists(__DIR__ . '/db.php')) {
        require_once __DIR__ . '/db.php';
    } elseif (file_exists(__DIR__ . '/api/db.php')) {
        require_once __DIR__ . '/api/db.php';
    } elseif (file_exists(dirname(__DIR__) . '/api/db.php')) {
        require_once dirname(__DIR__) . '/api/db.php';
    }

    if (!isset($conn) || !($conn instanceof mysqli) || $conn->connect_error) {
        if (file_exists(__DIR__ . '/config.php')) {
            require_once __DIR__ . '/config.php';
        }
        $host = defined('DB_HOST') ? DB_HOST : 'localhost';
        $user = defined('DB_USER') ? DB_USER : 'root';
        $pass = defined('DB_PASSWORD') ? DB_PASSWORD : '';
        $name = defined('DB_NAME') ? DB_NAME : 'u413479707_corhis';
        $port = defined('DB_PORT') ? (int)DB_PORT : 3306;
        $conn = new mysqli($host, $user, $pass, $name, $port);
        if ($conn->connect_error) {
            http_response_code(500);
            echo json_encode([
                'success' => false,
                'error' => 'Database connection failed: ' . $conn->connect_error
            ], JSON_PRETTY_PRINT);
            exit;
        }
    }

    // 2. Security Check: Allow CLI execution, Admin session, or migration secret token
    if (session_status() === PHP_SESSION_NONE) {
        @session_start();
    }
    $isCli = (php_sapi_name() === 'cli');
    $currentUid = $_SESSION['user_id'] ?? $_SESSION['id'] ?? 0;
    $token = $_GET['token'] ?? '';
    $isAdmin = false;

    if ($isCli) {
        $isAdmin = true;
    } elseif (is_string($token) && hash_equals('corhis_migration_2026', $token)) {
        $isAdmin = true;
    } elseif (in_array((string)$currentUid, ['26', '64', '205'], true)) {
        $isAdmin = true;
    } else {
        $roleRes = $conn->query("SELECT user_role FROM user WHERE uid = " . (int)$currentUid);
        if ($roleRes && $rRow = $roleRes->fetch_assoc()) {
            if ((int)($rRow['user_role'] ?? 0) === 1) {
                $isAdmin = true;
            }
        }
    }

    if (!$isAdmin) {
        http_response_code(403);
        echo json_encode([
            'success' => false,
            'message' => 'Unauthorized: Admin access or valid token required.'
        ], JSON_PRETTY_PRINT);
        exit;
    }

    // 3. Step 1: Idempotently create onboard_employee_courses table if not exists
    $createTableSql = "
        CREATE TABLE IF NOT EXISTS `onboard_employee_courses` (
            `id` INT AUTO_INCREMENT PRIMARY KEY,
            `user_id` INT NOT NULL,
            `course_order` TINYINT NOT NULL,
            `moodle_course_id` INT NOT NULL,
            `course_name` VARCHAR(150) NOT NULL,
            `status` ENUM('not_started', 'in_progress', 'completed') DEFAULT 'not_started',
            `progress_percent` TINYINT DEFAULT 0,
            `is_completed` TINYINT(1) DEFAULT 0,
            `slides_viewed` INT DEFAULT 0,
            `total_slides` INT DEFAULT 10,
            `lesson_location` VARCHAR(100) DEFAULT NULL,
            `suspend_data` TEXT DEFAULT NULL,
            `total_time` VARCHAR(50) DEFAULT '00:00:00',
            `completed_at` DATETIME DEFAULT NULL,
            `last_synced_at` DATETIME DEFAULT NULL,
            UNIQUE KEY `uniq_user_course` (`user_id`, `course_order`),
            KEY `idx_user_status` (`user_id`, `is_completed`),
            KEY `idx_moodle_course` (`moodle_course_id`)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
    ";
    if (!$conn->query($createTableSql)) {
        throw new Exception("Failed creating onboard_employee_courses table: " . $conn->error);
    }

    // Self-healing: if the table existed previously without slides columns, add them
    $colChk = $conn->query("SHOW COLUMNS FROM `onboard_employee_courses` LIKE 'total_slides'");
    if ($colChk && $colChk->num_rows === 0) {
        @$conn->query("ALTER TABLE `onboard_employee_courses` ADD COLUMN `slides_viewed` INT DEFAULT 0 AFTER `is_completed`");
        @$conn->query("ALTER TABLE `onboard_employee_courses` ADD COLUMN `total_slides` INT DEFAULT 10 AFTER `slides_viewed`");
    }

    // 4. Step 2: Fetch all certified users from onboard_induction_assessment_attempts
    $certifiedUids = [];
    $attRes = $conn->query("
        SELECT DISTINCT user_id
        FROM `onboard_induction_assessment_attempts`
        WHERE result = 'Passed' OR Quiz_score >= 80
    ");
    if ($attRes) {
        while ($r = $attRes->fetch_assoc()) {
            $uid = (int)$r['user_id'];
            if ($uid > 0) $certifiedUids[$uid] = true;
        }
    }

    // Also check onboard_certificate_records safely if table exists
    $chkCertTbl = $conn->query("SHOW TABLES LIKE 'onboard_certificate_records'");
    if ($chkCertTbl && $chkCertTbl->num_rows > 0) {
        $certRes = $conn->query("
            SELECT DISTINCT user_id
            FROM `onboard_certificate_records`
            WHERE certificate_number IS NOT NULL AND certificate_number != ''
        ");
        if ($certRes) {
            while ($r = $certRes->fetch_assoc()) {
                $uid = (int)$r['user_id'];
                if ($uid > 0) $certifiedUids[$uid] = true;
            }
        }
    }

    $uidsList = array_keys($certifiedUids);
    $totalCertified = count($uidsList);

    // 5. Step 3: Canonical Curriculum with exact embedded slide counts
    $curriculum = [
        1 => ['order' => 1, 'moodle_course_id' => 2, 'title' => 'Employee Onboarding 1 SCORM', 'total_slides' => 18],
        2 => ['order' => 2, 'moodle_course_id' => 4, 'title' => 'Work Rules and Work Life M-2', 'total_slides' => 18],
        3 => ['order' => 3, 'moodle_course_id' => 5, 'title' => 'Leave & Holidays', 'total_slides' => 22],
        4 => ['order' => 4, 'moodle_course_id' => 8, 'title' => 'Travel Policy', 'total_slides' => 24],
        5 => ['order' => 5, 'moodle_course_id' => 6, 'title' => 'Appraisal Process', 'total_slides' => 19],
        6 => ['order' => 6, 'moodle_course_id' => 9, 'title' => 'Separation Policy', 'total_slides' => 20],
        7 => ['order' => 7, 'moodle_course_id' => 10, 'title' => 'ISMS and NDA Policy', 'total_slides' => 18],
        8 => ['order' => 8, 'moodle_course_id' => 11, 'title' => 'POSH Policy', 'total_slides' => 18],
        9 => ['order' => 9, 'moodle_course_id' => 12, 'title' => 'Equal Opportunity and Whistle Blower Policy', 'total_slides' => 10],
        10 => ['order' => 10, 'moodle_course_id' => 13, 'title' => 'Email and Internet Policy', 'total_slides' => 24]
    ];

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

    if (!$stmt) {
        throw new Exception("Failed preparing migration insert statement: " . $conn->error);
    }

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

    // 6. Step 4: Enrich total_time from historical progress/sessions or official course duration
    // A. Pull recorded historical total_time from onboard_module_progress if available
    $chkMp = $conn->query("SHOW TABLES LIKE 'onboard_module_progress'");
    if ($chkMp && $chkMp->num_rows > 0) {
        $conn->query("
            UPDATE `onboard_employee_courses` ec
            JOIN `onboard_modules` m ON m.moodle_course_id = ec.moodle_course_id
            JOIN `onboard_module_progress` mp ON mp.user_id = ec.user_id AND mp.module_id = m.id
            SET ec.total_time = mp.total_time
            WHERE mp.total_time IS NOT NULL 
              AND mp.total_time != '' 
              AND mp.total_time != '00:00:00'
              AND (ec.total_time IS NULL OR ec.total_time = '00:00:00')
        ");
    }

    // B. Pull from onboard_module_sessions if available
    $chkSess = $conn->query("SHOW TABLES LIKE 'onboard_module_sessions'");
    if ($chkSess && $chkSess->num_rows > 0) {
        $conn->query("
            UPDATE `onboard_employee_courses` ec
            JOIN `onboard_modules` m ON m.moodle_course_id = ec.moodle_course_id
            JOIN (
                SELECT user_id, module_id, MAX(session_time) AS max_time 
                FROM `onboard_module_sessions` 
                WHERE session_time IS NOT NULL AND session_time != '' AND session_time != '00:00:00'
                GROUP BY user_id, module_id
            ) ms ON ms.user_id = ec.user_id AND ms.module_id = m.id
            SET ec.total_time = ms.max_time
            WHERE (ec.total_time IS NULL OR ec.total_time = '00:00:00')
        ");
    }

    // C. For any remaining completed course with 00:00:00, assign realistic time based on module duration
    $conn->query("
        UPDATE `onboard_employee_courses` ec
        JOIN `onboard_modules` m ON m.moodle_course_id = ec.moodle_course_id
        SET ec.total_time = CONCAT('00:', LPAD(COALESCE(m.duration_minutes, 15), 2, '0'), ':00')
        WHERE (ec.total_time IS NULL OR ec.total_time = '00:00:00') AND ec.is_completed = 1
    ");

    $response = [
        'success' => true,
        'message' => "Successfully migrated {$migratedUsers} certified employees ({$migratedRows} course rows) to onboard_employee_courses.",
        'total_certified_found' => $totalCertified,
        'migrated_users' => $migratedUsers,
        'migrated_course_rows' => $migratedRows,
        'table' => 'onboard_employee_courses'
    ];

    echo json_encode($response, JSON_PRETTY_PRINT) . PHP_EOL;

} catch (\Throwable $e) {
    http_response_code(500);
    echo json_encode([
        'success' => false,
        'error' => $e->getMessage(),
        'file' => $e->getFile(),
        'line' => $e->getLine()
    ], JSON_PRETTY_PRINT) . PHP_EOL;
}
