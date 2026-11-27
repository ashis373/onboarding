onboard_assessment_attempts
ACTIVE
0
onboard_certificate_downloads
QA
26
onboard_certificate_records
QA
45
onboard_course_unlock_overrides
QA
12
onboard_department_heads
QA
6
onboard_email_logs
QA
64
onboard_email_templates
QA
4
onboard_employee_deadlines
QA
49
onboard_error_logs
QA
792
onboard_induction_assessment_attempts
QA
49
onboard_module_progress
ACTIVE
574
onboard_module_sessions
ACTIVE
17,515
onboard_modules
ACTIVE
11
onboard_moodle_api_logs
QA
998
onboard_moodle_error_logs
QA
689
onboard_moodle_users
ACTIVE
49
onboard_settings
ACTIVE
5
onboard_smtp_settings
QA
1
user
ACTIVE
161
Database Tables Overview (from _alltabe.md):
Category	Table Name	Purpose / Function
User & Core	user	Main company employee accounts.
	onboard_moodle_users	Maps company employees to their Moodle LMS IDs.
Courses & Progress	onboard_modules	Curriculum definition (the 10 SCORM courses + Assessment).
	onboard_module_progress	Real-time course completion, slide bookmarks & percentages.
	onboard_module_sessions	Forensic study session timestamps and slide checkpoints.
	onboard_course_unlock_overrides	Admin overrides to manually unlock courses out of order.
Assessment & Certs	onboard_induction_assessment_attempts	Primary Table: Assessment scores, attempts & Passed/Failed status.
	onboard_assessment_attempts	Legacy assessment attempts table.
	onboard_certificate_records	Official generated certificate numbers & issue dates.
	onboard_certificate_downloads	Audit log tracking who downloaded their certificate PDF and when.
Deadlines & Access	onboard_employee_deadlines	Cutoff dates, extensions, and deadline lockout flags.
Settings & Mail	onboard_settings	Global settings (e.g. Sequential Locking flag).
	onboard_smtp_settings	Email server SMTP credentials.
	onboard_email_templates	Email notification templates.
	onboard_department_heads	Department manager mapping for email CC notifications.
Logs & Monitoring	onboard_email_logs	History of sent deadline & assessment emails.
	onboard_moodle_api_logs	Telemetry tracking Moodle Web Service calls.
	onboard_moodle_error_logs	Moodle API errors log.
	onboard_error_logs	General system error logs.