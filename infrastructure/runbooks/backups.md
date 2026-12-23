# RateGuru backup operations

## Three retention concepts, never conflated

Three independent retention policies exist, each with its own semantics:

1. **Release retention** (`cleanup`, registry field `release_retention`) —
   how many deployed release directories stay on disk. The `current` and
   `previous` releases (and pinned releases) are *always* protected,
   regardless of the number. `staging-main` keeps 5. This is deployment
   housekeeping, not a backup policy — deleting an old release directory
   loses nothing that a backup is expected to preserve.
2. **Local backup retention** (`backup`, registry fields
   `local_retention_days` + `minimum_retained_backups`) — an age window over
   the timestamped directories under
   `/home/www/rateguru/backups/<namespace>/`, backstopped by a minimum
   count: the newest `minimum_retained_backups` backups are always kept, no
   matter how old. `staging-main` keeps 5 days, minimum 2.
3. **Offsite (B2) backup retention** (`offsite-retention`, registry fields
   `offsite_retention_days` + `minimum_retained_backups`) — the same
   age-window-plus-minimum-count model over the remote namespace, with a
   window of its own. `staging-main` keeps 14 days, `tits-guru` 30, minimum 2.
   What is over that is hidden at Backblaze, and gone seven days later. With
   `offsite_monthly_months` set, the first whole backup of each of that many
   months back is kept as well (`KEEP monthly: ...`); left out, none is.

The minimum count exists so that age-based deletion alone can never leave a
namespace with fewer than two backups — a paused cron, a long outage, or a
mis-set window shrinks the *age* coverage, never the *count* below two. The
registry validator refuses any target whose `minimum_retained_backups` is
not a strict JSON integer of at least 2.

A backup contains the database dump, storage, `.env`, release metadata, the
server-configuration snapshot and the target's recovery material — **not**
the built application artifact itself, and
there is deliberately no durable artifact archive anywhere in RateGuru: no
dedicated bucket, no artifact-specific credentials, no artifact retention
policy and no backup-to-artifact mapping. GitHub Actions artifacts stay what
they are, temporary CI/deployment transport.

### The backup format: exactly eight files

```text
database.dump                 pg_dump custom format
storage-app.tar.gz            storage/app
environment.env               shared/.env
release.json                  release identity and source_sha
server-configuration.tar.gz   diagnostic snapshot of the target's own host configuration
recovery-material.tar.gz      the target's recovery-scope material, by logical name
manifest.json                 identity, manifest_schema_version 4
SHA256SUMS                    the seven files above, in that order
```

The set is **closed**, and it is stated once, in `common` (the backup format
contract every producer and consumer reads): a backup with a file missing from
its schema's set, or with any file beyond it, is refused wherever it is read
as a whole — `restore-test` and `offsite-restore-test` before the temporary
database exists, `offsite-backup` before `rclone` is invoked (an upload copies
the whole directory, so a stranger would otherwise land in the namespace),
and the restore primitives before a single checksum path is followed.
`SHA256SUMS` is held to the same rule: it names exactly the checksummed files
of the schema, once each, as bare names, checked before `sha256sum --check`
runs.

**Pictures and video** are in `storage-app.tar.gz` while this host has the only
ones. Once the site keeps them at a cloud store it has whole copies of them at
every other connected one and on this host (`docs/architecture/media.md`,
"Copies"), and an archive of them every night would be the same files again. So
`backup` asks the site's database where they are kept. For a cloud store the
archive has their directories, empty, and the manifest says `media: in-copies`;
for this host, and for a site that does not answer, it has them. Nothing is
switched here: moving the site, or moving it back, changes the next archive.

A restore of such a backup keeps the live tree's own media, linked into the
restored tree once the target is stopped. On a new host there are none, and the
restore says so: the site fills its copy there again from the store it keeps
them at, whose keys are in the database. That starts by itself the night after;
to start it at once, on the host:

```bash
cd /home/www/rateguru/TARGET_ROOT/current
sudo -u RUNTIME_USER HOME=/tmp php artisan media:mirror --whole --seconds=20000
```

**On a host that only rehearses a recovery** the restored site has the real
store's keys and works with the real pictures: an upload, an erasure or the
night's clean-up there changes them for visitors too. Rehearse with staging, or
take the stores away from the restored site before its scheduler and workers run:

