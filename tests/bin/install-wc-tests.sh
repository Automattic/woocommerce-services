#!/usr/bin/env bash
# install-wc-tests.sh
#
# Repairs the WordPress + WooCommerce test environment for PHPUnit.
#
# Normally invoked indirectly by check-test-env.sh, which sets only the
# REPAIR_* env vars for components that probed unhealthy. Each repair function
# is independent and is only run when its flag is set.
#
# Two kinds of state:
#   per plugin   the DB container, the test database, vendor/. Repaired
#                without any lock: nothing else uses them.
#   shared       WP core, the WP test library and the WooCommerce clone, which
#                all extensions on this machine reuse. Repaired under the
#                shared-trees.sh lock. If another run holds the lock, this
#                script prints who and waits in the queue. Before it deletes or
#                replaces a shared tree, it waits until no other running suite
#                uses that tree.
#
# Usage:
#   tests/bin/install-wc-tests.sh                # health-check first, repair only what's broken
#   tests/bin/install-wc-tests.sh --force        # reinstall every component
#
# Version pinning: WC_VERSION defaults to the latest WooCommerce release, which
# can differ from CI's rolling 3-latest-minors matrix. A pinned version gets its
# own trees under $TMPDIR/wc-test-trees/ (see test-config.sh), so it never
# replaces the trees another suite is using:
#   WC_VERSION=9.4.0 composer test
#   EXPECTED_WP_VERSION=6.8 composer test
#
# Granular repair flags (env vars, "1" to enable):
#   REPAIR_VENDOR     plugin composer install (vendor/bin/phpunit)
#   REPAIR_WC         (shared) re-clone WooCommerce + composer + feature-config
#   REPAIR_WP         (shared) install WP core + the WP test library (svn)
#   REPAIR_DB         docker compose down -v + up -d (wipes DB volume)
#   REPAIR_DB_PORT    wait for DB to accept TCP connections (no rebuild)
# Any of REPAIR_WC, REPAIR_WP, REPAIR_DB also drops and recreates this
# plugin's test database.
#
# Run by hand, a DB repair first claims the test DB. If another test run uses
# it, the script stops at once with exit code 75 and names that run.
# WC_TEST_DB_WAIT=1 waits for that run instead.

set -e

trap 'echo "❌ install-wc-tests.sh failed on line $LINENO."; exit 1' ERR

SCRIPT_DIR="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"
PROJECT_ROOT="$(cd "$SCRIPT_DIR/../.." && pwd)"
COMPOSE_FILE="$PROJECT_ROOT/tests/docker-compose.yml"
# Every docker compose call passes -p "$WC_TEST_COMPOSE_PROJECT" (test-config.sh).
# Without it, a COMPOSE_PROJECT_NAME in the shell or in a tests/.env wins over
# the compose file's `name:`, and the DB repair (`down -v --remove-orphans`)
# acts on that other project.

# shellcheck disable=SC1091
source "$SCRIPT_DIR/test-config.sh"
# shellcheck disable=SC1091
source "$SCRIPT_DIR/shared-trees.sh"

# Parse flags. With --force, repair everything. With no flags and no
# REPAIR_DISPATCHED sentinel, defer to the health check first — it will exec
# back here with the right REPAIR_* set, only if something is actually broken.
FORCE=0
if [[ "${1:-}" == "--force" ]]; then
    shift
    FORCE=1
    REPAIR_VENDOR=1
    REPAIR_WC=1
    REPAIR_WP=1
    REPAIR_DB=1
    REPAIR_DB_PORT=1
elif [[ -z "${REPAIR_DISPATCHED:-}" \
        && -z "${REPAIR_VENDOR:-}${REPAIR_WC:-}${REPAIR_WP:-}${REPAIR_DB:-}${REPAIR_DB_PORT:-}" ]]; then
    exec env REENTRY_FROM_SETUP=1 bash "$SCRIPT_DIR/check-test-env.sh"
