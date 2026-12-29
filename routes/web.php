<?php

use App\Http\Controllers\AcademicClassController;
use App\Http\Controllers\AcademicClassSubjectController;
use App\Http\Controllers\AcademicTermController;
use App\Http\Controllers\AcademicYearController;
use App\Http\Controllers\ApplicationSettingController;
use App\Http\Controllers\AttendanceSessionController;
use App\Http\Controllers\AuditLogController;
use App\Http\Controllers\AuthController;
use App\Http\Controllers\DashboardController;
use App\Http\Controllers\ExaminationController;
use App\Http\Controllers\ExaminationResultController;
use App\Http\Controllers\ExaminationTimetableController;
use App\Http\Controllers\NotificationController;
use App\Http\Controllers\OperationalHealthController;
use App\Http\Controllers\ProfileController;
use App\Http\Controllers\ReportController;
use App\Http\Controllers\ReportExportCenterController;
use App\Http\Controllers\ReportExportController;
use App\Http\Controllers\ReportExportRequestController;
use App\Http\Controllers\StudentAttendanceController;
use App\Http\Controllers\StudentController;
use App\Http\Controllers\StudentCsvController;
use App\Http\Controllers\StudentDocumentController;
use App\Http\Controllers\StudentEnrollmentController;
use App\Http\Controllers\StudentPromotionController;
use App\Http\Controllers\SubjectController;
use App\Http\Controllers\TeacherController;
use App\Http\Controllers\TeachingAssignmentController;
use App\Http\Controllers\TimetableEntryController;
use App\Http\Controllers\UserController;
use Illuminate\Support\Facades\Route;

// Public home page
Route::get('/', function () {
    return view('welcome');
});

// Guest authentication routes
Route::middleware('guest')->group(function () {

    Route::get('/login', [AuthController::class, 'create'])
        ->name('login');

    Route::post('/login', [AuthController::class, 'store'])
        ->middleware('throttle:login')
        ->name('login.store');

});

// Logout route
Route::post('/logout', [AuthController::class, 'destroy'])
    ->middleware(['auth', 'active'])
    ->name('logout');

