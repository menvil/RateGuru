# The live-updates service

A page of the site can be told of something the moment it happens — a new
notice at its bell — instead of asking again and again. It keeps one connection
open to a service of the host, Laravel Reverb, and the site publishes to that
service.

There is one service for the whole host, as there is one PostgreSQL and one
Redis. Every site is an application of its own inside it, with its own keys and
its own share of the connections, so staging can neither read production's
messages nor take its connections. A site works without the service: its pages
ask the site from time to time instead.

## Where everything is

| What | Where |
|---|---|
| The code and its version | `infrastructure/live-updates`, an application with nothing in it but Reverb. `composer.lock` there is the version |
| The port, and each site's connections | `infrastructure/config/live-updates.json` |
| The installer | `infrastructure/scripts/install-live-updates`, run by Prepare Host as its last step |
| On the host | `/opt/rateguru-live-updates` (the code), `/etc/rateguru-live-updates/sites.json` (the sites and their secrets, root's alone), `rateguru-live-updates.service` |
| The address a page connects to | `wss://<site>/live/app/<key>`, passed on by the site's Nginx. The address the sites publish to answers on `127.0.0.1` only |

Deploying a site neither replaces nor restarts the service.

## Updating it

1. Change `infrastructure/live-updates/composer.lock` — `composer update` in
   that directory, or Dependabot's pull request — and merge it.
2. Run **Prepare staging host** or **Prepare tits.guru host**. The packages are
   installed on the GitHub runner and travel to the host in the bundle.

Prepare Host replaces the service only when its code, its settings or a site's
keys have changed. A replacement restarts it: every open connection drops, and
the pages come back by themselves within seconds. If the new build does not
answer, or the run breaks off, the one before it goes back; the run then fails
with the service's last words and says whether the earlier one answers again. A
run that had no chance to go back is finished by the next Prepare Host.

Staging and production share the service, and each Prepare Host installs the
build of its own branch: `develop` for staging, `main` for production. Until a
release brings `main` up to date, preparing production puts the earlier build
back. The same goes for staging's Nginx file, which every Prepare Host installs
from its own branch: with a `main` from before the service, staging's pages lose
the way to it and ask the site instead. **Prepare staging host** brings both
back.

## The way to it, and switching it on

A page reaches the service through its own site's Nginx. **Prepare staging
host** installs staging's file. Production's is the live site's render, which
only **Refresh tits.guru public site** changes
([public-site.md](public-site.md)). So production takes these, in this order:

1. The release: the application with live updates in it, and `main` with the
   service and the render.
2. **Prepare tits.guru host**: the service answers production's keys. Its last
   line must be `LIVE-UPDATES on`, with `tits-guru` among the sites.
3. **Refresh tits.guru public site**: `/live/app/` leads to the service.
4. The switch, *Notifications appear as they happen* under Project settings →
   Features. It is off until somebody turns it on, and turning it off again
   takes the pages back to how they were.

A step missed breaks nothing: with the switch on but no way to the service, a
page asks the site every 30 seconds.

## What the run says

The step ends with one line:

| The line | What it means |
|---|---|
| `on — build …, sites …` | it runs, and answered each site's own keys |
| `off — no site to answer` | no site of the configuration is active and has an environment file on this host. A service that had one is taken out |
| `off — not installed: …` | the host has no build, and the bundle brought none: the runner could not reach the package registry. Run the preparation again |
| `off — not as --apply leaves it` | the lines above it say what differs. Prepare Host repairs it |

A bundle without a build never fails a preparation: the host keeps the build it
has, and the line above says so in a `WARN`.

A recovery does not install the service at all. On the replacement machine the
pages ask the site until the next Prepare Host.

## The keys

Nobody creates or copies them. A site's key and secret are derived from its
`APP_KEY`, by the installer and by the site itself, so two sites with the same
`APP_KEY` are refused. After an `APP_KEY` changes,
run Prepare Host: until then the service refuses the site, and **Verify staging
infrastructure** or **Verify production infrastructure** says so.

## How many connections

One process can watch about a thousand connections. Past that it stops, for
every site at once, so the shares in `live-updates.json` come to 900 at most,
and each site's Nginx passes on ten more than its share and no further. A page
over the share is refused and asks the site instead.

When production comes near its share at its busiest, the service has to change
rather than the number.

Nginx in front of it has a limit of its own, and one that would hurt more. An
open page holds two connections of one Nginx worker, and while pages come one
after another nearly all of them land on the same worker. Ubuntu gives a worker
768: at about 380 open pages that worker is full, and Nginx turns away every
visitor of every site. So the installer raises `worker_connections` to 4096 and
`worker_rlimit_nofile` to 8192 in `/etc/nginx/nginx.conf`, where they are lower,
reloads Nginx, and waits until it has started workers on them. With them one
worker carried 900 pages and the visitors as well. It changes nothing else in
that file. One that is not laid out as Ubuntu lays it out is left alone, and the
run fails until it is: a file and not a link, with one `events` block, and both
numbers on lines of their own in the file itself rather than in one it includes.

## By hand, on the host

From an extracted bundle, as root:

```bash
sudo infrastructure/scripts/install-live-updates --check
sudo infrastructure/scripts/install-live-updates --apply
sudo infrastructure/scripts/install-live-updates --verify
```

One `--apply` runs at a time: while Prepare Host is at it, this one is refused.
It may edit `nginx.conf`, so not while a public site is being opened, refreshed
or closed: that run sees a file it did not write and stops.

What it has been doing: `journalctl -u rateguru-live-updates`. A restart:
`systemctl restart rateguru-live-updates`.
