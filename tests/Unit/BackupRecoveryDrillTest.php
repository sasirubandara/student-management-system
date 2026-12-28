<?php

use App\Services\BackupCaptureException;
use App\Services\BackupRecoveryDrill;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Log;
use Tests\TestCase;

uses(TestCase::class);

beforeEach(function (): void {
    $this->fixture = realpath(sys_get_temp_dir()).'/sms-recovery-fixture-'.bin2hex(random_bytes(16));
    mkdir($this->fixture, 0700);
    mkdir($this->fixture.'/backups', 0700);
    mkdir($this->fixture.'/documents', 0700);
    mkdir($this->fixture.'/documents/students', 0700);
    mkdir($this->fixture.'/documents/students/1', 0700);
    $this->relative = 'students/1/12345678-1234-4234-8234-123456789abc.pdf';
    $this->document = $this->fixture.'/documents/'.$this->relative;
    file_put_contents($this->document, 'synthetic document bytes');
    chmod($this->document, 0600);
    file_put_contents($this->fixture.'/documents/unreferenced.pdf', 'unreferenced synthetic bytes');
    $this->db = new SQLite3($this->fixture.'/source.sqlite');
    $this->db->enableExceptions(true);
    $this->db->exec('PRAGMA foreign_keys = ON');
    $this->db->exec('CREATE TABLE students (id INTEGER PRIMARY KEY, label TEXT NOT NULL)');
    $this->db->exec('CREATE TABLE academic_years (id INTEGER PRIMARY KEY, label TEXT NOT NULL)');
    $this->db->exec('CREATE TABLE student_enrollments (id INTEGER PRIMARY KEY, student_id INTEGER REFERENCES students(id), academic_year_id INTEGER REFERENCES academic_years(id))');
    $this->db->exec('CREATE TABLE student_documents (id INTEGER PRIMARY KEY, student_id INTEGER NOT NULL REFERENCES students(id), file_path TEXT NOT NULL, file_size INTEGER NOT NULL)');
    $this->db->exec("INSERT INTO students VALUES (1, 'synthetic student')");
    $this->db->exec("INSERT INTO academic_years VALUES (1, 'historical year'), (2, 'current year')");
    $this->db->exec('INSERT INTO student_enrollments VALUES (1, 1, 1), (2, 1, 2)');
    $insert = $this->db->prepare('INSERT INTO student_documents VALUES (1, 1, :path, :bytes)');
    $insert->bindValue(':path', $this->relative, SQLITE3_TEXT);
    $insert->bindValue(':bytes', filesize($this->document), SQLITE3_INTEGER);
    $insert->execute()->finalize();
    $insert->close();
    chmod($this->fixture.'/source.sqlite', 0600);

    config([
        'app.env' => 'testing',
        'app.key' => 'base64:'.base64_encode(str_repeat('a', 32)),
        'database.default' => 'sqlite',
        'database.connections.sqlite.database' => $this->fixture.'/source.sqlite',
        'database.connections.sqlite.url' => null,
        'database.connections.sqlite.foreign_key_constraints' => true,
        'filesystems.disks.student_documents.root' => $this->fixture.'/documents',
        'backup.enabled' => true,
        'backup.schedule_enabled' => false,
        'backup.source_connection' => 'sqlite',
        'backup.root' => $this->fixture.'/backups',
        'backup.encryption_key' => 'base64:'.base64_encode(str_repeat('b', 32)),
        'backup.timeout_seconds' => 15,
        'backup.max_bytes' => 1048576,
    ]);
});

afterEach(function (): void {
    $this->db->close();
    File::deleteDirectory($this->fixture);
});

it('publishes an encrypted recovery set and verifies historical records and referenced documents in a fresh disposable restore', function (): void {
    $before = hash_file('sha256', $this->fixture.'/source.sqlite');
    $service = app(BackupRecoveryDrill::class);
    $id = $service->create($this->fixture);
    $artifact = $this->fixture.'/backups/'.$id.'.smsbackup';
    expect($id)->toMatch('/\A[0-9a-f]{32}\z/')
        ->and(fileperms($artifact) & 0777)->toBe(0600)
        ->and(file_get_contents($artifact))->not->toContain('synthetic student')
        ->not->toContain('synthetic document bytes')
        ->not->toContain($this->relative);

    $restoredPath = null;
    $result = $service->withRestored($this->fixture, $id, function (string $database, array $documents) use (&$restoredPath): array {
        $restoredPath = $database;
        $copy = new SQLite3($database, SQLITE3_OPEN_READONLY);

        try {
            return [
                $copy->querySingle('PRAGMA integrity_check'),
                $copy->querySingle('SELECT COUNT(*) FROM student_enrollments WHERE student_id = 1'),
                array_keys($documents),
                file_get_contents($documents[$this->relative]),
                fileperms($documents[$this->relative]) & 0777,
            ];
        } finally {
            $copy->close();
        }
    });

    expect($result)->toBe(['ok', 2, [$this->relative], 'synthetic document bytes', 0600])
        ->and(is_file($restoredPath))->toBeFalse()
        ->and(hash_file('sha256', $this->fixture.'/source.sqlite'))->toBe($before)
        ->and(file_get_contents($this->document))->toBe('synthetic document bytes')
        ->and(File::directories($this->fixture.'/backups'))->toBe([]);
});

