<?php

use App\Models\AcademicClass;
use App\Models\AttendanceSession;
use App\Models\Student;
use App\Models\Subject;
use App\Models\Teacher;
use App\Models\TeachingAssignment;
use App\Models\User;
use App\Support\CalendarDateRange;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

it('keeps dashboard directory aggregate queries bounded for administrators and staff', function (string $role, int $expected): void {
    $user = User::factory()->create(['role' => $role]);

    Student::factory()->count(12)->create(['status' => Student::STATUS_ACTIVE]);
    Student::factory()->create(['status' => Student::STATUS_INACTIVE]);
    Student::factory()->create()->delete();

    Teacher::factory()->count(4)->create();
    AcademicClass::factory()->count(4)->create();
    Subject::factory()->count(4)->create();

    DB::flushQueryLog();
    DB::enableQueryLog();

    try {
        $response = $this->actingAs($user)->get(route('dashboard'));
        $queries = collect(DB::getQueryLog())->pluck('query');
    } finally {
        DB::disableQueryLog();
        DB::flushQueryLog();
    }

    $response->assertOk()
        ->assertViewHas('studentStats', [
            'total' => 13,
            'active' => 12,
            'inactive' => 1,
            'archived' => $role === User::ROLE_ADMIN ? 1 : null,
        ]);

    $directoryCounts = $queries->filter(fn (string $sql): bool => (bool) preg_match(
        '/count\s*\(.*?from\s+["`]*(students|teachers|academic_classes|subjects)["`]*\b/is',
        $sql
    ));

    expect($directoryCounts)->toHaveCount($expected);

    $enrollmentCounts = $queries->filter(fn (string $sql): bool => (bool) preg_match(
        '/count\s*\(.*?from\s+["`]*student_enrollments["`]*\b/is',
        $sql
    ));

    expect($enrollmentCounts)->toHaveCount(1);
})->with([
    'administrator' => [User::ROLE_ADMIN, 6],
    'staff' => [User::ROLE_STAFF, 4],
]);

it('uses a single pagination total for each academic report', function (string $route, string $table, string $total): void {
    $user = User::factory()->create(['role' => User::ROLE_ADMIN]);

    DB::flushQueryLog();
    DB::enableQueryLog();

    try {
        $response = $this->actingAs($user)->get(route($route));
        $queries = collect(DB::getQueryLog())->pluck('query');
    } finally {
        DB::disableQueryLog();
        DB::flushQueryLog();
    }

    $response->assertOk()->assertViewHas($total, 0);

    $counts = $queries->filter(fn (string $sql): bool => (bool) preg_match('/^\s*select\s+count\s*\(/i', $sql)
        && (bool) preg_match('/\bfrom\s+["`]?'.preg_quote($table, '/').'\b/i', $sql));

    $this->assertCount(1, $counts, $queries->implode("\n"));
})->with([
    'attendance' => ['reports.attendance', 'attendance_sessions', 'totalSessions'],
    'examinations' => ['reports.examinations', 'examinations', 'totalExaminations'],
]);

it('preserves inclusive academic calendar date boundaries', function (): void {
    $assignment = TeachingAssignment::factory()->create();

    foreach (['2026-12-28', '2026-12-29', '2026-12-30', '2026-12-31'] as $date) {
        AttendanceSession::factory()->create([
            'teaching_assignment_id' => $assignment->id,
            'attendance_date' => $date,
        ]);
    }

    $query = AttendanceSession::query();
    CalendarDateRange::where($query, 'attendance_date', '>=', '2026-12-29');
    CalendarDateRange::where($query, 'attendance_date', '<=', '2026-12-30');

    $baseline = AttendanceSession::query()
        ->whereDate('attendance_date', '>=', '2026-12-29')
        ->whereDate('attendance_date', '<=', '2026-12-30')
        ->orderBy('id')
        ->pluck('id')
        ->all();

    expect($query->orderBy('id')->pluck('id')->all())->toBe($baseline)
        ->and($baseline)->toHaveCount(2)
        ->and(strtolower($query->toSql()))->not->toContain('strftime', 'date(');
});

it('retains the original date predicate for noncanonical filter values', function (): void {
    $query = AttendanceSession::query();
    CalendarDateRange::where($query, 'attendance_date', '<=', 'December 29 2026');

    $baseline = AttendanceSession::query()->whereDate('attendance_date', '<=', 'December 29 2026');

    expect($query->toSql())->toBe($baseline->toSql())
        ->and($query->getBindings())->toBe($baseline->getBindings());
});

it('installs the academic read indexes', function (): void {
    foreach ([
        'students' => 'students_live_status_id_idx',
        'teachers' => 'teachers_live_status_id_idx',
        'academic_classes' => 'classes_live_status_id_idx',
        'subjects' => 'subjects_live_status_id_idx',
        'attendance_sessions' => 'attendance_sessions_date_id_idx',
        'student_attendances' => 'attendance_records_session_status_idx',
    ] as $table => $index) {
        expect(Schema::hasIndex($table, $index))->toBeTrue();
    }
});

it('allows SQLite to seek the attendance date index for a bounded date query', function (): void {
    if (DB::getDriverName() !== 'sqlite') {
        $this->markTestSkipped('SQLite query plan assertion.');
    }

    $plan = DB::select(
        'EXPLAIN QUERY PLAN SELECT id FROM attendance_sessions WHERE attendance_date >= ? AND attendance_date < ? ORDER BY attendance_date DESC, id DESC',
        ['2026-12-29', '2026-12-30']
    );

    $details = collect($plan)->pluck('detail')->implode(' ');

    expect($details)->toContain('SEARCH', 'attendance_sessions_date_id_idx');
});