fi

: "${REPAIR_VENDOR:=0}"
: "${REPAIR_WC:=0}"
: "${REPAIR_WP:=0}"
: "${REPAIR_DB:=0}"
: "${REPAIR_DB_PORT:=0}"

# Recreate this plugin's test database whenever the DB volume or a shared tree
# changes, so the schema the WP test bootstrap installs starts clean.
REPAIR_TEST_DB=0
[[ "$REPAIR_DB" == "1" || "$REPAIR_WC" == "1" || "$REPAIR_WP" == "1" ]] && REPAIR_TEST_DB=1

WP_VERSION=${EXPECTED_WP_VERSION:-latest}
WC_VERSION=${WC_VERSION:-latest}
# Set by resolve_wp_tests_tag when WP core comes from a branch nightly build.
WP_CORE_ZIP_URL=""

# ---------------------------------------------------------------------------
# mysql / mysqladmin shims — proxy through the DB container so the test env
# is self-contained and does not require a local mysql client. We materialise
# real executables on disk (not shell functions) and prepend their directory
# to PATH, so any later `which mysqladmin` check finds them too.
#
# The shim rewrites connection args so the in-container client always uses TCP
# to 127.0.0.1:3306. Stripping --host/--port/--protocol entirely would force
# the client to a unix socket (a) whose path may not exist in this image and
# (b) whose auth path doesn't match the `test_wp@%` grant created by the
# env-file init. TCP to 127.0.0.1 matches `%` and is always available.
#
# The shim is used even when the host has its own client. A host client is a
# different version from the server and fails in ways that only show up as a
# 60 s timeout in wait_for_db: MariaDB 11.4+ clients require TLS by default,
# which the container does not offer, and MySQL 8.x clients have an unreliable
# handshake against MariaDB. The container's own client always matches.
# ---------------------------------------------------------------------------
# Create the shim dir with `mktemp -d`: a unique name owned by the current
# user, mode 0700. A fixed path under shared /tmp could be pre-created and
# owned by a hostile local user who could then plant a malicious mysql /
# mysqladmin that we would execute via the PATH prepend below. Clean it up on
# exit, together with any shared-tree lock this script still holds.
mkdir -p "$TEST_TMP_DIR"
SHIM_DIR="$(mktemp -d "${TEST_TMP_DIR}/${WC_TEST_COMPOSE_PROJECT}-mysql-shim.XXXXXX")"
DB_CLAIMED=0
_cleanup() {
    st_unlock
    [ "$DB_CLAIMED" = 0 ] || st_unregister "$TEST_DB_KEY_PROJECT" "$TEST_DB_KEY_PORT"
    rm -rf "$SHIM_DIR"
}
trap _cleanup EXIT
trap 'exit 130' INT
trap 'exit 143' TERM
trap 'exit 129' HUP
# MariaDB 11+ images ship only mariadb / mariadb-admin, without the mysql*
# names, so the shim runs the mysql* name if the container has it and the
# mariadb* name otherwise.
for _bin in mysqladmin mysql; do
    case "$_bin" in
        mysqladmin) _alt=mariadb-admin ;;
        *) _alt=mariadb ;;
    esac
    cat > "$SHIM_DIR/$_bin" <<SHIM
#!/usr/bin/env bash
# Drop the host's --host/--port/--protocol and any -h/-P pairs from the
# caller, then add our own that point at the in-container TCP listener.
args=()
while [ \$# -gt 0 ]; do
    case "\$1" in
        --host=*|--port=*|--protocol=*) shift ;;
        -h?*|-P?*) shift ;;
        --host|--port|--protocol|-h|-P) shift; [ \$# -gt 0 ] && shift ;;
        *) args+=("\$1"); shift ;;
    esac
