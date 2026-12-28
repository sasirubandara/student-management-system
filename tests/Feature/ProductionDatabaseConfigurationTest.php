<?php

use App\Services\ProductionConfigurationValidator;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Pdo\Mysql;
use Symfony\Component\Process\Process;
use Tests\Support\ProductionCacheFixture;
use Tests\Support\ProductionDatabaseFixture;
use Tests\Support\ProductionQueueFixture;
use Tests\Support\ProductionSessionFixture;
use Tests\Support\ProductionStorageFixture;

/**
 * Exercise the configuration-only preflight without connecting to the
 * synthetic MySQL host. The feature test transaction remains on SQLite.
 */
function runProductionDatabaseCheck(array $options = ['--require-production' => true]): array
{
    $configuration = config('database');
    $connections = DB::getConnections();

    $status = Artisan::call('security:check-production', $options);
    $output = Artisan::output();

    expect(config('database'))->toBe($configuration)
        ->and(DB::getConnections())->toBe($connections);

    return [$status, $output];
}

function requireProductionDatabaseMysqlOptions(): void
{
    if (! class_exists(Mysql::class) || ! defined(Mysql::class.'::ATTR_SSL_VERIFY_SERVER_CERT')) {
        test()->markTestSkipped('PDO MySQL is required for driver-specific configuration checks.');
    }
}

beforeEach(function (): void {
    // RefreshDatabase has already opened the isolated SQLite transaction.
    expect(config('database.default'))->toBe('sqlite')
        ->and(config('database.connections.sqlite.database'))->toBe(':memory:');

    config([
        'app.env' => 'production',
        'app.debug' => false,
        'app.key' => 'base64:'.base64_encode(str_repeat('k', 32)),
        'app.cipher' => 'AES-256-CBC',
        'app.previous_keys' => [],
        'app.url' => 'https://student-management.example.test',
        'security.transport.trusted_proxies' => [],
        'security.transport.trusted_hosts' => [],
        'security.headers.hsts.enabled' => false,
        'security.headers.hsts.max_age' => 31536000,
        'security.headers.hsts.include_subdomains' => false,
        ...ProductionSessionFixture::configuration(),
        ...ProductionDatabaseFixture::configuration(),
        ...ProductionCacheFixture::configuration(),
        ...ProductionQueueFixture::configuration(),
        ...ProductionStorageFixture::configuration(),
    ]);
});

afterEach(function (): void {
    // Never allow RefreshDatabase teardown to resolve a synthetic MySQL connection.
    config(['database.default' => 'sqlite']);
});

it('rejects unsupported or malformed production default database selections', function (mixed $connection): void {
    config(['database.default' => $connection]);

    [$status, $output] = runProductionDatabaseCheck();

    expect($status)->toBe(1)
        ->and($output)->toContain('DB_CONNECTION')
        ->not->toContain('private-db-config-marker')
        ->and(config('database.default'))->toBe($connection);
})->with([
    'SQLite is reserved for non-production workloads' => ['sqlite'],
    'unverified MariaDB driver' => ['mariadb'],
    'unverified PostgreSQL driver' => ['pgsql'],
    'unknown connection' => ['private-db-config-marker'],
    'null default' => [null],
    'array default' => [['mysql']],
    'uppercase connection alias' => ['MYSQL'],
]);

it('rejects malformed MySQL connection configuration without throwing or leaking it', function (mixed $connection): void {
    config(['database.connections.mysql' => $connection]);

    [$status, $output] = runProductionDatabaseCheck();

    expect($status)->toBe(1)
        ->and($output)->toContain('DB_CONNECTION')
        ->not->toContain('private-db-config-marker');
})->with([
    'missing connection' => [null],
    'string configuration' => ['private-db-config-marker'],
    'boolean configuration' => [true],
]);

