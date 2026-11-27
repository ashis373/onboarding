# Moodle Course Completion Audit

**Scope and method.** Read-only source audit of `NEW_ONBOARDING_ARCHITECTURE.md`, the requested Moodle endpoints, `api/admin`, and `src`. No database connection, SQL execution, data change, deployment, or application-code change was performed. Findings below are therefore about executable source paths; the live database schema, actual Moodle 5.2.1 settings/tracks, existing employee rows, the stated 44 certificates, and historic assessment rows were **not inspected** and must be verified in a staging/production read-only review.

## Executive conclusion

The intended design is sound: a ten-row `onboard_employee_courses` pillar, Moodle `passed`/`completed` confirmation, monotonic progress, and assessment isolation. The implementation has a critical ID-domain collision which can complete more than the intended course, and the final assessment has no equivalent server-side prerequisite check in the launcher. These issues can make course counts, unlocks, employee screens, and admin reports disagree with actual Moodle completion.

## Verified ten-course mapping

The canonical curriculum in `api/course_helper.php:getStandardCurriculumCourses()` is:

| Order | Moodle course ID | CMID | SCOID |
| ---: | ---: | ---: | ---: |
| 1 | 2 | 6 | 8 |
| 2 | 4 | 7 | 10 |
| 3 | 5 | 8 | 12 |
| 4 | 8 | 10 | 18 |
| 5 | 6 | 9 | 14 |
| 6 | 9 | 11 | 20 |
| 7 | 10 | 12 | 22 |
| 8 | 11 | 14 | 24 |
| 9 | 12 | 15 | 26 |
| 10 | 13 | 16 | 28 |

Assessment is separately mapped to Moodle course 3 / CMID 4 / SCOID 32 in `api/moodle/courses.php:93-106` and `api/moodle/launch.php:92-121`. This matches the stated two-pillar model. The curriculum's non-numeric course order is distinct from Moodle course IDs, but the completion helper incorrectly treats them as interchangeable (Finding C-1).

## Confirmed issues

### C-1 — Critical: Completion/progress updates can target two courses

- **Paths / functions:**
  - `api/course_helper.php:227-249`, `markEmployeeCourseCompleted()`
  - `api/course_helper.php:257-291`, `updateEmployeeCourseProgress()`
  - SQL predicate at `api/course_helper.php:238` and `api/course_helper.php:280`
- **Exact cause:** Both functions receive `$moodleCourseIdOrOrder` and use:

  ```sql
  WHERE user_id = ? AND (course_order = ? OR moodle_course_id = ?)
  ```

  Every confirmed caller identified in the normal Moodle paths passes a Moodle course ID, not a course order: `api/moodle/courses.php:1305,1307,1875,1878`; `api/moodle/launch.php:718,828`; `api/moodle/sync_user.php:439,441`; `api/admin/employee_progress.php:702,705`; and `api/admin/course_access.php:622,624`.
- **Reproducible source-level effect:** Course ID 2 is both Moodle Course 1 and `course_order = 2`; marking Moodle course 2 complete updates orders 1 and 2. Moodle course 4 updates orders 2 and 4; Moodle 5 updates 3 and 5; Moodle 8 updates 4 and 8; Moodle 6 updates 5 and 6; Moodle 9 updates 6 and 9; Moodle 10 updates 7 and 10. The unique key only prevents duplicate rows; it does not prevent this multi-row `UPDATE`.
- **Database impact:** Incorrect rows receive `is_completed=1`, `status='completed'`, `progress_percent=100`, `completed_at` and `last_synced_at`. The update is persistent and has no provenance field identifying the triggering Moodle event.
- **Production risk:** False sequential unlocks, premature assessment availability, incorrect employee completion percentages, misleading admin counts, and irreversible-looking false history unless manually remediated. **Severity: Critical.**
- **Recommended correction:** Split the API into `markEmployeeCourseCompletedByMoodleCourseId()` and `...ByCourseOrder()` (same for progress), each with one exact predicate. Update all callers to the intended function. In one transaction, run a read-only impact report first, then correct only rows proven affected from Moodle tracks/backups. Do not bulk reset existing rows.

### C-2 — High: Final assessment launch is not server-side gated by all ten courses

