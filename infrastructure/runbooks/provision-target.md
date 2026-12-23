# Provision Target

`infrastructure/scripts/provision-target` creates the **non-secret
infrastructure of one planned production target** on a host that is already a
RateGuru host.

```
provision-target --check  --target TARGET_ID
provision-target --apply  --target TARGET_ID
provision-target --verify --target TARGET_ID
provision-target --help
```

All three working modes require root.

## What it does

```
PLANNED PRODUCTION TARGET + ALREADY BOOTSTRAPPED HOST
  -> target-scoped, non-secret infrastructure created
  -> the target is STILL lifecycle=planned
  -> no application is deployed
  -> no public traffic is accepted
```

Concretely, for the one target named on the command line:

* **identities** — the runtime group, the code group, the deploy user's own
  private group, the runtime user, the deploy user, and the two required code
  group memberships (the runtime user, and `www-data`, both of which must read
  immutable release code without owning it);
* **filesystem** — the deploy home and its structural `.ssh` directory, the
  incoming artifacts directory, the root-owned application root, and
  `releases`, `shared`, `shared/storage`, `shared/storage/logs`, `locks` and
  `deployments`, each with the exact owner, group and mode the staging model
  already proved;
* **PHP-FPM** — a pool named by the registry, running as the registry runtime
  user, listening on the registry socket;
* **Nginx** — an **internal-only** vhost whose `server_name` is the registry's
  `nginx.internal_hostname`, answering on loopback only;
* **Supervisor** — the target's queue program configuration, validated and
  installed; the worker itself is deliberately **not started**, and the
  configuration is safe for supervisord to load before the first release
  exists;
* **scheduler** — the target's `cron.d` entry, running as the runtime user
  inside `<application_root>/current`, and doing nothing at all — silently,
  without mailing root once a minute — until that release exists;
* **public storage access** — the same narrow `user:www-data:--x` traversal
  ACL on `shared` and `shared/storage` that every target gets, granted by
  `install-public-storage-access` and nothing else.

## What it does not do

None of the following happens here, and each has its own operation:

* no production `.env` and no `APP_KEY`;
* no PostgreSQL database and no application role — no credential is even read;
* no `authorized_keys` content and no deploy sudo grant, so the target stays
  undeployable through the existing wrappers;
* no `rclone.conf`, no offsite credentials, no backup, no backup schedule;
* no TLS certificate, no Certbot, no public `server_name`, no redirect, no DNS;
* no mail transport, gateway or domain authentication;
* no deployment, no release, no `current`, no `previous`, no migration;
* no queue worker started;
* no change to the target registry, and therefore no lifecycle change.

Each of these appears in the operation's own report as a `DEFERRED` item, so a
reader can tell "not yet, and here is who owns it" from "forgotten".

## State after a successful run

```
TARGET INFRASTRUCTURE: PROVISIONED
LIFECYCLE: planned
APPLICATION: NOT DEPLOYED
PUBLIC TRAFFIC: NOT ACTIVATED
SECRETS: DEFERRED
DATABASE: DEFERRED
QUEUE: DEFERRED
```

This is deliberately **not** called "production ready", because it is not: the
target has no environment file, no database, no deploy authorization, no
backups and no public presence. Saying otherwise in a success line would be the
most dangerous sentence this operation could print.

A terminal success also prints exactly one machine-readable line:

```
RATEGURU_PROVISION_RESULT={"status":"infrastructure-provisioned","target":"…","lifecycle":"planned","environment_class":"production","application_state":"not-deployed","public_state":"not-activated"}
```

It carries identity and state only — never a secret, a credential, a hash of
one, or a path inside a private tree.

## Which operation to reach for

| Situation | Operation |
| --- | --- |
| A new **planned production target** on an existing host | **Provision Target** |
| A clean or new **whole host** | [Prepare Host](prepare-host.md) |
| An **active** target whose own infrastructure drifted | [Repair Target](repair-target.md) |
| The application code should change | `deploy` / `rollback` |
| The **whole server** is gone | [Recover Host](recover-host.md) |
| A target's **data** is wrong | [Restore Target](restore-target.md) |

## Lifecycle: why a provisioned target is still `planned`