```bash
sudo -u postgres psql -d DATABASE_NAME \
  -c "UPDATE project_settings SET media_store = 'server'" -c 'DELETE FROM media_stores'
```

Its pictures are then missing, which a rehearsal of the database can live with.

On the day a site moves, take one last full backup by hand before the choice in
Settings → Media, and one after it, which also proves itself by a restore into a
scratch database: `sudo /home/www/rateguru/bin/backup-cycle --target TARGET`.

A backup is written only for a **deployed** target: `current/release.json`
must name a well-formed release and a full 40-character `source_sha`, or
`backup` refuses before the first byte is dumped and writes nothing. A backup
written today is the source of a clean-host recovery, which rebuilds exactly
that commit; a backup with an empty or abbreviated identity would be
reported as a success and found unusable on the worst day.

**`recovery-material.tar.gz`** is what makes a backup usable for a clean-host
recovery without any external material being supplied by hand. `backup`
captures it through `install-target-prerequisites --capture --target T --scope
recovery` — the same prerequisite table Prepare Host installs from, so the
list is never written down a second time. The **recovery scope** is closed:

- every **host-scope** prerequisite, parsed from the committed Nginx vhosts.
  For `staging-main` that is `basic-auth`, `tls-certificate`,
  `tls-private-key`, `tls-dhparams`, `nginx-tls-options`,
  `mail-tls-certificate` and `mail-tls-private-key`. A production target has
  no committed vhost of its own, so for `tits-guru` it is the shared
  mail-capture vhosts' material: `mail-basic-auth`, `mail-tls-certificate`,
  `mail-tls-private-key`, `mail-nginx-tls-options` and `mail-tls-dhparams`;
- plus **`mail-dkim-private-key`**, only for a target whose mail policy
  requires DKIM signing — the target `mail-identity dkim-key` answers
  `required` for, because its mail goes out signed. Today that is `tits-guru`,
  whose key is `/etc/opendkim/keys/tits-guru/rg1.private`. Where the key
  lives, how large it must be and whether it is required come from
  `mail-identity` and nowhere else.

A replacement host has to sign with the very key the published DKIM record
names; that key exists nowhere but on the host it replaces, so it travels in
the backup. Nothing else of the target scope does: `environment.env` is a
backup member of its own, the deploy key is derived by a recovery from the
deployment credential, and the offsite credential is the recovery's own.

Each file is copied under its **logical name**; a certbot link on the host
becomes a plain regular file in the archive; the archive holds top-level
regular files only — no directory, symlink, hard link, device, FIFO, socket,
absolute or nested path, unknown or duplicate name — and a recovery validates
exactly that before extracting a byte. The destination owner and mode are the
installer's decision, never the archive's. Content is never read, hashed,
measured or logged; only names are. A capture that cannot be completed safely
— a prerequisite missing, drifted or unsafe on the host, or a required DKIM
key that is absent, not a usable key under the reviewed policy, or held with
any access but root:opendkim 0640 (or the pre-signer root:root 0600) —
**fails the backup**, and no backup directory is written: a backup missing
this material would be reported as a success and found unusable on the worst
day.

The manifest records **`dkim_public_key_sha256`**: the SHA-256 of the
captured key's PUBLIC half — the DER SubjectPublicKeyInfo the DKIM record's
`p=` value encodes — from `install-target-prerequisites --dkim-fingerprint`,
which asks `mail-identity key-fingerprint`. It is `null` when the archive
carries no key. A clean-host recovery refuses a key that does not reproduce
it. The digest of a public key discloses nothing the DNS does not, and it is
what an operator compares with the published record:

```bash
dig +short TXT rg1._domainkey.tits.guru @1.1.1.1 \
  | tr -d '" \n' | sed 's/.*p=//; s/;.*//' | base64 -d | sha256sum
```

The private key itself is never printed, logged or hashed by any of this.

Never in the recovery material, and never in a backup at all: the rclone
configuration or any B2 credential, the deploy private key, the deploy
`authorized_keys` (a recovery derives the public key from the deployment
credential on the runner), any bootstrap credential, any database password
beyond the ones inside `environment.env`, and any application artifact. The
DKIM key is the one target secret the recovery material carries, and only for
a target whose mail is signed.

