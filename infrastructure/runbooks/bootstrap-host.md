# Bootstrap host

This runbook covers the clean-VPS bootstrap scripts:

- `infrastructure/scripts/bootstrap-host` — Phase 5 slice 5.5, the one
  canonical host-bootstrap entry point (see its own section below);
- `infrastructure/scripts/bootstrap-host-preflight` — Phase 5 slice 5.1,
  the read-only host contract inspection;
- `infrastructure/scripts/install-bootstrap-runtime` — Phase 5 slice 5.2,
  the reproducible base/runtime package installation (see its own section
  below);
- `infrastructure/scripts/install-bootstrap-host-layout` — Phase 5 slice
  5.3, the users/groups/filesystem bootstrap (see its own section below).

## Slice 5.5: bootstrap-host — the canonical entry point

`infrastructure/scripts/bootstrap-host` sequences the authoritative Phase 5
slices in their only valid dependency order:

```text
clean/prepared Ubuntu 22.04 host
  → 5.2 install-bootstrap-runtime      (runtime/packages)
  → 5.3 install-bootstrap-host-layout  (users/groups/filesystem)
  → 5.4 install-bootstrap-services     (services/configuration)
  → bootstrap-host-preflight --check   (final bootstrap readiness)
```

The operator no longer needs to know which individual slice installer to
run next. Each child installer remains authoritative for its own contract —
`bootstrap-host` owns **orchestration only**: ordering, per-slice status,
fail-fast behavior and the final readiness aggregation. There is no
`--force`, no `--skip`, no `--continue-on-error`: if a host is
unsafe/incompatible, the owning child fails and the orchestrator stops.

It is executed **from the bootstrap repository checkout** used to construct
the host (children are resolved as canonical siblings of the script's own
location) — never from `/home/www/rateguru/current` (a clean server has no
deployment) and never from `/home/www/rateguru/bin` (which only exists
after 5.4 installs the operational bundle). It is deliberately **not**
installed into the operational bundle and the deploy user gets no sudo
path to it: only root/operator runs it, from the checkout.

### Real staging acceptance — passed

The staging host was already largely compliant, so this acceptance
exercised the convergent path rather than a build: `bootstrap-host`
detected operational-bundle drift left by deployment changes that had
landed since the bundle was last installed, and `bootstrap-host --apply`
converged only that slice — 5.2 and 5.3 SKIPped on their own passing
`--verify`, 5.4 applied and then verified. The final
`bootstrap-host-preflight` passed, `bootstrap-host --verify` passed, and a
second `bootstrap-host --apply` was fully idempotent: every slice SKIPped,
nothing mutated. Staging stayed healthy throughout.

The clean-host half of the proof is slice 5.6, below.

### Usage

All modes require root.

**Existing host** (e.g. today's compliant staging) — the whole flow:

```bash
sudo infrastructure/scripts/bootstrap-host --check
sudo infrastructure/scripts/bootstrap-host --apply
sudo infrastructure/scripts/bootstrap-host --verify
```

**Clean host** — the same three commands, with one operator step in the
middle: `--check` first tells you how far the host is from the full
pipeline (see the dependency-aware output below), you supply the external
prerequisites the report and [`bootstrap-services.md`](bootstrap-services.md)
name (TLS material, the Basic Auth htpasswd), then `--apply` converges
5.2 → 5.3 → 5.4 and `--verify` gates the result. Nothing about the command
sequence changes between a clean and an existing host — that is the point
of the orchestrator.

- `--check` — strictly read-only and **dependency-aware**: "how far is this
  host from satisfying the full bootstrap pipeline?". Runs each child's own
  `--check` in order and reports `PASS` / `NEEDS_APPLY` / `BLOCKED` per
  slice. On a completely clean host that reads:

  ```text
  PHASE 5.2 runtime/packages
    NEEDS_APPLY — slice contract not satisfied
  PHASE 5.3 users/groups/filesystem
    BLOCKED until Phase 5.2 is satisfied
  PHASE 5.4 services/configuration
    BLOCKED until Phase 5.3 is satisfied
  FINAL PREFLIGHT
    BLOCKED until Phase 5.4 is satisfied

  BOOTSTRAP READY: NO
  ```

  A slice whose prerequisite is unsatisfied is `BLOCKED` rather than being
  misjudged on a host its prerequisite has not prepared. The first
  unsatisfied slice's own concise summary is shown (with a pointer to the
  child's full report) — the failing slice is never hidden.
- `--apply` — **convergent, not one giant transaction**. Per slice: run the
  authoritative child `--verify`; if it already passes, `SKIP` (no child
  apply); otherwise run the child's own `--apply` (its transaction, its
  rollback, its streamed diagnostics) and require its `--verify` to pass
  before the next slice. On today's compliant staging this skips all three
  slices, mutates nothing, and ends with a passing preflight — twice.
- `--verify` — read-only: every child `--verify` must pass, then the final
  preflight must pass.

`--check` and `--verify` are read-only all the way down, not just at this
level. In particular the Phase 5.4 child verifies mail capture through
`verify-mail-capture --read-only`, never its default `--e2e` mode — which
sends real mail, deletes messages and stops/starts
`staging-mailtrap-local.service`. It verifies the mail gateway the same way,
through `install-mail-gateway --verify`, never `verify-mail-gateway --e2e` —
which submits mail through every listener and stops and starts Mailpit.
Running either full mail acceptance is an explicit operator command (see
[`mail-capture.md`](mail-capture.md) and [`mail-gateway.md`](mail-gateway.md));
no `bootstrap-host` mode ever triggers it, including `--apply`.

### Safe interruption and re-run

Any child failure stops the run immediately — later slices are never
attempted — and safely converged earlier slices are **never rolled back**
(there is deliberately no destructive global rollback; installed packages
and created identities are persistent host state). Fix the surfaced
problem, then re-run `bootstrap-host --apply`: already-satisfied slices are
skipped and the run resumes at the failing slice. Example: 5.2 and 5.3
converge, then 5.4 stops because a TLS prerequisite is missing
(`EXTERNAL PREREQUISITE MISSING`) — supply the material, re-run, and the
apply skips 5.2/5.3 and completes 5.4.

Ctrl+C terminates the orchestration without continuing downstream slices;
the interrupted child's signal-derived exit status is propagated, never
reinterpreted as a contract failure. Long child verifications announce
themselves first (the 5.4 verification runs several child contract verifies
and takes noticeable time — all of them read-only).

### External material is never generated

`bootstrap-host` never creates `.env`, `authorized_keys`, `rclone.conf`,
TLS private keys/certificates, htpasswd files or database passwords — and
never provisions databases/roles or planned targets (a planned target stays
untouched). When a child requires external material, the child's own
failure is surfaced and the bootstrap is safely re-runnable after the
operator supplies it. The documented supply points are in
[`bootstrap-services.md`](bootstrap-services.md).

### PRE_DEPLOY: host bootstrap completes before the first release

A correctly bootstrapped host that has never received a release is in the
legitimate **PRE_DEPLOY** state (see the shared model in
[`bootstrap-services.md`](bootstrap-services.md)): `bootstrap-host
--verify` and the final preflight pass with the absent `current` and the
deploy-time secret material reported `DEFERRED`, never `MISSING`.
`bootstrap-host` does **not** deploy an application — no artifact, no
release, no `current` switch, no migration. The separate existing `deploy`
operation performs the PRE_DEPLOY → DEPLOYED transition, and since slice 5.5
it also owns the queue transition, immediately after the atomic `current`
switch and the HTTP health check and before the success record. Which action
is correct depends on the worker's state *before* the deployment:

- **The worker was not running** (first deploy after a PRE_DEPLOY bootstrap,
  or one an operator stopped): the registry-declared program is activated via
  `supervisorctl reread`/`update` (plus `start` when needed), scoped to
  exactly that program group, and must reach RUNNING. No `queue:restart`
  follows — the process was just started against the new `current`, so it
  already booted the new release.
- **The worker was already running** (every normal deployment): no
  reread/update/start churn merely because a deployment happened. Instead
  `php artisan queue:restart` is **mandatory** — Laravel workers are
  long-lived and keep the code they booted with, so a worker that never
  receives the signal keeps serving the old release indefinitely. A restart
  signal that cannot be written fails the deployment; it is not a warning,
  and no success history is recorded.

Immediate PID turnover is deliberately **not** a deployment condition:
Laravel's restart is graceful, so a worker finishes its current job before
exiting, and **Supervisor performs the eventual process replacement**. What
is required is that the signal was written and the program is still
operational.

Recovery stays coherent with whichever of those happened. A failed first
deployment stops the worker it activated, so nothing runs against a `current`
recovery removed. A failure after a successful restart signal restores the
old `current` and then re-issues the signal *from the restored release*, so
the workers end up matching the release actually being served. Unrelated
Supervisor programs are never touched. Phase 5.6 exercises all of it, in
sequence, on a real clean VPS.

## Slice 5.1: bootstrap-host-preflight

**This slice cannot bootstrap a server.** It is strictly read-only: it never
installs packages, never adds repositories or GPG keys, never creates users
or directories, never `chown`s/`chmod`s, never writes configuration, never
starts/stops/reloads services, never touches firewall rules, and never calls
any of the existing mutating installers. Its whole job is to define and
validate the host contract that later Phase 5 slices (5.2–5.6, see
`ROADMAP.md`) will satisfy.

## Usage

```bash
# Gate: exit 0 only when the host already satisfies every mandatory
# prerequisite (no MISSING, no CONFLICT items).
infrastructure/scripts/bootstrap-host-preflight --check

# Inventory: the same full host state, plus the intended bootstrap action
# for every unsatisfied item. Exits 0 even on a completely clean host.
infrastructure/scripts/bootstrap-host-preflight --report
```

Both modes print the same grouped report — `HOST`, `TOOLS`, `SERVICES`,
`USERS/GROUPS`, `FILESYSTEM`, `NETWORK`, `SECRETS REQUIRED LATER`,
`SUMMARY` — with each item classified `PASS`, `MISSING`, `WARN`,
`CONFLICT` or `DEFERRED`, ending with:

```text
Bootstrap host preflight:
PASS: 28
MISSING: 14
WARN: 3
CONFLICT: 0
DEFERRED: 5

HOST BOOTSTRAP READY: NO
APPLICATION READY: DEFERRED — no release has been deployed (PRE_DEPLOY)
```

That is the summary shape of a host with no release yet — a clean host has
no `current`, so it is PRE_DEPLOY and the five deferrals are the absent
`current` plus the four deploy-time secrets. A DEPLOYED host prints the
single strict `HOST READY: YES/NO` line instead; see the section below.

Either shape uses the same gate: readiness requires zero `MISSING` and zero
`CONFLICT` items, and `--check` exits 0 exactly when that holds. `WARN` and
`DEFERRED` never block. A missing prerequisite is never individually fatal —
every section always prints, so a clean host produces a complete inventory of
what Phase 5 has to build rather than an early abort.

### PRE_DEPLOY vs DEPLOYED (slice 5.5)

The preflight applies the exact target-state model slice 5.4 established
(see [`bootstrap-services.md`](bootstrap-services.md)) — never a second
slightly-different interpretation. For an active target:

