# Bootstrap services (Phase 5 slice 5.4)

`infrastructure/scripts/install-bootstrap-services` reproducibly turns a
prepared host (slice 5.2 runtime + slice 5.3 identities/filesystem) into the
configured RateGuru service host required for deployment. It answers the
Phase 5.4 question: *"can we reproducibly turn that prepared host into the
configured RateGuru service host required for deployment?"*

## Usage

```bash
# Read-only slice 5.4 contract validation plus the intended --apply action
# for every unsatisfied item. Runs the 5.2/5.3 prerequisite verifies,
# validates committed service configuration and the source registry, and
# inspects installed state and external prerequisites (presence only).
# Performs no mutation, no service reload/restart, no downloads.
sudo infrastructure/scripts/install-bootstrap-services --check

# Validates the entire plan before the first mutation, then converges the
# service configuration in dependency order, ending with the full --verify
# report.
sudo infrastructure/scripts/install-bootstrap-services --apply

# Read-only slice 5.4 contract gate: exit 0 only when every installed file
# matches its committed source, services are enabled/running, and every
# child installer contract holds for the current host state.
sudo infrastructure/scripts/install-bootstrap-services --verify
```

All modes require root: the prerequisite gates run other root-only
verifies, and even the read-only inspection must see root-owned state
exactly as the mutating path would.

## Ownership boundaries — never blurred

This installer is a coordinator plus the directly-owned service files that
had committed sources but no dedicated installer. It never absorbs a child
installer's logic:

| Component | Owns |
|---|---|
| `install-bootstrap-services` | Phase 5.4 coordination + the directly-owned service configs below |
| `install-target-operations` | `/home/www/rateguru/config/deployment-targets.json`, `deployment.conf`, the operational bundle under `/home/www/rateguru/bin` |
| `install-target-perimeter` | generic deploy/rollback/cleanup wrappers, sudoers, backup cron, legacy-wrapper absence |
| `install-media-fetch-isolation` | the account each target's yt-dlp runs as, the sudo rule, and the nftables table that keeps them off this host's network (bootstrap-host.md, "Media fetch isolation"); its `--check` is a gate before the first change |
| `install-nginx-brotli` | brotli for the host's Nginx: the modules the prepare action built, their load configuration and link, the http-level brotli configuration and the record of what `--apply` concluded (bootstrap-host.md, "Nginx brotli"). Brotli disabled for a stated reason passes its `--verify`, and the reason shows in this report; its `--check` is a gate before the first change, and its `--disable-unfit` runs before the Nginx sites are tested |
| `install-trusted-proxies` | the proxy's addresses Nginx reads the visitor's own address from, for every site of the host — `/etc/nginx/conf.d/rateguru-trusted-proxies.conf`, from `infrastructure/config/trusted-proxies.json` — and the timer that refreshes them once a day (public-site.md, "The visitor's address behind a proxy"). Its `--check` is a gate before the first change; a refresh that could not take a list is a WARN of its own `--verify`, never a failure |
| `install-quic-listener` | the host's one QUIC listener, `/etc/nginx/conf.d/rateguru-quic.conf`: the one server that gives UDP port 443 its socket options (`reuseport`) for every site that speaks HTTP/3 (host-nginx.md, "HTTP/3: the host's one QUIC listener"). Every site this repository renders — staging's vhost below among them — says a plain `listen 443 quic;`. Its `--check` is a gate before the first change: it refuses an Nginx built without HTTP/3, and another server of the host that gives UDP `*:443` or `[::]:443` an option of the socket (`reuseport`, `default_server`, `rcvbuf=`, …); host run only. A target-scoped run never converges it, and refuses — before the first change — to write or enable a target's vhost that speaks HTTP/3 where its `--verify` fails |
| `install-public-storage-access` | the narrow `user:www-data:--x` POSIX ACL on `shared` and `shared/storage` (active targets only) |
| `install-file-host` (`--host media` / `--host static`) | the host names a target's pictures and video, and its built scripts, styles and fonts, are served from: the certificate and the Nginx site of each ([`file-hosts.md`](file-hosts.md)). One whose name does not lead to this host yet waits, which this report shows as a `WARN` with the reason |
| `install-mail-capture` (+ `verify-mail-capture --read-only`) | Mailpit/Mailtrap Local end to end: users, state, units, pinned binaries, their Nginx vhosts — a shared-host-service, never per-target |
| `install-mail-signing` (`--check` / `--verify`) | the host-global DKIM signer end to end: the `opendkim` package, `/etc/opendkim.conf` and its KeyTable, SigningTable and TrustedHosts rendered from the reviewed signing plan, the service, its ownership marker and the signer's read access to each reviewed key (metadata only) — host scope only, never per-target, and a no-op with no reviewed signing identity; see [`mail-signing.md`](mail-signing.md) |
| `install-mail-gateway` (`--check` / `--verify`) | the host-global Postfix mail gateway end to end: the package, `/etc/postfix/main.cf` and `master.cf` rendered from the reviewed mail routing plan, the service and the ownership marker — host scope only, never per-target; see [`mail-gateway.md`](mail-gateway.md) |

