#!/usr/bin/env bash
#
# scenario.sh REPO — the live-updates service on a real machine: the build
# Prepare Host makes, installed by install-live-updates as a systemd unit, and
# spoken to as pages and sites speak to it.
#
# It installs into /opt, /etc and /home/www of the machine it runs on, as root,
# so it runs on a disposable one alone: CI's runner, or a container made for it.

set -Eeuo pipefail

[[ "${GITHUB_ACTIONS:-}" == true || "${DISPOSABLE_MACHINE:-}" == true ]] || {
    echo "This installs a service on the machine it runs on. Set DISPOSABLE_MACHINE=true on one made to be thrown away." >&2
    exit 1
}

REPO="$1"
INSTALLER="${REPO}/infrastructure/scripts/install-live-updates"
UNIT=rateguru-live-updates

passed() { printf 'ok   %s\n' "$*"; }
failed() {
    printf 'FAIL %s\n' "$*" >&2
    journalctl --unit "${UNIT}" --no-pager --lines=40 >&2 || true
    exit 1
}
process() { systemctl show "${UNIT}" --property MainPID --value; }

for site in staging production/tits-guru; do
    mkdir -p "/home/www/rateguru/${site}/shared"
    printf 'APP_KEY=base64:%s\n' "$(head -c 32 /dev/urandom | base64)" > "/home/www/rateguru/${site}/shared/.env"
done

output="$("${INSTALLER}" --apply)" || failed "the service was not installed: ${output}"
grep -q '^LIVE-UPDATES on ' <<<"${output}" || failed "installed, but not on: ${output}"
passed "installed: $(grep '^LIVE-UPDATES' <<<"${output}")"

pid="$(process)"
"${INSTALLER}" --apply >/dev/null || failed "a second run fails"
[[ "$(process)" == "${pid}" ]] || failed "a second run restarted the service"
passed "a second run changes nothing"

: > /opt/rateguru-live-updates/unfinished
! "${INSTALLER}" --verify >/dev/null || failed "a run that was cut off is taken for a finished one"
exec {lock}>>/run/rateguru-live-updates-install.lock
flock -n "${lock}"
! "${INSTALLER}" --apply >/dev/null 2>&1 || failed "two runs at once"
exec {lock}>&-
[[ "$(process)" == "${pid}" ]] || failed "a refused run restarted the service"
"${INSTALLER}" --apply >/dev/null || failed "the run after one that was cut off fails"
[[ "$(process)" != "${pid}" ]] || failed "the process from before the run that was cut off is still there"
pid="$(process)"
passed "one run at a time, and what was cut off is finished"

[[ "$(ps -o user= -p "${pid}")" != root ]] || failed "the service runs as root"
! runuser -u nobody -- cat /etc/rateguru-live-updates/sites.json >/dev/null 2>&1 || failed "anyone can read the sites' secrets"
passed "it runs as an account of its own, and the secrets are root's alone"

python3 "${REPO}/tests/Support/real-live-updates/pages.py" /etc/rateguru-live-updates/sites.json || failed "the pages"

kill -KILL "${pid}"
for _ in $(seq 1 20); do
    sleep 0.5
    ! "${INSTALLER}" --verify >/dev/null 2>&1 || break
done
"${INSTALLER}" --verify >/dev/null || failed "it did not come back after it was killed"
[[ "$(process)" != "${pid}" ]] || failed "it was never killed"
passed "killed, it comes back by itself"
