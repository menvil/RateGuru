# The host's Nginx

Every site of the host — both targets' public and internal sites, their file
hosts, mail capture, and the owner's own n8n site — runs on one Nginx. It comes
from nginx.org's **stable branch**, at or above the minimum in
`infrastructure/config/host-nginx.json` (1.30.9), not from Ubuntu's archive.
Ubuntu 22.04 keeps Nginx at 1.18.0 and only backports fixes into it. nginx.org's
stable releases carry HTTP/3, which the sites this repository renders speak
(see [HTTP/3](#http3-the-hosts-one-quic-listener) below), and take security
releases as they come.

`infrastructure/scripts/install-host-nginx` owns it, as a slice of Prepare Host
right after the base runtime and before anything writes a site.

## Which release, and what holds it there

1. **The runner resolves it.** On the runner, Prepare's step "Resolve the host's
   Nginx release" runs `infrastructure/scripts/nginx-org-release --resolve`. It
   reads nginx.org's index of the stable branch for Ubuntu 22.04. The index is
   signed, and the signature is checked against the key committed in
   `infrastructure/config/nginx-org/signing-key.asc`, which must hold exactly
   the fingerprints the configuration pins. The step takes the newest release
   at or above the minimum and writes it to
   `infrastructure/build/host-nginx/release.json` in the bundle.
2. **Brotli is built for that release.** The next step builds the brotli
   modules for exactly that package. It takes the package and its source from
   nginx.org through apt, so a module and the binary that loads it are always
   one release.
3. **The host installs it and pins it.** On the host, `install-host-nginx`
   installs exactly that release and pins it in
   `/etc/apt/preferences.d/rateguru-nginx-org`: nginx at that version with
   priority 1001, and every other nginx.org package at -1. `apt upgrade` and
   unattended-upgrades never move it between preparations. If they did, the
   brotli modules would stop loading and the next restart would fail.

`--verify` FAILs a release below the minimum. A host on another release than
the one its bundle resolved is DRIFT, for `--check` and `--verify` alike, so
Prepare's `--apply` moves it there, by the same transaction as a switch. With no
resolved release in the bundle (a verification run from the repository),
`--verify` only WARNs when apt knows of a newer release of the branch than the
installed one; the next Prepare takes it.

`install-bootstrap-runtime` reads the same minimum from the same file. Below
it, an nginx of nginx.org's packaging is a WARN there, naming the `host-nginx`
slice: a conflict in the runtime slice would stop Prepare before the slice that
upgrades it. The runtime slice never replaces it.

On a host still on Ubuntu's nginx, nginx.org's repository is written only inside
the switch. Before it, a pin is written that takes nothing from nginx.org
(priority -1). So neither the base runtime's security upgrade of Ubuntu's nginx
nor an operator's apt run can pull nginx.org's nginx outside the switch. A
refusal before the package changes removes the repository, its keyring and the
pin again. Nothing
in the repository names a release: raising the **minimum** is the one change a
security release can require, made in `host-nginx.json`.

The **stable branch** is nginx's even minor numbers (1.28.x, 1.30.x); an odd one
(1.31.x) is mainline. The resolution only picks a stable release, a bundle naming
a mainline one is refused, and `--verify` FAILs a host running one.

### When the runner cannot help

Neither failure stops the preparation on the runner. Both steps are
`continue-on-error` and leave a warning on the run:

- **nginx.org unreachable, so no release is resolved.** The bundle carries no
  release and no brotli modules (there is no release to build them for).
  Every slice runs. A host already on a stable release at or above the minimum
  keeps it, and `install-host-nginx` passes with a WARN. A host still on
  Ubuntu's nginx, or on a release below the minimum or of the mainline branch,
  is refused by `install-host-nginx`: "this bundle resolved no release … —
  nothing was changed". The preparation stops at that slice, and the next one
  with a resolved release goes on from there.
- **The brotli build fails.** The bundle carries no modules, and the resolved
  release is still installed: a security release is not held back for
  compression. Brotli built for the release the host ran is taken out with the
  switch or upgrade, and Nginx serves gzip until the next preparation builds
  brotli for the new release.

## The layout every site relies on

Ubuntu's `nginx-common` gave `/etc/nginx` its shape: an `nginx.conf` that runs
the workers as `www-data`, writes `/run/nginx.pid` and includes
`modules-enabled`, `conf.d` and `sites-enabled`; `snippets/fastcgi-php.conf`
and `fastcgi.conf`; the `sites-*` and `modules-*` directories.

nginx.org's package ships none of that. It replaces `nginx-common` and takes
over the files the two share (`nginx.conf`, `mime.types`, the log rotation, the
init script). It adds its own default site, `conf.d/default.conf`, and runs its
workers as `nginx`.

A switch therefore puts `/etc/nginx` back exactly as it was before the package
changed, with two exceptions: the package's `/etc/nginx/modules` link stays,
and its default site goes. The host's own `nginx.conf` comes back too, with the
worker limits `install-live-updates` raised in it, and so do its own
`fastcgi.conf` and `snippets/fastcgi-php.conf`, whatever they hold.

Ubuntu's files, committed in `infrastructure/config/nginx-org/host-layout`, are
only ever written where a file is missing. Two files of nginx.org's are told
apart by what they hold, never by their name: `nginx.conf` is replaced, and
`conf.d/default.conf` taken out, only while each is exactly what nginx.org's
package shipped, by dpkg's own record of it (the conffile's MD5). A changed one
is the host's own, even one that still says `user nginx;`. A file of the host's
own is never overwritten or removed, and nothing is changed outside a
transaction that saved it first, a switch's or one of its own on a host
already on the release.

`--verify` passes any of these files that is there, a `conf.d/default.conf` of
the host's own included, and is drift only for a missing one or one nginx.org
shipped unchanged. The exception is a host's own `nginx.conf` that is not of
Ubuntu's shape: drift that `--apply` leaves for a person to fix, since the sites
rely on that shape.

A host with no nginx at all is refused. On a host being prepared, the base
runtime slice before this one installs Ubuntu's nginx, and this one switches
it, so a fresh host goes the same way as one that has run for years. CI's
real-Nginx job does the same: Ubuntu's package first, then the switch.

Two more things go with the switch:

- **Log rotation.** The package change leaves nginx.org's own rotation in place
  of Ubuntu's unchanged one. It reopens the logs through `/run/nginx.pid`, and
  the master gives the new files to the `www-data` workers. If the host had
  changed Ubuntu's rotation, that one is kept. Its `invoke-rc.d nginx rotate` is
  an action nginx.org's init script does not have, so `--verify` WARNs: the
  logs would not be reopened after a rotation. Ubuntu's rules, reopening through
  the pid file, are written only where there is no rotation at all.
- **Ubuntu's module packages** (geoip2, image-filter, xslt, mail, stream) go
  with the switch. No site uses any of them: the site's geolocation and image
  processing are PHP's. Their links in `modules-enabled` go with them.

## The firewall

The host opens 80 and 443 through ufw's profile "Nginx Full", which Ubuntu's
`nginx-common` defines. Before the package changes, `install-host-nginx` adds
explicit rules for 80/tcp, 443/tcp and 443/udp (the last one for HTTP/3), with
the comment `rateguru-host-nginx`. The profile going away then changes nothing.
Every other rule is left alone.

## HTTP/3: the host's one QUIC listener

HTTP/3 runs over QUIC, on UDP port 443. Every site that speaks it says
`listen 443 quic;` (and `listen [::]:443 quic;`) in its own server, and Nginx
opens one UDP socket for each address, shared by all of them. The options of a
socket may be given by **one server only**: a second server that gives
`listen 443 quic reuseport` makes `nginx -t` refuse the whole configuration
("duplicate listen options for 0.0.0.0:443"), and with it every site of the
host. QUIC needs one of those options: `reuseport`, a socket for each worker,
so that the packets of a connection keep reaching the worker that holds it.

So one file gives them, and no site's file ever does:

```nginx
# /etc/nginx/conf.d/rateguru-quic.conf — install-quic-listener
server {
    listen 443 quic reuseport default_server;
    listen [::]:443 quic reuseport default_server;

    ssl_reject_handshake on;
}
```

It is the default server for QUIC and serves no name. A handshake for a name
no site serves over HTTP/3 is refused there (`ssl_reject_handshake`), so it
needs no certificate, and the browser stays on TCP. A site's own server, chosen
by the name the browser asks for, answers with its own certificate.

`install-quic-listener` owns it. **Prepare** runs it through
`install-bootstrap-services`, in the host run, once the sites are written and
**before** their one reload (`--apply --no-reload`): its `nginx -t` tests the
listener beside the candidate sites, so a damaged installed site the run
repairs never stops it, and Nginx never runs a site's QUIC listener without the
one that gives the socket its options. A target-scoped repair never converges
it: its `--check` reports a missing listener as `HOST-REQ` wherever it would
write or enable a vhost that speaks HTTP/3, so the repair stops before it
changes anything.

Both `install-quic-listener` and `prepare-public-http` read Nginx's
configuration through one sourced library, `nginx-config-analysis`: a
directive is every token up to its `;`, however many lines it takes, quoted
words and comments read as Nginx reads them, and the options of a socket the
same set for both.

- `--check` refuses, before anything changes, an Nginx built without HTTP/3
  (`--with-http_v3_module`, which this page's release has), a file of that
  name RateGuru did not write, and another server — in `conf.d` or
  `sites-enabled` — whose QUIC listener on `*:443` or `[::]:443` (written
  `443`, `*:443`, `0.0.0.0:443` or `[::]:443`) gives the socket an option of
  its own: `reuseport`, `default_server`/`default`, `backlog=`, `rcvbuf=`,
  `sndbuf=`, `bind`, `ipv6only=`, `fastopen=`, `so_keepalive=`, `deferred`
  or `accept_filter=`. Nginx takes those from one server of an address and
  port, and refuses every site over a second (`backlog=`, `so_keepalive=`
  and the like it refuses on a QUIC listener outright; `--check` names them
  all the same). A QUIC listener on an address of its own (`127.0.0.1:443`)
  is another socket, and is no business of this one; `prepare-public-http`'s
  analysis of the loaded configuration knows the same options;
- `--apply` writes the file beside its place and moves it in, runs
  `nginx -t`, and reloads Nginx when it runs; a refusal puts back what was
  there, written beside it and moved over it the same way. A file whose
  content is the render and whose owner or mode alone is wrong is put right
  in place, with no `nginx -t` and no reload. A reload a run cut short never
  made is made by the next one;
- `--verify` fails on a file that is not the render and, while Nginx runs, on
  any count of UDP sockets on port 443 but one for each worker, on each
  address: the sockets `ss -p` names Nginx's (the master holds every one, for
  the next reload; another program's is not counted), against its processes
  titled `nginx: worker process`.
  `reuseport` gives each worker a socket of its own; one socket the workers
  share is an Nginx that has not taken the listener, though its sites listen
  for QUIC. `--apply` reloads it.

The sites that speak it — the public site (`prepare-public-https`, the
current `public-active` render), staging's vhost (`install-bootstrap-services`)
and the file hosts (`install-file-host`) — say a plain `listen 443 quic;`,
`http3 on;`, and `Alt-Svc: h3=":443"; ma=86400` on every answer. Each is
written only beside the listener: Prepare's host run reloads its sites only
together with it; a target-scoped repair, which never touches it, and `install-file-host` run on
its own refuse to write or enable such a site, with nothing changed, where
the listener's `--verify` fails. Writing the site without QUIC there instead
would leave a file that is neither render, which `--verify` could not tell
from drift. `prepare-public-https` refuses GO LIVE and a refresh, and
**Verify tits.guru HTTPS** fails the live site, on a host where the options
of UDP 443 come from anywhere but this file, or `reuseport` is not among them.

**Every other site of the host** — the owner's n8n site among them — may
speak HTTP/3 the same way: a plain `listen 443 quic;` in its own server, with
its own certificate, beside ours. It must never give that listener an option
of the socket: `nginx -t` would refuse every site, and Prepare's `--check`
stops before it changes anything. Today the n8n site listens on TCP alone,
and a QUIC handshake for its name is refused by the listener, so a browser
keeps asking it over TCP, as before.

The firewall rule for 443/udp is above. Behind Cloudflare's proxy a visitor
speaks to Cloudflare, which speaks HTTP/2 to the host over TCP, so HTTP/3 on
the host matters for what reaches it directly: a name on the grey cloud,
staging (not proxied), and the file hosts while no CDN answers them. Both
proxied zones have HTTP/3 on, so the `Alt-Svc` the origin sends names a
QUIC endpoint Cloudflare's edge does answer; if HTTP/3 is ever switched off
in a proxied zone, the origin's `Alt-Svc` should go with it.

### What a release with it does

1. **Prepare Staging Host** (from `develop`): staging's vhost and the
   listener, tested together and taken in one reload, then the file hosts'
   sites, each with `nginx -t` and a reload. **Verify Staging
   Infrastructure** then passes `quic-listener`.
2. Merge into `main`.
3. **Refresh tits.guru public site** (from `main`): the live site from the
   render before HTTP/3 (`no-http3`) to the current one, proved by its word
   `http3` (public-site.md, "A live site's render").

### Rehearsal (2026-12-29, an Ubuntu 22.04 container)

nginx.org's 1.30.9 on Ubuntu 22.04's OpenSSL 3.0.2, in Ubuntu's layout, 8
workers. The sites as the host has them before the change — staging's vhost,
the live public site on `no-http3`, the four file hosts — the default site,
and an n8n-like site of the owner's: a proxy on `443 ssl` with `http2 on`, no
QUIC. HTTP/3 was asked with aioquic.

| Check | Result |
|---|---|
| Before | nothing on UDP 443; the n8n site over HTTP/2 |
| `install-quic-listener --check`, `--apply`, `--verify` | MISSING then written, `nginx -t`, one reload; a UDP 443 socket for each of the 8 workers, on 0.0.0.0 and [::] |
| The new renders, `nginx -t` and a reload | passes; `reuseport` in the listener alone, a plain `listen 443 quic;` in each of our six sites; still 8 sockets an address |
| HTTP/3 to each of our names, on 127.0.0.1 and ::1 | ALPN `h3`, `Alt-Svc: h3=":443"; ma=86400`: tits.guru's render word `http3` (200), staging 401 (its password), each file host's file 200 |
| 30 HTTP/3 requests in a row across the workers | all answered |
| Alt-Svc over TCP on `/` (502, no PHP-FPM), a missing build file and AVIF (404) and the render word | on each; `Cache-Control: no-store` kept beside it, and the media host's CORS and cache headers too |
| The n8n site | HTTP/2 and HTTP/1.1 as before, on 127.0.0.1 and ::1; a QUIC handshake for its name, or a name nobody lists, refused by the listener |
| The n8n site given a plain `listen 443 quic;` | `nginx -t` passes, it answers over HTTP/3 beside ours, ours still do, `--verify` passes |
| … or `listen 443 quic reuseport;` | `nginx -t` refuses: "duplicate listen options for 0.0.0.0:443"; `--check` names it |
| Without the listener | the sites pass `nginx -t` and share one socket an address; `--verify` fails; `--apply` on the running Nginx gives a socket for each worker again, and HTTP/3 answers |
| Another server of the owner's with `listen [::]:443 quic rcvbuf=1m;`, `listen 443 quic sndbuf=1m;`, `listen 0.0.0.0:443 quic bind;` or `listen *:443 quic reuseport;` | `nginx -t` refuses each: "duplicate listen options for [::]:443" / "for 0.0.0.0:443"; `--check` names the line |
| … with `listen [::]:443 quic backlog=511;` | `nginx -t` refuses it on QUIC at all ("incompatible with quic"); `--check` names it |
| … with `listen 127.0.0.1:443 quic reuseport;` | `nginx -t` and `--check` take it: another socket |
| The listener written, the running Nginx not told, its sites on one shared socket | `--verify`: "for its 8 worker(s) Nginx holds 1 UDP socket(s) on 0.0.0.0:443, not one each"; `--apply` reloads, and 8 sockets an address |
| `install-file-host` writing a site of the render before HTTP/3 | without the listener it refuses, and the site stays as it was; beside it, it writes the site, and the name answers over HTTP/3 |

## The switch, and the way back

`--apply` on a host that runs Ubuntu's 1.18.0 goes in this order:

1. **Checks.** `nginx -t` must pass. The answer of every site is recorded: each
   name each server lists, on each IPv4 port it listens on, plus an unlisted
   name per port. Names and addresses are read as nginx reads them, their
   quotes and escapes undone. A server with no `listen` is asked on port 80,
   where nginx puts it. One that listens only on IPv6 (without
   `ipv6only=off`) or only for QUIC has no IPv4 TCP port to ask, and is left
   out.
2. **The way back is saved** in a new directory beside the last one. Only when
   it is whole (every archive reads, every package to put back is there) is
   `/var/lib/rateguru-host-nginx/rollback`, a link, turned to it in one rename,
   and the last one removed. A refused or interrupted preparation leaves the
   last change's way back exactly as it was. The new one holds:
   - Ubuntu's packages as `.deb` files, so going back never depends on what the
     archive still offers. Ubuntu drops a version from its index once a newer
     one is out. The installer asks the archive's index, not dpkg: if the
     installed revision is gone from the archive, the newest revision of the
     same release is saved instead. If the archive offers none, the switch is
     refused;
   - `/etc/nginx`, the brotli files and the log rotation;
   - the apt files as they were before this run, as `apt-files.tar` (absent
     when there were none).
3. **The packages change.** While they do, a `/usr/sbin/policy-rc.d` of the
   installer's own denies every action, so no package script starts or stops
   a service. A `policy-rc.d` the host already has may allow some, so it is
   kept aside in `/var/lib/rateguru-host-nginx/policy-rc.d.original` and put
   back afterwards; the installer's own is removed only when there was none.
   The old Nginx keeps serving, and nginx.org's package never starts with its
   own `nginx.conf`. A hold a killed run left behind is put back by the next
   `--apply` before anything else, and `--verify` calls it drift.
4. **The layout comes back.** `/etc/nginx` is restored. Then every module
   loader the new binary cannot load comes out, since a module built for
   another release stops Nginx from starting. Each loader in `modules-enabled`
   but brotli's is tried on the new binary, in the order `nginx.conf` reads
   them. Brotli's own installer then takes brotli out and records why
   (`install-nginx-brotli --disable-unfit`). `nginx -t` runs.
5. **One restart.** Nginx restarts: a new binary needs a restart, a reload keeps
   the old one. Every recorded answer must still hold:
   - a site that answered with 2xx or 3xx still answers with 2xx or 3xx;
   - a 4xx stays the same 4xx (a 401 that became a 200 would mean a password
     prompt is gone);
   - a site that failed (5xx) or did not answer before is not judged.

   Each answer is asked again a few times, a couple of seconds apart, before it
   is judged. A backend's passing 502 or 429 does not force a rollback, but a
   refused connection, a TLS failure or a 404 for a site that answered does.

From the package change on, every step runs under one guard, and so does a
TERM, INT, HUP or PIPE: a cancelled job or a dropped SSH session rolls back like
a failed step. A signal waits for the command it arrives during, so a TERM while
apt runs rolls back once apt is done; a `dpkg --configure -a` comes first, in
case the signal reached dpkg too. A failure of any step puts everything saved
back, in this order: the apt files first, then the packages, `/etc/nginx`,
brotli and the log rotation. They come back exactly: `/etc/nginx` whole, and
the brotli modules under their own `<name>-<sha12>.so` names, with nothing the
transaction added left beside them. Nginx restarts and the answers are proved
again. When that cannot be done or proved, the installer says CRITICAL and
exits 2. No signal interrupts the way back. An upgrade within the branch is the
same transaction.

Ubuntu's nginx packages still installed beside nginx.org's, which `--verify`
calls drift, are removed the same guarded way, even when the release already
matches. If that rolls back, `/etc/nginx` comes back without the links to those
packages: they stay removed, and nginx would refuse links to modules that are
gone.

The bootstrap slice that follows runs `install-nginx-brotli --apply`, which
brings the modules built for the new release.

## What a release does

Staging and production share the host, so the switch happens once, for every
site, during the first Prepare after the change.

Have the release pull request into `main` open and green before step 1.

1. **Prepare Staging Host** (from `develop`). It converges host-global state
   for every target, so this is where the switch runs. Expect one Nginx
   restart, a few seconds long.
2. **Verify Staging Infrastructure** (from `develop`).
3. **Merge the release into `main`.** Do this straight after step 2. Every
   production workflow checks out `main`, and before this change `main`'s
   runtime slice accepts only Ubuntu's nginx: once the host runs nginx.org's
   build, it reports `CONFLICT nginx-version`. So **Verify Production
   Infrastructure**, **Prepare tits.guru host** and any other production
   preparation or verification fail until `main` has this change. A Prepare
   from an older `main` would also install that `main`'s older builds, such as
   the live-updates server's. Keep the window between step 1 and this merge
   short.
4. **Verify Production Infrastructure** (from `main`).
5. **Prepare tits.guru host** (Prepare Production Host, from `main`), when the
   release asks for it. It finds Nginx already switched, and the slice is a
   no-op.

A recovery preparation (Recover staging or production) runs the same slice. It
runs after the backup's material is fetched and before anything writes a site,
so a replacement host meets the same minimum.

CI's "Public HTTP on a real Nginx" job installs Ubuntu's nginx first, as the
base runtime slice does on a host, then runs `install-host-nginx --apply` itself
on the runner. It uses the committed configuration with the runner's Ubuntu
suite.

### What the comparison of answers does not see

The servers whose answers are recorded and compared are the ones in the files
Ubuntu's layout includes at http level: `sites-enabled` and `conf.d` (and
`sites-available`). A server in a file included from anywhere else, or one
whose `listen` or `server_name` comes from a snippet it includes, is not asked,
and a change in its answer does not roll a switch back. The host's sites today
are all in `sites-enabled`, with their names and ports in the site file itself.

The public site's own render (`prepare-public-https --refresh`, workflow
"Refresh tits.guru public site") runs on either Nginx. It may come before or
after the switch. The usual order is after, since Prepare first lays down the
files it includes.