- **Paths / functions:** `api/moodle/launch.php:505-535`, `api/moodle/launch.php:537-590`, `api/moodle/launch.php:773-913`; intended checker `api/course_helper.php:322-324`, `isEmployeeAssessmentUnlocked()`.
- **Exact cause:** The launcher creates `$orderedModules` by explicitly excluding titles containing `assessment` or `quiz` (`launch.php:515-520`). Assessment course 3 / CMID 4 therefore does not obtain a `$currentIndex` (`537-590`). The sequential guard only checks a previous course when `$currentIndex > 0` (`777`); no code in this endpoint calls `isEmployeeAssessmentUnlocked()` or counts the ten completed course rows before redirecting to Moodle.
- **Database impact:** None directly from an unauthorised assessment launch, but it can create/alter Moodle assessment tracks and downstream attempt records through other synchronization paths.
- **Production risk:** A user who directly requests the known launch URL (for example course 3 / CMID 4) may bypass client-side assessment locking. With C-1 present, false completions further increase this likelihood. **Severity: High.**
- **Recommended correction:** Before generating any assessment SSO redirect, enforce `isEmployeeAssessmentUnlocked($userId, $conn)` (or an exact `COUNT(*) = 10` on the canonical rows) server-side. Preserve explicit authorized override behavior separately and audit it.

### C-3 — High: `track_slide.php` accepts an unauthenticated user identity from request data

- **Path / function:** `api/moodle/track_slide.php`, identity resolution `41-83`, mutation `146-153` and `201-204`.
- **Exact cause:** When there is no PHP session, the endpoint accepts client-supplied `user_id`, `moodle_user_id`, numeric `student_id`, or username, then writes progress for the resolved account. There is no shared-secret, signed Moodle callback, server-to-server verification, or origin allow-list. The CORS response reflects any supplied origin and permits credentials (`11-18`).
- **Database impact:** An arbitrary caller who can reach the endpoint can update `onboard_modules.total_slides` and another employee's `onboard_employee_courses` progress/bookmark fields. The helper caps this endpoint at 99% and does not itself mark a course completed, so this is not a direct completion-forgery finding.
- **Production risk:** Cross-user progress corruption, inflated progress, cache invalidation load, and altered course metadata. It can also influence screens which consider progress. **Severity: High.**
- **Recommended correction:** Require authenticated server-to-server Moodle requests using a scoped signed token tied to user, course/CMID/SCOID, expiry, and nonce. Reject browser-supplied identity when no session exists; allow only configured Moodle origins; derive mapping server-side and validate the module/course pair.

### C-4 — Medium: Legacy endpoints can create conflicting completion data outside the canonical table

- **Paths / functions:** `api/modules/complete.php:26-35`; legacy fallback reads in `api/moodle/launch.php:697-707`, `api/moodle/launch.php:798-814`; employee/admin display joins in `api/modules/list.php:33-47`, `api/dashboard/summary.php:61-84`, and `api/admin/employee_progress.php:816-841`.
- **Exact cause:** `api/modules/complete.php` only writes 99% to the canonical course table but separately inserts/updates `onboard_module_progress.is_completed=1`. The launcher's completed-course and prerequisite checks then accept `onboard_module_progress` as a fallback, including `progress_percent = 100` for a current-course lock. Multiple display endpoints also combine canonical and legacy values.
- **Database impact:** The two progress tables can represent different completion states for the same employee/course. A legacy completion can affect launch behavior even if Moodle has not confirmed completion.
- **Production risk:** Moodle-authority rule is weakened, and employee/admin views can diverge depending on endpoint. **Severity: Medium.**
- **Recommended correction:** Retire or restrict legacy completion writers. Until removal, legacy state must never qualify a course as complete or unlock a prerequisite; it may be used only as non-authoritative telemetry. Reconcile existing conflicts read-only before changing behavior.

### C-5 — Medium: Admin/report synchronization can write course state merely by viewing data

- **Paths / functions:** `api/admin/employee_progress.php:699-730`, `api/admin/course_access.php:603-652`, `api/moodle/courses.php:1813-1879`.
- **Exact cause:** These read/report endpoints both synchronize local tables. They call C-1's ambiguous completion/progress helpers; the admin endpoints also overwrite legacy `onboard_module_progress` with each fetched live state. `courses.php` additionally performs self-healing updates to `onboard_modules` at `137`, `1851`, and `1855`.
- **Database impact:** Opening a report or loading courses can change completion/progress/catalog data. The admin write paths magnify C-1.
- **Production risk:** Auditability is reduced and concurrent views can race to update local representations. **Severity: Medium.**
- **Recommended correction:** Separate read/report endpoints from an explicit, serialized sync worker. Record source, Moodle attempt, CMID/SCOID, and a monotonic event timestamp for every canonical completion transition.

## Verified protections that work only after C-1 is fixed