The operational bundle carries `mail-identity` and `mail-routing`, with the
three mail contracts they read, for exactly this: the nightly backup runs
from the bundle, and the installed `install-target-prerequisites` asks the
installed `mail-identity` whether the key belongs in the recovery material,
whether it is a usable key, and what its fingerprint is. See
[`install-target-operations.md`](install-target-operations.md).

`server-configuration.tar.gz` is **not** replaced by the recovery material and
the two are not supersets of each other: the snapshot is a forensic record of
how the host was configured, never applied anywhere and never unpacked over
`/`; the recovery material is a closed, explicitly allowed set of
reconstruction inputs for Prepare Host.

That is not a gap waiting to be filled. Recovery rebuilds the application from
`release.json.source_sha` — the exact commit every backup already carries —
through the same one build implementation an ordinary release uses, with the
current trusted build tooling. A commit is already stored, already immutable
and already trusted; a tarball would have to be made all three.
`release.json.release` remains the useful historical identity of what was
running. See [`recover-host.md`](recover-host.md).

## Local backup and restore test

`backup` and `restore-test` accept exactly one selector, `--target TARGET_ID`:

```bash
sudo /home/www/rateguru/bin/backup --target staging-main
sudo /home/www/rateguru/bin/restore-test --target staging-main
```

Both scripts require root unconditionally, as the first action of every
invocation — before argument parsing even runs — matching `deploy`/
`rollback`'s exact contract.

```text
backup namespace = staging
backup root      = /home/www/rateguru/backups/staging
lock (backup)     = /home/www/rateguru/run/backup-staging.lock
lock (restore-test) = /home/www/rateguru/run/restore-test-staging.lock
```

`require_active_target` runs immediately after root authorization — before
the backup root, lock, database binary, `rclone`, or any filesystem work — so
a planned or disabled target is rejected before anything is touched.

### Local retention: deterministic, count-aware, creation-gated

Local retention runs only after the new backup has been fully created and
atomically moved into its final timestamped directory — a failed creation
never triggers retention. Only direct-child directories named
`YYYYMMDD-HHMMSS` participate; auxiliary entries (a `database`, `manifests`
or `uploads` directory, any non-timestamp name, or a timestamp-named plain
file) are never touched. Names are round-trip-validated as real calendar
timestamps — a shape-matching but calendar-invalid name (month 13, day 99)
is skipped outright, never deleted and never counted toward the protected
minimum; offsite retention applies the identical validation to remote
names.

The listing is sorted newest-first by name, and each entry's age derives
from the timestamp in its *name*, never from filesystem mtime — the decision
is deterministic for a given listing. The newest `minimum_retained_backups`
entries are always kept (`KEEP minimum: ...`), regardless of age; entries
beyond the minimum are kept while inside `local_retention_days`
(`KEEP recent: ...`) and deleted once past it (`DELETE expired: ...`). The
just-created backup is the newest entry and therefore always inside the
protected minimum.

### Manifest: schema 4, backward compatible with schema 1, 2 and 3

A backup written by this repository's `backup` carries a
`manifest_schema_version: 4` manifest naming its `target`, `environment` and
`backup_namespace`, alongside the pre-existing `project`, `database`,
`release`, `postgres_version` and `php_version` fields, the leftover
`selector` field described below, and `dkim_public_key_sha256` (a
fingerprint, or `null`). A host writes that schema only once Prepare Host has
reinstalled the operational bundle from a `main` that carries it: until then
its nightly backups are still schema 3. So the schema a host writes is never
assumed — read it from the backup itself (`jq .manifest_schema_version
manifest.json`) before choosing one. The schemas:

| Schema | Files | Recovery material | Clean-host recovery |
|---|---|---|---|
| 1 (no `manifest_schema_version`) | seven | none | refused by name |
| 2 | seven | none | refused by name |
| 3 | eight | the host scope | only for a target whose mail is not signed |
| 4 | eight | the recovery scope, and its key's fingerprint in the manifest | yes |

Schema 3 and 4 carry the same eight files; they differ in what the archive
holds and what the manifest records. `restore-test` validates whichever schema
it finds on the backup it selects:

- always required: `project == rateguru`, `environment` matching the target's
  environment class, `database` matching the resolved database;
- additionally required for schema 2, 3 and 4: `backup_namespace` matching
  the resolved namespace, and a non-null manifest `target` matching the
  target ID given (a schema 3 or 4 manifest always names its target);
- additionally for schema 3 and 4: `recovery-material.tar.gz` present,
  covered by `SHA256SUMS` exactly once, and **certified** by
  `install-target-prerequisites --validate-recovery-material` in the scope it
  was captured in — the host scope for schema 3, the recovery scope for
  schema 4 — safe as data and holding exactly the target's names as the
  installed prerequisite table states them today, top-level regular files,
  nothing else. For schema 4 the manifest must record
  `dkim_public_key_sha256` exactly when the archive carries
  `mail-dkim-private-key`, and `null` when it does not; a carried key must be
  a usable key under the target's reviewed policy, and the fingerprint of its
  public half must be the recorded one — the same proof a clean-host recovery
  makes before it stages anything. Names and that public fingerprint are
  reported; private content never is. `offsite-restore-test` certifies the
  remote backup the same way. A PASS certifies the material the backup's
  **own schema** carries, and nothing more: it is not a judgement that the
  schema covers the target's recovery scope today. A schema 3 backup of
  `tits-guru` passes both restore tests — it is a sound backup of the host
  scope — and is still refused by a clean-host recovery, which needs the DKIM
  key only schema 4 carries. A backup the tests refuse is one a clean-host
  recovery could not be prepared from; a backup they pass qualifies for one
  only when its schema also meets the recovery's own requirement (the table
  above);
- a schema 1 or 2 backup remains fully restorable onto a **live** target, as
  long as the fields above still match. It is **not** clean-host-recovery-
  capable: `recover-host --apply` and the recovery preparation refuse it by
  name, and there is no fallback to hand-supplied material;
- a schema 3 backup also remains fully restorable onto a live target, and is
  still certified for what it is. It stays a clean-host recovery source for a
  target whose mail is not signed (`staging-main`). For a target whose mail is
  signed (`tits-guru`) it carries no DKIM key, so the recovery preparation and
  `recover-host --apply` refuse it as insufficient, by name — no key is ever
  generated or substituted. The first schema 4 backup after the bundle is
  reinstalled is the first one a `tits-guru` clean-host recovery accepts.

Two levels of judgement for the recovery material, on purpose. A **live
restore** (`restore-target`, through `verify-backup`) never applies the
archive, so it judges it as **data only** — a readable archive of top-level
regular files with plain names, through `common`'s shared rule — and
deliberately not against today's prerequisite table: a schema 3 or 4 backup
written under an older table (a changed TLS scheme, a retired mail-capture
vhost) is still a perfectly good source of database and storage, and a live
restore that refused it over material it never installs would be a refusal
about nothing. The strict, vocabulary-aware judgement belongs where the
material is **installed** (`fetch-recovery-material`, on the replacement
machine) and where a backup is **certified** for a clean-host recovery
(`restore-test`, `offsite-restore-test`). `install-target-prerequisites`
applies the same archive-as-data rules on a clean host, where `common` cannot
be sourced; a test pins the two together.

`manifest_schema_version` is recognized strictly, by its JSON type: absent or
JSON `null` is schema 1; a JSON *number* equal to `2` is schema 2; a JSON
*number* equal to `3` is schema 3; a JSON *number* equal to `4` is schema 4.
Any other value — `5`, `0`, the JSON *string* `"2"` or `"3"`, an array, an
object, a boolean — is rejected
outright, before the temporary database is created, with `unsupported backup
manifest schema_version: ...` naming the offending value. The manifest is
proven to be a plain regular file before it is read.

A live restore (`restore-target`, and `restore-test`) **never applies**
`environment.env`, `server-configuration.tar.gz` or
`recovery-material.tar.gz`: they are verified and then never read again.

Manifest validation always completes — like checksum and storage-archive
validation — before the temporary restore-test database is created.

### The offsite-write hold