Lifecycle records **permission to operate** a target, not whether its
directories exist. So a target whose infrastructure is complete is still
`lifecycle=planned` until someone deliberately changes the registry and that
change is reviewed on its own merits.

Nothing in this operation writes the registry, and `--apply` proves the target
is still `planned` at the end rather than assuming it — the case worth catching
is precisely a target that became deployable while nobody was looking.

Every mode refuses anything that is not a planned production target, and each
refusal is separate because the right next action differs:

* `lifecycle=active` — already in the operational lifecycle; use Prepare Host,
  Repair Target or Deploy;
* `lifecycle=disabled` — a deliberate registry state, not something to build
  around;
* a **planned staging** target — provisioning exists for a new production
  brand; staging is created by the host bootstrap;
* unknown — a typo, or a host whose installed registry predates the target.

## Host prerequisites

Provisioning runs on a host that is **already** a RateGuru host. It is not a
bootstrap, and it refuses rather than quietly becoming one. Every prerequisite
is answered by the mechanism that already owns it, never re-implemented here:

| Prerequisite | Owner |
| --- | --- |
| The installed operational bundle and its runtime registry | `install-target-operations --verify` |
| Supported OS, repositories, packages, binaries, PHP modules | `install-bootstrap-runtime --verify` |
| The RateGuru host roots and the package-created accounts | `install-bootstrap-host-layout`, as `HOST-REQ` in its own report |
| nginx / PHP-FPM / Supervisor / PostgreSQL / Redis enabled and running | `install-bootstrap-services`, as `HOST-REQ` in its own report |

When something is a host problem, the run refuses with

> this is a host prerequisite, not this target's: repair or prepare the host
> first

and prints the specific items the owning installer reported, so there is
nothing to guess at.

### One authority: the trusted bundle

Provisioning reads **everything** out of the bundle it was started from — the
`common` beside `provision-target`, and the
`infrastructure/config/deployment-targets.json` beside that, which is the same
file the child installers read as their source registry. The lifecycle it gates
on, the `application_root` its safety probes look at, and the identities the
installers create are therefore one revision by construction.

The host's own installed bundle is versioned independently and is legitimately
older — a host prepared before this tooling existed has an installed `common`
with no provisioning lifecycle gate in it at all. Reading the lifecycle and the
root through *that* while the installers configure the target from *this* one
would mean inspecting one description of a target and creating another, and
there is no correct way to choose between two registry revisions.

So the installed bundle is a **prerequisite**, proved before this run inspects
or mutates any target state:

```
  HOST-REQ host:install-target-operations — verify failed
  HOST-REQ host:runtime-registry — the host's runtime registry differs from
           this bundle's — <target>'s lifecycle and application_root would be
           read from a registry revision the rest of the host does not have
```

and `--apply` stops there:

> refusing to provision `<target>`: the host is not ready. No target state was
> inspected and no mutation was performed

The fix is the host operation that owns it: refresh the operational bundle
through **Prepare Host**, then re-run provisioning. Provision Target is
target-scoped and never updates host-global tooling itself — silently
installing a newer bundle as a side effect of provisioning one target is
exactly the kind of hidden host change this operation refuses to make.

This matters in practice for the first real production target: the host it
lands on will have an operational bundle installed *before* this tooling
existed. Running Prepare Host first is the expected sequence, and provisioning
detects the state rather than assuming it.

Provisioning never installs a runtime, never rewrites host-global SSH policy,
never touches mail capture, never reinstalls the operations bundle or the sudo
perimeter, and never starts a base service that happens to be down.

## New-target safety

Before any mutation, the run proves the target does not already look like an
application target somebody is using.

**Allowed, and both converge:**

* the target is entirely absent;
* the target was partly created by an earlier provisioning attempt that failed.
  A rerun after a failed attempt is the normal recovery path — a failed attempt
  leaves safely converged pieces converged, and a rerun resumes.

**Refused, before the first mutation:**

* `current` exists;
* `previous` exists;
* `releases` already contains an entry;
* `shared/.env` exists — not because the file is suspect, but because it belongs
  to the **next** onboarding phase. An operator writes it between Provision and
  Configure, so its presence means provisioning is over for this target and
  applying it again is no longer a valid operation. `--check` says so explicitly,
  naming a `phase:` conflict rather than pretending structure is missing.

