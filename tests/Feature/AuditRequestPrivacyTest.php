<?php

use App\Models\AuditLog;
use App\Models\User;
use App\Services\AuditLogger;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;

function assertAuditRequestMetadataAbsent(AuditLog $entry): void
{
    $row = DB::table('audit_logs')->where('id', $entry->getKey())->firstOrFail();

    expect($row->ip_address)->toBeNull()
        ->and($row->user_agent)->toBeNull()
        ->and($row->properties)->not->toContain('192.0.2.81')
        ->and($row->properties)->not->toContain('2001:db8::81')
        ->and($row->properties)->not->toContain('SyntheticPrivacyClient');
}

it('omits ambient request metadata from new academic audit rows', function (string $address): void {
    $actor = User::factory()->create(['role' => User::ROLE_ADMIN]);
    $this->actingAs($actor);
    request()->server->set('REMOTE_ADDR', $address);
    request()->headers->set('User-Agent', 'SyntheticPrivacyClient/1.0');

    expect(request()->ip())->toBe($address)
        ->and(request()->userAgent())->toBe('SyntheticPrivacyClient/1.0');

    $properties = ['changed_fields' => ['status']];
    $entry = app(AuditLogger::class)->record('student.updated', properties: $properties);

    expect($entry->refresh()->user_id)->toBe($actor->id)
        ->and($entry->properties)->toBe($properties);
    assertAuditRequestMetadataAbsent($entry);
})->with(['IPv4' => ['192.0.2.81'], 'IPv6' => ['2001:db8::81']]);

it('keeps the authenticated actor without storing browser metadata', function (string $event): void {
    $actor = User::factory()->create(['password' => Hash::make('OriginalPassword123!')]);
    $this->withServerVariables(['REMOTE_ADDR' => '192.0.2.81'])
        ->withHeader('User-Agent', 'SyntheticPrivacyClient/1.0');

    if ($event === 'auth.login_succeeded') {
        $this->actingAsGuest('web');
        $this->post(route('login.store'), [
            'email' => $actor->email,
            'password' => 'OriginalPassword123!',
        ])->assertRedirect(route('dashboard'));
        $this->assertAuthenticatedAs($actor, 'web');
    } else {
        $this->actingAs($actor)->post(route('logout'))->assertRedirect(route('login'));
        $this->assertGuest('web');
    }

    $entry = AuditLog::query()->where('event', $event)->sole();

    expect($entry->user_id)->toBe($actor->id)
        ->and($entry->properties)->toBe([]);
    assertAuditRequestMetadataAbsent($entry);
})->with(['auth.login_succeeded', 'auth.logged_out']);

it('keeps administrator attribution and transition history without client metadata', function (
    string $route,
    string $event,
    string $field,
    bool|string $old,
    bool|string $new
): void {
    $actor = User::factory()->create(['role' => User::ROLE_ADMIN]);
    $target = User::factory()->create(['role' => User::ROLE_STAFF, 'is_active' => true]);

    $this->actingAs($actor)
        ->withServerVariables(['REMOTE_ADDR' => '2001:db8::81'])
        ->withHeader('User-Agent', 'SyntheticPrivacyClient/1.0')
        ->patch(route($route, $target), [$field => $new])
        ->assertRedirect(route('users.index'));

    $entry = AuditLog::query()->where('event', $event)->sole();

    expect($entry->user_id)->toBe($actor->id)
        ->and($entry->auditable_id)->toBe($target->id)
        ->and($entry->auditable_type)->toBe($target->getMorphClass())
        ->and($entry->properties)->toBe([
            'changes' => [$field => ['old' => $old, 'new' => $new]],
        ]);
    assertAuditRequestMetadataAbsent($entry);
})->with([
    'role' => ['users.role.update', 'user.role_updated', 'role', User::ROLE_STAFF, User::ROLE_ADMIN],
    'status' => ['users.status.update', 'user.status_updated', 'is_active', true, false],
]);

it('records the explicit export requester independently of ambient request metadata', function (): void {
    $requester = User::factory()->create();
    request()->server->set('REMOTE_ADDR', '192.0.2.81');
    request()->headers->set('User-Agent', 'SyntheticPrivacyClient/1.0');
    $properties = ['report_type' => 'attendance', 'format' => 'pdf'];

    $entry = app(AuditLogger::class)->record(
        event: 'reports.export.generated',
        properties: $properties,
        actor: $requester
    );

    expect($entry->refresh()->user_id)->toBe($requester->id)
        ->and($entry->properties)->toEqual($properties);
    assertAuditRequestMetadataAbsent($entry);
});

it('removes explicit request metadata recursively while retaining safe siblings', function (
    string $key,
    string $value
): void {
    $entry = app(AuditLogger::class)->record('audit.test', properties: [
        $key => $value,
        'items' => [[$key => $value, 'id' => 42]],
        'changed_fields' => ['institution_address'],
    ]);

    expect($entry->refresh()->properties)->toEqual([
        'items' => [['id' => 42]],
        'changed_fields' => ['institution_address'],
    ]);
})->with([
    'IP address' => ['ip_address', '192.0.2.81'],
    'camel case IP address' => ['ipAddress', '2001:db8::81'],
    'client IP' => ['client_ip', '192.0.2.81'],
    'user agent' => ['user_agent', 'SyntheticPrivacyClient/1.0'],
    'user agent header' => ['User-Agent', 'SyntheticPrivacyClient/1.0'],
    'forwarded address chain' => ['X-Forwarded-For', '192.0.2.81, 192.0.2.82'],
]);

it('preserves unrelated academic field names and values', function (): void {
    $properties = [
        'membership_id' => 12,
        'relationship' => 'guardian',
        'address_changed' => true,
        'changed_fields' => ['status', 'institution_address'],
    ];

    $entry = app(AuditLogger::class)->record('audit.test', properties: $properties);

    expect($entry->refresh()->properties)->toEqual($properties);
});

it('preserves historical audit data when recording new activity', function (): void {
    $old = AuditLog::create([
        'event' => 'student.updated',
        'properties' => ['changed_fields' => ['status']],
        'ip_address' => '192.0.2.81',
        'user_agent' => 'SyntheticPrivacyClient/legacy',
        'created_at' => now()->subYear(),
    ]);
    $snapshot = $old->refresh()->getRawOriginal();

    app(AuditLogger::class)->record('student.created');

    expect($old->refresh()->getRawOriginal())->toBe($snapshot);
});

it('keeps rejected web authentication anonymous under the shared privacy policy', function (): void {
    $this->actingAsGuest('web')
        ->withServerVariables(['REMOTE_ADDR' => '192.0.2.81'])
        ->withHeader('User-Agent', 'SyntheticPrivacyClient/1.0')
        ->from(route('login'))
        ->post(route('login.store'), [
            'email' => 'missing@example.test',
            'password' => 'IncorrectPassword123!',
        ])->assertSessionHasErrors('email');

    $entry = AuditLog::query()->where('event', 'auth.login_failed')->sole();

    expect($entry->user_id)->toBeNull();
    assertAuditRequestMetadataAbsent($entry);
});
