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

`--verify` FAILs a release below the minimum. It WARNs when apt knows of a newer
release of the branch than the installed one; the next Prepare takes it.
`install-bootstrap-runtime` holds an nginx of nginx.org's packaging to the same
minimum, read from the same file.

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
   - the apt files as they were before this run.
3. **The packages change.** While they do, `/usr/sbin/policy-rc.d` stops every
   package script from starting or stopping a service. The old Nginx keeps
   serving, and nginx.org's package never starts with its own `nginx.conf`.
4. **The layout comes back.** `/etc/nginx` is restored. A brotli the new binary
   would refuse is taken out by `install-nginx-brotli --disable-unfit`.
   `nginx -t` runs.
5. **One restart.** Nginx restarts: a new binary needs a restart, a reload keeps
   the old one. Every recorded answer must still hold:
   - a site that answered with 2xx or 3xx still answers with 2xx or 3xx;
   - a 4xx stays the same 4xx (a 401 that became a 200 would mean a password
     prompt is gone);
   - a site that failed (5xx) or did not answer before is not judged.

   Each answer is asked again a few times, a couple of seconds apart, before it
   is judged. A backend's passing 502 or 429 does not force a rollback, but a
   refused connection, a TLS failure or a 404 for a site that answered does.

From the package change on, every step runs under one guard. A failure of any
step puts everything saved back, in this order: the apt files first, then the
packages, `/etc/nginx`, brotli and the log rotation. Nginx restarts and the
answers are proved again. When that cannot be done or proved, the installer
says CRITICAL and exits 2. An upgrade within the branch is the same transaction.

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

Two things were not shown in the container:

- **systemd.** A stand-in `systemctl` ran Nginx directly.
- **A real `policy-rc.d` hold.** The Ubuntu container image carries its own
  `policy-rc.d`, so the installer left it in place.

HTTP/3 on nginx.org's 1.30.9 with Ubuntu 22.04's OpenSSL 3.0.2 was shown
separately. A `listen 443 quic` server answered a real HTTP/3 request
(ALPN `h3`).

## By hand, on the host

Check it with `install-host-nginx --verify`, from a bundle. Prepare runs it as
its `host-nginx` slice.

If an applied switch has to be undone by hand, the files a failure would have
used are in `/var/lib/rateguru-host-nginx/rollback`:

```bash
printf '#!/bin/sh\nexit 101\n' > /usr/sbin/policy-rc.d && chmod 0755 /usr/sbin/policy-rc.d
rm -f /etc/apt/preferences.d/rateguru-nginx-org /etc/apt/sources.list.d/rateguru-nginx-org.sources \
      /etc/apt/keyrings/rateguru-nginx-org.gpg
apt-get install -y --allow-downgrades -o Dpkg::Options::=--force-confold \
      /var/lib/rateguru-host-nginx/rollback/debs/*.deb
work="$(mktemp -d)" && tar -C "${work}" -xpf /var/lib/rateguru-host-nginx/rollback/etc-nginx.tar
rsync -a --delete "${work}/etc/nginx/" /etc/nginx/
tar -C / -xpf /var/lib/rateguru-host-nginx/rollback/other.tar
rm -f /usr/sbin/policy-rc.d
nginx -t && systemctl daemon-reload && systemctl restart nginx
```

The next Prepare switches it again. Until a reviewed change says otherwise,
`--verify` fails a host on Ubuntu's nginx.
