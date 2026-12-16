#!/usr/bin/env bash
# test-config.sh
#
# Single source of truth for test environment configuration.
# Sourced by run-tests.sh, install-wc-tests.sh and check-test-env.sh.
#
# DB credentials come from tests/test.env (the same file mariadb itself reads
# via `env_file:` in tests/docker-compose.yml — defaults can never drift from
# what the container accepts). The compose project name and the DB port default
# to the values in tests/docker-compose.yml. Override them to run two checkouts
# of this plugin at the same time:
#   WC_TEST_COMPOSE_PROJECT=myplugin_test2 WC_TEST_DB_PORT=4499 bash tests/bin/run-tests.sh
# A run whose DB another run uses stops at once with exit code 75.
# WC_TEST_DB_WAIT=1 makes it wait for that run instead (see shared-trees.sh).
#
# Shared trees. $TMPDIR/wordpress, $TMPDIR/wordpress-tests-lib and
# $TMPDIR/woocommerce (on macOS usually ~/.cache/wc-test-env/…, see
# TEST_TMP_DIR below) are shared with the other WooCommerce extensions on this
# machine, so they are downloaded once. Nothing plugin-specific is written
# into them: run-tests.sh writes this plugin's own wp-tests-config.php
# (TEST_WP_CONFIG). Changes to the shared trees are coordinated by
# shared-trees.sh, so several plugins can run their suites at the same time.
#
# Versions. With WC_VERSION or EXPECTED_WP_VERSION pinned, the trees for that
# version live in their own folders under $TEST_TMP_DIR/wc-test-trees/, so
# suites on different versions can run at the same time and the default trees
# are left alone. Unpinned ("latest") runs keep using the default folders above.
# WP_CORE_DIR, WP_TESTS_DIR and WC_CLONE_DIR still override all of this.
#
# Default WP version: the latest, or the plugin's "Tested up to" version when
# tests/test.env sets TEST_WP_DEFAULT_VERSION=tested-up-to (see below).

__tc_dir="$(cd "$(dirname "${BASH_SOURCE[0]}")/.." && pwd)"
__tc_env_file="${__tc_dir}/test.env"
__tc_compose_file="${__tc_dir}/docker-compose.yml"

if [[ -f "$__tc_env_file" ]]; then
    set -a
    # shellcheck disable=SC1090
    source "$__tc_env_file"
    set +a
fi

TEST_DB_NAME="${MYSQL_DATABASE:-test_wp}"
TEST_DB_USER="${MYSQL_USER:-test_wp}"
TEST_DB_PASS="${MYSQL_PASSWORD:-test_wp}"
TEST_DB_HOST="127.0.0.1"

# Defaults from docker-compose.yml: `name: ${WC_TEST_COMPOSE_PROJECT:-x}` → x,
# and the published port `${WC_TEST_DB_PORT:-4426}:3306` → 4426. A literal
# `name: x` / `4426:3306` works too.
__tc_default_project="$(sed -nE 's/^name:[[:space:]]*(\$\{[A-Z_]+:-)?([A-Za-z0-9_.-]+)\}?[[:space:]]*$/\2/p' "$__tc_compose_file" 2>/dev/null | head -1)"
__tc_default_port="$(sed -nE 's/.*[^0-9]([0-9]+)\}?:3306.*/\1/p' "$__tc_compose_file" 2>/dev/null | head -1)"
export WC_TEST_COMPOSE_PROJECT="${WC_TEST_COMPOSE_PROJECT:-$__tc_default_project}"
export WC_TEST_DB_PORT="${WC_TEST_DB_PORT:-$__tc_default_port}"
if [ -z "$WC_TEST_COMPOSE_PROJECT" ] || [ -z "$WC_TEST_DB_PORT" ]; then
    echo "❌ Could not read the compose project name or DB port from ${__tc_compose_file}." >&2
    echo "   Expected 'name: \${WC_TEST_COMPOSE_PROJECT:-<name>}' and '<port>:3306'." >&2
    return 1 2> /dev/null || exit 1