Nothing is ever deleted, moved or re-owned to make a target look new. There is
no `rm -rf` anywhere in this operation, no recursive `chown` or `chmod`, and no
"let me just move that aside". Unknown existing state fails closed.

## Where a production target's configuration comes from

A production target's Nginx vhost, PHP-FPM pool, Supervisor program and
scheduler cron are **rendered generically from
`infrastructure/config/deployment-targets.json`**. There is no committed
per-brand file, and no list of known brands anywhere in the installer — a
second, third or tenth production brand needs a registry entry and nothing
else.

Registry values are **data** in that rendering, never shell. Nothing is
`eval`'d, nothing is sourced, no `envsubst` runs, and every value that reaches
a rendered file has already been proved to match a closed format: by `targets
validate` at the registry boundary, and again by the installer immediately
before it renders. A value that cannot be rendered safely fails closed instead
of being escaped into submission.

The rendering is deterministic: the same registry renders the same bytes on
every host and in every mode. That is what makes provisioning a planned target
and later verifying it as an active one produce no drift — a byte of difference
between the two would make a correctly provisioned target report as damaged the
moment it was activated.

Two deliberate omissions in the rendered Nginx vhost:

* `public_hostnames` is **not** used;
* there is no TLS listener and no certificate path.

Provisioning a target must not be able to put it on the public internet, and
the way to guarantee that is for the renderer to have no notion of a public
hostname at all.

The public site is a separate site with its own owner, `prepare-public-http`,
run by its own workflows ([`public-site.md`](public-site.md)). It never edits
the internal one.

`environment_class=staging` keeps its existing committed sources, byte for
byte. That configuration is accepted on a real host, and migrating it for
symmetry would buy nothing and cost a second staging acceptance.

### The old shared-production config

`infrastructure/config/nginx/rateguru-production` describes the **old shared
production-root model** — one `/home/www/rateguru/production` tree for every
brand — which the target registry replaced. It is never the service authority
for a production target: sources are resolved by the target's own registry
names, and a production target's files are rendered rather than read.

It is still committed for one reason: `install-target-operations` installs it
as part of the operational bundle and verifies it byte for byte, so deleting
the source would fail that installer's own contract.

It is worth being precise about what does *not* read it.
`install-target-prerequisites` resolves a target's vhost by the registry's own
`nginx.site_name`, plus the two committed mail vhosts — and no registered
target is named `rateguru-production`, so nothing parses this file on behalf of
any target that exists. Its final public/TLS role is settled when a real public
vhost is defined.

Regression coverage keeps it from silently becoming a fallback: neither
`provision-target` nor `install-bootstrap-services` may reference it.

## The queue worker, before the first release

The Supervisor program configuration is installed and validated
(`supervisorctl reread` parses it without applying anything), and the program
is deliberately **not** added to the running supervisor: a `PRE_DEPLOY` target
has no `current` for it to run in. The first real deployment activates it
through the existing deploy mechanism.

That sequencing is not enough by itself, though, and a planned production
target is exactly where it stops being enough. The file lives in supervisord's
own configuration directory, so a supervisord restart or a host reboot loads it
whether anybody asked or not — and a target can wait weeks between provisioning
and its first deployment. The **configuration** therefore has to be the thing
that is safe:

```
directory=<application_root>                # always exists; never current/
command=/bin/bash -c 'if [ ! -d <root>/current ]; then sleep 5; exit 99; fi;
                      cd <root>/current && exec <php> artisan queue:work …'
autostart=true
autorestart=unexpected
exitcodes=99
startsecs=3
startretries=5
```

Read it as one contract:

* `directory` is the application root, which provisioning creates. supervisord
  chdirs there *before* spawning, and a missing directory is a spawn error no
  guard in the command could catch — which is why it is never `current/`.
* the command enters `current/` only once it is really a directory, so Laravel
  is never invoked without a release.
* `exitcodes=99` makes 99 the only *expected* exit. The guard uses it to say
  "nothing to run", and the program settles into `EXITED`.
* `autorestart=unexpected` therefore leaves that alone — and still restarts the
  worker on the `0` it returns every time `--max-time` or `--max-jobs` is
  reached, because 0 is not in `exitcodes`. A deployed target keeps working
  through its hourly turnover.