- **PRE_DEPLOY** — `TARGET_ROOT/current` is truly absent: legitimate before
  the first application release. The absent `current` is `DEFERRED`
  ("first immutable deployment has not happened yet"), **not** `MISSING`,
  and the deliberately-external deploy-time material (`shared/.env` with
  its database credentials, the deploy `authorized_keys`, `rclone.conf`)
  is `DEFERRED — REQUIRED BEFORE FIRST DEPLOY`. Host bootstrap readiness
  is judged separately from first-deploy readiness, and the summary reads:

  ```text
  HOST BOOTSTRAP READY: YES
  APPLICATION READY: DEFERRED — no release has been deployed (PRE_DEPLOY)
  ```

  `--check` exits 0 for a correctly bootstrapped PRE_DEPLOY host whose only
  remaining items are legitimate deferrals. External material Phase 5.4
  itself requires to activate committed host configuration — TLS
  certificates and the Basic Auth htpasswd — remains a hard prerequisite:
  `MISSING` when absent, in every state.
- **DEPLOYED** — `current` resolves to a valid immutable release directly
  under `releases/`: the strict `HOST READY: YES/NO` contract applies,
  unchanged from what today's staging host produces (absent secret material
  is `MISSING` again).
- **BROKEN** — a dangling `current`, a non-symlink `current`, one resolving
  outside `releases/` or to a non-directory is `CONFLICT` in both modes —
  `DEFERRED` never hides a broken present `current`, and no fake
  release/current is ever fabricated.

Root is not required, but some root-only paths (`/root/.config/rclone`,
Let's Encrypt keys) cannot be distinguished from absent without it — those
items degrade to `WARN` when not running as root. Run as root on a real host
for the complete picture.

## The two situations it serves

- **Clean host:** almost everything reports `MISSING`; `--report` doubles as
  the work list for slices 5.2–5.4.
- **Current staging host:** the existing installation is recognized as
  present (`PASS`) — running services, occupied ports owned by those
  services, existing users, the installed operations bundle — never
  misreported as conflicts.

## Supported host contract

Only the RateGuru staging VPS baseline, exactly: **Ubuntu 22.04** with
apt/dpkg and systemd. Any other OS family **and any other Ubuntu release**
are both `CONFLICT` — the supported set is never silently expanded. Moving
the baseline is a deliberate edit to `SUPPORTED_OS_VERSION_ID` in the
script (and its test fixtures). This script deliberately does not pretend
to support arbitrary Linux distributions.

The preflight itself has no hard startup dependency beyond bash and the
POSIX base tools: on a clean host without `jq` the report still runs to
completion — `tool:jq` is reported `MISSING`, the target-derived parts of
the contract (per-target users/groups, filesystem paths, PHP-FPM sockets,
secret material) are explicitly reported as not evaluable until `jq` is
installed, and everything that needs no registry parsing still runs. Target
values are never invented.

## What is inspected

- **HOST** — os-release ID/version, architecture, effective UID, systemd,
  apt/dpkg, hostname, kernel, available disk for `/`, `/home`, `/var`
  (where distinct mounts), memory, swap, timezone (UTC expected, never
  changed), IPv4 loopback, DNS resolution.
- **TOOLS** — the canonical CLI inventory derived from the committed
  scripts' actual usage (`REQUIRED_TOOLS` arrays and `*_BIN` defaults in
  deploy, rollback, cleanup, backup, restore-test, the offsite scripts,
  backup-cycle, and every installer). Each is classified required base,
  runtime/service, or optional development/validation — ShellCheck and
  actionlint are never production runtime requirements and only ever `WARN`.
  `tool:rclone` remains required (absence is `MISSING`) but is probed as the
  slice 5.2 **managed external runtime binary** pinned by
  `infrastructure/config/external-runtimes/versions.env` — Ubuntu/dpkg
  package ownership is deliberately never required, and remediation is the
  slice 5.2 installer's verified-download path, never apt.
- **SERVICES** — nginx, the PHP-FPM service named by the committed
  `deployment.conf` template, cron, PostgreSQL, Redis, Supervisor: each
  reported `missing` / `installed-stopped` / `installed-not-enabled` /
  `installed-running`, never started, enabled or reloaded. Only
  `installed-running` — active *and* enabled — is `PASS`; each of the other
  three is `MISSING` and therefore blocks readiness, which is the same
  contract `install-bootstrap-services` enforces when it reports
  "active but not enabled" and "enabled but not active" as `MISSING`. A unit
  that is running and not enabled is a host one reboot away from losing that
  service, and for cron that means losing every `/etc/cron.d` schedule at
  once. The staging mail capture (`staging-mailpit`,
  `staging-mailtrap-local`) is detected separately and labeled
  `shared-host-service` — it belongs to the shared staging environment, not
  to a RateGuru target.
- **USERS/GROUPS** — root, www-data, postgres, the per-target runtime and
  deploy accounts from the source registry, the mail-capture accounts, the
  runtime/code groups, and the two repo-required membership relations —
  both readers of immutable release code, which is owned
  `deploy_user:code_group` mode `0750`/`0640` and therefore reachable only
  through that group: the **runtime user** (PHP-FPM and the queue worker
  execute the application) and **www-data** (Nginx workers traverse the
  release tree and stat/read `public/index.php` themselves, before FastCGI
  is involved, because the vhost serves `root <target>/current/public` with
  `try_files`). A host missing the second relation answers every request
  with 404 and logs `stat() ... failed (13: Permission denied)`.
  The managed per-target accounts additionally carry the slice 5.3 identity
  metadata contract, asserted in tested parity with
  `install-bootstrap-host-layout`: the runtime account must hold the
  non-login `/usr/sbin/nologin` shell (historic home not asserted), and the
  deploy account must hold its exact canonical `/home/<deploy_user>` home
  plus `/bin/bash`. Drift is `CONFLICT` (operator review — never mutated by
  preflight). Names and relations are the contract — no accidental numeric
  UID/GID is ever asserted.
- **FILESYSTEM** — the runtime tree (`/home/www/rateguru` and its
  config/bin/backups/run subtrees), the sixteen files
  `install-target-operations` manages, the per-target tree derived from the
  **source registry** (application root, `releases`, `shared`,
  `shared/storage`, the `current` symlink, `locks`, `deployments`, the
  deploy home and its `.ssh`, incoming artifacts — never an assumed
  `/home/www/rateguru/current`), `/var/log/rateguru`, the perimeter
  files (wrappers, sudoers, cron, sshd config), and installed service
  configuration. The per-target owners, groups and modes are asserted
  **authoritatively as the slice 5.3 structural contract** (target root
  `root:root 0755`; `releases`/`locks`/`deployments`
  `deploy_user:code_group 2750`; `shared` and `shared/storage`
  `runtime_user:runtime_group 2770`; incoming `deploy_user:deploy_user
  0750`; deploy home owned by the deploy user with no group/other write;
  `.ssh` `0700`; `/var/log/rateguru` `root:root 0750`), so the preflight
  and `install-bootstrap-host-layout` can never disagree. `current` stays
  deployment-owned and reports as `DEFERRED` (PRE_DEPLOY) until a real
  deployment creates it — a broken present `current` is `CONFLICT`.
  Each item: absent/present, type, owner/group, mode, and
  symlink state where relevant. Large backup/storage trees are never
  recursively scanned — one `stat` per path.
- **NETWORK** — listeners on 80/443, PostgreSQL, Redis, the Mailpit and
  Mailtrap Local SMTP/HTTP ports, the per-target PHP-FPM socket and the
  Supervisor control socket. `free` and `occupied by the expected running
  service` both `PASS`; anything else occupying an expected port is
  `CONFLICT` (`occupied/unknown`). Processes are never killed.