## Rehearsal (2026-12-28, an Ubuntu 22.04 container)

The container was set up as the host is: Ubuntu's nginx 1.18.0-6ubuntu14.25
with the same six module packages; a PHP-FPM site through
`snippets/fastcgi-php.conf`; a static site; a proxy on 80 and 443 like the n8n
site; the default site; ufw active with "Nginx Full"; the worker limits raised.

| Check | Result |
|---|---|
| nginx after the switch | nginx/1.30.9, built `--with-http_v3_module --with-http_realip_module --with-compat` |
| The sites | All 8 recorded answers the same; PHP served a 300 KB upload |
| Workers | `www-data` |
| ufw | Rules for 80/tcp, 443/tcp and 443/udp added |
| Pin | apt's candidate stays 1.30.9-1~jammy; other versions at -1 |
| Logs | rotated, and nginx wrote to the new file |
| `--apply` again | changed nothing |
| A site with `ssl on;` (1.18 accepts it, 1.25.1 and later refuse it) | `nginx -t` failed on 1.30.9; Ubuntu's nine packages, `/etc/nginx` and the apt files came back; every site answered as before |
| Brotli | `build-nginx-brotli` built both modules for 1.30.9-1~jammy (its own load test: a 23,384-byte stylesheet answered with 2,269 bytes of brotli); `install-nginx-brotli --apply` enabled them on the switched container, and a site answered `Content-Encoding: br` |