it('refuses unsafe or inconsistent document inventory before artifact publication', function (string $failure): void {
    match ($failure) {
        'missing' => unlink($this->document),
        'size' => file_put_contents($this->document, 'changed'),
        'traversal' => $this->db->exec("UPDATE student_documents SET file_path = '../source.sqlite'"),
        'duplicate' => $this->db->exec('INSERT INTO student_documents SELECT 2, student_id, file_path, file_size FROM student_documents'),
        'symlink' => (function (): void {
            unlink($this->document);
            symlink($this->fixture.'/source.sqlite', $this->document);
        })(),
        'hardlink' => link($this->document, $this->fixture.'/alias.pdf'),
        'public' => config(['filesystems.disks.student_documents.root' => public_path()]),
    };

    expect(fn () => app(BackupRecoveryDrill::class)->create($this->fixture))->toThrow(BackupCaptureException::class)
        ->and(glob($this->fixture.'/backups/*.smsbackup'))->toBe([])
        ->and(File::directories($this->fixture.'/backups'))->toBe([]);
})->with(['missing', 'size', 'traversal', 'duplicate', 'symlink', 'hardlink', 'public']);

it('fails closed on invalid configuration, non-testing environments and ambiguous fixture identity', function (string $failure): void {
    match ($failure) {
        'disabled' => config(['backup.enabled' => false]),
        'production' => config(['app.env' => 'production']),
        'source' => config(['database.connections.sqlite.database' => database_path('database.sqlite')]),
        'schedule' => config(['backup.schedule_enabled' => true]),
        'root' => config(['backup.root' => storage_path()]),
    };

    expect(fn () => app(BackupRecoveryDrill::class)->create($this->fixture))->toThrow(BackupCaptureException::class)
        ->and(glob($this->fixture.'/backups/*.smsbackup'))->toBe([]);
})->with(['disabled', 'production', 'source', 'schedule', 'root']);

it('rejects tampered, truncated, appended and wrong-key artifacts without exposing restored bytes', function (string $failure): void {
    $service = app(BackupRecoveryDrill::class);
    $id = $service->create($this->fixture);
    $path = $this->fixture.'/backups/'.$id.'.smsbackup';
    $contents = file_get_contents($path);

    match ($failure) {
        'tampered' => file_put_contents($path, substr_replace($contents, chr(ord($contents[50]) ^ 1), 50, 1)),
        'truncated' => file_put_contents($path, substr($contents, 0, -1)),
        'appended' => file_put_contents($path, 'untrusted trailing bytes', FILE_APPEND),
        'wrong key' => config(['backup.encryption_key' => 'base64:'.base64_encode(str_repeat('c', 32))]),
    };

    $called = false;

    expect(fn () => $service->withRestored($this->fixture, $id, function () use (&$called): void {
        $called = true;
    }))->toThrow(BackupCaptureException::class)
        ->and($called)->toBeFalse()
        ->and(File::directories($this->fixture.'/backups'))->toBe([]);
})->with(['tampered', 'truncated', 'appended', 'wrong key']);

it('keeps the last verified set, previews retention without deletion and requires exact confirmation', function (): void {
    $service = app(BackupRecoveryDrill::class);
    $older = $service->create($this->fixture);
    $newer = $service->create($this->fixture);
    touch($this->fixture.'/backups/'.$older.'.smsbackup', time() - 60);
    file_put_contents($this->fixture.'/backups/foreign.txt', 'unmanaged');
    $preview = $service->retentionPreview($this->fixture, 1);

    expect($preview)->toBe([$older])
        ->and(is_file($this->fixture.'/backups/'.$older.'.smsbackup'))->toBeTrue();

    expect(fn () => $service->prune($this->fixture, 1, [$newer]))->toThrow(BackupCaptureException::class);
    expect(fn () => $service->retentionPreview($this->fixture, 0))->toThrow(BackupCaptureException::class);

    expect($service->prune($this->fixture, 1, $preview))->toBe([$older])
        ->and(is_file($this->fixture.'/backups/'.$older.'.smsbackup'))->toBeFalse()
        ->and(is_file($this->fixture.'/backups/'.$newer.'.smsbackup'))->toBeTrue()
        ->and(file_get_contents($this->fixture.'/backups/foreign.txt'))->toBe('unmanaged')
        ->and($service->retentionPreview($this->fixture, 1))->toBe([]);
});