done
exec docker compose -p "$WC_TEST_COMPOSE_PROJECT" -f "$COMPOSE_FILE" exec -T test_db sh -c \\
    'if command -v "\$1" > /dev/null 2>&1; then b="\$1"; else b="\$2"; fi; shift 2; exec "\$b" "\$@"' \\
    sh $_bin $_alt --host=127.0.0.1 --port=3306 --protocol=tcp \\
    \${args[@]+"\${args[@]}"}
SHIM
    chmod +x "$SHIM_DIR/$_bin"
done
unset _bin _alt
export PATH="$SHIM_DIR:$PATH"

# Inside a Composer script (`composer test`), PATH starts with this plugin's
# vendor/bin, which can hold an older composer (wp-cli/package-command ships
# one; its token check rejects GitHub Actions tokens). The repair, and the
# scripts it runs (WC's post-install.sh calls `composer`), must not use it:
# drop the plugin's vendor/bin from PATH, and call the Composer that runs
# this script directly. Composer exports both variables to its scripts.
_plugin_bin="$(cd "$PROJECT_ROOT/vendor/bin" 2> /dev/null && pwd -P)" || _plugin_bin=""
if [ -n "$_plugin_bin" ]; then
    PATH="$(printf '%s\n' "$PATH" | tr ':' '\n' | grep -vxF -e "$_plugin_bin" -e "$PROJECT_ROOT/vendor/bin" | paste -s -d: -)"
    export PATH
fi
unset _plugin_bin
if [ -n "${COMPOSER_BINARY:-}" ] && [ -f "$COMPOSER_BINARY" ]; then
    composer() { "${PHP_BINARY:-php}" "$COMPOSER_BINARY" "$@"; }
fi

echo "============================================================"
echo "Test environment repair (${WC_TEST_COMPOSE_PROJECT})"
echo "============================================================"
printf "   %-30s %s\n" "Plugin composer vendor"        "$([[ $REPAIR_VENDOR == 1 ]]  && echo YES || echo skip)"
printf "   %-30s %s\n" "DB container (wipe volume)"    "$([[ $REPAIR_DB == 1 ]]      && echo YES || echo skip)"
printf "   %-30s %s\n" "DB port wait"                  "$([[ $REPAIR_DB_PORT == 1 ]] && echo YES || echo skip)"
printf "   %-30s %s\n" "Test database (recreate)"      "$([[ $REPAIR_TEST_DB == 1 ]] && echo YES || echo skip)"
printf "   %-30s %s\n" "WC source tree (shared)"       "$([[ $REPAIR_WC == 1 ]]      && echo YES || echo skip)"
printf "   %-30s %s\n" "WP core + tests lib (shared)"  "$([[ $REPAIR_WP == 1 ]]      && echo YES || echo skip)"

# The setup log holds every step of this repair (CI shows it on a failure), so
# each step appends to it under its own heading. It starts empty here.
: > "$TEST_SETUP_LOG"
run_quiet() {
    local label="$1"
    shift
    printf "   %-50s" "$label"
    printf '\n==> %s\n' "$label" >> "$TEST_SETUP_LOG"
    if "$@" >> "$TEST_SETUP_LOG" 2>&1; then
        echo "✅"
    else
        echo "❌"
        echo "   --- last 20 lines of $TEST_SETUP_LOG ---"
        tail -20 "$TEST_SETUP_LOG"
        return 1
    fi
}

# Download to a temporary name next to the target, then rename: a reader of
# the target never sees a half-written file.
download() {
    local tmp="${2}.part.$$"
    if command -v curl &>/dev/null; then
        curl -fsSL "$1" > "$tmp" || { rm -f "$tmp"; return 1; }
    elif command -v wget &>/dev/null; then
        wget -nv -O "$tmp" "$1" || { rm -f "$tmp"; return 1; }
    else
        echo "Need curl or wget to download $1" >&2
        return 1
    fi
    mv -f "$tmp" "$2"
}

# True when the URL answers 200 (after redirects). Downloads nothing.
url_exists() {
    if command -v curl &>/dev/null; then
        curl -fsIL -o /dev/null "$1"
    else
        wget -q --spider "$1"
    fi
}

