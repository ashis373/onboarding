# CorHis Onboarding Architecture (Single Source of Truth)

## 1. Architectural Overview & Vision
The CorHis Onboarding platform enforces a strictly partitioned **2-Pillar Single Source of Truth Architecture**. This eliminates all data divergence, double-counting, split-brain state, and Moodle API rate limiting by completely separating Course Curriculum tracking from Final Induction Assessment tracking.

Admin dashboards, employee learning roadmaps, export reports, and certificate generators read from the exact same tables with 100% mathematical consistency.

```
┌─────────────────────────────────────────────────────────────────────────────┐
│                       CORHIS ONBOARDING SYSTEM ARCHITECTURE                  │
├──────────────────────────────────────┬──────────────────────────────────────┤
│    PILLAR 1: THE 10 SCORM COURSES    │    PILLAR 2: INDUCTION ASSESSMENT    │
│     `onboard_employee_courses`       │`onboard_induction_assessment_attempts`│
├──────────────────────────────────────┼──────────────────────────────────────┤
│ • Strict 10 courses per employee     │ • Tracks Final Induction Assessment  │
│ • Sequential prerequisite unlocking  │ • Attempt 1 & 2 tracking (phase 1/2) │
│ • Progress %, slide bookmarks        │ • Passing score threshold (>= 80%)   │
│ • Embedded canonical slide counts    │ • Result: 'Passed' or 'Failed'       │
│ • Zero Moodle API calls for slides   │ • Prerequisite: 10/10 courses done   │
│ • Protected certified graduation     │ • Governs Certificate qualification  │
└──────────────────────────────────────┴──────────────────────────────────────┘
```

---

## 2. Canonical Curriculum Specification (Courses 1 to 10)

Slide counts and Moodle course IDs are canonicalized and embedded directly in [`api/course_helper.php`](api/course_helper.php). SCORM API is never called to recalculate slide counts:

| Course Order | Moodle Course ID | CMID | SCOID | Canonical Course Title | Canonical Slides | Passing Criteria |
| :---: | :---: | :---: | :---: | :--- | :---: | :--- |
| **Course 1** | **2** | 6 | 8 | Employee Onboarding 1 SCORM | **18 slides** | Lesson status `passed`/`completed` OR 18/18 slides |
| **Course 2** | **4** | 7 | 10 | Work Rules and Work Life M-2 | **18 slides** | Lesson status `passed`/`completed` OR 18/18 slides |
| **Course 3** | **5** | 8 | 12 | Leave & Holidays | **22 slides** | Lesson status `passed`/`completed` OR 22/22 slides |
| **Course 4** | **8** | 9 | 14 | Travel Policy | **24 slides** | Lesson status `passed`/`completed` OR 24/24 slides |
| **Course 5** | **6** | 10 | 16 | Appraisal Process | **19 slides** | Lesson status `passed`/`completed` OR 19/19 slides |
| **Course 6** | **9** | 11 | 18 | Separation Policy | **20 slides** | Lesson status `passed`/`completed` OR 20/20 slides |
| **Course 7** | **10** | 12 | 20 | ISMS and NDA Policy | **18 slides** | Lesson status `passed`/`completed` OR 18/18 slides |
| **Course 8** | **11** | 13 | 22 | POSH Policy | **18 slides** | Lesson status `passed`/`completed` OR 18/18 slides |
| **Course 9** | **12** | 14 | 24 | Equal Opportunity and Whistle Blower Policy | **10 slides** | Lesson status `passed`/`completed` OR 10/10 slides |
| **Course 10** | **13** | 15 | 26 | Email and Internet Policy | **24 slides** | Lesson status `passed`/`completed` OR 24/24 slides |
| **Assessment**| **3** | - | - | **HexaLearn Induction Assessment** | **Pillar 2** | Quiz score &ge; 80% (Attempt 1 or 2) |

---

## 3. Database Schema Definitions

### Pillar 1: `onboard_employee_courses`
Stores exactly 10 sequential records per enrolled employee (`UNIQUE KEY (user_id, course_order)`).

