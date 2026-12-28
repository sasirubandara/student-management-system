<?php

use App\Services\BackupConfiguration;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Str;
use Tests\Support\ProductionDatabaseFixture;
use Tests\TestCase;

uses(TestCase::class);

beforeEach(function (): void {
    $this->backupFixture = realpath(sys_get_temp_dir()).'/sms-backup-'.Str::uuid();
    mkdir($this->backupFixture, 0700);
    mkdir($this->backupFixture.'/destination', 0700);
    file_put_contents($this->backupFixture.'/source.sqlite', 'synthetic fixture only');

    config([
        'app.env' => 'testing',
        'app.key' => 'base64:'.base64_encode(str_repeat('a', 32)),
        'database.default' => 'sqlite',
        'database.connections.sqlite.database' => $this->backupFixture.'/source.sqlite',
        'database.connections.sqlite.url' => null,
        'backup.enabled' => true,
        'backup.schedule_enabled' => false,
        'backup.source_connection' => 'sqlite',
        'backup.root' => $this->backupFixture.'/destination',
        'backup.encryption_key' => 'base64:'.base64_encode(str_repeat('b', 32)),
        'backup.timeout_seconds' => 300,
        'backup.max_bytes' => 104857600,
    ]);
});

afterEach(function (): void {
    File::deleteDirectory($this->backupFixture);
});

it('defaults to a disabled unscheduled backup profile without credentials or a destination', function (): void {
    $defaults = require config_path('backup.php');

    expect($defaults['enabled'])->toBeFalse()
        ->and($defaults['schedule_enabled'])->toBeFalse()
        ->and($defaults['fixture_schedule_enabled'])->toBeFalse()
        ->and($defaults['source_connection'])->toBeNull()
        ->and($defaults['root'])->toBeNull()
        ->and($defaults['encryption_key'])->toBeNull();
});

it('accepts the explicit isolated SQLite profile without creating files or connecting to the configured source', function (): void {
    $before = config()->all();
    $contents = file_get_contents($this->backupFixture.'/source.sqlite');

    expect(app(BackupConfiguration::class)->violations())->toBe([])
        ->and(Artisan::call('backup:check', ['--require-enabled' => true]))->toBe(0)
        ->and(Artisan::output())->toContain('Backup configuration check passed.')
        ->not->toContain($this->backupFixture, config('backup.encryption_key'))
        ->and(config()->all())->toBe($before)
        ->and(file_get_contents($this->backupFixture.'/source.sqlite'))->toBe($contents)
        ->and(File::files($this->backupFixture.'/destination'))->toBe([]);
});

it('skips a disabled backup profile without inspecting absent opt-in settings', function (): void {
    config(['backup.enabled' => false, 'backup.root' => null, 'backup.source_connection' => null, 'backup.encryption_key' => null]);

    expect(app(BackupConfiguration::class)->violations())->toBe([])
        ->and(Artisan::call('backup:check'))->toBe(0)
        ->and(Artisan::output())->toContain('Backup is disabled.')
        ->and(Artisan::call('backup:check', ['--require-enabled' => true]))->toBe(1)
        ->and(Artisan::output())->toContain('BACKUP_ENABLED');
});

it('rejects malformed enable switches rather than treating them as truthy or disabled', function (mixed $value): void {
    config(['backup.enabled' => $value]);

    expect(app(BackupConfiguration::class)->violations())->toHaveKey('BACKUP_ENABLED')
        ->and(Artisan::call('backup:check'))->toBe(1);
})->with(['false', 'true', 'private-enable-marker', 0, 1, null, [[]]]);

it('rejects scheduling until explicit guarded scheduling is implemented even if backup is disabled', function (mixed $value): void {
    config(['backup.enabled' => false, 'backup.schedule_enabled' => $value]);

    expect(app(BackupConfiguration::class)->violations())->toHaveKey('BACKUP_SCHEDULE_ENABLED')
        ->and(Artisan::call('backup:check'))->toBe(1);
})->with([true, 'true', 'false', null, 1]);

it('rejects malformed or unsupported source connection selection', function (mixed $value): void {
    config(['backup.source_connection' => $value]);

    expect(app(BackupConfiguration::class)->violations())->toHaveKey('BACKUP_SOURCE_CONNECTION');
})->with([null, '', 'pgsql', 'sqlite-private-marker', [[]], 'mysql']);

