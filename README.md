# Student Management System

[![Laravel CI](https://github.com/sasirubandara/student-management-system/actions/workflows/ci.yml/badge.svg?branch=main)](https://github.com/sasirubandara/student-management-system/actions/workflows/ci.yml)

A web-based Student Management System built with PHP and Laravel. The application provides student and teacher management, academic year and term management, academic class and subject management, class-subject assignments, teacher-class-subject assignments, student enrollment management, student promotion and academic progression, academic timetable and scheduling management, examination timetable and scheduling integration, subject-based attendance management, examination and grade management, academic reports, student CSV import and export, student document management, in-app notifications, audit logs and activity history, a versioned read-only REST API with Laravel Sanctum token authentication, authentication, role-based authorization, administrator-controlled user account management, advanced search and filtering, dashboard analytics, and centralized application settings and configuration management.

This project is developed incrementally as a learning and software development portfolio project, with an emphasis on maintainable code, application security, automated testing, and professional Git workflows. The application includes a secure asynchronous academic PDF/XLSX export backend and user-facing Export Center, dedicated Linux report export integration tests, and automated MySQL scheduling concurrency regression tests.

## Stable Release

**v1.0.0** — initial stable software distribution. Obtain the tagged source and verified production package from [GitHub Releases](https://github.com/sasirubandara/student-management-system/releases/tag/v1.0.0). See the [changelog](CHANGELOG.md), [release distribution guide](docs/release-distribution.md) and [release readiness checklist](docs/release-readiness.md). The release is not a live production deployment or institutional acceptance certification.

## Features

### Student Management

- Register new students.
- View all registered students.
- View individual student profiles.
- Edit student information.
- Search students by student number, first name, last name, and email.
- Paginate student records.
- Archive students using soft deletes.
- View archived student records.
- Restore archived students.
- Maintain student registration dates and record statuses.

### Student CSV Import and Export

- Import multiple student records using CSV files.
- Download a blank CSV template containing the required and optional columns.
- Validate CSV headers and individual student records before importing.
- Report invalid rows and duplicate student numbers.
- Continue importing valid records when other rows contain errors.
- Default student status to Active when the status column is omitted or empty.
- Prevent duplicate student numbers, including those belonging to archived students.
- Export active student records as CSV files.
- Export student records using the current search criteria.
- Apply field-specific CSV formatting to mitigate spreadsheet formula interpretation.
- Apply existing student authorization policies to import, template download, and export operations.
- Display import summaries and row-level error messages.
- Reuse the existing student database table without introducing additional database tables.

**CSV column requirements**

Required columns:

- `student_number`
- `first_name`
- `last_name`
- `enrollment_date`

Optional columns:

- `email`
- `phone`
- `date_of_birth`
- `status`

CSV uploads are limited to 2,048 KiB and 5,000 non-empty logical records by default. Files must use supported UTF-8 encoding.

Import results retain up to 100 detailed row errors, with a maximum of 512 UTF-8 bytes per retained error message. Total failure counts remain accurate when additional error details are omitted.

These application-level limits are configurable through `config/student_csv.php` and remain subject to PHP and web server upload limits.

### Student Document Management

- Upload documents and associate them with individual student records.
- Store document titles, categories, descriptions, original filenames, MIME types, file sizes, and upload dates.
- Record the system user responsible for each document upload.
- Support PDF, JPG, JPEG, and PNG document formats.
- Restrict document uploads to a maximum file size of 5 MB.
- Generate unique filenames for uploaded documents.
- Store uploaded documents in a dedicated private storage disk.
- Display uploaded documents on individual student document management pages.
- Download documents through authenticated application routes.
- Verify student ownership before allowing document downloads or deletion.
- Allow administrators and staff to view, upload, and download documents according to student permissions.
- Restrict document deletion to administrators.
- Preserve document metadata when an uploader's account is deleted.
- Prevent accidental permanent deletion of students who still have associated documents.

**Document storage and security**

Uploaded files are stored privately under `storage/app/private/student-documents`, rather than being exposed through public URLs.

Document downloads are handled through authenticated routes with authorization and student ownership checks. Generated filenames prevent uploaded filenames from determining storage paths.

The `student_documents` database table stores document metadata and maintains relationships with students and the users who uploaded the documents.

### Student Enrollment Management

- Connect students with academic classes through enrollment records.
- View enrollment listings and individual enrollment details.
- Search and paginate enrollment records.
- Create new student enrollments.
- Update enrollment dates, statuses, and administrative notes.
- Support three enrollment statuses: **Active**, **Completed**, and **Withdrawn**.
- Prevent duplicate enrollment records for the same student and academic class.
- Reject creating or reactivating a second Active enrollment for the same student through supported enrollment-management workflows.
- Reject enrollment creation when the selected student or academic class is inactive or archived.
- Coordinate enrollment writes with promotions using a transaction and a student-row lock.
- Protect promotion-linked enrollment dates and keep a promoted source enrollment Completed; permit administrative notes to be updated.
- Preserve enrollment records as historical records rather than permanently deleting them.

**Enrollment history and duplicate prevention**

Each student and academic class combination can have only one enrollment record. A unique database constraint prevents another record from being created for the same combination, even after an enrollment has been marked Completed or Withdrawn. Existing records can instead be updated, subject to promotion-history safeguards.

The application also validates that a student does not have multiple Active enrollments. Manual enrollment creation and updates lock the student row before checking this condition. **The one-Active-enrollment rule is enforced through participating application write paths, not a database-level unique constraint on Active status**; independent writers must follow the same locking protocol. Historical Completed and Withdrawn enrollments are retained.

Enrollment records do not use soft deletes. Database relationships protect enrollment records against accidental deletion of related student or academic class records.

### Student Promotion and Academic Progression

- Promote a student from an Active source enrollment into a separate Active destination enrollment in a later academic year.
- Support **Advanced** progression to the next grade and **Repeated** progression to the same grade in a later academic year.
- Require the destination class to be active, not archived, and associated with a registered academic year.
- Validate the source student, source enrollment and class, destination grade and year, and promotion date against the destination academic-year boundaries.
- Reject attempts to promote an enrollment twice, reuse a destination class already enrolled by the student, or promote a student with conflicting Active enrollments.
- Complete the source enrollment without altering its original class or enrollment date; create a new Active destination enrollment.
- Preserve attendance records, examination results, and academic reports linked to the original enrollment instead of moving them to the destination.
- Display a promotion history directory, a promotion creation form, and individual progression details.
- Allow active administrators to create and view promotions; allow active staff to view promotion history but not create or modify promotions.
- Record each successful promotion as a `student.promotion.created` audit event in the same database transaction as its enrollment changes.

**Promotion history and database relationships**

The `student_promotions` table links each student to one source enrollment and one destination enrollment, with the progression type (`advanced` or `repeated`), promotion date, optional notes, and the administrator who performed the action. Unique constraints prevent a source or destination enrollment from being reused in multiple promotion records. Foreign keys restrict deletion of referenced students and enrollments; if the administrator account is deleted, `promoted_by` may become null without deleting the history.

**Enrollment and transaction integrity**

Promotion writes revalidate and lock the administrator account, lock the student row, reload and lock the source enrollment, validate business rules, mark the source Completed, create the destination Active, and record the promotion and audit event inside one transaction. Supported manual enrollment writes use the same student-level locking point to reduce conflicting Active enrollments. Ordinary enrollment editing cannot change promotion-linked enrollment dates or change an already-promoted source from Completed to another status; notes remain editable.

Concurrent MySQL tests on a **separate local InnoDB database** exercised two competing promotions and a promotion competing with manual enrollment creation. In the observed runs, only one promotion succeeded, the competing operation was rejected, and the final enrollment and audit counts were consistent. These checks supplement the automated SQLite feature suite; they do not prove exhaustive concurrency safety, and other writers that bypass the locking protocol could violate the application-level one-Active-enrollment rule.

### Teacher Management

- Register new teachers.
- View the teacher directory.
- View individual teacher profiles.
- Edit teacher information.
- Search teachers by teacher number, first name, last name, and email.
- Paginate teacher records.
- Maintain teacher employment dates and employment statuses.
- Support Active and Inactive teacher statuses.
- Archive teachers using soft deletes.
- View archived teacher records.
- Restore archived teachers.
- Prevent deactivation or archiving when upcoming fully scheduled examinations depend on the teacher.

Teacher records are maintained separately from system user accounts. Teacher profiles contain personal information, contact information, and employment information.

### Academic Year and Term Management

The academic-calendar module registers academic years and their terms, with validation of inclusive date ranges and role-based access.

**Academic years**

- Create, list, search, view, and update academic years with numeric year identifiers, names, and start/end dates.
- Support academic years that span two calendar years.
- Reject duplicate year identifiers, invalid date ranges, and overlapping academic-year periods.
- Prevent changes to an academic year's boundaries that would place existing terms outside that year.

**Academic terms**

- Create and update named, numbered terms belonging to registered academic years.
- View terms associated with an academic year in term-number order.
- Reject duplicate term numbers within the same year, date ranges outside the parent year, and overlapping terms within that year.
- Allow consecutive terms without overlapping dates.
- Prevent updates that would move existing term-linked examinations outside the term boundaries.

**Permissions, integrity, and compatibility**

- Active administrators can view, create, and update academic years and terms; active staff can view them but cannot modify them.
- Enforce date and overlap rules through dedicated services, including requests that do not originate from an HTTP controller.
- Use transactions and a shared InnoDB row lock to coordinate calendar writes performed through the application services.
- Write successful changes and their audit events in the same database transaction. Unchanged updates do not create new update audit events.
- Keep the existing numeric academic-year field on academic classes and the numeric `current_academic_year` application setting; calendar registration does not automatically migrate old class records.
- Offer registered years as suggestions in the administrator Settings interface without requiring every configured numeric year to have a calendar record.

Deleting academic years and terms is not supported through the application interface in this feature. The concurrency mechanism has been verified against selected overlapping-write scenarios on an isolated MySQL database; this is not a claim of exhaustive concurrency testing.

For detailed business rules, implementation notes, and limitations, see [Academic Year and Term Management](docs/academic-calendar.md).

### Academic Class Management

- Create and manage academic classes.
- Store class names, codes, grade levels, and numeric academic years.
- View individual academic class details.
- Search classes by name and class code.
- Paginate academic class records.
- Update academic class information.
- Archive academic classes using soft deletes.
- Prevent changing a class's academic year when it has examination records.
- Prevent deactivating or archiving a class with upcoming fully scheduled examinations.

**Academic Calendar Integration**

- Choose a registered academic year when creating a class or changing an existing class's year.
- List registered years in the class creation and editing forms, showing their year identifiers and names.
- Preselect the institution's configured current academic year in the creation form when that year has been registered; otherwise, require an explicit valid selection.
- Display guidance and a link to academic-year registration when no calendar years exist.
- Preserve existing classes whose numeric academic year has no matching calendar record. Administrators can edit unrelated class details without changing the historical year.
- Reject attempts to change a class's year to an unregistered destination year.
- Show calendar registration status, name, and start/end dates on class details pages when a registered year matches; display an explanatory historical status otherwise.
- Keep staff read-only and retain existing academic-class authorization, soft deletes, and transactional change-field audit logging.

The integration matches `academic_classes.academic_year` to `academic_years.year` at the application level. It does **not** add a foreign key, migrate existing class records, or automatically change historical academic-year values. The existing `current_academic_year` setting remains numeric; it may reference a year that is not registered, but new class creation requires a registered year.

See [Academic Calendar Documentation](docs/academic-calendar.md) for the calendar and academic-class integration rules.

### Subject Management

- Create and manage academic subjects.
- Store subject names, unique subject codes, and descriptions.
- View individual subject details.
- Search subjects by name and subject code.
- Paginate subject records.
- Update subject information.
- Archive subjects using soft deletes.
- Prevent archiving a subject with upcoming fully scheduled examinations.

### Class-Subject Assignment

- Assign multiple subjects to an academic class.
- Assign the same subject to multiple academic classes.
- Display assigned subjects on academic class details pages.
- Allow administrators to assign and remove subjects.
- Allow administrators and staff to view subject assignments.
- Prevent duplicate subject assignments using validation and a database unique constraint.
- Prevent inactive or archived subjects from being newly assigned.
- Preserve subject assignment records when related subjects or classes are archived.
- Prevent detaching a class-subject relationship while upcoming fully scheduled examinations depend on it.

**Class-subject relationship**

Academic classes and subjects use a many-to-many relationship through the `academic_class_subject` pivot table.

Each assignment connects one academic class with one subject. A unique database constraint prevents duplicate assignments for the same class and subject.

### Teacher-Class-Subject Assignment

- Assign teachers to subjects within academic classes.
- Allow teachers to teach multiple subjects and academic classes.
- Allow multiple teachers to teach the same subject in the same academic class.
- View teaching assignment listings and individual assignment details.
- Search teaching assignments by teacher, academic class, and subject information.
- Paginate teaching assignment records.
- Allow administrators to create, update, and remove teaching assignments.
- Allow administrators and staff to view teaching assignments.
- Prevent duplicate assignments for the same teacher, academic class, and subject.
- Require the subject to already be assigned to the selected academic class.
- Reject inactive or archived teachers, academic classes, and subjects when creating or updating assignments.
- Prevent changing or removing teaching assignments referenced by examination records, including historical and unscheduled examinations.

**Teaching assignment relationship and duplicate prevention**

Each teaching assignment connects one teacher, one academic class, and one subject through the `teaching_assignments` table.

The table uses foreign keys to maintain relationships with teachers, academic classes, and subjects. A composite unique database constraint prevents the same teacher from being assigned to the same subject in the same academic class more than once.

Different teachers can be assigned to the same class and subject combination. A teacher can also be assigned to different classes and subjects.

Teaching assignments do not use soft deletes. Administrators can remove an assignment, while foreign-key restrictions protect related teacher, academic class, and subject records from accidental deletion.

### Academic Timetable and Scheduling Management

The timetable module organizes weekly lessons by **academic term**, teaching assignment, weekday, and start/end time. A teaching assignment associates a teacher, academic class, and subject; each timetable entry references that assignment and a registered term.

**Scheduling and weekly views**

- List timetable entries with optional academic-term, class, and teacher filters.
- Allow administrators to create, view, edit, and delete lessons through authenticated timetable pages.
- Allow active administrators and staff to view timetable entries and weekly schedules for an academic class or teacher.
- Show lessons grouped by weekday, with lesson times and the related teacher, class, and subject details.
- Require an explicit academic term for weekly displays. Class timetable selectors show only terms associated with the class's numeric academic year; a manually supplied term from another year is rejected.
- Allow teacher timetables to be filtered by any registered term, including terms from different academic years.

**Validation and conflict protection**

- Validate weekday and time ranges, registered academic terms, and eligible teaching assignments.
- Require the teaching assignment's class year to match the academic year associated with the selected term.
- Reject schedule changes involving inactive or archived teachers, classes, or subjects, or subjects not assigned to the relevant class.
- Reject overlapping lessons for the **same academic class** or **same teacher** within one term and weekday, including partially overlapping periods. Adjacent, non-overlapping periods remain eligible.
- Prevent scheduled records from being invalidated through participating teacher, class, subject, class-subject, and teaching-assignment management workflows. In particular, changes that would deactivate, archive, detach, or reassign referenced entities are rejected while timetable entries depend on them.
- Prevent renumbering an academic year referenced by academic classes or scheduled lessons, while permitting eligible changes to other year metadata.

**Transactions, storage, and audit history**

The `timetable_entries` table references academic terms and teaching assignments and records the weekday, time period, and creating user. A dedicated `timetable_locks` table provides a singleton row for serialization of participating timetable writes. Scheduling operations use a database transaction and a shared row lock to check conflicts and apply changes atomically. Timetable mutations also revalidate and lock the persisted administrator account within that transaction. Related academic-calendar writes use a consistent lock ordering when both calendar and timetable records are involved.

Successful timetable changes are recorded as `timetable.entry.created`, `timetable.entry.updated`, and `timetable.entry.deleted` audit events. Audits participate in the write transaction, so rolled-back changes do not leave successful-change audit events.

**Concurrency testing and limits**

On an isolated local **MySQL 8.0 / InnoDB** database, independent PHP workers verified shared-row lock contention, competing creations for the same schedule slot, overlapping teacher lessons across different classes, scheduling competing with teacher deactivation, and class creation competing with academic-year renumbering. In the observed runs, invalid simultaneous outcomes were rejected and the committed records and audit counts remained consistent. These targeted experiments supplement the automated SQLite suite; they do **not** prove all possible orderings or protect direct database writers that bypass the participating application transaction protocol. The temporary test scripts and local database credentials are not part of the repository.

The dedicated MySQL Scheduling Integration workflow now provides automated regression coverage for independent row-lock contention, overlapping lessons for the same class, and overlapping lessons involving the same teacher across different classes. The tests verify distinct database connections, committed timetable entries, rejected conflicts, and matching audit events.

See [MySQL Scheduling Integration Tests](docs/mysql-scheduling-integration.md) for the test architecture, reproduction instructions, scenarios and limitations.

### Attendance Management

- Create subject-based attendance sessions linked to teaching assignments.
- Record attendance for students with active enrollments in the assigned academic class.
- Support four attendance statuses: **Present**, **Absent**, **Late**, and **Excused**.
- Record attendance for multiple students in one submission.
- Update previously recorded student attendance.
- Add optional remarks to individual attendance records.
- View attendance session details and attendance summaries.
- Search attendance sessions by teacher, academic class, subject, and date.
- Paginate attendance session records.
- Prevent duplicate sessions for the same teaching assignment and date.
- Prevent duplicate student attendance records within a session.
- Reject attendance records for students enrolled in a different academic class.
- Reject attendance recording for inactive or archived students.
- Reject attendance recording for completed or withdrawn enrollments.
- Preserve historical attendance records for inactive or archived students.
- Allow administrators and staff to view, create, and update attendance.
- Restrict removal of attendance sessions and individual attendance records to administrators.
- Prevent removal of attendance sessions that contain student attendance records.

**Attendance session and student attendance relationships**

Each attendance session belongs to one teaching assignment and has an attendance date. A unique database constraint prevents more than one session from being created for the same teaching assignment on the same date.

Individual student attendance records connect an attendance session to a student enrollment. A student can have only one attendance record per session.

Attendance records retain their relationships with student enrollments and attendance sessions. Foreign-key restrictions help protect historical attendance records against accidental deletion of related records.

Each attendance session also records the user who created it.

### Examination and Grade Management

- Create examinations linked to teaching assignments.
- Support multiple examination types: Quiz, Assignment, Midterm, Term Examination, Final Examination, Practical, and Other.
- Set examination dates, maximum marks, and optional pass marks.
- Add optional examination descriptions.
- View examination listings and individual examination details.
- Search examinations by title, teacher, academic class, and subject.
- Paginate examination records.
- Allow administrators and staff to create and update examinations.
- Prevent duplicate examinations for the same teaching assignment, title, and date.
- Record examination results for multiple students in one submission.
- Update previously recorded examination results without creating duplicates.
- Associate examination results with student enrollment records.
- Automatically calculate grades using a configurable grading scale.
- Calculate percentages based on marks obtained and maximum marks.
- Validate examination marks to prevent negative values or marks exceeding the maximum.
- Validate optional pass marks against maximum marks.
- Reject results for students outside the examination's assigned academic class.
- Reject new results for inactive or archived students.
- Reject new results for completed or withdrawn enrollments.
- Preserve historical examination results when students are archived or enrollments become inactive.
- Prevent changing an examination's teaching assignment after results have been recorded.
- Prevent reducing maximum marks below an already recorded result.
- Recalculate existing grades when maximum marks are changed.
- Restrict examination deletion and individual result deletion to administrators.
- Prevent examination deletion when examination results exist.

**Examination and result relationships**

Each examination belongs to one teaching assignment, connecting a teacher, an academic class, and a subject.

Each examination result connects an examination to a student enrollment. A unique database constraint prevents duplicate results for the same examination and enrollment.

The application calculates grades on the server using the grading scale configured in `config/examinations.php`. Grades are determined from the percentage of marks obtained relative to the examination's maximum marks.

Foreign-key restrictions protect examinations, student enrollments, and historical examination results against accidental deletion of related records.

**Examination timetable and scheduling integration**

- Optionally associate examinations with a registered academic term and start/end times. Existing unscheduled examinations remain supported, without requiring a backfill.
- Require the academic term, start time, and end time together for scheduled examinations; validate time ordering and the examination date against term boundaries.
- Require the academic term's year to match the teaching assignment's academic class year, with an active, non-archived teacher, class, and subject and a valid class-subject relationship.
- Reject overlapping scheduled examinations for the same academic class or teacher on the same date. Adjacent, non-overlapping periods are allowed.
- Create and reschedule examinations through the existing examination-management workflow, including the option to clear all scheduling fields together. When legacy update requests omit scheduling fields, the saved schedule is preserved.
- Show scheduled examination details in examination views and provide an authorized, class-specific examination timetable, ordered by date and time, with academic-term filtering. The timetable excludes unscheduled examinations and rejects terms from a different class year.
- Preserve examination and result history. Prevent incompatible class-year changes whenever examination records depend on the class, and prevent changes to a referenced teaching assignment's relationships or its deletion even for unscheduled or historical examinations.
- Prevent deactivation or archival of teachers, classes, and subjects, and removal of class-subject associations, when upcoming fully scheduled examinations depend on them.
- Reject academic-term date updates that would exclude any examination linked to that term, including historical examinations.

**Scheduling storage and transaction integrity**

The existing `examinations` table gains nullable `academic_term_id`, `start_time`, and `end_time` columns through a backward-compatible migration; `academic_term_id` references `academic_terms` with restricted deletion. Scheduling uses the existing `ExaminationSchedulingService`, `AcademicCalendarTransaction`, and `TimetableTransaction`. Participating scheduling writes acquire the calendar lock before the timetable lock, validate conflicts within the transaction, and then perform the write. This prevents conflicting state in participating application workflows; a database unique index alone does not enforce arbitrary overlapping time ranges.

**MySQL concurrency verification and limitations**

Earlier independent PHP-worker experiments on an isolated MySQL 8.0.36/InnoDB database verified selected examination scheduling races, including same-class conflicts, cross-class teacher conflicts, and competing creation and rescheduling operations.

The dedicated MySQL integration suite now provides repeatable regression tests for concurrent same-class examination creation, concurrent examination rescheduling, and academic term modification competing with examination creation.

The automated scenarios verify committed examination records, preservation of rejected schedules, academic term boundaries, and corresponding audit events. Historical manual experiments cover additional scenarios that are not yet included in the automated suite.

These checks provide targeted concurrency regression coverage rather than proof of every possible transaction interleaving. Direct database writers that bypass the participating application transaction protocol are outside the verified scope.

See [MySQL Scheduling Integration Tests](docs/mysql-scheduling-integration.md).

### Academic Reports

- Provide a searchable directory of student academic reports.
- Display individual student information and complete enrollment history, including active, completed, and withdrawn enrollments.
- Summarize each student's attendance records by status and display attendance history with class, subject, teacher, date, and remarks.
- Display examination history, marks obtained, maximum marks, grades, and remarks for each student.
- Provide attendance reports filterable by academic class, subject, and date range.
- Summarize attendance records by **Present**, **Absent**, **Late**, and **Excused** across all matching sessions.
- Provide examination reports filterable by academic class, subject, and date range.
- Summarize examination counts, recorded results, and grade distributions across matching examinations.
- Allow administrators to view archived students in the report directory and open their historical academic reports; staff users can view active student reports only.
- Provide browser-based print layouts for student, attendance, and examination reports.
- Download student academic reports as **PDF** or **Excel (XLSX)** files, including enrollment history, attendance, examination results, and summaries.
- Download attendance reports as **PDF** or **XLSX**, filtered by academic class, subject, and inclusive date range.
- Download examination reports as **PDF** or **XLSX**, using the same class, subject, and date filters.
- Apply configured institution name and optional email, phone number, and address to PDF and XLSX report headers, omitting unset contact details.
- Format enrollment, attendance, examination, and report filter dates using the institution's selected date format.
- Display report generation timestamps using the configured timezone and date format.
- Preserve calendar dates and normalized database query filters when display preferences change.
- Use shared report presentation services across all six export formats.
- Display human-readable class and subject names in filtered PDF and XLSX reports instead of database IDs.
- Include all matching records in downloaded reports rather than limiting exports to the current browser pagination page.
- Generate downloadable reports even when no records match the filters, with informative empty states.
- Restrict archived student report downloads to administrators; staff can export permitted active student reports.
- Record successful exports in the audit log, including the report category and file format (`pdf` or `xlsx`).
- Treat untrusted text in XLSX exports as strings to prevent spreadsheet formula interpretation.
- Keep reports read-only and reuse existing academic records without introducing additional database tables.

Reports preserve historical context by displaying related archived classes, subjects, and teachers where those records are available. Attendance and examination report summaries are calculated across all records matching the selected filters, not only the current pagination page.

**Report download formats**

| Report | PDF | Excel (XLSX) | Supported filters |
|---|:---:|:---:|---|
| Individual student academic report | Yes | Yes | Student record; archived access is administrator-only |
| Attendance report | Yes | Yes | Academic class, subject, start date, end date |
| Examination report | Yes | Yes | Academic class, subject, start date, end date |

Exports use the same report-selection and validation services as the browser reports. An end date earlier than the start date is rejected. Successful PDF/XLSX generation is audited; an audit entry indicates a generated response, not confirmation that a user completed the download on their device.

**Report branding and date presentation**

Student, attendance, and examination reports support institution branding and configurable date presentation in both PDF and Excel (XLSX) downloads. The institution name and optional contact details are retrieved from Application Settings. PDF reports show the configured details in their headers, while XLSX reports place optional contact information in dedicated header columns without shifting existing report data.

Calendar dates (including enrollment, attendance, examinations, and displayed filter dates) use the selected date format without timezone conversion. Report generation timestamps use the configured timezone. Attendance and examination filters retain their validated database values; only their displayed labels are formatted.

Presentation preferences do not modify academic records, authorization rules, report selections, or export audit behavior. Untrusted spreadsheet text remains bound as strings.

### Academic Report Export Center

The system supports background PDF and XLSX exports for student,
attendance, and examination reports.

Authorized users can submit export requests, track their status,
browse their export history, and securely download completed reports.

Existing synchronous report downloads remain available.

See the [Export Center guide](docs/report-export-center.md) and
[Export Performance and Reliability](docs/report-export-performance.md)
for usage, security, and operational requirements.

### Asynchronous Academic Report Export Backend (Issue #59)

In addition to the existing direct PDF/XLSX downloads, the application includes an **asynchronous export backend** for student, attendance, and examination reports. All six report/format combinations are supported. It is intended for authenticated requests that can be processed by a dedicated queue worker rather than keeping an HTTP response open during document generation.

- Create export requests after validation of report type, format, selected student, filters, and current authorization. Requests are dispatched after the database transaction commits.
- Track `pending`, `processing`, `completed`, `failed`, and `expired` states in the `report_export_requests` table. Its migration must run before using asynchronous routes or maintenance commands.
- Recheck active-account status and relevant academic permissions inside the worker. Archived student reports remain administrator-only.
- Store completed files in private storage; status and download endpoints enforce ownership and report authorization. Generated files expire after one day.
- Use atomic job claiming, per-attempt processing tokens, conditional completion, and per-attempt file paths to guard against duplicate and outdated workers. Generation audit logging participates in the completion transaction.
- Provide dry-run-by-default maintenance commands for stale/expired exports and pending-request redispatch. File cleanup can require subsequent passes after worker failure.
- Select the asynchronous PDF renderer with `REPORT_EXPORT_PDF_RENDERER=dompdf` (default) or `chrome`. Chromium requires a compatible browser executable; all three real academic report PDFs were visually inspected with Chromium on Windows, including Sinhala and Tamil text in the student report.
- Retain the existing synchronous browser download routes alongside the user-facing background Export Center implemented under [Issue #60](https://github.com/sasirubandara/student-management-system/issues/60).

The asynchronous export backend requires a dedicated `report-exports` queue worker and the appropriate database migrations. Linux integration tests under [Issue #62](https://github.com/sasirubandara/student-management-system/issues/62) exercise real database queue processing, safe failure and recovery, worker interruption, timeout handling, and optional Chromium PDF generation. These CI checks use isolated synthetic data; production workload capacity, browser memory requirements, process supervision, and graceful shutdown behavior must still be validated for the target deployment environment. See [Academic Report Export Performance and Reliability](docs/report-export-performance.md) for reproduction instructions and limitations.

For architecture, worker and maintenance setup, limitations, and benchmark methodology, see [Academic Report Export Performance and Reliability](docs/report-export-performance.md).

### Dashboard and Statistics

- Provide a central dashboard for administrators and staff after authentication.
- Display summary cards for students, teachers, academic classes, subjects, student enrollments, teaching assignments, attendance sessions this month, and examinations.
- Show student and teacher totals with active and inactive counts.
- Summarize student enrollments by status: **Active**, **Completed**, and **Withdrawn**.
- Summarize attendance records by status: **Present**, **Absent**, **Late**, and **Excused**.
- Display upcoming examinations with their dates and teaching assignment details.
- Display recent student records, student enrollments, and attendance sessions.
- Show archived student and teacher counts to administrators only.
- Keep dashboard statistics based on the application's existing academic and attendance records without introducing additional database tables.

The dashboard provides administrators and staff with an overview of current academic activity. Archived student and teacher statistics are restricted to administrators in accordance with the application's role permissions.

### Advanced Search and Filtering

- Provide search and filtering controls across supported management listings.
- Combine search criteria with available filters to narrow matching records.
- Preserve selected filters during pagination.
- Respect existing authorization rules when retrieving filtered records.

### Dashboard Analytics

- Display overall attendance rates, examination pass rates, and average examination scores.
- Calculate attendance rates using present and late records, excluding excused absences.
- Calculate examination pass rates across graded results and average scores using percentages.
- Display attendance and enrollment status distributions.
- Handle empty datasets without misleading statistics.
- Retain existing dashboard summaries and administrator-only archived record counts.

### In-App Notifications

The application provides database-backed notifications to keep active users informed about important system activities.

**Supported events**

| Event | Activity |
|---|---|
| `student.created` | A new student is registered. |
| `enrollment.created` | A student is enrolled in an academic class. |
| `attendance.session_created` | An attendance session is created. |
| `examination.created` | An examination is scheduled. |
| `student.document_uploaded` | A document is uploaded to a student record. |

**Notification features**

- Notify other active users when supported activities occur; the acting user is excluded.
- Display a responsive Notification Center with paginated notification history and read/unread status indicators.
- Filter notifications using All, Unread, and Read views.
- Display unread and matching notification counts.
- Preserve selected filters during pagination and after read-status updates.
- Display relative timestamps and absolute timestamps using configured timezone and date-format preferences.
- Provide helpful empty states and keyboard-accessible controls.
- Show an unread notification count in the authenticated navigation.
- Allow users to mark one notification or all their unread notifications as read.
- Store notification event types, titles, messages, icons, and optional destination URLs in the database.
- Restrict student document upload notifications to active administrators and staff.

**Security and reliability**

Notification routes require authentication, an active account, and a supported role. Users can view and update only notifications belonging to their own account. Student document downloads remain protected by student authorization and private file storage. Notification records are created within the relevant activity's database transaction; document upload processing also attempts to clean up the stored file if the database operation fails.

The notifications table is created by the standard `php artisan migrate` command in the installation instructions. No separate notification service or queue worker is required for the current synchronous database delivery.

### Application Settings and Configuration Management

Active administrators can manage institution-wide preferences through the **Settings** page in the authenticated navigation.

**Supported settings**

| Setting | Description |
|---|---|
| Institution name | Configures authenticated navigation branding and PDF/XLSX academic report headers. |
| Institution email | Optional institutional contact email displayed in academic report exports. |
| Institution phone | Optional contact number stored as a string and displayed in academic report exports. |
| Institution address | Optional institutional address displayed in academic report exports. |
| Current academic year | Numeric preferred default for academic-class creation (2000–2100); registered calendar years are suggested. A class can only be created with a registered year. |
| Timezone | Preferred timezone for notification timestamps and academic report generation timestamps. |
| Date format | Preferred date format for notification timestamps and academic report dates and timestamps. |

**Storage, reliability and integration**

- Store settings in the `application_settings` table using a designated record with ID `1`.
- Automatically initialize default settings on first access.
- Retrieve supported settings through `ApplicationSettingsService` with cached array values and a one-hour cache lifetime.
- Invalidate cached settings after successful updates, with additional post-commit invalidation when an outer transaction is active.
- Validate settings through `UpdateApplicationSettingRequest` and enforce active-administrator permissions through `ApplicationSettingPolicy`.
- Use database transactions and record locking for settings updates and their audit records.
- Record changed settings with their previous and new values; unchanged submissions do not generate settings update audit events.
- Preserve existing academic-class year values when the configured default changes.
- Suggest registered academic calendar years in the settings form without requiring a matching calendar record or changing the existing numeric setting. The class creation form uses the configured value only when it is registered.
- Format dates and timestamps through the reusable `DateFormattingService` without changing Laravel's global timezone or stored UTC timestamps.
- Provide a responsive settings form with accessible validation messages and keyboard focus indicators.

Supported date formats are `Y-m-d`, `d/m/Y`, `m/d/Y`, `d M Y`, and `M d, Y`. Institution contact details are integrated into academic PDF and XLSX exports and remain available for future document integrations. Date and timezone preferences apply to notification timestamps and academic report presentation; other application dates are not universally localized.

Infrastructure configuration, database credentials, and application encryption keys remain outside the settings module and must be managed through environment configuration. Cache invalidation is designed for the current application workflow; strict distributed cache consistency is not guaranteed.

### Audit Logs and Activity History

The system records important application activities to provide an audit history of actions performed by administrators and staff users.

**Recorded activities**

Audit events include:

- Authentication activities, including successful login, logout, bounded rejected web and API credentials, password changes, API token issuance and revocation.
- User account creation, role changes, and activation status changes.
- Student creation, updates, archiving, and restoration.
- Teacher creation, updates, archiving, and restoration.
- Student enrollment creation and updates.
- Student promotion and academic progression (`student.promotion.created`).
- Attendance session creation and deletion.
- Student attendance record creation, updates, and deletion.
- Examination creation, updates, and deletion.
- Examination result creation, updates, and deletion.
- Academic class creation, updates, and archiving.
- Academic year and term creation and updates (`academic_year.created`, `academic_year.updated`, `academic_term.created`, and `academic_term.updated`).
- Subject creation, updates, and archiving.
- Academic class subject assignments and removals.
- Teaching assignment creation, updates, and deletion.
- Timetable entry creation, updates, and deletion (`timetable.entry.created`, `timetable.entry.updated`, and `timetable.entry.deleted`).
- Student CSV import processing.
- Student CSV export requests.
- Student CSV template downloads.
- Student document uploads and deletions.
- Application settings updates (`application_settings.updated`).
- Academic report exports (`reports.student.exported`, `reports.attendance.exported`, and `reports.examinations.exported`), plus queued export requests, background generation and secure download initiation.

**Audit log management**

- Administrators can view the audit log directory.
- Administrators can search and filter audit records.
- Administrators can filter records by event, module, user, and date.
- Administrators can view individual audit activity details.
- Staff users cannot access the audit log interface.
- Audit records are read-only through the application interface.
- The application does not provide routes for modifying or deleting audit records.

**Privacy and security**

Audit logging is designed to avoid unnecessarily storing sensitive information.

- Passwords, tokens, secrets, authorization data, and similar credentials are excluded from audit properties.
- Student and teacher update events record changed field names rather than personal field values.
- Enrollment notes and attendance remarks are not stored in audit properties.
- Student document events exclude file paths, original filenames, descriptions, and file contents.
- CSV export events record whether a search filter was applied without storing the actual search term.
- Document metadata recorded in audit events is limited to relevant information such as student ID, category, MIME type, and file size.
- Settings update events retain permitted non-contact transitions and changed institutional contact field names only.
- New audit entries omit raw IP addresses and user-agent strings. Historical detail responses apply the same property privacy rules without rewriting recorded history.
- Security-sensitive successful mutations and their audit entries commit together. Export audits retain the authorized requester or downloader; background generation identifies the original requester.
- The audit directory and details are restricted to active administrators, read-only and served with private, no-store caching. See [security logging and audit privacy](docs/security.md#security-logging-and-audit-privacy) for the event contract and operational limitations.

Audit entries retain their activity history when an associated user account or audited record is deleted, subject to the application's database relationships.

[Issue #79](https://github.com/sasirubandara/student-management-system/issues/79) expanded security event coverage, privacy and transaction regression protection. The December 27, 2026 CI verification passed **3,151 tests with 15,813 assertions** in 47.02 seconds, Pint across 384 files, Composer and npm security audits, and the MySQL and Linux report export integration workflows. The audit implementation was included in [PR #82](https://github.com/sasirubandara/student-management-system/pull/82), which squash-merged into main as `865623b`; Issue #79 is now closed. See [verification details](docs/security.md#regression-verification) for the run scope and dependency remediation.

### REST API and Secure Token Authentication

The **read-only academic API** at `/api/v1` serves four directories to active administrators and staff. Laravel Sanctum authenticates each request with a personal access token.

- Check the password, then lock the account and verify its security state again before issuing a seven-day `read` token.
- Limit token requests to five per minute per IP and ten per ten minutes per email/IP pair. Web login uses separate counters.
- Revoke all of an account's tokens when its password changes or an administrator deactivates it. Reactivation requires fresh credentials.
- Send `Cache-Control: private, no-store` on API v1 successes and errors.
- Authenticate API calls with a bearer token, independently of the browser's session-based login.
- Retrieve approved account information and revoke the current token independently of other tokens.
- Require an active, eligible account and the token's `read` ability for academic directory endpoints, alongside the existing resource policies.
- Provide paginated, read-only directories for students, teachers, academic classes, and subjects.
- Support validated `search`, `status`, `page`, and `per_page` parameters; academic classes additionally support `academic_year` filtering.
- Apply a default page size of 15 and a maximum of 100 records per page; exclude soft-deleted records.
- Explicitly select response fields through Laravel API Resources, excluding student/teacher contact information and other unnecessary personal details.
- Return JSON authentication, authorization, and validation errors; do not expose academic write routes.

**API endpoints**

| Method | Endpoint | Purpose |
|---|---|---|
| `POST` | `/api/v1/auth/token` | Validate credentials and issue a token |
| `GET` | `/api/v1/auth/me` | Get the authenticated account's approved fields |
| `POST` | `/api/v1/auth/logout` | Revoke the current bearer token |
| `GET` | `/api/v1/students` | List students |
| `GET` | `/api/v1/teachers` | List teachers |
| `GET` | `/api/v1/academic-classes` | List academic classes |
| `GET` | `/api/v1/subjects` | List subjects |

For client examples, retry guidance and response fields, see the [REST API guide](docs/rest-api.md). The [security guide](docs/security.md#api-token-lifecycle) explains account locking, rollback and daily cleanup. Deployments must run the Laravel scheduler for cleanup to occur.

### Authentication and Authorization

- Secure user login and logout.
- Login rate limiting.
- Password hashing.
- Session regeneration after successful authentication.
- Role-based access control.
- Two user roles: Administrator and Staff.
- Authorization enforced through Laravel policies and Gates.

### User Management

Administrators can:

- View registered system users.
- Search users by name and email.
- Browse users with pagination.
- Create staff accounts.
- Promote staff members to administrators.
- Change administrator accounts to staff when safeguards allow.
- Activate and deactivate user accounts.
- View account roles and activation statuses.

### Account Security

- Inactive users and accounts with unsupported roles cannot log in using web credentials.
- Existing sessions are terminated when an inactive user makes another protected request.
- Staff members cannot access administrator-only user management features.
- Administrators cannot deactivate their own accounts.
- The application protects against demoting or deactivating the last active administrator.
- Role and account-status changes use database transactions and record locking.

### HTTP Security Headers and Browser Protection

- Apply centralized security headers to Laravel-generated web and REST API responses.
- Provide MIME-type sniffing protection, framing restrictions, referrer protection, and browser permission restrictions.
- Support configurable HTTPS-only HTTP Strict Transport Security (HSTS).
- Keep HSTS disabled by default to preserve local HTTP development compatibility.
- Support bounded report-only CSP and explicit opt-in fixed enforcement for browser HTML.
- Apply the same security header baseline to Laravel-rendered exception responses.
- Preserve existing response bodies, status codes, download behavior, and restrictive response-specific caching directives.
- Maintain compatibility with existing Blade templates, frontend assets, academic reports, private documents, and REST API responses.

Controlled CSP enforcement is available with production-built same-origin assets, off by default. Infrastructure-generated responses, live HTTPS configuration and deployment-origin compatibility require separate verification.

See [Application Security Documentation](docs/security.md) for architecture, configuration, regression testing, and deployment considerations.

### Authentication and Session Security Hardening

- Centralized authentication version enforcement on protected web application routes.
- Database-backed session revocation after password changes and account deactivation.
- Transactional authentication state updates with rollback regression coverage.
- Persistent remember-me credential rotation following security-sensitive account changes.
- Preservation of the current authenticated session following successful password changes.
- Protection against outdated and unversioned authenticated sessions.
- Dedicated web login rate limiting with IP-wide and account-and-IP protection.
- Centralized confidential response caching restrictions.
- Explicit session cookie configuration and production security guidance.
- Automated authentication lifecycle, remember-me, cookie, rate-limiting, and middleware regression coverage.

The implementation preserves existing role-based authorization, active-account enforcement, REST API authentication, and report download compatibility.

See [Application Security Documentation](docs/security.md) for authentication lifecycle architecture, deployment considerations, configuration requirements, and verified implementation limitations.

### Authorization Security Hardening

- Enforce active-account eligibility across all 17 application policies while preserving Administrator and Staff permissions.
- Restrict credential-based web login and protected application routes to supported account roles, retaining logout availability.
- Verify all 79 policy methods and Laravel Gate integration through automated regression tests.
- Verify notification and report export ownership isolation, archived student document restrictions, and nested academic relationships.
- Verify preservation of records and successful-operation audit counts following selected rejected mutations.
- Revalidate persisted administrator permissions inside student promotion and timetable mutation transactions using account row locks.
- Reject these sensitive service operations when a previously loaded administrator account has been deactivated or demoted.

Authorization hardening adds 658 automated regression cases, bringing the reported local application suite to **1,789 passing tests**. No new migrations or application dependencies are required. The existing role hierarchy and authentication lifecycle protections are retained.

See [Application Security Documentation](docs/security.md) for architecture, regression coverage, and transaction and verification limitations.

### Input Validation and File Security Hardening

The application applies additional defensive validation, private file handling, resource consumption limits, spreadsheet export formatting, and type-safe form rendering while preserving existing academic workflows.

**Request validation and data integrity**

- Validate selected search parameters as nullable strings with a maximum length of 255 characters.
- Reject incorrectly typed and oversized search input through Laravel validation.
- Validate optional student promotion source enrollment identifiers as positive integers before form rendering.
- Protect selected server-controlled record identifiers, timestamps, archive state, authentication attributes, document metadata, and report export metadata through mass assignment restrictions and explicit persistence rules.
- Preserve existing authorization requirements and transactional business rules.

**Student document security**

- Validate permitted upload extensions, detected MIME types, and file sizes for PDF, JPG, JPEG, and PNG files.
- Generate private storage filenames using server-controlled identifiers and extensions derived from detected MIME types.
- Sanitize original filenames before persistence and attachment download.
- Validate student-specific stored paths before download or deletion.
- Preserve private storage and authorization boundaries.
- Attempt to remove newly uploaded files when associated database operations fail.
- Verify document content handling, metadata, and rollback behavior through regression tests.

**Student CSV import security**

- Accept supported UTF-8 CSV files with or without a byte order mark.
- Reject unsupported encodings, embedded null bytes, duplicate headers, empty headers, and unsupported columns.
- Enforce configurable file size and logical record count limits before persistence.
- Preserve partial imports for valid records within accepted files.
- Bound retained error counts and individual error message sizes without changing failure totals.
- Avoid reproducing supplied student numbers and unsupported column names in duplicate-record and unsupported-header errors.

**Default CSV resource limits**

| Configuration key | Default | Purpose |
|---|---:|---|
| `max_file_size_kib` | 2048 | Maximum accepted file size in KiB |
| `max_records` | 5000 | Maximum non-empty logical records |
| `max_detailed_errors` | 100 | Maximum retained row error messages |
| `max_error_message_bytes` | 512 | Maximum UTF-8 bytes per retained message |

These limits are defined in `config/student_csv.php`.

**Spreadsheet export security**

- Apply field-specific CSV formatting to mitigate spreadsheet formula interpretation.
- Preserve supported international telephone number representations through a compatibility exception, not a strict telephone number validator.
- Retain explicit XLSX string binding and verify selected formula-like text, leading-zero identifiers, institution information, and multilingual content through workbook-level tests.

**Private academic report file security**

- Centralize file and directory construction through `ReportExportPath`.
- Validate export identifiers, processing tokens, and permitted PDF/XLSX formats.
- Reject inconsistent storage metadata during downloads.
- Apply consistent path validation during generation, failure recovery, and cleanup.
- Preserve generation attempt ownership, transactional completion, authorization checks, and unrelated private files.
- Detect unsuccessful filesystem deletion operations during generation failure handling.

**Untrusted content rendering**

- Centralize scalar and selection-array restoration through `FormInput`.
- Safely handle incorrectly typed previously submitted input while preserving valid scalar values, nested fields, selection arrays, and defaults.
- Retain Blade's existing HTML escaping.
- Resolve the verified HTTP 500 failures in student form rendering caused by malformed restored scalar input.

The implementation adds 437 automated regression cases without introducing database migrations or application dependencies.

See [Application Security Documentation](docs/security.md) for configuration, implementation details, and limitations.

### Production Security and Deployment Readiness (Issue #81)

The production release profile includes environment and encryption-key validation, verified HTTPS and proxy/host trust, secure database-backed sessions and CSRF boundaries, MySQL/TLS and shared-cache checks, guarded queue and scheduler startup, protected private storage access and mutations, and confidential exception reporting and operational logging.

- Run `php artisan security:check-production --require-production` to validate resolved production configuration without exposing secrets or contacting live services.
- Run `php artisan security:verify-deployment` after building release caches and Vite assets to check the prepared release without modifying it.
- Use the separate [.env.production.example](.env.production.example) template, protected deployment secrets, dedicated MySQL/cache/queue settings and verified storage paths.
- Production exception and operational logs use bounded diagnostic categories, safe messages, sanitized records and isolated emergency logging. They do not replace infrastructure monitoring.
- CI verifies the synthetic cached-production profile, release artifacts, compiled Blade views, isolated database migrations, production build and regression coverage.

See the [Production Deployment Readiness Guide](docs/production-deployment.md) for setup, verification, operational monitoring, backup/restore and rollback requirements. Actual deployment and production infrastructure validation remain separate responsibilities.

### Database Backup and Disaster Recovery (Issue #83)

The application includes an opt-in backup configuration preflight, isolated SQLite and MySQL snapshot verification, and a protected synthetic recovery-set drill. Recovery verifies database integrity, historical relationships and referenced private student-document bytes with authenticated encryption, bounded manifests and fresh disposable restore targets. Fixture retention is preview-first with explicit confirmation and preserves at least one verified recovery set. No production backup or restoration, public artifact download, live scheduler or infrastructure-readiness guarantee is enabled.

**Verified recovery checkpoint:** Issue #83 was merged through PR #84. [Post-merge Laravel CI #266](https://github.com/sasirubandara/student-management-system/actions/runs/52308458578) passed **4,586 tests, 26,168 assertions, zero failures (81.29 seconds)**. [Backup MySQL Integration #10](https://github.com/sasirubandara/student-management-system/actions/runs/52306212120) passed all **22 fixture checks**, including isolated capture and restore. These are synthetic test results, not production recovery performance or an RPO/RTO guarantee.

See the [Database Backup and Disaster Recovery Guide](docs/backup-recovery.md) for the testing-only CLI, recovery format, verification boundaries and deployment-owner checklist.

## Role Permissions

The following permissions apply to active accounts with supported roles and remain subject to resource ownership, record status, and business rules.

| Feature | Administrator | Staff |
|---|:---:|:---:|
| Obtain an API token (active accounts) | Yes | Yes |
| Read academic REST API directories (`read` token required) | Yes | Yes |
| Modify academic records through the REST API | No | No |
| View student records | Yes | Yes |
| Register students | Yes | Yes |
| View student profiles | Yes | Yes |
| Edit student records | Yes | Yes |
| Archive students | Yes | No |
| View archived students | Yes | No |
| Restore archived students | Yes | No |
| Import student records | Yes | Yes |
| Export active student records | Yes | Yes |
| Download student CSV template | Yes | Yes |
| View student documents | Yes | Yes |
| Upload student documents | Yes | Yes |
| Download student documents | Yes | Yes |
| Delete student documents | Yes | No |
| View teacher directory | Yes | Yes |
| View teacher profiles | Yes | Yes |
| Register teachers | Yes | No |
| Edit teacher records | Yes | No |
| Archive teachers | Yes | No |
| View archived teachers | Yes | No |
| Restore archived teachers | Yes | No |
| View enrollment records | Yes | Yes |
| Create student enrollments | Yes | No |
| Update enrollment details and statuses | Yes | No |
| Permanently delete enrollment records | No | No |
| View student promotion history | Yes | Yes |
| Create student promotions and grade repetitions | Yes | No |
| Modify or delete existing promotion records through the application | No | No |
| View academic years and terms | Yes | Yes |
| Create academic years and terms | Yes | No |
| Update academic years and terms | Yes | No |
| Delete academic years and terms through the application | No | No |
| View academic classes | Yes | Yes |
| Create academic classes | Yes | No |
| Update academic classes | Yes | No |
| Archive academic classes | Yes | No |
| View subjects | Yes | Yes |
| Create subjects | Yes | No |
| Update subjects | Yes | No |
| Archive subjects | Yes | No |
| View class-subject assignments | Yes | Yes |
| Assign subjects to classes | Yes | No |
| Remove subject assignments | Yes | No |
| View teaching assignments | Yes | Yes |
| Create teaching assignments | Yes | No |
| Update teaching assignments | Yes | No |
| Remove teaching assignments | Yes | No |
| View timetable entries and class/teacher weekly timetables | Yes | Yes |
| Create timetable entries | Yes | No |
| Update timetable entries | Yes | No |
| Delete timetable entries | Yes | No |
| View attendance sessions | Yes | Yes |
| Create attendance sessions | Yes | Yes |
| View student attendance records | Yes | Yes |
| Record and update student attendance | Yes | Yes |
| Remove empty attendance sessions | Yes | No |
| Remove individual attendance records | Yes | No |
| View examinations | Yes | Yes |
| View class examination timetables | Yes | Yes |
| View academic reports | Yes | Yes |
| View archived student academic reports | Yes | No |
| Export active student academic reports (PDF/XLSX) | Yes | Yes |
| Export archived student academic reports (PDF/XLSX) | Yes | No |
| Export attendance and examination reports (PDF/XLSX) | Yes | Yes |
| Create examinations | Yes | Yes |
| Update examinations | Yes | Yes |
| Remove examinations | Yes | No |
| View examination results | Yes | Yes |
| Record and update examination results | Yes | Yes |
| Remove individual examination results | Yes | No |
| View own in-app notifications | Yes | Yes |
| Mark own notifications as read | Yes | Yes |
| Filter own notifications | Yes | Yes |
| Mark all own notifications as read | Yes | Yes |
| View application settings administration page | Yes | No |
| Update application settings | Yes | No |
| View audit logs | Yes | No |
| Search and filter audit logs | Yes | No |
| View individual audit activities | Yes | No |
| Modify or delete audit records through the application | No | No |
| View user directory | Yes | No |
| Create staff accounts | Yes | No |
| Manage user roles | Yes | No |
| Activate/deactivate accounts | Yes | No |

## Technology Stack

| Technology | Purpose |
|---|---|
| PHP 8.4.1 or later | Backend programming language |
| Laravel 13 | Backend web framework |
| Laravel Sanctum 4 | API personal access token authentication |
| MySQL / SQLite | Relational databases |
| Blade | Server-side templating |
| HTML5 | Web page structure |
| CSS3 | Styling |
| Tailwind CSS 4 | CSS utility framework |
| JavaScript | Frontend programming |
| Vite 8 | Frontend asset bundling |
| Pest 5 | Automated testing |
| DomPDF (`barryvdh/laravel-dompdf`) | Generate synchronous PDF reports and provide the default asynchronous renderer |
| Spatie Laravel PDF / Chrome PHP | Optional Chromium-based PDF generation for asynchronous academic exports |
| Laravel Excel / PhpSpreadsheet | Generate XLSX academic reports and preserve untrusted values as text |
| Git | Version control |
| GitHub | Source code hosting and collaboration |
| GitHub Actions | Continuous integration |

## Requirements

Before installing the application, ensure that the following tools are available:

- PHP 8.4.1 or later
- Composer 2
- Node.js 24
- npm
- Git
- SQLite, or a configured MySQL database

## Installation and Setup

The following steps are for a fresh local development installation with synthetic data. Do not reuse these commands to reset a production environment; use the [production deployment procedure](docs/production-deployment.md) and [release distribution guide](docs/release-distribution.md).

### 1. Clone the repository

For the stable release, clone the version tag with `git clone --branch v1.0.0 --single-branch https://github.com/sasirubandara/student-management-system.git`. For ongoing development, clone the default branch:

```bash
git clone https://github.com/sasirubandara/student-management-system.git
```

Navigate into the project:

```bash
cd student-management-system
```

### 2. Install PHP dependencies

```bash
composer install
```

### 3. Configure the environment

Copy the example environment file.

For macOS and Linux:

```bash
cp .env.example .env
```

For Windows PowerShell:

```powershell
Copy-Item .env.example .env
```

Generate the application key:

```bash
php artisan key:generate
```

### 4. Configure the database

The example environment is configured to use SQLite by default.

Create the SQLite database file.

For macOS and Linux:

```bash
touch database/database.sqlite
```

For Windows PowerShell:

```powershell
New-Item -ItemType File -Force database/database.sqlite
```

To use MySQL instead, update the database settings in `.env` with your own database name, username, and password.

Never commit your `.env` file or database credentials.

### 5. Run database migrations

```bash
php artisan migrate
```

### 6. Install frontend dependencies

```bash
npm ci
```

### 7. Build frontend assets

```bash
npm run build
```

### 8. Start the development server

```bash
php artisan serve
```

Open the application in your browser:

```text
http://127.0.0.1:8000
```

## Administrator Account Setup

An administrator account can be created using the interactive Artisan command:

```bash
php artisan app:create-admin
```

The command prompts for the administrator's name, email address, and password. Password input is hidden in the terminal.

An existing user can be promoted to administrator with:

```bash
php artisan app:promote-admin
```

The command asks for the target user's email address and confirmation before changing the role.

Use strong, unique passwords and keep account credentials private.

## Managing Application Settings

After running the migrations and creating an administrator account, log in and select **Settings** or visit `/settings`.

1. Enter the institution name and optional contact details.
2. Configure the current academic year, timezone, and date format. Registered academic calendar years are suggested when available, but a registered year is not required.
3. Select **Save Settings** to persist the changes.
4. Verify the updated navigation branding, new academic class defaults, notification timestamps, and branding/date presentation in academic PDF and XLSX downloads.

The initial settings record uses the default institution name, current calendar year, application timezone (`UTC`), and `Y-m-d` date format. No separate settings seeder is required. Staff can use the resulting application preferences but cannot access or modify the settings administration page.

## Running Tests

The project uses Pest for automated unit and feature testing.

**API security regression results · December 25, 2026**

[Issue #77](https://github.com/sasirubandara/student-management-system/issues/77) expanded the API suite from 63 to **177 passing tests**. The full local suite passed **2,340 tests with 9,547 assertions** in 212.80 seconds on Laravel 13.49.0 after the dependency updates. Pint passed across 350 files, and Composer and npm reported no known advisories. See the [verification details](docs/security.md#api-security-verification) for the scope of each run.

Run the complete test suite with the locally verified memory allowance:

```bash
php -d memory_limit=512M vendor/bin/pest
```

The normal `php artisan test` command is also available; on this Windows development setup, its child process previously used the 128 MB PHP default and exhausted memory during an XLSX test. The 512 MB setting applies to the test runner and is **not** a measured production memory requirement.

Run a specific test file:

```bash
php artisan test tests/Feature/UserManagementTest.php
```

Run the REST API authentication and academic directory tests:

```bash
php -d memory_limit=512M vendor/bin/pest tests/Feature/Api/V1
```

The API suite exercises credential validation, token ownership, revocation and rollback, independent rate limits, directory permissions, response fields, expiry, pruning and HTTP caching. The [MySQL integration workflow](docs/mysql-scheduling-integration.md#token-issuance-and-password-changes) separately exercises password changes and token issuance on competing connections.

Run the student enrollment feature tests:

```bash
php artisan test tests/Feature/StudentEnrollmentManagementTest.php
```

Run the Student Promotion and Academic Progression tests:

```bash
php artisan test tests/Feature/StudentPromotionDatabaseTest.php
php artisan test tests/Feature/StudentPromotionServiceTest.php
php artisan test tests/Feature/StudentPromotionHttpTest.php
```

These tests cover progression and repetition rules, authorization, HTTP validation, enrollment-history restrictions, transactional audit rollback, and preservation of attendance and examination results.

Run the student CSV import and export feature tests:

```bash
php artisan test tests/Feature/StudentCsvImportExportTest.php
```

Run the student document management feature tests:

```bash
php artisan test tests/Feature/StudentDocumentManagementTest.php
```

Run the academic class-subject assignment feature tests:

```bash
php artisan test tests/Feature/AcademicClassSubjectAssignmentTest.php
```

Run the teacher management feature tests:

```bash
php artisan test tests/Feature/TeacherManagementTest.php
```

Run the teacher-class-subject assignment feature tests:

```bash
php artisan test tests/Feature/TeachingAssignmentManagementTest.php
```

Run the attendance management feature tests:

```bash
php artisan test tests/Feature/AttendanceManagementTest.php
```

Run the examination management feature tests:

```bash
php artisan test tests/Feature/ExaminationManagementTest.php
```

Run examination scheduling and class timetable tests:

```bash
php artisan test tests/Feature/ExaminationSchedulingDatabaseTest.php
php artisan test tests/Feature/ExaminationSchedulingServiceTest.php
php artisan test tests/Feature/ExaminationSchedulingUpdateHttpTest.php
php artisan test tests/Feature/ExaminationClassTimetableTest.php
```

Run examination-related academic and relationship integrity tests:

```bash
php artisan test tests/Feature/ExaminationAcademicClassIntegrityTest.php
php artisan test tests/Feature/ExaminationAcademicRelationshipIntegrityTest.php
php artisan test tests/Feature/ExaminationTeacherIntegrityTest.php
php artisan test tests/Feature/ExaminationSubjectIntegrityTest.php
php artisan test tests/Feature/ExaminationTeachingAssignmentIntegrityTest.php
```

These suites cover optional scheduling, term and time validation, class/teacher conflicts, timetable permissions and filters, legacy examination compatibility, rescheduling, and linked-record safeguards. The normal automated test suite uses the in-memory SQLite configuration by default.

Dedicated MySQL integration tests supplement these feature tests with independent-process examination creation, rescheduling, and academic term coordination scenarios. See [MySQL Scheduling Integration Tests](docs/mysql-scheduling-integration.md).

Run the academic class management and calendar integration tests:

```bash
php artisan test tests/Feature/AcademicClassManagementTest.php
php artisan test tests/Feature/AcademicClassCalendarIntegrationTest.php
php artisan test tests/Feature/AcademicClassCalendarSettingsTest.php
php artisan test tests/Feature/AcademicClassCalendarAuditTest.php
```

The integration tests cover registered-year selection and validation, historical unregistered values, the configured current-year default, class detail rendering, and audit events for changed and unchanged updates.

Run the subject management feature tests:

```bash
php artisan test tests/Feature/SubjectManagementTest.php
```

Run the in-app notification tests:

```bash
php artisan test tests/Feature/NotificationControllerTest.php
php artisan test tests/Feature/NotificationServiceTest.php
php artisan test tests/Feature/SystemActivityNotificationTest.php
```

Notification event integration tests also run within the student registration, enrollment, attendance, examination, and student document management feature tests.

Run the audit log feature tests:

```bash
php artisan test tests/Feature/AuditLogTest.php
```

Run the dashboard and statistics feature tests:

```bash
php artisan test tests/Feature/DashboardTest.php
```

Run the academic report and presentation integration tests:

```powershell
php -d memory_limit=512M vendor/bin/pest tests/Feature/AcademicReportsTest.php tests/Feature/ReportPresentationServiceTest.php tests/Feature/DateFormattingServiceTest.php
```

These tests cover authentication, archived-student authorization, valid and invalid filters, audit metadata, empty exports, records beyond browser pagination, XLSX formula-injection protection, configured institution branding, localized academic and filter dates, timezone-aware generation timestamps, and PDF/XLSX presentation. PDF presentation tests inspect rendered Blade content passed to DomPDF; XLSX tests inspect generated workbook cells.

**Memory note for local testing:** PDF/XLSX exports can require more memory than the default PHP CLI limit. In the November 29, 2026 local verification, `php -d memory_limit=512M artisan test` encountered a 128 MB child-process memory limit while generating an XLSX report. Invoking Pest directly worked:

```powershell
php -d memory_limit=512M vendor/bin/pest
```

On **November 29, 2026**, this command completed **803 tests and 2,889 assertions** on the `feature/examination-timetable-scheduling` branch using the default in-memory SQLite test database. Targeted runs against an isolated MySQL 8.0.36 database passed **34 tests and 101 assertions**, and a separately executed legacy examination-update test passed **1 test and 5 assertions**. Independent PHP-worker experiments also verified the selected examination scheduling races described above. These historical results were recorded before the REST API feature. Following the REST API implementation, the complete local regression suite passed 866 tests (3,069 assertions) using php -d memory_limit=512M vendor/bin/pest on November 29, 2026. The 512 MB allowance is a local testing workaround, not a measured production requirement. On December 2, 2026, the complete local Pest suite passed **967 tests (3,518 assertions)** in 69.57 seconds with `php -d memory_limit=512M vendor/bin/pest`. This represents the recorded local regression baseline for that development stage. On **December 5, 2026**, following the academic factory integrity improvements, the complete local Pest regression suite passed **1,000 tests (3,625 assertions)** in 121.10 seconds using `php -d memory_limit=512M vendor/bin/pest`.

Run the application settings and localization tests:

```bash
php artisan test tests/Feature/ApplicationSettingTest.php
php artisan test tests/Feature/ApplicationSettingsServiceTest.php
php artisan test tests/Feature/ApplicationSettingManagementTest.php
php artisan test tests/Feature/DateFormattingServiceTest.php
php artisan test tests/Feature/WebMiddlewareConfigurationTest.php
```

The notification controller tests also verify configured timestamp rendering. Settings tests cover authorization, validation, persistence, caching, audit logging, transaction rollback, HTML escaping, and preservation of historical academic records.

Run the academic-calendar feature tests:

```bash
php artisan test tests/Feature/AcademicCalendarAuditIntegrityTest.php
php artisan test tests/Feature/AcademicCalendarAuthorizationTest.php
php artisan test tests/Feature/AcademicCalendarBackwardCompatibilityTest.php
php artisan test tests/Feature/AcademicCalendarDatabaseTest.php
php artisan test tests/Feature/AcademicCalendarHttpValidationTest.php
php artisan test tests/Feature/AcademicCalendarManagementTest.php
php artisan test tests/Feature/AcademicCalendarNavigationTest.php
php artisan test tests/Feature/AcademicCalendarSettingsIntegrationTest.php
php artisan test tests/Feature/AcademicCalendarTransactionTest.php
php artisan test tests/Feature/AcademicTermServiceTest.php
php artisan test tests/Feature/AcademicYearServiceTest.php
```

The academic-calendar tests cover dates and overlaps, database constraints, permissions, navigation, settings compatibility, audit integrity, and transactional rollback. Separate local MySQL checks have also exercised selected academic-calendar and student-promotion concurrency scenarios with independent processes. These are targeted tests rather than exhaustive proof of behavior under all concurrent workloads; the temporary student-promotion test harness is not part of the application.

Run the academic timetable and scheduling feature tests:

```bash
php artisan test tests/Feature/TimetableEntryDatabaseTest.php
php artisan test tests/Feature/TimetableCreationHttpTest.php
php artisan test tests/Feature/TimetableDirectoryTest.php
php artisan test tests/Feature/TimetableManagementHttpTest.php
php artisan test tests/Feature/TimetableUpdateHttpTest.php
php artisan test tests/Feature/TimetableWeeklyViewsTest.php
php artisan test tests/Feature/TimetableNavigationTest.php
php artisan test tests/Feature/TimetableSchedulingServiceTest.php
php artisan test tests/Feature/TimetableAcademicYearIntegrityTest.php
php artisan test tests/Feature/TimetableCalendarCoordinationTest.php
```

The timetable tests cover lesson validation, overlapping time slots, permissions, HTTP workflows, class and teacher weekly views, academic-year integrity, and related-record safeguards. The class weekly view also rejects a registered term from another academic year. The timetable entry factory generates matching academic-term and class-year relationships by default. The academic term factory derives default term dates from the associated academic-year boundaries. Explicitly supplied attributes and relationships remain supported, including intentionally inconsistent fixtures for negative regression tests.

### Academic Factory Integrity Tests

Run the dedicated factory integrity regression tests:

```bash
php -d memory_limit=512M vendor/bin/pest tests/Feature/TimetableFactoryIntegrityTest.php
```

The suite contains 15 regression tests covering:

- Academic term dates derived from parent academic-year boundaries.
- Academic years spanning multiple calendar years.
- Short academic-year periods.
- Consistent default timetable relationships.
- Multiple generated timetable fixtures.
- Explicit academic term and teaching assignment overrides.
- Reuse of existing academic years and terms.
- Nested factory relationship overrides.
- Laravel factory association methods.
- Preservation of explicitly supplied attributes and intentionally inconsistent relationships for negative tests.

Default academic terms use an approximately three-month inclusive period, capped at the parent academic year's end date.

When only a teaching assignment is supplied, the timetable factory resolves a compatible academic year and reuses the first available term in term-number order, or generates a term when necessary.

These behaviors improve test fixture reliability without changing production scheduling rules, database schemas, or existing academic records.

### MySQL Scheduling Integration Tests

The project includes a dedicated MySQL 8.0/InnoDB integration suite under `tests/Integration/MySQL`.

The automated scenarios cover:

- Independent PHP-process row-lock contention.
- Concurrent timetable creation involving a shared class.
- Concurrent timetable creation involving a shared teacher across different classes.
- Concurrent same-class examination creation.
- Concurrent same-class examination rescheduling.
- Academic term modification competing with examination creation.

The suite verifies independent database connections, selected concurrency coordination points, committed database state, rejected-operation integrity, and corresponding audit events.

These tests execute through the dedicated **MySQL Scheduling Integration** GitHub Actions workflow using a disposable database and synthetic academic records.

The normal SQLite unit and feature test suite remains unchanged. The integration scripts must not be executed against ordinary development or production databases.

See [MySQL Scheduling Integration Tests](docs/mysql-scheduling-integration.md) for reproduction instructions, environment requirements, and known limitations.

### HTTP Security Header Regression Tests

Run the dedicated security header regression suite:

```bash
php -d memory_limit=512M vendor/bin/pest tests/Feature/SecurityHeadersTest.php
```

The suite contains 24 regression tests covering default security headers, public and authenticated responses, authentication redirects, REST API responses, Laravel-rendered errors, conditional HSTS, optional report-only CSP, streamed downloads, and response integrity.

On **December 5, 2026**, following the HTTP security header implementation, the complete local Pest regression suite passed **1,024 tests (3,741 assertions)** in 83.47 seconds.

See [Application Security Documentation](docs/security.md) for configuration details and known limitations.

### Authentication and Session Security Regression Tests

Run the dedicated authentication and session security regression suites:

```bash
php -d memory_limit=512M vendor/bin/pest tests/Feature/AuthenticationVersionTest.php tests/Feature/AuthenticationSessionSecurityTest.php tests/Feature/RememberMeSecurityTest.php tests/Feature/LoginRateLimitingTest.php tests/Feature/SensitiveResponseCachingTest.php tests/Feature/SessionCookieSecurityTest.php tests/Feature/WebMiddlewareConfigurationTest.php
```

Authentication and session security hardening adds 107 automated regression cases covering account authentication versions, session revocation, transaction rollback, remember-me authentication, login rate limiting, confidential response caching, cookie security, and middleware configuration.

On **December 6, 2026**, the complete local Pest regression suite passed **1,131 tests (4,433 assertions)** in 109.66 seconds using PHP 8.5.12.

See [Application Security Documentation](docs/security.md) for the implementation architecture and verification limitations.

### Authorization Security Regression Tests

Run the six dedicated authorization regression suites:

```bash
php -d memory_limit=512M vendor/bin/pest tests/Feature/PolicyAccountEligibilityTest.php tests/Feature/PolicyActionAuthorizationTest.php tests/Feature/GateAuthorizationIntegrationTest.php tests/Feature/PersistedAdministratorTest.php tests/Unit/PersistedAdministratorTransactionTest.php tests/Feature/WebAccountEligibilityTest.php
```

These suites contain 628 cases. Another 30 cases extend existing resource and service regression suites, for a total of 658 additional cases. They cover policy eligibility, policy actions, Gate integration, ownership, academic relationship integrity, transactional administrator revalidation, and web role eligibility.

On **December 6, 2026**, the complete local suite was reported passing **1,789 tests**, with zero failures. See [Application Security Documentation](docs/security.md) for the verification scope and limitations.

### Input Validation and File Security Regression Tests

The implementation adds 437 regression cases to the previous application baseline of 1,789 tests.

Dedicated regression suites cover:

- `SearchInputValidationTest`
- `MassAssignmentProtectionTest`
- `StudentDocumentContentValidationTest`
- `StudentDocumentPathTest`
- `StudentDocumentFilenameTest`
- `StudentCsvImportSecurityTest`
- `StudentCsvExportSecurityTest`
- `CsvCellFormatterTest`
- `AcademicXlsxExportSecurityTest`
- `ReportExportPathTest`
- `UntrustedContentRenderingTest`

Additional cases extend existing document management, student promotion, report request, generation, download, and cleanup suites.

Run the complete regression suite:

```bash
php -d memory_limit=512M vendor/bin/pest
```

**Recorded local verification — December 9, 2026**

| Verification | Result |
|---|---|
| Previous regression baseline | 1,789 tests |
| Additional regression cases | 437 |
| Complete regression suite | 2,226 passed |
| Assertions | 8,097 |
| Failed tests | 0 |
| Execution duration | 178.84 seconds |
| Laravel Pint | 341 files passed |
| PHP version | 8.5.12 |
| Automated test count increase | 24.43% |

Composer validation, dependency security auditing, platform requirements, configuration caching, route caching, event caching, Blade compilation, and the Vite production build also passed during earlier implementation verification.

These results represent local development verification, not source code coverage, production security certification, or exhaustive integration coverage.

### Production Security and Release Verification Tests

The production-focused regression suites use synthetic configuration, isolated file artifacts and test databases.

```bash
php artisan test tests/Feature/ProductionConfigurationReadinessTest.php
php artisan test tests/Feature/ProductionDeploymentVerificationTest.php
php artisan test tests/Feature/ProductionDiagnosticConfidentialityTest.php
php artisan test tests/Feature/ProductionExceptionResponseTest.php
```

The complete Pest suite and cached-runtime CI probes additionally exercise HTTPS, session/CSRF, database/cache, worker/scheduler and private-storage boundaries. Do not run the test suite against a production database, storage root or secrets.

See [Production Deployment Readiness](docs/production-deployment.md) for the read-only release commands and their limitations.

### Additional Unit and Feature Tests

Run the grade calculator unit tests:

```bash
php artisan test tests/Unit/GradeCalculatorTest.php
```

Run tests matching a particular name:

```bash
php artisan test --filter=AuthenticationTest
```

The automated test environment is configured to use an in-memory SQLite database through `phpunit.xml`. This keeps test records separate from the development database.

Run code formatting and view compilation checks:

```bash
php vendor/bin/pint --test
php artisan view:cache
php artisan view:clear
```

### Asynchronous report export regression tests

```bash
php -d memory_limit=512M vendor/bin/pest tests/Feature/GenerateReportExportJobTest.php tests/Feature/ReportExportWorkflowTest.php tests/Feature/ReportExportRequestHttpTest.php tests/Feature/ReportExportDownloadTest.php tests/Feature/ReportExportPdfParityTest.php
```

The benchmark harness is under `tests/Benchmarks/ReportExportBaselineTest.php`. Benchmarks must be interpreted using their actual dataset sizes, timings, output sizes, and memory measurements; synthetic results and Chromium browser-process memory should not be presented as production guarantees. See [report export performance documentation](docs/report-export-performance.md).

### Load Testing, Capacity Planning and Stress Testing (Issue #95)

The isolated HTTP load-testing harness exercises synthetic academic datasets with baseline, load, stress and recovery stages, verifies API and authenticated report response contracts, and records throughput, error rates and latency percentiles. The dedicated CI workflow publishes aggregate measurements. Capacity estimates apply only to the measured fixture environment and do not establish production performance guarantees.

Run `python3 scripts/load-test/run.py --profile smoke --size small --output load-smoke.json` after installing dependencies and building assets. See the [Load Testing and Capacity Planning Guide](docs/load-testing.md) for dataset sizes, interpretation, safeguards and deployment validation.

## Frontend Development

Start the Vite development server:

```bash
npm run dev
```

Build production frontend assets:

```bash
npm run build
```

## Continuous Integration

GitHub Actions is configured to automatically verify the application.

The Laravel CI workflow runs when:

- Code is pushed to a branch.
- A pull request targets `main`.
- The workflow is started manually.

The workflow:

1. Checks out the repository.

2. Sets up PHP and Composer.

3. Sets up Node.js.

4. Installs Composer dependencies.

5. Prepares the Laravel environment.

6. Installs npm dependencies.

7. Builds frontend assets using Vite.

8. Verifies production readiness with isolated configuration, route and event caches, compiled Blade views, release assets and disposable SQLite migrations; verifies rejection of incomplete releases.

9. Runs Pest with an explicit 512 MB PHP memory limit (`php -d memory_limit=512M vendor/bin/pest`).

The workflow uses SQLite for automated testing and does not require access to the local development database.

### Dedicated Integration Workflows

In addition to the standard Laravel CI workflow, the project includes dedicated integration workflows for database-specific scheduling behavior and Linux report export processing.

| Workflow | Purpose |
|---|---|
| Laravel CI | Application regression testing, dependency audits, frontend build and isolated cached-production release verification, including SQLite migrations. |
| Report Export Linux Integration | Linux queue-worker processing, export recovery, worker interruption, and Chromium PDF generation. |
| Security and Dependency Assurance | Tracked-file privacy checks and locked Composer, frontend and browser dependency audits. |
| MySQL Scheduling Integration | Independent-process MySQL/InnoDB scheduling concurrency and database integrity verification. |

The MySQL Scheduling Integration workflow uses Ubuntu 24.04, PHP 8.4, and an isolated MySQL 8.0 service.

Integration workflows complement the normal automated test suite and use synthetic data without requiring access to production systems.

See the following documentation for additional details:

- [Academic Report Export Performance and Reliability](docs/report-export-performance.md)
- [Application Performance and Scalability](docs/application-performance.md)
- [Load Testing, Capacity Planning and Stress Testing](docs/load-testing.md)
- [End-to-End Browser Testing, Accessibility and User Experience Assurance](docs/browser-testing-accessibility.md)
- [Application Monitoring and Operational Reliability](docs/operational-monitoring.md)
- [Production Deployment Automation and Infrastructure Management](docs/deployment-automation.md)
- [MySQL Scheduling Integration Tests](docs/mysql-scheduling-integration.md)

## Development Workflow

The project follows an incremental feature-based Git workflow.

1. Keep the `main` branch synchronized with GitHub.

2. Create a dedicated branch for each feature or maintenance task.

3. Implement the changes.

4. Run automated tests and frontend build checks.

5. Review and commit the changes.

6. Push the feature branch to GitHub.

7. Open a pull request targeting `main`.

8. Review and merge the pull request after verification.

Example:

```bash
git switch main
git pull --ff-only origin main
git switch -c feature/your-feature-name
```

### End-to-End Browser Testing, Accessibility and User Experience Assurance (Issue #97)

The isolated Playwright suite exercises real Chromium, Firefox and WebKit browser journeys for authentication, student record lifecycle, notifications and queued report exports. It verifies responsive layouts, keyboard interaction, accessible validation feedback, selected automated WCAG rule checks and private-download boundaries. The dedicated CI workflow publishes aggregate-only results; automated checks are not a complete accessibility conformance assessment.

See the [Browser Testing and Accessibility Guide](docs/browser-testing-accessibility.md) for local setup, workflow coverage, isolation, results and manual review requirements.

## Release Readiness and Acceptance

The automated release rehearsal now verifies the packaged production application against an isolated MySQL database. It checks complete migrations, InnoDB, secure role-based authentication, CSRF boundaries, student registration and duplicate rejection, API token lifecycle, persisted audit records and rejection of changed prepared caches. Cross-browser acceptance also includes attendance and examination result persistence.

See [Final User Acceptance Testing and Release Readiness](docs/release-readiness.md) for the acceptance matrix, evidence requirements, target-environment checklist and go/no-go decision. Successful CI does not establish stakeholder sign-off or live deployment approval.

## Maintenance and Deployment Roadmap

The v1.0.0 scope concludes the planned initial development cycle. Ongoing work consists of dependency and security maintenance, deployment-specific verification and future improvements through reviewed issues.

Academic Year and Term Management, Academic Class and Calendar Integration, Student Promotion and Academic Progression, Academic Timetable and Scheduling Management, Examination Timetable and Scheduling Integration, and the REST API foundation are implemented features. The REST API foundation was merged through PR #56 (Issue #55). See [academic-calendar documentation](docs/academic-calendar.md) and [REST API documentation](docs/rest-api.md).

### Further Quality Improvements

- Complete target-environment deployment benchmarking, including queue-worker resource limits, Chromium process-level memory, workload capacity, and process supervision.
- Cross-browser integration now exercises authentication, student workflows, Export Center, notifications and authorization with automated accessibility and responsive checks. Continue manual accessibility audits and deployment-specific device/assistive-technology verification.
- Advanced database integrity: enrollment uniqueness and activation are rechecked under student locks; promotions lock both related classes and the destination year. The MySQL integration suite covers eight additional ordered enrollment, promotion, rollback and related-record races with observed lock waits. See [MySQL Scheduling Integration](docs/mysql-scheduling-integration.md). Further deployment-specific contention and scheduling scenarios remain ongoing verification.
- Review scheduled dependency audit findings and maintain privacy and security regression coverage.
- Complete stakeholder acceptance and authorized target-environment validation using [Release Readiness and Acceptance](docs/release-readiness.md) before deploying the stable software on a real production host.
- Validate the opt-in CSP profile against actual deployment origins and browsers before activation ([CSP guide](docs/content-security-policy.md)).
- Validate deployment-specific backup and restore readiness, coordinated production capture, off-site storage and recovery objectives; isolated recovery verification was completed in Issue #83.
- Production deployment automation includes checksummed release artifacts, guarded release preparation and activation, and Linux infrastructure templates. See [Deployment Automation](docs/deployment-automation.md). Verify target-environment deployment infrastructure, TLS, process supervision, shared storage and operational capacity. Opt-in operational health monitoring, queue and scheduler freshness, protected health snapshots and confidential performance diagnostics are implemented; see [Application Monitoring and Operational Reliability](docs/operational-monitoring.md).
- Application performance optimization and scalability: dashboard aggregate consolidation, report pagination efficiency, indexed academic date ranges, and API field projection are implemented. See [Application Performance and Scalability](docs/application-performance.md) for query budgets and deployment considerations.

## Project Structure

```text
student-management-system/
├── app/
│   ├── Console/
│   ├── Contracts/
│   ├── Exports/
│   ├── Jobs/
│   ├── Http/
│   │   ├── Controllers/
│   │   ├── Middleware/
│   │   ├── Resources/
│   │   └── Requests/
│   ├── Notifications/
│   ├── Models/
│   ├── Policies/
│   └── Services/
│       ├── AcademicCalendar/
│       ├── Examinations/
│       ├── Reports/
│       ├── StudentEnrollments/
│       ├── StudentPromotions/
│       └── Timetables/
├── bootstrap/
├── config/
├── database/
│   ├── factories/
│   ├── migrations/
│   └── seeders/
├── resources/
│   ├── css/
│   ├── js/
│   └── views/
│       ├── academic-years/
│       ├── academic-terms/
│       ├── academic-classes/
│       ├── audit-logs/
│       ├── examinations/
│       ├── student-promotions/
│       ├── reports/
│       │   └── exports/
│       ├── notifications/
│       ├── settings/
│       ├── timetables/
│       └── students/
│           └── documents/
├── docs/
│   ├── academic-calendar.md
│   ├── mysql-scheduling-integration.md
│   ├── report-export-center.md
│   ├── report-export-performance.md
│   ├── production-deployment.md
│   ├── security.md
│   └── rest-api.md
├── routes/
├── storage/
│   └── app/
│       └── private/
│           └── student-documents/
├── tests/
│   ├── Benchmarks/
│   ├── Feature/
│   ├── Integration/
│   │   └── MySQL/
│   └── Unit/
├── .github/
│   └── workflows/
├── composer.json
├── package.json
└── README.md
```

## Privacy and Security

- Only synthetic student and teacher information should be used in development and demonstrations.
- Never commit passwords, API tokens, database credentials, or other environment secrets.
- Require active administrator or staff accounts for API token issuance and continued token use.
- Require authenticated bearer tokens with the `read` ability and existing resource policy authorization for API directories.
- Reject API-issued tokens at their seven-day expiry. Run the Laravel scheduler to prune records expired for more than 24 hours.
- Restrict REST API responses to explicitly approved fields; do not expose student or teacher contact information in directory responses.
- Use HTTPS for production API traffic; keep actual bearer tokens out of repository examples and logs.
- Use strong passwords for administrator accounts.
- Store student documents in private storage rather than publicly accessible directories.
- Generate unique filenames for uploaded documents.
- Validate uploaded file types and file sizes.
- Enforce authorization rules for student records and associated documents.
- Restrict audit log access to administrators.
- Restrict notification access and read-status updates to the owning user.
- Limit student document upload notifications to authorized administrator and staff accounts.
- Avoid storing sensitive information in audit log properties.
- Restrict application settings management to active administrators.
- Validate configuration values and escape configurable institution names in HTML.
- Keep application credentials outside database-backed settings.
- Preserve UTC timestamps and historical academic data when display preferences change.
- Reject overlapping academic-year and term periods and use transactional calendar writes with audit logging.
- Reject overlapping class and teacher lessons within an academic term, protect scheduled dependencies through participating write paths, and record timetable changes transactionally.
- Reject overlapping scheduled examinations for the same class or teacher; enforce compatible academic terms and time ranges under shared calendar and timetable transaction locks.
- Protect future examination schedules from incompatible changes to teachers, classes, subjects, and class-subject relationships, and preserve historical examination relationships and term boundaries.
- Validate class timetable term filters against the class academic year while allowing teacher schedules to span academic years.
- Preserve the existing numeric academic-year fields when introducing new calendar records. Require registered years for newly created classes and year changes while allowing unchanged historical years during class edits.
- Allow only active administrators to create promotions, while allowing authorized staff to view progression history.
- Preserve attendance and examination results against the original enrollment after a promotion, and retain promotion-linked enrollment dates and statuses.
- Use transactions and consistent student-row locking for supported Active enrollment and promotion writes; note that an additional database-level constraint would be needed to enforce one Active enrollment independently of all application writers.
- Validate class, subject, and date filters for academic report downloads.
- Apply active-account and student archive authorization checks to PDF and XLSX exports.
- Recheck export permissions before asynchronous generation and download; restrict private files to authorized requesters.
- Use attempt-scoped paths and conditional state transitions to protect asynchronous export state against stale workers.
- Keep academic report exports non-public and avoid caching student PDF responses.
- Record successful export metadata without copying private academic record contents into the audit log.
- Bind academic XLSX text explicitly as strings and apply field-specific CSV formatting to mitigate formula interpretation; CSV behavior varies by spreadsheet application.
- Review authorization rules when adding new functionality.
- Test security-sensitive changes before merging them into `main`.

The application includes centralized HTTP security headers, configurable HTTPS-only HSTS, and optional report-only or controlled enforcement Content Security Policy support. Security headers complement existing authentication, authorization, private storage, and request validation controls.

Authentication and session security is strengthened through versioned authentication state, database-backed session revocation, persistent credential rotation, layered web login rate limiting, and centralized sensitive response cache protection. Production session cookie and HTTPS configuration require environment-specific verification.

Input and file security controls include bounded CSV processing, validated private document and report paths, filename sanitization, selected server-controlled attribute protection, and type-safe form restoration. Upload validation is not malware scanning, and canonical paths do not independently establish filesystem-level isolation.

Production validation redirects retain only bounded, form-specific body input; credentials, unknown fields and unrelated query data are excluded. The tracked-file privacy gate checks the reviewed Git tree for prohibited runtime files and selected credential signatures before release packaging. The Security and Dependency Assurance workflow performs locked Composer and npm audits on pull requests, main pushes and a weekly schedule, with read-only checkout and commit-pinned CI actions.

See [Application Security Documentation](docs/security.md) for configuration requirements, verified behavior, and implementation limitations, and [Security Policy](SECURITY.md) for private vulnerability reporting.

## Project Status

**Pre-release engineering checkpoint:** On December 29, 2026, [post-merge Laravel CI](https://github.com/sasirubandara/student-management-system/actions/runs/52484554432) on main commit `1a1a587` passed **4,638 tests with 26,446 assertions and zero failures** (100.26 seconds). [Release Automation](https://github.com/sasirubandara/student-management-system/actions/runs/52484554435) passed 23 packaged MySQL acceptance checkpoints, and all 12 browser journeys passed across Chromium, Firefox and WebKit. The published release notes link the exact version commit and its subsequent verification evidence. These are engineering checkpoints, not live production deployment or performance benchmarks.

**Current status:** Academic timetable and scheduling management, examination timetable and scheduling integration, REST API foundation, student management, student CSV import and export, student document management, teacher management, academic year and term management, academic class management and calendar integration, subject management, class-subject assignment, teacher-class-subject assignment, student enrollment management, student promotion and academic progression, attendance management, examination and grade management, academic reports **with PDF/XLSX downloads**, dashboard and statistics, audit logs and activity history, in-app notifications, authentication, role-based authorization, user management, account activation, user profile/account settings, advanced search and filtering, dashboard analytics, Notification Center enhancements, and application settings and configuration management have been implemented.

Academic years and terms can be created and updated by active administrators and viewed by active staff. Calendar date validation prevents overlapping years and terms, and the calendar integrates with Application Settings without replacing existing numeric year identifiers. Calendar writes and audit events use shared database transactions. The academic-class/calendar integration offers registered-year selection for new and changed class-year assignments while retaining unchanged historical values and showing registered calendar details on class profiles. See [Academic Calendar Documentation](docs/academic-calendar.md).

The application supports administrator-controlled teacher management, many-to-many relationships between academic classes and subjects, teacher assignments to class-subject combinations, weekly academic timetables with class/teacher overlap protection and read-only staff access, subject-based attendance recording, optional examination scheduling by term and time, class examination timetable views, student examination results, configurable grade calculation, a dashboard with academic and attendance summaries, and read-only academic reporting.

Student records can be imported and exported using CSV files. The import functionality validates individual records, identifies duplicates, and reports row-level errors while allowing valid records to be imported. The export functionality supports active student records and current search criteria, with field-specific formatting to mitigate spreadsheet formula interpretation.

Student document management allows administrators and staff to upload, view, and download documents associated with student profiles according to their permissions. Supported formats include PDF, JPG, JPEG, and PNG, with a maximum upload size of 5 MB. Documents are stored using generated filenames in private storage. Document downloads enforce authentication and student ownership checks, while document deletion is restricted to administrators.

The timetable module provides term-specific weekly lesson schedules for classes and teachers, with administrator-only scheduling changes and staff read access. It rejects conflicting class or teacher lessons, protects related records against incompatible edits, and audits committed timetable changes. The examination scheduling integration additionally provides term-filtered class examination timetables, rejects class and teacher examination conflicts, and protects associated academic records. Dedicated automated MySQL/InnoDB integration tests verify selected timetable creation conflicts, examination creation and rescheduling conflicts, academic term coordination, committed database state, and audit integrity using independent PHP processes. These tests supplement earlier manual concurrency experiments without claiming exhaustive concurrency safety.

The dashboard displays summary cards, enrollment and attendance status totals, upcoming examinations, and recent student, enrollment, and attendance records. Archived student and teacher counts are visible to administrators only.

Academic reports include student enrollment, attendance, and examination history, as well as filtered attendance and examination summaries. Each report category supports PDF and Excel (XLSX) downloads. Attendance and examination exports support class, subject, and date filtering with readable labels and complete matching datasets. PDF/XLSX exports use the configured institution name and optional contact details, selected calendar-date format, and timezone-aware report generation timestamps. These display preferences do not alter validated query filters or stored records. Administrators can view and export archived students' historical academic reports, while staff users are restricted to active student reports. Exports include authorization checks, audit events, and spreadsheet formula-injection protection.

Attendance sessions and examinations are linked to teaching assignments, while individual attendance records and examination results are linked to student enrollments. Promotions complete an original enrollment and create a separate Active destination enrollment, without moving historical attendance or examination results. The promotion history table connects source and destination enrollments and records the progression type, date, administrator, and related audit event. Historical academic records are protected through database relationships and deletion restrictions.

The audit logging system records important authentication, user management, student, teacher, enrollment, promotion, timetable, attendance, examination, academic class, academic year and term, CSV, document, and PDF/XLSX academic report export activities. Administrators can search and filter audit records and view individual activity details. Staff users cannot access the audit log interface.

Audit records are designed to exclude sensitive credentials and unnecessary personal information. Changes to student and teacher records are tracked through changed field names, while document audit entries avoid storing file paths, original filenames, descriptions, and file contents. The application provides a read-only audit log interface.

The in-app notification system informs other active users about student registration, enrollment creation, attendance session creation, examination scheduling, and student document uploads. Each user can view and mark their own notifications as read; document upload notifications are limited to administrators and staff.

Advanced search and filtering, dashboard analytics, and the enhanced Notification Center improve access to academic information and system activity. Notification filters, pagination, read actions, and accessible status indicators support day-to-day use.

The application settings module provides administrator-controlled institution information, academic defaults, and localization preferences. Registered academic calendar years appear as suggestions while the saved setting remains numeric. Settings updates are validated, cached, and audited. Configured branding is reflected in the authenticated navigation and academic report exports, a configured academic year is preselected in new class forms only when registered, and notification and report timestamps use the selected display preferences.

[Issue #77](https://github.com/sasirubandara/student-management-system/issues/77) extends the API introduced in PR #56 with transactional token issuance, account-level revocation, stricter expiry checks and independent web and API rate limits.

The asynchronous report export backend supports request creation, queued PDF/XLSX generation, processing-state tracking, authorization-controlled private downloads, recovery commands, and configurable DomPDF/Chromium PDF rendering. The backend (Issue #59) and user-facing Export Center (Issue #60) are implemented. Dedicated Linux integration verification was merged through PR #64, closing Issue #62. Existing synchronous report downloads remain available. See the [Export Center guide](docs/report-export-center.md).

Automated testing and GitHub Actions support the development workflow. On **December 2, 2026**, the recorded local Pest regression baseline completed **967 tests (3,518 assertions)** using `php -d memory_limit=512M vendor/bin/pest` on PHP 8.5.12. Laravel Pint, Composer validation, Composer security auditing, and the production Vite build also passed during that development checkpoint.

On **December 5, 2026**, Laravel CI, Report Export Linux Integration, and MySQL Scheduling Integration completed successfully against commit `6313b88` during verification of PR #66.

Academic factory integrity improvements ensure that default timetable fixtures use matching academic-term and class-year relationships and that generated academic term dates remain within their parent academic-year boundaries. Explicit factory customization and intentionally inconsistent negative-test fixtures remain supported.

On **December 5, 2026**, the complete local regression suite reached **1,000 passing tests (3,625 assertions)** in 121.10 seconds using PHP 8.5.12. Laravel Pint passed across 303 files, Composer validation and platform requirement checks passed, no security vulnerability advisories were reported, Blade view compilation succeeded, and the Vite production build completed successfully.

These results establish the local verification baseline for the factory integrity improvements. Dedicated MySQL and Linux integration compatibility is subject to GitHub Actions verification.

HTTP security header hardening introduces a centralized browser security baseline for Laravel-generated web, API, download, and exception responses. Configurable HSTS and optional report-only Content Security Policy support preserve local development and existing frontend compatibility.

On **December 5, 2026**, the complete local Pest regression suite passed **1,024 tests (3,741 assertions)** in 83.47 seconds using PHP 8.5.12, including 24 dedicated security header regression tests. Laravel Pint passed across 306 files, Composer validation and platform requirement checks passed, no security vulnerability advisories were reported, Blade view compilation succeeded, and the Vite production build completed successfully. Configuration caching, inspection of all security defaults, and cache clearing were also verified successfully.

These results establish the local verification baseline for HTTP security header hardening. Dedicated CI workflows and production infrastructure compatibility require separate verification.

Authentication and session security hardening introduces versioned authentication state, transactional session lifecycle protection, remember-me credential revocation, dedicated web login rate limiting, and confidential response cache protection.

On **December 6, 2026**, the complete local Pest regression suite passed **1,131 tests (4,433 assertions)** in 109.66 seconds using PHP 8.5.12, including 107 newly added authentication and session security regression cases. Laravel Pint passed across 316 files, Composer validation and platform requirements passed, no security vulnerability advisories were reported, and the Vite production build completed successfully.

Configuration, route, event, and Blade caching were verified successfully. The authentication version migration was also applied to the local development database.

These results establish the local verification baseline for authentication and session security hardening. Production infrastructure compatibility and dedicated CI workflow results require separate verification.

Authorization security hardening strengthens account eligibility, policy enforcement, resource ownership regression coverage, and persisted administrator authorization for selected academic mutations.

On **December 6, 2026**, the complete local Pest regression suite was reported passing **1,789 tests**, including 658 additional authorization regression cases, with zero failures. Final quality checks and dedicated CI compatibility verification remain separate from this local result. SQLite regression results do not establish exhaustive MySQL concurrency safety or production security certification.

Input validation and file security hardening strengthens selected request validation, server-controlled attribute protection, private student document handling, CSV resource limits, spreadsheet export formatting, academic report file lifecycle validation, and type-safe Blade form restoration.

On **December 9, 2026**, the complete local Pest regression suite passed **2,226 tests (8,097 assertions)** in 178.84 seconds using PHP 8.5.12, including 437 additional regression cases. Laravel Pint passed across 341 files. Composer validation, dependency security auditing (no advisories reported), platform requirements, configuration caching, route caching, event caching, Blade compilation, and the Vite production build also passed during earlier implementation verification.

The implementation introduces no new database migrations or application dependencies. Dedicated CI verification for this feature and production infrastructure compatibility remain separate from the recorded local results.

These results represent verified development and CI checkpoints. They do not constitute production deployment certification, exhaustive concurrency verification, or production workload benchmarking.

---

Built as a continuous learning and software development portfolio project.