Each child is invoked through its own `--apply` only when its own
authoritative `--verify` does not already pass — that is what makes a
second top-level `--apply` produce zero repeated child mutations. A child
apply failure aborts immediately, before any later component, relying on
the child's own transaction for its resources.

## Directly-owned Phase 5.4 files

For every `lifecycle=active` target (today: `staging-main`), installed
transactionally as `root:root 0644` from the committed sources, with the
authoritative parser validating the complete configuration before any
reload:

| Destination | Source | Validated by |
|---|---|---|
| `/etc/nginx/sites-available/rateguru-staging` (+ `sites-enabled` symlink) | `infrastructure/config/nginx/rateguru-staging` | `nginx -t` |
| `/etc/php/8.5/fpm/pool.d/rateguru-staging.conf` | `infrastructure/config/php-fpm/rateguru-staging.conf` | `php-fpm8.5 -t` |
| `/etc/supervisor/conf.d/rateguru-staging-queue.conf` | `infrastructure/config/supervisor/rateguru-staging-queue.conf` (the group of the default and media workers; see [provision-target.md](provision-target.md#two-workers-one-group)) | `supervisorctl reread` (validation only — nothing applied) |
| `/etc/cron.d/rateguru-staging-scheduler` | `infrastructure/config/cron/rateguru-staging-scheduler` | structural cron validation + user/php-binary existence |
| `/etc/ssh/sshd_config.d/70-rateguru-deploy.conf` (host-global) | `infrastructure/config/ssh/70-rateguru-deploy.conf` | `sshd -t` |
| `/etc/postgresql/18/main/conf.d/70-rateguru.conf` (host-global) | `infrastructure/config/postgresql/70-rateguru.conf` | `postgres -C` (the server's own parse of every configuration file) |

Plus one directory: `TARGET_ROOT/shared/storage/logs`
(`runtime_user:runtime_group`, setgid `2770`) — the exact service-support
directory the committed PHP-FPM and Supervisor configs write logs into.
Slice 5.3 deliberately created only `shared` and `shared/storage`; this one
extra descendant exists because committed service configuration references
it. No other Laravel storage descendant (`.env`, `app/public`, `framework`,
uploads) is ever manufactured, and reconciliation touches only the
directory entry itself — existing log files are never recursively re-owned.

If a candidate fails its parser, the previous file/symlink is restored
before any daemon reload could ever see the bad candidate, the restored
configuration is re-validated, and the run fails. SSH is only ever
*reloaded* (never restarted) and only when the installed restriction
actually changed — the active SSH session is never touched.

### PostgreSQL settings

The host's one cluster (`18/main`) gets RateGuru's settings as a single
drop-in its `postgresql.conf` includes (`include_dir = 'conf.d'`); the
distribution's `postgresql.conf` is never edited. The values — `shared_buffers`,
`effective_cache_size`, `work_mem`, `maintenance_work_mem`, the parallel worker
limits and `random_page_cost` — are sized for the machine the targets share
(4 vCPU, 5.8 GiB), and the file explains each. It also turns on statement
statistics for index and query decisions: `shared_preload_libraries =
'pg_stat_statements'`, `pg_stat_statements.max = 5000`,
`pg_stat_statements.track = top` and `track_io_timing = on` (see
[database support](../../docs/architecture/database-support.md#pg_stat_statements);
`install-target-database` creates the extension in each target's database).

> **PostgreSQL is restarted only when the operator asks for it.**
> `shared_preload_libraries` and `pg_stat_statements.max` are read only at a
> server start, so once the file is reloaded PostgreSQL reports them waiting
> for a restart. Staging and production share that one cluster, and a restart
> cuts **both** off their databases for a few seconds, so a Prepare of one
> must never do it under the other unasked. Prepare Host's `restart_postgresql`
> input (`--restart-postgresql` down to this installer) is that consent:
> - **off (the default):** the run installs and reloads the settings, reports
>   `WARN config-test:postgresql — PostgreSQL waits for a restart to apply:
>   shared_preload_libraries … — run Prepare with restart_postgresql`, and
>   carries on; `--verify` says the same, as a WARN. The rollback of a failed
>   run does not restart either.
> - **on:** a pending restart is drift — `--verify` reports it as `DRIFT`, so
>   the orchestrators run this slice instead of skipping it — and `--apply`
>   restarts `postgresql@18-main` once. The first time, choose a quiet moment.
>   Every later run finds nothing waiting for a restart and restarts nothing.
>
> Each Prepare installs the settings and `restore-common` of the branch it runs from — host-wide.
> While the statement statistics are on develop and not yet on main, a Prepare from main (the
> production workflow) puts main's settings back, which preload nothing, and
> main's `restore-common`, which refuses a dump carrying `pg_stat_statements`;
> and main's tooling restarts the cluster for any pending restart without
> asking. So the release should follow soon, and **no production Prepare
> should run in between**.

- **Validation.** `postgres -C shared_buffers --config-file=…/postgresql.conf`,
  run as `postgres`, parses every configuration file the way a start would and
  fails on a syntax error, an unknown setting or a value out of range, without
  touching the running server. `pg_file_settings` cannot serve: it reports a
  setting waiting for a restart exactly as it reports an invalid one.
  `postgres -C` parses `shared_preload_libraries` but loads none of what it
  names, and a start that cannot load a preloaded library does not come up at
  all. So every library it names (`postgres -C shared_preload_libraries`, a
  plain lowercase name each) is loaded once by the running server first
  (`LOAD`, in a session of its own); one that does not load fails the run
  before any reload, with the previous file restored.
- **Apply.** A changed file is validated, then PostgreSQL reloads
  (`pg_reload_conf()`). An unchanged file reloads too when the running cluster
  has not loaded a setting it holds (the running value did not come from the
  file — a reload an earlier run never reached, or an `ALTER SYSTEM RESET` no
  reload followed). If PostgreSQL then reports a setting waiting for a restart
  (`pg_settings.pending_restart`; `shared_buffers`, `shared_preload_libraries`
  and `pg_stat_statements.max` are such settings), the cluster's unit
  `postgresql@18-main` is restarted once — a short interruption of every
  target's database — and the run waits until it answers again. A file that is
  unchanged and loaded, with no restart pending, costs neither a reload nor a
  restart. A setting that a later file overrides (`postgresql.auto.conf`,
  written by `ALTER SYSTEM`) fails the run before any reload or restart, with
  the way out: `ALTER SYSTEM RESET` it (`pg_file_settings` parses the files on
  disk, the candidate included, so it needs neither). A value PostgreSQL reads
  and refuses — `pg_stat_statements.track = bogus` passes `postgres -C` and
  `LOAD`, and the server keeps its default with a WARNING in its log — fails
  the run once it is loaded: any row of RateGuru's file in `pg_file_settings`
  with an error that is not a setting waiting for a restart. For a library's
  own settings that is after the restart that loads the library.
- **Rollback.** A failed run restores the previous file and puts PostgreSQL
  back onto it: the cluster's unit started again if the restart left it down
  (`postgresql.service` is an umbrella that stays active with the cluster
  stopped, so it is never the question), otherwise reloaded, and — with
  `--restart-postgresql` only — restarted when a restart-only setting changed
  back; without it, a WARN says the restart waits.
- **Report.** `config-test:postgresql` is `PASS` when the files parse and the
  running cluster applies every setting it read — naming the libraries it
  preloads (`it preloads pg_stat_statements`) — `WARN` while a restart is
  pending (`DRIFT` with `--restart-postgresql`), `DRIFT` while a setting is
  not loaded yet, `CONFLICT` when a later file overrides RateGuru's settings,
  PostgreSQL refuses one of them, or a preloaded library does not load. While
  the restart that preloads a library waits, the library's own settings
  (`pg_stat_statements.*`) are placeholders the server shows nowhere; they
  are the restart's to load, and are not reported as not loaded.

PostgreSQL's settings, like SSH's, belong to the host run: a target-scoped run
neither reports, installs nor restarts them.

## Prerequisite gate

Before any mutation, both must pass:

```bash
infrastructure/scripts/install-bootstrap-runtime --verify      # slice 5.2
infrastructure/scripts/install-bootstrap-host-layout --verify  # slice 5.3
```

Deliberately NOT `bootstrap-host-preflight --check`: Phase 5.4 is exactly
the slice that creates much of what the preflight expects, so gating on it
would deadlock a clean host. The preflight asserts the identical 5.4
contract *after* the fact (file modes, services, the public-storage ACL,
the service-support log directory), so the two can never disagree.

## PRE_DEPLOY vs DEPLOYED — the clean-VPS architecture note

A clean host before first deployment legitimately has no `current`
release. **Infrastructure bootstrap readiness and application runtime
readiness are distinct states.** Phase 5.4 configures the host so a first
deployment can occur; it must never fabricate an application release
merely to satisfy runtime checks.

- **PRE_DEPLOY** — `TARGET_ROOT/current` is truly absent. All service
  configuration is installed and validated; every static check runs; the
  application-runtime probes are **DEFERRED** with explicit log/report
  lines (never PASS, never faked): the Supervisor queue program is not
  added to the running supervisor (its `directory=current` does not exist
  yet — force-starting it would crash-loop), HTTP health probes do not
  run, and the public-storage HTTP canary is skipped. The supervisor base
  service is enabled/started *before* the program config is installed, so
  a clean host's supervisord never boots into the autostart crash loop.
  The scheduler cron file is installed (its output is discarded, and
  functional scheduler execution becomes testable only after a release
  exists).
- **DEPLOYED** — `current` resolves to a valid immutable release directly
  under `releases/`. The full runtime verification runs: the queue program
  must be stably RUNNING, health probes execute, and the child installers'
  strong HTTP-level checks apply unchanged.
- **BROKEN** — a dangling `current`, a `current` outside `releases/`, a
  non-symlink `current`, or one resolving to a non-directory is a hard
  failure in every mode. Broken release state is never treated as
  PRE_DEPLOY and never repaired by this installer.

`install-target-operations` and `install-public-storage-access` carry the
same split: on a PRE_DEPLOY host they install/verify everything static
(bundle parity, syntax, lifecycle rejection, cleanup dry-run, the ACL via
real `runuser` access checks) and defer only the application-health
probes; on a DEPLOYED host their existing strong verification is
preserved unchanged.

**First-deploy activation (the 5.5/5.6 integration fix — mechanism closed
in 5.5):** `deploy` now ensures the registry-declared Supervisor queue
program is RUNNING after the atomic `current` switch and HTTP health check
— an already-RUNNING worker is left completely untouched (zero supervisor
churn on normal deployments), while a program the PRE_DEPLOY bootstrap
deferred is activated via `supervisorctl reread`/`update` (plus `start`
when needed), scoped to exactly the target program group. Activation
failure fails the deployment, and recovery stops a worker that this deploy
activated so nothing keeps running against a removed `current` — see
`bootstrap-host.md` for the full PRE_DEPLOY → DEPLOYED transition. A
residual window remains while no release exists: the installed committed
config keeps `autostart=true` (it is never rewritten to a fake shape), so a
supervisord restart or host reboot would read it and fail-loop the program
until a release exists — harmless to the host, noisy in supervisor logs,
and ended by the first *successful* deployment. That window covers two
cases: before any deployment has been attempted, and after a **failed**
first deployment — recovery stops the worker it activated, but does not
unregister the program group, so the config's `autostart=true` still
applies on the next supervisord restart. Recovery deliberately does not
remove the program: it does not own the operator's supervisor
registration. The mechanism is exercised end to end by the 5.6 clean-VPS
acceptance.

## Nginx worker supplementary groups (the runtime half of the code group)

Slice 5.3 makes `www-data` a member of every active target's **code group**
so Nginx can traverse and read the immutable release tree
(`deploy_user:code_group`, `0750`/`0640`). That is an account-database fact.

**Supplementary groups are fixed when a process is created.** Adding the
membership therefore does nothing for Nginx workers that are already
running: a host can have a completely correct `/etc/group` and still answer
every request with HTTP 404, with `stat() ... failed (13: Permission
denied)` in the error log. The Phase 5.6 clean-VPS acceptance hit exactly
this, and it is also what a *partially* bootstrapped host looks like when
5.3 is re-run against long-lived Nginx workers.

This slice therefore inspects the two states separately:

| Question | Answered by | Owner |
|---|---|---|
| Is www-data a member of the code group? | the group database | slice 5.3 (`install-bootstrap-host-layout --verify`) |
| Do the *running* workers carry that GID? | `/proc/<pid>/status` of each www-data worker | this slice |

- **`--check` / `--verify`** report the runtime state read-only. Stale
  workers are `DRIFT` (safely remediable), never `CONFLICT`. **No service is
  reloaded, restarted or otherwise touched in either mode.**
- **`--apply`** reloads Nginx — **never restarts it** — when workers are
  stale, always after `nginx -t` has validated the complete installed
  configuration, then bounded-waits for replacement workers carrying every
  required GID and **fails closed** if they never appear.

Nginx convergence is deliberately split in two phases, because site files
are per-target but nginx is one host-wide service. Every active target's site
file and `sites-enabled` symlink is installed first; then the service is
validated (`nginx -t`), reloaded or not, and verified **exactly once for the
whole apply**. Validating and reloading per target would mean N reloads on an
N-target host.

That single reload happens for exactly two reasons: the committed
configuration of *any* active target changed, or *any* active target's
workers are stale. When neither holds there is no reload at all, so a second
`install-bootstrap-services --apply` — and a second `bootstrap-host --apply`
— stays mutation-free. The verification afterwards covers every active
target's code group, so a host serving several active targets requires
www-data to carry every one of them.

## External prerequisites — never generated, copied or read

The committed vhosts being activated reference external secret material.
Before the first mutation, every such file must exist; a missing one fails
closed as:

```text
EXTERNAL PREREQUISITE MISSING: <category> (<path>)
```

naming only the category and path — content is never read, validated or
printed. Categories and current paths:

- `basic-auth` — `/etc/nginx/rateguru-staging.htpasswd`
- `tls-certificate` / `tls-private-key` —
  `/etc/letsencrypt/live/rateguru.staging.myprojects.pp.ua/{fullchain,privkey}.pem`
  and `/etc/letsencrypt/live/staging-mail-capture/{fullchain,privkey}.pem`
- `nginx-include` / `tls-dhparams` —
  `/etc/letsencrypt/options-ssl-nginx.conf`,
  `/etc/letsencrypt/ssl-dhparams.pem` (absolute `include` directives
  carrying a glob pattern are directory sweeps, not single external files,
  and are never treated as prerequisites)

This installer never creates fake certificates, dummy Basic Auth
credentials or self-signed material, and never calls certbot. Likewise,
`shared/.env`, the deploy `authorized_keys` and `/root/.config/rclone/
rclone.conf` are external secret material: reported by presence only
(WARN when absent — their absence never blocks service configuration on a
pre-deploy host), never created, modified or inspected. The actual
clean-VPS secret/DNS/TLS seeding procedure is exercised in slice 5.6 and
generalized in Phase 8.

## Apply order

1. `install-bootstrap-runtime --verify` (5.2 gate)
2. `install-bootstrap-host-layout --verify` (5.3 gate)
3. source registry validation (standalone `targets` CLI) + target-state
   classification + committed service-source validation (including
   registry↔config consistency: pool name, socket, program, runtime user,
   application root, log paths)
4. external prerequisites (fail closed before any mutation)
5. service-support log directory
6. `install-target-operations` (verify → skip | apply)
7. `install-target-perimeter` (verify → skip | apply; strictly after the
   operations bundle it validates)
7a. `install-media-fetch-isolation` (verify → skip | apply; host run only; a target-scoped run never asks it)
8. SSH restriction (install → `sshd -t` → reload only if changed)
9. PHP-FPM pool (install → config test → enable/start → reload only if
   needed → socket verification) — healthy before Nginx runtime
   verification depends on it
10. active-target Nginx (host run: first `install-nginx-brotli
    --disable-unfit`, which takes out a brotli the installed nginx would
    refuse, or a half-installed one, and installs nothing — so it can never
    fail the `nginx -t` below; then install site + enabled symlink; then
    `install-quic-listener` (verify → skip | `--apply --no-reload`, host run
    only), whose `nginx -t` tests the listener beside the sites just written —
    so a damaged installed site this run repairs never stops it — and which
    reloads nothing; then `nginx -t` → ONE reload if running/changed (a listener
    written, or one Nginx has not taken, is a change), enable+start on a clean
    host, and the listener's `--verify` once more, proving the running Nginx
    took it. Nginx never runs the staging vhost's `listen 443 quic;` without the
    one server that gives the socket `reuseport`. A failure anywhere in this puts
    the sites back. Unrelated
    sites, including the distro default, are never removed or disabled —
    a real conflict surfaces via `nginx -t` and is reported, not resolved
    by inventing cleanup policy)
10a. `install-nginx-brotli` (verify → skip | apply; host run only, once the
    sites above have passed `nginx -t`; a target-scoped run never asks it),
    then `install-trusted-proxies` the same way: the proxy's addresses Nginx
    reads the visitor's address from, for every site, and their daily refresh
    (public-site.md, "The visitor's address behind a proxy")
11. Supervisor (base service enabled/started *before* the program config —
    see PRE_DEPLOY above; then install + reread validation; update/start
    the program only on a DEPLOYED target)
12. the host scheduler daemon (`cron`), then each active target's scheduler
    entry under `/etc/cron.d`

    `cron` is a host-global base service like Nginx, PostgreSQL, Redis and
    Supervisor. RateGuru installs and verifies `/etc/cron.d` entries — every
    target's Laravel scheduler and the backup cycle — and until this was owned,
    the daemon that executes them was present only because the base image
    shipped it. A clean host could have carried every scheduler file correctly
    and run none of them.

    Installing the `cron` package enables and starts the unit on Ubuntu, so this
    step is normally already satisfied; it exists for the host where somebody
    disabled or stopped it. A **target-scoped** or `--provisioning` run only
    checks it and refuses — a host-global daemon is not one target's to start.

    Where the schedule lives is unchanged: `/etc/cron.d` files owned by service
    and target provisioning, never a root or user crontab and never a systemd
    timer. A `/etc/cron.d` file has an owner and a mode an installer can install,
    diff and verify; a crontab is mutable state with neither.
13. `install-public-storage-access --apply --target <active>` (active
    targets only — never `tits-guru`)
13a. `install-file-host --host media --target <active>`, then `--host static`
    (verify → skip | apply). Its `--disable-unfit` ran before the sites of
    step 10 were tested: a site whose certificate is gone would fail that test for every site. Never in a
    `--provisioning` run
14. mail capture (`verify-mail-capture --read-only` → skip |
    `install-mail-capture --apply`). Both the skip decision and the
    post-apply confirmation use `--read-only`: the verifier's default
    (`--e2e`) sends mail, deletes messages and bounces
    `staging-mailtrap-local.service`, so using it here would make every
    idempotent `--apply` — and every `--check`/`--verify` — mutating. The
    full acceptance run is an explicit operator command, documented in
    [`mail-capture.md`](mail-capture.md)
14a. mail signing (`install-mail-signing --verify` → skip |
    `install-mail-signing --apply`), after mail capture and before the
    gateway, because the gateway wires each signed listener to the signer and
    requires it listening. Its `--check` ran before the first mutation, so an
    identity that does not render, an installed key that is not a usable one or
    sits in an unknown layout, or an OpenDKIM RateGuru does not own stops the
    run with nothing changed. The mutating `verify-mail-signing --e2e` is an
    operator action, never part of this convergence (see
    [`mail-signing.md`](mail-signing.md))
14b. mail gateway (`install-mail-gateway --verify` → skip |
    `install-mail-gateway --apply`), after mail capture because capture is
    where the staging route delivers and the gateway is not healthy until its
    capture destination listens — and after the signer, for the same reason. Its `--check` already ran before the first
    mutation, so an unrenderable routing plan, or a mail transport agent
    RateGuru does not own, stops the run with nothing changed. The mutating
    `verify-mail-gateway --e2e` is an operator action, never part of this
    convergence (see [`mail-gateway.md`](mail-gateway.md))
15. remaining base services: PostgreSQL and Redis get service enablement
    only — never databases, roles, passwords, `pg_hba.conf` or Redis
    auth/network changes
16. the full `--verify` report as the authoritative close

### HTTP/3 on staging

The staging vhost's public server listens for QUIC beside TCP —
`listen 443 quic;` and `listen [::]:443 quic;`, `http3 on;` — and says
`Alt-Svc: h3=":443"; ma=86400` on every answer, the 401 of its password
included (`always`). Nginx gives a level the `add_header` directives of the
level above only when it has none of its own, so `location /build/assets/`
and `location ^~ /storage/media/`, which set their own `Cache-Control`, say
`Alt-Svc` again. Above the server nothing sets a header — Ubuntu's
`nginx.conf` and the `conf.d` files of brotli, the trusted proxies and the
QUIC listener set none — so the server's own drops none. The
media and static hosts of `install-file-host` do the same
([`file-hosts.md`](file-hosts.md)).

The vhost gives its QUIC listener no socket option: `reuseport` is the host's
one QUIC listener's (step 10, host-nginx.md). Without it the vhost still
passes `nginx -t`, but every worker shares one UDP socket, which spreads a
connection's packets among them. So **Prepare Staging Host** writes the vhost,
converges the listener beside it (`--apply --no-reload`, whose `nginx -t`
tests both), and reloads Nginx once for the two — a damaged installed vhost is
replaced before anything is tested, as it always was. A target-scoped repair,
which never touches the listener, writes or enables the vhost only where
`install-quic-listener --verify` passes: its `--check` reports a missing
listener as `HOST-REQ` (so `repair-target` stops before changing anything),
and its `--apply` refuses before the first change, naming Prepare Host. It
refuses rather than write the vhost without QUIC: that file would be neither
the committed one nor any other, and `--verify` could not tell it from drift.
A repair whose vhost is already the committed one, and enabled, does not ask.

A host on the vhost before HTTP/3 is drift for `--verify` (the installed file
is not the committed one), and **Prepare Staging Host** takes it there: the
vhost and the listener, one `nginx -t` and one reload for both, as for any
change to the committed vhost.

## Transaction and failure safety

Directly-owned files, symlinks, created directories and service
enable/start state changes are recorded per run (backups under
`/var/backups/rateguru-bootstrap-services/<timestamp>-<pid>`). On any
failure before commit, exactly those resources are restored — files and
links byte-identically, freshly-started services stopped again,
freshly-enabled ones disabled — and any service already reloaded with a
new config is best-effort re-validated and reloaded with the restored
one. Child-installer-owned resources are never rolled back here: each
child already performs its own transaction and rollback. There is no fake
"global transaction": packages are never uninstalled, 5.3 identities never
removed, application data never touched.

Application-release safety: `current`, `previous` and `releases/*` are
never modified, no artifact is deployed, no migration/composer/npm/asset
step runs.

## Report vocabulary

`--check` distinguishes:

- **PASS** — installed state byte-identical/compliant;
- **MISSING** — target state absent (`--apply` installs it);
- **DRIFT** — a safe regular installed file differs from its committed
  source (or holds the wrong owner/mode) and `--apply` replaces it
  transactionally;
- **CONFLICT** — wrong type, symlinked/unsafe destination, broken release
  state — operator resolution required, never auto-repaired;
- **DEFERRED** — a runtime application probe that cannot run because the
  target is PRE_DEPLOY (never used to hide a genuine conflict, which keeps
  its own CONFLICT status);
- **WARN** — informational (absent external secret material) — never
  blocks.

The contract is satisfied only with zero MISSING, DRIFT and CONFLICT.

## Idempotency

A second `--apply` on an already-compliant host performs zero meaningful
mutation: no file rewrite, no Nginx/PHP-FPM/SSH reload, no Supervisor
restart, no repeated child-installer mutation, no repeated ACL change, no
mail-capture service restart. The first real staging `--check` should
mostly report PASS — existing correct state is recognized, never
reconstructed gratuitously.

## Real staging acceptance sequence (to be executed, not invented)

```bash
sudo infrastructure/scripts/install-bootstrap-services --check
sudo infrastructure/scripts/install-bootstrap-services --apply
sudo infrastructure/scripts/install-bootstrap-services --verify
sudo infrastructure/scripts/install-bootstrap-services --apply   # second apply: zero mutation
sudo infrastructure/scripts/bootstrap-host-preflight --check
/home/www/rateguru/bin/health-check --target staging-main
```

The slice is only marked completed in `ROADMAP.md` after this sequence
passes on the real staging VPS. The final Phase 5 clean-VPS proof remains
slice 5.6.

## Test overrides

Every probe, tool, child installer and filesystem path can be redirected
through `RATEGURU_BOOTSTRAPSVC_*` environment variables — honored only
alongside `RATEGURU_ALLOW_TEST_OVERRIDES=true`, ignored in production.
`RATEGURU_BOOTSTRAPSVC_FS_ROOT` maps every canonical path onto a fixture
root, which is what lets
`tests/Feature/Architecture/InstallBootstrapServicesTest.php` prove the
clean-host convergence, the DEPLOYED recognition, every broken/drifted
shape, config-test rollback, planned-target protection and idempotency
without the CI runner ever touching a real service or `/etc`.
