#!/usr/bin/env bash
# Keep endpoint responses out of public logs, including on errors.
set -euo pipefail
. "$(dirname "$0")/site-job.sh"

fail() {
    echo "::error::$1" >&2
    exit 1
}
[ -n "$KEY" ] || fail "The scheduled job key is unavailable."
out="$RUNNER_TEMP/job.out"
trap 'rm -f "$out"' EXIT

check_daily() {
    job 30 'cron-status.php?daily=1&cron' >/dev/null || fail "Cannot read the daily heartbeat."
    jq -e '.ok == true and (.completedToday | type == "boolean")' "$out" >/dev/null 2>&1 ||
        fail "The heartbeat response is invalid."
}

verify_outcomes() {
    jq -e '(.failed // 0) == 0' "$out" >/dev/null || fail "An individual daily job needs attention. Open Manage → Status."
    jq -e '.restored != false' "$out" >/dev/null || fail "The latest critical data restore could not be confirmed."
    jq -e '.offsite != false' "$out" >/dev/null || fail "No current encrypted backup was confirmed by email or verified storage."
}

check_daily
if jq -e '.completedToday' "$out" >/dev/null; then
    verify_outcomes
    if [ "${WATCHDOG:-false}" = true ]; then
        jq -e '.hostToday != false' "$out" >/dev/null || fail "Automation completed via recovery. The host scheduler did not check in."
    fi
    echo "Daily automation already completed today (UTC)."
    exit 0
fi
if [ "${WATCHDOG:-false}" = true ]; then
    fail "Daily automation is overdue. Check the host scheduler and the GitHub recovery workflow."
fi
if [ "${CHECK_ONLY:-true}" != false ]; then
    echo "No completion recorded today (UTC). Check only, no jobs started."
    exit 0
fi

# After a timeout the PHP process may still be running. Never resubmit here.
job 2700 'cron.php?fallback=1&cron' >/dev/null ||
    fail "Daily automation did not confirm completion. Check the CHB activity log."
jq -e '.ok == true and ((.skipped == "already-ran" and .ran == 0) or
    ((.ran | type == "number") and .ran > 0 and .failed == 0))' "$out" >/dev/null 2>&1 ||
    fail "Daily automation returned an unexpected result or a job failed. Check the CHB activity log."
check_daily
jq -e '.completedToday' "$out" >/dev/null || fail "Daily automation did not save its heartbeat."
verify_outcomes
echo "Daily automation completed and its heartbeat is verified."