it('rejects competing leases and confidentially isolates restore consumer failure', function (): void {
    $service = app(BackupRecoveryDrill::class);
    $id = $service->create($this->fixture);
    $lease = fopen($this->fixture.'/backups/.recovery.lock', 'r+b');

    try {
        expect(flock($lease, LOCK_EX | LOCK_NB))->toBeTrue();
        expect(fn () => $service->create($this->fixture))->toThrow(BackupCaptureException::class);
    } finally {
        fclose($lease);
    }

    try {
        $service->withRestored($this->fixture, $id, function (): void {
            throw new RuntimeException('confidential fixture details');
        });
        test()->fail('Consumer failure was accepted.');
    } catch (BackupCaptureException $exception) {
        expect($exception->getMessage())->not->toContain('confidential fixture details', $this->fixture)
            ->and($exception->getPrevious())->toBeNull()
            ->and(File::directories($this->fixture.'/backups'))->toBe([]);
    }
});

it('rejects a locked source and leaves no partial recovery set', function (): void {
    $this->db->exec('BEGIN IMMEDIATE');

    try {
        expect(fn () => app(BackupRecoveryDrill::class)->create($this->fixture))->toThrow(BackupCaptureException::class)
            ->and(glob($this->fixture.'/backups/*.smsbackup'))->toBe([]);
    } finally {
        $this->db->exec('ROLLBACK');
    }
});

it('previews interrupted owned stages and removes only the explicitly confirmed managed files', function (): void {
    $service = app(BackupRecoveryDrill::class);
    $stage = 'drill-'.str_repeat('1', 32);
    $directory = $this->fixture.'/backups/'.$stage;
    mkdir($directory, 0700);
    file_put_contents($directory.'/artifact', 'partial synthetic bytes');
    chmod($directory.'/artifact', 0600);
    file_put_contents($this->fixture.'/backups/unmanaged.txt', 'leave untouched');

    expect($service->interruptedPreview($this->fixture))->toBe([$stage])
        ->and(is_file($directory.'/artifact'))->toBeTrue();
    expect(fn () => $service->create($this->fixture))->toThrow(BackupCaptureException::class);
    expect(fn () => $service->recoverInterrupted($this->fixture, []))->toThrow(BackupCaptureException::class);
    expect($service->recoverInterrupted($this->fixture, [$stage]))->toBe([$stage])
        ->and(is_dir($directory))->toBeFalse()
        ->and(file_get_contents($this->fixture.'/backups/unmanaged.txt'))->toBe('leave untouched');
});

it('refuses unknown or aliased interrupted stage entries without deleting them', function (): void {
    $service = app(BackupRecoveryDrill::class);
    $stage = 'drill-'.str_repeat('2', 32);
    $directory = $this->fixture.'/backups/'.$stage;
    mkdir($directory, 0700);
    symlink($this->document, $directory.'/artifact');

    expect(fn () => $service->interruptedPreview($this->fixture))->toThrow(BackupCaptureException::class)
        ->and(is_link($directory.'/artifact'))->toBeTrue()
        ->and(file_get_contents($this->document))->toBe('synthetic document bytes');
});

it('isolates operational logging failure and never emits confidential diagnostic context', function (): void {
    Log::shouldReceive('info')
        ->once()->with('Isolated recovery operation completed.', ['operation' => 'create'])
        ->andThrow(new RuntimeException('synthetic logger unavailable'));
    Log::shouldReceive('warning')
        ->once()->with('Isolated recovery operation rejected.', ['operation' => 'restore'])
        ->andThrow(new RuntimeException('synthetic logger unavailable'));

    $service = app(BackupRecoveryDrill::class);
    $id = $service->create($this->fixture);
    expect(is_file($this->fixture.'/backups/'.$id.'.smsbackup'))->toBeTrue();

    expect(fn () => $service->withRestored($this->fixture, '../unsafe', static fn () => true))
        ->toThrow(BackupCaptureException::class);
});

