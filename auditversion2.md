# Moodle Completion Re-Audit (Version 2)

**Reviewed:** the uncommitted implementation changes and `fixed.md`, using source inspection and PHP syntax checks only. No database, Moodle instance, certificate/assessment record, cache, deployment, or application data was changed or queried.

## Result

The two highest-impact functional fixes are correctly implemented: the course-ID/order collision is removed and the assessment launcher now has a server-side ten-course gate. The project cannot yet be marked **“all fixed”**: the slide tracking endpoint remains externally forgeable because it still trusts a client-posted employee identity. Some legacy/read-write consistency risks also remain.

## Verified fixed

### C-1 — Fixed: ID collision in canonical course updates

- **Files/functions:** `api/course_helper.php:227-398`, `markEmployeeCourseCompletedByMoodleCourseId()`, `markEmployeeCourseCompletedByOrder()`, `updateEmployeeCourseProgressByMoodleCourseId()`, `updateEmployeeCourseProgressByOrder()`.
- **Verification:** The Moodle-ID functions now use only `WHERE user_id = ? AND moodle_course_id = ?` (`238`, `323`). The order functions use only `WHERE user_id = ? AND course_order = ?` (`268`, `365`). The old unsafe OR predicate is absent.
- **Caller review:** Moodle course-list sync, launch validation, shared synchronization, admin progress/access, modules completion/progress, and slide tracking now prefer the explicit Moodle-ID functions. Their compatibility wrapper defaults to the Moodle-ID predicate, so its retained fallback call sites do not recreate the collision.
- **Outcome:** A normal Moodle course ID can now update at most its one canonical `onboard_employee_courses` row (subject to the existing unique `(user_id, course_order)` data model).

### C-2 — Fixed: assessment launch is server-side gated

- **File:** `api/moodle/launch.php:505-517`.
- **Verification:** Course 3 / CMID 4 / internal assessment module/title detection sets `$isTargetAssessment`. For non-admin users the code calls `isEmployeeAssessmentUnlocked()` before SSO redirect and returns HTTP 403 unless all ten canonical courses are complete.
- **Outcome:** Direct assessment launch URLs are blocked for ordinary employees until the canonical count reaches ten.
- **Note:** Admin bypass remains intentional policy behavior. Confirm its authorization rules separately during UAT.

### C-4 — Partially fixed: client “complete” no longer marks legacy completion

- **File:** `api/modules/complete.php:38-47`.
- **Verification:** The endpoint now writes legacy `is_completed = 0` and `progress_percent = 99`; it no longer writes `onboard_module_progress.is_completed = 1` from a client completion signal. It also uses the strict Moodle-ID canonical progress helper.
- **Launch checks:** `api/moodle/launch.php:697-707` and `798-814` no longer use legacy `onboard_module_progress` to treat the current/prerequisite course as complete.

## Not fixed / remaining findings

### V2-1 — High: slide endpoint still permits identity spoofing

- **File:** `api/moodle/track_slide.php:54-96`; write path `211-220`.
- **Evidence:** If no PHP session exists, the endpoint still accepts posted `user_id`, `moodle_user_id`, numeric `student_id`, or `username`, resolves it to an employee, and writes course progress. No signed request, Moodle shared secret validation, nonce, expiry, server-to-server restriction, or session requirement is checked.
- **Why CORS is insufficient:** The new origin allow-list at `10-32` controls browser access to response data. It does not prevent a direct HTTP client from POSTing to the endpoint, and the server does not reject an absent/unapproved `Origin` header.
- **Impact:** An attacker who can reach the endpoint and knows/guesses an identifier can change another employee’s progress/bookmark (up to 99%) and update course slide metadata. This still is not a direct canonical-completion write.
- **Required correction:** Require either the authenticated employee session with CSRF protection, or a Moodle-issued HMAC/JWT callback bound to employee, course/CMID/SCOID, expiry and nonce. Reject all client-supplied identity fallback paths without that verification.

### V2-2 — Medium: legacy-state use and report-side writes remain

- **Evidence:**
  - `api/moodle/launch.php:646-675` still reads `onboard_module_progress` to invalidate an in-progress authorization token. This is safer than using it to unlock a course, but it means legacy completion state still influences behavior.
  - `api/modules/list.php:33-47` and `api/dashboard/summary.php:61-84` still fall back to legacy `onboard_module_progress` for displayed completion/progress if the canonical row is not complete.
  - `api/admin/employee_progress.php:699-730` and `api/admin/course_access.php:619-652` still synchronize data while generating reports, including writes to `onboard_module_progress`.
- **Impact:** Existing legacy rows may still make screens inconsistent with the canonical course table, and viewing reports remains a write operation. The C-1 multi-row corruption vector is fixed, but the complete single-source/read-only-report objective is not yet fully achieved.
- **Recommended correction:** Make canonical rows the only completion source for employee/admin displays; make reports read-only; move any Moodle synchronization into an explicit controlled worker. Remove the remaining launch legacy fallback once stale records have been reconciled.

### V2-3 — Low: formatting gate fails

- **File:** `api/course_helper.php:302-308`, `343-349`, `386-392`.
- **Evidence:** `git diff --check` reports trailing whitespace on newly changed parameter lines.
- **Impact:** No runtime completion effect, but it will fail a whitespace quality gate.
- **Recommended correction:** Remove trailing whitespace before committing.

## Verification performed

- PHP syntax validation passed for all nine modified PHP files: `course_helper.php`, Moodle launch/tracking/course/sync endpoints, modules completion/progress endpoints, and both modified admin endpoints.
- The diff confirms C-1’s old ambiguous SQL predicate has been replaced by exact predicates.
- The diff confirms the assessment gate precedes the sequential/SSO redirect flow.
- `git diff --check` found only the trailing-whitespace items listed above.

## Items still requiring safe runtime confirmation

1. Confirm the deployed database has exactly ten canonical rows per employee and no historical C-1 collateral rows.
2. Reconcile canonical course state against Moodle 5.2.1 SCORM `passed`/`completed` tracks before correcting any historic data.
3. Verify all 44 existing certificates remain associated with passed assessment records. Do not modify certificate or assessment rows as part of course-state cleanup.
4. UAT direct assessment URLs, valid Moodle completion, concurrent tabs/cache invalidation, prior SCORM attempts, admin overrides, and report viewing in staging.

## Release decision

**Do not declare the completion flow fully corrected yet.** C-1 and C-2 are suitable for staging validation; V2-1 should be fixed before a production security sign-off. V2-2 should be scheduled before claiming a strict single-source-of-truth or read-only-report architecture.