fi
# The scripts pass the name to docker compose with -p, so it must be a valid
# compose project name: lowercase letters, digits, "-" and "_", starting with
# a letter or a digit.
# The letters are spelled out: a range such as [a-z] can match uppercase
# letters in some locales.
__tc_lc="abcdefghijklmnopqrstuvwxyz0123456789"
case "$WC_TEST_COMPOSE_PROJECT" in
    ["$__tc_lc"]*) __tc_bad_name="" ;;
    *) __tc_bad_name=1 ;;
esac
case "$WC_TEST_COMPOSE_PROJECT" in *[!"$__tc_lc"_-]*) __tc_bad_name=1 ;; esac
if [ -n "$__tc_bad_name" ]; then
    echo "❌ '${WC_TEST_COMPOSE_PROJECT}' is not a valid compose project name (WC_TEST_COMPOSE_PROJECT or 'name:' in ${__tc_compose_file})." >&2
    echo "   Use only lowercase letters, digits, '-' and '_', and start with a letter or a digit." >&2
    return 1 2> /dev/null || exit 1
fi
case "$WC_TEST_DB_PORT" in
    '' | *[!0-9]*)
        echo "❌ '${WC_TEST_DB_PORT}' is not a port number (WC_TEST_DB_PORT)." >&2
        return 1 2> /dev/null || exit 1
        ;;
esac
TEST_DB_PORT="$WC_TEST_DB_PORT"
# Label shown to other runs waiting in the queue.
TEST_ENV_PROJECT="$WC_TEST_COMPOSE_PROJECT"

TEST_TMP_DIR="${TMPDIR:-/tmp}"
TEST_TMP_DIR="${TEST_TMP_DIR%/}"
# macOS deletes files in its temp folders that nobody read for about three
# days: /var/folders/…/T (the default $TMPDIR, cleaned by dirhelper) and /tmp
# (cleaned by periodic daily). Files Composer extracts keep the archive's old
# times, so a cleanup can take most of the WooCommerce vendor/ tree at once
# (WOOTAX-382). On macOS, when $TMPDIR is exactly one of those folders or is
# not set, the trees and the other test-env files go to
# ${XDG_CACHE_HOME:-~/.cache}/wc-test-env instead. Any other $TMPDIR is used
# as it is. That includes a folder inside them (for example from mktemp -d):
# someone chose it. Every plugin computes the same path, so the trees are still
# shared. TEST_ENV_OS is for the self-test only.
# A relative XDG_CACHE_HOME is ignored (XDG Base Directory spec), so the trees
# never land inside a plugin checkout. With no usable XDG_CACHE_HOME and no
# HOME, the temp folder stays.
if [ "${TEST_ENV_OS:-$(uname -s 2> /dev/null)}" = "Darwin" ]; then
    case "$TEST_TMP_DIR" in
        # In case patterns * also matches /, so skip a deeper folder named T first.
        /var/folders/*/*/*/T | /private/var/folders/*/*/*/T) ;;
        /tmp | /private/tmp | /var/folders/*/*/T | /private/var/folders/*/*/T)
            case "${XDG_CACHE_HOME:-}" in
                /*) TEST_TMP_DIR="${XDG_CACHE_HOME%/}/wc-test-env" ;;
                *) if [ -n "${HOME:-}" ]; then TEST_TMP_DIR="${HOME%/}/.cache/wc-test-env"; fi ;;
            esac
            ;;
    esac
fi

# Folder-safe version name: "release/10.9" → "release_10.9".
__tc_slug() { printf '%s' "$1" | tr -c 'A-Za-z0-9._-' '_'; }

# Default WP version. Unset, a run tests the latest WordPress. A plugin that
# sets TEST_WP_DEFAULT_VERSION=tested-up-to in tests/test.env tests its own
# "Tested up to" version instead (major.minor, from readme.txt or the main
# plugin file). EXPECTED_WP_VERSION always wins; set it to "latest" to test
# the latest WordPress in such a plugin.
if [ -z "${EXPECTED_WP_VERSION:-}" ] && [ "${TEST_WP_DEFAULT_VERSION:-}" = "tested-up-to" ]; then
    __tc_root="$(dirname "$__tc_dir")"
    __tc_tested=""
    for __tc_f in "$__tc_root/readme.txt" "$__tc_root"/*.php; do
        [ -f "$__tc_f" ] || continue
        # Anchored at the line start, so "WC tested up to:" does not match.
        __tc_tested="$(sed -nE 's/^[[:space:]*]*Tested up to:[[:space:]]*([0-9]+\.[0-9]+).*/\1/p' "$__tc_f" | head -1)"
        [ -n "$__tc_tested" ] && break
    done
    if [ -n "$__tc_tested" ]; then
        export EXPECTED_WP_VERSION="$__tc_tested"
    else
        echo "⚠️  TEST_WP_DEFAULT_VERSION=tested-up-to, but no 'Tested up to:' header was found. Testing the latest WordPress." >&2
    fi
    unset __tc_root __tc_tested __tc_f
