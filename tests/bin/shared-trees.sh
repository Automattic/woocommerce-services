# shellcheck shell=bash
# shared-trees.sh
#
# Coordinates PHPUnit runs of several WooCommerce extensions that share the
# large WordPress / WP test library / WooCommerce trees under $TMPDIR.
#
# Why: the trees are big (WooCommerce with vendor/ is ~3 GB), so every
# extension reuses the same copy. What must NOT be shared is per-plugin state:
# each plugin has its own DB container and run-tests.sh writes its own
# wp-tests-config.php (see TEST_WP_CONFIG in test-config.sh). So test runs
# never wait for each other. Only a change to a shared tree (first install,
# repair, --force) needs coordination:
#
#   <tree>.lock         Symlink. Its target is "pid|project|time|process start".
#                       Held while a run checks or changes <tree>. `ln -s` is
#                       atomic, so the owner is known as soon as the lock exists.
#   <tree>.users/<pid>  One file per test run that is using <tree> right now.
#   <tree>.users/.used  Touched each time a run registers: the last use of
#                       <tree>, for `run-tests.sh --prune` (st_prune).
#
#   Test run:  lock its trees, check they are healthy, add users/<pid>, unlock
#              (milliseconds). Then run PHPUnit. Remove users/<pid> on exit.
#   Repair:    lock its trees. Before it deletes or replaces a tree, wait until
#              no other live run is in <tree>.users/. Unlock when done.
#
# A run that wants a lock someone else holds prints who holds it and waits in
# the queue. Locks are always taken in sorted path order, so runs that share
# some trees but not others (different WC or WP versions) cannot deadlock.
# A lock or users/ entry whose process is gone is removed automatically.
#
# IMPORTANT: this file must be identical in every repository that shares the
# trees. A copy with a different protocol does not see these locks.
#
# Bash 3.2 compatible (macOS /bin/bash). No flock(1): macOS does not ship it.

TEST_ENV_LOCK_TIMEOUT="${TEST_ENV_LOCK_TIMEOUT:-1800}"
TEST_ENV_LOCK_POLL="${TEST_ENV_LOCK_POLL:-2}"
TEST_ENV_LOCK_NOTE_EVERY="${TEST_ENV_LOCK_NOTE_EVERY:-60}"

# The process that owns locks and users/ entries. run-tests.sh exports its own
# PID, so a repair it starts (a child process) works on its behalf, and the
# entries live exactly as long as the test run.
TEST_ENV_OWNER_PID="${TEST_ENV_OWNER_PID:-$$}"
export TEST_ENV_OWNER_PID

_ST_HELD=""

# Start time of a process. With the PID it identifies the process even after
# the PID is reused. Every copy of this file must compute it the same way,
# and the value must not depend on the caller's TZ, locale or wall clock: a
# run's label is read by other runs, which can have another TZ or LC_ALL.
#   Linux:     field 22 of /proc/<pid>/stat (clock ticks since boot). A clock
#              step (NTP, the WSL resync after sleep) does not change it.
#   elsewhere: `ps -o lstart=` with LC_ALL=C TZ=UTC0 (macOS has no /proc).
# Prints nothing when the start time cannot be read.
# TEST_ENV_START_SOURCE=proc|ps forces one method (used by the self-test).
if [ -z "${TEST_ENV_START_SOURCE:-}" ]; then
    if [ -r /proc/self/stat ]; then TEST_ENV_START_SOURCE="proc"; else TEST_ENV_START_SOURCE="ps"; fi
fi
_st_pid_start() {
    local stat
    if [ "$TEST_ENV_START_SOURCE" = proc ]; then
        stat="$(cat "/proc/$1/stat" 2> /dev/null)" || return 0
        # Field 2 (the process name) can hold spaces and ")": cut after the
        # last ") ". Field 22 is then the 20th field.
        printf '%s\n' "${stat##*) }" | awk '{ if ($20 != "") print "proc:" $20 }'
    else
        LC_ALL=C TZ=UTC0 ps -o lstart= -p "$1" 2> /dev/null | tr -s ' ' | sed 's/^ //; s/ $//'
    fi
}

# Does a process with this PID exist? Used only when its start time cannot be
# read. kill -0 fails for other users' processes, so also look in /proc and ps.
_st_pid_exists() {
    kill -0 "$1" 2> /dev/null && return 0
    [ -d "/proc/$1" ] && return 0
    [ -n "$(ps -o pid= -p "$1" 2> /dev/null)" ]
}