it('rejects unsafe production MySQL connection fields without disclosing their configured values', function (string $setting, string $label, mixed $value): void {
    $key = 'database.connections.mysql.'.$setting;
    config([$key => $value]);

    [$status, $output] = runProductionDatabaseCheck();

    expect($status)->toBe(1)
        ->and($output)->toContain($label)
        ->not->toContain('private-db-config-marker')
        ->not->toContain('synthetic-db-password-only!')
        ->and(config($key))->toBe($value);
})->with([
    'driver mismatch' => ['driver', 'DB_DRIVER', 'sqlite'],
    'missing driver' => ['driver', 'DB_DRIVER', null],
    'connection URL overrides explicitly validated fields' => ['url', 'DB_URL', 'mysql://private-db-config-marker:private-db-config-marker@db.example.test/other'],
    'blank-space URL' => ['url', 'DB_URL', ' '],
    'URL array' => ['url', 'DB_URL', ['private-db-config-marker']],
    'missing host' => ['host', 'DB_HOST', null],
    'blank host' => ['host', 'DB_HOST', ''],
    'host URL' => ['host', 'DB_HOST', 'https://private-db-config-marker.example.test'],
    'DSN delimiter in host' => ['host', 'DB_HOST', 'localhost;dbname=private-db-config-marker'],
    'host with port' => ['host', 'DB_HOST', 'localhost:3306'],
    'host list' => ['host', 'DB_HOST', ['127.0.0.1', 'private-db-config-marker.example.test']],
    'ambiguous DNS labels' => ['host', 'DB_HOST', 'db..example.test'],
    'IPv4 wildcard' => ['host', 'DB_HOST', '0.0.0.0'],
    'IPv6 wildcard' => ['host', 'DB_HOST', '::'],
    'invalid port zero' => ['port', 'DB_PORT', 0],
    'invalid negative port' => ['port', 'DB_PORT', -1],
    'port beyond TCP range' => ['port', 'DB_PORT', '65536'],
    'partially numeric port' => ['port', 'DB_PORT', '3306private-db-config-marker'],
    'decimal port' => ['port', 'DB_PORT', 3306.0],
    'numeric-format port' => ['port', 'DB_PORT', '3.306e3'],
    'leading-zero port' => ['port', 'DB_PORT', '03306'],
    'whitespace port' => ['port', 'DB_PORT', ' 3306'],
    'boolean port' => ['port', 'DB_PORT', true],
    'array port' => ['port', 'DB_PORT', [3306]],
    'null port' => ['port', 'DB_PORT', null],
    'port overflow' => ['port', 'DB_PORT', '99999999999999999999999999'],
    'blank database name' => ['database', 'DB_DATABASE', ''],
    'database DSN injection' => ['database', 'DB_DATABASE', 'student_management;host=private-db-config-marker'],
    'system database mysql' => ['database', 'DB_DATABASE', 'mysql'],
    'system database information schema' => ['database', 'DB_DATABASE', 'information_schema'],
    'system database performance schema' => ['database', 'DB_DATABASE', 'performance_schema'],
    'system database sys' => ['database', 'DB_DATABASE', 'sys'],
    'oversized database name' => ['database', 'DB_DATABASE', str_repeat('d', 65)],
    'database array' => ['database', 'DB_DATABASE', ['private-db-config-marker']],
    'missing database' => ['database', 'DB_DATABASE', null],
    'root account' => ['username', 'DB_USERNAME', 'root'],
    'case-insensitive root account' => ['username', 'DB_USERNAME', 'ROOT'],
    'MySQL internal account' => ['username', 'DB_USERNAME', 'mysql.session'],
    'blank database account' => ['username', 'DB_USERNAME', ''],
    'whitespace account' => ['username', 'DB_USERNAME', ' sms_application'],
    'oversized account' => ['username', 'DB_USERNAME', str_repeat('u', 33)],
    'account array' => ['username', 'DB_USERNAME', ['private-db-config-marker']],
    'blank password' => ['password', 'DB_PASSWORD', ''],
    'whitespace-only password' => ['password', 'DB_PASSWORD', '   '],
    'missing password' => ['password', 'DB_PASSWORD', null],
    'boolean password' => ['password', 'DB_PASSWORD', false],
    'array password' => ['password', 'DB_PASSWORD', ['private-db-config-marker']],
    'nul byte password' => ['password', 'DB_PASSWORD', "private-db-config-marker\0"],
    'relative Unix socket path' => ['unix_socket', 'DB_SOCKET', 'private-db-config-marker.sock'],
    'ambiguous socket DSN' => ['unix_socket', 'DB_SOCKET', '/var/run/mysql.sock;host=private-db-config-marker'],
    'socket array' => ['unix_socket', 'DB_SOCKET', ['/var/run/mysqld/mysqld.sock']],
    'incompatible character set' => ['charset', 'DB_CHARSET', 'latin1'],
    'malformed character set' => ['charset', 'DB_CHARSET', ['private-db-config-marker']],
    'incompatible collation' => ['collation', 'DB_COLLATION', 'latin1_swedish_ci'],
    'malformed collation' => ['collation', 'DB_COLLATION', 'utf8mb4_private-db-config-marker;'],
    'strict mode disabled' => ['strict', 'DB_STRICT', false],
    'ambiguous strict mode' => ['strict', 'DB_STRICT', 'true'],
    'nontransactional engine' => ['engine', 'DB_ENGINE', 'MyISAM'],
    'unverified default engine' => ['engine', 'DB_ENGINE', null],
    'strict SQL modes overridden' => ['modes', 'DB_SQL_MODES', []],
    'read connection override' => ['read', 'DB_READ_WRITE', ['host' => 'private-db-config-marker.example.test']],
    'write connection override' => ['write', 'DB_READ_WRITE', ['host' => 'private-db-config-marker.example.test']],
    'malformed PDO options' => ['options', 'DB_OPTIONS', 'private-db-config-marker'],
    'emulated prepared statements' => ['options', 'DB_OPTIONS', [PDO::ATTR_EMULATE_PREPARES => true]],
    'silent database exceptions' => ['options', 'DB_OPTIONS', [PDO::ATTR_ERRMODE => PDO::ERRMODE_SILENT]],
]);

