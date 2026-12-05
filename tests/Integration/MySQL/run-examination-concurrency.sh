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
test_dir="$(mktemp -d "${runner}/mysql-examination.XXXXXXXX")"

export MYSQL_LOCK_TEST_DIR="$test_dir"

holder_pid=""
worker_a_pid=""
worker_b_pid=""

cleanup() {
    local exit_code=$?

    if (( exit_code != 0 )); then
        echo "::error::Examination concurrency test failed."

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
            echo "Process exited before checkpoint: $name"
            return 1
        fi

        sleep 0.1
    done

    echo "Timed out waiting for checkpoint: $name"
    return 1
}

php tests/Integration/MySQL/examination-concurrency.php seed

# Hold the shared timetable row while workers enter
# ExaminationSchedulingService.
php tests/Integration/MySQL/Fixtures/lock-worker.php \
    holder > "${test_dir}/holder.log" 2>&1 &

holder_pid=$!

wait_for_marker holder-acquired "$holder_pid"

php tests/Integration/MySQL/examination-concurrency.php \
    worker a > "${test_dir}/worker-a.log" 2>&1 &

worker_a_pid=$!

php tests/Integration/MySQL/examination-concurrency.php \
    worker b > "${test_dir}/worker-b.log" 2>&1 &

worker_b_pid=$!

wait_for_marker examination-a-ready "$worker_a_pid"
wait_for_marker examination-b-ready "$worker_b_pid"

connection_a="$(cat "${test_dir}/examination-a-connection")"
connection_b="$(cat "${test_dir}/examination-b-connection")"

if [[ "$connection_a" == "$connection_b" ]]; then
    echo "Workers unexpectedly share a MySQL connection ID."
    exit 1
fi

echo "PASS: Independent examination database connections verified."

touch "${test_dir}/start-examination-workers"

wait_for_marker examination-a-attempting "$worker_a_pid"
wait_for_marker examination-b-attempting "$worker_b_pid"

sleep 0.5

if [[ -f "${test_dir}/examination-a-result" ||
      -f "${test_dir}/examination-b-result" ]]; then
    echo "An examination completed while scheduling lock was held."
    exit 1
fi

echo "PASS: No examination completed during held-lock window."

touch "${test_dir}/release-holder"

wait_for_marker holder-released "$holder_pid"
wait_for_marker examination-a-result "$worker_a_pid"
wait_for_marker examination-b-result "$worker_b_pid"

wait "$holder_pid"
holder_pid=""

wait "$worker_a_pid"
worker_a_pid=""

wait "$worker_b_pid"
worker_b_pid=""

cat "${test_dir}/holder.log"
cat "${test_dir}/worker-a.log"
cat "${test_dir}/worker-b.log"

php tests/Integration/MySQL/examination-concurrency.php verify

echo "PASS: Examination concurrency scenario ${MYSQL_EXAMINATION_SCENARIO:-create} verified."