# ===========================================================================
# Per-plugin state (no lock)
# ===========================================================================

# The DB is per plugin, but another checkout of this plugin (or a second run
# in this one) can use the same compose project or port. Run by hand, claim
# the DB first, so the repair does not delete the tables of a running suite
# (see st_db_claim). While another run uses the DB, stop at once with exit
# code 75 and name that run, or, with WC_TEST_DB_WAIT=1, wait until it ends.
# Started by run-tests.sh, which already claimed it for this run, the owner
# is run-tests.sh, not this process.
if [[ "$REPAIR_DB" == "1" || "$REPAIR_TEST_DB" == "1" || "$REPAIR_DB_PORT" == "1" ]] \
        && [[ "$TEST_ENV_OWNER_PID" == "$$" ]]; then
    # `|| exit $?` keeps the exit code: the ERR trap would make it 1.
    st_db_claim "$PROJECT_ROOT" "$TEST_DB_KEY_PROJECT" "$TEST_DB_KEY_PORT" || exit $?
    DB_CLAIMED=1
fi

# ---------------------------------------------------------------------------
# DB container
# ---------------------------------------------------------------------------
if [[ "$REPAIR_DB" == "1" ]]; then
    echo
    echo "▶️  Recreating DB container (wiping volume to avoid stale state)..."
    docker compose -p "$WC_TEST_COMPOSE_PROJECT" -f "$COMPOSE_FILE" down -v --remove-orphans 2>/dev/null || true
    # A container with our pinned name that `down` could not see belongs to an
    # older compose project of this same plugin (before `name:` was pinned).
    # It would block `up -d` on the name and port, so remove it.
    docker rm -f "${WC_TEST_COMPOSE_PROJECT}_sql" > /dev/null 2>&1 || true
fi

# Start the DB service on its own first, so another service in the compose
# file (Adminer) whose port is busy cannot fail the repair. Then start the
# rest, but only warn if that fails: the tests need only the DB.
if [[ "$REPAIR_DB" == "1" || "$REPAIR_TEST_DB" == "1" || "$REPAIR_DB_PORT" == "1" ]]; then
    docker compose -p "$WC_TEST_COMPOSE_PROJECT" -f "$COMPOSE_FILE" up -d test_db > /dev/null
    if ! docker compose -p "$WC_TEST_COMPOSE_PROJECT" -f "$COMPOSE_FILE" up -d > /dev/null 2>&1; then
        echo "   ⚠️  The DB is up, but another service in tests/docker-compose.yml did not start (is the Adminer port in use?). The tests do not need it."
    fi
fi

wait_for_db() {
    local attempts=60
    printf "   %-50s" "Waiting for database at ${TEST_DB_HOST}:${TEST_DB_PORT}..."
    # The TCP port opens before MariaDB finishes initialising the env-file DB
    # schema — wait for an actual ping to succeed, not just for TCP, otherwise
    # the drop-and-recreate dance below races against MariaDB's own init.
    for ((i=1; i<=attempts; i++)); do
        if mysqladmin ping --user="$TEST_DB_USER" --password="$TEST_DB_PASS" \
                --host="$TEST_DB_HOST" --port="$TEST_DB_PORT" --protocol=tcp \
                --silent > /dev/null 2>&1; then
            echo "✅ (after ${i}s)"
            return 0
        fi
        sleep 1
    done
    echo "❌ (timed out after ${attempts}s)"
    docker compose -p "$WC_TEST_COMPOSE_PROJECT" -f "$COMPOSE_FILE" logs --tail=20 test_db || true
    return 1
}

if [[ "$REPAIR_DB" == "1" || "$REPAIR_TEST_DB" == "1" || "$REPAIR_DB_PORT" == "1" ]]; then
    wait_for_db
fi