it('rejects an explicit remote host combined with a local Unix socket', function (): void {
    config([
        'database.connections.mysql.host' => 'private-db-config-marker.example.test',
        'database.connections.mysql.unix_socket' => '/var/run/mysqld/mysqld.sock',
    ]);

    [$status, $output] = runProductionDatabaseCheck();

    expect($status)->toBe(1)
        ->and($output)->toContain('DB_SOCKET')
        ->not->toContain('private-db-config-marker');
});

it('rejects session database connections that bypass the validated default database', function (mixed $connection): void {
    config(['session.connection' => $connection]);

    [$status, $output] = runProductionDatabaseCheck();

    expect($status)->toBe(1)
        ->and($output)->toContain('SESSION_CONNECTION')
        ->not->toContain('private-db-config-marker')
        ->and(config('session.connection'))->toBe($connection);
})->with([
    'SQLite session connection' => ['sqlite'],
    'unknown connection' => ['private-db-config-marker'],
    'ambiguous blank connection' => [''],
    'array connection' => [['mysql']],
]);

it('reports multiple invalid database settings using only fixed labels and remediation messages', function (): void {
    config([
        'database.connections.mysql.url' => 'mysql://private-db-config-marker:private-db-password-marker@db.example.test/other',
        'database.connections.mysql.host' => 'private-db-config-marker;port=1',
        'database.connections.mysql.port' => '3306private-db-port-marker',
        'database.connections.mysql.database' => 'private-db-config-marker;dbname=other',
        'database.connections.mysql.username' => 'private-db-config-marker;user=root',
        'database.connections.mysql.password' => "private-db-password-marker\0",
        'database.connections.mysql.strict' => false,
        'database.connections.mysql.engine' => 'private-db-engine-marker',
    ]);

    [$status, $output] = runProductionDatabaseCheck();

    expect($status)->toBe(1)
        ->and($output)->toContain('DB_URL', 'DB_HOST', 'DB_PORT', 'DB_DATABASE', 'DB_USERNAME', 'DB_PASSWORD', 'DB_STRICT', 'DB_ENGINE')
        ->not->toContain('private-db-config-marker')
        ->not->toContain('private-db-password-marker')
        ->not->toContain('private-db-port-marker')
        ->not->toContain('private-db-engine-marker');

    $violations = app(ProductionConfigurationValidator::class)->violations();

    expect(array_keys($violations))->toContain('DB_URL', 'DB_HOST', 'DB_PORT', 'DB_DATABASE', 'DB_USERNAME', 'DB_PASSWORD', 'DB_STRICT', 'DB_ENGINE')
        ->and(implode(' ', $violations))->not->toContain('private-db-');
});

it('requires a CA file and explicit server-certificate verification for a remote MySQL endpoint', function (): void {
    config(['database.connections.mysql.host' => 'private-db-config-marker.example.test']);

    [$status, $output] = runProductionDatabaseCheck();

    expect($status)->toBe(1)
        ->and($output)->toContain('MYSQL_ATTR_SSL_CA', 'MYSQL_ATTR_SSL_VERIFY_SERVER_CERT')
        ->not->toContain('private-db-config-marker');
});

