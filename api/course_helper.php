<?php
/**
 * api/course_helper.php
 * Single Source of Truth Service for Pillar 1: onboard_employee_courses
 * Handles course initialization, sequential unlocking, progress updates, and completion flags.
 */

if (!function_exists('getStandardCurriculumCourses')) {
    /**
     * Canonical list of the 10 learning courses in strict sequence.
     * Note: Course 3 (Induction Assessment) is Pillar 2 and handled in onboard_induction_assessment_attempts.
     */
    function getStandardCurriculumCourses(): array {
        return [
            1 => [
                'order' => 1,
                'moodle_course_id' => 2,
                'cmid' => 6,
                'scoid' => 8,
                'title' => 'Employee Onboarding 1 SCORM',
                'description' => 'Orientation and overview of HexaLearn culture and values.',
                'total_slides' => 18
            ],
            2 => [
                'order' => 2,
                'moodle_course_id' => 4,
                'cmid' => 7,
                'scoid' => 10,
                'title' => 'Work Rules and Work Life M-2',
                'description' => 'Work ethics, attendance guidelines, and workplace policies.',
                'total_slides' => 18
            ],
            3 => [
                'order' => 3,
                'moodle_course_id' => 5,
                'cmid' => 8,
                'scoid' => 12,
                'title' => 'Leave & Holidays',
                'description' => 'Understanding leave entitlements, holiday calendar, and leave application rules.',
                'total_slides' => 22
            ],
            4 => [
                'order' => 4,
                'moodle_course_id' => 8,
                'cmid' => 10,
                'scoid' => 18,
                'title' => 'Code of Conduct and Workplace Behavior',
                'description' => 'Professional conduct, non-discrimination, and respectful workplace norms.',
                'total_slides' => 24
            ],
            5 => [
                'order' => 5,
                'moodle_course_id' => 6,
                'cmid' => 9,
                'scoid' => 14,
                'title' => 'IT, Confidentiality & Security',
                'description' => 'Data privacy, information security guidelines, and IT usage policies.',
                'total_slides' => 19
            ],
            6 => [
                'order' => 6,
                'moodle_course_id' => 9,
                'cmid' => 11,
                'scoid' => 20,
                'title' => 'Prevention of Sexual Harassment',
                'description' => 'POSH awareness, guidelines, and grievance redressal mechanism.',
                'total_slides' => 20
            ],
            7 => [
                'order' => 7,
                'moodle_course_id' => 10,
                'cmid' => 12,
                'scoid' => 22,
                'title' => 'Compensation and Benefits',
                'description' => 'Salary structure, medical insurance, statutory benefits, and perks.',
                'total_slides' => 18
            ],
            8 => [
                'order' => 8,
                'moodle_course_id' => 11,
                'cmid' => 14,
                'scoid' => 24,
                'title' => 'Performance and Career Growth',
                'description' => 'Appraisal cycles, KPI frameworks, and professional growth opportunities.',
                'total_slides' => 18
            ],
            9 => [
                'order' => 9,
                'moodle_course_id' => 12,
                'cmid' => 15,
                'scoid' => 26,
                'title' => 'HR Processes and Employee Support',
                'description' => 'HR helpdesk, reimbursement workflows, and company communication channels.',
                'total_slides' => 10
            ],
            10 => [
                'order' => 10,
                'moodle_course_id' => 13,
                'cmid' => 16,
                'scoid' => 28,
                'title' => 'Safety, Security, and Workplace Essentials',
                'description' => 'Fire safety, emergency protocols, and workplace ergonomics.',
                'total_slides' => 24
            ]
        ];
    }
}

if (!function_exists('getCanonicalCourseSlideCount')) {
    /**
     * Canonical total slide counts for the 10 standard onboarding courses.
     * Prevents needing live Moodle calls or DB lookups for slide totals.
     */
    function getCanonicalCourseSlideCount(int $moodleCourseId): int {
        static $slideMap = [
            2 => 18,
            4 => 18,
            5 => 22,
            8 => 24,
            6 => 19,
            9 => 20,
            10 => 18,
            11 => 18,
            12 => 10,
            13 => 24
        ];
        return $slideMap[$moodleCourseId] ?? 10;
    }
}