// Protected application routes
Route::middleware([
    'auth',
    'active',
    'supported.role',
    'auth.version',
    'auth.session',
])->group(function () {

    // Application dashboard
    Route::get('/dashboard', [DashboardController::class, 'index'])
        ->name('dashboard');

    Route::get('/operations/health', OperationalHealthController::class)
        ->middleware('throttle:12,1')
        ->name('operations.health');

    // Personal account profile
    Route::get('/profile', [ProfileController::class, 'edit'])
        ->name('profile.edit');

    Route::patch('/profile', [ProfileController::class, 'update'])
        ->middleware('throttle:10,1')
        ->name('profile.update');

    Route::put('/profile/password', [ProfileController::class, 'updatePassword'])
        ->middleware('throttle:5,1')
        ->name('profile.password.update');

    // Reports
    Route::get('/reports', [ReportController::class, 'index'])
        ->name('reports.index');

    Route::get(
        '/reports/exports',
        [ReportExportCenterController::class, 'index']
    )
        ->middleware('throttle:30,1')
        ->name('reports.exports.index');

    Route::post(
        '/reports/exports',
        [ReportExportRequestController::class, 'store']
    )
        ->middleware('throttle:10,1')
        ->name('reports.exports.store');

    Route::get(
        '/reports/exports/{exportUuid}',
        [ReportExportRequestController::class, 'show']
    )
        ->middleware('throttle:60,1')
        ->name('reports.exports.show');

    Route::get(
        '/reports/exports/{exportUuid}/download',
        [ReportExportRequestController::class, 'download']
    )
        ->middleware('throttle:10,1')
        ->name('reports.exports.download');

    Route::get('/reports/attendance', [ReportController::class, 'attendance'])
        ->name('reports.attendance');

    Route::get(
        '/reports/attendance/export/pdf',
        [ReportExportController::class, 'attendancePdf']
    )->name('reports.attendance.export.pdf');

    Route::get(
        '/reports/attendance/export/excel',
        [ReportExportController::class, 'attendanceExcel']
    )->name('reports.attendance.export.excel');

    Route::get('/reports/examinations', [ReportController::class, 'examinations'])
        ->name('reports.examinations');

    Route::get(
        '/reports/examinations/export/pdf',
        [ReportExportController::class, 'examinationsPdf']
    )->name('reports.examinations.export.pdf');

    Route::get(
        '/reports/examinations/export/excel',
        [ReportExportController::class, 'examinationsExcel']
    )->name('reports.examinations.export.excel');

    Route::get('/reports/students', [ReportController::class, 'students'])
        ->name('reports.students.index');

    Route::get('/reports/students/{student}', [ReportController::class, 'student'])
        ->withTrashed()
        ->name('reports.students.show');

    Route::get(
        '/reports/students/{student}/export/pdf',
        [ReportExportController::class, 'studentPdf']
    )
        ->withTrashed()
        ->name('reports.students.export.pdf');

    Route::get(
        '/reports/students/{student}/export/excel',
        [ReportExportController::class, 'studentExcel']
    )
        ->withTrashed()
        ->name('reports.students.export.excel');

    // User management
    Route::get('/users', [UserController::class, 'index'])
        ->name('users.index');

    Route::get('/users/create', [UserController::class, 'create'])
        ->name('users.create');

    Route::post('/users', [UserController::class, 'store'])
        ->name('users.store');

    // Update user role
    Route::patch('/users/{user}/role', [UserController::class, 'updateRole'])
        ->name('users.role.update');

    // Update user account status
    Route::patch('/users/{user}/status', [UserController::class, 'updateStatus'])
        ->name('users.status.update');

    // Audit log management
    Route::get('/audit-logs', [AuditLogController::class, 'index'])
        ->name('audit-logs.index');

    Route::get('/audit-logs/{auditLog}', [AuditLogController::class, 'show'])
        ->name('audit-logs.show');

    // Student listing
    Route::get('/students', [StudentController::class, 'index'])
        ->name('students.index');

    // Student registration
    Route::get('/students/create', [StudentController::class, 'create'])
        ->name('students.create');

    Route::post('/students', [StudentController::class, 'store'])
        ->name('students.store');

    // Archived students
    Route::get('/students/archived', [StudentController::class, 'archived'])
        ->name('students.archived');

    // Student editing
    Route::get('/students/{student}/edit', [StudentController::class, 'edit'])
        ->name('students.edit');

    Route::put('/students/{student}', [StudentController::class, 'update'])
        ->name('students.update');

    // Student archiving
    Route::delete('/students/{student}', [StudentController::class, 'destroy'])
        ->name('students.destroy');

    // Student restoration
    Route::post('/students/{student}/restore', [StudentController::class, 'restore'])
        ->withTrashed()
        ->name('students.restore');

    // Student CSV import and export
    Route::get('/students/export', [StudentCsvController::class, 'export'])
        ->name('students.export');

    Route::get('/students/import', [StudentCsvController::class, 'createImport'])
        ->name('students.import.create');

    Route::post('/students/import', [StudentCsvController::class, 'importCsv'])
        ->name('students.import.store');

    Route::get('/students/import/template', [StudentCsvController::class, 'downloadTemplate'])
        ->name('students.import.template');

    // Student profile
    Route::get('/students/{student}', [StudentController::class, 'show'])
        ->name('students.show');

    // Student document management
    Route::get(
        '/students/{student}/documents',
        [StudentDocumentController::class, 'index']
    )->name('students.documents.index');

    Route::post(
        '/students/{student}/documents',
        [StudentDocumentController::class, 'store']
    )->name('students.documents.store');

    Route::get(
        '/students/{student}/documents/{document}/download',
        [StudentDocumentController::class, 'download']
    )->name('students.documents.download');

    Route::delete(
        '/students/{student}/documents/{document}',
        [StudentDocumentController::class, 'destroy']
    )->name('students.documents.destroy');

    // Teacher Management

    // Teacher listing
    Route::get('/teachers', [TeacherController::class, 'index'])
        ->name('teachers.index');

    // Teacher registration
    Route::get('/teachers/create', [TeacherController::class, 'create'])
        ->name('teachers.create');

    Route::post('/teachers', [TeacherController::class, 'store'])
        ->name('teachers.store');

    // Archived teachers
    Route::get('/teachers/archived', [TeacherController::class, 'archived'])
        ->name('teachers.archived');

    // Teacher editing
    Route::get('/teachers/{teacher}/edit', [TeacherController::class, 'edit'])
        ->name('teachers.edit');

    Route::put('/teachers/{teacher}', [TeacherController::class, 'update'])
        ->name('teachers.update');

    // Teacher archiving
    Route::delete('/teachers/{teacher}', [TeacherController::class, 'destroy'])
        ->name('teachers.destroy');

    // Teacher restoration
    Route::post('/teachers/{teacher}/restore', [TeacherController::class, 'restore'])
        ->withTrashed()
        ->name('teachers.restore');

    // Teacher profile
    Route::get('/teachers/{teacher}', [TeacherController::class, 'show'])
        ->name('teachers.show');

    // Academic year management
    Route::get('/academic-years', [AcademicYearController::class, 'index'])
        ->name('academic-years.index');

    Route::get('/academic-years/create', [AcademicYearController::class, 'create'])
        ->name('academic-years.create');

    Route::post('/academic-years', [AcademicYearController::class, 'store'])
        ->name('academic-years.store');

    // Academic term creation within a specific academic year
    Route::get(
        '/academic-years/{academicYear}/terms/create',
        [AcademicTermController::class, 'create']
    )->name('academic-years.terms.create');

    Route::post(
        '/academic-years/{academicYear}/terms',
        [AcademicTermController::class, 'store']
    )->name('academic-years.terms.store');

    // Academic year editing
    Route::get(
        '/academic-years/{academicYear}/edit',
        [AcademicYearController::class, 'edit']
    )->name('academic-years.edit');

    Route::put(
        '/academic-years/{academicYear}',
        [AcademicYearController::class, 'update']
    )->name('academic-years.update');

    // Academic year details and its terms
    Route::get(
        '/academic-years/{academicYear}',
        [AcademicYearController::class, 'show']
    )->name('academic-years.show');

    // Academic term editing
    Route::get(
        '/academic-terms/{academicTerm}/edit',
        [AcademicTermController::class, 'edit']
    )->name('academic-terms.edit');

    Route::put(
        '/academic-terms/{academicTerm}',
        [AcademicTermController::class, 'update']
    )->name('academic-terms.update');

    // Academic class management
    Route::get('/academic-classes', [AcademicClassController::class, 'index'])
        ->name('academic-classes.index');

    // Create academic classes
    Route::get('/academic-classes/create', [AcademicClassController::class, 'create'])
        ->name('academic-classes.create');

    Route::post('/academic-classes', [AcademicClassController::class, 'store'])
        ->name('academic-classes.store');

    // Edit academic classes
    Route::get('/academic-classes/{academicClass}/edit', [AcademicClassController::class, 'edit'])
        ->name('academic-classes.edit');

    // Update academic classes
    Route::put('/academic-classes/{academicClass}', [AcademicClassController::class, 'update'])
        ->name('academic-classes.update');

    // Delete academic classes
    Route::delete('/academic-classes/{academicClass}', [AcademicClassController::class, 'destroy'])
        ->name('academic-classes.destroy');

    // Academic class profile
    Route::get('/academic-classes/{academicClass}', [AcademicClassController::class, 'show'])
        ->name('academic-classes.show');

    // Academic class subject assignments

    // Assign subjects to an academic class
    Route::post(
        '/academic-classes/{academicClass}/subjects',
        [AcademicClassSubjectController::class, 'store']
    )->name('academic-classes.subjects.store');

    // Remove a subject from an academic class
    Route::delete(
        '/academic-classes/{academicClass}/subjects/{subject}',
        [AcademicClassSubjectController::class, 'destroy']
    )->name('academic-classes.subjects.destroy');

    // Subject management
    Route::get('/subjects', [SubjectController::class, 'index'])
        ->name('subjects.index');

    Route::get('/subjects/create', [SubjectController::class, 'create'])
        ->name('subjects.create');

    Route::post('/subjects', [SubjectController::class, 'store'])
        ->name('subjects.store');

    Route::get('/subjects/{subject}/edit', [SubjectController::class, 'edit'])
        ->name('subjects.edit');

    Route::put('/subjects/{subject}', [SubjectController::class, 'update'])
        ->name('subjects.update');

    Route::delete('/subjects/{subject}', [SubjectController::class, 'destroy'])
        ->name('subjects.destroy');

    Route::get('/subjects/{subject}', [SubjectController::class, 'show'])
        ->name('subjects.show');

    // Student enrollment management
    Route::get('/student-enrollments', [StudentEnrollmentController::class, 'index'])
        ->name('student-enrollments.index');

    Route::get('/student-enrollments/create', [StudentEnrollmentController::class, 'create'])
        ->name('student-enrollments.create');

    Route::post('/student-enrollments', [StudentEnrollmentController::class, 'store'])
        ->name('student-enrollments.store');

    Route::get('/student-enrollments/{studentEnrollment}/edit', [StudentEnrollmentController::class, 'edit'])
        ->name('student-enrollments.edit');

    Route::put('/student-enrollments/{studentEnrollment}', [StudentEnrollmentController::class, 'update'])
        ->name('student-enrollments.update');

    Route::get('/student-enrollments/{studentEnrollment}', [StudentEnrollmentController::class, 'show'])
        ->name('student-enrollments.show');

    // Student Promotion and Academic Progression

    Route::get(
        '/student-promotions',
        [StudentPromotionController::class, 'index']
    )->name('student-promotions.index');

    Route::get(
        '/student-promotions/create',
        [StudentPromotionController::class, 'create']
    )->name('student-promotions.create');

    Route::post(
        '/student-promotions',
        [StudentPromotionController::class, 'store']
    )->name('student-promotions.store');

    Route::get(
        '/student-promotions/{studentPromotion}',
        [StudentPromotionController::class, 'show']
    )->name('student-promotions.show');

    // Teaching Assignment Management

    // Teaching assignment listing
    Route::get('/teaching-assignments', [TeachingAssignmentController::class, 'index'])
        ->name('teaching-assignments.index');

    // Create teaching assignment
    Route::get('/teaching-assignments/create', [TeachingAssignmentController::class, 'create'])
        ->name('teaching-assignments.create');

    Route::post('/teaching-assignments', [TeachingAssignmentController::class, 'store'])
        ->name('teaching-assignments.store');

    // Edit teaching assignment
    Route::get('/teaching-assignments/{teachingAssignment}/edit', [TeachingAssignmentController::class, 'edit'])
        ->name('teaching-assignments.edit');

    Route::put('/teaching-assignments/{teachingAssignment}', [TeachingAssignmentController::class, 'update'])
        ->name('teaching-assignments.update');

    // Remove teaching assignment
    Route::delete('/teaching-assignments/{teachingAssignment}', [TeachingAssignmentController::class, 'destroy'])
        ->name('teaching-assignments.destroy');

    // Teaching assignment details
    Route::get('/teaching-assignments/{teachingAssignment}', [TeachingAssignmentController::class, 'show'])
        ->name('teaching-assignments.show');

    // Academic Timetable and Scheduling Management

    Route::get(
        '/timetables',
        [TimetableEntryController::class, 'index']
    )->name('timetables.index');

    // Timetable creation form
    Route::get(
        '/timetables/create',
        [TimetableEntryController::class, 'create']
    )->name('timetables.create');

    // Store a new timetable entry
    Route::post(
        '/timetables',
        [TimetableEntryController::class, 'store']
    )->name('timetables.store');

    // Weekly timetable for an academic class
    Route::get(
        '/timetables/classes/{academicClass}',
        [TimetableEntryController::class, 'classTimetable']
    )->name('timetables.classes.show');

    // Weekly timetable for a teacher
    Route::get(
        '/timetables/teachers/{teacher}',
        [TimetableEntryController::class, 'teacherTimetable']
    )->name('timetables.teachers.show');

    // Timetable entry details
    Route::get(
        '/timetables/{timetableEntry}',
        [TimetableEntryController::class, 'show']
    )->name('timetables.show');

    // Timetable editing form
    Route::get(
        '/timetables/{timetableEntry}/edit',
        [TimetableEntryController::class, 'edit']
    )->name('timetables.edit');

    // Update timetable entry
    Route::put(
        '/timetables/{timetableEntry}',
        [TimetableEntryController::class, 'update']
    )->name('timetables.update');

    // Delete timetable entry
    Route::delete(
        '/timetables/{timetableEntry}',
        [TimetableEntryController::class, 'destroy']
    )->name('timetables.destroy');

    // Attendance Session Management

    Route::get('/attendance-sessions', [AttendanceSessionController::class, 'index'])
        ->name('attendance-sessions.index');

    Route::get('/attendance-sessions/create', [AttendanceSessionController::class, 'create'])
        ->name('attendance-sessions.create');

    Route::post('/attendance-sessions', [AttendanceSessionController::class, 'store'])
        ->name('attendance-sessions.store');

    Route::put(
        '/attendance-sessions/{attendanceSession}/student-attendances',
        [StudentAttendanceController::class, 'save']
    )->name('attendance-sessions.student-attendances.save');

    Route::get('/attendance-sessions/{attendanceSession}', [AttendanceSessionController::class, 'show'])
        ->name('attendance-sessions.show');

    Route::delete('/attendance-sessions/{attendanceSession}', [AttendanceSessionController::class, 'destroy'])
        ->name('attendance-sessions.destroy');

    // Individual Student Attendance Management

    Route::delete(
        '/student-attendances/{studentAttendance}',
        [StudentAttendanceController::class, 'destroy']
    )->name('student-attendances.destroy');

    // Examination management routes
    Route::get('/examinations', [ExaminationController::class, 'index'])
        ->name('examinations.index');

    Route::get('/examinations/create', [ExaminationController::class, 'create'])
        ->name('examinations.create');

    Route::post('/examinations', [ExaminationController::class, 'store'])
        ->name('examinations.store');

    // Class-based examination timetable
    Route::get(
        '/examinations/classes/{academicClass}/timetable',
        [ExaminationTimetableController::class, 'show']
    )->name('examinations.classes.timetable');

    Route::get('/examinations/{examination}/edit', [ExaminationController::class, 'edit'])
        ->name('examinations.edit');

    Route::put('/examinations/{examination}', [ExaminationController::class, 'update'])
        ->name('examinations.update');

    Route::get('/examinations/{examination}', [ExaminationController::class, 'show'])
        ->name('examinations.show');

    Route::put(
        '/examinations/{examination}/results',
        [ExaminationResultController::class, 'save']
    )->name('examinations.results.save');

    Route::delete(
        '/examinations/{examination}',
        [ExaminationController::class, 'destroy']
    )->name('examinations.destroy');

    Route::delete(
        '/examination-results/{examinationResult}',
        [ExaminationResultController::class, 'destroy']
    )->name('examination-results.destroy');

    // Notification routes
    Route::get('/notifications', [NotificationController::class, 'index'])
        ->name('notifications.index');

    Route::patch('/notifications/read-all', [
        NotificationController::class,
        'markAllAsRead',
    ])->name('notifications.read-all');

    Route::patch('/notifications/{notification}/read', [
        NotificationController::class,
        'markAsRead',
    ])->name('notifications.read');

    // Application settings
    Route::get(
        '/settings',
        [ApplicationSettingController::class, 'edit']
    )->name('settings.edit');

    Route::patch(
        '/settings',
        [ApplicationSettingController::class, 'update']
    )->name('settings.update');

});
