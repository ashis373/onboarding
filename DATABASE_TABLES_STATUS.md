# Database Tables Status & Usage Guide
**Platform:** CorHis Employee Onboarding System  
**Architecture:** 2-Pillar Single Source of Truth (SSOT)  
**Last Updated:** November 2026  

---

## 📌 Executive Summary

To maintain **100% mathematical consistency** across the Admin Roster, Individual Employee Reports, Trainee Dashboard, and SCORM Player, the database relies strictly on a modern **2-Pillar architecture**:
- **Pillar 1 (`onboard_employee_courses`)**: Single Source of Truth for all 10 SCORM Courses.
- **Pillar 2 (`onboard_induction_assessment_attempts`)**: Single Source of Truth for Final Induction Assessment & Attempts.

All older legacy tables that previously caused race conditions, caching mismatches (e.g. 91% vs 100%), or split-brain tracking are **permanently retired**.

---

## 🟢 PART 1: ACTIVE TABLES (Currently Used in Production)

| Table Name | Pillar / Role | What It Stores & How It Is Used | Primary Endpoints |
| :--- | :---: | :--- | :--- |
| **`onboard_employee_courses`** | **Pillar 1 (Core)** | **Single Source of Truth for Courses 1 to 10.** Tracks canonical slides (e.g., 18/18, 24/24), 100% progress, status (`completed`), active time spent, started/completed timestamps. | `api/admin/employees.php`<br>`api/admin/employee_progress.php`<br>`api/moodle/courses.php`<br>`api/moodle/track_slide.php`<br>`api/modules/complete.php` |
| **`onboard_induction_assessment_attempts`** | **Pillar 2 (Core)** | **Single Source of Truth for Induction Assessment.** Tracks every attempt (Phase 1, Attempt 1 & 2), `Quiz_score`, result (`Passed` / `Failed`), lockout flag, and completion timestamps. | `api/admin/assessment_results.php`<br>`api/admin/certificates.php`<br>`api/admin/employee_progress.php`<br>`api/moodle/track_assessment.php`<br>`api/moodle/assessment_history.php` |
| **`onboard_certificate_records`** / `onboard_certificates` | **Certificates** | **Permanent Official Certificate Records.** Generates unique serials (`HL-2026-00001`), issue dates, candidate details. Protected against re-issuance or number changes. | `api/certificate_helper.php`<br>`api/admin/certificates.php`<br>`api/admin/verify_certificate.php` |
| **`onboard_certificate_downloads`** / `onboard_certificate_audit` | **Audit** | **Certificate Download Audit Log.** Records every time an employee or admin downloads a certificate PDF (download timestamp in IST, IP address, user ID). | `api/certificate_helper.php`<br>`api/moodle/track_certificate_download.php` |
| **`onboard_modules`** | **Curriculum** | **Master Curriculum Definition.** Defines the 10 SCORM courses + 1 Assessment module, canonical slide counts, passing scores, Moodle course IDs (`moodle_course_id`), and sequence order. | `api/admin/courses_overview.php`<br>`api/moodle/courses.php`<br>`api/dashboard/summary.php` |
| **`onboard_moodle_users`** | **Identity** | **User LMS Mapping.** Links CorHis Hexa employee `uid` to Moodle LMS `moodle_user_id`, tracking enrollment and sync status. | `api/moodle/client.php`<br>`api/moodle/sync_user.php`<br>`api/moodle/launch.php` |
| **`onboard_employee_deadlines`** | **Access Control** | **7-Day Working Deadline & Cutoff Tracking.** Stores base deadlines (7 working days excluding weekends/holidays) and approved manager extensions (`extended_deadline`). | `api/deadline_helper.php`<br>`api/admin/deadline_locked_employees.php`<br>`api/admin/extend_deadline.php` |
| **`onboard_settings`** | **Configuration** | **System Key-Value Settings.** Stores master flags like `sequential_locking` (ON/OFF), `allow_employee_certificate_download`, and passing score thresholds. | `api/admin/toggle_sequential_locking.php`<br>`api/admin/settings_data.php`<br>`api/moodle/launch.php` |
| **`onboard_course_unlock_overrides`** | **Access Control** | **Manual Admin Course Unlocks.** Stores single-course manual unlock exceptions granted by administrators out of sequential order. | `api/admin/course_access.php`<br>`api/moodle/courses.php`<br>`api/moodle/launch.php` |
| **`onboard_department_heads`** | **Notifications** | **Department Manager Email Routing.** Maps company department IDs to manager email addresses for escalation and lockout notifications. | `api/moodle/track_assessment.php`<br>`api/admin/assessment_results.php` |
| **`onboard_email_templates`** | **Notifications** | **HTML Email Templates.** Stores dynamic notification templates for welcome onboarding, deadline reminders, and assessment lockout alerts. | `api/admin/emails.php`<br>`api/moodle/track_assessment.php` |
| **`onboard_email_logs`** | **Audit** | **Mail History.** Logs every automated email dispatched by the system (recipient, subject, status, timestamp). | `api/admin/emails.php` |
| **`onboard_moodle_api_logs`** | **Telemetry** | **API Call History.** Logs web service requests to Moodle (endpoint, payload size, latency, response status). | `api/moodle/api_usage_logger.php`<br>`api/admin/api_usage.php` |
| **`onboard_error_logs`** | **Monitoring** | **System Error Logs.** Stores caught runtime exceptions and SSO errors for debugging. | `api/moodle/error_logger.php`<br>`api/admin/settings_data.php` |
| **`user`** *(Parent CorHis)* | **Core Profile** | **Employee Profiles.** Authoritative employee record (`uid`, `emp_code`, `firstname`, `lastname`, `personal_email`, `department`, `status`, `joiningdate`). | All employee & admin endpoints |