* the guard outlives `startsecs` on purpose. supervisord treats *any* exit
  before `startsecs` as a failed start and backs off regardless of the exit
  code, so exiting immediately would produce `BACKOFF` → `FATAL` rather than a
  clean stop.
* `startsecs`/`startretries` are otherwise untouched, so a genuinely
  crash-looping worker on a deployed target still reaches `FATAL` instead of
  restarting forever.

One file, before and after activation: nothing is rewritten when `planned`
becomes `active`, and `autostart=true` means a host restart brings a deployed
worker back on its own.

### Two workers, one group

The registry's `supervisor.program` names a **group** of two programs, each
with the contract above:

```
[program:<program>-default]   queue:work redis       --queue=<queue>       --tries=3 --timeout=120  stopasgroup=true   stopwaitsecs=130  queue-worker.log
[program:<program>-media]     nice -n 10 queue:work redis-media --queue=<queue>-media --timeout=900 --max-jobs=50 --memory=512  stopasgroup=false  stopwaitsecs=60  media-worker.log

[group:<program>]
programs=<program>-default,<program>-media
```

The media worker runs the long media jobs (video transcoding). Its connection,
`redis-media`, has a 960 s `retry_after` that outlasts their 900 s timeout. It
runs at a lower CPU priority, so a transcode never crowds out the site.

**Stopping it.** A stop (restore, recovery, a PHP upgrade's restart, an
installer `update` after a configuration change, the stop after a failed first
activation) signals the PHP worker alone (`stopasgroup=false`). ffmpeg, its
child, is never told to quit halfway: it would exit non-zero, and the file
would read as refused. The worker stops after its job; past `stopwaitsecs`
both are killed together (`killasgroup=true`), and the job runs again once
the retry window passes. A successful deployment never stops it: it signals
`queue:restart`, which lets the running job finish.

**On an older release.** In front of the worker, the command waits until the
release in `current/` defines the `redis-media` connection
(`grep -qs redis-media current/config/queue.php`, every 60 s). Meanwhile the
program is RUNNING and starts nothing. A rollback below the release that
added the connection, a restore or recovery aligned to one, or installing the
group before that release is deployed therefore changes nothing for the
checks that want every worker RUNNING; the worker starts within a minute of a
release that has the connection.

Every operation already addresses the worker as `<program>:*` (status, start,
stop) and `supervisorctl update <program>`, so it covers both workers. On a
host that still runs the single-program file, `update <program>` replaces it
with the group by itself: the default worker gets its `stopwaitsecs` to finish
its job, then both workers start. The installer's own rollback restores the
previous file, for every target it installed.

A deploy or rollback treats the group as running only when every process in
it is RUNNING, as it treated the single program. A media worker stuck in
FATAL for some other reason therefore makes the group read as stopped.

`environment_class=staging` keeps its committed program, with the same two
workers and group, in the older `directory=<root>/current` shape. That target has a release, and
re-proving an accepted staging configuration is a separate acceptance.

## Modes

**`--check`** — strictly read-only. Reports the target's identity and
lifecycle, the host prerequisites, the state of this target's infrastructure,
the mutations an `--apply` would make, and every deferred later-phase item.
Creates nothing, not even a lock file. Exit 0 **only** when this target's
infrastructure is already provisioned.

**`--apply`** — builds the whole plan first and refuses as a whole before the
first mutation if anything is unsafe, then converges through the authoritative
installers, verifies through them again, and proves the lifecycle is unchanged.
Convergent: a second `--apply` on a correct target performs zero meaningful
mutation and says `CHANGED: FALSE`.

A failed attempt is never destructively rolled back at the identity level:
accounts and groups are persistent host state, and a rerun resumes rather than
starting over. Service files are transactional and are restored by the owning
installer if their own parser rejects the candidate.

**`--verify`** — read-only, and the authoritative gate. Exit 0 only when the
infrastructure is provisioned, the target is still planned, no application is
deployed and no public traffic is activated.

**`--verify` is monotonic, and that distinction is load-bearing.** It answers *is
this structure still provisioned?* — so onboarding material from a later phase,
specifically the canonical `shared/.env`, does **not** make it fail. `--apply` and
`--check` answer a different question, *may Provision still be applied?*, and
those are phase-bounded: once the `.env` exists the answer is no.