```sql
CREATE TABLE IF NOT EXISTS `onboard_employee_courses` (
  `id` INT AUTO_INCREMENT PRIMARY KEY,
  `user_id` INT NOT NULL,                          -- Employee Hexa UID
  `course_order` TINYINT NOT NULL,                 -- 1 to 10 (Strict Curriculum Order)
  `moodle_course_id` INT NOT NULL,                 -- Moodle Course ID (2, 4, 5, 8, 6, 9, 10, 11, 12, 13)
  `course_name` VARCHAR(150) NOT NULL,             -- Official Title
  `status` ENUM('not_started', 'in_progress', 'completed') DEFAULT 'not_started',
  `progress_percent` TINYINT DEFAULT 0,            -- 0 to 100%
  `is_completed` TINYINT(1) DEFAULT 0,             -- 1 when completed, 0 otherwise
  `slides_viewed` INT DEFAULT 0,                   -- Slides viewed by trainee
  `total_slides` INT DEFAULT 10,                   -- Canonical package slide total
  `lesson_location` VARCHAR(100) DEFAULT NULL,     -- SCORM bookmark (e.g. 'Slide 17')
  `suspend_data` TEXT DEFAULT NULL,                -- Articulate Storyline resume memory
  `total_time` VARCHAR(50) DEFAULT '00:00:00',     -- Accumulated study time
  `completed_at` DATETIME DEFAULT NULL,            -- Timestamp of completion
  `last_synced_at` DATETIME DEFAULT NULL,
  
  UNIQUE KEY `uniq_user_course` (`user_id`, `course_order`),
  KEY `idx_user_status` (`user_id`, `is_completed`),
  KEY `idx_moodle_course` (`moodle_course_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