`backup-cycle`, `offsite-backup` and `offsite-retention` refuse to run at all
while `/home/www/rateguru/run/offsite-write-hold` exists, before their first
child, lock or history record, with `OFFSITE WRITES: HELD — … is refused on
this host`. The marker is placed by a clean-host recovery on the replacement
machine (by the recovery preparation before the offsite credential is
installed, and by `recover-host --apply` before it downloads a byte), so a
recovered machine — a complete host with a backup cron, an uploader and a
pruner, believing it is the target — can never upload into, or prune, the
namespace the target's live host owns. The local `backup` and `restore-test`
are unaffected, and reading the namespace is unaffected. Nothing releases the
hold automatically; removing the marker is part of deliberately adopting the
machine. See [`recover-host.md`](recover-host.md).

## Target-aware offsite backup path

`offsite-backup`, `offsite-retention` and `offsite-restore-test` accept the
same `--target TARGET_ID` selector:

```bash
sudo /home/www/rateguru/bin/offsite-backup --target staging-main

sudo /home/www/rateguru/bin/offsite-retention --target staging-main
sudo /home/www/rateguru/bin/offsite-retention --target staging-main --apply

sudo /home/www/rateguru/bin/offsite-restore-test --target staging-main
```

All three scripts require root unconditionally, as the first action of every
invocation. `require_active_target` runs immediately after root
authorization — before any `rclone` config check, remote listing, local
backup root, lock, temp directory, or database work — so a planned target
(`tits-guru`) is rejected before anything is touched, including before any
Backblaze B2 access.

### Remote namespace

```text
backup namespace = staging
remote root       = rateguru-b2:rateguru-database-backups/rateguru/staging
lock (offsite-backup)      = /home/www/rateguru/run/offsite-backup-staging.lock
lock (offsite-retention)   = /home/www/rateguru/run/offsite-retention-staging.lock
lock (offsite-restore-test) = /home/www/rateguru/run/offsite-restore-test-staging.lock
```

Every remote root and lock filename is built from the target's own
`backup_namespace` (`target_backup_namespace`).

### Retention: side-effect-free dry-run, target-specific retention days

`offsite-retention`'s default mode is a dry-run that lists remote backups and
prints `WOULD DELETE` lines. It never calls `rclone delete` in dry-run mode —
this is a genuine code-path guarantee, not a reliance on `rclone`'s own
dry-run flag. Only `--apply` performs real deletion, and even then: the
candidate set is listed once for a preview, the lock is acquired, the remote
is listed *again* under the lock, and only backups present in that
re-listing are deleted — so a backup uploaded between the preview and the
locked listing is never deleted.

The retention window is read from the target's own `offsite_retention_days`
field in the registry (`target_offsite_backup_retention`), and the minimum
count from `minimum_retained_backups` (`target_minimum_retained_backups`).
Every run protects the newest `minimum_retained_backups` remote backups
unconditionally (`KEEP minimum: ...`), regardless of age; backups beyond the
minimum are kept while inside the window (`KEEP recent: ...`) and become
candidates only once past it. Dry-run and `--apply` share the single
candidate computation — dry-run prints `WOULD DELETE`, apply prints `DELETE`
from its own locked, authoritative recomputation.

### What the server cannot destroy

A deletion only hides a file at Backblaze; the bucket's lifecycle rule destroys
it seven days later. So the key on the host needs no right to destroy anything
(`deleteFiles`), and whoever takes the host can hide every backup and take none
away for good. That holds once three things are so:

1. **The rule.** The bucket `rateguru-database-backups` → Lifecycle Settings →
   *Keep prior versions for this number of days*: 7.
2. **The host's `offsite-retention` hides.** Prepare Host of either target
   installs it. Not before: the earlier one destroys, and with the key below it
   would fail every night.
3. **The key.** On your own computer:

   ```bash
   b2 account authorize
   b2 key create --bucket rateguru-database-backups \
     rateguru-backups-host listBuckets,listFiles,readFiles,writeFiles
   b2 account clear
   ```

   The panel cannot make such a key: there whatever writes can delete. On the
   host, as root, put its two values in the place of the old ones and take the
   line `hard_delete` out:

   ```bash
   nano /root/.config/rclone/rclone.conf
   ```

   Then prove it. The second command has to be refused (`401`), the third one has
   to pass:

   ```bash
   B=rateguru-b2:rateguru-database-backups/key-check
   echo check | rclone rcat "$B/one.txt"
   rclone delete --b2-hard-delete "$B"
   rclone delete "$B"
   ```

   After a night in which both sites' backups went through, delete the old key at
   Backblaze. Not while a GitHub Environment still has it: give
   `PREPARE_RCLONE_CONFIG` and `RECOVERY_RCLONE_CONFIG`, in each that has them,
   the new one first. Not one that only reads: a host that is prepared or
   recovered with it makes its nightly backups with it from then on.

