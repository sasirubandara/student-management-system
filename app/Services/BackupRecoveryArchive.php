<?php

namespace App\Services;

use App\Services\Documents\StudentDocumentPath;

/**
 * Versioned, authenticated, uncompressed framed recovery format. Archive
 * paths are data only: extraction writes exclusively to fixed flat names.
 */
class BackupRecoveryArchive
{
    private const MAGIC = "SMSBACKUP\x01";

    private const CHUNK = 65536;

    private const MAX_ENTRIES = 129;

    public function write(string $output, string $id, array $paths, array $metadata, #[\SensitiveParameter] string $key, int $maximum, int $deadline): array
    {
        $this->require(count($paths) === count($metadata) && count($paths) <= self::MAX_ENTRIES);
        $entries = [];
        $total = 0;

        foreach ($paths as $index => $path) {
            $size = $this->stat($path)['size'];
            $this->require($size >= 1 && $size <= $maximum - $total);
            $total += $size;
            $entries[] = [...$metadata[$index], 'size' => $size, 'sha256' => $this->digest($path, $size, $deadline)];
        }

        $entries = $this->validateManifest(['version' => 1, 'id' => $id, 'entries' => $entries], $id, $maximum);
        $manifest = json_encode(['version' => 1, 'id' => $id, 'entries' => $entries], JSON_THROW_ON_ERROR);
        $this->require(strlen($manifest) <= self::CHUNK);
        [$state, $header] = sodium_crypto_secretstream_xchacha20poly1305_init_push($key);
        $stream = $this->reserve($output);

        try {
            $this->writeBytes($stream, self::MAGIC.$header);
            $this->push($stream, $state, $manifest, SODIUM_CRYPTO_SECRETSTREAM_XCHACHA20POLY1305_TAG_MESSAGE);

            foreach ($entries as $index => $entry) {
                $hash = $this->consume($paths[$index], $entry['size'], $deadline, function (string $bytes) use ($stream, &$state): void {
                    $this->push($stream, $state, $bytes, SODIUM_CRYPTO_SECRETSTREAM_XCHACHA20POLY1305_TAG_MESSAGE);
                });
                $this->require(hash_equals($entry['sha256'], $hash));
            }

            $this->push($stream, $state, '', SODIUM_CRYPTO_SECRETSTREAM_XCHACHA20POLY1305_TAG_FINAL);
            $this->require(@fflush($stream) && @fsync($stream));
        } finally {
            fclose($stream);
            sodium_memzero($state);
        }

        return $entries;
    }

    public function read(string $input, ?string $stage, string $id, #[\SensitiveParameter] string $key, int $maximum, int $deadline): array
    {
        $before = $this->stat($input);
        // Account for framing, per-entry final short frames, and manifest.
        $this->require($before['size'] <= $maximum + (int) ceil($maximum / self::CHUNK) * 21 + 100000);
        $stream = @fopen($input, 'rb');
        $this->require(is_resource($stream));
        $state = null;

        try {
            $this->require($this->identity(@fstat($stream)) === $before);
            $this->require($this->readBytes($stream, strlen(self::MAGIC)) === self::MAGIC);
            $header = $this->readBytes($stream, SODIUM_CRYPTO_SECRETSTREAM_XCHACHA20POLY1305_HEADERBYTES);
            $state = sodium_crypto_secretstream_xchacha20poly1305_init_pull($header, $key);
            $manifest = $this->pull($stream, $state, SODIUM_CRYPTO_SECRETSTREAM_XCHACHA20POLY1305_TAG_MESSAGE);
            $decoded = json_decode($manifest, true, 16, JSON_THROW_ON_ERROR);
            $entries = $this->validateManifest($decoded, $id, $maximum);

            foreach ($entries as $index => $entry) {
                $remaining = $entry['size'];
                $hash = hash_init('sha256');
                $destination = $stage === null ? null : $this->reserve($stage.'/'.($index === 0 ? 'database.sqlite' : 'document-'.$index));

                try {
                    while ($remaining > 0) {
                        $this->checkTime($deadline);
                        $bytes = $this->pull($stream, $state, SODIUM_CRYPTO_SECRETSTREAM_XCHACHA20POLY1305_TAG_MESSAGE);
                        $this->require(strlen($bytes) === min(self::CHUNK, $remaining));
                        hash_update($hash, $bytes);

                        if ($destination !== null) {
                            $this->writeBytes($destination, $bytes);
                        }

                        $remaining -= strlen($bytes);
                    }

                    $this->require(hash_equals($entry['sha256'], hash_final($hash)));

                    if ($destination !== null) {
                        $this->require(@fflush($destination));
                    }
                } finally {
                    if ($destination !== null) {
                        fclose($destination);
                    }
                }
            }

            $this->require($this->pull($stream, $state, SODIUM_CRYPTO_SECRETSTREAM_XCHACHA20POLY1305_TAG_FINAL) === '');
            $this->require(@fread($stream, 1) === '' && feof($stream));
            $this->require($this->identity(@fstat($stream)) === $before && $this->stat($input) === $before);

            return $entries;
        } finally {
            fclose($stream);

            if (is_string($state)) {
                sodium_memzero($state);
            }
        }
    }

    public function digest(string $path, int $maximum, int $deadline): string
    {
        $size = $this->stat($path)['size'];
        $this->require($size >= 1 && $size <= $maximum);

        return $this->consume($path, $size, $deadline, static function (): void {});
    }

    private function consume(string $path, int $size, int $deadline, callable $consumer): string
    {
        $before = $this->stat($path);
        $this->require($before['size'] === $size);
        $stream = @fopen($path, 'rb');
        $this->require(is_resource($stream));

        try {
            $this->require($this->identity(@fstat($stream)) === $before);
            $remaining = $size;
            $hash = hash_init('sha256');

            while ($remaining > 0) {
                $this->checkTime($deadline);
                $bytes = $this->readBytes($stream, min(self::CHUNK, $remaining));
                hash_update($hash, $bytes);
                $consumer($bytes);
                $remaining -= strlen($bytes);
            }

            $this->require(@fread($stream, 1) === '' && feof($stream));
            $this->require($this->identity(@fstat($stream)) === $before && $this->stat($path) === $before);

            return hash_final($hash);
        } finally {
            fclose($stream);
        }
    }

    private function validateManifest(mixed $manifest, string $id, int $maximum): array
    {
        $this->require(is_array($manifest) && array_keys($manifest) === ['version', 'id', 'entries']
            && $manifest['version'] === 1 && $manifest['id'] === $id
            && preg_match('/\A[0-9a-f]{32}\z/', $id) === 1
            && is_array($manifest['entries']) && array_is_list($manifest['entries'])
            && count($manifest['entries']) >= 1 && count($manifest['entries']) <= self::MAX_ENTRIES);
        $total = 0;
        $seen = [];

        foreach ($manifest['entries'] as $index => $entry) {
            $this->require(is_array($entry) && array_keys($entry) === ['kind', 'path', 'student_id', 'size', 'sha256']
                && is_int($entry['size']) && $entry['size'] >= 1 && $entry['size'] <= $maximum - $total
                && is_string($entry['sha256']) && preg_match('/\A[0-9a-f]{64}\z/', $entry['sha256']) === 1);
            $total += $entry['size'];

            if ($index === 0) {
                $this->require($entry['kind'] === 'database' && $entry['path'] === '' && $entry['student_id'] === 0);

                continue;
            }

            $this->require($entry['kind'] === 'document' && is_int($entry['student_id']) && $entry['student_id'] > 0
                && is_string($entry['path']) && strlen($entry['path']) <= 200
                && StudentDocumentPath::isValid($entry['student_id'], $entry['path'])
                && ! isset($seen[$entry['path']]) && $entry['size'] <= 5242880);
            $seen[$entry['path']] = true;
        }

        return $manifest['entries'];
    }

    private function push($stream, string &$state, string $bytes, int $tag): void
    {
        $ciphertext = sodium_crypto_secretstream_xchacha20poly1305_push($state, $bytes, self::MAGIC, $tag);
        $this->writeBytes($stream, pack('N', strlen($ciphertext)).$ciphertext);
    }

    private function pull($stream, string &$state, int $tag): string
    {
        $length = unpack('N', $this->readBytes($stream, 4))[1];
        $overhead = SODIUM_CRYPTO_SECRETSTREAM_XCHACHA20POLY1305_ABYTES;
        $this->require($length >= $overhead && $length <= self::CHUNK + $overhead);
        $result = sodium_crypto_secretstream_xchacha20poly1305_pull($state, $this->readBytes($stream, $length), self::MAGIC);
        $this->require(is_array($result) && $result[1] === $tag);

        return $result[0];
    }

    private function reserve(string $path)
    {
        $mask = umask(0077);

        try {
            $stream = @fopen($path, 'x+b');
        } finally {
            umask($mask);
        }

        $this->require(is_resource($stream));
        $this->require($this->stat($path) === $this->identity(@fstat($stream)));

        return $stream;
    }

    private function readBytes($stream, int $length): string
    {
        $bytes = '';

        while (strlen($bytes) < $length) {
            $part = @fread($stream, $length - strlen($bytes));
            $this->require(is_string($part) && $part !== '');
            $bytes .= $part;
        }

        return $bytes;
    }

    private function writeBytes($stream, string $bytes): void
    {
        $this->require(@fwrite($stream, $bytes) === strlen($bytes));
    }

    private function stat(string $path): array
    {
        clearstatcache(true, $path);
        $stat = @lstat($path);
        $this->require(is_array($stat) && ($stat['mode'] & 0177777) === 0100600
            && $stat['uid'] === posix_geteuid() && $stat['nlink'] === 1 && @realpath($path) === $path);

        return $this->identity($stat);
    }

    private function identity(array|false $stat): array
    {
        $this->require(is_array($stat));

        return array_intersect_key($stat, array_flip(['dev', 'ino', 'mode', 'uid', 'nlink', 'size', 'mtime', 'ctime']));
    }

    private function checkTime(int $deadline): void
    {
        $this->require(hrtime(true) < $deadline);
    }

    private function require(bool $condition): void
    {
        if (! $condition) {
            throw new BackupCaptureException('Recovery artifact verification failed.');
        }
    }
}