- **SECRETS REQUIRED LATER** — whether later bootstrap will need manual
  secret material: the per-target `shared/.env` (which also carries the DB
  credentials for the registry's application role), the deploy user's
  `authorized_keys`, `rclone.conf`, the Basic Auth htpasswd, and TLS
  certificates. **Presence by `stat` only — content is never read,
  validated, or printed.** The first three are deploy-time material —
  `DEFERRED` on a PRE_DEPLOY host, `MISSING` on a DEPLOYED one — while the
  TLS/Basic Auth material Phase 5.4 hard-requires stays `MISSING` when
  absent in every state (see the PRE_DEPLOY section above).

## Source vs runtime registry

The repository's `infrastructure/config/deployment-targets.json` is the
bootstrap **source of truth**, validated through the standalone `targets`
CLI (which needs no installed `deployment.conf` — the preflight never
sources `common` for the same reason: `common` aborts on a host where
nothing is installed yet). If the runtime registry
(`/home/www/rateguru/config/deployment-targets.json`) exists it is compared
byte-for-byte: parity is `PASS`, drift is `WARN`, and the runtime file is
never modified. The committed `deployment.conf.example` template gets the
identical treatment against the installed `deployment.conf`.

## Test overrides

Every host probe (os-release, meminfo, passwd/group, timezone, the systemd
runtime directory, the tool lookup PATH, and the systemctl/ss/df/ip/getent/
stat binaries) can be redirected through `RATEGURU_PREFLIGHT_*` environment
variables — but only alongside `RATEGURU_ALLOW_TEST_OVERRIDES=true`, the
same gate `common` and every operational script already enforce. Production
execution ignores all of them. This is what lets
`tests/Feature/Architecture/BootstrapHostPreflightTest.php` prove clean-host,
compliant-host, wrong-OS, port-conflict and drift behavior without the CI
host running nginx, PostgreSQL or even systemd.

## Slice 5.2: install-bootstrap-runtime

`infrastructure/scripts/install-bootstrap-runtime` reproducibly installs the
base/runtime package layer on the exact supported baseline. Its scope is
repositories and packages only — nothing else.

### Usage

```bash
# Read-only contract validation plus the intended --apply action for every
# unsatisfied item. Never runs apt-get. Exit 0 only when already satisfied.
infrastructure/scripts/install-bootstrap-runtime --check

# Root only. Idempotently configures the two RateGuru-owned repositories,
# installs missing required packages, ends with the full --verify report.
infrastructure/scripts/install-bootstrap-runtime --apply

# Read-only contract gate: exit 0 only when every repository, package,
# binary, PHP module and client-version requirement holds.
infrastructure/scripts/install-bootstrap-runtime --verify
```

### The proven staging baseline

The contract reproduces what the real staging VPS runs, inspected directly:

- **Ubuntu 22.04 (jammy), x86_64** — the exact OS pin is shared with the
  preflight (architecture tests keep the two scripts in parity); any other
  family, release or architecture fails closed before any mutation.
- **PHP 8.5 (CLI + FPM)** from the Ondřej Surý PPA
  (`ppa.launchpadcontent.net/ondrej/php/ubuntu jammy`) — Ubuntu 22.04's
  base repository has no PHP 8.5.
- **PostgreSQL 18** from PGDG (`apt.postgresql.org jammy-pgdg`) — the
  staging packages identify as `18.x-1.pgdg22.04+1` — with
  `postgresql-18-roaringbitmap` from the same repository, the extension
  Analytics keeps each day's people in. It needs no preloading and no
  restart; `install-target-database` creates it in each target's database.
  `pg_stat_statements` comes with `postgresql-18` itself (PGDG builds the
  contrib modules into it); the PostgreSQL settings preload it, which takes
  one restart of the cluster (see
  [bootstrap services](bootstrap-services.md#postgresql-settings)).
- **Nginx, Redis, Supervisor** and every base utility (including `unzip`,
  which extracts the pinned rclone release archive, `bind9-dnsutils` and
  `openssl`, whose `dig` and `openssl` the read-only mail identity
  verification uses, and `procps`, whose
  `pgrep` slice 5.4 uses to find the running Nginx workers whose
  supplementary groups it verifies) from the Ubuntu 22.04 distribution
  repository.
- **rclone as a managed external runtime binary** — not an Ubuntu package;
  see the dedicated section below.

Exact patch versions (PHP 8.5.8, PostgreSQL 18.4, nginx 1.18.0, redis
6.0.16, supervisor 4.2.1 as observed) deliberately **float with security
updates**: the contract is PHP series 8.5 and PostgreSQL major 18, and the
Ubuntu jammy package family for everything else. No external repository is
ever introduced to chase an incidental patch version.

### The PHP security floor

PHP has one exception to floating: a **security floor**, `PHP_MIN_VERSION` in
`install-bootstrap-runtime`, currently **8.5.13**. It is not a pin — every
later 8.5 release passes — but anything below it is a `CONFLICT` for both the
CLI and the FPM binary, so `--check`, `--verify`, `prepare-host --verify`,
`verify-infrastructure` and every installer that gates on the runtime refuse
the host. There is no option to run below it.

Why 8.5.13: php.net released it on 2026-11-19 with the fixes for the
security flaws found after 8.5.12, among them **CVE-2026-129289**, request
smuggling through PHP-FPM, and remote code execution in session handling.
8.5.12 (2026-10-22) had fixed two critical, unauthenticated remote code
execution flaws in the core:

- **CVE-2026-109618** ([GHSA-w8hw-w9fx-j79w](https://github.com/php/php-src/security/advisories/GHSA-w8hw-w9fx-j79w))
  — RCE via OOM corruption: out-of-memory handling can interrupt PHP while
  request data is half-initialized, for example while a multipart body is
  parsed, and request cleanup then trusts it.
- **CVE-2026-109619** ([GHSA-6wmf-4rv5-p3rp](https://github.com/php/php-src/security/advisories/GHSA-6wmf-4rv5-p3rp))
  — RCE via stale global state: state owned by one request survives its
  memory and is used by the next request the same worker handles.

PHP-FPM serves the public site, so every earlier 8.5 release is exposed. The
application enforces the same number: `composer.json` requires `php ^8.5.13`,
and Composer's platform check stops every request and every artisan command of
a build on an older PHP.

`--apply` meets the floor itself (`reconcile_php_security_floor`), the way it
meets nginx's: when PHP is below it, it runs `apt-get update`, upgrades the
installed `php8.5-*` packages the installer requires (`--only-upgrade`, the
host's `php.ini` files kept, needrestart only listing), checks `php-fpm8.5 -t`,
restarts `php8.5-fpm`, and restarts every supervisor program whose process still
runs the replaced PHP binary — the queue workers and the Nightwatch agent;
supervisor stops them the way it always does, so a worker finishes its job
first. The scheduler starts a fresh process every minute and needs nothing. A
configuration that fails `php-fpm8.5 -t` leaves PHP-FPM running as it is and
fails the run. The next run finishes it without any state kept in between:
`php-processes` is a `CONFLICT` while PHP-FPM's master or a supervised PHP
worker still runs a binary the kernel shows as deleted, and `--apply` restarts
them, with no apt call.

**Order matters when the floor rises.** A build requiring the new PHP fails
every request on a host still below it. So: merge, run **Prepare staging
host** (the shared machine upgrades, both targets), check **Verify staging
infrastructure**, and only then deploy the build. When the next PHP security
release comes, raise `PHP_MIN_VERSION` and the `php` requirement in
`composer.json` together (a test keeps them equal). Never lower the floor.

### The nginx security floor

Nginx has a floor too: `NGINX_MIN_PACKAGE_VERSION` in
`install-bootstrap-runtime`, currently **1.18.0-6ubuntu14.24**. Unlike PHP's it
is an **Ubuntu package revision**, read from dpkg, because Ubuntu fixes nginx
without changing the upstream number: a patched build and an exploitable one
both answer `nginx/1.18.0 (Ubuntu)`, so `nginx -v` cannot tell them apart. It is
read from the `nginx` package the installer already requires: on jammy that
package requires its server (`nginx-core` by default) at exactly its own
version, so its version is the binary's.

Why 1.18.0-6ubuntu14.24: on 2026-11-18 nginx released 1.30.7 and 1.31.9 with
fixes for ten flaws, and Ubuntu carried the ones jammy is exposed to into
14.23 (2026-11-19, USN-9159-1) and 14.24 (2026-11-20, USN-9182-1):

- **CVE-2026-123007** — HTTP/2 flow-control memory corruption that can run
  code (CVSS 4.0 9.2, critical). It needs nothing but HTTP/2, which the sites
  serve: the staging vhosts say `http2`, and on 1.18 that turns HTTP/2 on for
  every server on the port.
- **CVE-2026-123633** — an HTTP/2 use-after-free.
- **CVE-2026-118899** — an endless loop reading a request body over TLS 1.3,
  which the listeners enable (fixed in 14.24, hence the floor).

Only the jammy series `1.18.0-6ubuntu*` is accepted. An nginx from another
source numbers its releases differently — nginx.org's 1.30.6 sorts above every
1.18.0 build and is still exposed — so it is a `CONFLICT`, never a pass, and is
never replaced. Its package is itself named `nginx`, which is why the floor
reads that package: requiring `nginx-core` instead would have had apt install
it by removing the foreign nginx.

Unlike PHP's, this floor is met by `--apply`: when `nginx` is below it,
`install-bootstrap-runtime --apply` runs `apt-get update`, upgrades exactly
`nginx nginx-core nginx-common` (`--only-upgrade`, the host's configuration
files kept, needrestart only listing), checks `nginx -t` and restarts nginx onto
the new binary — a moment's interruption of every site on the machine, once.
A configuration that fails `nginx -t` leaves the running nginx untouched and
fails the run. The next run finishes it without any state kept in between: a
running nginx whose executable the kernel shows as deleted still runs the
binary an upgrade replaced, so the report calls it a `CONFLICT` and `--apply`
restarts it (again only after `nginx -t`). A stopped nginx is not started here;
`install-bootstrap-services` starts it as a base service. So the hosts are upgraded through the ordinary workflows:
**Prepare staging host** (from `develop`) converges the shared machine, nginx
included, and **Verify staging infrastructure** / **Verify production
infrastructure** report `nginx-version` with the installed revision. A host
below the floor fails every verification until Prepare has run.

When the next Ubuntu nginx security update comes, raise
`NGINX_MIN_PACKAGE_VERSION` (a test keeps it inside the series and at or above
14.24) and run Prepare. Never lower the floor.

**Node.js, npm and Composer are intentionally absent.** GitHub Actions
builds the immutable application artifact (`composer install --no-dev`,
`npm ci`, `npm run build`; `vendor/` and `public/build` ship inside the
artifact), so the application host never builds anything and the bootstrap
contract excludes those toolchains on purpose.

### Repository ownership and key handling

The installer manages exactly two apt sources, written as deb822
`.sources` files with dedicated keyrings:

- `/etc/apt/sources.list.d/rateguru-php.sources` +
  `/etc/apt/keyrings/rateguru-php.gpg`
- `/etc/apt/sources.list.d/rateguru-pgdg.sources` +
  `/etc/apt/keyrings/rateguru-pgdg.gpg`

Keys are fetched over HTTPS only and installed only after the downloaded
material contains exactly one primary key whose fingerprint matches the pin
embedded in the script; keyring and sources files are staged and renamed
into place atomically, and a failed repository aborts the run before any
package installation. `apt-key` is never used.

Because a genuinely minimal Ubuntu 22.04 host has neither curl nor gnupg,
`--apply` first installs the bootstrap repository tooling
(`ca-certificates`, `curl`, `gnupg`) from the host's **existing Ubuntu
sources** — strictly before any external repository work — and only then
fetches and validates the PHP/PGDG keys.

`--check` and `--verify` validate installer-owned repository files
authoritatively and read-only: the `.sources` file must be byte-exact
against the expected deb822 content, and the installed keyring must be a
valid OpenPGP keyring holding exactly one primary key with the pinned
fingerprint (the same local gpg validation `--apply` applies to freshly
fetched material — never a network call). Any drift, garbage or
wrong-fingerprint keyring is `CONFLICT` and fails `--verify`.

A repository already provided by a pre-existing apt source — however the
operator configured it, like the classic `add-apt-repository` `.list` on
the current staging host — is recognized and left untouched. Unrelated
host-wide repositories (NodeSource, ClickHouse, Datadog/Vector, anything
else) are never inspected, managed, removed or required absent: `--check`
and `--verify` on the current staging host pass with them present.

### Managed external runtime: rclone (Phase 5.2.1 corrective fix)

Acceptance on the real staging VPS falsified the original slice 5.2
assumption that rclone is an Ubuntu apt package: the host runs a standalone
`/usr/bin/rclone` (v1.74.4 at inspection time) that **no dpkg package
owns**, and the Ubuntu 22.04 candidate package is the far older
1.53.3-4ubuntu1.22.04.x. The corrected contract:

- **Ubuntu packages are OS/runtime dependencies. rclone is a verified,
  pinned external runtime binary** — never an apt package requirement, and
  no third-party apt repository is added for it. dpkg ownership of the
  binary is deliberately not required, so the current standalone staging
  binary is a fully legitimate installation shape.
- The canonical contract lives in the committed
  `infrastructure/config/external-runtimes/versions.env`: the exact pinned
  release version, `linux-amd64` platform, `/usr/bin/rclone`, `root:root`,
  mode `0755`, and the official rclone release-signing key fingerprint
  (`FBF737ECE9F8AB18604BD2AC93935E02FF3B54FA`). The matching public key is
  committed next to it. Exact external versions are intentionally pinned
  and updated explicitly — never `latest`, never a dynamic lookup: an
  upgrade is its own reviewed change to that contract file.
- `--check`/`--verify` report rclone in their own `EXTERNAL RUNTIME`
  section, separate from `PACKAGES`. A compliant binary is
  `PASS rclone — v<pin>, /usr/bin/rclone, root:root 0755`; an absent binary
  is `MISSING` with the action `install verified rclone v<pin>`; version
  drift (like the current staging v1.74.4), a wrong owner/group or mode, an
  unexpected path, or a binary that cannot report a version are `CONFLICT`
  with the action `replace with verified rclone v<pin>`. A directory (or a
  link to one) standing at `/usr/bin/rclone` is a `CONFLICT` of its own:
  `--apply` refuses before downloading anything, since `mv` would drop the
  new binary inside it, and the operator moves it aside by hand. An apt
  action for rclone is never proposed.
- `--apply` converges drift through verification only: download the exact
  versioned release archive and its `SHA256SUMS` from the official
  `downloads.rclone.org` origin (HTTPS only), verify the clearsigned
  `SHA256SUMS` with the committed release-signing key — which is itself
  accepted only after it dearmors to exactly one primary key matching the
  pinned fingerprint (a key is never trusted merely because of where it was
  downloaded from) — extract the expected digest for the exact artifact,
  verify the archive checksum, extract with `unzip`, confirm the extracted
  binary reports exactly the pinned version, then stage the candidate with
  final ownership and mode in the destination directory and rename it over
  `/usr/bin/rclone` atomically. Any failure before that rename leaves the
  currently working binary untouched; temporary material is cleaned via
  trap. `rclone selfupdate` and the upstream pipe-to-shell installer are
  never used.
- When the exact pinned rclone already exists with the correct path, owner,
  group and mode, `--apply` performs **no network request, no download and
  no file replacement** for rclone.
- The operator's `/root/.config/rclone/rclone.conf` (Backblaze B2
  credentials) is never read, changed, moved, chmodded or recreated, and
  `rclone config` is never run.

**Existing staging migration:** after this fix deploys, `--check` on the
current staging host reports exactly one unsatisfied item — the rclone
version drift (installed v1.74.4, required pinned version) — and proposes
the verified replacement, never `apt-get install rclone`. `--apply` then
performs the signature- and checksum-verified atomic upgrade.

### Managed external runtime: yt-dlp

The media import downloads videos from the pages users link through yt-dlp.
Its site support breaks whenever a site changes, so the Ubuntu 22.04 package
(years behind) is no use, and the pin has to move every few weeks. yt-dlp is
therefore a second managed external runtime under the same contract file and
the same rules as rclone:

- `versions.env` carries `YTDLP_VERSION` (a dated release such as
  `2026.11.23`), `YTDLP_ARTIFACT=yt-dlp_linux` — the standalone executable,
  which bundles its own Python, so the host's Python never matters —
  `/usr/local/bin/yt-dlp`, `root:root`, mode `0755`, and the fingerprint of
  the key yt-dlp's README names for its release signatures
  (`AC0CBBE6848D6A873464AF4E57CF65933B5A7581`). The public key is committed
  next to it as `yt-dlp-release-signing-key.asc`.
- `--check`/`--verify` report it in the `EXTERNAL RUNTIME` section beside
  rclone, with the same states: `PASS yt-dlp — <pin>, /usr/local/bin/yt-dlp,
  root:root 0755`; `MISSING` when absent, with the action `install verified
  yt-dlp <pin>`; `CONFLICT` for another version, owner, group or mode, a copy
  elsewhere on the PATH, or a binary that cannot report a version, with the
  action `replace with verified yt-dlp <pin>`. A directory or a link to one
  at `/usr/local/bin/yt-dlp` is a `CONFLICT` that `--apply` refuses before
  any download, exactly as for rclone.
- `--apply` downloads `yt-dlp_linux`, `SHA2-256SUMS` and the detached
  `SHA2-256SUMS.sig` from the official GitHub release over HTTPS, verifies the
  signature with the committed key (accepted only after it matches the pinned
  fingerprint), verifies the executable's checksum, confirms it reports
  exactly the pinned version, and renames it over `/usr/local/bin/yt-dlp`
  atomically. A failure at any step leaves the working binary as it was.
  `yt-dlp -U` is never run.
- On a compliant host `--apply` makes no network request for yt-dlp.

Rehearsed in a disposable Ubuntu 22.04 amd64 container on top of the runtime
`develop` installs: `--check` reported exactly one item, `MISSING yt-dlp`;
`--apply` installed it through the real signature and checksum and passed
`--verify`; a second `--apply` downloaded nothing. An older version and a
`0700` mode were each reported as `CONFLICT` and repaired by `--apply`; a
fingerprint off the pin made `--apply` refuse the key and leave the working
binary untouched; a link to a directory at the binary's path was reported and
refused with nothing written inside it. The installed yt-dlp found ffmpeg 4.4.2 by itself and
extracted the video from an ordinary HTML5 page.

**Moving the pin (the routine upgrade):**

1. Change `YTDLP_VERSION` in `infrastructure/config/external-runtimes/versions.env`
   in a reviewed PR. The key and its fingerprint stay unless yt-dlp rotates
   its signing key, which is then a change of its own.
2. After the merge, on each host: `install-bootstrap-runtime --check` shows
   `CONFLICT yt-dlp — <old> installed, required <new>`; `--apply` replaces it
   and ends with a passing `--verify`.

**Existing host migration:** on a host prepared before yt-dlp joined the
contract, `--check` reports exactly `MISSING yt-dlp`, and `--apply` installs
it as above. Staging and production share one machine, so a single run
serves both.

### Managed external runtime: Deno

YouTube hides a video's real address behind a JavaScript challenge in its
player, and yt-dlp solves it in an external JavaScript runtime. Without one,
yt-dlp's YouTube extraction is deprecated: it warns `No supported JavaScript
runtime could be found` and falls back to a client that lists fewer formats,
until that stops working too. Deno is the runtime yt-dlp enables by default
and recommends, and it needs 2.3.0 or later. The challenge-solver scripts ship
inside `yt-dlp_linux`, so nothing else is fetched for them.

Deno is not a service:

- yt-dlp starts `deno run` for a YouTube link only, as a child of its own
  process and so under the same media-fetch account. It runs with no
  `--allow-*` permission (no file system or network access), `--no-remote`
  and `--cached-only`, and exits once the challenge is solved.
- There is no port, no supervisor program, no deploy step, and nothing
  running between imports.
- The media-fetch sudo rule needs nothing more.
- The account's home is `/nonexistent`. Deno writes nothing there and prints
  nothing on stderr, which matters because yt-dlp treats any stderr output
  from Deno as a failed solve.

It is a managed external runtime too, under the same contract file and
rules as the others:

- `versions.env` carries:
  - `DENO_VERSION`, what `deno --version` prints after "deno", e.g. `2.9.8`;
  - `DENO_ARTIFACT=deno-x86_64-unknown-linux-gnu.zip`, from Deno's GitHub
    release;
  - `DENO_SHA256`;
  - `DENO_BINARY=/usr/local/bin/deno`, `root:root`, mode `0755`.
- The release is not signed. The trust anchor is the zip's SHA-256, copied
  from that release's `.sha256sum` into the reviewed contract. `--apply`
  refuses any zip whose digest is not exactly the pinned one.
- `--check`/`--verify` report it in `EXTERNAL RUNTIME`:
  - `PASS deno — <pin>, /usr/local/bin/deno, root:root 0755`;
  - `MISSING` when absent;
  - `CONFLICT` for another version, owner or mode, a binary that cannot
    report a version, a copy elsewhere on `PATH`, or a directory where the
    binary belongs.
- `--apply` does the following, in order:
  1. downloads the zip over HTTPS and checks its digest;
  2. extracts the single `deno` binary;
  3. confirms it reports exactly the pinned version, asking it with
     `DENO_NO_UPDATE_CHECK=1` so the check never reaches the network;
  4. stages it with final ownership and mode beside the destination, then
     renames it into place.

  Any failure before the rename leaves the installed binary untouched. A
  directory at the path is refused before any download. On a compliant host
  there is no network activity. `deno upgrade` is never run.

Rehearsed in two disposable Ubuntu 22.04 amd64 containers.

**The installer**, sourced, with real `curl` and `unzip` against the committed
contract:

| Starting state | `--check` | `--apply` |
|---|---|---|
| absent | `MISSING deno` | installed through the real digest check, then `PASS` |
| already installed | `PASS` | downloaded nothing |
| a `deno 2.3.0` stand-in | `CONFLICT` | repaired |
| mode `0700` | `CONFLICT` | repaired |
| a directory at the path | `CONFLICT` | refused, nothing written inside |

Nothing was left beside the binary or in `/tmp`.

**yt-dlp with Deno**, run the way the application runs it on a host:

- The setup:
  - the fetch account (home `/nonexistent`) and the sudo rule laid out as
    `install-media-fetch-isolation` lays them out;
  - yt-dlp `2026.11.23` with the application's own arguments;
  - a YouTube Short as the link.
- Without Deno: the warning above, and 46 formats.
- With Deno `2.9.8`:
  - the log said `Solving JS challenges using deno`;
  - no warning, and 47 formats;
  - the download into a directory opened to the account by ACL, as the
    application does, gave the 1080p video and its audio;
  - the account left no file anywhere outside the download.
- What it costs, measured under amd64 emulation on an arm64 machine, so an
  upper bound: about 4 s of CPU and 380 MB peak resident memory per YouTube
  link, against 3 s and 100 MB without Deno.

**Moving the pin:**

1. Change `DENO_VERSION` and `DENO_SHA256` together in
   `infrastructure/config/external-runtimes/versions.env`, in a reviewed PR.
   The digest comes from the `.sha256sum` next to the zip in that release.
2. After the merge, on each host: `install-bootstrap-runtime --check` shows
   `CONFLICT deno — <old> installed, required <new>`. `--apply` replaces it
   and ends with a passing `--verify`.

**Existing host migration:** on a host prepared before Deno joined the
contract, `--check` reports exactly `MISSING deno`, and `--apply` installs it
as above.

### Managed external runtime: ffmpeg

The media pipeline probes and transcodes uploaded video, and turns animated
GIFs into video, with ffmpeg and ffprobe — tools that parse files users
upload. Jammy's package is the 4.4 series, frozen in 2022 and in `universe`
(best-effort security fixes), and a different version from the one CI and
developers test with. ffmpeg is therefore the third managed external runtime,
under the same contract file and rules as rclone and yt-dlp:

- `versions.env` carries `FFMPEG_VERSION` (what the binaries print after
  "ffmpeg version", e.g. `n8.1.3-27-g8dca1586f4-20261031`), `FFMPEG_RELEASE`
  (a month-end autobuild of [BtbN/FFmpeg-Builds](https://github.com/BtbN/FFmpeg-Builds),
  the Linux builds ffmpeg.org links to — that project keeps the last build of
  each month for two years), `FFMPEG_ARTIFACT` (the `linux64-gpl` archive of a
  release branch), `FFMPEG_SHA256`, `FFMPEG_BIN_DIR=/usr/local/bin`,
  `root:root`, mode `0755`.
- The builds are not signed. The trust anchor is the archive's SHA-256,
  copied from that release's `checksums.sha256` into the reviewed contract:
  `--apply` refuses any archive whose digest is not exactly the pinned one.
- `--check`/`--verify` report the pair in `EXTERNAL RUNTIME`: `PASS ffmpeg —
  <pin>, ffmpeg and ffprobe in /usr/local/bin`; `MISSING` when neither or one
  of them is there; `CONFLICT` for another version, owner or mode, a binary
  that cannot report a version, a directory where a binary belongs, or — on a
  host prepared before — an ffmpeg elsewhere on `PATH` (Jammy's
  `/usr/bin/ffmpeg`) with nothing in `/usr/local/bin`.
- `--apply` downloads the archive over HTTPS, checks the digest, extracts only
  `bin/ffmpeg` and `bin/ffprobe`, confirms both report exactly the pinned
  version, stages both with final ownership and mode beside their
  destinations, and only then renames each into place; any failure before
  that leaves the installed pair untouched. A directory at either path is
  refused before any download. On a compliant host there is no network
  activity.
- Jammy's `ffmpeg` package, on a host that has it, is never removed (no
  package ever is): `/usr/bin/ffmpeg` stays, unused. `/usr/local/bin` comes
  before `/usr/bin` on `PATH`, and the application looks in `/usr/local/bin`
  first even where `PATH` is cleared, as in PHP-FPM
  (`config('media.video.search_directories')`).
- CI's PostgreSQL tests job installs the same archive from the same contract
  values, refused unless the digest matches, so the tests run on the build the
  hosts run.

Rehearsed in a disposable Ubuntu 22.04 amd64 container that had been
prepared with Jammy's ffmpeg 4.4.2, the way the live host was, and with
`xz-utils` removed. The rehearsal went as follows:

- `--check` reported exactly three items: `MISSING package:xz-utils`,
  `MISSING tool:xz`, and `CONFLICT ffmpeg — found at /usr/bin/ffmpeg, but the
  managed binaries belong in /usr/local/bin`.
- `--apply` installed `xz-utils` (one `apt-get update`, one install). It then
  downloaded the pinned archive, matched its digest, installed the pair and
  passed `--verify`. A second `--apply` downloaded nothing.
- `ffmpeg` then resolved to `/usr/local/bin` (8.1) ahead of the untouched
  `/usr/bin/ffmpeg` (4.4.2).
- An old `ffprobe` in the managed directory was reported as version drift
  and replaced.
- A digest off the pin made `--apply` refuse the archive, with both installed
  binaries byte-identical and nothing staged left behind.
- The 8.1 build encoded H.264/AAC, turned an animated GIF into an MP4, and
  refused a playlist with "Format not on whitelist". The same build read
  that playlist as HLS when the whitelist was left off.
- CI's install step was run as written, in a fresh Ubuntu 24.04 container,
  and installed the same build.

**Moving the pin:** pick a later month-end autobuild, take the `linux64-gpl`
archive of the release branch wanted, and change `FFMPEG_VERSION`,
`FFMPEG_RELEASE`, `FFMPEG_ARTIFACT` and `FFMPEG_SHA256` together in one
reviewed PR (the tests hold the version to the archive name and release
date). After the merge, `install-bootstrap-runtime --check` on each host shows
`CONFLICT ffmpeg — /usr/local/bin/ffmpeg reports <old>, required <new>`, and
`--apply` replaces the pair; CI picks the new build up by itself.

### Managed external runtime: NudeNet

The content classifier draws the SFW/NSFW line on the host with
[NudeNet](https://github.com/notAI-tech/NudeNet)'s 640m model. On the project's
labelled set it found exposed breasts and genitals while leaving lingerie,
swimwear and implied nudity alone, which general NSFW models do not.

NudeNet is not a service:

- The application runs `rateguru-nudenet FRAME...` with the frames of one
  photo or video, as it runs ffmpeg.
- It prints one JSON line (per frame, the highest score of each body-part
  class) and exits.
- There is no port, no supervisor program, no deploy step, and nothing
  running between classifications.
- It uses two CPU threads. On an M1, one photo takes about 0.6 s and about
  320 MB of memory while it runs; a host's CPU may take two to three times as
  long.

It is a managed external runtime, under the same contract file and rules as
the others:

- `versions.env` carries:
  - `NUDENET_MODEL_URL`, the `640m.onnx` asset of NudeNet's `v3.4-weights`
    release by its address in GitHub's API. The download link on the release
    page answers an anonymous request with GitHub's sign-in page, while the
    API serves the file when asked for `application/octet-stream`;
  - `NUDENET_MODEL_SHA256`;
  - `NUDENET_DIR=/opt/rateguru-nudenet`;
  - `NUDENET_BINARY=/usr/local/bin/rateguru-nudenet`, `root:root`.
- `infrastructure/config/external-runtimes/nudenet/` holds:
  - `requirements.in`: the four packages the classifier runs on (nudenet,
    onnxruntime, numpy, opencv-python-headless) at exact versions;
  - `requirements.txt`, generated from it, pinning those and every dependency
    by digest for Ubuntu 22.04's Python 3.10;
  - `classify.py`, the program the launcher runs.
- The model's release is not signed. The trust anchor is its SHA-256, and
  each package's digest in `requirements.txt`.
- `--check`/`--verify` report it in `EXTERNAL RUNTIME`:
  - `PASS nudenet — 640m model, /opt/rateguru-nudenet, run by /usr/local/bin/rateguru-nudenet`;
  - `MISSING` when absent;
  - `CONFLICT` for:
    - a runtime that is not the one the contract builds: built from other
      requirements, `classify.py`, model or Python series; or its model,
      `classify.py` or environment's `python` since changed or gone;
    - a launcher that is not the managed one;
    - a file where the directory belongs, or a directory where the launcher
      belongs.

    A patch release of the host's Python (a routine Ubuntu update) keeps the
    runtime: only the series the wheels are built for, `3.10`, counts.
- `--apply` builds a new runtime beside `NUDENET_DIR`:
  1. a virtual environment from the host's `python3` (`python3` and
     `python3-venv` are in the base package contract);
  2. the pinned packages, by `pip install --require-hashes --no-deps
     --only-binary=:all:`, so nothing unpinned and nothing built from source
     gets in;
  3. the model over HTTPS, refused unless its digest is exactly the pinned
     one;
  4. `classify.py`;
  5. a check that the runtime classifies a blank frame as the application
     runs it, answering one score set. A pin that breaks NudeNet's reading
     of an image or of the model's output fails here. A failing step prints
     the tail of its output;
  6. the fingerprint of what it was built from.

  Only then does it rename the new runtime over the installed one and write
  the launcher. Any failure before the rename leaves the installed runtime
  untouched. Directories an earlier, killed run left beside it
  (`/opt/rateguru-nudenet.new.*`, `.old.*`) are removed first. A file at the
  directory's path, or a directory at the launcher's, is refused before
  anything is fetched. On a compliant host there is no network activity, and
  a launcher that alone is wrong is written again without a rebuild.

  The environment is built beside its final place and renamed into it, so
  its `pip` and `activate` scripts name the place it was built in. To look
  at it, run its Python directly:
  `/opt/rateguru-nudenet/venv/bin/python -m pip list`.

Rehearsed in disposable Ubuntu 22.04 amd64 containers, with the installer
sourced and real `python3`, `pip` and `curl`:

| Starting state | `--check` | `--apply` |
|---|---|---|
| absent | `MISSING nudenet` | built (485 MB in all), its blank-frame check passed, then `PASS` |
| already installed | `PASS` | nothing fetched or built |
| the launcher's contents replaced | `CONFLICT` | the launcher alone written again |
| the model cut to its first 1,000 bytes | `CONFLICT` | — |
| a `.new.*` directory a killed run left | — | removed, the runtime built again, then `PASS`; nothing else left in `/opt` |

- The runtime, renamed from where it was built, ran on ten photos of the
  benchmark. Its scores were within 0.005 of those the benchmark measured
  with NudeNet on macOS.
- A frame that is missing or not an image ends the run with status 2 and
  `frame N could not be read` on stderr, naming no path.
- No frame at all ends it with status 64.

**Moving a pin:**

- **A package:** change its version in `requirements.in`, generate
  `requirements.txt` again (its header has the command), and review both.
- **The model:** change `NUDENET_MODEL_URL` and `NUDENET_MODEL_SHA256`
  together.

Either way, on each host `--check` then shows `CONFLICT nudenet`, and
`--apply` rebuilds it.

**Existing host migration:** on a host prepared before NudeNet joined the
contract, `--apply` installs `python3-venv` in the package phase, then builds
NudeNet as above. Until then `--check` reports `MISSING python3-venv` and
`MISSING nudenet`.

### apt policy and idempotency

`--check`/`--verify` never run apt-get at all (package state is read via
`dpkg-query`). `--apply` runs `apt-get update` only when needed: once
before installing missing bootstrap repository tooling, and once after
repository configuration changed (or when runtime packages must be
installed and the indexes were not just refreshed) — so a first clean-host
apply performs at most two updates, and package installation is one
deterministic `DEBIAN_FRONTEND=noninteractive apt-get install -y
--no-install-recommends` of the missing set per phase. `apt-get upgrade`
in any form is never run, and packages are never removed. A second
`--apply` on a satisfied host performs no apt call, fetches no key and
rewrites no file (its only gpg activity is the local read-only keyring
validation).

### Package post-install side effects

Installing the packages lets their Ubuntu maintainer scripts do what they
always do: `postgresql-18` creates the default `main` cluster (via
`postgresql-common`) and starts `postgresql.service`; `nginx` starts with
the distribution default site; `redis-server` starts bound to localhost;
`php8.5-fpm` starts with the distribution `www` pool; `supervisor` starts
with an empty `conf.d`. None of that is RateGuru configuration — vhosts,
pools, workers, databases, roles, `pg_hba.conf`, users, directories and TLS
all belong to slices 5.3/5.4. Certbot is installed as base tooling only:
no certificate is requested, ACME is never contacted, and no renewal hook
is configured (TLS issuance is slice 5.4/5.6).

Deliberate module/package decisions: `php8.5-igbinary` arrives as a
dependency of `php8.5-redis` and is not an independent requirement;
`php8.5-readline` is an interactive convenience, not contract; `exif` and
`pcntl` ship inside `php8.5-common`/`php8.5-cli` and are verified as loaded
modules (composer.json requires `ext-exif`; queue workers use pcntl);
SQLite is not installed (tests support it, the runtime contract is
PostgreSQL); `openssh-server` is required because the deploy pipeline
delivers artifacts over SSH; shellcheck/actionlint/wget are never runtime
requirements; Jammy's `ffmpeg` package is not required — ffmpeg is a managed
external runtime (see "Managed external runtime: ffmpeg") — and `xz-utils` is,
to unpack that build: a minimal Ubuntu 22.04 image carries no `xz`.

### Verification depth

`--verify` (and the closing report of every `--apply`) checks more than
dpkg state: `php8.5 -v` and `php-fpm8.5 -v` must report series 8.5,
`php8.5 -m` must list bcmath, curl, exif, gd, intl, mbstring, pcntl,
pdo_pgsql, pgsql, redis, xml and zip, and `psql`/`pg_dump`/`pg_restore`
must report major 18 (`createdb`/`dropdb` present). Slice 5.2 verification
deliberately does **not** require `bootstrap-host-preflight --check` to
pass: a clean host naturally lacks the slice 5.3/5.4 resources the
preflight also inspects.

### Known staging drift (5.3 remediation, not 5.2)

The real staging preflight reported one conflict:
`/home/www/rateguru/staging` is owned
`deploy-rateguru-staging:rateguru-staging-code` while the Phase 5 contract
expects the top-level application root to be root-owned. Slice 5.2 never
`chown`s anything — the remediation belongs to
`install-bootstrap-host-layout` (slice 5.3, below), which converges exactly
that directory entry and nothing beneath it.

### Test overrides

Like the preflight, every probe and mutation path can be redirected through
`RATEGURU_BOOTSTRAP_*` environment variables — honored only alongside
`RATEGURU_ALLOW_TEST_OVERRIDES=true`. This is what lets
`tests/Feature/Architecture/InstallBootstrapRuntimeTest.php` prove clean-host
bootstrap, staging compatibility, repository failure safety, idempotency and
the full check/apply/verify matrix without the CI runner ever running apt.

## Slice 5.3: install-bootstrap-host-layout

`infrastructure/scripts/install-bootstrap-host-layout` provisions the
identity and filesystem layer required before service/configuration
installation. Its scope is users, groups, memberships and the structural
directory tree only — nothing else.

### Usage

All modes require root.

```bash
# Read-only contract validation plus the intended --apply action for every
# unsatisfied item. Exit 0 only when already satisfied.
infrastructure/scripts/install-bootstrap-host-layout --check

# Validates the entire plan before the first mutation, then idempotently
# converges the slice 5.3 identities and directories, ending with the full
# --verify report.
infrastructure/scripts/install-bootstrap-host-layout --apply

# Read-only contract gate: exit 0 only when every identity, membership and
# structural directory ownership/mode requirement holds exactly.
infrastructure/scripts/install-bootstrap-host-layout --verify
```

The slice gate is `--verify` — deliberately **not**
`bootstrap-host-preflight --check`, because the Phase 5.4 resources
(runtime registry, installed CLIs, service configuration, secrets) are
legitimately still missing at this point and the preflight rightly reports
them.

### Source of truth and target selection

The repository's `infrastructure/config/deployment-targets.json` is the
bootstrap source of truth, validated through the standalone `targets` CLI —
never re-implemented. The runtime registry
(`/home/www/rateguru/config/deployment-targets.json`) does not exist on a
clean host (`install-target-operations` installs it in slice 5.4) and is
never read. Only `lifecycle=active` targets are provisioned: `tits-guru`
is `lifecycle=planned` and causes **zero** user, group or filesystem
mutation — no production runtime/deploy users, groups, application root or
incoming directory are ever created for it.

### The identity model

- **deploy user** (`deploy-rateguru-staging`) — owns the incoming artifact
  directory and creates immutable releases. Its passwd metadata is a hard
  contract, for existing accounts too: primary group is its own private
  group, home is exactly the canonical `/home/deploy-rateguru-staging`
  (the same directory this installer manages, with its `.ssh` and
  `incoming`), and the shell is `/bin/bash` — the GitHub Actions SSH
  deployment flow must be able to log in, so `/usr/sbin/nologin` or
  `/bin/false` is a CONFLICT, and so is a home pointing anywhere else
  (that would silently break `authorized_keys` lookup and every ownership
  expectation). An incompatible existing account is never automatically
  `usermod`ed — it fails `--apply` closed before any mutation and requires
  operator review. The home carries a structural `.ssh` (`0700`); no
  `authorized_keys` is ever created, read or modified — the GitHub deploy
  public key is external secret material provisioned in Phase 5.4. No sudo
  is granted here (restricted sudoers stays with
  `install-target-perimeter`).
- **code group** (`rateguru-staging-code`) — the read-only immutable-code
  group. Releases are owned `deploy_user:code_group` with files normalized
  `0750`/`0640`, so nothing outside that group can read them, and it has
  exactly **two required members**, both appended (never replacing
  unrelated memberships):
  1. the **runtime user** — PHP-FPM and the queue worker execute Laravel as
     it;
  2. **www-data** — Nginx workers serve `root <target>/current/public` and
     evaluate `try_files $uri $uri/ /index.php?$query_string`, so they must
     traverse the release tree and stat/read `public/index.php` themselves,
     before FastCGI is involved. Without this the host answers every
     request with 404 and logs `stat() ... failed (13: Permission denied)`.

  This is the whole of www-data's target-group access: immutable code,
  read-only. It never joins a runtime group, so shared mutable state stays
  out of reach, and public storage traversal remains the separate narrow
  ACL. Note that adding the membership does not affect Nginx workers that
  are already running — see the reload contract in
  [`bootstrap-services.md`](bootstrap-services.md).
- **runtime user** (`rateguru-staging`) — runs Laravel/PHP-FPM/queue
  processes and owns the shared mutable application state. Created as a
  system account with no password login. Its primary group and the
  non-login `/usr/sbin/nologin` shell are hard contract (an interactive
  shell on the runtime service account is a CONFLICT, never auto-fixed);
  its historic home is deliberately **not** contract — the runtime home is
  not operationally significant to PHP-FPM/queue execution the way the
  deploy home is critical to SSH, so incidental home metadata never fails
  a healthy host. A compliant existing account is left untouched.
- **www-data** — joins each active target's **code group** and nothing
  else. That is read-only access to immutable release code, which Nginx
  workers genuinely need: they serve `root <target>/current/public` and
  evaluate `try_files $uri $uri/ /index.php?$query_string` themselves, so
  they must traverse and stat the 0750/0640 release tree before FastCGI is
  ever reached. It is **not** added to any runtime group, and no runtime
  account joins www-data — shared mutable state stays out of reach. Public
  mutable storage traversal remains a separate, independent boundary: the
  narrow POSIX ACL (`user:www-data:--x`)
  `install-public-storage-access` grants in slice 5.4 on `shared` and
  `shared/storage`. The two boundaries are never conflated, and neither is
  ever widened to solve the other.

  Because supplementary groups are fixed when a process is created, adding
  this membership does **not** affect Nginx workers that are already
  running. Slice 5.4 therefore verifies the live workers separately and
  reloads Nginx (never restarts it) when they are stale — see
  [`bootstrap-services.md`](bootstrap-services.md).
- **root** — owns the target namespace root and the host operational and
  configuration roots.

No numeric UID/GID is ever part of the contract — names and relationships
are. Accounts are never deleted, renumbered or recreated; an existing
account with an incompatible primary group is a CONFLICT that stops the
run before any filesystem mutation.

### The filesystem contract

Host roots: `/home/www/rateguru`, `config`, `bin` (`root:root 0755` —
contents belong to the services slice), `backups`, `run` (`root:root 0700`),
`/var/log/rateguru` (`root:root 0750`).

**Shared target namespaces** are host roots too: every directory between
`/home/www/rateguru` and a registered target's `application_root` —
`/home/www/rateguru/production` today — is `root:root 0755`. It is derived from
the registry, so a second or tenth production brand becomes a sibling under the
same namespace without naming anything here, and it is read from *every*
registered target, planned ones included: the namespace has to exist before a
planned target can be provisioned into it, and its existence says nothing about
any target inside it.

It is host-owned for a concrete reason. A target's runtime user has to
*traverse* that directory to reach its own storage, so a namespace owned the
old way — as one production application's root, `deploy-rateguru:rateguru-production-code 2750` —
makes every target below it unreachable however correct that target's own
directories are. Convergence replaces the ownership and mode of that one
directory entry and never recurses: whatever already lives under it keeps its
bytes, its owner and its mode.

Per active target:

| Path | Owner | Mode |
|---|---|---|
| `<root>` (`/home/www/rateguru/staging`, or `/home/www/rateguru/production/<brand>`) | `root:root` | `0755` |
| `<root>/releases` | `deploy_user:code_group` | `2750` |
| `<root>/shared` | `runtime_user:runtime_group` | `2770` |
| `<root>/shared/storage` | `runtime_user:runtime_group` | `2770` |
| `<root>/locks` | `deploy_user:code_group` | `2750` |
| `<root>/deployments` | `deploy_user:code_group` | `2750` |
| deploy home | `deploy_user:deploy_user` | `0750` on create; any non-group/other-writable mode accepted |
| deploy home `/.ssh` | `deploy_user:deploy_user` | `0700` |
| deploy home `/incoming` | `deploy_user:deploy_user` | `0750` |

**Why the target root is `root:root 0755` while `releases` belongs to the
deploy user and `shared` to the runtime user:** the boundary prevents the
deploy identity from controlling the entire target namespace (it could
otherwise replace `shared`, `locks` or the parent of the `current`
symlink) while still letting the deployment pipeline create immutable
releases inside `releases/` — the setgid `2750` keeps new releases in the
code group — and letting the runtime user own only the mutable state it
actually writes.

**Exact directory modes (GNU chmod semantics).** On the supported GNU
coreutils baseline, `chmod` on a **directory** preserves existing
setuid/setgid bits when given a plain numeric mode — `chmod 0755` on a
`2750` directory yields `2755`, not `0755` (clearing directory special
bits requires explicit replacement semantics). The installer therefore
converges every exact-mode directory entry with the GNU operator numeric
form (`chmod =0755`, `chmod =2750`, …), which replaces the complete mode
in both directions — clearing an unwanted setgid and setting an
intentional one — and pins the same explicit `=MODE` after creating a
directory, so a child born under a setgid parent never inherits special
bits the contract does not require. The deploy-home `nw` remediation uses
`=0750` for the same reason, without changing what `nw` accepts. This is
the real staging acceptance regression: the pre-apply target root was
`deploy:code 2750`, the original plain `chmod 0755` left it `2755`, and
the closing `--verify` correctly failed — the fix is in the installer,
never a server-side workaround.

The setgid bits are intentional: new releases created by the deploy
account inherit the code group; new shared/storage content inherits the
runtime group. `shared/storage` is created as a structural root only — the
Laravel-specific descendants (framework caches, logs, `app/public`) remain
the deploy pipeline's responsibility, and no `.env` is ever created, read
or changed. `current`/`previous` are deployment-owned: never fabricated on
a clean host, never rewritten, never followed for any operation, and
reported by the preflight as absent until a real deployment creates them.

### Existing-data and symlink safety

Reconciliation touches only the exact directory entry whose owner/group/
mode is part of the contract. There is **no recursive chown/chmod
anywhere**, no `rm -rf`, and existing nested data (immutable releases,
shared storage uploads, `.env`, `authorized_keys`, backup history,
deployment history) is never re-owned, re-moded or rewritten through a
parent remediation. A managed path that exists as anything but a real
directory — regular file, symlink, socket — is a CONFLICT: the plan
validation collects every such conflict and fails the apply closed before
any mutation, and conflicting paths are never deleted, replaced or
followed. A registry whose application root escapes `/home/www/rateguru`,
or whose incoming directory is inconsistent with the deploy user's home,
fails closed the same way.

### The known real staging drift

The real staging host reported one conflict: `/home/www/rateguru/staging`
owned `deploy-rateguru-staging:rateguru-staging-code` instead of
`root:root 0755`. This is the one existing-host remediation this slice
deliberately carries. The expected real-host sequence:

```bash
install-bootstrap-host-layout --check    # shows the target-root ownership drift
install-bootstrap-host-layout --apply    # chowns ONLY /home/www/rateguru/staging itself
install-bootstrap-host-layout --verify   # slice 5.3 satisfied
```

No application outage is required: `current`, `releases`, `shared`,
storage and deployment history remain operational and untouched beneath
the reconciled parent.

### Idempotency

A second `--apply` on a compliant host performs no meaningful mutation:
no `groupadd`/`useradd`/`usermod`, no `install -d`, no `chown`, no
`chmod`. Convergence is fail-safe and re-runnable; identity creation is
persistent host state and is never rolled back destructively.

### Test overrides

Like the other bootstrap scripts, every probe and mutation path can be
redirected through `RATEGURU_HOSTLAYOUT_*` environment variables — honored
only alongside `RATEGURU_ALLOW_TEST_OVERRIDES=true`. This is what lets
`tests/Feature/Architecture/InstallBootstrapHostLayoutTest.php` prove
clean-host bootstrap, the staging drift remediation, existing-data safety,
planned-target protection, fail-closed conflicts and idempotency without
the CI runner ever creating a real account or root-owned directory.

## Slice 5.4: install-bootstrap-services

Services and committed host configuration — the slice that turns the
prepared 5.2/5.3 host into the configured RateGuru service host required
for deployment. It has its own runbook: see
[`bootstrap-services.md`](bootstrap-services.md) for the ownership
boundaries (coordinator vs. the child installers it invokes), the
PRE_DEPLOY/DEPLOYED distinction, the external-prerequisite contract and
the real staging acceptance sequence.

### Media fetch isolation

`install-media-fetch-isolation`, a child of `install-bootstrap-services` in
the host run, installs the account each target's yt-dlp runs as, and what
keeps those accounts off the host's own network. A target-scoped repair
never touches it.

| What | Where | Held to |
|---|---|---|
| `<runtime user>-fetch` (`rateguru-staging-fetch`, `rateguru-tits-guru-fetch`) | one system account per active target | no password, home (`/nonexistent`) or shell (`/usr/sbin/nologin`); one per target, so one target's yt-dlp never reaches another's downloads; an account of those names RateGuru did not create is never taken over. A retired target's account stays in the table, since a yt-dlp it started may still run, and loses only its sudo rule |
| the sudo rule | `/etc/sudoers.d/rateguru-media-fetch`, root:root 0440 | each active target's runtime user may run `/usr/local/bin/yt-dlp` as its own account, nothing else; rendered from the registry, checked by `visudo -cqf` |
| the table | `/etc/rateguru/media-fetch.nft`, root:root 0644 | `inet rateguru_media_fetch`: the accounts may reach their resolver, `127.0.0.53:53`. Everything else on this host is refused: its own addresses (`fib daddr type local`), and every loopback, private, link-local and reserved address, IPv4 and IPv6. Checked by `nft -c -f` |
| the unit | `rateguru-media-fetch-firewall.service`, enabled | loads the table at boot, early and without the default dependencies, as ufw's own unit does, so it never closes an ordering cycle with cloud-init. While the unit is active, which means it loaded the table, it keeps the marker `/run/rateguru-media-fetch.armed`. The marker follows the unit, not the table: a flush by hand removes the table and leaves the marker, and `--verify` reports the table as drift |
| the record | `/var/lib/rateguru-media-fetch/table.listed`, root:root 0644 | the table as `nft list` showed it once `--apply` had loaded and checked it, under the hash of the ruleset it came from. `--verify` compares the live table with it whole: a range dropped, a rule added or the policy changed by hand is drift |

What it never touches:
- **The rest of the ruleset.** The table replaces only itself, so ufw's
  tables stay as they are.
- **The distribution's `nftables.service`.** It is never enabled.
  `--check`, `--verify` and `--apply` fail while it is enabled or running,
  so the whole host run stops before its first change: its
  `/etc/nftables.conf` flushes the whole ruleset. Stopping it flushes the
  whole ruleset too (`ExecStop=nft flush ruleset`), ufw's rules included,
  since they live in nftables (`ip filter`, `ip6 filter`). To disable it
  without losing them:
  1. `nft list ruleset > /root/nftables-before.nft`, a copy of what is
     loaded now;
  2. `systemctl disable --now nftables.service`;
  3. `systemctl restart ufw`, which loads ufw's rules again;
  4. compare `nft list ruleset` with the copy, and restore by hand any other
     service's table that is missing (`nft -f` with that table's part of the
     copy);
  5. run Prepare host again, which loads this table.

How `--apply` and `--verify` behave:
- Every mode needs root.
- `--apply` refuses a host whose `/etc/resolv.conf` names anything but
  `127.0.0.53`, since the accounts could not resolve there.
- `install-bootstrap-services` asks for every refusal before its first
  change: the resolver, a foreign account or one with a password, an enabled
  or running `nftables.service`.
- `--apply` refuses an enabled or running `nftables.service` before its
  first change too.
- `--apply` loads the table before it installs the sudo rule, then records
  it as `nft list` shows it. `--verify` holds the live table to that record,
  whole.
- If the table will not load, it puts back what it replaced, loaded and
  enabled as it was. A unit it enabled is disabled again.
- It never re-permissions a directory that exists (`/etc/sudoers.d` stays
  0750).

The application uses a target's account wherever it exists, and only while
the marker is there (`import.ytdlp.isolation_suffix`,
`import.ytdlp.isolation_marker`):
- it starts yt-dlp with `sudo -n -u <runtime user>-fetch -- /usr/local/bin/yt-dlp`;
- it opens each download's directory to that account by ACL for the run and
  closes it after;
- it stores a copy of the plain file the account wrote, never a link.

After the first Prepare host run, check the boot once:
- `systemd-analyze verify rateguru-media-fetch-firewall.service` should
  report nothing;
- after a reboot, `journalctl -b | grep -i "ordering cycle"` should stay
  empty;
- after that reboot, `install-media-fetch-isolation --verify` should pass.
  The marker alone is not enough: it shows the unit loaded the table, not
  that something later in the boot left it as loaded.

**Container rehearsal of the per-target accounts (2026-11-26, Ubuntu 22.04, nftables 1.0.2, sudo 1.9.9, ufw enabled):**
- `--apply` then `--verify`: pass=10, exit 0.
- The live table lists the accounts by uid (`meta skuid { 996, 997 }`), and
  `--verify` matches them.
- `systemd-analyze verify` on the unit reported nothing.
- **As `rateguru-staging-fetch` and as `rateguru-tits-guru-fetch`:**
  `127.0.0.1` and the container's own address were refused (curl exit 7);
  `http://1.1.1.1/` answered 301.
- **As `nobody`:** loopback was still reachable.
- **The staging runtime user:** could run yt-dlp as `rateguru-staging-fetch`;
  as `rateguru-tits-guru-fetch` it was refused ("sudo: a password is
  required").
- ufw stayed active with its tables, and the marker was in `/run`.

**Container rehearsal (2026-11-26, Ubuntu 22.04, nftables 1.0.2, sudo 1.9.9, ufw enabled), first with a single account:**
- `--apply` then `--verify`: pass=7, exit 0. `nft list tables` showed ufw's
  `ip filter` and `ip6 filter`, plus `inet rateguru_media_fetch`.
- **As the account:**
  - `127.0.0.1`, the container's own address, `169.254.169.254` and
    `[::1]` were refused (curl exit 7);
  - `http://1.1.1.1/` answered 301.
- **As root:** loopback was still reachable.
- **The runtime user, through its rule:**
  - yt-dlp as the account: the public address answered, loopback was refused;
  - `/bin/true` as the account, and yt-dlp as root, were refused
    ("sudo: a password is required").
- **A second `--apply`:** exit 0, the same three tables, ufw still active.
- **ACL:** a run directory opened by ACL let the account write
  `download.mp4` (rateguru-media-fetch 660). The worker read it and removed
  the directory. The account could not write in the parent directory. Before
  the ACL, it could not write at all.

### Nginx brotli

Brotli beside gzip for every site on the host: a browser that accepts `br`
gets it, every other one gets gzip as before. Ubuntu 22.04 ships no brotli
module for its nginx (1.18.0), and the host carries no compiler, so the
module is built on GitHub and only installed here.

**Where it is built.** In the shared prepare action — so every Prepare
staging host, Prepare tits.guru host and both host recoveries build it the
same way — by the step "Build the Nginx brotli modules", before the bundle is
packed. The recipe is `.github/actions/prepare-rateguru-host/build-nginx-brotli`;
it stays on the runner and never reaches a host. It runs in a container of the
host's own release, `ubuntu:22.04` pinned by digest, and everything it fetches
is pinned in `infrastructure/config/nginx-brotli.json`: the nginx source
tarball and its SHA-256, the google/ngx_brotli commit and the commit of its
brotli submodule (which must also be the one that ngx_brotli commit records).
It installs the release's own `nginx` package in the container and refuses to
build when that nginx is another version than the pinned source, or is not
configured `--with-compat`. It builds with
`./configure --with-compat --add-dynamic-module=ngx_brotli && make modules`,
then has the release's nginx load both modules and serve a stylesheet, and
fails unless the answer is brotli. What it writes —
`ngx_http_brotli_filter_module.so`, `ngx_http_brotli_static_module.so` and a
`manifest.json` naming the nginx version and each module's SHA-256 — lands in
`infrastructure/build/nginx-brotli`, which the bundle carries and git ignores.

The build is reproducible: it always compiles in `/rateguru/build`, with every
path it compiles in mapped to a fixed one, so the same pins give the same
bytes — two builds from the same pins had the same SHA-256 — and a second
preparation installs nothing and reloads nothing.

Nothing in it waits forever. Every download is bounded (apt, the source
tarball, each git fetch); the container run is stopped after 12 minutes, and
the whole step is sent TERM after 15 and killed a minute later if it has not
ended — 16 at most, inside the job's 45; and the container is named, so
the script removes it whenever it ends — finished, timed out or stopped. A
failed build does not stop the preparation either: the step is marked failed,
a warning and a job-summary note say the bundle carries no modules, and
everything else runs as before.

**How it is installed.** `install-nginx-brotli`, a child of
`install-bootstrap-services` in the host run, right after the Nginx sites have
passed `nginx -t`. A target-scoped repair never touches it.

| What | Where | Held to |
|---|---|---|
| the modules | `/usr/lib/nginx/modules/ngx_http_brotli_{filter,static}_module-<sha12>.so`, root:root 0644 | byte for byte the bundle's, each checked against the manifest's SHA-256, and named after the first twelve hex digits of it |
| the load configuration | `/etc/nginx/modules-available/rateguru-brotli.conf`, root:root 0644 | `load_module` for both, by those names |
| its link | `/etc/nginx/modules-enabled/50-rateguru-brotli.conf` → the load configuration | beside the release's own module links, which `nginx.conf` includes above its `http` block |
| the http configuration | `/etc/nginx/conf.d/rateguru-brotli.conf`, root:root 0644 | `brotli on`, `brotli_comp_level 5`, `brotli_min_length 1024`, `brotli_types` the same as every site's `gzip_types`, `brotli_static off`. `nginx.conf` includes `conf.d` inside its `http` block, so it covers every site; no site configuration changes |
| the record | `/var/lib/rateguru-nginx-brotli/state.json`, root:root 0644 | what `--apply` concluded — enabled, for which modules and which nginx, or disabled and why |

Why each build has its own file names, and is linked `-Bsymbolic`: nginx
reuses a module it has already loaded from the same path, so a reload would
keep running the old build if a new one were installed under the old name. A
new name is not enough on its own either. nginx loads modules into one global
namespace, and in a rehearsal on Ubuntu 22.04's nginx, traced with
`LD_DEBUG=bindings`, a new build loaded by a reload bound its own module
structure (`ngx_http_brotli_filter_module`) and the brotli encoder
(`BrotliEncoderCreateInstance`, `BrotliEncoderCompressStream`) to the build
loaded before it — running the old code from the new file, while the old file,
deleted, stayed mapped in the master. The build therefore links each module
`-Bsymbolic`, with the brotli library's symbols kept inside it
(`--exclude-libs,ALL`), and refuses a module linked any other way. Traced
again, nothing of the new build bound to the old one, and after the reload the
master's `/proc/<pid>/maps` held the new build's two files and nothing of the
old. So a new build goes in beside the old one, the load configuration
switches to the new names, and nginx reloads. `nginx -s reload` returns once
it has signalled, so `--apply` then waits, for up to 10 seconds, until the
master's `/proc/<pid>/maps` shows the new build (or, for a disabled brotli, no
brotli at all); only then is the record written and are the old build's files
removed. If the reload fails, or the master keeps its old cycle — a port it
could not bind, which `nginx -t` does not see — the record and the old files
stay, `--verify` fails, and the next `--apply` reloads again. `--verify` holds
the running master to the same test, so a master that runs something other
than what the files and the record say is drift.

`--apply` replaces every file whole (written beside it, then renamed), tests
nginx with brotli in place, and reloads only when a file nginx reads changed
and `nginx -t` passed; it never starts or restarts nginx.

If `nginx -t` fails with brotli in place, how it fails decides:

- **It is brotli's** — nginx names `rateguru-brotli` or an `ngx_http_brotli_`
  module; or `nginx -t` dies by a signal, or fails without any error line,
  which is what a module that crashes while nginx loads it leaves: brotli's
  files come out again, the http configuration first and the modules last;
  nginx is tested again; and the record says brotli is disabled — with
  nginx's own words, or the signal, or that it said nothing — for those
  modules on that nginx package (`nginx-core`'s version, which an Ubuntu
  update changes while `nginx -v` stays 1.18.0). The preparation goes on
  without brotli. The same modules are not tried again on the same package.
  They are tried again — by the next Prepare Host, whose own check of the
  host then fails until it has — when the bundle carries another build (a new
  pin) or the nginx package has changed. Verify infrastructure carries no
  modules, so it goes on passing the recorded refusal until then.
- **Its error names something else** — a certificate missing for a moment
  during a renewal, a site's own mistake: that is not brotli's to answer for.
  Everything the run changed goes back exactly as it was, no refusal is
  recorded, and the run fails with nginx's error line; the next run that finds
  nginx passing its test installs brotli as usual.

Any other failure puts back everything the run changed; if even that fails,
it keeps what each path held under
`/var/lib/rateguru-nginx-brotli/rollback-<time>-<pid>/` and says so.

**When nginx changes.** A dynamic module loads only into the nginx version it
was built from. Brotli is therefore enabled only while the manifest's version
is the version `nginx -v` reports here and that nginx is configured
`--with-compat`; otherwise it is disabled and every file of it is removed,
while nginx goes on serving gzip.

- **An Ubuntu update.** The only nginx `install-bootstrap-runtime` accepts is
  Ubuntu 22.04's series, `1.18.0-6ubuntu…`, and every update in it is nginx
  1.18.0. The modules go on fitting it, so the runtime step's restart onto an
  upgraded binary, after its own `nginx -t`, loads them as before.
- **A build for another nginx.** `--apply` installs nothing of it:
  `disabled (module built for nginx X, host runs nginx Y)`.
- **A brotli that no longer fits the installed nginx, is half installed, or
  that nginx refuses** (files edited by hand, a package nginx will not load it
  into): that would fail the sites' `nginx -t`, and with it the very
  preparation that could take it out. So in the host run
  `install-bootstrap-services` first runs `install-nginx-brotli
  --disable-unfit`, before the Nginx sites are touched. It installs nothing,
  and takes out — tested, reloaded and recorded as above — only:
  - modules that do not fit the nginx installed now;
  - any brotli file that is not exactly what `--apply` writes (edited by hand,
    or left by a run that stopped short). No refusal is recorded for these: the
    `--apply` after the sites writes every file again and tests it then;
  - files exactly as `--apply` writes them that `nginx -t`, run there with the
    nginx installed now, refuses as brotli's. That is recorded as a refusal on
    that nginx package, as above.

  The `--apply` after the sites then installs what the bundle carries, if that
  fits. A failure that names something else leaves brotli where it is. If
  `nginx -t` still fails with brotli out, the failure is not brotli's and may
  be a site the next step repairs: brotli stays out, nothing is reloaded or
  recorded, and the sites' own `nginx -t` decides.

  Nothing a run of this installer leaves behind fails `nginx -t` on its own.
  It installs the http configuration last and removes it first, and a rollback
  puts the load configuration back before it removes the modules this run
  added. Between writing a new build's files and `nginx -t` passing, the files
  may be ones nginx refuses: a run stopped there by TERM, HUP or INT — a
  cancelled job, an SSH session that dropped — puts them back before it exits.
  That matters because `install-bootstrap-runtime` tests nginx too, before
  any brotli step, when it restarts nginx onto an upgraded package; only a
  SIGKILL or a power cut in that moment could still leave it a refusal to
  meet.
- **An nginx from outside Ubuntu 22.04's series** (nginx.org, a PPA).
  `install-bootstrap-runtime` reports `CONFLICT nginx-version … is not the
  Ubuntu jammy series` and its `--apply` never replaces it, so Prepare Host
  stops at its runtime step, before anything of brotli runs, and Verify
  infrastructure fails there too. That nginx also refuses the installed
  brotli modules when it next starts or reloads. Nothing of brotli is edited by
  hand: on the host, remove the apt source that brought the other nginx and
  put Ubuntu's back —
  `apt-get install --allow-downgrades nginx=V nginx-core=V nginx-common=V`,
  with `V` the version `apt-cache policy nginx` lists from the Ubuntu archive —
  then run Prepare Host. With nginx 1.18.0 back, the installed modules fit
  again, and Prepare installs a newer build if the bundle carries one.
- **No modules bundled** (the build failed): installed modules that still fit
  stay as they are; a host that never had brotli stays without:
  `disabled (not bundled …)`.

If Ubuntu ever moves 22.04's nginx to another upstream version, the build
refuses until `nginx-brotli.json` pins that version's tarball and SHA-256.

**How to see its state.** Every `--verify` ends with one line, `BROTLI enabled
— …` or `BROTLI disabled (reason) — nginx serves gzip`. Verify staging or
production infrastructure shows it in the "Nginx compression" group, and
`install-bootstrap-services` in its child contracts
(`nginx-brotli:install-nginx-brotli`). On the host,
`/var/lib/rateguru-nginx-brotli/state.json` holds the same, and a response
shows it directly:
`curl -sI -H 'Accept-Encoding: br' https://<host>/build/assets/<file>.css`
carries `Content-Encoding: br` while brotli is enabled — a HEAD shows it as a
GET does on this nginx, which marks a HEAD header-only only after brotli's
filter has run. A disabled brotli
passes verification; a file missing, changed or left behind, another build's
modules, modules built for another nginx, or a running master that has not
loaded what the files say fail it — the next Prepare Host converges them.

## Slice 5.6: the clean-VPS acceptance — passed

Slice 5.5 built the machinery; 5.6 proved it in reality, on a disposable
Ubuntu 22.04 x86_64 VPS that started with nothing: no RateGuru directories
or accounts, and no PHP, PostgreSQL, Nginx, Redis, Supervisor or rclone.

| Step | Result |
|---|---|
| `bootstrap-host-preflight` on the untouched host | correctly reported a clean, unready host |
| `bootstrap-host --check` | 5.2 NEEDS_APPLY, 5.3 BLOCKED, 5.4 BLOCKED — dependency-aware, nothing misjudged |
| first `bootstrap-host --apply` | 5.2 and 5.3 installed from scratch; 5.4 failed **closed before mutating** on the absent external TLS/Basic Auth material |
| external prerequisites supplied, bootstrap re-run | **resumed at 5.4** — the converged 5.2/5.3 were not rebuilt |
| PRE_DEPLOY | accepted as a terminal state; no `current`/`previous` was fabricated to satisfy a check |
| first real immutable deploy | worked, including the first-deploy Supervisor queue activation |
| health, PHP-FPM, PostgreSQL, Redis, Nginx, queue worker, scheduler path | all exercised |
| `rollback` | worked against real immutable release history |
| local backup + `restore-test`, B2 offsite upload + `offsite-restore-test`, full `backup-cycle` | all worked |
| final verification and repeat `--apply` | idempotent |

The canonical entry point for bringing up a host is `bootstrap-host` (see
its section at the top), with the manual external prerequisites documented
in [`bootstrap-services.md`](bootstrap-services.md).

### The two defects only a clean host could find

Both were **historical-state dependencies**: the staging host had satisfied
them long ago by accident of history, so neither CI nor a re-run against an
already-compliant host could ever have surfaced them. Finding this class of
bug is the entire reason 5.6 existed as a separate gate.

- **An unmanaged trusted helper (fixed in PR #1124).** `deploy` depended on
  the installed `/home/www/rateguru/bin/verify-required-clis`, but
  `install-target-operations` did not manage or install it — so a freshly
  bootstrapped host simply did not have it. It is now a first-class
  root-owned managed operational CLI, with the same transactional
  install/verify/rollback coverage as every other file in the bundle.
- **An identity the clean host never had (fixed in PR #1125).** Immutable
  releases are `deploy_user:code_group` `0750`/`0640` and Nginx runs as
  `www-data`, but clean bootstrap had never added `www-data` to the active
  target's code group. Nginx evaluates `try_files` against `current/public`
  itself, before FastCGI is involved, so the host answered every request
  with HTTP 404 while its error log showed `Permission denied` stat'ing
  `current/public` and `public/index.php`. `www-data` → active-target
  `code_group` is now an explicit bootstrap identity contract, and because
  supplementary groups are fixed at process creation, already-running Nginx
  workers are converged to the new state without unconditional reloads —
  see [`bootstrap-services.md`](bootstrap-services.md).

Neither fix widened the security model: `www-data` gained read-only access
to immutable *code* and nothing else. It is still not in any runtime group,
shared mutable storage is still reached only through the separate narrow
POSIX ACL, releases remain `0750`/`0640`, and no world-readable workaround
was introduced.

### What this does not prove

Phase 5 proves that a brand-new supported VPS can be reproducibly
bootstrapped into a working RateGuru application host. It does **not**
prove disaster recovery. The offsite `restore-test` that passed here shows
a backup is restorable — a different question from reconstructing a lost
application — and closes nothing in Phase 7, which still owns rebuilding a
lost application from the exact `source_sha` its backup's own `release.json`
already carries, restoring application state on a clean server,
application-level verification after recovery, and the timed drill.
