#!/usr/bin/env bash
set -euo pipefail

if [[ "${CI:-}" != "true" ||
      "${RUN_MYSQL_SCHEDULING_INTEGRATION:-}" != "1" ||
      "$(uname -s)" != "Linux" ]]; then
    echo "Dedicated Linux CI environment required."
    exit 1
fi

php tests/Integration/MySQL/verify-environment.php postmigration

runner="$(realpath "${RUNNER_TEMP:?}")"
test_dir="$(mktemp -d "${runner}/mysql-timetable.XXXXXXXX")"

export MYSQL_LOCK_TEST_DIR="$test_dir"

holder_pid=""
worker_a_pid=""
worker_b_pid=""

cleanup() {
    local exit_code=$?

    if (( exit_code != 0 )); then
        echo "::error::Timetable concurrency test failed."

        for name in holder worker-a worker-b; do
            log_file="${test_dir}/${name}.log"

            if [[ -f "$log_file" ]]; then
                echo "===== ${name} output ====="
                cat "$log_file"
            fi
        done
    fi

    for pid in "$worker_a_pid" "$worker_b_pid" "$holder_pid"; do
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
    local name="$1"
    local pid="$2"

    for ((attempt=0; attempt<150; attempt++)); do
        if [[ -f "${test_dir}/${name}" ]]; then
            return 0
        fi

        if ! kill -0 "$pid" 2>/dev/null; then
            echo "Process exited before checkpoint: ${name}"
            return 1
        fi

        sleep 0.1
    done

    echo "Timed out waiting for checkpoint: ${name}"
    return 1
}

php tests/Integration/MySQL/timetable-concurrency.php seed

# Existing fixture holds the same timetable lock used by
# TimetableSchedulingService.
php tests/Integration/MySQL/Fixtures/lock-worker.php \
    holder > "${test_dir}/holder.log" 2>&1 &

holder_pid=$!

wait_for_marker holder-acquired "$holder_pid"

php tests/Integration/MySQL/timetable-concurrency.php \
    worker a > "${test_dir}/worker-a.log" 2>&1 &

worker_a_pid=$!

php tests/Integration/MySQL/timetable-concurrency.php \
    worker b > "${test_dir}/worker-b.log" 2>&1 &

worker_b_pid=$!

wait_for_marker timetable-a-ready "$worker_a_pid"
wait_for_marker timetable-b-ready "$worker_b_pid"

holder_connection="$(cat "${test_dir}/holder-connection")"
connection_a="$(cat "${test_dir}/timetable-a-connection")"
connection_b="$(cat "${test_dir}/timetable-b-connection")"

if [[ ! "$holder_connection" =~ ^[0-9]+$ ||
      ! "$connection_a" =~ ^[0-9]+$ ||
      ! "$connection_b" =~ ^[0-9]+$ ]]; then
    echo "Invalid MySQL connection ID."
    exit 1
fi

if [[ "$connection_a" == "$connection_b" ||
      "$connection_a" == "$holder_connection" ||
      "$connection_b" == "$holder_connection" ]]; then
    echo "Expected three independent MySQL connections."
    exit 1
fi

echo "PASS: Independent timetable database connections verified."

# Release both workers from their start barrier.
touch "${test_dir}/start-timetable-workers"

wait_for_marker timetable-a-attempting "$worker_a_pid"
wait_for_marker timetable-b-attempting "$worker_b_pid"

# The shared timetable row is still locked by the holder.
# Neither scheduling transaction should have committed.
sleep 0.5

if [[ -f "${test_dir}/timetable-a-result" ||
      -f "${test_dir}/timetable-b-result" ]]; then
    echo "A scheduling worker finished while the lock was held."
    exit 1
fi

echo "PASS: Both scheduling workers reached the contention window."

touch "${test_dir}/release-holder"

wait_for_marker holder-released "$holder_pid"
wait_for_marker timetable-a-result "$worker_a_pid"
wait_for_marker timetable-b-result "$worker_b_pid"

wait "$holder_pid"
holder_pid=""

wait "$worker_a_pid"
worker_a_pid=""

wait "$worker_b_pid"
worker_b_pid=""

cat "${test_dir}/holder.log"
cat "${test_dir}/worker-a.log"
cat "${test_dir}/worker-b.log"

php tests/Integration/MySQL/timetable-concurrency.php verify

echo "PASS: Concurrent timetable scheduling verified."