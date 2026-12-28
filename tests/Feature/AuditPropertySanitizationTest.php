<?php

use App\Services\AuditLogger;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;

uses(RefreshDatabase::class);

it('excludes sensitive keys at the root and inside nested audit properties', function (string $key): void {
    $marker = 'synthetic-sensitive-audit-value';

    $entry = app(AuditLogger::class)->record('audit.test', properties: [
        $key => $marker,
        'items' => [
            [
                'id' => 42,
                'details' => [
                    $key => ['value' => $marker],
                    'changed_fields' => ['role'],
                ],
            ],
        ],
    ]);

    $stored = DB::table('audit_logs')->where('id', $entry->getKey())->value('properties');

    expect($stored)->toBeString()->not->toContain($marker);

    expect(json_decode($stored, true, 512, JSON_THROW_ON_ERROR))->toBe([
        'items' => [
            [
                'id' => 42,
                'details' => ['changed_fields' => ['role']],
            ],
        ],
    ]);
})->with([
    'session identifier' => ['session_id'],
    'camel case session identifier' => ['sessionId'],
    'hyphenated session identifier' => ['SESSION-ID'],
    'credential' => ['credential'],
    'credentials' => ['credentials'],
    'private key' => ['private_key'],
    'camel case private key' => ['privateKey'],
    'recovery code' => ['recovery_code'],
    'recovery code collection' => ['recoveryCodes'],
    'one time password abbreviation' => ['OTP'],
    'time based one time password' => ['totp'],
    'passphrase' => ['passphrase'],
    'hyphenated passphrase' => ['pass-phrase'],
    'backup codes' => ['backup_codes'],
    'two factor code' => ['two_factor_code'],
    'one time code' => ['oneTimeCode'],
    'bracketed session key' => ['auth[session][id]'],
    'namespaced private key' => ['signing.private:key'],
    'tab separated API key' => ["api\tkey"],
    'dotted recovery code' => ['auth.recovery.code'],
    'OTP inside a compound key' => ['login_otp_attempt'],
    'camel case OTP' => ['loginOtpChallenge'],
    'acronym followed by a word' => ['smsOTPValue'],
    'compact OTP suffix' => ['smsotp'],
    'compact OTP prefix' => ['otpcode'],
    'HOTP key' => ['auth.hotp.code'],
    'separated OTP letters' => ['o_t_p'],
    'attendance key with secret suffix' => ['attendance_session_id_token'],
    'existing password protection' => ['password_confirmation'],
    'existing token protection' => ['access_token'],
    'existing secret protection' => ['client_secret'],
    'existing authorization protection' => ['Authorization'],
    'existing cookie protection' => ['Set-Cookie'],
    'existing API key protection' => ['X-API-Key'],
]);

it('preserves ordinary academic properties and scalar types during sanitization', function (): void {
    $properties = [
        'attendance_session_id' => 17,
        'session_count' => 0,
        'session_created' => false,
        'subject_code' => 'ICT',
        'academic_year_id' => 3,
        'changed_fields' => ['status', 'role'],
        'changes' => ['status' => ['old' => null, 'new' => 'active']],
        'percentage' => 91.5,
    ];

    $entry = app(AuditLogger::class)->record('audit.test', properties: $properties);

    expect($entry->refresh()->properties)->toBe($properties);
});

it('limits nested strings to 500 characters without splitting multibyte text', function (): void {
    $text = str_repeat('ක', 500);

    $entry = app(AuditLogger::class)->record('audit.test', properties: [
        'details' => ['label' => $text.'x'],
    ]);

    expect($entry->refresh()->properties)->toBe(['details' => ['label' => $text]]);
});

it('preserves unrelated words and academic identifiers in nested metadata', function (string $key): void {
    $properties = ['items' => [['metadata' => [$key => 'safe']]]];

    $entry = app(AuditLogger::class)->record('audit.test', properties: $properties);

    expect($entry->refresh()->properties)->toBe($properties);
})->with([
    'snapshot path flag' => ['snapshot_path_present'],
    'camel case slot position' => ['slotPosition'],
    'report footprint' => ['report_footprint'],
    'input availability' => ['not_provided'],
    'attendance identifiers' => ['attendance_session_ids'],
    'camel case attendance identifier' => ['attendanceSessionId'],
    'academic code' => ['subject_code'],
]);

it('keeps only safe siblings in mixed audit lists', function (): void {
    $entry = app(AuditLogger::class)->record('audit.test', properties: [
        'items' => [
            ['attendance_session_id' => 7, 'session_id' => 'synthetic'],
            ['otp' => ['value' => 'synthetic'], 'enabled' => false],
            ['private_key' => 'synthetic'],
        ],
    ]);

    expect($entry->refresh()->properties)->toBe([
        'items' => [
            ['attendance_session_id' => 7],
            ['enabled' => false],
            [],
        ],
    ]);
});

it('omits unsupported values without discarding valid nested properties', function (): void {
    $entry = app(AuditLogger::class)->record('audit.test', properties: [
        'details' => [
            'object' => (object) ['name' => 'synthetic'],
            'callback' => static fn (): string => 'synthetic',
            'count' => 0,
        ],
    ]);

    expect($entry->refresh()->properties)->toBe(['details' => ['count' => 0]]);
});