TEST_ENV_OWNER_START="${TEST_ENV_OWNER_START:-$(_st_pid_start "$TEST_ENV_OWNER_PID")}"
export TEST_ENV_OWNER_START

_st_label() {
    printf '%s|%s|%s|%s' "$TEST_ENV_OWNER_PID" "${TEST_ENV_PROJECT:-unknown}" \
        "$(date '+%Y-%m-%d %H:%M:%S')" "$TEST_ENV_OWNER_START"
}

# _st_alive "pid|project|time|start" → 0 if that exact process still runs.
# If a start time is unknown (the label has none, or it cannot be read for the
# PID now), the PID alone decides, and a live PID counts as alive: waiting for
# a stale lock is safer than deleting a tree under a running suite.
_st_alive() {
    local label="$1" pid start now
    pid="${label%%|*}"
    start="${label##*|}"
    case "$pid" in '' | *[!0-9]*) return 1 ;; esac
    [ "$start" != "$label" ] || start=""
    now="$(_st_pid_start "$pid")"
    if [ -n "$now" ] && [ -n "$start" ]; then
        [ "$now" = "$start" ]
        return
    fi
    _st_pid_exists "$pid"
}

# _st_describe "pid|project|time|start" → "project (PID 123, since time)"
_st_describe() {
    local label="$1" pid project since rest
    pid="${label%%|*}"
    rest="${label#*|}"
    project="${rest%%|*}"
    rest="${rest#*|}"
    since="${rest%%|*}"
    printf '%s (PID %s, since %s)' "$project" "$pid" "$since"
}

_st_lock_one() {
    local tree="${1%/}" lock waited=0 next_note=0 owner err
    lock="${tree}.lock"
    if ! err="$(mkdir -p "$(dirname "$tree")" 2>&1)"; then
        echo "❌ Cannot create the folder for ${lock}: ${err}" >&2
        return 1
    fi
    while :; do
        # A lock is always a symlink. `ln -s` would put a link inside an
        # existing folder and report success, so check this first.
        if [ -e "$lock" ] && [ ! -L "$lock" ]; then
            echo "❌ ${lock} exists but is not a lock (a symlink). If no test run uses ${tree}, remove it: rm -rf '${lock}'" >&2
            return 1
        fi
        err="$(ln -s "$(_st_label)" "$lock" 2>&1)" && break
        owner="$(readlink "$lock" 2> /dev/null)" || owner=""
        if [ -z "$owner" ]; then
            # No lock to read. Either its holder released it between our ln
            # and readlink, or ln failed for another reason (for example a
            # folder we cannot write to). Try once more. If there is still no
            # lock, stop with ln's error instead of spinning.
            if [ ! -L "$lock" ] && [ ! -e "$lock" ]; then
                err="$(ln -s "$(_st_label)" "$lock" 2>&1)" && break
                if [ ! -L "$lock" ] && [ ! -e "$lock" ]; then
                    echo "❌ Cannot create ${lock}: ${err}" >&2
                    return 1
                fi
            fi
            continue
        fi
        if [ "${owner%%|*}" = "$TEST_ENV_OWNER_PID" ] && [ "${owner##*|}" = "$TEST_ENV_OWNER_START" ]; then
            # Already ours (a repair started by our own run-tests.sh). The
            # holder that took it releases it, so do not add it to _ST_HELD.
            return 0
        fi
        if ! _st_alive "$owner"; then
            # Remove only the lock we looked at. If another waiter already
            # broke it and took a new one, the target is different now.
            if [ "$(readlink "$lock" 2> /dev/null)" = "$owner" ]; then
                # If it cannot be removed (another user's lock, a folder we
                # cannot write to), stop: retrying would spin forever.
                if ! err="$(rm -f "$lock" 2>&1)"; then
                    echo "❌ Cannot remove the stale lock ${lock}: ${err}" >&2
                    echo "   $(_st_describe "$owner") is no longer running. Remove the lock yourself and run again: rm -f '${lock}'" >&2
                    return 1
                fi
                echo "   ℹ️  Removed a stale lock on ${tree}: $(_st_describe "$owner") is no longer running."
            fi
            continue
        fi
        if [ "$waited" -ge "$next_note" ]; then
            echo "⏳ Waiting in queue (${waited}s): $(_st_describe "$owner") is setting up ${tree}."
            next_note=$((next_note + TEST_ENV_LOCK_NOTE_EVERY))
        fi
        if [ "$waited" -ge "$TEST_ENV_LOCK_TIMEOUT" ]; then
            echo "❌ Gave up after ${waited}s waiting for ${lock}, held by $(_st_describe "$owner")." >&2
            echo "   If that run is stuck, stop it: its lock is released when it exits." >&2
            return 1
        fi
        sleep "$TEST_ENV_LOCK_POLL"
        waited=$((waited + TEST_ENV_LOCK_POLL))
    done
    _ST_HELD="${_ST_HELD}${tree}
"
}

