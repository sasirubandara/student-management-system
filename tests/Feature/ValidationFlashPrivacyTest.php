<?php

use App\Models\User;
use App\Services\ValidationFlashInput;
use Illuminate\Http\Request;
use Illuminate\Routing\Route as FormRoute;
use Tests\Support\ProductionSessionFixture;

function privacyFormRequest(string $route, array $input, string $method = 'POST', string $uri = '/form'): Request
{
    $request = Request::create($uri, $method, $input);
    $formRoute = new FormRoute([$method], '/form', fn () => null);
    $formRoute->name($route);
    $request->setRouteResolver(fn () => $formRoute);

    return $request;
}

it('retains only the fields needed by the specific production form', function (string $route, array $expected): void {
    $request = privacyFormRequest($route, [
        'email' => 'synthetic@example.test',
        'name' => 'Synthetic account',
        'first_name' => 'Synthetic student',
        'password' => 'private-password-marker',
        'password_confirmation' => 'private-confirmation-marker',
        'current_password' => 'private-current-marker',
        '_token' => 'private-csrf-marker',
        'access_token' => 'private-token-marker',
        'unknown' => ['private-unknown-marker'],
        '_error_bag' => 'private-error-bag-marker',
    ]);

    expect(app(ValidationFlashInput::class)->forRequest($request))->toBe($expected);
})->with([
    'login' => ['login.store', ['email' => 'synthetic@example.test']],
    'user' => ['users.store', ['name' => 'Synthetic account', 'email' => 'synthetic@example.test']],
    'student' => ['students.store', ['first_name' => 'Synthetic student', 'email' => 'synthetic@example.test']],
    'password change' => ['profile.password.update', []],
    'unknown route' => ['private.unknown', []],
]);

it('does not recover input from query strings or read requests', function (): void {
    $policy = app(ValidationFlashInput::class);

    expect($policy->forRequest(privacyFormRequest('login.store', [], 'POST', '/form?email=private-query-marker')))->toBe([])
        ->and($policy->forRequest(privacyFormRequest('login.store', ['email' => 'private-query-marker'], 'GET')))->toBe([]);
});

it('rebuilds nested academic rows and filters without accepting arbitrary keys or values', function (): void {
    $policy = app(ValidationFlashInput::class);

    $rows = [
        0 => ['student_enrollment_id' => '12', 'status' => 'absent', 'remarks' => 'Synthetic reason', 'token' => 'private-row-marker'],
        2 => ['student_enrollment_id' => '13', 'status' => ['private-array-marker']],
        'private-row-key' => ['status' => 'present'],
        1000 => ['status' => 'present'],
    ];

    expect($policy->forRequest(privacyFormRequest('attendance-sessions.student-attendances.save', ['attendances' => $rows])))->toBe([
        'attendances' => [
            0 => ['student_enrollment_id' => '12', 'status' => 'absent', 'remarks' => 'Synthetic reason'],
            2 => ['student_enrollment_id' => '13'],
        ],
    ])->and($policy->forRequest(privacyFormRequest('examinations.results.save', [
        'results' => [0 => ['student_enrollment_id' => '12', 'marks_obtained' => '47', 'remarks' => null, 'secret' => 'private-result-marker']],
    ])))->toBe(['results' => [0 => ['student_enrollment_id' => '12', 'marks_obtained' => '47', 'remarks' => null]]])
        ->and($policy->forRequest(privacyFormRequest('reports.exports.store', [
            'format' => 'xlsx',
            'filters' => ['academic_class_id' => '12', 'unknown' => 'private-filter-marker'],
        ])))->toBe(['format' => 'xlsx', 'filters' => ['academic_class_id' => '12']])
        ->and($policy->forRequest(privacyFormRequest('academic-classes.subjects.store', [
            'subject_ids' => [0 => '5', 2 => ['private-subject-marker'], 3 => '8'],
        ])))->toBe(['subject_ids' => [0 => '5', 3 => '8']]);
});

it('bounds validation recovery without silently truncating values', function (): void {
    $policy = app(ValidationFlashInput::class);
    $rows = array_fill(0, 1000, ['remarks' => str_repeat('x', 8000), 'student_enrollment_id' => '1']);
    $safe = $policy->forRequest(privacyFormRequest('attendance-sessions.student-attendances.save', ['attendances' => $rows]));
    expect(strlen(json_encode($safe, JSON_THROW_ON_ERROR)))->toBeLessThanOrEqual(65536)
        ->and($safe['attendances'][0]['remarks'])->toBe(str_repeat('x', 8000))
        ->and($policy->forRequest(privacyFormRequest('student-promotions.store', [
            'notes' => str_repeat('x', 8193),
            'promotion_type' => 'advanced',
        ])))->toBe(['promotion_type' => 'advanced']);
});

function configureValidationPrivacyProduction(): void
{
    Request::setTrustedProxies([], 0);
    Request::setTrustedHosts([]);
    config([
        'app.env' => 'production',
        'app.debug' => false,
        'app.url' => 'https://privacy.example.test',
        'app.key' => 'base64:'.base64_encode(str_repeat('k', 32)),
        'app.previous_keys' => [],
        'security.transport.trusted_proxies' => [],
        'security.transport.trusted_hosts' => [],
        ...ProductionSessionFixture::configuration('sms-validation-privacy-test'),
    ]);
    ProductionSessionFixture::resetServices();
}

it('uses the minimized production flash policy on an actual login validation redirect', function (): void {
    configureValidationPrivacyProduction();

    $response = $this->actingAsGuest()
        ->from('https://privacy.example.test/login')
        ->post('https://privacy.example.test/login', [
            'email' => 'invalid-email',
            'password' => '',
            'access_token' => 'private-token-marker',
            '_error_bag' => 'private-bag-marker',
            'unknown' => 'private-unknown-marker',
        ]);

    $response->assertRedirect('https://privacy.example.test/login')
        ->assertSessionHasErrors(['email', 'password'])
        ->assertSessionHas('_old_input', ['email' => 'invalid-email']);

    expect(session()->getOldInput())->toBe(['email' => 'invalid-email']);
});

it('rejects a foreign validation redirect destination and does not flash query data', function (): void {
    configureValidationPrivacyProduction();

    $admin = User::factory()->create(['role' => User::ROLE_ADMIN, 'is_active' => true]);

    $this->actingAs($admin)
        ->from('https://foreign.example.test/private-marker')
        ->get('https://privacy.example.test/students?status=invalid-status')
        ->assertRedirect('https://privacy.example.test/dashboard')
        ->assertSessionHasErrors('status')
        ->assertSessionHas('_old_input', []);
});

it('retains Laravel validation recovery behavior outside production', function (): void {
    $this->actingAsGuest()
        ->from(route('login'))
        ->post(route('login.store'), ['email' => 'invalid-email', 'unknown' => 'development-value'])
        ->assertRedirect(route('login'))
        ->assertSessionHasErrors('email')
        ->assertSessionHas('_old_input.unknown', 'development-value');
});