```

### Pillar 2: `onboard_induction_assessment_attempts`
Stores every attempt taken for the final Induction Assessment (Course 3 in Moodle).

```sql
CREATE TABLE IF NOT EXISTS `onboard_induction_assessment_attempts` (
  `id` INT(11) NOT NULL AUTO_INCREMENT PRIMARY KEY,
  `user_id` INT(11) NOT NULL,                      -- Employee Hexa UID
  `emp_code` VARCHAR(50) DEFAULT NULL,             -- HL Employee Code (e.g. HL107)
  `emp_name` VARCHAR(150) NOT NULL,                -- Full Name
  `ofc_mail` VARCHAR(100) NOT NULL,                -- Official Email
  `department_id` INT(10) DEFAULT NULL,
  `department_name` VARCHAR(100) DEFAULT NULL,
  `course_id` INT(11) NOT NULL DEFAULT 3,          -- Assessment Moodle Course ID
  `module_id` INT(11) DEFAULT NULL,
  `student_id` VARCHAR(100) DEFAULT NULL,
  `phase` INT(11) NOT NULL DEFAULT 1,              -- 1 = Initial Cycle, 2 = Admin Re-attempt
  `attempt` INT(11) NOT NULL DEFAULT 1,            -- Storyline attempt counter (1, 2)
  `Quiz_score` DECIMAL(5,2) NOT NULL DEFAULT 0.00, -- Score achieved
  `passing_score` INT(11) NOT NULL DEFAULT 80,     -- Standard threshold (80)
  `result` ENUM('Passed', 'Failed') NOT NULL,      -- Passed if score >= 80, Failed if < 80
  `is_locked` TINYINT(1) NOT NULL DEFAULT 0,       -- 1 if locked after 2 failed attempts
  `email_sent` TINYINT(1) NOT NULL DEFAULT 0,
  `attempted_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,

  INDEX `idx_user_id` (`user_id`),
  INDEX `idx_result` (`result`),
  INDEX `idx_quiz_score` (`Quiz_score`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
```

### SSO & User Bridge: `onboard_moodle_users`
Maps HexaLearn platform employees to Moodle LMS user accounts. Defines who is enrolled in Onboarding.

```sql
CREATE TABLE IF NOT EXISTS `onboard_moodle_users` (
  `id` INT AUTO_INCREMENT PRIMARY KEY,
  `hexa_uid` INT NOT NULL UNIQUE,                  -- Company user.uid
  `username` VARCHAR(100) NOT NULL,
  `moodle_user_id` INT NOT NULL,                   -- Moodle mdl_user.id
  `sync_status` VARCHAR(50) DEFAULT 'Linked',
  `last_synced_at` DATETIME DEFAULT CURRENT_TIMESTAMP,
  INDEX `idx_moodle_user_id` (`moodle_user_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
```

### Certificates: `onboard_certificate_records` & `onboard_certificate_downloads`
```sql
-- Official generated certificates:
CREATE TABLE IF NOT EXISTS `onboard_certificate_records` (
  `id` INT AUTO_INCREMENT PRIMARY KEY,
  `user_id` INT NOT NULL UNIQUE,
  `certificate_number` VARCHAR(50) NOT NULL UNIQUE, -- e.g. HL-2026-00001
  `emp_code` VARCHAR(50) DEFAULT NULL,
  `emp_name` VARCHAR(150) NOT NULL,
  `quiz_score` DECIMAL(5,2) NOT NULL,
  `attempt_number` INT NOT NULL DEFAULT 1,
  `passed_at` DATETIME NOT NULL,
  `issued_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Download audit log:
CREATE TABLE IF NOT EXISTS `onboard_certificate_downloads` (
  `id` INT AUTO_INCREMENT PRIMARY KEY,
  `certificate_number` VARCHAR(50) NOT NULL,
  `user_id` INT NOT NULL,
  `downloaded_by` INT NOT NULL,
  `emp_code` VARCHAR(50) DEFAULT NULL,
  `emp_name` VARCHAR(150) DEFAULT NULL,
  `ip_address` VARCHAR(45) DEFAULT NULL,
  `downloaded_at` DATETIME DEFAULT CURRENT_TIMESTAMP
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
```

---

## 4. Universal Business Rules

### Rule 1: The 47 Certified Employees Permanent Protection
Any employee who has passed the Induction Assessment (`result = 'Passed' OR Quiz_score >= 80` in `onboard_induction_assessment_attempts`) or has an issued certificate in `onboard_certificate_records` is **permanently graduated**:
- All 10 courses in `onboard_employee_courses` are locked at `100% completed` (`is_completed = 1`, `status = 'completed'`).
- `slides_viewed` matches `total_slides` exactly (`18/18`, `22/22`, `24/24`, etc.).
- **Zero Moodle API calls** are ever made for certified employees.
- Their status can never be overwritten, downgraded, or recalculated.

### Rule 2: Sequential Unlocking (Course N requires Course N-1)
- **Course 1**: Always unlocked.
- **Courses 2 through 10**:
  ```sql
  SELECT is_completed FROM onboard_employee_courses 
  WHERE user_id = ? AND course_order = (N - 1);
  ```
  - `is_completed = 1` &rarr; Course $N$ is **Unlocked**.
  - `is_completed = 0` &rarr; Course $N$ is **Locked** (*"Complete previous course to unlock"*).

### Rule 3: Final Induction Assessment Unlock Gate
The Induction Assessment (Course 3) can **only** be launched when all 10 learning courses are complete:
```sql
SELECT COUNT(*) AS done_cnt FROM onboard_employee_courses 
WHERE user_id = ? AND is_completed = 1;
```
- `done_cnt == 10` &rarr; Assessment **Unlocked**.
- `done_cnt < 10` &rarr; Assessment **Locked** (blocked with HTTP 403 on backend).

---

## 5. Retired Tables (Completely Disconnected)

The following tables have been completely **retired** from the PHP backend code. There are **zero reads** and **zero writes** to them:

| Retired Table | Previous Usage | Replacement in New Architecture | Current Code Status |
| :--- | :--- | :--- | :---: |
| **`onboard_module_progress`** | Split-brain course progress & completions | `onboard_employee_courses` (Pillar 1) | **0 reads, 0 writes** across all PHP files |
| **`onboard_module_sessions`** | 17,722 rows of study session logs | Handled in-memory / non-blocking telemetry | **0 reads, 0 writes** across all PHP files |
| **`user_certificates`** | Misnamed certificate table | `onboard_certificate_records` | **0 occurrences** (purged from codebase) |

---

## 6. Zero-Downtime Migration Execution Summary

The migration was performed live on production (`u413479707_corhis`) using the standalone script [`api/migrate_certified_to_courses.php`](api/migrate_certified_to_courses.php):

* **Total Certified Employees Identified:** `47`
* **Total Course Records Created:** `470 rows` (47 &times; 10 courses)
* **Status:** `completed` (100%)
* **Slide Verification:** Exactly canonical (`18/18`, `22/22`, `24/24`, `19/19`, `20/20`, `18/18`, `18/18`, `10/10`, `24/24`)
* **Downtime Faced:** **0 seconds**