# st_lock <tree>... — lock every tree, in sorted order. Waits while another
# run holds one of them.
st_lock() {
    local tree sorted
    sorted="$(printf '%s\n' "$@" | sed 's:/*$::' | sort -u)"
    while IFS= read -r tree; do
        [ -n "$tree" ] || continue
        _st_lock_one "$tree" || return 1
    done <<EOF
$sorted
EOF
}

# st_unlock — release every lock this process took with st_lock.
st_unlock() {
    local tree owner
    while IFS= read -r tree; do
        [ -n "$tree" ] || continue
        owner="$(readlink "${tree}.lock" 2> /dev/null)" || continue
        if [ "${owner%%|*}" = "$TEST_ENV_OWNER_PID" ] && [ "${owner##*|}" = "$TEST_ENV_OWNER_START" ]; then
            rm -f "${tree}.lock"
        fi
    done <<EOF
$_ST_HELD
EOF
    _ST_HELD=""
}

# st_release_owned <tree>... — release locks held in our owner's name, even if
# a child process took them and died before it could release them.
st_release_owned() {
    local tree owner
    for tree in "$@"; do
        tree="${tree%/}"
        owner="$(readlink "${tree}.lock" 2> /dev/null)" || continue
        if [ "${owner%%|*}" = "$TEST_ENV_OWNER_PID" ] && [ "${owner##*|}" = "$TEST_ENV_OWNER_START" ]; then
            rm -f "${tree}.lock"
        fi
    done
}

# _st_users_dir_ok <dir> — a users/ folder must be a real folder of this user.
# On a shared /tmp another local user could put a symlink there, and the
# entries would then be written to, and deleted from, the folder it points at.
_st_users_dir_ok() {
    if [ -L "$1" ] || { [ -e "$1" ] && [ ! -O "$1" ]; }; then
        echo "❌ ${1} is a symlink or belongs to another user. If no test run uses it, remove it: rm -rf '${1}'" >&2
        return 1
    fi
}

# st_register <tree>... — record that this run uses the trees. Call it while
# holding their locks, after checking they are healthy. It also touches
# <tree>.users/.used, the time of the last use (st_prune). The entries are
# named by PID, and the * glob of their readers does not match .used.
st_register() {
    local tree
    for tree in "$@"; do
        tree="${tree%/}"
        _st_users_dir_ok "${tree}.users" || return 1
        mkdir -p "${tree}.users"
        _st_label > "${tree}.users/${TEST_ENV_OWNER_PID}"
        touch "${tree}.users/.used"
    done
}

# st_unregister <tree>... — remove this run's users/ entry from each tree.
st_unregister() {
    local tree
    for tree in "$@"; do
        rm -f "${tree%/}.users/${TEST_ENV_OWNER_PID}"
    done
}

# st_wait_idle <tree> — wait until no other live test run uses <tree>. Call it
# while holding the tree's lock, right before deleting or replacing the tree.
# New runs cannot register meanwhile, because registering needs the lock.
st_wait_idle() {
    local tree="${1%/}" waited=0 next_note=0 entry label busy
    _st_users_dir_ok "${tree}.users" || return 1
    while :; do
        busy=""
        for entry in "${tree}.users"/*; do
            [ -f "$entry" ] || continue
            [ "${entry##*/}" = "$TEST_ENV_OWNER_PID" ] && continue
            label="$(cat "$entry" 2> /dev/null)" || continue
            if _st_alive "$label"; then
                busy="${busy}      - $(_st_describe "$label")
"
            else
                rm -f "$entry"
            fi
        done
        [ -n "$busy" ] || return 0
        if [ "$waited" -ge "$next_note" ]; then
            echo "⏳ Waiting in queue (${waited}s): ${tree} is in use by running tests. It is replaced when they finish:"
            printf '%s' "$busy"
            next_note=$((next_note + TEST_ENV_LOCK_NOTE_EVERY))
        fi
        if [ "$waited" -ge "$TEST_ENV_LOCK_TIMEOUT" ]; then
            echo "❌ Gave up after ${waited}s waiting for the runs above to finish with ${tree}." >&2
            return 1
        fi
        sleep "$TEST_ENV_LOCK_POLL"
        waited=$((waited + TEST_ENV_LOCK_POLL))
    done
}