- `api/moodle/launch.php:404-456` treats SCORM `cmi.core.lesson_status` of `completed` or `passed` as complete, including a previous passing attempt.
- `api/course_helper.php:273-280` is monotonic for a row already marked complete: slide updates retain `completed` and 100%; progress is otherwise bounded to 99 (`269-270`). `track_slide.php:198-204` also does not declare completion.
- `api/course_helper.php:121` has a unique `(user_id, course_order)` key, and initialization uses `INSERT IGNORE` (`145-160`), preventing duplicate canonical rows by order.
- `api/course_helper.php:322-324` has the correct intended assessment rule (`>= 10`), but C-2 shows it is not used in the SSO assessment launcher.
- `api/moodle/courses.php:2260-2271` writes the per-user file cache atomically and uses a per-user file lock at `415-423`; `course_helper.php:331-344` invalidates those cache files after canonical helper updates.

## Potential risks requiring runtime/database confirmation

These are not asserted as deployed defects.

1. **Moodle API response semantics / multi-SCO packages — Medium.** `verifyMoodleActivityCompletion()` checks one selected SCO (`launch.php:383-457`) and `courses.php` can use course-level `completed`/`progress >=100` (`744`, `1136-1142`, `1873-1875`). Confirm in Moodle 5.2.1 that every mapped SCOID is the completion-bearing SCO for the package and that course-completion criteria cannot mark a learning course complete independently of the required SCO's `passed`/`completed` status.
2. **No database-state verification — High operational risk.** Source inspection cannot determine whether C-1 has already affected existing employees, certification status, certificates, or assessment attempts. The source reads certificates/assessment history separately, but this audit did not query those records. Run the read-only reconciliation plan before any data repair.
3. **Schema/index assumptions — Medium.** `onboard_employee_courses` is created at runtime (`course_helper.php:103-124`) but does not show foreign keys and cannot guarantee the exact deployed schema. Confirm the unique key, indexes, and that no duplicate/invalid historical rows exist.
4. **Cache freshness — Low to Medium.** Cache purging is local filesystem based (`course_helper.php:331-344`) and `courses.php` may serve a valid cache unless a sync parameter is used (`218-225`, `407`). In a multi-node deployment, per-host cache files would not be invalidated across nodes; deployment topology was not available.
5. **Certificate safety — High operational risk.** No certificate data was modified or inspected. Certificate eligibility in the supplied architecture is assessment-based, but a premature assessment launch can create a later certificate path. Confirm the 44 issued certificate records are linked to a passed assessment and preserve them before remediation.

## Completion update trace (caller to final SQL)

1. **Moodle course list sync:** `api/moodle/courses.php` reads Moodle enrollment, SCORM attempts/tracks, recognizes `completed`/`passed`, then calls `markEmployeeCourseCompleted()` at `1305` or `1875`; otherwise it calls `updateEmployeeCourseProgress()` at `1307` or `1878`.
2. **SSO launch validation:** `api/moodle/launch.php:711-719` verifies the selected course from Moodle and calls the completion helper; prerequisite verification follows the same route at `819-829`.
3. **Shared tracking persistence:** `api/moodle/sync_user.php:327-442` derives module state from the enriched Moodle payload and calls the same helpers at `439/441`.
4. **Admin synchronization:** `api/admin/employee_progress.php:699-706` and `api/admin/course_access.php:619-625` call the same helpers while generating/reporting progress.
5. **Slide heartbeat:** `api/moodle/track_slide.php:201-204` calls only `updateEmployeeCourseProgress()` and caps progress to 99; it does not call completion.
6. **Final SQL sink:** Both helpers execute their respective `UPDATE onboard_employee_courses` statements at `api/course_helper.php:232-238` and `273-280`. C-1 is in those common SQL predicates, so it affects all six routes.

## Prioritized correction plan — do not execute without approval

1. **Containment:** Temporarily disable external direct assessment launch and unauthenticated `track_slide.php` requests, while preserving normal employee course access.
2. **Fix C-1 first:** Replace ambiguous helper parameters/predicates with typed exact-ID functions. Add tests covering all ten Moodle IDs and assert exactly one canonical row is updated per completion.
3. **Enforce assessment access at the server:** Add the exact ten-course check in `launch.php` before any course-3 SSO redirect, with a separate audited admin override path.
4. **Make Moodle the only completion authority:** Remove legacy fallbacks from prerequisite/completion decisions and restrict report endpoints to reads; move synchronization to one controlled worker.
5. **Reconcile safely before repair:** Take a backup, then run read-only queries comparing each canonical row to its exact Moodle course/CMID/SCOID and SCORM attempt status. Produce a per-employee correction set; explicitly exclude the 44 certificate holders and all assessment/certificate tables until business approval.
6. **Repair in a transaction after approval:** Correct only proven C-1 collateral rows; retain immutable audit records. Recalculate sequential locks and invalidate caches after the verified repair.
7. **Regression and rollout:** Test normal completion, previous passing SCORM attempt, concurrent tabs, cache invalidation, direct assessment URL, report viewing, and all existing certificate/assessment cases in staging before production deployment.