---

## 🔴 PART 2: RETIRED TABLES (Do NOT Use in Any Code)

| Retired Table Name | Previous Role | Why It Was Retired | Replaced By | Current Code Status |
| :--- | :--- | :--- | :--- | :---: |
| **`onboard_module_progress`** | Slide bookmarks & module status | Caused split-brain data collisions, stale 91% cache bugs, and race conditions between SCORM pings and Moodle sync. | **`onboard_employee_courses`** (Pillar 1) | **0 active queries** (Retired) |
| **`onboard_module_sessions`** | Raw session heartbeats | Excessive database rows (17,000+ entries) causing slow SQL queries. All historical time migrated into `total_time`. | Handled in-memory; aggregated into **`onboard_employee_courses`** | **0 active queries** (Retired) |
| **`onboard_assessment_attempts`** | Early quiz attempts table | Did not support 2-phase assessment auditing, permanent result flags, or locking mechanisms. | **`onboard_induction_assessment_attempts`** (Pillar 2) | **0 active queries** (Retired) |
| **`onboard_study_sessions`** | Legacy study sessions | Abandoned in early development. | None (Not needed) | **0 active queries** (Returns `[]`) |

---

## 🏗️ Architecture Rulebook for Developers

1. **For Courses (1 to 10)**:
   - Always query and write to **`onboard_employee_courses`**.
   - NEVER query `onboard_module_progress`.

2. **For Final Assessment**:
   - Always query and write to **`onboard_induction_assessment_attempts`**.
   - A candidate is certified if `result = 'Passed' OR Quiz_score >= 80`.
   - NEVER query `onboard_assessment_attempts`.

3. **For Overall Completion Math**:
   - An employee has completed onboarding when:
     - All 10 courses in `onboard_employee_courses` have `is_completed = 1` or `status = 'completed'`.
     - AND the employee has a passing row in `onboard_induction_assessment_attempts`.
   - Certified employees **must always display 100% (11 of 11 modules)** across Admin Roster, Reports, and Dashboard.