# The test DB. Each plugin has its own, but two checkouts of one plugin (a git
# worktree, a review copy) use the same one when they keep the default compose
# project and port, and so do two runs in one checkout. Then the DB repair
# (`down -v`) or the WP test bootstrap of one run deletes the tables of the
# other while it runs. So a run claims its DB first, with two keys: one for
# the compose project and one for the port (see TEST_DB_KEY_* in
# test-config.sh). A key works like a tree: <key>.lock while the claim is
# checked, and <key>.users/<pid> while the run uses the DB. A users entry
# has the run's label on line 1 and its checkout on line 2.
#
# When another live run holds the DB, the run stops at once with exit code
# TEST_ENV_EXIT_DB_BUSY and says which run holds it. It does not wait by
# default: a script or an agent that starts runs one after the other must not
# make a long, silent queue. WC_TEST_DB_WAIT=1 makes it wait instead, for at
# most TEST_ENV_LOCK_TIMEOUT seconds, with a progress line every
# TEST_ENV_DB_NOTE_EVERY seconds. A claim whose run is gone is taken over at
# once, also without WC_TEST_DB_WAIT.
#
# 75 is EX_TEMPFAIL in sysexits.h ("try again later"). PHPUnit exits 0, 1 or
# 2, and a shell uses 126, 127 and 128 + signal, so 75 tells "the DB is busy"
# apart from a test failure.
TEST_ENV_EXIT_DB_BUSY=75
TEST_ENV_DB_NOTE_EVERY="${TEST_ENV_DB_NOTE_EVERY:-30}"

# st_db_claim <checkout> <key>... — register this run on every key, if no
# other live run uses one of them. Otherwise return TEST_ENV_EXIT_DB_BUSY at
# once, or, with WC_TEST_DB_WAIT=1, wait for the other run first. Release
# with st_unregister.
st_db_claim() {
    local where="$1" waited=0 next_note=0 key what other hint label
    shift
    what="The test DB ${WC_TEST_COMPOSE_PROJECT:-?} (port ${TEST_DB_PORT:-${WC_TEST_DB_PORT:-?}})"
    hint="WC_TEST_COMPOSE_PROJECT=${WC_TEST_COMPOSE_PROJECT:-<project>}_2 WC_TEST_DB_PORT=<a free port, for example 4499> composer test"
    while :; do
        st_lock "$@" || return 1
        for key in "$@"; do
            _st_users_dir_ok "${key}.users" || { st_unlock; return 1; }
        done
        _st_db_users "$@"
        if [ -z "$_ST_DB_BUSY" ]; then
            # One label for every key, so other runs see one start time and
            # list this run once (_st_db_users).
            label="$(_st_label)"
            for key in "$@"; do
                # Callers use `st_db_claim … || exit`, so set -e is off here:
                # a run with no claim must not go on. A simple command, not a
                # { } group: bash ignores the ! of a group whose redirect fails.
                if ! mkdir -p "${key}.users" || ! printf '%s\n%s\n' "$label" "$where" > "${key}.users/${TEST_ENV_OWNER_PID}"; then
                    echo "❌ Cannot claim the test DB: cannot write ${key}.users/${TEST_ENV_OWNER_PID}." >&2
                    st_unregister "$@"
                    st_unlock
                    return 1
                fi
            done
            st_unlock
            return 0
        fi
        st_unlock
        other="another test run"
        [ "$_ST_DB_COUNT" -le 1 ] || other="other test runs"
        if [ "${WC_TEST_DB_WAIT:-0}" != 1 ]; then
            {
                echo "❌ ${what} is in use by ${other}: ${_ST_DB_BUSY}."
                echo "   This run stops now with exit code ${TEST_ENV_EXIT_DB_BUSY}. It did not touch the DB. Do one of these:"
                echo "   - Wait until that run ends, then run again."
                echo "   - Run again with WC_TEST_DB_WAIT=1. The run then waits until the DB is free (at most ${TEST_ENV_LOCK_TIMEOUT}s)."
                echo "   - Give this checkout its own DB, to run both at the same time: ${hint}"
            } >&2
            return "$TEST_ENV_EXIT_DB_BUSY"
        fi
        if [ "$waited" -eq 0 ]; then
            echo "⏳ ${what} is in use by ${other}: ${_ST_DB_BUSY}."
            echo "   WC_TEST_DB_WAIT=1 is set, so this run waits until the DB is free (at most ${TEST_ENV_LOCK_TIMEOUT}s). It does not touch the DB before then."
            echo "   To run both at the same time, give this checkout its own DB: ${hint}"
            next_note="$TEST_ENV_DB_NOTE_EVERY"
        elif [ "$waited" -ge "$next_note" ]; then
            echo "⏳ Still waiting for ${_ST_DB_SHORT}, waited ${waited}s."
            next_note=$((next_note + TEST_ENV_DB_NOTE_EVERY))
        fi
        if [ "$waited" -ge "$TEST_ENV_LOCK_TIMEOUT" ]; then
            echo "❌ Gave up after ${waited}s. ${what} is still in use by ${_ST_DB_BUSY}. Exit code ${TEST_ENV_EXIT_DB_BUSY}." >&2
            return "$TEST_ENV_EXIT_DB_BUSY"
        fi
        sleep "$TEST_ENV_LOCK_POLL"
        waited=$((waited + TEST_ENV_LOCK_POLL))
    done
}