A second rehearsal started from the host as it is now: Ubuntu's 1.18.0 with
brotli built for 1.18.0 and enabled (a stylesheet answered with
`Content-Encoding: br`), and a module loader of the operator's own, built for
1.18.0, in `modules-enabled`:

| Check | Result |
|---|---|
| A site 1.30.9 refuses (`ssl on;`) | The operator's loader came out ("version 1018000 instead of 1030009"), brotli was disabled for "module built for nginx 1.18.0, host now runs nginx 1.30.9", then `nginx -t` failed on the site and the switch rolled back. Every path of `/etc/nginx`, the apt files, `/usr/lib/nginx/modules`, brotli's record and `policy-rc.d` came back byte for byte, the modules under their `-<sha12>` names; the stylesheet answered `br` on 1.18.0 again |
| A TERM while apt changed the packages | The rollback ran once apt was done ("interrupted by SIGTERM during the package change"); everything came back byte for byte, and `br` again |
| The switch | Both loaders out before `nginx -t`; every site answered as before; brotli's record says why it is disabled; the bootstrap's `install-nginx-brotli --apply` then enabled brotli built for 1.30.9, and `br` again |
| `policy-rc.d` | The image's own (`exit 101`) was kept aside: dpkg ran under the installer's own hold, and the image's came back byte for byte |

