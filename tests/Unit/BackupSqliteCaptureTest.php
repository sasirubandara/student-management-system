<?php

use App\Services\BackupCaptureException;
use App\Services\BackupSqliteCapture;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Str;
use Tests\TestCase;

uses(TestCase::class);

beforeEach(function (): void {
    $this->snapshotFixture = realpath(sys_get_temp_dir()).'/sms-snapshot-'.Str::uuid();
    mkdir($this->snapshotFixture, 0700);
    mkdir($this->snapshotFixture.'/backups', 0700);
    $this->sourcePath = $this->snapshotFixture.'/source.sqlite';
    $this->sourceDatabase = new SQLite3($this->sourcePath);
    $this->sourceDatabase->enableExceptions(true);
    $this->sourceDatabase->exec('PRAGMA foreign_keys = ON');
    $this->sourceDatabase->exec('CREATE TABLE parents (id INTEGER PRIMARY KEY, label TEXT NOT NULL)');
    $this->sourceDatabase->exec('CREATE TABLE children (id INTEGER PRIMARY KEY, parent_id INTEGER NOT NULL REFERENCES parents(id), payload BLOB)');
    $this->sourceDatabase->exec("INSERT INTO parents VALUES (1, 'synthetic parent')");
    $this->sourceDatabase->exec("INSERT INTO children VALUES (1, 1, X'0011FF')");

    config([
        'app.env' => 'testing',
        'app.key' => 'base64:'.base64_encode(str_repeat('a', 32)),
        'database.default' => 'sqlite',
        'database.connections.sqlite.database' => $this->sourcePath,
        'database.connections.sqlite.url' => null,
        'database.connections.sqlite.foreign_key_constraints' => true,
        'backup.enabled' => true,
        'backup.schedule_enabled' => false,
        'backup.source_connection' => 'sqlite',
        'backup.root' => $this->snapshotFixture.'/backups',
        'backup.encryption_key' => 'base64:'.base64_encode(str_repeat('b', 32)),
        'backup.timeout_seconds' => 10,
        'backup.max_bytes' => 1048576,
    ]);
});

afterEach(function (): void {
    if ($this->sourceDatabase instanceof SQLite3) {
        $this->sourceDatabase->close();
    }

    File::deleteDirectory($this->snapshotFixture);
});

it('captures a real consistent SQLite snapshot for a private synchronous consumer and removes the temporary artifact', function (): void {
    $original = hash_file('sha256', $this->sourcePath);
    $observedPath = null;

    $result = app(BackupSqliteCapture::class)->withSnapshot(function (string $path) use (&$observedPath): array {
        $observedPath = $path;
        expect($path)->toStartWith($this->snapshotFixture.'/backups/')
            ->and(fileperms($path) & 0777)->toBe(0600)
            ->and(fileperms(dirname($path)) & 0777)->toBe(0700);

        $snapshot = new SQLite3($path, SQLITE3_OPEN_READONLY);

        try {
            return [
                $snapshot->querySingle('PRAGMA integrity_check'),
                $snapshot->querySingle('SELECT label FROM parents WHERE id = 1'),
                $snapshot->querySingle('SELECT hex(payload) FROM children WHERE parent_id = 1'),
            ];
        } finally {
            $snapshot->close();
        }
    });

    expect($result)->toBe(['ok', 'synthetic parent', '0011FF'])
        ->and(hash_file('sha256', $this->sourcePath))->toBe($original)
        ->and(is_file($observedPath))->toBeFalse()
        ->and(File::allFiles($this->snapshotFixture.'/backups'))->toBe([])
        ->and(File::directories($this->snapshotFixture.'/backups'))->toBe([]);
});

it('captures committed WAL content without copying a stale main database file', function (): void {
    $this->sourceDatabase->querySingle('PRAGMA journal_mode = WAL');
    $this->sourceDatabase->exec('PRAGMA wal_autocheckpoint = 0');
    $this->sourceDatabase->exec("INSERT INTO parents VALUES (2, 'committed WAL row')");

    expect(is_file($this->sourcePath.'-wal'))->toBeTrue();

    $result = app(BackupSqliteCapture::class)->withSnapshot(function (string $path): string {
        $snapshot = new SQLite3($path, SQLITE3_OPEN_READONLY);

        try {
            return $snapshot->querySingle('SELECT label FROM parents WHERE id = 2');
        } finally {
            $snapshot->close();
        }
    });

    expect($result)->toBe('committed WAL row')
        ->and(File::directories($this->snapshotFixture.'/backups'))->toBe([]);
});