it('rejects invalid remote TLS options without leaking CA paths or verification values', function (string $scenario, string $label): void {
    requireProductionDatabaseMysqlOptions();

    $ca = tempnam(sys_get_temp_dir(), 'sms-db-ca-');
    expect($ca)->toBeString();

    try {
        $options = [
            Mysql::ATTR_SSL_CA => $ca,
            Mysql::ATTR_SSL_VERIFY_SERVER_CERT => true,
        ];

        match ($scenario) {
            'missing CA' => $options[Mysql::ATTR_SSL_CA] = null,
            'relative CA' => $options[Mysql::ATTR_SSL_CA] = 'private-db-config-marker.pem',
            'missing CA file' => $options[Mysql::ATTR_SSL_CA] = $ca.'-private-db-config-marker',
            'directory CA' => $options[Mysql::ATTR_SSL_CA] = sys_get_temp_dir(),
            'array CA' => $options[Mysql::ATTR_SSL_CA] = ['private-db-config-marker'],
            'verification disabled' => $options[Mysql::ATTR_SSL_VERIFY_SERVER_CERT] = false,
            'verification missing' => $options[Mysql::ATTR_SSL_VERIFY_SERVER_CERT] = null,
            'verification string' => $options[Mysql::ATTR_SSL_VERIFY_SERVER_CERT] = 'true',
            'verification malformed' => $options[Mysql::ATTR_SSL_VERIFY_SERVER_CERT] = 'private-db-config-marker',
        };

        config([
            'database.connections.mysql.host' => 'db.example.test',
            'database.connections.mysql.options' => $options,
        ]);

        [$status, $output] = runProductionDatabaseCheck();

        expect($status)->toBe(1)
            ->and($output)->toContain($label)
            ->not->toContain('private-db-config-marker')
            ->not->toContain($ca);
    } finally {
        unlink($ca);
    }
})->with([
    'missing CA' => ['missing CA', 'MYSQL_ATTR_SSL_CA'],
    'relative CA' => ['relative CA', 'MYSQL_ATTR_SSL_CA'],
    'missing CA file' => ['missing CA file', 'MYSQL_ATTR_SSL_CA'],
    'directory CA' => ['directory CA', 'MYSQL_ATTR_SSL_CA'],
    'array CA' => ['array CA', 'MYSQL_ATTR_SSL_CA'],
    'verification disabled' => ['verification disabled', 'MYSQL_ATTR_SSL_VERIFY_SERVER_CERT'],
    'verification missing' => ['verification missing', 'MYSQL_ATTR_SSL_VERIFY_SERVER_CERT'],
    'verification string' => ['verification string', 'MYSQL_ATTR_SSL_VERIFY_SERVER_CERT'],
    'verification malformed' => ['verification malformed', 'MYSQL_ATTR_SSL_VERIFY_SERVER_CERT'],
]);

it('rejects PDO driver overrides permitting unsafe local-file loading or initialization commands', function (string $scenario): void {
    requireProductionDatabaseMysqlOptions();

    config(['database.connections.mysql.options' => match ($scenario) {
        'local infile' => [Mysql::ATTR_LOCAL_INFILE => true],
        'initialization command' => [Mysql::ATTR_INIT_COMMAND => "SET sql_mode = 'private-db-config-marker'"],
    }]);

    [$status, $output] = runProductionDatabaseCheck();

    expect($status)->toBe(1)
        ->and($output)->toContain('DB_OPTIONS')
        ->not->toContain('private-db-config-marker');
})->with(['local infile', 'initialization command']);

