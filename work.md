# CorHis Employee Onboarding Workflow & Architecture Guide (`work.md`)

**Platform:** HexaLearn CorHis Onboarding System  
**Rule:** 7 Working Days Completion Window  
**Core Architecture:** 2-Pillar Single Source of Truth (SSOT)  
**Last Updated:** November 2026  

---

## 1. Complete Progression Lifecycle

Every newly enrolled employee must complete the entire onboarding program within **7 Working Days**.

```mermaid
flowchart TD
    Start["1. Employee Enrolled in CorHis"] --> Deadline["2. System Sets 7 Working Days Cutoff<br>(Excludes Saturdays, Sundays & Holidays)<br>11:59:59 PM IST in onboard_employee_deadlines"]
    
    Deadline --> C1["3. Course 1: UNLOCKED 🔓<br>(Courses 2-10 & Assessment LOCKED 🔒)"]
    
    C1 --> CSeq["4. Sequential Course Progression (1 to 10)<br>Course N opens ONLY when Course N-1 is 100% completed<br>Recorded in onboard_employee_courses"]
    
    CSeq --> C10Done["5. All 10 Courses Completed (10/10)"]
    
    C10Done --> AssmOpen["6. Final Induction Assessment UNLOCKS 🔓!"]
    
    AssmOpen --> TakeAssm["7. Employee Takes Assessment<br>(Phase 1, Attempts 1 & 2, Recorded in onboard_induction_assessment_attempts)"]
    
    TakeAssm -->|Score &ge; 80%| Certified["8. 🎓 CERTIFIED & COMPLIANT!<br>HL-2026-XXXXX Certificate Issued<br>Permanent Access Guaranteed (Never Locked)"]
    
    TakeAssm -->|"If 7 Working Days Expire Without Passing"| Locked["⛔ DEADLINE LOCKED<br>Course access blocked at cutoff"]
    Locked --> AdminExt["Admin/Manager reviews on /admin/deadline-locked<br>Can grant Approved Extension Date"]
```

---

## 2. The 7 Working Days Rule

| Parameter | Specification |
| :--- | :--- |
| **Duration** | Exactly **7 Business Days** from enrollment / joining date. |
| **Excluded Days** | Saturdays, Sundays, and official company holidays. |
| **Cutoff Time** | **11:59:59 PM IST** on the 7th working day. |
| **Database Table** | **`onboard_employee_deadlines`** (`deadline_date`, `extended_deadline`). |
| **Certified Immunity** | Any employee who completes all 10 courses and passes the assessment ($\ge 80\%$) is **permanently certified** and **NEVER locked out**. |
| **Expired State** | Incomplete employees past cutoff are locked from launching courses until an Admin grants an extension. |

---

## 3. Course Progression & Master Locks

1. **Sequential Course Locking (`sequential_locking = 1`)**:
   - **Course 1** is open on Day 1.
   - **Courses 2 through 10** are locked with a padlock icon.
   - Course $N$ unlocks automatically when Course $N-1$ reaches **100%** (`is_completed = 1`) in `onboard_employee_courses`.

2. **Final Assessment Master Lock**:
   - The Final Assessment is **LOCKED** while courses completed $< 10$.
   - When all 10 courses reach 100%, the assessment **INSTANTLY UNLOCKS** with a green *"Start Assessment"* button.

---

## 4. The 2-Pillar Database Architecture

```mermaid
graph LR
    subgraph Pillar1["Pillar 1: Courses (1 to 10)"]
        EC["onboard_employee_courses<br>• Slides (18/18, 22/22, 24/24)<br>• Progress: 100%<br>• Status: completed<br>• Total Time: 00:14:39"]
    end

    subgraph Pillar2["Pillar 2: Final Assessment"]
        IAA["onboard_induction_assessment_attempts<br>• Phase 1, Attempts 1 & 2<br>• Quiz_score (e.g. 100%)<br>• Result: Passed / Failed<br>• Lockout flags"]
    end

    subgraph Portals["Unified Synchronization (100% Match)"]
        Admin["Admin Portal<br>(Roster, View Report, Dashboard)"]
        Employee["Employee Portal<br>(Dashboard, Courses, Player)"]
    end

    EC --> Admin
    EC --> Employee
    IAA --> Admin
    IAA --> Employee
```

---

## 5. Active vs. Retired Tables Reference

### 🟢 Active Tables (17 Production Tables)
1. **`onboard_employee_courses`**: **Pillar 1** — 10 SCORM courses tracking (470 rows = 47 users $\times$ 10 courses).
2. **`onboard_induction_assessment_attempts`**: **Pillar 2** — Assessment attempt scores & pass/fail results.
3. **`onboard_certificate_records`**: Permanent official certificate serials (`HL-2026-XXXXX`).
4. **`onboard_certificate_downloads`**: Audit log of certificate PDF downloads.
5. **`onboard_modules`**: Curriculum master list (10 SCORM courses + 1 Assessment).
6. **`onboard_moodle_users`**: Employee Hexa UID to Moodle LMS User ID mapping.
7. **`onboard_employee_deadlines`**: 7-day working deadline cutoffs & extension dates.
8. **`onboard_settings`**: Global flags (`sequential_locking`, `allow_employee_certificate_download`).
9. **`onboard_course_unlock_overrides`**: Admin individual course unlock overrides.
10. **`onboard_department_heads`**: Manager emails for assessment lockout notices.
11. **`onboard_email_templates`**: Notification templates.
12. **`onboard_email_logs`**: Outbound email history.
13. **`onboard_moodle_api_logs`**: Moodle Web Service telemetry.
14. **`onboard_moodle_error_logs`**: Moodle error telemetry.
15. **`onboard_error_logs`**: System error logs.
16. **`onboard_smtp_settings`**: SMTP mail configuration.
17. **`user`**: Primary CorHis employee roster.

### 🔴 Retired Tables (3 Deprecated Tables — Do NOT Query)
1. **`onboard_module_progress`**: Retired. Replaced by `onboard_employee_courses`.
2. **`onboard_module_sessions`**: Retired. Replaced by `onboard_employee_courses.total_time`.
3. **`onboard_assessment_attempts`**: Retired. Replaced by `onboard_induction_assessment_attempts`.

---

## 6. Mathematical Consistency Guarantee

$$\mathbf{10\text{ Courses Done (Pillar 1)}} + \mathbf{1\text{ Assessment Passed (Pillar 2)}} = \mathbf{11\text{ of }11\text{ Modules (100\% Completed)}}$$

Because both the **Admin Portal** and the **Employee Portal** read exclusively from `onboard_employee_courses` and `onboard_induction_assessment_attempts`, all data is **100% synchronized, instantaneous, and mathematically consistent**.
