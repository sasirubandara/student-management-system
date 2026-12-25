<?php

declare(strict_types=1);

use App\Models\User;
use App\Services\ApiTokenService;
use App\Services\ProfileService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Validation\ValidationException;
use Laravel\Sanctum\PersonalAccessToken;
use Symfony\Component\Process\Process;

const INITIAL_PASSWORD = 'SyntheticInitial123!';
const NEXT_PASSWORD = 'SyntheticReplacement456!';

final class TokenRaceFailure extends RuntimeException {}

function checkTokenRace(bool $condition, string $message): void
{
    if (! $condition) {
        throw new TokenRaceFailure($message);
    }
}

function changeTestPassword(User $user): void
{
    app(ProfileService::class)->updatePassword($user, INITIAL_PASSWORD, NEXT_PASSWORD);
}

function runTokenContender(string $action, string $email): void
{
    $user = User::query()->where('email', $email)->firstOrFail();
    $id = DB::selectOne('SELECT CONNECTION_ID() AS id')->id;
    echo "CONNECTION={$id}\n";
    fflush(STDOUT);

    if ($action === 'change') {
        changeTestPassword($user);
        echo "CHANGED\n";

        return;
    }

    try {
        app(ApiTokenService::class)->issue($email, INITIAL_PASSWORD);
    } catch (ValidationException $exception) {
        checkTokenRace($exception->errors() === [
            'email' => ['The provided credentials are invalid.'],
        ], 'Unexpected credential rejection.');
        echo "REJECTED\n";

        return;
    }

    throw new TokenRaceFailure('Stale credentials issued a token.');
}

// Inspect only our own worker's query. Never print SQL, credentials or token values.
function awaitTokenLock(Process $worker): void
{
    $holder = (int) DB::selectOne('SELECT CONNECTION_ID() AS id')->id;
    $deadline = microtime(true) + 12;

    while (microtime(true) < $deadline) {
        if (! $worker->isRunning()) {
            throw new TokenRaceFailure('Contender exited before lock contention.');
        }

        if (preg_match('/^CONNECTION=(\d+)$/m', $worker->getOutput(), $match)) {
            $contender = (int) $match[1];
            checkTokenRace($holder !== $contender, 'Expected independent connections.');

            foreach (DB::select('SHOW FULL PROCESSLIST') as $row) {
                $fields = array_change_key_case((array) $row);
                if ((int) $fields['id'] !== $contender || (int) $fields['time'] < 1) {
                    continue;
                }

                $sql = strtolower(str_replace(chr(96), '', (string) $fields['info']));
                if (str_contains($sql, 'from users ') && str_contains($sql, 'for update')) {
                    echo "Observed competing users row lock: {$holder} / {$contender}\n";

                    return;
                }
            }
        }

        usleep(50000);
    }

    throw new TokenRaceFailure('Timed out waiting for competing user lock.');
}

function runTokenRace(string $order): void
{
    $email = 'token-race-'.bin2hex(random_bytes(12)).'@example.test';
    $user = User::factory()->create([
        'email' => $email,
        'password' => Hash::make(INITIAL_PASSWORD),
        'is_active' => true,
        'role' => User::ROLE_STAFF,
    ]);
    $passwordFirst = $order === 'password-first';
    $worker = new Process([PHP_BINARY, __FILE__, $passwordFirst ? 'issue' : 'change', $email]);
    $worker->setTimeout(25);

    try {
        $version = $user->fresh()->auth_version;
        $existing = $user->createToken('existing', ['read'], now()->addDay());
        $issued = null;

        if ($passwordFirst) {
            // Hold the real password update open until issuance reaches its locking read.
            DB::transaction(function () use ($user, $worker): void {
                changeTestPassword($user);
                $worker->start();
                awaitTokenLock($worker);
            });
        } else {
            // Observe the competing password update before the token INSERT can take any locks.
            PersonalAccessToken::creating(function (PersonalAccessToken $token) use ($user, $worker): void {
                if ($token->tokenable_id === $user->id && $token->name === 'student-management-api') {
                    $worker->start();
                    awaitTokenLock($worker);
                }
            });

            $issued = app(ApiTokenService::class)->issue($email, INITIAL_PASSWORD);
        }

        checkTokenRace($worker->isStarted(), 'Missing contender.');
        $exit = $worker->wait();
        $expected = $passwordFirst ? 'REJECTED' : 'CHANGED';
        checkTokenRace($exit === 0 && str_ends_with(trim($worker->getOutput()), $expected),
            'Unexpected contender outcome.');

        $user->refresh();
        checkTokenRace(Hash::check(NEXT_PASSWORD, $user->password), 'Password change missing.');
        checkTokenRace($user->auth_version === $version + 1, 'Authentication version mismatch.');
        checkTokenRace($user->tokens()->count() === 0, 'Token survived password change.');
        checkTokenRace(PersonalAccessToken::findToken($existing->plainTextToken) === null,
            'Original token still resolves.');

        if ($issued !== null) {
            checkTokenRace(PersonalAccessToken::findToken($issued->plainTextToken) === null,
                'Overlapping token still resolves.');
        }

        echo "PASS: {$order}\n";
    } finally {
        if ($worker->isRunning()) {
            $worker->stop(1);
        }

        $user->tokens()->delete();
        $user->delete();
    }
}

$action = $argv[1] ?? '';
$email = $argv[2] ?? '';
$argv[1] = 'postmigration';
require __DIR__.'/verify-environment.php';

try {
    checkTokenRace(getenv('RUN_API_TOKEN_RACES') === '1', 'Missing token test opt-in.');
    $tables = DB::selectOne(
        "SELECT COUNT(*) AS total FROM information_schema.tables
         WHERE table_schema = DATABASE() AND table_name IN ('users', 'personal_access_tokens')
         AND engine = 'InnoDB'"
    );
    checkTokenRace((int) $tables->total === 2, 'Expected two InnoDB token lifecycle tables.');
    DB::statement('SET SESSION innodb_lock_wait_timeout = 18');

    if (in_array($action, ['password-first', 'issuance-first'], true)) {
        runTokenRace($action);
    } else {
        checkTokenRace(in_array($action, ['issue', 'change'], true)
            && preg_match('/^token-race-[a-f0-9]{24}@example[.]test$/D', $email) === 1,
            'Invalid contender arguments.');
        runTokenContender($action, $email);
    }
} catch (Throwable $exception) {
    $reason = $exception::class === TokenRaceFailure::class
        ? $exception->getMessage()
        : $exception::class;
    fwrite(STDERR, "FAIL: {$action}: {$reason}\n");
    exit(1);
}
