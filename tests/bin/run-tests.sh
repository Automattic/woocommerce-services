#!/usr/bin/env bash
# run-tests.sh
#
# Orchestrates the full test run:
#   0. Claim this plugin's test DB (shared-trees.sh). If another run uses the
#      same compose project or port, stop at once with exit code 75 and say
#      which run it is. WC_TEST_DB_WAIT=1 waits for that run instead.
#   1. Health-check the test environment, repairing only the components that
#      fail their probe.
#   2. Register this run as a user of the shared WP/WC trees (shared-trees.sh),
#      so no other plugin's repair or --force replaces them while it runs.
#   3. Write this plugin's own wp-tests-config.php (DB_HOST = our container),
#      and next to it tests/.wp-tests-env.php: the trees and their versions,
#      for a run of vendor/bin/phpunit by hand.
#   4. Run PHPUnit.
#
# Several plugins (or two checkouts of one plugin on different
# WC_TEST_COMPOSE_PROJECT / WC_TEST_DB_PORT) can run this at the same time.
# They only wait for each other while one of them installs or replaces a
# shared tree; the waiting run prints who it is waiting for.
#
# Usage:
#   bash tests/bin/run-tests.sh
#   composer test   (or the repo's own test script)
#   bash tests/bin/run-tests.sh --filter=<test name>
#   bash tests/bin/run-tests.sh --prune [--go] [--days N]
#     Lists the shared trees with their size, last use and live users, and
#     runs nothing else. With --go, deletes the trees that no run used for
#     more than N days (default 30, or TEST_ENV_PRUNE_DAYS) and that no run
#     uses or has locked (st_prune in shared-trees.sh).
#
# Exit code: PHPUnit's own (0 = green, 1 = failures, 2 = errors), 1 when the
# setup fails, and 75 when another test run uses this plugin's test DB (the
# run stops before it touches the DB). Then wait for that run and run again,
# or set WC_TEST_DB_WAIT=1 to wait for it, or give this checkout its own DB:
#   WC_TEST_DB_WAIT=1 composer test
#   WC_TEST_COMPOSE_PROJECT=<project>_2 WC_TEST_DB_PORT=<a free port> composer test
#
# Output format:
#   Compact by default (best for CI/agents). Set TESTDOX=1 for readable
#   per-test output, TESTDOX=0 to force compact. Unset auto-enables --testdox
#   only when stdout is a terminal (an interactive human), never in a pipe.

set -e

SCRIPT_DIR="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"
PROJECT_ROOT="$(cd "$SCRIPT_DIR/../.." && pwd)"

# shellcheck disable=SC1091
source "$SCRIPT_DIR/test-config.sh"
# Our PID owns the shared-tree lock and users/ entries, also when the repair
# below (a child process) takes them. Drop a start time inherited from a
# caller that sourced shared-trees.sh: it belongs to another PID, and other
# runs would then see this run as gone.
export TEST_ENV_OWNER_PID=$$
unset TEST_ENV_OWNER_START
# shellcheck disable=SC1091
source "$SCRIPT_DIR/shared-trees.sh"

# --prune: list the trees, and with --go delete the old ones. No DB claim, no
# health check, no PHPUnit. A test run never prunes.
if [ "${1:-}" = "--prune" ]; then
    shift
    trap 'st_unlock' EXIT
    prune_rc=0
    st_prune "$TEST_TMP_DIR" "$@" || prune_rc=$?
    exit "$prune_rc"
fi

SHARED_TREES=( "$WP_CORE_DIR" "$WP_TESTS_DIR" "$WC_CLONE_DIR" )
DB_KEYS=( "$TEST_DB_KEY_PROJECT" "$TEST_DB_KEY_PORT" )

_cleanup() {
    # A Ctrl-C while the config is written must not leave the temporary files
    # in the checkout, where `git add -A` would pick them up.
    rm -f "${TEST_WP_CONFIG}.tmp.$$" "${TEST_WP_ENV}.tmp.$$"
    st_unregister "${SHARED_TREES[@]}" "${DB_KEYS[@]}"
    st_unlock
    st_release_owned "${SHARED_TREES[@]}"
}
trap _cleanup EXIT
trap 'exit 130' INT
trap 'exit 143' TERM
trap 'exit 129' HUP

# ---------------------------------------------------------------------------
# 0. Claim this plugin's test DB. Another run on the same compose project or
#    port (a second checkout, or a second run in this one) would delete its
#    tables. So stop at once with exit code 75 (TEST_ENV_EXIT_DB_BUSY) and
#    name that run, or, with WC_TEST_DB_WAIT=1, wait until it ends. The repair
#    below (a child process) works under this claim.
# ---------------------------------------------------------------------------
st_db_claim "$PROJECT_ROOT" "${DB_KEYS[@]}" || exit $?

