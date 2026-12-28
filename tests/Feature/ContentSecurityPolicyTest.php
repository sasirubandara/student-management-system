<?php

use App\Models\User;
use App\Services\CspPolicyConfiguration;
use Illuminate\Support\Facades\Route;

it('enforces the fixed policy on browser HTML only when enabled', function (): void {
    config(['security.headers.csp.enforce_enabled' => true]);
    $this->actingAsGuest()->get('/')->assertOk()
        ->assertHeader('Content-Security-Policy', CspPolicyConfiguration::POLICY);
    $this->get(route('login'))->assertOk()
        ->assertHeader('Content-Security-Policy', CspPolicyConfiguration::POLICY);
    $this->get(route('dashboard'))->assertRedirect(route('login'))
        ->assertHeaderMissing('Content-Security-Policy');
    $this->actingAs(User::factory()->create(['role' => User::ROLE_ADMIN]))
        ->get(route('dashboard'))->assertOk()
        ->assertHeader('Content-Security-Policy', CspPolicyConfiguration::POLICY);
    expect(CspPolicyConfiguration::POLICY)->not->toContain("'unsafe-inline'", "'unsafe-eval'", '*');
});

it('retains independent report only policy and excludes downloads and JSON', function (): void {
    config([
        'security.headers.csp.enforce_enabled' => true,
        'security.headers.csp.report_only' => "default-src 'self'",
    ]);

    Route::get('/csp-json', fn () => response()->json(['ok' => true]));
    Route::get('/csp-download', fn () => response()->streamDownload(function (): void {
        echo 'fixture';
    }, 'fixture.html', ['Content-Type' => 'text/html']));
    $this->get('/csp-json')->assertOk()
        ->assertHeaderMissing('Content-Security-Policy')
        ->assertHeader('Content-Security-Policy-Report-Only', "default-src 'self'");
    $this->get('/csp-download')->assertDownload('fixture.html')
        ->assertHeaderMissing('Content-Security-Policy');
});

it('rejects malformed configuration without disclosing it or injecting headers', function (mixed $enabled, mixed $reportOnly): void {
    config([
        'security.headers.csp.enforce_enabled' => $enabled,
        'security.headers.csp.report_only' => $reportOnly,
    ]);
    $this->get('/')->assertOk()
        ->assertHeaderMissing('Content-Security-Policy')
        ->assertHeaderMissing('Content-Security-Policy-Report-Only');

    expect(app(CspPolicyConfiguration::class)->violations())
        ->toHaveKeys(['SECURITY_CSP_ENFORCE_ENABLED', 'SECURITY_CSP_REPORT_ONLY']);
})->with([
    ['true', "default-src 'self'\r\nX-Injected: secret"],
    [1, str_repeat('a', 4097)],
    [null, ['secret']],
    ['invalid', "default-src \x00"],
]);

it('keeps interactive Blade templates free from inline executable resources', function (): void {
    $views = new RecursiveIteratorIterator(new RecursiveDirectoryIterator(resource_path('views'), FilesystemIterator::SKIP_DOTS));

    foreach ($views as $file) {
        if (! str_ends_with($file->getFilename(), '.blade.php') || str_ends_with($file->getFilename(), '-pdf.blade.php')) {
            continue;
        }

        $source = file_get_contents($file->getPathname());
        expect(preg_match('/<script\b|<style\b|\s(?:on[a-z]+|style)\s*=/i', $source))->toBe(0, $file->getFilename());
    }
});

it('protects confidential production HTML errors without changing their status', function (): void {
    config([
        'app.env' => 'production',
        'app.url' => 'https://csp-verification.example.test',
        'app.debug' => false,
        'security.transport.trusted_hosts' => [],
        'security.transport.trusted_proxies' => [],
        'security.headers.csp.enforce_enabled' => true,
    ]);

    $this->get('https://csp-verification.example.test/csp-missing-page')->assertNotFound()
        ->assertHeader('Content-Security-Policy', CspPolicyConfiguration::POLICY);
    $this->getJson('https://csp-verification.example.test/api/v1/csp-missing-page')->assertNotFound()
        ->assertHeaderMissing('Content-Security-Policy');
});
