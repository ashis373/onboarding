# CorHis Onboarding Architecture: Current Problems & Unified Solution

## 1. Executive Summary (The Core Problem & Solution in One Line)
> **Problem:** Five different APIs (`/api/moodle/courses.php`, `/api/modules/list.php`, `/api/dashboard/summary.php`, `/api/admin/employees.php`, and `/api/admin/employee_progress.php`) calculate course completion using conflicting rules and overlapping SQL joins, causing severe progress and attempt mismatches between Admin and Employee screens.
> 
> **Solution:** Replace the conflicting logic with a single, authoritative table (`onboard_employee_courses`) where `status = 'completed'` (verified by Moodle) is the single driver of truth across all Employee and Admin endpoints.

---

## 2. Analysis of Current Endpoints & Why Discrepancies Happened

### A. Admin Employees Table (`https://corhis.hexalearn.com/onboard/admin/employees`)
* **Endpoint:** `api/admin/employees.php`
* **Why the Discrepancy Happened (The Double-Counting Bug):**
  * The query previously joined progress like this:
    ```sql
    INNER JOIN onboard_modules om 
      ON (om.id = p.module_id OR (om.moodle_cmid > 0 AND om.moodle_cmid = p.module_id))
    ```
  * Because module primary keys (`om.id` from 1 to 11) overlap with Moodle CMIDs (`om.moodle_cmid` from 4 to 16):
    * For example, when `p.module_id = 6`, it matched both `om.id = 6` AND `om.moodle_cmid = 6` (Module 1).
    * This caused individual courses to be **counted twice** in `COUNT(DISTINCT om.id)`.
    * **Result:** Employees who only finished 8 courses (like Subhasmita Behera) were prematurely displayed as **"10 of 10 completed (100%)"** in the Admin table!
* **How It Is Solved:**
  * Join strictly on `om.id = p.module_id`, or in the new architecture:
    ```sql
    SELECT COUNT(*) FROM onboard_employee_courses WHERE user_id = u.uid AND is_completed = 1
    ```
  * With `UNIQUE KEY (user_id, course_order)`, an employee has exactly 10 rows. Double-counting is physically impossible.

---

### B. Admin "View Report" (`https://corhis.hexalearn.com/onboard/admin/employees/{id}/report`)
* **Endpoints:** `api/admin/employee_progress.php` & `api/moodle/assessment_history.php`
* **Why the Discrepancy Happened (The Fake Attempt Bug):**
  1. In `api/moodle/assessment_history.php`:
     ```php
     $userId = $_SESSION['user_id'] ?? null;
     if (!$userId && isset($_GET['uid'])) { $userId = (int)$_GET['uid']; }
     ```
     Because the Admin was logged in, `$_SESSION['user_id']` was already set to the Admin's ID! The code ignored `?uid=26` or `?uid=219` and fetched the **Admin's own test attempt** (`100% Passed - Nov 19, 2026`).
  2. In `api/admin/employee_progress.php`:
     An old legacy fallback queried `onboard_assessment_attempts` instead of strictly checking only `onboard_induction_assessment_attempts`.
* **How It Is Solved:**
  * Prioritize `$_GET['uid']` over `$_SESSION['user_id']`.
  * Strictly query only `onboard_induction_assessment_attempts`. If 0 records exist, it strictly returns **0 Attempts ("Not Attempted")**.

---

### C. Employee Dashboard (`https://corhis.hexalearn.com/onboard/dashboard`)
* **Endpoint:** `api/dashboard/summary.php`
* **Why the Discrepancy Happened:**
  * Used an inline SQL `CASE` statement:
    ```sql
    CASE 
      WHEN p.status IN ('in_progress', 'incomplete', 'suspend', 'browsed') THEN 0
      WHEN p.is_completed = 1 OR p.status IN ('completed', 'passed') THEN 1 
      ELSE 0 
    END AS is_completed
    ```
  * When a SCORM course exited with standard bookmark `suspend`, it downgraded completion back to 0.
* **How It Is Solved:**
  * Reads the verified state directly from `onboard_employee_courses`.

---

### D. Employee Modules List & Details (`https://corhis.hexalearn.com/onboard/modules` & `/modules/2`)
* **Endpoint:** `api/modules/list.php`
* **Why the Discrepancy Happened:**
  * Checked `IFNULL(p.is_completed, 0)` and read deprecated column `p.progress_pct` (often 0), completely ignoring `p.status = 'completed'` or `'passed'`.
  * Used separate PHP sequential unlocking rules that did not match `courses.php`.
* **How It Is Solved:**
  * Reads `onboard_employee_courses` where Course $N$ unlocks strictly when Course $N-1$ has `is_completed = 1`.

---