# ---------------------------------------------------------------------------
# 1. Health-check + granular repair
# 2. Register as a user of the shared trees
# ---------------------------------------------------------------------------
# The health check runs without the lock. Take it to register, and check the
# trees again under it: another run may have started replacing them meanwhile.
attempt=1
while :; do
    bash "$SCRIPT_DIR/check-test-env.sh"
    st_lock "${SHARED_TREES[@]}"
    if st_wc_tree_ok && st_wp_trees_ok; then
        st_register "${SHARED_TREES[@]}"
        st_unlock
        break
    fi
    st_unlock
    if [ "$attempt" -ge 3 ]; then
        echo "❌ The shared WP/WC trees changed under this run 3 times. Try again." >&2
        exit 1
    fi
    attempt=$((attempt + 1))
    echo "ℹ️  Another run changed the shared WP/WC trees. Checking again..."
done

# ---------------------------------------------------------------------------
# 3. This plugin's wp-tests-config.php
# ---------------------------------------------------------------------------
# Written from the untouched sample in the shared test library, never from
# the shared wp-tests-config.php, which another plugin or an older harness can
# have edited. The health check repairs a test library that has no sample.
# Every value this plugin needs is set explicitly. Uploads (and WC logs) go to
# a per-plugin folder, so suites running at the same time don't share files
# there either.
#
# The same function writes tests/.wp-tests-env.php (TEST_WP_ENV): the tree
# paths of this run and the WP and WC versions in them. The plugin bootstrap
# reads it when vendor/bin/phpunit runs by hand: it needs the test library
# path before it loads the test library, which is what reads the config. Both
# files carry the same run stamp, so the bootstrap can see that they come
# from the same run. Both are written to temporary files first, and then
# renamed, the env file first.
_php_str() { printf "'%s'" "$(printf '%s' "$1" | sed -e 's/\\/\\\\/g' -e "s/'/\\\\'/g")"; }
write_wp_tests_env() {
    local tmp="$1" stamp="$2" wp_version wc_version
    wp_version="$(sed -n "s/.*\$wp_version[[:space:]]*=[[:space:]]*'\([^']*\)'.*/\1/p" \
        "${WP_CORE_DIR%/}/wp-includes/version.php" 2> /dev/null | head -1)"
    wc_version="$(head -40 "${WC_DEVELOP_DIR%/}/woocommerce.php" 2> /dev/null \
        | sed -nE 's|^[[:space:]/*#@]*Version:[[:space:]]*([^[:space:]]+).*|\1|p' | head -1)"
    {
        echo "<?php"
        echo "// Written by tests/bin/run-tests.sh in the same run as .wp-tests-config.php. Do not edit."
        echo "// The plugin's PHPUnit bootstrap reads it when vendor/bin/phpunit runs by hand."
        echo "return array("
        echo "	'stamp'          => $(_php_str "$stamp"),"
        echo "	'wp_tests_dir'   => $(_php_str "${WP_TESTS_DIR%/}"),"
        echo "	'wp_core_dir'    => $(_php_str "${WP_CORE_DIR%/}"),"
        echo "	'wc_develop_dir' => $(_php_str "${WC_DEVELOP_DIR%/}"),"
        echo "	'wp_version'     => $(_php_str "$wp_version"),"
        echo "	'wc_version'     => $(_php_str "$wc_version"),"
        echo ");"
    } > "$tmp"
}
write_wp_tests_config() {
    local src="${WP_TESTS_DIR%/}/wp-tests-config-sample.php"
    if [ ! -f "$src" ]; then
        echo "❌ ${src} is missing. Run: bash tests/bin/install-wc-tests.sh" >&2
        return 1
    fi
    local tmp="${TEST_WP_CONFIG}.tmp.$$" env_tmp="${TEST_WP_ENV}.tmp.$$" stamp
    stamp="$$-$(date +%s)-${RANDOM}"
    local esc_core esc_name esc_user esc_pass esc_host
    _sed_esc() { printf '%s' "$1" | sed -e 's/[\\|&]/\\&/g'; }
    esc_core="$(_sed_esc "${WP_CORE_DIR%/}/")"
    esc_name="$(_sed_esc "$TEST_DB_NAME")"
    esc_user="$(_sed_esc "$TEST_DB_USER")"
    esc_pass="$(_sed_esc "$TEST_DB_PASS")"
    esc_host="$(_sed_esc "${TEST_DB_HOST}:${TEST_DB_PORT}")"
    sed -E \
        -e "s|^[[:space:]]*define\([[:space:]]*'ABSPATH'.*$|define( 'ABSPATH', '${esc_core}' );|" \
        -e "s|define\([[:space:]]*'DB_NAME'[[:space:]]*,[[:space:]]*'[^']*'|define( 'DB_NAME', '${esc_name}'|" \
        -e "s|define\([[:space:]]*'DB_USER'[[:space:]]*,[[:space:]]*'[^']*'|define( 'DB_USER', '${esc_user}'|" \
        -e "s|define\([[:space:]]*'DB_PASSWORD'[[:space:]]*,[[:space:]]*'[^']*'|define( 'DB_PASSWORD', '${esc_pass}'|" \
        -e "s|define\([[:space:]]*'DB_HOST'[[:space:]]*,[[:space:]]*'[^']*'|define( 'DB_HOST', '${esc_host}'|" \
        "$src" > "$tmp"
    printf "\n// Added by tests/bin/run-tests.sh: this plugin's own uploads (and WC logs) folder in the shared WP core tree.\ndefine( 'UPLOADS', 'wp-content/uploads-%s' );\n// wc-test-env run: %s\n" \
        "$WC_TEST_COMPOSE_PROJECT" "$stamp" >> "$tmp"
    local want
    for want in "'ABSPATH', '${WP_CORE_DIR%/}/'" "'DB_NAME', '${TEST_DB_NAME}'" "'DB_USER', '${TEST_DB_USER}'" \
            "'DB_PASSWORD', '${TEST_DB_PASS}'" "'DB_HOST', '${TEST_DB_HOST}:${TEST_DB_PORT}'"; do
        if ! grep -qF "define( ${want}" "$tmp"; then
            echo "❌ Could not write define( ${want} ) into ${TEST_WP_CONFIG} (template: ${src})." >&2
            rm -f "$tmp"
            return 1
        fi
    done
    write_wp_tests_env "$env_tmp" "$stamp"
    mv -f "$env_tmp" "$TEST_WP_ENV"
    mv -f "$tmp" "$TEST_WP_CONFIG"
}
write_wp_tests_config
# Read by the plugin's PHPUnit bootstrap, which hands it to the WP test bootstrap.
export WP_TESTS_CONFIG_FILE_PATH="$TEST_WP_CONFIG"