it('rejects SQLite in production and rejects memory or ambiguous SQLite file identities', function (string $shape): void {
    match ($shape) {
        'production' => config(['app.env' => 'production']),
        'memory' => config(['database.connections.sqlite.database' => ':memory:']),
        'relative' => config(['database.connections.sqlite.database' => 'database.sqlite']),
        'missing' => config(['database.connections.sqlite.database' => $this->backupFixture.'/missing.sqlite']),
        'url' => config(['database.connections.sqlite.url' => 'sqlite:///private-source-marker']),
        'link' => (function (): void {
            symlink($this->backupFixture.'/source.sqlite', $this->backupFixture.'/linked.sqlite');
            config(['database.connections.sqlite.database' => $this->backupFixture.'/linked.sqlite']);
        })(),
    };

    expect(app(BackupConfiguration::class)->violations())->toHaveKey('BACKUP_SOURCE_CONNECTION');
})->with(['production', 'memory', 'relative', 'missing', 'url', 'link']);

it('accepts the resolved synthetic production MySQL source profile without connecting', function (): void {
    config([
        ...ProductionDatabaseFixture::configuration(),
        'app.env' => 'production',
        'backup.source_connection' => 'mysql',
    ]);

    expect(app(BackupConfiguration::class)->violations())->toBe([]);
});

it('rejects unsafe MySQL connection settings without exposing their values', function (): void {
    config([
        ...ProductionDatabaseFixture::configuration(),
        'app.env' => 'production',
        'backup.source_connection' => 'mysql',
        'database.connections.mysql.url' => 'mysql://private-source-marker',
    ]);

    expect(app(BackupConfiguration::class)->violations())->toHaveKey('BACKUP_SOURCE_CONNECTION')
        ->and(Artisan::call('backup:check'))->toBe(1)
        ->and(Artisan::output())->not->toContain('private-source-marker');
});

it('rejects unsafe destination identities without creating an absent destination', function (string $shape): void {
    $path = match ($shape) {
        'relative' => 'private-backup-marker',
        'missing' => $this->backupFixture.'/missing',
        'file' => $this->backupFixture.'/source.sqlite',
        'public' => public_path(),
        'project' => base_path(),
        'ancestor' => dirname(base_path()),
        'source-parent' => $this->backupFixture,
        'traversal' => $this->backupFixture.'/destination/../destination',
        'link' => (function (): string {
            $link = $this->backupFixture.'/link';
            symlink($this->backupFixture.'/destination', $link);

            return $link;
        })(),
        'wide-mode' => (function (): string {
            chmod($this->backupFixture.'/destination', 0755);

            return $this->backupFixture.'/destination';
        })(),
    };

    config(['backup.root' => $path]);

    expect(app(BackupConfiguration::class)->violations())->toHaveKey('BACKUP_ROOT')
        ->and(Artisan::call('backup:check'))->toBe(1)
        ->and(Artisan::output())->not->toContain($path)
        ->and(is_dir($this->backupFixture.'/missing'))->toBeFalse();
})->with(['relative', 'missing', 'file', 'public', 'project', 'ancestor', 'source-parent', 'traversal', 'link', 'wide-mode']);

it('requires a canonical dedicated 32 byte encryption key', function (mixed $key): void {
    config(['backup.encryption_key' => $key]);

    expect(app(BackupConfiguration::class)->violations())->toHaveKey('BACKUP_ENCRYPTION_KEY');
})->with([null, '', 'private-key-marker', 'base64:invalid', 'base64:'.base64_encode(str_repeat('b', 31)), 'base64:'.base64_encode(str_repeat('a', 32)), 'base64:'.base64_encode(str_repeat('b', 32))."\n", [[]]]);

it('rejects malformed and out of range execution bounds', function (string $setting, string $label, mixed $value): void {
    config(['backup.'.$setting => $value]);

    expect(app(BackupConfiguration::class)->violations())->toHaveKey($label);
})->with([
    ['timeout_seconds', 'BACKUP_TIMEOUT_SECONDS', 0],
    ['timeout_seconds', 'BACKUP_TIMEOUT_SECONDS', 3601],
    ['timeout_seconds', 'BACKUP_TIMEOUT_SECONDS', '0300'],
    ['timeout_seconds', 'BACKUP_TIMEOUT_SECONDS', 60.5],
    ['timeout_seconds', 'BACKUP_TIMEOUT_SECONDS', true],
    ['max_bytes', 'BACKUP_MAX_BYTES', 0],
    ['max_bytes', 'BACKUP_MAX_BYTES', 107374182401],
    ['max_bytes', 'BACKUP_MAX_BYTES', '1e9'],
    ['max_bytes', 'BACKUP_MAX_BYTES', null],
]);

