# The host's Nginx

Every site of the host — both targets' public and internal sites, their file
hosts, mail capture, and the owner's own n8n site — runs on one Nginx. It comes
from nginx.org's **stable branch**, at or above the minimum in
`infrastructure/config/host-nginx.json` (1.30.9), not from Ubuntu's archive.
Ubuntu 22.04 keeps Nginx at 1.18.0 and only backports fixes into it. nginx.org's
stable releases carry HTTP/3, which the sites will be given in a change of their
own, and take security releases as they come.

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

If the resolution fails (nginx.org unreachable), the bundle carries no release.
A host already on nginx.org at or above the minimum keeps its release. A host
still on Ubuntu's nginx is refused, and the preparation stops at this slice.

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
worker limits `install-live-updates` raised in it. A host that had no Nginx gets
Ubuntu's files, committed in `infrastructure/config/nginx-org/host-layout`.

Two more files are taken care of:

- **Log rotation** is Ubuntu's. It reopens the logs through the pid file,
  because nginx.org's package has no init script action for that.
- **Ubuntu's module packages** (geoip2, image-filter, xslt, mail, stream) go
  with the switch. No site uses any of them: the site's geolocation and image
  processing are PHP's. Their links in `modules-enabled` go with them.

## The firewall

The host opens 80 and 443 through ufw's profile "Nginx Full", which Ubuntu's
`nginx-common` defines. Before the package changes, `install-host-nginx` adds
explicit rules for 80/tcp, 443/tcp and 443/udp (the last one for HTTP/3), with
the comment `rateguru-host-nginx`. The profile going away then changes nothing.
Every other rule is left alone.

## The switch, and the way back

`--apply` on a host that runs Ubuntu's 1.18.0 goes in this order:

1. **Checks.** `nginx -t` must pass. The answer of every site is recorded: each
   name each server lists, on each IPv4 port it listens on, plus an unlisted
   name per port.
2. **The way back is saved** in `/var/lib/rateguru-host-nginx/rollback`:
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
matches.

The bootstrap slice that follows runs `install-nginx-brotli --apply`, which
brings the modules built for the new release.

## What a release does

Staging and production share the host, so the switch happens once, for every
site, during the first Prepare after the change.

1. **Prepare Staging Host.** It converges host-global state for every target,
   so this is where the switch runs. Expect one Nginx restart, a few seconds
   long.
2. **Verify Staging Infrastructure** and **Verify Production Infrastructure.**
3. **Prepare tits.guru host** (Prepare Production Host), when the release asks
   for it. It finds Nginx already switched, and the slice is a no-op.

A recovery preparation (Recover staging or production) runs the same slice. It
runs after the backup's material is fetched and before anything writes a site,
so a replacement host meets the same minimum.

CI's "Public HTTP on a real Nginx" job runs `install-host-nginx --apply` itself
on the runner. It uses the committed configuration with the runner's Ubuntu
suite.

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
have used are in `/var/lib/rateguru-host-nginx/rollback`. Each transaction
replaces them, so they undo exactly the last one, whichever it was:

- **a switch from Ubuntu's nginx.** The host gets Ubuntu's 1.18.0 back, and no
  apt file of nginx.org's (there were none before);
- **an upgrade within nginx.org's branch.** The host gets the previous release
  back, with its pin, repository and keyring exactly as they were, so the
  release and the brotli modules built for it stay together;
- **the removal of Ubuntu's packages left beside nginx.org's.** Only
  `/etc/nginx` comes back. There is no `debs` directory: nginx.org's nginx
  cannot load those packages, so they stay removed.

The steps are the same for both:

```bash
r=/var/lib/rateguru-host-nginx/rollback
saved=/var/lib/rateguru-host-nginx/policy-rc.d.original
# Hold every service, keeping the host's own policy-rc.d aside. One the
# installer left behind (its marker line) is not the host's.
if [ -e /usr/sbin/policy-rc.d ] && ! grep -q 'install-host-nginx holds every service' /usr/sbin/policy-rc.d; then
    cp -p /usr/sbin/policy-rc.d "${saved}"
fi
printf '#!/bin/sh\n# RateGuru — install-host-nginx holds every service while the nginx packages change.\nexit 101\n' \
    > /usr/sbin/policy-rc.d && chmod 0755 /usr/sbin/policy-rc.d
# The apt files as they were before the transaction.
rm -f /etc/apt/preferences.d/rateguru-nginx-org /etc/apt/sources.list.d/rateguru-nginx-org.sources \
      /etc/apt/keyrings/rateguru-nginx-org.gpg
if [ -f "${r}/apt-files.tar" ]; then tar -C / -xpf "${r}/apt-files.tar"; fi
dpkg --configure -a
if [ -d "${r}/debs" ]; then
    apt-get install -y --allow-downgrades -o Dpkg::Options::=--force-confold "${r}"/debs/*.deb
fi
# /etc/nginx exactly as it was.
work="$(mktemp -d)" && tar -C "${work}" -xpf "${r}/etc-nginx.tar"
rsync -a --delete "${work}/etc/nginx/" /etc/nginx/
# Brotli and the log rotation exactly as they were.
rm -f /usr/lib/nginx/modules/ngx_http_brotli_*.so /etc/logrotate.d/nginx
rm -rf /var/lib/rateguru-nginx-brotli
if [ -f "${r}/other.tar" ]; then tar -C / -xpf "${r}/other.tar"; fi
# The host's own policy-rc.d back, or none.
if [ -e "${saved}" ]; then mv -f "${saved}" /usr/sbin/policy-rc.d; else rm -f /usr/sbin/policy-rc.d; fi
nginx -t && systemctl daemon-reload && systemctl restart nginx
```

The next Prepare switches or upgrades it again. Until a reviewed change says
otherwise, `--verify` fails a host on Ubuntu's nginx.