it('exposes only an explicit testing-only CLI drill and rejects production execution', function (): void {
    $this->artisan('backup:drill', ['fixture' => $this->fixture, 'action' => 'preview'])
        ->expectsOutput('No eligible recovery sets.')
        ->assertSuccessful();

    config(['app.env' => 'production']);
    $this->artisan('backup:drill', ['fixture' => $this->fixture, 'action' => 'create'])
        ->expectsOutput('Isolated recovery operation rejected.')
        ->assertFailed();
});

it('streams multi-frame documents and rejects a combined payload beyond the configured byte budget', function (): void {
    $service = app(BackupRecoveryDrill::class);
    $data = str_repeat('synthetic-chunk-', 10000);
    file_put_contents($this->document, $data);
    $this->db->exec('UPDATE student_documents SET file_size = '.strlen($data));
    $id = $service->create($this->fixture);

    expect($service->withRestored($this->fixture, $id, fn (string $database, array $documents): string => hash_file('sha256', $documents[$this->relative])))
        ->toBe(hash('sha256', $data));

    file_put_contents($this->document, str_repeat('x', 1048576));
    $this->db->exec('UPDATE student_documents SET file_size = 1048576');
    expect(fn () => $service->create($this->fixture))->toThrow(BackupCaptureException::class)
        ->and(glob($this->fixture.'/backups/*.smsbackup'))->toBe([$this->fixture.'/backups/'.$id.'.smsbackup'])
        ->and(File::directories($this->fixture.'/backups'))->toBe([]);
});

it('refuses substituted identifiers and corrupt retention candidates without deleting a valid set', function (): void {
    $service = app(BackupRecoveryDrill::class);
    $id = $service->create($this->fixture);
    $substitute = str_repeat('f', 32);
    $source = $this->fixture.'/backups/'.$id.'.smsbackup';
    $alias = $this->fixture.'/backups/'.$substitute.'.smsbackup';
    copy($source, $alias);
    chmod($alias, 0600);

    expect(fn () => $service->withRestored($this->fixture, $substitute, static fn () => true))->toThrow(BackupCaptureException::class);
    expect(fn () => $service->retentionPreview($this->fixture, 1))->toThrow(BackupCaptureException::class)
        ->and(is_file($source))->toBeTrue()
        ->and(is_file($alias))->toBeTrue();
});

it('rejects an authenticated manifest with an invalid document path before releasing any restore output', function (): void {
    $id = str_repeat('e', 32);
    $key = base64_decode(substr(config('backup.encryption_key'), 7), true);
    [$state, $header] = sodium_crypto_secretstream_xchacha20poly1305_init_push($key);
    $manifest = json_encode([
        'version' => 1,
        'id' => $id,
        'entries' => [
            ['kind' => 'database', 'path' => '', 'student_id' => 0, 'size' => 1, 'sha256' => str_repeat('0', 64)],
            ['kind' => 'document', 'path' => '../source.sqlite', 'student_id' => 1, 'size' => 1, 'sha256' => str_repeat('0', 64)],
        ],
    ], JSON_THROW_ON_ERROR);
    $magic = "SMSBACKUP\x01";
    $ciphertext = sodium_crypto_secretstream_xchacha20poly1305_push($state, $manifest, $magic, SODIUM_CRYPTO_SECRETSTREAM_XCHACHA20POLY1305_TAG_MESSAGE);
    $path = $this->fixture.'/backups/'.$id.'.smsbackup';
    file_put_contents($path, $magic.$header.pack('N', strlen($ciphertext)).$ciphertext);
    chmod($path, 0600);

    expect(fn () => app(BackupRecoveryDrill::class)->withRestored($this->fixture, $id, static fn () => true))
        ->toThrow(BackupCaptureException::class)
        ->and(File::directories($this->fixture.'/backups'))->toBe([])
        ->and(is_file($this->fixture.'/source.sqlite'))->toBeTrue();
});

it('simulates an opt-in scheduler tick under the same lease and avoids duplicate recent recovery sets', function (): void {
    $service = app(BackupRecoveryDrill::class);
    expect(fn () => $service->scheduledCreate($this->fixture))->toThrow(BackupCaptureException::class)
        ->and(glob($this->fixture.'/backups/*.smsbackup'))->toBe([]);

    config(['backup.fixture_schedule_enabled' => true]);
    $id = $service->scheduledCreate($this->fixture);
    expect($id)->toMatch('/\A[0-9a-f]{32}\z/')
        ->and($service->scheduledCreate($this->fixture))->toBeNull()
        ->and(glob($this->fixture.'/backups/*.smsbackup'))->toBe([$this->fixture.'/backups/'.$id.'.smsbackup']);

    config(['app.env' => 'production']);
    expect(fn () => $service->scheduledCreate($this->fixture))->toThrow(BackupCaptureException::class);
});
