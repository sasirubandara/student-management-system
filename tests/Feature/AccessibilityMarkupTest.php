<?php

use App\Models\ReportExportRequest;
use App\Models\Student;
use App\Models\User;
use Illuminate\Support\MessageBag;
use Illuminate\Support\ViewErrorBag;

it('provides a focusable main-content target and current navigation state', function (): void {
    $this->get(route('dashboard'))
        ->assertOk()
        ->assertSee('href="#main-content" class="app-skip-link"', false)
        ->assertSee('id="main-content" tabindex="-1"', false)
        ->assertSee('aria-current="page"', false);

    $this->get(route('students.index'))
        ->assertOk()
        ->assertSee('id="main-content" tabindex="-1"', false);
});

it('associates login feedback with the corresponding invalid input', function (): void {
    $this->actingAsGuest();

    $this->withSession(['errors' => (new ViewErrorBag)->put('default', new MessageBag([
        'email' => ['Synthetic validation error.'],
    ]))])->get(route('login'))
        ->assertOk()
        ->assertSee('aria-invalid="true" aria-describedby="email-error"', false)
        ->assertSee('id="email-error" role="alert"', false)
        ->assertDontSee('aria-describedby="password-error"', false);
});

it('associates student registration validation feedback without marking valid fields invalid', function (): void {
    $this->from(route('students.create'))->post(route('students.store'), [
        'student_number' => 'ACCESS-STUDENT',
        'first_name' => 'Synthetic',
        'last_name' => 'Student',
        'email' => 'invalid-email',
        'enrollment_date' => '2026-01-01',
    ])->assertSessionHasErrors('email');

    $this->get(route('students.create'))
        ->assertOk()
        ->assertSee('aria-invalid="true" aria-describedby="email-error"', false)
        ->assertSee('id="email-error"', false)
        ->assertDontSee('aria-describedby="first_name-error"', false);
});

it('associates student edit errors with the corresponding control', function (): void {
    $student = Student::factory()->create();

    $this->withSession(['errors' => (new ViewErrorBag)->put('default', new MessageBag([
        'status' => ['Synthetic validation error.'],
    ]))])->get(route('students.edit', $student))
        ->assertOk()
        ->assertSee('aria-invalid="true" aria-describedby="status-error"', false)
        ->assertSee('id="status-error"', false);
});

it('provides live export status, a stable refresh link and a keyboard-accessible table region', function (): void {
    $user = User::factory()->create(['role' => User::ROLE_ADMIN, 'is_active' => true]);

    ReportExportRequest::create([
        'requested_by' => $user->id,
        'report_type' => ReportExportRequest::REPORT_ATTENDANCE,
        'format' => ReportExportRequest::FORMAT_XLSX,
        'filters' => [],
        'status' => ReportExportRequest::STATUS_PENDING,
    ]);

    $this->actingAs($user)->get(route('reports.exports.index'))
        ->assertOk()
        ->assertSee('data-export-refresh-status role="status" aria-live="polite"', false)
        ->assertSee('aria-live="polite" aria-atomic="true"', false)
        ->assertSee('role="region" aria-label="Export requests" tabindex="0"', false)
        ->assertSee('Refresh now')
        ->assertSee('Waiting for processing')
        ->assertDontSee('Download attendance report as XLSX');
});
