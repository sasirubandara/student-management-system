<?php

// Internal child process for isolated test snapshots; not a web or Artisan
// entry point. The parent opens a private stage and enforces the deadline.
if (PHP_SAPI !== 'cli' || getenv('SMS_ISOLATED_SQLITE_CAPTURE') !== '1' || $argc !== 4) {
    exit(1);
}

umask(0077);

try {
    [, $sourcePath, $destinationPath, $maximum] = $argv;

    if (! preg_match('/\A[1-9][0-9]{0,11}\z/', $maximum)
        || realpath($sourcePath) !== $sourcePath || realpath($destinationPath) !== $destinationPath
        || $sourcePath === $destinationPath || basename($destinationPath) !== 'snapshot.sqlite'
        || ! preg_match('/\Acapture-[0-9a-f]{32}\z/', basename(dirname($destinationPath)))) {
        exit(1);
    }

    $limit = (int) $maximum;
    $sourceStat = lstat($sourcePath);
    $destinationStat = lstat($destinationPath);

    if (! is_array($sourceStat) || ! is_array($destinationStat)
        || ($sourceStat['mode'] & 0170000) !== 0100000 || $sourceStat['nlink'] !== 1
        || ($destinationStat['mode'] & 0177777) !== 0100600 || $destinationStat['nlink'] !== 1
        || $destinationStat['size'] !== 0 || $sourceStat['size'] > $limit) {
        exit(1);
    }

    $source = new SQLite3($sourcePath, SQLITE3_OPEN_READONLY);
    $source->enableExceptions(true);
    $source->busyTimeout(1000);

    try {
        $pages = $source->querySingle('PRAGMA page_count');
        $pageSize = $source->querySingle('PRAGMA page_size');

        if (! is_int($pages) || ! is_int($pageSize) || $pageSize < 1 || $pages < 1
            || $pages > intdiv($limit, $pageSize)) {
            exit(1);
        }

        $destination = new SQLite3($destinationPath, SQLITE3_OPEN_READWRITE);
        $destination->enableExceptions(true);
        $destination->busyTimeout(1000);

        try {
            // The online backup API copies committed database contents,
            // including committed WAL pages rather than only the main file.
            if (! $source->backup($destination)
                || $destination->querySingle('PRAGMA integrity_check') !== 'ok') {
                exit(1);
            }

            $foreignKeys = $destination->query('PRAGMA foreign_key_check');

            if ($foreignKeys === false || $foreignKeys->fetchArray(SQLITE3_NUM) !== false) {
                exit(1);
            }

            $foreignKeys->finalize();
        } finally {
            $destination->close();
        }
    } finally {
        $source->close();
    }

    clearstatcache(true, $destinationPath);
    $size = filesize($destinationPath);

    exit(is_int($size) && $size > 0 && $size <= $limit ? 0 : 1);
} catch (Throwable) {
    exit(1);
}