it('accepts valid loopback and explicit local socket production profiles without contacting MySQL', function (array $overrides): void {
    config($overrides);

    [$status, $output] = runProductionDatabaseCheck();

    expect($status)->toBe(0)
        ->and($output)->toContain('passed')
        ->not->toContain('synthetic-db-password-only!');
})->with([
    'default loopback profile' => [[]],
    'IPv6 loopback' => [['database.connections.mysql.host' => '::1']],
    'local hostname' => [['database.connections.mysql.host' => 'localhost']],
    'explicit local Unix socket' => [['database.connections.mysql.host' => 'localhost', 'database.connections.mysql.unix_socket' => '/var/run/mysqld/mysqld.sock']],
    'empty URL and integer port' => [['database.connections.mysql.url' => '', 'database.connections.mysql.port' => 3306]],
    'custom port and Unicode collation' => [['database.connections.mysql.port' => '65535', 'database.connections.mysql.collation' => 'utf8mb4_0900_ai_ci']],
    'explicit validated session connection' => [['session.connection' => 'mysql']],
    'password with special characters' => [['database.connections.mysql.password' => 'synthetic-db-password-only! $;#@=']],
    'secure PDO defaults explicitly supplied' => [['database.connections.mysql.options' => [PDO::ATTR_EMULATE_PREPARES => false, PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]]],
]);

it('accepts remote MySQL configuration with a readable CA path and verified-certificate option', function (): void {
    requireProductionDatabaseMysqlOptions();

    // This is a path-readability fixture only, not a trusted certificate or
    // a TLS handshake. The preflight must not contact the synthetic hostname.
    $ca = tempnam(sys_get_temp_dir(), 'sms-db-ca-');
    expect($ca)->toBeString();

    try {
        config([
            'database.connections.mysql.host' => 'db.example.test',
            'database.connections.mysql.options' => [
                Mysql::ATTR_SSL_CA => $ca,
                Mysql::ATTR_SSL_VERIFY_SERVER_CERT => true,
            ],
        ]);

        [$status, $output] = runProductionDatabaseCheck();

        expect($status)->toBe(0)
            ->and($output)->toContain('passed')
            ->not->toContain($ca)
            ->not->toContain('synthetic-db-password-only!');
    } finally {
        unlink($ca);
    }
});

it('preserves explicit unsafe TLS verification values through environment loading rather than filtering them out', function (string $value, mixed $expected): void {
    requireProductionDatabaseMysqlOptions();

    $ca = tempnam(sys_get_temp_dir(), 'sms-db-ca-');
    expect($ca)->toBeString();

    try {
        $process = new Process(
            [PHP_BINARY, '-r', 'require "vendor/autoload.php"; require "bootstrap/app.php"; echo json_encode(require "config/database.php", JSON_THROW_ON_ERROR);'],
            base_path(),
            [
                'DB_CONNECTION' => 'mysql',
                'MYSQL_ATTR_SSL_CA' => $ca,
                'MYSQL_ATTR_SSL_VERIFY_SERVER_CERT' => $value,
            ],
        );
        $process->mustRun();
        $resolved = json_decode($process->getOutput(), true, 512, JSON_THROW_ON_ERROR);
        $options = $resolved['connections']['mysql']['options'];

        expect($options)->toHaveKey(Mysql::ATTR_SSL_VERIFY_SERVER_CERT)
            ->and($options[Mysql::ATTR_SSL_VERIFY_SERVER_CERT])->toBe($expected)
            ->and($options[Mysql::ATTR_SSL_CA])->toBe($ca);

        config([
            'database.connections.mysql.host' => 'db.example.test',
            'database.connections.mysql.options' => $options,
        ]);

        [$status, $output] = runProductionDatabaseCheck();

        expect($status)->toBe($expected === true ? 0 : 1)
            ->and($output)->not->toContain($ca)
            ->not->toContain('private-db-config-marker');

        if ($expected !== true) {
            expect($output)->toContain('MYSQL_ATTR_SSL_VERIFY_SERVER_CERT');
        }
    } finally {
        unlink($ca);
    }
})->with([
    'disabled flag' => ['false', false],
    'explicit empty flag' => ['', ''],
    'ambiguous numeric flag' => ['0', '0'],
    'malformed flag' => ['private-db-config-marker', 'private-db-config-marker'],
    'enabled flag' => ['true', true],
]);

it('configures an explicit transactional MySQL migration engine by default', function (): void {
    $process = new Process(
        [PHP_BINARY, '-r', 'require "vendor/autoload.php"; require "bootstrap/app.php"; echo json_encode(require "config/database.php", JSON_THROW_ON_ERROR);'],
        base_path(),
        ['DB_CONNECTION' => 'mysql'],
    );

    $process->mustRun();
    $resolved = json_decode($process->getOutput(), true, 512, JSON_THROW_ON_ERROR);

    expect($resolved['connections']['mysql']['engine'])->toBe('InnoDB')
        ->and($resolved['connections']['mysql']['strict'])->toBeTrue();
});