**Seven days are worth something only when somebody notices.** Each site has a
watcher on GitHub, **RateGuru watch: pictures and backups**: every three hours it
looks over that site's backups in this bucket, once the site's Environment has the
key and `BACKUP_BUCKET`
([`media-restore.md`](media-restore.md), "Setting the watch up"). The clean-up
hides only what is older than the site's `offsite_retention_days`, so one file
hidden more than a day sooner is an alarm. So is one stored again under its name,
and a site without a whole backup of the last 36 hours: somebody has stopped
them, or hides each new one. Deleting younger ones by hand sets it off as well,
and so does storing one again that was brought back; it goes quiet once that is a
day old.

**When they were hidden**, first stop the clock: Lifecycle Settings → *Keep all
versions of the file*, and delete the host's key. Then, on your own computer or a
clean host, never on the one they had, with a new key of the same kind, bring the
backup that is needed back as it was at a moment before, and store it again:

```bash
export RCLONE_CONFIG_BACK_TYPE=b2 RCLONE_CONFIG_BACK_ACCOUNT=KEY_ID RCLONE_CONFIG_BACK_KEY=KEY
B=back:rateguru-database-backups/rateguru/NAMESPACE

rclone lsf --dirs-only --b2-version-at 2026-12-23T05:22:49Z "$B"
rclone copy --b2-version-at 2026-12-23T05:22:49Z "$B/NAME" ./NAME
rclone copy ./NAME "$B/NAME"
```

It is in its place again, and everything reads it from there as ever: the
**Restore** workflow, and the recovery onto a new host
([`recover-host.md`](recover-host.md)). Delete `./NAME` afterwards, it holds the
site's `.env`. Put the rule back to 7 days when all is well.

### Manifest validation reuses the same strict schema contract

`offsite-backup` and `offsite-restore-test` validate the manifest of the
backup they select using the identical strict, type-based
`manifest_schema_version` classification as local `restore-test` (absent or
JSON `null` → schema 1; JSON number `2` → schema 2; JSON number `3` → schema
3; JSON number `4` → schema 4; anything else, including `5` and the JSON
string `"2"`, `"3"` or `"4"`, is rejected outright). Schema 2, 3 and 4
additionally require `backup_namespace` to match the resolved namespace, and
a non-null manifest `target` to match the target ID given. The schema decides the closed file set — seven files for schema 1
and 2, eight for schema 3 and 4 — and both scripts require exactly that set.
`offsite-backup` validates the manifest of the local backup it is about to
upload before any Backblaze B2 access check; `offsite-restore-test` validates
the manifest of the remote backup it downloads before creating the temporary
restore database.

## Target-aware backup cycle

`backup-cycle` accepts the same `--target TARGET_ID` selector as every other
backup-path script:

```bash
sudo /home/www/rateguru/bin/backup-cycle --target staging-main
```

`backup-cycle` requires root unconditionally, as the first action of every
invocation. `require_active_target` runs immediately after root
authorization — before the cycle lock, the history file, or any child
command — so a planned or disabled target is rejected before anything is
touched.

```text
backup namespace = staging
cycle lock       = /home/www/rateguru/run/backup-cycle-staging.lock
history file     = /home/www/rateguru/backups/backup-cycles.jsonl
```

### The five-step pipeline, strictly in order, fail-fast

```text
1. backup
2. restore-test
3. offsite-backup
4. offsite-retention --apply
5. offsite-restore-test
```

Every step is invoked with the exact same target the cycle itself received,
and its real stdout/stderr is never suppressed. Each step only runs if the
previous one exited `0`; the first failure stops the cycle immediately, and
the cycle's own exit code is the failing child's exit code, unmodified.

