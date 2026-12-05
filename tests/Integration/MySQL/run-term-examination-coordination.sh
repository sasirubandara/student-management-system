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
test_dir="$(mktemp -d "${runner}/mysql-coordination.XXXXXXXX")"

export MYSQL_LOCK_TEST_DIR="$test_dir"

term_pid=""
exam_pid=""

cleanup() {
    local exit_code=$?

    if (( exit_code != 0 )); then
        echo "::error::Related-record coordination test failed."

        for name in term exam; do
            if [[ -f "${test_dir}/${name}.log" ]]; then
                echo "===== ${name} worker ====="
                cat "${test_dir}/${name}.log"
            fi
        done
    fi

    for pid in "$term_pid" "$exam_pid"; do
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

php tests/Integration/MySQL/term-examination-coordination.php seed

php tests/Integration/MySQL/term-examination-coordination.php \
    term > "${test_dir}/term.log" 2>&1 &
term_pid=$!

php tests/Integration/MySQL/term-examination-coordination.php \
    exam > "${test_dir}/exam.log" 2>&1 &
exam_pid=$!

wait_for_marker term-ready "$term_pid"
wait_for_marker exam-ready "$exam_pid"

term_connection="$(cat "${test_dir}/term-connection")"
exam_connection="$(cat "${test_dir}/exam-connection")"

if [[ "$term_connection" == "$exam_connection" ]]; then
    echo "Workers must use different MySQL connections."
    exit 1
fi

echo "PASS: Separate MySQL connections verified."

touch "${test_dir}/start-coordination"

wait_for_marker term-attempting "$term_pid"
wait_for_marker exam-attempting "$exam_pid"

wait_for_marker term-result "$term_pid"
wait_for_marker exam-result "$exam_pid"

wait "$term_pid"
term_pid=""

wait "$exam_pid"
exam_pid=""

cat "${test_dir}/term.log"
cat "${test_dir}/exam.log"

php tests/Integration/MySQL/term-examination-coordination.php verify

echo "PASS: Academic term and examination coordination verified."