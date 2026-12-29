<?php

use App\Models\AuditLog;
use App\Models\Student;
use App\Models\User;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Facades\DB;

function acceptanceRequire(bool $condition): void
{
    if (! $condition) {
        throw new RuntimeException('Acceptance invariant failed.');
    }
}

try {
    $release = realpath($argv[1] ?? '');
    $runner = realpath(getenv('RUNNER_TEMP') ?: '');
    $phase = $argv[2] ?? '';
    acceptanceRequire(PHP_SAPI === 'cli'
        && getenv('GITHUB_ACTIONS') === 'true'
        && $runner !== false && $release !== false
        && str_starts_with($release, $runner.'/deployment-rehearsal.')
        && preg_match('~/releases/[a-f0-9]{40}$~D', $release) === 1
        && in_array($phase, ['preflight', 'seed', 'verify'], true));

    // Inspect the exact cached settings before allowing any database connection.
    require $release.'/vendor/autoload.php';
    $cached = require $release.'/bootstrap/cache/config.php';
    $mysql = $cached['database']['connections']['mysql'] ?? [];
    acceptanceRequire(($cached['app']['env'] ?? null) === 'production'
        && ($cached['app']['debug'] ?? null) === false
        && ($cached['app']['url'] ?? null) === 'https://student-management.example.test'
        && ($cached['database']['default'] ?? null) === 'mysql'
        && ($mysql['host'] ?? null) === '127.0.0.1'
        && (string) ($mysql['port'] ?? '') === '3306'
        && ($mysql['database'] ?? null) === 'release_acceptance_ci'
        && ($mysql['username'] ?? null) === 'sms_release_ci'
        && ($mysql['password'] ?? null) === 'synthetic-ci-password'
        && empty($mysql['url']) && empty($mysql['unix_socket'])
        && ! array_key_exists('read', $mysql) && ! array_key_exists('write', $mysql)
        && ($cached['session']['driver'] ?? null) === 'database'
        && ($cached['session']['encrypt'] ?? null) === true
        && ($cached['cache']['default'] ?? null) === 'database'
        && ($cached['queue']['default'] ?? null) === 'database'
        && getenv('LARAVEL_STORAGE_PATH') === dirname($release, 2).'/shared/storage'
        && ($cached['filesystems']['disks']['local']['root'] ?? null) === getenv('LARAVEL_STORAGE_PATH').'/app/private');

    $app = require $release.'/bootstrap/app.php';
    $app->make(Kernel::class)->bootstrap();
    acceptanceRequire($app->configurationIsCached()
        && $app->routesAreCached()
        && config('database.connections.mysql') === $mysql
        && DB::selectOne('SELECT DATABASE() AS selected_database')->selected_database === 'release_acceptance_ci');

    if ($phase === 'preflight') {
        acceptanceRequire((int) DB::selectOne('SELECT COUNT(*) AS total FROM information_schema.tables WHERE table_schema = DATABASE()')->total === 0);
    } else {
        $migrator = $app->make('migrator');
        $expected = array_keys($migrator->getMigrationFiles([$release.'/database/migrations']));
        $actual = $migrator->getRepository()->getRan();
        sort($expected);
        sort($actual);
        acceptanceRequire($expected !== [] && $expected === $actual);
        acceptanceRequire((int) DB::selectOne("SELECT COUNT(*) AS total FROM information_schema.tables WHERE table_schema = DATABASE() AND TABLE_TYPE = 'BASE TABLE' AND ENGINE <> 'InnoDB'")->total === 0);

        if ($phase === 'seed') {
            acceptanceRequire(User::query()->count() === 0 && Student::query()->count() === 0);
            $password = trim(stream_get_contents(STDIN, 128));
            acceptanceRequire(preg_match('/\\A[a-f0-9]{64}\\z/', $password) === 1);
            foreach (['admin', 'staff'] as $role) {
                User::create([
                    'name' => 'Synthetic Release '.ucfirst($role),
                    'email' => 'release-'.$role.'@example.test',
                    'password' => $password,
                    'role' => $role,
                    'is_active' => true,
                ]);
            }
        } else {
            $student = Student::query()->where('student_number', 'UAT-RELEASE-01')->sole();
            $admin = User::query()->where('email', 'release-admin@example.test')->sole();
            acceptanceRequire(Student::query()->count() === 1
                && $student->first_name === 'Release'
                && $student->last_name === 'Synthetic'
                && $student->email === 'synthetic-private@example.test'
                && User::query()->count() === 2
                && DB::table('personal_access_tokens')->count() === 0);
            foreach (['student.created', 'auth.login_succeeded', 'auth.logged_out', 'auth.api_token_issued', 'auth.api_token_revoked'] as $event) {
                acceptanceRequire(AuditLog::query()->where('user_id', $admin->id)->where('event', $event)->count() === 1);
            }
        }
    }

    echo 'PASS: release database '.$phase.PHP_EOL;
} catch (Throwable) {
    // Never emit database connection settings, fixture credentials or response data.
    fwrite(STDERR, 'FAIL: release database acceptance invariant.'.PHP_EOL);
    exit(1);
}