if (!function_exists('ensureOnboardEmployeeCoursesTable')) {
    /**
     * Idempotently ensure the onboard_employee_courses table exists.
     */
    function ensureOnboardEmployeeCoursesTable(mysqli $conn): bool {
        static $checked = false;
        if ($checked) return true;

        $sql = "CREATE TABLE IF NOT EXISTS `onboard_employee_courses` (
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
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci";

        $res = $conn->query($sql);
        if ($res) {
            // Check for slides columns idempotently with explicit error checking
            $colChk = $conn->query("SHOW COLUMNS FROM `onboard_employee_courses` LIKE 'total_slides'");
            if ($colChk && $colChk->num_rows === 0) {
                $alt1 = $conn->query("ALTER TABLE `onboard_employee_courses` ADD COLUMN `slides_viewed` INT DEFAULT 0 AFTER `is_completed`");
                $alt2 = $conn->query("ALTER TABLE `onboard_employee_courses` ADD COLUMN `total_slides` INT DEFAULT 10 AFTER `slides_viewed`");
                if (!$alt1 || !$alt2) {
                    error_log("Failed to alter onboard_employee_courses: " . $conn->error);
                    return false;
                }
            }
            $checked = true;
            return true;
        }
        return false;
    }
}

if (!function_exists('ensureEmployeeCoursesInitialized')) {
    /**
     * Initializes the 10 rows for an employee in onboard_employee_courses.
     * If rows already exist, skips them cleanly due to INSERT IGNORE.
     * Strictly verifies that each INSERT succeeds and all 10 rows exist.
     */
    function ensureEmployeeCoursesInitialized(int $userId, mysqli $conn): bool {
        if ($userId <= 0) return false;
        if (!ensureOnboardEmployeeCoursesTable($conn)) {
            error_log("ensureOnboardEmployeeCoursesTable failed in ensureEmployeeCoursesInitialized for UID {$userId}");
            return false;
        }

        $curriculum = getStandardCurriculumCourses();
        $stmt = $conn->prepare("
            INSERT IGNORE INTO `onboard_employee_courses` 
            (`user_id`, `course_order`, `moodle_course_id`, `course_name`, `status`, `progress_percent`, `is_completed`, `slides_viewed`, `total_slides`)
            VALUES (?, ?, ?, ?, 'not_started', 0, 0, 0, ?)
        ");

        if (!$stmt) {
            error_log("Failed to prepare statement in ensureEmployeeCoursesInitialized: " . $conn->error);
            return false;
        }

        $allSuccess = true;
        foreach ($curriculum as $order => $course) {
            $cOrder = (int)$order;
            $mId = (int)$course['moodle_course_id'];
            $name = (string)$course['title'];
            $totSlides = (int)($course['total_slides'] ?? 10);
            $stmt->bind_param("iiisi", $userId, $cOrder, $mId, $name, $totSlides);
            if (!$stmt->execute()) {
                $allSuccess = false;
                error_log("Failed to execute INSERT for user {$userId}, course order {$cOrder}: " . $stmt->error);
            }
        }
        $stmt->close();

        // Verify that all 10 rows exist in onboard_employee_courses
        $chkCount = $conn->query("SELECT COUNT(*) AS cnt FROM `onboard_employee_courses` WHERE `user_id` = " . (int)$userId);
        $rowCount = ($chkCount && $cRow = $chkCount->fetch_assoc()) ? (int)$cRow['cnt'] : 0;

        return ($allSuccess && $rowCount >= 10);
    }
}

if (!function_exists('getEmployeeCoursesWithLockStatus')) {
    /**
     * Retrieves the 10 courses for an employee with sequential unlock status calculated.
     * Course 1 is always unlocked. Course N unlocks only when Course N-1 is_completed = 1.
     */
    function getEmployeeCoursesWithLockStatus(int $userId, mysqli $conn): array {
        ensureEmployeeCoursesInitialized($userId, $conn);

        $stmt = $conn->prepare("
            SELECT `id`, `user_id`, `course_order`, `moodle_course_id`, `course_name`, 
                   `status`, `progress_percent`, `is_completed`, `slides_viewed`, `total_slides`, `lesson_location`,
                   `suspend_data`, `total_time`, `completed_at`, `last_synced_at`
            FROM `onboard_employee_courses`
            WHERE `user_id` = ?
            ORDER BY `course_order` ASC
        ");

        if (!$stmt) return [];

        $stmt->bind_param("i", $userId);
        $stmt->execute();
        $res = $stmt->get_result();
        $courses = [];
        while ($row = $res->fetch_assoc()) {
            $courses[] = $row;
        }
        $stmt->close();

        // Calculate sequential unlocking
        $curriculum = getStandardCurriculumCourses();
        $isCertified = isEmployeeCertified($userId, $conn);
        if ($isCertified) {
            @$conn->query("
                UPDATE `onboard_employee_courses`
                SET `is_completed` = 1, `status` = 'completed', `progress_percent` = 100, `slides_viewed` = `total_slides`, `completed_at` = COALESCE(`completed_at`, NOW()), `last_synced_at` = NOW()
                WHERE `user_id` = " . (int)$userId . " AND (`is_completed` = 0 OR `status` != 'completed')
            ");
        }
        $previousCompleted = true; // Course 1 starts unlocked

        for ($i = 0; $i < count($courses); $i++) {
            $order = (int)$courses[$i]['course_order'];
            if ($isCertified) {
                $courses[$i]['is_completed'] = 1;
                $courses[$i]['status'] = 'completed';
                $courses[$i]['progress_percent'] = 100;
                $courses[$i]['is_locked'] = false;
                $isComp = true;
            } else {
                $isComp = ((int)$courses[$i]['is_completed'] === 1 || $courses[$i]['status'] === 'completed');
            }
            
            // Enrich with curriculum details
            if (isset($curriculum[$order])) {
                $courses[$i]['cmid'] = $curriculum[$order]['cmid'];
                $courses[$i]['scoid'] = $curriculum[$order]['scoid'];
                $courses[$i]['description'] = $curriculum[$order]['description'];
            }

            if ($order === 1) {
                $courses[$i]['is_locked'] = false;
            } else {
                $courses[$i]['is_locked'] = $isCertified ? false : (!$previousCompleted && !$isComp);
            }

            // Update running completed status for the next course in sequence
            $previousCompleted = $isComp;
        }

        return $courses;
    }
}

if (!function_exists('markEmployeeCourseCompletedByMoodleCourseId')) {
    /**
     * Marks a course completed for an employee strictly by moodle_course_id.
     * Guaranteed single-row update; prevents ID collision with course_order (Finding C-1).
     * Synchronizes status = 'completed', is_completed = 1, progress = 100%, slides_viewed = total_slides,
     * and persists cmi.core.total_time.
     */
    function markEmployeeCourseCompletedByMoodleCourseId(int $userId, int $moodleCourseId, mysqli $conn, ?string $totalTime = null): bool {
        if ($userId <= 0 || $moodleCourseId <= 0) return false;
        ensureEmployeeCoursesInitialized($userId, $conn);

        $stmt = $conn->prepare("
            UPDATE `onboard_employee_courses`
            SET `is_completed` = 1,
                `status` = 'completed',
                `progress_percent` = 100,
                `slides_viewed` = `total_slides`,
                `total_time` = COALESCE(?, `total_time`),
                `completed_at` = COALESCE(`completed_at`, NOW()),
                `last_synced_at` = NOW()
            WHERE `user_id` = ? AND `moodle_course_id` = ?
        ");

        if (!$stmt) return false;

        $stmt->bind_param("sii", $totalTime, $userId, $moodleCourseId);
        $res = $stmt->execute();
        $affected = $stmt->affected_rows;
        $stmt->close();

        // Verify that the row was actually found and updated
        if ($res && $affected === 0) {
            $chkRow = $conn->query("SELECT id, is_completed, status FROM `onboard_employee_courses` WHERE `user_id` = {$userId} AND `moodle_course_id` = {$moodleCourseId} LIMIT 1");
            if (!$chkRow || $chkRow->num_rows === 0) {
                // Row missing; auto-initialize and retry update
                ensureEmployeeCoursesInitialized($userId, $conn);
                $retryStmt = $conn->prepare("
                    UPDATE `onboard_employee_courses`
                    SET `is_completed` = 1,
                        `status` = 'completed',
                        `progress_percent` = 100,
                        `slides_viewed` = `total_slides`,
                        `total_time` = COALESCE(?, `total_time`),
                        `completed_at` = COALESCE(`completed_at`, NOW()),
                        `last_synced_at` = NOW()
                    WHERE `user_id` = ? AND `moodle_course_id` = ?
                ");
                if ($retryStmt) {
                    $retryStmt->bind_param("sii", $totalTime, $userId, $moodleCourseId);
                    $res = $retryStmt->execute();
                    $retryStmt->close();
                }
            } else {
                $rData = $chkRow->fetch_assoc();
                $res = ((int)$rData['is_completed'] === 1 || $rData['status'] === 'completed');
            }
        }

        purgeEmployeeCourseCache($userId);
        return (bool)$res;
    }
}

if (!function_exists('markEmployeeCourseCompletedByOrder')) {
    /**
     * Marks a course completed for an employee strictly by course_order (1 to 10).
     * Guaranteed single-row update; prevents ID collision with moodle_course_id (Finding C-1).
     * Synchronizes status = 'completed', is_completed = 1, progress = 100%, slides_viewed = total_slides,
     * and persists cmi.core.total_time.
     */
    function markEmployeeCourseCompletedByOrder(int $userId, int $courseOrder, mysqli $conn, ?string $totalTime = null): bool {
        if ($userId <= 0 || $courseOrder <= 0) return false;
        ensureEmployeeCoursesInitialized($userId, $conn);

        $stmt = $conn->prepare("
            UPDATE `onboard_employee_courses`
            SET `is_completed` = 1,
                `status` = 'completed',
                `progress_percent` = 100,
                `slides_viewed` = `total_slides`,
                `total_time` = COALESCE(?, `total_time`),
                `completed_at` = COALESCE(`completed_at`, NOW()),
                `last_synced_at` = NOW()
            WHERE `user_id` = ? AND `course_order` = ?
        ");

        if (!$stmt) return false;

        $stmt->bind_param("sii", $totalTime, $userId, $courseOrder);
        $res = $stmt->execute();
        $affected = $stmt->affected_rows;
        $stmt->close();

        // Verify that the row was actually found and updated
        if ($res && $affected === 0) {
            $chkRow = $conn->query("SELECT id, is_completed, status FROM `onboard_employee_courses` WHERE `user_id` = {$userId} AND `course_order` = {$courseOrder} LIMIT 1");
            if (!$chkRow || $chkRow->num_rows === 0) {
                // Row missing; auto-initialize and retry update
                ensureEmployeeCoursesInitialized($userId, $conn);
                $retryStmt = $conn->prepare("
                    UPDATE `onboard_employee_courses`
                    SET `is_completed` = 1,
                        `status` = 'completed',
                        `progress_percent` = 100,
                        `slides_viewed` = `total_slides`,
                        `total_time` = COALESCE(?, `total_time`),
                        `completed_at` = COALESCE(`completed_at`, NOW()),
                        `last_synced_at` = NOW()
                    WHERE `user_id` = ? AND `course_order` = ?
                ");
                if ($retryStmt) {
                    $retryStmt->bind_param("sii", $totalTime, $userId, $courseOrder);
                    $res = $retryStmt->execute();
                    $retryStmt->close();
                }
            } else {
                $rData = $chkRow->fetch_assoc();
                $res = ((int)$rData['is_completed'] === 1 || $rData['status'] === 'completed');
            }
        }

        purgeEmployeeCourseCache($userId);
        return (bool)$res;
    }
}

if (!function_exists('markEmployeeCourseCompleted')) {
    /**
     * Marks a course completed for an employee. Single source of truth.
     * Defaults to moodle_course_id. Strictly single predicate; never uses OR.
     */
    function markEmployeeCourseCompleted(int $userId, int $id, mysqli $conn, string $idType = 'moodle_course_id'): bool {
        if ($idType === 'order') {
            return markEmployeeCourseCompletedByOrder($userId, $id, $conn);
        }
        return markEmployeeCourseCompletedByMoodleCourseId($userId, $id, $conn);
    }
}

if (!function_exists('updateEmployeeCourseProgressByMoodleCourseId')) {
    /**
     * Updates slide progress and bookmarks strictly by moodle_course_id.
     * Guaranteed single-row update. Capped at 99% if not already completed.
     */
    function updateEmployeeCourseProgressByMoodleCourseId(
        int $userId,
        int $moodleCourseId,
        int $progressPercent,
        ?string $slideLocation,
        ?string $suspendData,
        ?string $totalTime,
        mysqli $conn
    ): bool {
        if ($userId <= 0 || $moodleCourseId <= 0) return false;
        ensureEmployeeCoursesInitialized($userId, $conn);

        // Cap in-progress progress to 99% if not completing
        $safeProgress = min(99, max(0, $progressPercent));

        $stmt = $conn->prepare("
            UPDATE `onboard_employee_courses`
            SET `status` = IF(`is_completed` = 1, 'completed', 'in_progress'),
                `progress_percent` = IF(`is_completed` = 1, 100, GREATEST(`progress_percent`, ?)),
                `lesson_location` = COALESCE(?, `lesson_location`),
                `suspend_data` = COALESCE(?, `suspend_data`),
                `total_time` = COALESCE(?, `total_time`),
                `last_synced_at` = NOW()
            WHERE `user_id` = ? AND `moodle_course_id` = ?
        ");

        if (!$stmt) return false;

        $stmt->bind_param("isssii", $safeProgress, $slideLocation, $suspendData, $totalTime, $userId, $moodleCourseId);
        $res = $stmt->execute();
        $stmt->close();

        purgeEmployeeCourseCache($userId);
        return $res;
    }
}

if (!function_exists('updateEmployeeCourseProgressByOrder')) {
    /**
     * Updates slide progress and bookmarks strictly by course_order.
     * Guaranteed single-row update. Capped at 99% if not already completed.
     */
    function updateEmployeeCourseProgressByOrder(
        int $userId,
        int $courseOrder,
        int $progressPercent,
        ?string $slideLocation,
        ?string $suspendData,
        ?string $totalTime,
        mysqli $conn
    ): bool {
        if ($userId <= 0 || $courseOrder <= 0) return false;
        ensureEmployeeCoursesInitialized($userId, $conn);

        // Cap in-progress progress to 99% if not completing
        $safeProgress = min(99, max(0, $progressPercent));

        $stmt = $conn->prepare("
            UPDATE `onboard_employee_courses`
            SET `status` = IF(`is_completed` = 1, 'completed', 'in_progress'),
                `progress_percent` = IF(`is_completed` = 1, 100, GREATEST(`progress_percent`, ?)),
                `lesson_location` = COALESCE(?, `lesson_location`),
                `suspend_data` = COALESCE(?, `suspend_data`),
                `total_time` = COALESCE(?, `total_time`),
                `last_synced_at` = NOW()
            WHERE `user_id` = ? AND `course_order` = ?
        ");

        if (!$stmt) return false;

        $stmt->bind_param("isssii", $safeProgress, $slideLocation, $suspendData, $totalTime, $userId, $courseOrder);
        $res = $stmt->execute();
        $stmt->close();

        purgeEmployeeCourseCache($userId);
        return $res;
    }
}

if (!function_exists('updateEmployeeCourseProgress')) {
    /**
     * Updates slide progress and bookmarks.
     * Defaults to moodle_course_id. Strictly single predicate; never uses OR.
     * CRITICAL RULE: If course is already marked is_completed = 1, it will NEVER be downgraded.
     */
    function updateEmployeeCourseProgress(
        int $userId,
        int $id,
        int $progressPercent,
        ?string $slideLocation,
        ?string $suspendData,
        ?string $totalTime,
        mysqli $conn,
        string $idType = 'moodle_course_id'
    ): bool {
        if ($idType === 'order') {
            return updateEmployeeCourseProgressByOrder($userId, $id, $progressPercent, $slideLocation, $suspendData, $totalTime, $conn);
        }
        return updateEmployeeCourseProgressByMoodleCourseId($userId, $id, $progressPercent, $slideLocation, $suspendData, $totalTime, $conn);
    }
}

if (!function_exists('isEmployeeCertified')) {
    /**
     * UNIVERSAL RULE: If an employee has passed the Induction Assessment (result = 'Passed' or Quiz_score >= 80)
     * or has an issued certificate in onboard_certificate_records, they have 100% GRADUATED.
     * All 10 courses are permanently completed and NO Moodle checks are ever needed for them.
     */
    function isEmployeeCertified(int $userId, mysqli $conn): bool {
        if ($userId <= 0) return false;
        static $certCache = [];
        if (isset($certCache[$userId])) return $certCache[$userId];

        // 1. Check Induction Assessment Attempts (Pillar 2)
        $chkAtt = $conn->prepare("
            SELECT id FROM `onboard_induction_assessment_attempts`
            WHERE `user_id` = ? AND (`result` = 'Passed' OR `Quiz_score` >= 80)
            LIMIT 1
        ");
        if ($chkAtt) {
            $chkAtt->bind_param("i", $userId);
            $chkAtt->execute();
            $res = $chkAtt->get_result();
            if ($res && $res->num_rows > 0) {
                $chkAtt->close();
                $certCache[$userId] = true;
                return true;
            }
            $chkAtt->close();
        }

        // 2. Check onboard_certificate_records (Pillar 2 Certificate Storage)
        $chkCert = $conn->prepare("SELECT id FROM `onboard_certificate_records` WHERE `user_id` = ? LIMIT 1");
        if ($chkCert) {
            $chkCert->bind_param("i", $userId);
            $chkCert->execute();
            $cRes = $chkCert->get_result();
            if ($cRes && $cRes->num_rows > 0) {
                $chkCert->close();
                $certCache[$userId] = true;
                return true;
            }
            $chkCert->close();
        }

        $certCache[$userId] = false;
        return false;
    }
}

if (!function_exists('getEmployeeCompletedCoursesCount')) {
    /**
     * Authoritative count of finished courses (0 to 10).
     * If employee is certified, returns 10 immediately with zero DB query overhead.
     */
    function getEmployeeCompletedCoursesCount(int $userId, mysqli $conn): int {
        if ($userId <= 0) return 0;
        if (isEmployeeCertified($userId, $conn)) {
            return 10;
        }
        ensureOnboardEmployeeCoursesTable($conn);

        $stmt = $conn->prepare("
            SELECT COUNT(*) AS cnt 
            FROM `onboard_employee_courses` 
            WHERE `user_id` = ? AND (`is_completed` = 1 OR `status` = 'completed')
        ");
        if (!$stmt) return 0;

        $stmt->bind_param("i", $userId);
        $stmt->execute();
        $row = $stmt->get_result()->fetch_assoc();
        $stmt->close();

        return (int)($row['cnt'] ?? 0);
    }
}

if (!function_exists('isEmployeeAssessmentUnlocked')) {
    /**
     * Induction Assessment (Pillar 2) unlocks if and only if all 10 courses are completed.
     */
    function isEmployeeAssessmentUnlocked(int $userId, mysqli $conn): bool {
        return getEmployeeCompletedCoursesCount($userId, $conn) >= 10;
    }
}

if (!function_exists('purgeEmployeeCourseCache')) {
    /**
     * Purges cached response files for the employee immediately.
     */
    function purgeEmployeeCourseCache(int $userId): void {
        if ($userId <= 0) return;
        $cacheDir = __DIR__ . '/moodle/cache';
        if (!is_dir($cacheDir)) return;

        $files = glob($cacheDir . '/user_courses_' . $userId . '_*.json');
        if (is_array($files)) {
            foreach ($files as $file) {
                if (is_file($file)) {
                    @unlink($file);
                }
            }
        }
    }
}