### E. Learning Journey (`https://corhis.hexalearn.com/onboard/courses`)
* **Endpoint:** `api/moodle/courses.php`
* **Why the Discrepancy Happened:**
  * Calculated progress in memory from live Moodle tracks while caching per-user JSON files. If cache was not invalidated immediately, it showed old progress.
* **How It Is Solved:**
  * Writes to and reads from `onboard_employee_courses`, invalidating the cache immediately upon any status change.

---

### F. Slide Tracking Heartbeat
* **Endpoint:** `api/moodle/track_slide.php`
* **Why the Discrepancy Happened:**
  * Capped progress at 99% and forced `is_completed = 0`. If a delayed heartbeat arrived after Moodle completion, it temporarily reverted the course back to In Progress.
* **How It Is Solved:**
  * Slide pings solely track engagement and bookmark position; they never downgrade a course that is already marked `completed` / `passed`.

---

## 3. The Unified Solution: `onboard_employee_courses` Table

### Dedicated Table Schema
```sql
CREATE TABLE IF NOT EXISTS `onboard_employee_courses` (
  `id` INT AUTO_INCREMENT PRIMARY KEY,
  `user_id` INT NOT NULL,                          -- Employee Hexa UID
  `course_order` TINYINT NOT NULL,                 -- 1 to 10 (Strict Curriculum Sequence)
  `moodle_course_id` INT NOT NULL,                 -- Moodle Course ID (2, 4, 5, 6, 8, 9, 10, 11, 12, 13)
  `course_name` VARCHAR(150) NOT NULL,             -- Official Course Title
  `status` ENUM('not_started', 'in_progress', 'completed') DEFAULT 'not_started',
  `progress_percent` TINYINT DEFAULT 0,            -- 0 to 100%
  `is_completed` TINYINT(1) DEFAULT 0,             -- 1 when completed, 0 otherwise
  `lesson_location` VARCHAR(100) DEFAULT NULL,     -- Resume slide bookmark (e.g. 'Page 17/18')
  `suspend_data` TEXT DEFAULT NULL,                -- Articulate Storyline resume memory
  `total_time` VARCHAR(50) DEFAULT '00:00:00',     -- Time spent inside course
  `completed_at` DATETIME DEFAULT NULL,            -- Exact timestamp when finished
  `last_synced_at` DATETIME DEFAULT NULL,
  
  UNIQUE KEY `uniq_user_course` (`user_id`, `course_order`),
  KEY `idx_user_status` (`user_id`, `is_completed`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
```

---

## 4. How the Admin Side is 100% Solved

1. **Exact Course Count for Admin Employee List (`/admin/employees`)**:
   ```sql
   SELECT 
       u.uid,
       COUNT(CASE WHEN c.is_completed = 1 THEN 1 END) AS completed_cnt
   FROM user u
   LEFT JOIN onboard_employee_courses c ON c.user_id = u.uid
   GROUP BY u.uid
   ```
   * Fast, clean, zero double-counting.
   * If Subhasmita completed 8 courses, the Admin list shows **`8 of 10 completed (80%)`**—exactly matching her actual progress!

2. **Accurate Admin "View Report" (`/admin/employees/{id}/report`)**:
   * Reads from `onboard_employee_courses` for courses &rarr; shows the exact same 8 courses.
   * Reads from `onboard_induction_assessment_attempts` for assessment &rarr; shows **0 Attempts ("Not Attempted")**.
   * Zero fake attempts, zero session ID overlaps.

3. **Sequential Unlocking is Completely Predictable**:
   * Course 1 is always unlocked.
   * Course $N$ unlocks if and only if Course $N-1$ has `is_completed = 1`.
   * Course 10 completed &rarr; Assessment unlocks.

4. **Zero Cache Lag**:
   * As soon as an employee finishes a course or an Admin grants an extension/unlock, the user's cache is purged instantly.

---

## 5. Summary Matrix: Before vs. After

| Feature / Screen | Before (Multi-Table Conflicts) | After (`onboard_employee_courses`) |
| :--- | :--- | :--- |
| **Admin Employee Table** | Double-counted modules (showed 10/10 for 8 courses). | Exactly matches real completions (8 of 10). |
| **Admin View Report** | Showed logged-in Admin's 100% Passed attempt. | Strictly shows the employee's own attempts (or 0 Attempts). |
| **Employee `/courses`** | Could get downgraded to 99% by delayed slide ping. | Once Moodle confirms `passed`, stays 100% Completed. |
| **Employee `/modules`** | Ignored `status = 'completed'` and read `progress_pct = 0`. | Reads verified `is_completed = 1` and 100%. |
| **Dashboard Progress** | Reset to 0% on SCORM `'suspend'` exit. | Retains true completion status permanently. |