A third started from nginx.org's 1.28.3 with brotli built for it, and a bundle
that resolved 1.30.9:

| Check | Result |
|---|---|
| `--check` | `DRIFT release: this bundle resolved 1.30.9-1~jammy, the host runs 1.28.3-1~jammy` |
| `rsync` failing once after the package change | The upgrade rolled back to 1.28.3-1~jammy. The pin, the repository and the keyring came back byte for byte (apt's candidate stays 1.28.3-1~jammy), and so did brotli built for 1.28.3; `br` again |
| The upgrade | 1.30.9-1~jammy; brotli for 1.28.3 out before `nginx -t`, then brotli for 1.30.9 enabled; `--verify` passes |

A fourth started from Ubuntu's 1.18.0 with brotli built for it and the host's
own `fastcgi.conf` and `snippets/fastcgi-php.conf`:

| Check | Result |
|---|---|
| A bundle with no release | Refused ("this bundle resolved no release … — nothing was changed"); nothing changed, byte for byte. With a hold a killed run had left over the image's own `policy-rc.d`, the hold was put back first, then the refusal |
| The switch | Both FastCGI files kept byte for byte. The package left nginx.org's log rotation in place of Ubuntu's unchanged one; after `logrotate -f`, the new `access.log` was `www-data:adm` and nginx wrote to it |
| The next change refused while preparing (`apt-get download` failing) | The last change's way back unchanged, file by file, and nothing half-prepared beside it |
| A bundle with no release on the switched host | `--verify` passed with `WARN release … the host keeps nginx.org's 1.30.9-1~jammy` |
| The manual recovery below | Back on 1.18.0. Every path of `/etc/nginx` (the host's FastCGI files included), the apt files, the modules, brotli's record and `policy-rc.d` byte for byte as before the switch; `br` again |

A fifth started from Ubuntu's 1.18.0 with a `conf.d/default.conf` of the host's
own (a server on port 8090) and a site with quoted names and no `listen`:

| Check | Result |
|---|---|
| The switch | The host's `default.conf` kept byte for byte and passed as the host's own. The quoted names were asked as `quoted.test` and `single.test` on port 80, as was the server on 8090; every site answered as before |
| dpkg's record | The MD5s `dpkg-query -W -f='${Conffiles}'` gives for `nginx.conf` and `conf.d/default.conf` are those of the files in nginx.org's package |
| nginx.org's `default.conf`, unchanged, on the switched host | Drift; `--apply` took it out in a transaction of its own (a new way back first) |
| An `nginx.conf` changed by a person that still says `user nginx;` | Kept byte for byte; drift for a person, and the slice failed |
| nginx.org's `nginx.conf`, unchanged | Replaced by Ubuntu's in a transaction; workers `www-data`; the sites answered |

Two things were not shown in a container:

- **systemd.** A stand-in `systemctl` ran Nginx directly.
- **ufw.** The first rehearsal's container ran ufw with "Nginx Full"; the later
  ones could not enable it.

HTTP/3 on nginx.org's 1.30.9 with Ubuntu 22.04's OpenSSL 3.0.2 was shown
separately. A `listen 443 quic` server answered a real HTTP/3 request
(ALPN `h3`).

## By hand, on the host

Check it with `install-host-nginx --verify`, from a bundle. Prepare runs it as
its `host-nginx` slice.

If the last applied change has to be undone by hand, the files a failure would
have used are in `/var/lib/rateguru-host-nginx/rollback`, a link to the
directory of the last change. Each change replaces it only once its own is
whole, so it undoes exactly the last one, whichever it was:

- **a switch from Ubuntu's nginx.** The host gets Ubuntu's 1.18.0 back, and no
  apt file of nginx.org's (there were none before);
- **an upgrade within nginx.org's branch.** The host gets the previous release
  back, with its pin, repository and keyring exactly as they were, so the
  release and the brotli modules built for it stay together;
- **the removal of Ubuntu's packages left beside nginx.org's.** Only
  `/etc/nginx` comes back, without the links to those packages. Its `debs`
  directory is empty: nginx.org's nginx cannot load them, so they stay
  removed.

The steps are the same for all three. Run them as root, as one script: it stops
at the first command that fails, and it stops before `/etc/nginx`, brotli or
the modules change if the saved packages do not install.

```bash
bash -eu <<'RECOVER'
r=/var/lib/rateguru-host-nginx/rollback
saved=/var/lib/rateguru-host-nginx/policy-rc.d.original
# Hold every service, keeping the host's own policy-rc.d aside. One the
# installer left behind (its marker line) is not the host's.
# A link is kept as the link it is (cp -P), never followed.
if { [ -e /usr/sbin/policy-rc.d ] || [ -L /usr/sbin/policy-rc.d ]; } \
    && ! grep -qs 'install-host-nginx holds every service' /usr/sbin/policy-rc.d; then
    cp -P -p /usr/sbin/policy-rc.d "${saved}"
fi
# The hold written beside it and renamed over it: a link there is replaced,
# and what it points to is left alone.
printf '#!/bin/sh\n# RateGuru — install-host-nginx holds every service while the nginx packages change.\nexit 101\n' \
    > /usr/sbin/policy-rc.d.rateguru-new
chmod 0755 /usr/sbin/policy-rc.d.rateguru-new
mv -fT /usr/sbin/policy-rc.d.rateguru-new /usr/sbin/policy-rc.d
# However this ends: the host's own policy-rc.d back, the link itself if it
# was one, or none.
trap 'if [ -e "${saved}" ] || [ -L "${saved}" ]; then mv -fT "${saved}" /usr/sbin/policy-rc.d; else rm -f /usr/sbin/policy-rc.d; fi' EXIT
# The apt files as they were before the change: the pin first.
rm -f /etc/apt/preferences.d/rateguru-nginx-org /etc/apt/sources.list.d/rateguru-nginx-org.sources \
      /etc/apt/keyrings/rateguru-nginx-org.gpg
if [ -f "${r}/apt-files.tar" ]; then tar -C / -xpf "${r}/apt-files.tar"; fi
dpkg --configure -a
if ls "${r}"/debs/*.deb >/dev/null 2>&1; then
    if ! apt-get install -y --allow-downgrades -o Dpkg::Options::=--force-confold "${r}"/debs/*.deb; then
        echo "STOP: the saved packages did not install. /etc/nginx, brotli and the modules are as they were before this; fix what apt says, then run this again." >&2
        exit 1
    fi
fi
# /etc/nginx exactly as it was, without links to module packages that are gone.
work="$(mktemp -d)"
tar -C "${work}" -xpf "${r}/etc-nginx.tar"
rsync -a --delete "${work}/etc/nginx/" /etc/nginx/
find /etc/nginx/modules-enabled -xtype l -delete
# Brotli and the log rotation exactly as they were.
rm -f /usr/lib/nginx/modules/ngx_http_brotli_*.so /etc/logrotate.d/nginx
rm -rf /var/lib/rateguru-nginx-brotli
if [ -f "${r}/other.tar" ]; then tar -C / -xpf "${r}/other.tar"; fi
nginx -t
systemctl daemon-reload
systemctl restart nginx
RECOVER
```

The next Prepare switches or upgrades it again. Until a reviewed change says
otherwise, `--verify` fails a host on Ubuntu's nginx.
