# Database Tables Status (Quick Reference)

---

## 🟢 ACTIVE TABLES (Used in Production)

| Table Name | Purpose (In One Line) |
| :--- | :--- |
| **`onboard_employee_courses`** | **Pillar 1**: All 10 SCORM courses (slides, 100% progress, time spent, completed status). |
| **`onboard_induction_assessment_attempts`** | **Pillar 2**: Induction Assessment (score, attempts #1 & #2, Passed/Failed result). |
| **`onboard_certificate_records`** | Permanent certificate numbers (`HL-2026-XXXXX`) and issue dates. |
| **`onboard_certificate_downloads`** | PDF download audit log (who downloaded, IST date/time, IP address). |
| **`onboard_modules`** | Curriculum master list (10 SCORM courses + 1 Assessment module). |
| **`onboard_moodle_users`** | Maps employee Hexa UID to Moodle LMS User ID. |
| **`onboard_employee_deadlines`** | 7-day working deadline cutoffs and manager-approved extensions. |
| **`onboard_settings`** | Global settings (Sequential Locking ON/OFF, Certificate Download switch). |
| **`onboard_course_unlock_overrides`** | Admin manual course unlock overrides. |
| **`onboard_department_heads`** | Department manager emails for assessment lockout notices. |
| **`onboard_email_templates`** | Email templates (welcome, deadlines, lockout alerts). |
| **`onboard_email_logs`** | History of sent system notification emails. |
| **`onboard_moodle_api_logs`** | Telemetry logs for Moodle LMS Web Service calls. |
| **`onboard_error_logs`** | Error logs for debugging system issues. |
| **`user`** | CorHis master employee table (name, email, department, status, joining date). |

---

## 🔴 RETIRED TABLES (NOT Used — Do Not Query)

| Table Name | Why It Is Retired | Replaced By |
| :--- | :--- | :--- |
| **`onboard_module_progress`** | Caused stale caching bugs (73%/91% vs 100%) and race conditions. | **`onboard_employee_courses`** |
| **`onboard_module_sessions`** | 17,000+ raw pings caused database slowdowns. Times migrated to `total_time`. | **`onboard_employee_courses`** |
| **`onboard_assessment_attempts`** | Legacy table without multi-phase audit or lockout features. | **`onboard_induction_assessment_attempts`** |
| **`onboard_study_sessions`** | Deprecated early prototype table. | None (Not needed) |

---

## ⚡ Core Rules

1. **Courses 1 to 10** &rarr; Always use **`onboard_employee_courses`**.
2. **Induction Assessment** &rarr; Always use **`onboard_induction_assessment_attempts`**.
3. **Certified Trainees** &rarr; Must always show **100% completed (11 of 11 modules)** everywhere.
