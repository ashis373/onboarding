-- Migration: Create onboard_employee_courses table
-- Purpose: Pillar 1 of the new Onboarding Architecture (Tracks Courses 1 to 10 with zero double-counting)

CREATE TABLE IF NOT EXISTS `onboard_employee_courses` (
  `id` INT AUTO_INCREMENT PRIMARY KEY,
  `user_id` INT NOT NULL,                          -- Employee Hexa UID
  `course_order` TINYINT NOT NULL,                 -- 1 to 10 (Strict Curriculum Order)
  `moodle_course_id` INT NOT NULL,                 -- Moodle Course ID (2, 4, 5, 6, 8, 9, 10, 11, 12, 13)
  `course_name` VARCHAR(150) NOT NULL,             -- Official Course Title
  `status` ENUM('not_started', 'in_progress', 'completed') DEFAULT 'not_started',
  `progress_percent` TINYINT DEFAULT 0,            -- 0 to 100%
  `is_completed` TINYINT(1) DEFAULT 0,             -- 1 when completed, 0 otherwise
  `slides_viewed` INT DEFAULT 0,                   -- Slides completed by employee
  `total_slides` INT DEFAULT 10,                   -- Canonical total slides in package
  `lesson_location` VARCHAR(100) DEFAULT NULL,     -- Resume slide bookmark (e.g. 'Page 17/18')
  `suspend_data` TEXT DEFAULT NULL,                -- Articulate Storyline resume memory
  `total_time` VARCHAR(50) DEFAULT '00:00:00',     -- Time spent inside course
  `completed_at` DATETIME DEFAULT NULL,            -- Exact timestamp when finished
  `last_synced_at` DATETIME DEFAULT NULL,
  
  UNIQUE KEY `uniq_user_course` (`user_id`, `course_order`),
  KEY `idx_user_status` (`user_id`, `is_completed`),
  KEY `idx_moodle_course` (`moodle_course_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