fi

__tc_wp_pin="${EXPECTED_WP_VERSION:-}"
case "$__tc_wp_pin" in latest|stable) __tc_wp_pin="" ;; esac
__tc_wc_pin="${WC_VERSION:-}"
case "$__tc_wc_pin" in latest) __tc_wc_pin="" ;; esac

if [ -n "$__tc_wp_pin" ]; then
    __tc_wp_core_default="${TEST_TMP_DIR}/wc-test-trees/wordpress-$(__tc_slug "$__tc_wp_pin")"
    __tc_wp_tests_default="${TEST_TMP_DIR}/wc-test-trees/wordpress-tests-lib-$(__tc_slug "$__tc_wp_pin")"
else
    __tc_wp_core_default="${TEST_TMP_DIR}/wordpress"
    __tc_wp_tests_default="${TEST_TMP_DIR}/wordpress-tests-lib"
fi
if [ -n "$__tc_wc_pin" ]; then
    __tc_wc_default="${TEST_TMP_DIR}/wc-test-trees/woocommerce-$(__tc_slug "$__tc_wc_pin")"
else
    __tc_wc_default="${TEST_TMP_DIR}/woocommerce"
fi

export WP_CORE_DIR="${WP_CORE_DIR:-$__tc_wp_core_default}"
export WP_TESTS_DIR="${WP_TESTS_DIR:-$__tc_wp_tests_default}"
export WC_CLONE_DIR="${WC_CLONE_DIR:-$__tc_wc_default}"
export WC_DEVELOP_DIR="${WC_DEVELOP_DIR:-${WC_CLONE_DIR}/plugins/woocommerce}"

# Per-plugin files. This plugin's wp-tests-config.php lives in the checkout
# (gitignored), so two checkouts on different DB ports never share one.
TEST_WP_CONFIG="${__tc_dir}/.wp-tests-config.php"
# Next to it, the paths and versions of the trees of the same run, as a PHP
# file that returns an array. The plugin's PHPUnit bootstrap reads it when
# vendor/bin/phpunit runs by hand, before it loads the WP test library.
TEST_WP_ENV="${__tc_dir}/.wp-tests-env.php"
TEST_SETUP_LOG="${TEST_TMP_DIR}/wc-test-setup-${WC_TEST_COMPOSE_PROJECT}.log"
# The keys a run claims its test DB with (st_db_claim in shared-trees.sh): two
# runs with the same compose project or the same port use the same DB. There is
# one DB for each project and port on this machine, so the keys are always in
# /tmp/wc-test-db/, and not in TEST_TMP_DIR: that follows TMPDIR, and on macOS
# XDG_CACHE_HOME, which can differ between two checkouts. TEST_ENV_DB_KEY_DIR
# moves them, for the self-tests only.
__tc_db_keys="${TEST_ENV_DB_KEY_DIR:-/tmp/wc-test-db}"
TEST_DB_KEY_PROJECT="${__tc_db_keys%/}/project-${WC_TEST_COMPOSE_PROJECT}"
TEST_DB_KEY_PORT="${__tc_db_keys%/}/port-${TEST_DB_PORT}"

export TEST_DB_NAME TEST_DB_USER TEST_DB_PASS TEST_DB_HOST TEST_DB_PORT
export TEST_ENV_PROJECT TEST_WP_CONFIG TEST_WP_ENV TEST_SETUP_LOG TEST_DB_KEY_PROJECT TEST_DB_KEY_PORT

unset __tc_dir __tc_env_file __tc_compose_file __tc_default_project __tc_default_port __tc_bad_name __tc_lc
unset __tc_wp_pin __tc_wc_pin __tc_wp_core_default __tc_wp_tests_default __tc_wc_default __tc_db_keys
unset -f __tc_slug