# ---------------------------------------------------------------------------
# Plugin composer dependencies
# ---------------------------------------------------------------------------
if [[ "$REPAIR_VENDOR" == "1" ]]; then
    echo
    run_quiet "Installing plugin composer dependencies..." \
        composer install --working-dir="$PROJECT_ROOT" --no-interaction --quiet
fi

# ---------------------------------------------------------------------------
# Test database
# ---------------------------------------------------------------------------
drop_test_db() {
    mysqladmin drop "$TEST_DB_NAME" \
        --user="$TEST_DB_USER" --password="$TEST_DB_PASS" \
        --host="$TEST_DB_HOST" --port="$TEST_DB_PORT" --protocol=tcp \
        --force 2>/dev/null || true
}

# Idempotent DB create, so a stale database from a prior aborted run can never
# wedge the repair on "database exists". The WP test bootstrap installs the
# schema into it at the start of every PHPUnit run.
ensure_test_db() {
    mysql --user="$TEST_DB_USER" --password="$TEST_DB_PASS" \
        --host="$TEST_DB_HOST" --port="$TEST_DB_PORT" --protocol=tcp \
        -e "CREATE DATABASE IF NOT EXISTS \`${TEST_DB_NAME}\`;"
}

if [[ "$REPAIR_TEST_DB" == "1" ]]; then
    # Best-effort drop, then the CREATE IF NOT EXISTS makes it idempotent.
    drop_test_db
    ensure_test_db
fi

# ===========================================================================
# Shared trees (under the shared-trees.sh lock)
# ===========================================================================

# ---------------------------------------------------------------------------
# Resolve versions (only when we actually need them)
# ---------------------------------------------------------------------------
resolve_wc_version() {
    if [ -z "$WC_VERSION" ] || [ "$WC_VERSION" = "latest" ]; then
        WC_VERSION=$(curl -s https://api.github.com/repos/woocommerce/woocommerce/releases/latest \
            | grep '"tag_name"' | sed 's/.*"tag_name": *"\([^"]*\)".*/\1/')
        if [ -z "$WC_VERSION" ]; then
            echo "Could not resolve latest WooCommerce version from GitHub API." >&2
            return 1
        fi
        echo "ℹ️  Resolved latest WC version: $WC_VERSION"
    fi
}