# _st_db_users <key>... — find the other live runs registered on the keys, and
# remove the entries of runs that are gone. Sets:
#   _ST_DB_BUSY   "<checkout>, PID <pid>, started <time>" for each run, joined by "; "
#   _ST_DB_SHORT  "<checkout> (PID <pid>)" for each run, joined by "; "
#   _ST_DB_COUNT  the number of runs
# No subshell, so the variables reach the caller.
_st_db_users() {
    local key entry label where pid rest project since one short gone=""
    _ST_DB_BUSY=""
    _ST_DB_SHORT=""
    _ST_DB_COUNT=0
    for key in "$@"; do
        for entry in "${key}.users"/*; do
            [ -f "$entry" ] || continue
            [ "${entry##*/}" = "$TEST_ENV_OWNER_PID" ] && continue
            label="$(sed -n 1p "$entry" 2> /dev/null)"
            where="$(sed -n 2p "$entry" 2> /dev/null)"
            where="${where:-an unknown checkout}"
            pid="${label%%|*}"
            rest="${label#*|}"
            project="${rest%%|*}"
            rest="${rest#*|}"
            since="${rest%%|*}"
            if _st_alive "$label"; then
                one="${where}, PID ${pid}, started ${since}"
                [ "$project" = "${WC_TEST_COMPOSE_PROJECT:-$project}" ] || one="${one}, project ${project}"
                short="${where} (PID ${pid})"
                # The same run is usually on both keys: list it once.
                case "; ${_ST_DB_BUSY}; " in *"; ${one}; "*) continue ;; esac
                _ST_DB_BUSY="${_ST_DB_BUSY:+${_ST_DB_BUSY}; }${one}"
                _ST_DB_SHORT="${_ST_DB_SHORT:+${_ST_DB_SHORT}; }${short}"
                _ST_DB_COUNT=$((_ST_DB_COUNT + 1))
            else
                rm -f "$entry"
                case " ${gone} " in *" ${pid} "*) continue ;; esac
                gone="${gone} ${pid}"
                echo "   ℹ️  Removed a stale claim on the test DB: ${where} (PID ${pid}) is no longer running."
            fi
        done
    done
}

# Every tree this harness creates holds this file. st_rm_tree deletes only
# folders that have it, so a mistyped or inherited WP_TESTS_DIR / WP_CORE_DIR /
# WC_CLONE_DIR (for example someone's own WooCommerce checkout) is never
# deleted. Trees are built in a temporary folder, marked, and then renamed into
# place, so a half-done install never sits at the tree's path unmarked.
ST_TREE_MARKER=".wc-test-env-tree"

# st_mark_tree <dir> — mark <dir> as a tree this harness made.
st_mark_tree() {
    printf 'Made by tests/bin/install-wc-tests.sh (escargot-dev-environment tools/phpunit-test-env). Safe to delete.\n' \
        > "${1%/}/${ST_TREE_MARKER}"
}

# _st_rm_failed <dir> <left> — the reason when rm cannot delete <dir>. The
# rm errors alone ("Directory not empty") do not say why: most often a process
# still writes there, as the composer install of a repair that is still
# running does. <left> is the folder that now holds what is left.
_st_rm_failed() {
    echo "❌ Cannot delete ${1}: rm could not empty it. A process still writes there, most likely the composer install of an earlier repair that is still running." >&2
    echo "   Wait for that process to end, then run again. The next run deletes what is left in ${2}." >&2
}