it('refuses disabled and non-testing capture without invoking the consumer or creating a stage', function (string $environment, bool $enabled): void {
    config(['app.env' => $environment, 'backup.enabled' => $enabled]);
    $called = false;

    expect(function () use (&$called): void {
        app(BackupSqliteCapture::class)->withSnapshot(function () use (&$called): void {
            $called = true;
        });
    })->toThrow(BackupCaptureException::class)
        ->and($called)->toBeFalse()
        ->and(File::directories($this->snapshotFixture.'/backups'))->toBe([]);
})->with([['testing', false], ['production', true], ['local', true]]);

it('rejects a snapshot larger than the configured byte budget and leaves no partial output', function (): void {
    $this->sourceDatabase->exec('INSERT INTO children VALUES (2, 1, zeroblob(2097152))');

    $called = false;

    expect(function () use (&$called): void {
        app(BackupSqliteCapture::class)->withSnapshot(function () use (&$called): void {
            $called = true;
        });
    })->toThrow(BackupCaptureException::class)
        ->and($called)->toBeFalse()
        ->and(File::directories($this->snapshotFixture.'/backups'))->toBe([])
        ->and($this->sourceDatabase->querySingle('SELECT length(payload) FROM children WHERE id = 2'))->toBe(2097152);
});

it('cleans up the private stage when the consumer fails and does not expose the exception payload', function (): void {
    try {
        app(BackupSqliteCapture::class)->withSnapshot(function (): never {
            throw new RuntimeException('private-consumer-marker');
        });
        $this->fail('Expected confidential capture failure.');
    } catch (BackupCaptureException $exception) {
        expect($exception->getMessage())->not->toContain('private-consumer-marker', $this->snapshotFixture)
            ->and($exception->getPrevious())->toBeNull();
    }

    expect(File::directories($this->snapshotFixture.'/backups'))->toBe([]);
});

it('rejects a corrupt synthetic source without exposing its contents or leaving partial artifacts', function (): void {
    $this->sourceDatabase->close();
    $this->sourceDatabase = null;
    file_put_contents($this->sourcePath, 'private-corrupt-source-marker');

    $called = false;

    try {
        app(BackupSqliteCapture::class)->withSnapshot(function () use (&$called): void {
            $called = true;
        });
        $this->fail('Expected confidential capture failure.');
    } catch (BackupCaptureException $exception) {
        expect($exception->getMessage())->not->toContain('private-corrupt-source-marker', $this->snapshotFixture)
            ->and($exception->getPrevious())->toBeNull();
    }

    expect($called)->toBeFalse()
        ->and(File::directories($this->snapshotFixture.'/backups'))->toBe([]);
});

it('rejects capture when the source is locked and does not leave a partial stage', function (): void {
    config(['backup.timeout_seconds' => 1]);
    $this->sourceDatabase->exec('BEGIN EXCLUSIVE');
    $this->sourceDatabase->exec("INSERT INTO parents VALUES (2, 'uncommitted fixture row')");
    $called = false;

    try {
        expect(function () use (&$called): void {
            app(BackupSqliteCapture::class)->withSnapshot(function () use (&$called): void {
                $called = true;
            });
        })->toThrow(BackupCaptureException::class);
    } finally {
        $this->sourceDatabase->exec('ROLLBACK');
    }

    expect($called)->toBeFalse()
        ->and(File::directories($this->snapshotFixture.'/backups'))->toBe([])
        ->and($this->sourceDatabase->querySingle('SELECT COUNT(*) FROM parents'))->toBe(1);
});

it('removes the managed snapshot but fails closed if an unknown stage entry prevents verified cleanup', function (): void {
    $stage = null;

    expect(function () use (&$stage): void {
        app(BackupSqliteCapture::class)->withSnapshot(function (string $path) use (&$stage): void {
            $stage = dirname($path);
            file_put_contents($stage.'/aaa-unknown', 'synthetic unrelated content');
        });
    })->toThrow(BackupCaptureException::class);

    expect($stage)->not->toBeNull()
        ->and(is_file($stage.'/snapshot.sqlite'))->toBeFalse()
        ->and(file_get_contents($stage.'/aaa-unknown'))->toBe('synthetic unrelated content');
});
