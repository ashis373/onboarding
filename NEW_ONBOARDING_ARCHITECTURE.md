# CorHis New 2-Pillar Onboarding Architecture

## 1. Vision (In One Line)
> A clean, modular system where **Courses** and **Assessment** live in two dedicated tables, guaranteeing that Admin and Employee screens always show 100% identical data.

---

## 2. The Two Dedicated Pillars

```
┌───────────────────────────────────────────────────────────┐
│                    CORHIS ONBOARDING LMS                  │
├─────────────────────────────┬─────────────────────────────┤
│   PILLAR 1: THE 10 COURSES  │   PILLAR 2: THE ASSESSMENT  │
│                             │                             │
│  onboard_employee_courses   │      onboard_induction_     │
│                             │     assessment_attempts     │
├─────────────────────────────┼─────────────────────────────┤
│ • Tracks Courses 1 to 10    │ • Tracks Final Assessment   │
│ • Sequential Unlocking      │ • Attempt 1 & 2 Scores      │
│ • Slide Bookmarks & Resume  │ • Passing Score (>= 80%)    │
│ • Exactly 10 rows / employee│ • Certificate Generation    │
└─────────────────────────────┴─────────────────────────────┘


## 3. Pillar 1: `onboard_employee_courses` Schema

```sql
CREATE TABLE IF NOT EXISTS `onboard_employee_courses` (
  `id` INT AUTO_INCREMENT PRIMARY KEY,
  `user_id` INT NOT NULL,                          -- Employee Hexa UID
  `course_order` TINYINT NOT NULL,                 -- 1 to 10 (Strict Curriculum Order)
  `moodle_course_id` INT NOT NULL,                 -- Moodle Course ID (2, 4, 5, 6, 8, 9, 10, 11, 12, 13)
  `course_name` VARCHAR(150) NOT NULL,             -- Course Name
  `status` ENUM('not_started', 'in_progress', 'completed') DEFAULT 'not_started',
  `progress_percent` TINYINT DEFAULT 0,            -- 0 to 100%
  `is_completed` TINYINT(1) DEFAULT 0,             -- 1 when Moodle confirms completed/passed
  `lesson_location` VARCHAR(100) DEFAULT NULL,     -- Resume slide bookmark (e.g. 'Page 17/18')
  `suspend_data` TEXT DEFAULT NULL,                -- Storyline resume memory
  `total_time` VARCHAR(50) DEFAULT '00:00:00',     -- Time spent inside course
  `completed_at` DATETIME DEFAULT NULL,            -- Exact timestamp when finished
  `last_synced_at` DATETIME DEFAULT NULL,
  
  UNIQUE KEY `uniq_user_course` (`user_id`, `course_order`),
  KEY `idx_user_status` (`user_id`, `is_completed`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
```

---

## 4. The Single Source of Truth Checks (Exact Query Logic)

Every screen and background worker runs the **same exact check**:

### Check 1: Course Completion (The Pure & Simple Trigger)
* **Rule**: No complex slide checks or conflicting formulas needed.
* **Condition**: If `cmi.core.lesson_status` is `'passed'` OR `'completed'`:
  * Automatically set: **`is_completed = 1`**
  * Automatically set: **`status = 'completed'`**
  * Automatically set: **`progress_percent = 100`**
* All screens (Admin Table, View Report, Employee Screen) instantly reflect **✓ Completed (100%)**.

```sql
UPDATE onboard_employee_courses 
SET status = 'completed', 
    is_completed = 1, 
    progress_percent = 100, 
    completed_at = NOW() 
WHERE user_id = ? AND course_order = ?
  AND ? IN ('passed', 'completed');
```

### Check 2: Sequential Unlocking (The Next-Course Rule)
* **Course 1**: Always unlocked (`is_locked = false`).
* **Course $N$ (Courses 2 to 10)**:
  ```sql
  -- Course N unlocks IF AND ONLY IF Course (N - 1) is completed:
  SELECT is_completed 
  FROM onboard_employee_courses 
  WHERE user_id = ? AND course_order = (N - 1);
  ```
  * If `is_completed = 1` &rarr; Course $N$ is **UNLOCKED** (Playable).
  * If `is_completed = 0` &rarr; Course $N$ is **LOCKED** (*"Complete Course (N-1) to unlock"*).

### Check 3: Admin Employee Table Progress Count (`/admin/employees`)
```sql
-- Single, clean COUNT query (Zero double-counting, executes in <1ms):
SELECT 
    u.uid,
    COUNT(CASE WHEN c.is_completed = 1 THEN 1 END) AS courses_completed_cnt
FROM user u
LEFT JOIN onboard_employee_courses c ON c.user_id = u.uid
GROUP BY u.uid;
```
* **Result**: Displays exactly e.g. **`8 of 10 completed (80%)`**, matching the Employee screen 100%.

### Check 4: Final Induction Assessment Unlock Check
```sql
-- Assessment unlocks ONLY when all 10 learning courses are completed:
SELECT COUNT(*) AS done_cnt 
FROM onboard_employee_courses 
WHERE user_id = ? AND is_completed = 1;
```
* If `done_cnt == 10` &rarr; Assessment **UNLOCKS** (Ready for Attempt 1).
* If `done_cnt < 10` &rarr; Assessment **LOCKED** (*"Complete all 10 courses to take assessment"*).

### Check 5: Certified & Certificate Download Eligibility Check
```sql
-- Certificate strictly requires passing the Induction Assessment:
SELECT id, Quiz_score, result, attempted_at 
FROM onboard_induction_assessment_attempts 
WHERE user_id = ? AND (result = 'Passed' OR Quiz_score >= 80)
LIMIT 1;
```
* If found &rarr; Status is **`Certified`** and Certificate PDF Download is **ENABLED**.
* If not found &rarr; Status is **`Pending Assessment`**.

---

## 5. Core Operating Rules

1. **Strict 10 Courses per Employee**:
   * Enforced by `UNIQUE KEY (user_id, course_order)` &rarr; impossible to double-count.
2. **Moodle Authoritative Completion**:
   * Course is marked `is_completed = 1` **only** when Moodle confirms `cmi.core.lesson_status = passed` or `completed`.
   * Slide views act as a recovery check, never premature completion.
3. **Zero Cache Lag**:
   * Whenever `status` changes, the employee's cached JSON file is purged immediately.
4. **All Endpoints Read from this Single Table**:
   * Employee `/courses`, Employee `/modules`, Employee `/dashboard`, and Admin `/admin/employees` all read from `onboard_employee_courses`.

---

## 6. Rollout Strategy (Zero Risk)

* **Current Batch 1 (47 Enrolled)**:
  * 44 already certified &rarr; **100% protected and untouched**.
  * Remaining 3 (Rajan, Anil, Trupti) take assessment on current stable production.
* **New Incoming Enrollees**:
  * New hires enroll fresh into `onboard_employee_courses` and follow the clean 1-to-10 roadmap.