One check used to answer both, and the documented sequence then had no legal
state. `configure-target` requires the `.env` to already exist and calls
`provision-target --verify` as its structural gate — so without the file Configure
refused for a missing `.env`, and with it verify refused. A real Configure run was
stopped at the host by exactly that, on a correctly provisioned target. Keep the
two questions apart:

| Mode | Question | `shared/.env` is a regular file | `shared/.env` path exists but is not one |
|---|---|---|---|
| `--verify` | is this structure still provisioned? | **allowed** — reported as Configure-phase material | `CONFLICT phase:` — **refuses** |
| `--check` | may Provision still be applied? | `CONFLICT phase:` — apply is over, structure still reported | `CONFLICT phase:`, structure still reported |
| `--apply` | same | refuses, before any mutation | refuses, before any mutation |

Three states, not two, because `configure-target` requires a **regular file** (`-f`)
and nothing else will do:

* **absent** — Provision's own phase. Nothing to say.
* **a regular file**, a symlink resolving to one included — Configure-phase material.
  `--verify` stays satisfied; applying Provision is over.
* **a path that is there but is not a regular file** — a directory, a socket, a
  dangling symlink. It fails closed in **every** mode, `--verify` included, because
  Configure cannot proceed on it either: passing verify and then refusing Configure
  for the same file is the original deadlock wearing different clothes. Nothing is
  ever deleted, moved, chmodded or chowned to resolve it.

`--check` is read-only and answers both questions independently. The phase conflict
does not suppress the structural report: a target that was provisioned and has since
been configured still gets its layout and services inspected, so a pool, a Supervisor
program or a directory that has gone missing since is named rather than hidden behind
the conflict. The exit stays non-zero either way.

Past the phase boundary those structural findings are **diagnostic**, and the report
says so. The `-> apply:` line is still printed for each of them — `--check` prints one
for every non-PASS finding that carries a remediation, which the structural ones do and
the `DEFERRED` items deliberately do not — but what it carries changes: instead of a
child installer command it carries a refusal to give one. Those installers answer to
provisioning authorization rather than to the phase gate, so following such a command
would converge exactly what this run has just refused to converge. Repairing structure
on a target that is past provisioning is a decision for its owner, under a reviewed
operation.

What `--verify` must still refuse is deployment-owned state a planned target never
legitimately holds: a `current` or `previous` pointer, or a release in `releases/`.
Neither Provision nor Configure creates those.

## Running it

From a trusted infrastructure checkout on the host, as root:

```bash
cd /path/to/rateguru
./infrastructure/scripts/provision-target --check  --target TARGET_ID
./infrastructure/scripts/provision-target --apply  --target TARGET_ID
./infrastructure/scripts/provision-target --verify --target TARGET_ID
```

The installers it delegates to are resolved relative to the script itself, so a
run always uses one bundle's logic rather than a mixture of two.

## From GitHub

`.github/actions/provision-rateguru-target` is a reusable composite action that
transports a trusted bundle to the host over strict-host-key-checked SSH with
the privileged **bootstrap** credential (never a deployment key), runs
`provision-target --check`, `--apply` and `--verify`, reads the one
machine-readable result line, and removes the bundle on success and on failure
alike.

It is transport and invocation only: it accepts no environment file, no
database password, no deploy key, no rclone config, no TLS material, no mail
secret, no DNS token, no artifact, no source ref, no release and no migration
flag. Every decision belongs to the server-side primitive.

There is deliberately **no operator-facing workflow yet**: this slice ships the
reusable action and the server primitive, not a button that already changes a
production server.

## After provisioning

The target now has infrastructure and nothing else. What remains, in order:

1. the production environment file, the database and its role, the deploy
   authorization and the production GitHub credentials;
2. the production mail gateway and the backup/offsite/retention policy;
3. TLS and the real public routing ([`public-site.md`](public-site.md));
4. the first real production deploy, rollback and operations acceptance;
5. the keys of its watcher: once the target is `active`, the watch on GitHub
   looks for its backups by itself and fails until it has them
   ([`media-restore.md`](media-restore.md), "Setting the watch up").

Until those land, the target has no secrets, no data and no public presence —
which is exactly what a freshly provisioned target should be.
