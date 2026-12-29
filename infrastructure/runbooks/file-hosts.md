# The file hosts

Two kinds of a target's files can be served from a host name of their own
instead of from the site's:

| Host | Files | Staging's name | tits.guru's |
|---|---|---|---|
| `media` | pictures and video, at the site's `/storage/media/` otherwise | `media.rateguru.staging.myprojects.pp.ua` | `media.tits.guru` |
| `static` | the scripts, styles and fonts a page loads, at the site's `/build/assets/` otherwise | `static.rateguru.staging.myprojects.pp.ua` | `static.tits.guru` |

A name is kept whatever serves it, so a CDN can be put behind it, changed or
taken away by its DNS record alone. For `media` it is also what keeps a link to
a picture that someone shared working.

Two switches for each, in this order:

| Switch | Where | What it does |
|---|---|---|
| `media_hostname`, `static_hostname` of the target | `infrastructure/config/deployment-targets.json` | this host's Nginx answers the name: a certificate and a site of its own. Nothing a visitor sees changes |
| **Media address**, **Address of scripts and styles** | the site's administration, Settings → Media | the pages point at the name. Saving first asks it for a file the site has, and is refused when the answer is not that file |

A target without the name, and a site whose address is empty, serve those files
as they always did.

## What the sites serve

`install-file-host` renders `/etc/nginx/sites-available/<site_name>-media` and
`-static`:

- `https://<media name>/media/…` — the release's public media, at the paths the
  public disk keeps them under, with the week's cache every other site of the
  host gives them;
- `https://<static name>/build/assets/…` — what Vite built, to be kept for good:
  a changed file has another name;
- both with `Access-Control-Allow-Origin: *`: a page of the site reads a
  picture's bytes to share it, and a browser runs a page's script and draws with
  its font from another host only where that host lets it;
- both with `Timing-Allow-Origin` naming the target's own sites, `https://` and
  each of its `public_hostnames`. A browser tells a page how long a file of
  another host took (connecting, the host's answer, whether it had the file
  already) only where that host lets it. The site's pages measure their largest
  picture so (`docs/architecture/traffic.md`, Presence). Where something else
  answers the name, Nginx is not asked, and the header is set there by hand: for
  R2's custom domain, or a name Cloudflare caches, a Response Header Transform
  Rule of the zone; for a Bunny pull zone, an Edge Rule of its own. Nothing
  checks those, so after making one, or moving the name:

  ```bash
  curl -sI https://<name>/<a file it serves> | grep -i timing-allow-origin
  ```

  Without the header the site works as before, and only those speed facts stay
  empty. A browser keeps a file's headers with the file, so one it kept from
  before has none until its cache time is over;
- anything else — 404. No application, no other file;
- no password, on staging too: a browser does not ask for one for a file that a
  page of another host loads. On staging the files say `X-Robots-Tag: noindex`;
- HTTP/3 beside HTTP/2 and HTTP/1.1, where this host answers the name: a plain
  `listen 443 quic;` (and `[::]:443`) and `http3 on;`, whose socket options
  are the host's one QUIC listener's (host-nginx.md, "HTTP/3: the host's one
  QUIC listener"), and `Alt-Svc: h3=":443"; ma=86400` on every answer. The
  folder a site serves sets headers of its own, so it inherits none from the
  server and says `Alt-Svc` again. Where a CDN answers the name, the visitor
  speaks to the CDN, and the CDN to this host over TCP.

A site of the render before HTTP/3 is not the render: `--verify` says so, and
the next Prepare Host writes the current one, with one `nginx -t` and one
reload, after the host's QUIC listener is in place. `install-file-host
--apply` writes a site only where `install-quic-listener --verify` passes —
run on its own, or by a target-scoped repair, it refuses otherwise, with
nothing changed: without the listener no server gives the socket `reuseport`.

`/storage/media/…` and `/build/assets/…` on the site itself are served as
before. The administration always loads its own from there, so an address that
stops answering can still be taken out.

## Turning it on for a target

1. **DNS.** An A record (and AAAA, if the host has IPv6) for the name, to this
   host.
2. **The registry.** `media_hostname` or `static_hostname` in the target's
   entry, by a pull request.
3. **Prepare Host** (**Prepare staging host**, or **Prepare tits.guru host**).
   It ends with a line for each of the target's two hosts:

   | The line | What it means |
   |---|---|
   | `enabled — https://…, certificate until …` | the name answers |
   | `waiting — … does not lead to this host over port 80` | the DNS record is missing, has not spread yet, or names another host. Run Prepare Host again later |
   | `waiting — Certbot has no account on this host` | `sudo certbot register`, once, on the host: the account accepts the issuer's terms, which a script does not do |
   | `waiting — Certbot was refused a certificate` | its answer is in the log above the line |
   | `off` | the registry names no such host |

   Waiting never fails the run: the rest of the host is prepared all the same,
   and the reason shows as a `WARN`. A run within fifteen minutes of one that
   ended waiting does not ask again; after that, once the name leads to this
   host, the next Prepare Host asks, and until it does **Verify staging
   infrastructure** says the certificate is missing.
4. **The site.** Settings → Media, the address of the host: `https://<name>`,
   Save.

## Turning it off

Empty the address and save: the pages point at the site's own from the next
page load. Then, if the name is not to be answered at all, take it out of the
registry and run Prepare Host, which removes the site. The certificate is left to Certbot (`sudo certbot delete --cert-name
<name>` removes it).

Take the address out of the site first. The other way round every picture, or
every style and script, is gone from the pages until it is done.

## The certificate

Certbot gets it over HTTP-01, from the webroot `/var/www/html` the host's other
certificates are issued over, and renews it by itself, reloading Nginx after.
Both need the name to lead to this host. The run asks that first, with a file
of its own in the webroot, so an issuer is never asked for a name that leads
elsewhere — it counts its refusals.

If the certificate expires while the name leads elsewhere, the site stays, for a
CDN that still takes its files, and Prepare Host reports it as waiting. Only a
site whose certificate files are gone is taken out: Nginx refuses its whole
configuration over one.

A CDN that takes the visitors' requests shows them a certificate of its own.
Cloudflare's free one covers a zone's own name and one level below it:
`static.example.com` in the zone `example.com`, and not
`static.app.staging.example.com`. A deeper name stays unproxied there, answered
by this host, or needs a paid certificate.

Behind a CDN the renewal goes through it. The files of the challenge are served
over HTTP and HTTPS alike, for one that sends every request on to HTTPS.

## By hand, on the host

From an extracted bundle, as root:

```bash
sudo infrastructure/scripts/install-file-host --check  --host static --target staging-main
sudo infrastructure/scripts/install-file-host --apply  --host static --target staging-main
sudo infrastructure/scripts/install-file-host --verify --host static --target staging-main
```