# _st_rm_trash <dir> — delete what an interrupted st_rm_tree of <dir> left:
# <dir>.trash.* folders that have the marker file or are empty. Any other
# folder with such a name is not ours, and is kept. Returns 1 if one of ours
# cannot be deleted.
_st_rm_trash() {
    local trash
    for trash in "${1}".trash.*; do
        [ -d "$trash" ] && [ ! -L "$trash" ] || continue
        if [ -f "${trash}/${ST_TREE_MARKER}" ] || [ -z "$(ls -A "$trash" 2> /dev/null)" ]; then
            # The tree first: if this delete is interrupted too, the marker
            # is still there for the next run.
            if ! rm -rf "${trash}/tree" || ! rm -rf "$trash"; then
                _st_rm_failed "$trash" "$trash"
                return 1
            fi
            echo "   ℹ️  Removed ${trash}, left by an interrupted delete."
        fi
    done
}

# st_rm_tree <dir> — delete a shared tree, but only if it is missing, empty,
# or has the marker file. The tree is first renamed to a marked
# <dir>.trash.XXXXXX folder next to it (one atomic rename), and deleted there.
# So a delete that is interrupted (Ctrl-C, kill) never leaves a half-deleted
# tree with its marker at <dir>, where the health check would pass it. The
# next st_rm_tree of <dir> deletes what such a delete left.
st_rm_tree() {
    local dir="${1%/}" trash
    if [ -z "$dir" ] || [ "$dir" = "/" ] || [ "$dir" = "${HOME%/}" ]; then
        echo "❌ Refusing to delete '${dir}'." >&2
        return 1
    fi
    _st_rm_trash "$dir" || return 1
    # Callers in $(...) run with set -e off: report a partial delete.
    if [ -L "$dir" ]; then
        rm -f "$dir" || return 1
        return 0
    fi
    [ -e "$dir" ] || return 0
    if [ -z "$(ls -A "$dir" 2> /dev/null)" ] || [ -f "${dir}/${ST_TREE_MARKER}" ]; then
        trash="$(mktemp -d "${dir}.trash.XXXXXX")" || return 1
        st_mark_tree "$trash"
        if ! mv "$dir" "${trash}/tree"; then
            rm -rf "$trash"
            echo "❌ Cannot move ${dir} aside to delete it." >&2
            return 1
        fi
        if ! rm -rf "${trash}/tree" || ! rm -rf "$trash"; then
            _st_rm_failed "$dir" "$trash"
            return 1
        fi
        return 0
    fi
    echo "❌ Refusing to delete ${dir}: it has no ${ST_TREE_MARKER} file, so this harness did not make it." >&2
    echo "   If it is a test tree from an older harness, delete it yourself and run again: rm -rf '${dir}'" >&2
    echo "   If it is your own checkout, point WP_CORE_DIR / WP_TESTS_DIR / WC_CLONE_DIR somewhere else." >&2
    return 1
}

# Health of the shared trees. Used by check-test-env.sh (no lock), by
# install-wc-tests.sh (under lock, to skip a repair another run just did) and
# by run-tests.sh (under lock, before registering).
st_wc_tree_ok() {
    [ -f "${WC_DEVELOP_DIR}/tests/legacy/bootstrap.php" ] \
        && [ -f "${WC_DEVELOP_DIR}/vendor/autoload.php" ] \
        && [ -f "${WC_DEVELOP_DIR}/vendor/yoast/phpunit-polyfills/phpunitpolyfills-autoload.php" ] \
        && [ -f "${WC_DEVELOP_DIR}/includes/react-admin/feature-config.php" ]
}

st_wp_trees_ok() {
    [ -f "${WP_CORE_DIR%/}/wp-includes/version.php" ] \
        && [ -f "${WP_TESTS_DIR%/}/includes/functions.php" ] \
        && [ -f "${WP_TESTS_DIR%/}/wp-tests-config-sample.php" ]
}

# Old trees. Each pinned WC or WP version keeps its own tree (a WC tree is
# about 3 GB), and nothing deletes a tree during a test run. st_prune lists
# them, and deletes old ones only when it is asked to.

# _st_mtime <path> — modification time in epoch seconds (GNU or BusyBox stat,
# then BSD stat on macOS). Prints nothing if the path is missing.
_st_mtime() {
    stat -c %Y "$1" 2> /dev/null || stat -f %m "$1" 2> /dev/null || true
}