it('accepts canonical decimal settings while reporting all invalid settings with no private values', function (): void {
    config(['backup.timeout_seconds' => '300', 'backup.max_bytes' => '104857600']);
    expect(app(BackupConfiguration::class)->violations())->toBe([]);

    config([
        'backup.root' => $this->backupFixture.'/private-root-marker',
        'backup.encryption_key' => 'private-key-marker',
        'backup.timeout_seconds' => 'private-timeout-marker',
        'backup.max_bytes' => 'private-budget-marker',
    ]);

    expect(Artisan::call('backup:check'))->toBe(1)
        ->and(Artisan::output())->toContain('BACKUP_ROOT', 'BACKUP_ENCRYPTION_KEY', 'BACKUP_TIMEOUT_SECONDS', 'BACKUP_MAX_BYTES')
        ->not->toContain('private-root-marker', 'private-key-marker', 'private-timeout-marker', 'private-budget-marker', $this->backupFixture);
});

it('rejects a hardlinked source even if the source path itself is canonical', function (): void {
    link($this->backupFixture.'/source.sqlite', $this->backupFixture.'/second.sqlite');

    expect(app(BackupConfiguration::class)->violations())->toHaveKey('BACKUP_SOURCE_CONNECTION');
});

it('rejects a source with disabled foreign key enforcement or table prefixes', function (string $setting, mixed $value): void {
    config(['database.connections.sqlite.'.$setting => $value]);

    expect(app(BackupConfiguration::class)->violations())->toHaveKey('BACKUP_SOURCE_CONNECTION');
})->with([['foreign_key_constraints', false], ['prefix', 'legacy_']]);

it('rejects unknown backup environments', function (): void {
    config(['app.env' => 'private-environment-marker']);

    expect(app(BackupConfiguration::class)->violations())->toHaveKey('BACKUP_SOURCE_CONNECTION');
});

it('rejects a backup directory beneath an untrusted writable ancestor', function (): void {
    chmod($this->backupFixture, 0777);

    expect(app(BackupConfiguration::class)->violations())->toHaveKey('BACKUP_ROOT');
});

it('rejects overlap with a configured external source root including an absent child below a symlink alias', function (string $shape): void {
    $destination = $this->backupFixture.'/destination';
    $root = match ($shape) {
        'same' => $destination,
        'child' => $destination.'/future-source',
        'alias' => (function () use ($destination): string {
            symlink($destination, $this->backupFixture.'/alias');

            return $this->backupFixture.'/alias/future-source';
        })(),
    };

    config(['filesystems.disks.additional' => ['driver' => 'local', 'root' => $root]]);

    expect(app(BackupConfiguration::class)->violations())->toHaveKey('BACKUP_ROOT');
})->with(['same', 'child', 'alias']);

it('rejects reuse of a previous application key or a raw current application key', function (string $shape): void {
    $key = str_repeat('b', 32);

    if ($shape === 'previous') {
        config(['app.previous_keys' => ['base64:'.base64_encode($key)]]);
    } else {
        config(['app.key' => $key]);
    }

    expect(app(BackupConfiguration::class)->violations())->toHaveKey('BACKUP_ENCRYPTION_KEY');
})->with(['previous', 'current']);

it('accepts exact bounded canonical execution values', function (mixed $timeout, mixed $bytes): void {
    config(['backup.timeout_seconds' => $timeout, 'backup.max_bytes' => $bytes]);

    expect(app(BackupConfiguration::class)->violations())->toBe([]);
})->with([[1, 1048576], ['3600', '107374182400']]);

it('rejects malformed or non-testing fixture scheduler activation even with backups disabled', function (mixed $value, string $environment): void {
    config(['backup.enabled' => false, 'backup.fixture_schedule_enabled' => $value, 'app.env' => $environment]);

    expect(app(BackupConfiguration::class)->violations())->toHaveKey('BACKUP_FIXTURE_SCHEDULE_ENABLED');
})->with([['true', 'testing'], [1, 'testing'], [true, 'production'], [true, 'local']]);