it('preserves local and testing SQLite configuration without requiring production credentials', function (string $environment): void {
    config([
        'app.env' => $environment,
        'database.default' => 'sqlite',
        'database.connections.mysql.username' => 'root',
        'database.connections.mysql.password' => '',
    ]);

    [$status, $output] = runProductionDatabaseCheck([]);

    expect($status)->toBe(0)
        ->and($output)->toContain('skipped')
        ->and(config('database.default'))->toBe('sqlite');
})->with(['local', 'testing']);

it('rejects ambiguous network addresses and connection initialization overrides', function (string $setting, string $label, mixed $value): void {
    $key = 'database.connections.mysql.'.$setting;
    config([$key => $value]);

    [$status, $output] = runProductionDatabaseCheck();

    expect($status)->toBe(1)
        ->and($output)->toContain($label)
        ->not->toContain('private-db-edge-marker')
        ->and(config($key))->toBe($value);
})->with([
    'hexadecimal IPv4 alias' => ['host', 'DB_HOST', '0x7f000001'],
    'mixed numeric IPv4 alias' => ['host', 'DB_HOST', '0x7f.0.0.1'],
    'octal IPv4 alias' => ['host', 'DB_HOST', '0177.0.0.1'],
    'short IPv4 alias' => ['host', 'DB_HOST', '127.1'],
    'expanded IPv6 unspecified address' => ['host', 'DB_HOST', '0:0:0:0:0:0:0:0'],
    'mapped IPv4 unspecified address' => ['host', 'DB_HOST', '::ffff:0.0.0.0'],
    'IPv4 broadcast address' => ['host', 'DB_HOST', '255.255.255.255'],
    'mapped broadcast address' => ['host', 'DB_HOST', '::ffff:255.255.255.255'],
    'IPv4 multicast address' => ['host', 'DB_HOST', '224.0.0.1'],
    'mapped IPv4 multicast address' => ['host', 'DB_HOST', '::ffff:224.0.0.1'],
    'IPv6 multicast address' => ['host', 'DB_HOST', 'ff02::1'],
    'IPv6 zone identifier' => ['host', 'DB_HOST', 'fe80::1%private-db-edge-marker'],
    'oversized DNS label' => ['host', 'DB_HOST', str_repeat('a', 64).'.example.test'],
    'Windows drive as Unix socket' => ['unix_socket', 'DB_SOCKET', 'C:\\private-db-edge-marker.sock'],
    'mixed network path as Unix socket' => ['unix_socket', 'DB_SOCKET', '/\\private-db-edge-marker/socket'],
    'backslash within Unix socket' => ['unix_socket', 'DB_SOCKET', '/var/run/private-db-edge-marker\\socket'],
    'oversized Unix socket' => ['unix_socket', 'DB_SOCKET', '/'.str_repeat('s', 4096)],
    'oversized collation' => ['collation', 'DB_COLLATION', 'utf8mb4_'.str_repeat('c', 57)],
    'table prefix override' => ['prefix', 'DB_PREFIX', 'private-db-edge-marker'],
    'invalid null table prefix' => ['prefix', 'DB_PREFIX', null],
    'index naming override' => ['prefix_indexes', 'DB_PREFIX', false],
    'invalid null index naming' => ['prefix_indexes', 'DB_PREFIX', null],
    'timezone override' => ['timezone', 'DB_CONNECTION_OVERRIDES', 'private-db-edge-marker'],
    'transaction isolation override' => ['isolation_level', 'DB_CONNECTION_OVERRIDES', 'READ UNCOMMITTED'],
    'server version override' => ['version', 'DB_CONNECTION_OVERRIDES', 'private-db-edge-marker'],
]);

it('recognizes equivalent IPv6 loopback spellings without treating private network aliases as local', function (string $host, bool $local): void {
    config(['database.connections.mysql.host' => $host]);

    [$status, $output] = runProductionDatabaseCheck();

    expect($status)->toBe($local ? 0 : 1);

    if (! $local) {
        expect($output)->toContain('MYSQL_ATTR_SSL_CA', 'MYSQL_ATTR_SSL_VERIFY_SERVER_CERT');
    }

    expect($output)->not->toContain($host);
})->with([
    'expanded IPv6 loopback' => ['0:0:0:0:0:0:0:1', true],
    'compressed equivalent loopback' => ['0::1', true],
    'IPv4 private subnet' => ['192.168.1.10', false],
    'IPv6 unique local address' => ['fd00::1', false],
    'mapped IPv4 loopback is not a verified local form' => ['::ffff:127.0.0.1', false],
    'DNS alias is not assumed to resolve locally' => ['db.localhost', false],
]);

