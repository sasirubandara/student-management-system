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

function accessibilityValidationDocument(string $view, string $field, array $data = []): DOMXPath
{
    $errors = (new ViewErrorBag)->put('default', new MessageBag([
        $field => ['Synthetic validation error.'],
    ]));

    $html = view($view, [...$data, 'errors' => $errors])->render();
    $document = new DOMDocument;
    $document->loadHTML($html, LIBXML_NOERROR | LIBXML_NOWARNING);

    return new DOMXPath($document);
}

function assertAccessibleValidationControl(DOMXPath $xpath, string $field, string $validField): void
{
    $control = $xpath->query('//*[@name="'.$field.'"]')->item(0);
    $error = $xpath->query('//*[@id="'.$field.'-error"]')->item(0);
    $validControl = $xpath->query('//*[@name="'.$validField.'"]')->item(0);

    expect($control)->toBeInstanceOf(DOMElement::class)
        ->and($error)->toBeInstanceOf(DOMElement::class)
        ->and($validControl)->toBeInstanceOf(DOMElement::class)
        ->and($control->getAttribute('aria-invalid'))->toBe('true')
        ->and($control->getAttribute('aria-describedby'))->toBe($field.'-error')
        ->and(trim($error->textContent))->toBe('Synthetic validation error.')
        ->and($validControl->hasAttribute('aria-invalid'))->toBeFalse()
        ->and($validControl->hasAttribute('aria-describedby'))->toBeFalse();
}

it('associates login feedback with the corresponding invalid input', function (): void {
    $this->actingAsGuest();

    $xpath = accessibilityValidationDocument('auth.login', 'email');

    assertAccessibleValidationControl($xpath, 'email', 'password');
    expect($xpath->query('//*[@id="email-error"]')->item(0)->getAttribute('role'))->toBe('alert');
});

it('associates student registration validation feedback without marking valid fields invalid', function (): void {
    assertAccessibleValidationControl(
        accessibilityValidationDocument('students.create', 'email'),
        'email',
        'first_name',
    );
});

it('associates student edit errors with the corresponding control', function (): void {
    $student = Student::factory()->create();

    assertAccessibleValidationControl(
        accessibilityValidationDocument('students.edit', 'status', ['student' => $student]),
        'status',
        'first_name',
    );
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