# _st_ago <days> — "today", "1 day ago" or "<n> days ago".
_st_ago() {
    case "$1" in
        0) echo "today" ;;
        1) echo "1 day ago" ;;
        *) echo "$1 days ago" ;;
    esac
}

# _st_count <n> <one> <many> — "1 tree", "3 trees".
_st_count() {
    if [ "$1" = 1 ]; then echo "1 $2"; else echo "$1 $3"; fi
}

# _st_live_users <tree> — the number of live runs in <tree>.users/. Read only:
# an entry of a run that is gone is not counted, and it is not removed.
_st_live_users() {
    local entry label n=0
    for entry in "${1}.users"/*; do
        [ -f "$entry" ] || continue
        label="$(cat "$entry" 2> /dev/null)" || continue
        if _st_alive "$label"; then n=$((n + 1)); fi
    done
    echo "$n"
}

# _st_tree_state <tree> <days> <now> — sets _ST_AGE (whole days since the
# last use) and _ST_STATE: "locked", "in use", "old" or "recent".
# The last use is the newest of <tree>.users/.used, the <tree>.users folder
# and the marker file. The folder changes each time a run adds or removes its
# entry, so it also records the use by a 1.0.1 run, which does not touch .used.
# A tree from before .used was added has only the marker: the time it was made.
# A lock that this run holds does not count: _st_prune_one checks the state
# again under its own lock, and must still see a run that registered.
_st_tree_state() {
    local tree="$1" days="$2" now="$3" used dir made owner
    used="$(_st_mtime "${tree}.users/.used")"
    dir="$(_st_mtime "${tree}.users")"
    made="$(_st_mtime "${tree}/${ST_TREE_MARKER}")"
    used="${used:-0}"
    dir="${dir:-0}"
    made="${made:-0}"
    [ "$dir" -le "$used" ] || used="$dir"
    [ "$made" -le "$used" ] || used="$made"
    _ST_AGE=$(( (now - used) / 86400 ))
    owner="$(readlink "${tree}.lock" 2> /dev/null)" || owner=""
    if [ "${owner%%|*}" = "$TEST_ENV_OWNER_PID" ] && [ "${owner##*|}" = "$TEST_ENV_OWNER_START" ]; then
        owner=""
    fi
    if [ -n "$owner" ] && _st_alive "$owner"; then
        _ST_STATE="locked"
    elif [ "$(_st_live_users "$tree")" -gt 0 ]; then
        _ST_STATE="in use"
    elif [ $((now - used)) -gt $((days * 86400)) ]; then
        _ST_STATE="old"
    else
        _ST_STATE="recent"
    fi
}

# st_prune <tree base> [--go] [--days N] — list every tree under <tree base>
# (the default trees, and the pinned ones in wc-test-trees/) with its size,
# its last use, its live users and its lock. It deletes nothing, unless --go
# is given. Then it deletes each tree that no run used for more than N days
# (default 30, or TEST_ENV_PRUNE_DAYS), that no live run uses, and that no
# run has locked. It never follows a symlink, and it never looks outside
# <tree base>. Run it by hand only (`run-tests.sh --prune`): a test run never
# prunes.
st_prune() {
    local base="${1%/}" go=0 days="${TEST_ENV_PRUNE_DAYS:-30}" now tree name kb size list
    local found=0 deleted=0
    shift
    while [ $# -gt 0 ]; do
        case "$1" in
            --go) go=1 ;;
            --days) shift; days="${1:-}" ;;
            --days=*) days="${1#--days=}" ;;
            *)
                echo "❌ Unknown option: $1. Use: run-tests.sh --prune [--go] [--days N]" >&2
                return 2
                ;;
        esac
        [ $# -eq 0 ] || shift
    done
    # At most 6 digits: a bigger number overflows days * 86400, and the cutoff
    # then falls after today, so --go would delete trees used today.
    case "$days" in
        '' | *[!0-9]* | ???????*)
            echo "❌ The number of days (--days or TEST_ENV_PRUNE_DAYS) must be a whole number from 0 to 999999, not '${days}'." >&2
            return 2
            ;;
    esac
    # A leading 0 (08, 09) would make bash read the number as octal and stop.
    days=$((10#$days))
    if [ -z "$base" ] || [ ! -d "$base" ] || [ -L "$base" ]; then
        echo "❌ '${base:-/}' is not a tree folder. Nothing to prune." >&2
        return 1
    fi
    now="$(date +%s)"
    list="${base}/wordpress
${base}/wordpress-tests-lib
${base}/woocommerce"
    if [ -L "${base}/wc-test-trees" ]; then
        echo "⚠️  ${base}/wc-test-trees is a symlink. It is not followed, so the trees in it are not listed."
    else
        for tree in "${base}"/wc-test-trees/*; do
            list="${list}
${tree}"
        done
    fi
    if [ "$go" = 1 ]; then
        echo "Trees in ${base}. Deleting each one that no run used for more than ${days} days:"
    else
        echo "Trees in ${base}. Nothing is deleted. With --go, each one that no run used for more than ${days} days is deleted:"
    fi
    while IFS= read -r tree; do
        name="${tree##*/}"
        case "$name" in
            '*' | *.lock | *.users | *.partial | *.trash.* | *.download.zip | *.latest.json | *.versions.json | *.part.*) continue ;;
        esac
        if [ -L "$tree" ]; then
            echo "   ${tree}: a symlink. Kept, and not followed."
            continue
        fi
        [ -d "$tree" ] || continue
        if [ ! -f "${tree}/${ST_TREE_MARKER}" ]; then
            echo "   ${tree}: no ${ST_TREE_MARKER} file (not made by this harness, or made before 1.0.1). Kept."
            continue
        fi
        found=$((found + 1))
        kb="$(du -sk "$tree" 2> /dev/null | cut -f1)"
        size="$(awk -v k="${kb:-0}" 'BEGIN { if (k >= 1048576) printf "%.1f GB", k / 1048576; else if (k >= 1024) printf "%d MB", k / 1024; else printf "%d KB", k }')"
        _st_tree_state "$tree" "$days" "$now"
        case "$_ST_STATE" in
            locked) echo "   ${tree}: ${size}, last used $(_st_ago "$_ST_AGE"), locked by $(_st_describe "$(readlink "${tree}.lock")"). Kept." ;;
            "in use") echo "   ${tree}: ${size}, last used $(_st_ago "$_ST_AGE"), in use by $(_st_count "$(_st_live_users "$tree")" "test run" "test runs"). Kept." ;;
            recent) echo "   ${tree}: ${size}, last used $(_st_ago "$_ST_AGE"), no live users. Kept." ;;
            old)
                if [ "$go" != 1 ]; then
                    echo "   ${tree}: ${size}, last used $(_st_ago "$_ST_AGE"), no live users. --go deletes it."
                elif _st_prune_one "$tree" "$days"; then
                    deleted=$((deleted + 1))
                    echo "   ${tree}: ${size}, last used $(_st_ago "$_ST_AGE"), no live users. Deleted."
                fi
                ;;
        esac
    done <<EOF