# ---------------------------------------------------------------------------
# 4. Run PHPUnit (pass any extra args through, e.g. --filter)
# ---------------------------------------------------------------------------
echo "==> Running PHPUnit (${WC_TEST_COMPOSE_PROJECT}, DB ${TEST_DB_HOST}:${TEST_DB_PORT}, WC ${WC_DEVELOP_DIR}, WP ${WP_CORE_DIR}, WP tests ${WP_TESTS_DIR})..."
# Output format. --testdox prints one readable line per test — pleasant for a
# human, but many times PHPUnit's compact progress output, so it floods
# pre-commit hooks, redirected logs and AI-agent context. Resolve it:
#   TESTDOX=1  → always --testdox
#   TESTDOX=0  → always compact
#   unset      → --testdox only when stdout is an interactive terminal
fmt=()
case "${TESTDOX:-auto}" in
    1) fmt=( --testdox ) ;;
    0) : ;;
    *) [ -t 1 ] && fmt=( --testdox ) ;;
esac
# Don't pass --testdox twice if the caller already supplied it.
for _a in "$@"; do [[ "$_a" == "--testdox" ]] && { fmt=(); break; }; done

# WC's bootstrap emits PHP notices/warnings to stderr that bury PHPUnit output.
# Filter only those known-noisy lines; pass everything else through so real
# PHPUnit errors (fatal errors, segfaults) remain visible.
#
# Exit-code propagation: without pipefail the pipeline's status is grep's (0
# whenever it prints a line), which masks a failed suite and makes `composer test`
# exit 0 on red — defeating the point of the command. We enable pipefail and
# capture PHPUnit's own status via PIPESTATUS[0], then exit with it so callers
# and pre-commit hooks see the true result. The status is read in the `|| ...`
# branch on purpose: a bare `|| true` would run `true`, which is itself a
# pipeline and would overwrite PIPESTATUS before we could read it.
set -o pipefail
status=0
"$PROJECT_ROOT/vendor/bin/phpunit" "${fmt[@]}" "$@" 2>&1 \
    | grep -Ev "^(PHP Deprecated|PHP Notice|PHP Warning|Xdebug)" \
    || status="${PIPESTATUS[0]}"
exit "$status"