it('rejects insecure or incomplete TLS options even for a local host', function (string $scenario): void {
    requireProductionDatabaseMysqlOptions();

    $options = match ($scenario) {
        'explicit empty CA' => [Mysql::ATTR_SSL_CA => ''],
        'explicit null CA' => [Mysql::ATTR_SSL_CA => null],
        'explicit empty verification' => [Mysql::ATTR_SSL_VERIFY_SERVER_CERT => ''],
        'explicit null verification' => [Mysql::ATTR_SSL_VERIFY_SERVER_CERT => null],
        'disabled verification' => [Mysql::ATTR_SSL_VERIFY_SERVER_CERT => false],
        'verification without CA' => [Mysql::ATTR_SSL_VERIFY_SERVER_CERT => true],
        'CA with a mixed network separator' => [Mysql::ATTR_SSL_CA => '/\\private-db-edge-marker/ca.pem', Mysql::ATTR_SSL_VERIFY_SERVER_CERT => true],
    };

    config(['database.connections.mysql.options' => $options]);

    [$status, $output] = runProductionDatabaseCheck();

    expect($status)->toBe(1)
        ->and($output)->toContain('MYSQL_ATTR_SSL_CA')
        ->not->toContain('private-db-edge-marker');
})->with([
    'explicit empty CA',
    'explicit null CA',
    'explicit empty verification',
    'explicit null verification',
    'disabled verification',
    'verification without CA',
    'CA with a mixed network separator',
]);

it('rejects additional unsafe PDO option mutations without exposing them', function (array $options): void {
    config(['database.connections.mysql.options' => $options]);

    [$status, $output] = runProductionDatabaseCheck();

    expect($status)->toBe(1)
        ->and($output)->toContain('DB_OPTIONS')
        ->not->toContain('private-db-edge-marker');
})->with([
    'persistent connection override' => [[PDO::ATTR_PERSISTENT => true]],
    'warning-only error mode' => [[PDO::ATTR_ERRMODE => PDO::ERRMODE_WARNING]],
    'ambiguous native prepares flag' => [[PDO::ATTR_EMULATE_PREPARES => 'false']],
    'arbitrary option name' => [['private-db-edge-marker' => true]],
    'arbitrary option value' => [[999999 => 'private-db-edge-marker']],
]);

it('returns fixed diagnostics when filesystem restrictions prevent CA inspection', function (): void {
    requireProductionDatabaseMysqlOptions();

    $ca = tempnam(sys_get_temp_dir(), 'private-db-edge-marker-');
    expect($ca)->toBeString();

    try {
        $script = <<<'PHP'
        require 'vendor/autoload.php';
        $profile = Tests\Support\ProductionDatabaseFixture::configuration()['database.connections.mysql'];
        $profile['host'] = 'db.example.test';
        $profile['options'] = [
            Pdo\Mysql::ATTR_SSL_CA => $argv[1],
            Pdo\Mysql::ATTR_SSL_VERIFY_SERVER_CERT => true,
        ];
        $repository = new Illuminate\Config\Repository([
            'database' => ['default' => 'mysql', 'connections' => ['mysql' => $profile]],
            'session' => ['connection' => null],
        ]);
        $validator = new App\Services\ProductionDatabaseConfiguration($repository);
        ini_set('display_errors', 'stderr');
        error_reporting(E_ALL);
        if (ini_set('open_basedir', getcwd()) === false) {
            exit(2);
        }
        echo json_encode($validator->violations(), JSON_THROW_ON_ERROR);
        PHP;

        $process = new Process([PHP_BINARY, '-r', $script, $ca], base_path());
        $process->mustRun();

        $violations = json_decode($process->getOutput(), true, 512, JSON_THROW_ON_ERROR);

        expect(array_keys($violations))->toBe(['MYSQL_ATTR_SSL_CA'])
            ->and($process->getOutput())->not->toContain($ca)
            ->and($process->getErrorOutput())->toBe('');
    } finally {
        unlink($ca);
    }
});
