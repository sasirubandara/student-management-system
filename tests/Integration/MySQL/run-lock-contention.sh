#!/usr/bin/env bash
set -euo pipefail

if [[ "${CI:-}" != "true" ||
      "${RUN_MYSQL_SCHEDULING_INTEGRATION:-}" != "1" ||
      "$(uname -s)" != "Linux" ]]; then
    echo "Dedicated Linux CI environment required."
    exit 1
fi

runner="$(realpath "${RUNNER_TEMP:?}")"

if [[ ! -d "$runner" ]]; then
    echo "RUNNER_TEMP is invalid."
    exit 1
fi

# Reuse the project's database-isolation verification.
php tests/Integration/MySQL/verify-environment.php postmigration

test_dir="$(mktemp -d "${runner}/mysql-lock-test.XXXXXXXX")"

export MYSQL_LOCK_TEST_DIR="$test_dir"

holder_pid=""
contender_pid=""

cleanup() {
    for pid in "$holder_pid" "$contender_pid"; do
        if [[ -n "$pid" ]] && kill -0 "$pid" 2>/dev/null; then
            kill -TERM "$pid" 2>/dev/null || true
            sleep 0.1
            kill -KILL "$pid" 2>/dev/null || true
            wait "$pid" 2>/dev/null || true
        fi
    done

    rm -rf -- "$test_dir"
}

trap cleanup EXIT

wait_for_marker() {
    local marker="$1"
    local pid="$2"

    for ((attempt=0; attempt<150; attempt++)); do
        if [[ -f "${test_dir}/${marker}" ]]; then
            return 0
        fi

        if ! kill -0 "$pid" 2>/dev/null; then
            echo "Worker exited before checkpoint: ${marker}"
            return 1
        fi

        sleep 0.1
    done

    echo "Timed out waiting for checkpoint: ${marker}"
    return 1
}

php tests/Integration/MySQL/Fixtures/lock-worker.php \
    holder > "${test_dir}/holder.log" 2>&1 &

holder_pid=$!

wait_for_marker holder-acquired "$holder_pid"

php tests/Integration/MySQL/Fixtures/lock-worker.php \
    contender > "${test_dir}/contender.log" 2>&1 &

contender_pid=$!

wait_for_marker contention-confirmed "$contender_pid"

echo "PASS: Contender could not acquire the held lock."

holder_connection="$(cat "${test_dir}/holder-connection")"
contender_connection="$(cat "${test_dir}/contender-connection")"

if [[ "$holder_connection" == "$contender_connection" ]]; then
    echo "Expected two different MySQL connection IDs."
    exit 1
fi

echo "PASS: Workers use separate MySQL connections."

touch "${test_dir}/release-holder"

wait_for_marker holder-released "$holder_pid"
wait_for_marker contender-acquired "$contender_pid"

wait "$holder_pid"
holder_pid=""

wait "$contender_pid"
contender_pid=""

cat "${test_dir}/holder.log"
cat "${test_dir}/contender.log"

echo "PASS: Independent-process MySQL row-lock contention verified."