$list
EOF
    [ "$found" -gt 0 ] || echo "   No trees made by this harness."
    [ "$go" != 1 ] || echo "Deleted $(_st_count "$deleted" tree trees)."
}

# _st_prune_one <tree> <days> — delete one old tree, under its lock. It does
# not wait for the lock: a tree that another run has locked is kept. Under
# the lock no run can register, so the state is checked again. Then
# st_rm_tree deletes the tree (only with the marker file, renamed aside
# first, with the leftovers of an interrupted delete), and after it the
# users folder and a marked <tree>.partial.
_st_prune_one() {
    local tree="$1" days="$2"
    # A local copy reaches _st_lock_one too: give up at once, do not wait.
    local TEST_ENV_LOCK_TIMEOUT=0
    if ! st_lock "$tree" > /dev/null 2>&1; then
        st_unlock
        echo "   ${tree}: locked by another run. Kept."
        return 1
    fi
    if ! _st_users_dir_ok "${tree}.users"; then
        st_unlock
        return 1
    fi
    _st_tree_state "$tree" "$days" "$(date +%s)"
    if [ "$_ST_STATE" = "in use" ] || [ "$_ST_STATE" = recent ]; then
        st_unlock
        if [ "$_ST_STATE" = recent ]; then
            echo "   ${tree}: used recently. Kept."
        else
            echo "   ${tree}: in use now. Kept."
        fi
        return 1
    fi
    if ! st_rm_tree "$tree"; then
        st_unlock
        return 1
    fi
    rm -rf "${tree}.users"
    if [ -f "${tree}.partial/${ST_TREE_MARKER}" ]; then
        st_rm_tree "${tree}.partial" || true
    fi
    st_unlock
}