### Retention safety ordering

`offsite-retention --apply` — the one step in this pipeline that actually
deletes old remote backups — only ever runs after local backup, local
restore-test, and the offsite upload have all already succeeded. If any of
those three fails, retention is never reached, so old B2 backups are never
deleted on the strength of a local backup or upload that did not actually
happen. `offsite-restore-test` always runs after retention: if retention
succeeds but the offsite restore-test then fails, the cycle is still recorded
as failed — the retention deletion itself is **not** rolled back; this is a
deliberate, documented limitation, not an oversight.

**This does not delete local backups.** Local retention (pruning old
timestamped directories under `/home/www/rateguru/backups/<namespace>/`,
minimum-count protected — see "Local retention" above) is `backup`'s own
behaviour — `backup-cycle` does not add any local retention of its own.

### Cycle history: one compact JSON record per cycle

Every started cycle appends exactly one line to
`/home/www/rateguru/backups/backup-cycles.jsonl` (created `0600`, inside a
`0700` root-owned directory), generated entirely through `jq -cn`:

```json
{"status":"ok","started_at":"2026-07-29T15:00:00Z","completed_at":"2026-07-29T15:02:00Z","selector":"target","target":"staging-main","environment":"staging","backup_namespace":"staging","completed_steps":["backup","restore-test","offsite-backup","offsite-retention","offsite-restore-test"],"failed_step":null}
```

A failed cycle additionally carries `exit_code` (the failing child's own exit
code) and a `completed_steps` array that only lists the steps that actually
finished before the failure:

```json
{"status":"failed","started_at":"...","completed_at":"...","selector":"target","target":"staging-main","environment":"staging","backup_namespace":"staging","completed_steps":["backup","restore-test"],"failed_step":"offsite-backup","exit_code":1}
```

`selector` is always `"target"` now — a leftover field name from when a
record could be written by either of two interfaces, kept as-is so existing
JSONL history readers do not need to change to parse post-migration records.

A `lifecycle=planned` rejection or a cycle-lock contention writes **no**
history record at all — history only ever records a cycle that genuinely
started (i.e., past the lock). A history write failure after every step
already succeeded still turns the cycle into a reported failure; a history
write failure on the failure path is logged but never replaces the original
child's exit code.

### Cron calls backup-cycle by target

`/etc/cron.d/rateguru-backups` (installed from
`infrastructure/config/cron/rateguru-backups`) calls all three operational
commands — the nightly `backup-cycle`, and the weekly `restore-test` /
`offsite-restore-test` — with `--target`, for every `lifecycle=active` target
and no other. The file is rendered from the registry and from the reviewed
per-target times in `infrastructure/config/backup-schedules.json`, and each
job logs to `/var/log/rateguru/<backup namespace>-*.log`.

`staging-main` and `tits-guru` are both active, so the cron is staging's three
jobs — schedules and log paths unchanged from before the registry-based model
existed — and `tits-guru`'s three, at its reviewed times (03:00 UTC nightly;
Sunday 05:10 and 05:40 UTC restore tests), each logging under its own
namespace. See [`target-perimeter.md`](target-perimeter.md#backup-cron) for the
renderer and how the committed file is regenerated.

**Before `tits-guru`'s first release** its jobs run and refuse, destroying
nothing. `backup` refuses a target whose `current/release.json` does not exist
before a byte is dumped, so the nightly `backup-cycle` fails at its first step
and never reaches the upload, the offsite retention or the offsite restore
test; the weekly restore tests find no backup in the `tits-guru` namespace and
stop before creating a database or a download. The failure is recorded in
`/var/log/rateguru/tits-guru-backup-cycle.log` and in the cycle history every
night until the first release, and is expected. Staging's namespace is never
touched by any of it. The first real `backup-cycle --target tits-guru` is the
production backup acceptance of 8.6, after the first deploy.

### Recovering from an immutable partial upload

If an interrupted upload leaves a stale remote object whose content differs
from the local backup, later `--immutable` retries will fail. Inspect the
timestamped remote backup directory, confirm that it is the incomplete upload,
and perform manual cleanup of that remote directory before rerunning
`offsite-backup`. Never remove a remote directory that has already passed the
offsite restore test.
