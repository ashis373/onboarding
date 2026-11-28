# Database Tables Status (All 20 Tables)

**Total Tables in Database:** 20  
- 🟢 **Active Tables:** 17  
- 🔴 **Retired / Legacy Tables:** 3  

---

## 🟢 1. ACTIVE TABLES (17 Tables — Used in Production)

| # | Table Name | Live Rows | Status | Purpose (In One Line) |
| :-: | :--- | :-: | :-: | :--- |
| 1 | **`onboard_employee_courses`** | 450 | 🟢 Active | **Pillar 1**: All 10 SCORM courses (slides, 100% progress, time spent, completed status). |
| 2 | **`onboard_induction_assessment_attempts`** | 52 | 🟢 Active | **Pillar 2**: Induction Assessment (score, attempts #1 & #2, Passed/Failed result). |
| 3 | **`onboard_certificate_records`** | 46 | 🟢 Active | Permanent official certificate serials (`HL-2026-XXXXX`) and issue dates. |
| 4 | **`onboard_certificate_downloads`** | 30 | 🟢 Active | Audit log of PDF certificate downloads (who downloaded, IST date/time, IP address). |
| 5 | **`onboard_modules`** | 11 | 🟢 Active | Curriculum master list (10 SCORM courses + 1 final Assessment module). |
| 6 | **`onboard_moodle_users`** | 49 | 🟢 Active | Maps employee Hexa UID to Moodle LMS User ID & enrollment sync status. |
| 7 | **`onboard_employee_deadlines`** | 49 | 🟢 Active | 7-day working deadline cutoffs and manager-approved extension dates. |
| 8 | **`onboard_settings`** | 5 | 🟢 Active | Global settings (`sequential_locking` ON/OFF, `allow_employee_certificate_download`). |
| 9 | **`onboard_course_unlock_overrides`** | 13 | 🟢 Active | Admin manual course unlock overrides granted out of sequence. |
| 10 | **`onboard_department_heads`** | 6 | 🟢 Active | Department manager email mapping for assessment lockout notifications. |
| 11 | **`onboard_email_templates`** | 5 | 🟢 Active | HTML notification templates (welcome, deadline reminders, lockout alerts). |
| 12 | **`onboard_email_logs`** | 64 | 🟢 Active | Complete audit history of all automated emails dispatched. |
| 13 | **`onboard_moodle_api_logs`** | 695 | 🟢 Active | Telemetry tracking all Moodle LMS REST Web Service calls and latencies. |
| 14 | **`onboard_moodle_error_logs`** | 699 | 🟢 Active | Log of Moodle LMS Web Service error responses. |
| 15 | **`onboard_error_logs`** | 792 | 🟢 Active | General application and SSO runtime error log. |
| 16 | **`onboard_smtp_settings`** | 1 | 🟢 Active | Mail server SMTP credentials and port configuration. |
| 17 | **`user`** | 161 | 🟢 Active | Master employee roster from CorHis (name, email, department, status, joining date). |

---

## 🔴 2. RETIRED / LEGACY TABLES (3 Tables — Do NOT Query)

| # | Table Name | Live Rows | Status | Why Retired & Replacement |
| :-: | :--- | :-: | :-: | :--- |
| 18 | **`onboard_module_progress`** | 584 | 🔴 Retired | Replaced by **`onboard_employee_courses`**. Caused stale caching bugs (73%/91% vs 100%). |
| 19 | **`onboard_module_sessions`** | 17,727 | 🔴 Retired | Replaced by **`onboard_employee_courses.total_time`**. 17k+ raw rows caused slow queries. |
| 20 | **`onboard_assessment_attempts`** | 0 | 🔴 Retired | Replaced by **`onboard_induction_assessment_attempts`**. Lacked multi-phase audit & lockout rules. |

---

## ⚡ Core Architecture Rules

1. **Courses (1 to 10)** &rarr; Stored and read strictly from **`onboard_employee_courses`** (Table #1).
2. **Assessment (Module 11)** &rarr; Stored and read strictly from **`onboard_induction_assessment_attempts`** (Table #2).
3. **Certified Trainees** &rarr; Must always show **100% completed (11 of 11 modules)** across Admin Roster, Reports, and Dashboard.