resolve_wp_tests_tag() {
    # x.y: test the newest x.y.z release, so WP core and the test library come
    # from the same release. An x.y with no release yet (a "Tested up to" that
    # is ahead of the release) has no core zip. When x.y has its own branch
    # (from RC1 on), use that branch's nightly build and test library; before
    # that, x.y is trunk, so use the nightly build and the trunk test library.
    # If the release list cannot be read, keep x.y.
    if [[ $WP_VERSION =~ ^[0-9]+\.[0-9]+$ ]]; then
        local versions_json="${WP_CORE_DIR%/}.versions.json" newest listed=0
        if download https://api.wordpress.org/core/stable-check/1.0/ "$versions_json" 2> /dev/null; then
            listed=1
            newest="$(grep -oE "\"${WP_VERSION//./\\.}(\\.[0-9]+)?\"" "$versions_json" | tr -d '"' | sort -t. -k3,3n | tail -1)"
        fi
        rm -f "$versions_json"
        if [ -n "${newest:-}" ]; then
            echo "ℹ️  Resolved WordPress ${WP_VERSION} to its newest release: ${newest}"
            WP_VERSION="$newest"
            # An x.y.0 release is named x.y. Use its tag, not the x.y branch.
            if [[ $WP_VERSION =~ ^[0-9]+\.[0-9]+$ ]]; then
                WP_TESTS_TAG="tags/$WP_VERSION"
                return 0
            fi
        elif [ "$listed" = 1 ] \
            && url_exists "https://develop.svn.wordpress.org/branches/${WP_VERSION}/wp-tests-config-sample.php" \
            && url_exists "https://wordpress.org/nightly-builds/wordpress-${WP_VERSION}-latest.zip"; then
            # WP_VERSION stays x.y, so the test library is branches/x.y below.
            echo "ℹ️  WordPress ${WP_VERSION} has no release yet. Using the nightly build of the ${WP_VERSION} branch and the branches/${WP_VERSION} test library."
            WP_CORE_ZIP_URL="https://wordpress.org/nightly-builds/wordpress-${WP_VERSION}-latest.zip"
        elif [ "$listed" = 1 ]; then
            echo "ℹ️  WordPress ${WP_VERSION} has no release and no branch yet. Falling back to the nightly build and the trunk test library."
            WP_VERSION="nightly"
        fi
    fi
    if [[ $WP_VERSION =~ ^[0-9]+\.[0-9]+$ ]]; then
        WP_TESTS_TAG="branches/$WP_VERSION"
    elif [[ $WP_VERSION =~ ^([0-9]+\.[0-9]+)(\.[0-9]+)?-RC[0-9]+$ ]]; then
        # A release candidate (x.y-RCn, or x.y.z-RCn for a minor release) has
        # no tag of its own. It is built from the x.y branch, which exists
        # from RC1 on.
        WP_TESTS_TAG="branches/${BASH_REMATCH[1]}"
        echo "ℹ️  WordPress ${WP_VERSION} is a release candidate. Using the branches/${BASH_REMATCH[1]} test library."
    elif [[ $WP_VERSION =~ ^[0-9]+\.[0-9]+-beta[0-9]+$ ]]; then
        # A beta comes before the x.y branch, so x.y is still trunk.
        WP_TESTS_TAG="trunk"
        echo "ℹ️  WordPress ${WP_VERSION} is a beta. Using the trunk test library."
    elif [[ $WP_VERSION =~ [0-9]+\.[0-9]+\.[0-9]+ ]]; then
        if [[ $WP_VERSION =~ [0-9]+\.[0-9]+\.[0] ]]; then
            WP_TESTS_TAG="tags/${WP_VERSION%??}"
        else
            WP_TESTS_TAG="tags/$WP_VERSION"
        fi
    elif [[ $WP_VERSION == 'nightly' || $WP_VERSION == 'trunk' ]]; then
        WP_TESTS_TAG="trunk"
    else
        local latest_json="${WP_CORE_DIR%/}.latest.json" LATEST_VERSION
        download https://api.wordpress.org/core/version-check/1.7/ "$latest_json"
        LATEST_VERSION=$(grep -o '"version":"[^"]*"' "$latest_json" | head -1 | sed 's/"version":"//;s/"//')
        rm -f "$latest_json"
        if [ -z "$LATEST_VERSION" ]; then
            echo "Could not resolve latest WordPress version." >&2
            return 1
        fi
        WP_TESTS_TAG="tags/$LATEST_VERSION"
    fi
}

# ---------------------------------------------------------------------------
# New trees are built in <tree>.partial/tree, marked, and then renamed to
# <tree>. So an interrupted install never leaves a half-done tree at <tree>,
# and st_rm_tree only ever has to delete trees that carry the marker.
# ---------------------------------------------------------------------------
new_partial_dir() {
    local partial="${1%/}.partial"
    # Left over from an interrupted install. It is marked, so st_rm_tree
    # deletes it; anything else at this path is refused. Callers run this
    # function in $(...), where set -e is off, so return on any failure.
    st_rm_tree "$partial" || return 1
    mkdir -p "$partial" || return 1
    st_mark_tree "$partial" || return 1
    printf '%s\n' "$partial"
}

