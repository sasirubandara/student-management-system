<?php

namespace App\Services;

use Illuminate\Contracts\Config\Repository;
use PDO;
use Pdo\Mysql;

class ProductionDatabaseConfiguration
{
    public function __construct(private readonly Repository $config) {}

    /**
     * Validate resolved settings only; never resolve a connection or disclose its values.
     *
     * @return array<string, string>
     */
    public function violations(): array
    {
        $violations = [];

        if (! in_array($this->config->get('session.connection'), [null, 'mysql'], true)) {
            $violations['SESSION_CONNECTION'] = 'Use the validated default MySQL connection for database sessions.';
        }

        $connection = $this->config->get('database.connections.mysql');

        if ($this->config->get('database.default') !== 'mysql' || ! is_array($connection)) {
            $violations['DB_CONNECTION'] = 'Configure MySQL as the production default database connection.';

            return $violations;
        }

        $host = $connection['host'] ?? null;
        $socket = $connection['unix_socket'] ?? null;
        $local = $this->localHost($host);
        $database = $connection['database'] ?? null;
        $username = $connection['username'] ?? null;
        $password = $connection['password'] ?? null;
        $collation = $connection['collation'] ?? null;

        if (($connection['driver'] ?? null) !== 'mysql') {
            $violations['DB_DRIVER'] = 'Use the MySQL driver for the production connection.';
        }

        if (! in_array($connection['url'] ?? null, [null, ''], true)) {
            $violations['DB_URL'] = 'Remove the connection URL and configure individual database settings.';
        }

        if (! $this->validHost($host)) {
            $violations['DB_HOST'] = 'Configure a literal database hostname or IP address.';
        }

        if (! $this->validPort($connection['port'] ?? null)) {
            $violations['DB_PORT'] = 'Configure a canonical TCP port between 1 and 65535.';
        }

        if (! is_string($database) || ! preg_match('/\A[a-zA-Z0-9_-]{1,64}\z/', $database)
            || in_array(strtolower($database), ['mysql', 'information_schema', 'performance_schema', 'sys'], true)) {
            $violations['DB_DATABASE'] = 'Configure a dedicated application database with a valid name.';
        }

        if (! is_string($username) || ! preg_match('/\A[a-zA-Z0-9_][a-zA-Z0-9_.-]{0,31}\z/', $username)
            || strtolower($username) === 'root' || str_starts_with(strtolower($username), 'mysql.')) {
            $violations['DB_USERNAME'] = 'Configure a dedicated non-administrative application account.';
        }

        if (! is_string($password) || trim($password) === '' || str_contains($password, "\0")) {
            $violations['DB_PASSWORD'] = 'Supply a nonblank database password without null bytes.';
        }

        if ($socket !== null && $socket !== '' && (! $local || ! $this->unixSocketPath($socket))) {
            $violations['DB_SOCKET'] = 'Use an absolute Unix socket path only with a local database host.';
        }

        if (($connection['charset'] ?? null) !== 'utf8mb4') {
            $violations['DB_CHARSET'] = 'Use the utf8mb4 database character set.';
        }

        if (! is_string($collation) || ! preg_match('/\Autf8mb4_[a-z0-9_]{1,56}\z/', $collation)) {
            $violations['DB_COLLATION'] = 'Use a compatible utf8mb4 database collation.';
        }

        if (($connection['strict'] ?? null) !== true) {
            $violations['DB_STRICT'] = 'Enable strict MySQL SQL modes.';
        }

        if (($connection['engine'] ?? null) !== 'InnoDB') {
            $violations['DB_ENGINE'] = 'Set InnoDB as the transactional migration engine.';
        }

        if (array_key_exists('modes', $connection)) {
            $violations['DB_SQL_MODES'] = 'Remove custom SQL mode overrides.';
        }

        if (array_key_exists('read', $connection) || array_key_exists('write', $connection)) {
            $violations['DB_READ_WRITE'] = 'Remove unvalidated read and write connection overrides.';
        }

        if ((array_key_exists('prefix', $connection) && $connection['prefix'] !== '')
            || (array_key_exists('prefix_indexes', $connection) && $connection['prefix_indexes'] !== true)) {
            $violations['DB_PREFIX'] = 'Keep the application database table and index naming defaults.';
        }

        if (array_intersect(['timezone', 'isolation_level', 'version'], array_keys($connection)) !== []) {
            $violations['DB_CONNECTION_OVERRIDES'] = 'Remove custom database connection initialization and version overrides.';
        }

        return [...$violations, ...$this->optionViolations($connection['options'] ?? null, ! $local)];
    }

