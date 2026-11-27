# Moodle Completion Re-Audit (Version 3)

**Scope.** Static review of the current working-tree changes against `auditversion2.md`. The requested `fixedtversion2.md` filename was not present; the reviewed remediation document is `fixedversion2.md`. No application code, database data, Moodle record, certificate, assessment, cache, or deployment was changed.

## Verdict

The Version 2 remediation correctly closes the canonical ID-collision defect, blocks direct pre-requisite-bypassing assessment launches, removes legacy completion fallback from the launch decision, and gives the canonical course table precedence in the two updated employee display queries.

The completion flow is **not fully security-cleared**: the remaining V2-1 slide-tracking identity-spoofing finding is deliberately accepted in `fixedversion2.md`, but the code does not technically mitigate it. It should remain a documented high-severity accepted risk until signed Moodle callbacks or equivalent authentication are implemented.

## Verified resolved

### V3-1 — C-1 ID collision: resolved

- `api/course_helper.php:227-398` now provides separate Moodle-ID and curriculum-order helper functions.
- Moodle-ID writes use only `WHERE user_id = ? AND moodle_course_id = ?` (`238`, `323`); order writes use only `WHERE user_id = ? AND course_order = ?` (`268`, `365`).
- The old ambiguous `course_order = ? OR moodle_course_id = ?` write predicate is absent.
- Reviewed callers now prefer the exact Moodle-ID methods, including Moodle synchronization, SSO launch verification, slide tracking, legacy client telemetry, and admin synchronization.

**Status:** Fixed. A completion for Moodle course ID 2 can no longer also update curriculum order 2.

### V3-2 — C-2 assessment server-side gate: resolved

- `api/moodle/launch.php:505-517` detects the assessment (course 3 / CMID 4 / assessment module/title) before SSO redirect.
- A non-admin must pass `isEmployeeAssessmentUnlocked()`, which requires all ten canonical course rows completed; otherwise the endpoint returns HTTP 403.

**Status:** Fixed for non-admin direct launcher access. Admin bypass remains a deliberate policy path and needs normal UAT/authorization review.

### V3-3 — Legacy completion no longer unlocks launch: resolved

- `api/modules/complete.php:38-47` records legacy telemetry at 99% with `is_completed = 0`; it no longer client-marks legacy course completion.
- `api/moodle/launch.php` no longer falls back to `onboard_module_progress` for its cached-token invalidation, current-course completion, or prerequisite checks. Those decisions now use canonical course state and live Moodle verification.

**Status:** Fixed for the previously identified launch-unlock route.

### V3-4 — Canonical display precedence: resolved in the updated employee endpoints

- `api/modules/list.php:33-44` and `api/dashboard/summary.php:62-80` now use `ec.id IS NOT NULL` to make `onboard_employee_courses` authoritative whenever its row exists.
- Both endpoints initialize canonical rows before querying, so active employee course displays should not let a legacy row override a matching canonical course row.

**Status:** Fixed for these two endpoints.

### V3-5 — Whitespace finding: resolved

`git diff --check` now completes without trailing-whitespace diagnostics. All 11 modified PHP files pass `php -l` syntax validation.

## Remaining issue

### V3-6 — High: `track_slide.php` still accepts unauthenticated, caller-chosen employee identity

- **Path:** `api/moodle/track_slide.php:54-96`; canonical progress write `211-220`.
- **Evidence:** Without a PHP session, the endpoint accepts `user_id`, `moodle_user_id`, numeric `student_id`, or `username` from the request, resolves that value to an employee, and accepts the request. There is no HMAC/JWT signature validation, shared-secret proof, nonce, expiry, authenticated Moodle server request, or CSRF/session requirement.
- **CORS does not solve it:** The allow-list at `10-32` affects browser CORS behavior only. The endpoint does not reject a direct request with no `Origin` header, and non-browser HTTP clients are not stopped by CORS.
- **Impact:** A caller capable of reaching the endpoint can set another known/guessable employee's bookmarks and progress up to 99%, as well as update reported total-slide metadata. It does not directly mark the course complete; Moodle confirmation still controls canonical completion and unlocks.
- **Status:** Not fixed. `fixedversion2.md:20-30` records this as an operational acceptance due to published SCORM/iframe constraints. That is a business decision, not a technical remediation.
- **Required condition for closure:** Require a verifiable, short-lived Moodle-issued signed callback token bound to the Moodle user, exact CMID/SCOID/course, expiry, and nonce; or require the authenticated employee session plus CSRF protection. Keep anonymous compatibility only behind a separately authenticated Moodle server-side relay.

## Remaining architectural risk

### V3-7 — Medium: legacy progress remains in other views and report-generation writes

- `api/admin/employee_progress.php:699-730` and `api/admin/course_access.php:619-652` still update progress tables while generating admin reports.
- Other admin/report/email/analytics endpoints still query or fall back to `onboard_module_progress`, including `api/admin/employees.php`, `api/admin/dashboard_stats.php`, `api/admin/reports_overview.php`, `api/admin/export_reports.php`, `api/analytics/funnel.php`, `api/assessments/list.php`, and `api/email/recipients.php`.
- This does not reintroduce the C-1 multi-row write defect or the launch unlock defect, but it means the entire application has not yet achieved a strict canonical-only/read-only-report architecture.

**Recommendation:** Keep `onboard_module_progress` as telemetry only; move synchronization out of report GET endpoints; update the remaining consumers to use canonical rows for course completion calculations. Reconcile historic legacy rows before removing fallbacks.

## Production-readiness conclusion

The core false-completion and premature-assessment paths are corrected and syntax-valid. Production sign-off for the whole flow should remain conditional on explicit acceptance of V3-6, or preferably on implementing its signed-callback solution. Database/Moodle state, the 44 certificates, and historic assessment integrity remain unverified because this was a source-only, non-mutating audit.
