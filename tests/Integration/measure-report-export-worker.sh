#!/usr/bin/env bash
set -euo pipefail

if [[ "${CI:-}" != "true" ||
      "${RUN_REPORT_EXPORT_INTEGRATION:-}" != "1" ||
      "$(uname -s)" != "Linux" ]]; then
    echo "Isolated Linux CI environment required."
    exit 1
fi

root="$(realpath "${REPORT_EXPORT_INTEGRATION_ROOT:?}")"
runner="$(realpath "${RUNNER_TEMP:?}")"

if [[ "$root" != "$runner/"* ]]; then
    echo "Unsafe measurement directory."
    exit 1
fi

if [[ "${REPORT_EXPORT_PDF_RENDERER:-}" != "chrome" ]]; then
    echo "Chromium renderer is required for this measurement."
    exit 1
fi

metrics="${root}/chrome-worker-metrics.txt"
snapshot="${root}/chrome-worker-processes.txt"

: > "$metrics"

# Inspect the process tree rooted at the dedicated worker.
# RSS values are KiB, and process sums are not unique memory.
sample_tree() {
    ps -eo pid=,ppid=,rss=,comm= > "$snapshot"

    awk -v root="$1" '
    {
        pid[NR] = $1
        parent[NR] = $2
        rss[NR] = $3
        command[NR] = $4
    }
    END {
        descendant[root] = 1

        for (pass = 1; pass <= NR; pass++) {
            changed = 0

            for (i = 1; i <= NR; i++) {
                if (descendant[parent[i]] && !descendant[pid[i]]) {
                    descendant[pid[i]] = 1
                    changed = 1
                }
            }

            if (!changed) break
        }

        php = 0
        chrome = 0
        chrome_count = 0

        for (i = 1; i <= NR; i++) {
            if (!descendant[pid[i]] || pid[i] == root) continue

            if (command[i] ~ /^php([0-9.]*)?$/) {
                php += rss[i]
            }

            if (command[i] ~ /(chrome|chromium|headless_shell)/) {
                chrome += rss[i]
                chrome_count++
            }
        }

        printf "%d %d %d\n", php, chrome, chrome_count
    }' "$snapshot"
}

start_ms="$(date +%s%3N)"

timeout --signal=TERM --kill-after=10s 90s \
    php -d memory_limit=512M artisan queue:work database \
        --queue=report-exports \
        --max-jobs=1 \
        --tries=1 \
        --timeout=60 \
        --sleep=1 \
        --no-interaction &

worker_pid=$!

cleanup() {
    if kill -0 "$worker_pid" 2>/dev/null; then
        kill -TERM "$worker_pid" 2>/dev/null || true
        wait "$worker_pid" 2>/dev/null || true
    fi
}

trap cleanup EXIT

peak_php=0
peak_chrome=0
observed_chrome=0

while kill -0 "$worker_pid" 2>/dev/null; do
    read -r php_rss chrome_rss chrome_count \
        < <(sample_tree "$worker_pid")

    peak_php=$(( php_rss > peak_php ? php_rss : peak_php ))
    peak_chrome=$(( chrome_rss > peak_chrome ? chrome_rss : peak_chrome ))
    observed_chrome=$(( observed_chrome + chrome_count ))

    sleep 0.1
done

set +e
wait "$worker_pid"
worker_exit=$?
set -e

trap - EXIT

end_ms="$(date +%s%3N)"
elapsed_ms=$((end_ms - start_ms))

{
    echo "elapsed_ms=${elapsed_ms}"
    echo "observed_peak_php_rss_kib=${peak_php}"
    echo "observed_peak_chrome_rss_sum_kib=${peak_chrome}"
    echo "chrome_process_observations=${observed_chrome}"
    echo "worker_exit=${worker_exit}"
} | tee "$metrics"

if [[ -n "${GITHUB_STEP_SUMMARY:-}" ]]; then
    {
        echo "### Chromium report export — Linux CI measurements"
        echo ""
        echo "| Metric | Observed value |"
        echo "|---|---:|"
        echo "| Elapsed time | ${elapsed_ms} ms |"
        echo "| Peak sampled PHP RSS | ${peak_php} KiB |"
        echo "| Peak sampled Chromium RSS sum | ${peak_chrome} KiB |"
        echo "| Chromium process observations | ${observed_chrome} |"
        echo "| Worker exit code | ${worker_exit} |"
        echo ""
        echo "Measurements are sampled process RSS, not unique physical memory."
        echo "Samples may miss short-lived process peaks."
    } >> "$GITHUB_STEP_SUMMARY"
fi

if [[ "$worker_exit" -ne 0 ]]; then
    echo "Chromium worker did not complete successfully."
    exit 1
fi

if [[ "$peak_php" -eq 0 || "$observed_chrome" -eq 0 ]]; then
    echo "Could not observe both PHP and Chromium processes."
    exit 1
fi

echo "PASS: Chromium worker completed with resource measurements."