    private function validHost(mixed $host): bool
    {
        if (! is_string($host) || $host === '' || strlen($host) > 253) {
            return false;
        }

        if (filter_var($host, FILTER_VALIDATE_IP) !== false) {
            $address = inet_pton($host);

            if ($address === false) {
                return false;
            }

            // Reject unspecified, broadcast and multicast addresses, including
            // IPv4-mapped IPv6 forms of those addresses.
            if (strlen($address) === 16 && str_starts_with($address, str_repeat("\0", 10)."\xff\xff")) {
                $address = substr($address, 12);
            }

            if (strlen($address) === 4) {
                return $address !== str_repeat("\0", 4)
                    && $address !== str_repeat("\xff", 4)
                    && (ord($address[0]) < 224 || ord($address[0]) > 239);
            }

            return $address !== str_repeat("\0", 16) && ord($address[0]) !== 255;
        }

        // Reject alternate numeric IP notation rather than delegating its
        // interpretation to the platform resolver.
        return ! preg_match('/\A(?:0x[0-9a-f]+|[0-9]+)(?:\.(?:0x[0-9a-f]+|[0-9]+))*\z/i', $host)
            && preg_match('/\A[a-zA-Z0-9](?:[a-zA-Z0-9-]{0,61}[a-zA-Z0-9])?(?:\.[a-zA-Z0-9](?:[a-zA-Z0-9-]{0,61}[a-zA-Z0-9])?)*\z/', $host) === 1;
    }

    private function localHost(mixed $host): bool
    {
        if (! is_string($host)) {
            return false;
        }

        if (in_array($host, ['localhost', '127.0.0.1'], true)) {
            return true;
        }

        // Recognize equivalent IPv6 loopback spellings without trusting
        // DNS aliases or treating other private addresses as local.
        return filter_var($host, FILTER_VALIDATE_IP, FILTER_FLAG_IPV6) !== false
            && inet_pton($host) === inet_pton('::1');
    }

    private function validPort(mixed $port): bool
    {
        if (is_string($port) && preg_match('/\A[1-9][0-9]{0,4}\z/', $port)) {
            $port = (int) $port;
        }

        return is_int($port) && $port >= 1 && $port <= 65535;
    }

    private function absolutePath(mixed $path): bool
    {
        return is_string($path) && $path !== '' && strlen($path) <= 4096
            && ! preg_match('/[\x00-\x1f\x7f;]/', $path)
            && ! preg_match('~\A[/\\\\]{2}~', $path)
            && (str_starts_with($path, '/') || preg_match('~\A[a-zA-Z]:[/\\\\]~', $path) === 1);
    }

    private function unixSocketPath(mixed $path): bool
    {
        return $this->absolutePath($path) && str_starts_with($path, '/')
            && ! str_contains($path, '\\');
    }

    private function readableCaFile(mixed $path): bool
    {
        // PHP filesystem warnings (e.g. open_basedir) may include the entire
        // confidential path. Return a fixed configuration violation instead.
        return $this->absolutePath($path) && @is_file($path) && @is_readable($path);
    }

    /**
     * @return array<string, string>
     */
    private function optionViolations(mixed $options, bool $remote): array
    {
        $violations = [];
        $safeOptions = [
            PDO::ATTR_EMULATE_PREPARES => false,
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
        ];

        // The PDO MySQL constants are only available with the extension loaded.
        $mysqlAvailable = class_exists(Mysql::class);

        if ($mysqlAvailable) {
            $safeOptions[Mysql::ATTR_LOCAL_INFILE] = false;
        }

        if (! is_array($options)) {
            $violations['DB_OPTIONS'] = 'Configure only approved secure PDO options.';
            $options = [];
        }

        foreach ($options as $key => $value) {
            if ($mysqlAvailable && in_array($key, [Mysql::ATTR_SSL_CA, Mysql::ATTR_SSL_VERIFY_SERVER_CERT], true)) {
                continue;
            }

            if (! array_key_exists($key, $safeOptions) || $safeOptions[$key] !== $value) {
                $violations['DB_OPTIONS'] = 'Configure only approved secure PDO options.';
            }
        }

        $ca = $mysqlAvailable ? ($options[Mysql::ATTR_SSL_CA] ?? null) : null;
        $verify = $mysqlAvailable ? ($options[Mysql::ATTR_SSL_VERIFY_SERVER_CERT] ?? null) : null;
        $tlsConfigured = $mysqlAvailable && (array_key_exists(Mysql::ATTR_SSL_CA, $options)
            || array_key_exists(Mysql::ATTR_SSL_VERIFY_SERVER_CERT, $options));

        if ($remote || $tlsConfigured) {
            if (! $this->readableCaFile($ca)) {
                $violations['MYSQL_ATTR_SSL_CA'] = 'Configure an absolute readable CA certificate file for MySQL TLS.';
            }

            if ($verify !== true) {
                $violations['MYSQL_ATTR_SSL_VERIFY_SERVER_CERT'] = 'Enable explicit MySQL server certificate verification.';
            }
        }

        return $violations;
    }
}