# move_into_place <partial> <tree> — rename <partial>/tree to <tree>. The old
# tree was deleted just before, so <tree> must not exist. If it does, a process
# still writes there (for example WooCommerce's post-install composer of an
# earlier repair, still running), and mv would put the new tree inside that
# folder. So stop instead, also when the folder comes back during the mv.
move_into_place() {
    local partial="$1" tree="${2%/}"
    st_mark_tree "$partial/tree"
    mkdir -p "$(dirname "$tree")"
    if [ -e "$tree" ] || [ -L "$tree" ]; then
        tree_came_back "$tree"
        return 1
    fi
    mv "$partial/tree" "$tree"
    if [ ! -f "${tree}/${ST_TREE_MARKER}" ] && [ -f "${tree}/tree/${ST_TREE_MARKER}" ]; then
        # The new tree went inside the folder: take it back out.
        mv "${tree}/tree" "$partial/tree" || true
        tree_came_back "$tree"
        return 1
    fi
    rm -rf "$partial"
}

tree_came_back() {
    echo "❌ ${1} was deleted for this repair, but something made it again before the new tree was moved there." >&2
    echo "   A process still writes there, for example a composer install of an earlier repair that is still running." >&2
    echo "   The new tree is not used. Stop that process, delete the folder yourself, then run again: rm -rf '${1}'" >&2
}

# ---------------------------------------------------------------------------
# WooCommerce
# ---------------------------------------------------------------------------
install_wc() {
    echo
    echo "------------------------------------------------------------"
    echo "Installing WooCommerce $WC_VERSION → $WC_CLONE_DIR"
    echo "------------------------------------------------------------"

    st_wait_idle "$WC_CLONE_DIR"
    st_rm_tree "$WC_CLONE_DIR"

    # No fallback to the default branch: a version that cannot be cloned (a
    # typo, a network failure) must fail the run rather than quietly test
    # WooCommerce trunk under the requested version's name. In CI that trunk
    # copy would also be cached under the release tag's key.
    local partial
    partial="$(new_partial_dir "$WC_CLONE_DIR")"
    run_quiet "Cloning WooCommerce $WC_VERSION..." \
        git clone --depth=1 --branch="$WC_VERSION" https://github.com/woocommerce/woocommerce.git "$partial/tree"
    move_into_place "$partial" "$WC_CLONE_DIR"

    if [ -f "$WC_DEVELOP_DIR/composer.json" ]; then
        run_quiet "Running WC composer install..." \
            composer install --working-dir="$WC_DEVELOP_DIR" --no-interaction --no-progress --quiet
    fi

    local feature_config="${WC_DEVELOP_DIR}/includes/react-admin/feature-config.php"
    if [ ! -f "$feature_config" ] && [ -f "${WC_DEVELOP_DIR}/bin/generate-feature-config.php" ]; then
        run_quiet "Generating WC feature-config.php..." \
            php "${WC_DEVELOP_DIR}/bin/generate-feature-config.php"
    fi
}

# ---------------------------------------------------------------------------
# WordPress core + test library
# ---------------------------------------------------------------------------
install_wp_core() {
    if [ -f "${WP_CORE_DIR%/}/wp-includes/version.php" ]; then
        return
    fi

    st_wait_idle "$WP_CORE_DIR"
    st_rm_tree "$WP_CORE_DIR"

    # Temporary files next to the tree, not at a fixed $TMPDIR path: two runs
    # installing different WP versions at the same time must not share them.
    local zip="${WP_CORE_DIR%/}.download.zip" partial
    if [ -n "$WP_CORE_ZIP_URL" ]; then
        download "$WP_CORE_ZIP_URL" "$zip"
    elif [[ $WP_VERSION == 'nightly' || $WP_VERSION == 'trunk' ]]; then
        download https://wordpress.org/nightly-builds/wordpress-latest.zip "$zip"
    elif [[ "$WP_VERSION" == 'latest' ]]; then
        download https://wordpress.org/latest.zip "$zip"
    else
        download "https://wordpress.org/wordpress-$WP_VERSION.zip" "$zip"
    fi

    partial="$(new_partial_dir "$WP_CORE_DIR")"
    unzip -q "$zip" -d "$partial"
    mv "$partial/wordpress" "$partial/tree"
    move_into_place "$partial" "$WP_CORE_DIR"
    rm -f "$zip"
}

