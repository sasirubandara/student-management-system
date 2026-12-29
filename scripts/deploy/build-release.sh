#!/usr/bin/env bash
set -euo pipefail
umask 077

# Run from the reviewed checkout. The source workspace is never modified.
if [[ $# -ne 1 || ! -d "$1" ]]; then
    echo 'Usage: bash scripts/deploy/build-release.sh EXISTING_OUTPUT_DIRECTORY' >&2
    exit 1
fi
output="$(realpath -- "$1")"
repo="$(git rev-parse --show-toplevel)"
commit="$(git -C "$repo" rev-parse HEAD)"
[[ "$commit" =~ ^[0-9a-f]{40}$ ]]
git -C "$repo" diff --quiet HEAD --
python3 "$repo/scripts/security/check_tracked_files.py"
work="$(mktemp -d)"
trap 'rm -rf -- "$work"' EXIT

# Export only reviewed tracked source. No local .env, caches, git metadata,
# untracked files, CI fixtures, or previous dependencies are copied.
git -C "$repo" archive "$commit" VERSION CHANGELOG.md app artisan bootstrap composer.json composer.lock \
    config database package.json package-lock.json .npmrc public resources routes \
    scripts/backup storage vite.config.js | tar -xf - -C "$work"
(
    cd "$work"
    APP_ENV=local APP_DEBUG=false composer install --no-dev --prefer-dist \
        --optimize-autoloader --no-interaction --no-progress
    composer check-platform-reqs --no-dev
    npm ci
    npm run build
)
artifact="$output/student-management-$commit.tar.gz"
digest="$(python3 "$repo/scripts/deploy/release.py" package "$work" "$artifact" "$commit")"
printf '%s  %s\n' "$digest" "$(basename -- "$artifact")" > "$artifact.sha256"
printf 'Release: %s\nSHA-256: %s\n' "$commit" "$digest"
