#!/usr/bin/env bash

set -euo pipefail

if [[ "${RUN_REPORT_EXPORT_INTEGRATION:-}" != "1" ]]; then
    echo "Integration environment not explicitly enabled."
    exit 1
fi

if [[ "${CI:-}" != "true" ]]; then
    echo "This setup script is restricted to CI."
    exit 1
fi

if [[ "$(uname -s)" != "Linux" ]]; then
    echo "Linux environment required."
    exit 1
fi

if [[ -z "${RUNNER_TEMP:-}" ]]; then
    echo "GitHub Actions temporary directory is required."
    exit 1
fi

if [[ -z "${GITHUB_ENV:-}" || ! -f "${GITHUB_ENV:-}" ]]; then
    echo "GitHub Actions environment file is unavailable."
    exit 1
fi

TEMP_ROOT="$(mktemp -d "${RUNNER_TEMP}/report-export-worker.XXXXXX")"

mkdir -p "${TEMP_ROOT}/storage/app/private"
mkdir -p "${TEMP_ROOT}/storage/framework/cache/data"
mkdir -p "${TEMP_ROOT}/storage/framework/sessions"
mkdir -p "${TEMP_ROOT}/storage/framework/views"
mkdir -p "${TEMP_ROOT}/storage/logs"

touch "${TEMP_ROOT}/database.sqlite"

echo "Isolated integration directory created."

export APP_ENV=testing
export APP_DEBUG=false

export DB_CONNECTION=sqlite
export DB_DATABASE="${TEMP_ROOT}/database.sqlite"
export DB_URL=""

export QUEUE_CONNECTION=database
export DB_QUEUE_CONNECTION=sqlite
export DB_QUEUE_TABLE=jobs
export DB_QUEUE_RETRY_AFTER=90
export QUEUE_FAILED_DRIVER=database-uuids

export CACHE_STORE=array
export SESSION_DRIVER=array
export MAIL_MAILER=array

export REPORT_EXPORT_PDF_RENDERER=dompdf
export REPORT_EXPORT_INTEGRATION_ROOT="${TEMP_ROOT}"
export LARAVEL_STORAGE_PATH="${TEMP_ROOT}/storage"

# Every subsequent process must use these same settings.
ENV_FILE="${TEMP_ROOT}/integration.env"

{
    printf 'APP_ENV=%q\n' "$APP_ENV"
    printf 'APP_DEBUG=%q\n' "$APP_DEBUG"
    printf 'DB_CONNECTION=%q\n' "$DB_CONNECTION"
    printf 'DB_DATABASE=%q\n' "$DB_DATABASE"
    printf 'DB_URL=%q\n' "$DB_URL"
    printf 'QUEUE_CONNECTION=%q\n' "$QUEUE_CONNECTION"
    printf 'DB_QUEUE_CONNECTION=%q\n' "$DB_QUEUE_CONNECTION"
    printf 'DB_QUEUE_TABLE=%q\n' "$DB_QUEUE_TABLE"
    printf 'DB_QUEUE_RETRY_AFTER=%q\n' "$DB_QUEUE_RETRY_AFTER"
    printf 'QUEUE_FAILED_DRIVER=%q\n' "$QUEUE_FAILED_DRIVER"
    printf 'CACHE_STORE=%q\n' "$CACHE_STORE"
    printf 'SESSION_DRIVER=%q\n' "$SESSION_DRIVER"
    printf 'MAIL_MAILER=%q\n' "$MAIL_MAILER"
    printf 'REPORT_EXPORT_PDF_RENDERER=%q\n' "$REPORT_EXPORT_PDF_RENDERER"
    printf 'REPORT_EXPORT_INTEGRATION_ROOT=%q\n' "$REPORT_EXPORT_INTEGRATION_ROOT"
    printf 'LARAVEL_STORAGE_PATH=%q\n' "$LARAVEL_STORAGE_PATH"
} > "$ENV_FILE"

chmod 600 "$ENV_FILE"

# GitHub Actions exposes these non-secret settings to subsequent steps.
{
    echo "RUN_REPORT_EXPORT_INTEGRATION=1"
    echo "REPORT_EXPORT_INTEGRATION_ROOT=${TEMP_ROOT}"
    echo "LARAVEL_STORAGE_PATH=${LARAVEL_STORAGE_PATH}"
    echo "DB_CONNECTION=sqlite"
    echo "DB_DATABASE=${DB_DATABASE}"
    echo "DB_URL="
    echo "QUEUE_CONNECTION=database"
    echo "DB_QUEUE_CONNECTION=sqlite"
    echo "DB_QUEUE_TABLE=jobs"
    echo "DB_QUEUE_RETRY_AFTER=90"
    echo "QUEUE_FAILED_DRIVER=database-uuids"
    echo "CACHE_STORE=array"
    echo "SESSION_DRIVER=array"
    echo "MAIL_MAILER=array"
    echo "REPORT_EXPORT_PDF_RENDERER=dompdf"
} >> "$GITHUB_ENV"

# Refuse to proceed if the environment is not isolated.
php -r '
require "vendor/autoload.php";

$app = require "bootstrap/app.php";

$app->make(
    Illuminate\Contracts\Console\Kernel::class
)->bootstrap();

$root = getenv("REPORT_EXPORT_INTEGRATION_ROOT");

$expectedDatabase = realpath(
    $root."/database.sqlite"
);

$actualDatabase = realpath(
    config("database.connections.sqlite.database")
);

$expectedStorage = realpath(
    $root."/storage/app/private"
);

$actualStorage = realpath(
    config("filesystems.disks.local.root")
);

$valid = config("app.env") === "testing"
    && $expectedDatabase !== false
    && $actualDatabase === $expectedDatabase
    && $expectedStorage !== false
    && $actualStorage === $expectedStorage
    && config("database.default") === "sqlite"
    && config("queue.default") === "database"
    && config("queue.connections.database.driver") === "database"
    && config("queue.connections.database.table") === "jobs"
    && config("queue.connections.database.retry_after") === 90;

if (! $valid) {
    fwrite(
        STDERR,
        "Unsafe integration configuration. Aborting.\n"
    );

    exit(1);
}

echo "Integration database, queue, and storage verified.\n";
'

php artisan migrate --force --no-interaction

echo "Database migrations completed successfully."
echo "Temporary integration configuration prepared."