install_wp_test_suite() {
    if [ ! -f "${WP_TESTS_DIR%/}/includes/functions.php" ]; then
        st_wait_idle "$WP_TESTS_DIR"
        st_rm_tree "$WP_TESTS_DIR"
        # Check out into the partial folder: an interrupted svn co must not
        # leave an includes/ at the tree's path that passes the probes.
        local partial
        partial="$(new_partial_dir "$WP_TESTS_DIR")"
        mkdir -p "$partial/tree"
        svn co --quiet --ignore-externals "https://develop.svn.wordpress.org/${WP_TESTS_TAG}/tests/phpunit/includes/" "$partial/tree/includes"
        svn co --quiet --ignore-externals "https://develop.svn.wordpress.org/${WP_TESTS_TAG}/tests/phpunit/data/" "$partial/tree/data"
        download "https://develop.svn.wordpress.org/${WP_TESTS_TAG}/wp-tests-config-sample.php" \
            "$partial/tree/wp-tests-config-sample.php"
        move_into_place "$partial" "$WP_TESTS_DIR"
    fi

    # The untouched sample is the template for every plugin's own
    # wp-tests-config.php (run-tests.sh). It is never edited in place.
    if [ ! -f "${WP_TESTS_DIR%/}/wp-tests-config-sample.php" ]; then
        download "https://develop.svn.wordpress.org/${WP_TESTS_TAG}/wp-tests-config-sample.php" \
            "${WP_TESTS_DIR%/}/wp-tests-config-sample.php"
    fi
}

install_wp() {
    echo
    echo "------------------------------------------------------------"
    echo "Installing WordPress $WP_VERSION → $WP_CORE_DIR"
    echo "------------------------------------------------------------"

    resolve_wp_tests_tag

    # The installers below keep a WordPress that is already present. On
    # --force start clean, or EXPECTED_WP_VERSION would be ignored and the
    # previous version tested instead. Wait for running suites first.
    if [[ "$FORCE" == "1" ]]; then
        st_wait_idle "$WP_CORE_DIR"
        st_wait_idle "$WP_TESTS_DIR"
        st_rm_tree "$WP_CORE_DIR"
        st_rm_tree "$WP_TESTS_DIR"
    fi

    install_wp_core
    printf "   %-50s✅\n" "WordPress core"
    install_wp_test_suite
    printf "   %-50s✅\n" "WordPress test library"
}

# ---------------------------------------------------------------------------
# Component dispatch
# ---------------------------------------------------------------------------
if [[ "$REPAIR_WC" == "1" || "$REPAIR_WP" == "1" ]]; then
    echo
    # Lock only the trees this repair changes, so a run on another WC (or WP)
    # version is not held up. All of them in one st_lock call: sorted order.
    lock_trees=()
    [[ "$REPAIR_WC" == "1" ]] && lock_trees+=( "$WC_CLONE_DIR" )
    [[ "$REPAIR_WP" == "1" ]] && lock_trees+=( "$WP_CORE_DIR" "$WP_TESTS_DIR" )
    st_lock "${lock_trees[@]}"
    # The probes ran without the lock. Another run may have finished this
    # repair while we waited, so check again before doing it twice.
    if [[ "$FORCE" != "1" ]]; then
        if [[ "$REPAIR_WC" == "1" ]] && st_wc_tree_ok; then
            echo "   ✅ WC tree is ready (set up by another run). Skipping."
            REPAIR_WC=0
        fi
        if [[ "$REPAIR_WP" == "1" ]] && st_wp_trees_ok; then
            echo "   ✅ WP trees are ready (set up by another run). Skipping."
            REPAIR_WP=0
        fi
    fi
    if [[ "$REPAIR_WC" == "1" ]]; then resolve_wc_version; install_wc; fi
    if [[ "$REPAIR_WP" == "1" ]]; then install_wp; fi
    st_unlock
fi

echo
echo "🟢 Test environment repair complete."
