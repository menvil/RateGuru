# The media host

A target's pictures and video can be served from a host name of their own —
`media.rateguru.staging.myprojects.pp.ua` for staging — instead of from the
site's `/storage/media/`. The name is kept whatever serves it, so a link to a
picture that someone shared keeps working when the service behind the name
changes.

Two switches, in this order:

| Switch | Where | What it does |
|---|---|---|
| `media_hostname` of the target | `infrastructure/config/deployment-targets.json` | this host's Nginx answers the name: a certificate and a site of its own. Nothing a visitor sees changes |
| **Media address** | the site's administration, Settings → Media | the pages point at the name. Saving first asks it for a picture the site has, and is refused when the answer is not that picture |

A target without `media_hostname`, and a site whose address is empty, serve
their pictures as they always did.

## What the site serves

`install-media-host` renders `/etc/nginx/sites-available/<site_name>-media`:

- `https://<name>/media/…` — the release's public media, at the paths the
  public disk keeps them under, with the week's cache every other site of the
  host gives them, and `Access-Control-Allow-Origin: *`: a page of the site
  reads a picture's bytes to share it;
- anything else — 404. No application, no other file;
- no password, on staging too: a browser does not ask for one for a picture
  that a page of another host shows. On staging the files say
  `X-Robots-Tag: noindex`.

`/storage/media/…` on the site itself is served as before.

## Turning it on for a target

1. **DNS.** An A record (and AAAA, if the host has IPv6) for the name, to this
   host.
2. **The registry.** `media_hostname` in the target's entry, by a pull request.
3. **Prepare Host** (**Prepare staging host**, or **Prepare tits.guru host**).
   It ends with a line for the target:

   | The line | What it means |
   |---|---|
   | `enabled — https://…, certificate until …` | the name answers |
   | `waiting — … does not lead to this host over port 80` | the DNS record is missing, has not spread yet, or names another host. Run Prepare Host again later |
   | `waiting — Certbot has no account on this host` | `sudo certbot register`, once, on the host: the account accepts the issuer's terms, which a script does not do |
   | `waiting — Certbot was refused a certificate` | its answer is in the log above the line |
   | `off` | the registry names no `media_hostname` |

   Waiting never fails the run: the rest of the host is prepared all the same,
   and the reason shows as a `WARN`. A run within fifteen minutes of one that
   ended waiting does not ask again; after that, once the name leads to this
   host, the next Prepare Host asks, and until it does **Verify staging
   infrastructure** says the certificate is missing.
4. **The site.** Settings → Media → Media address,
   `https://<name>`, Save.

## Turning it off

Empty the Media address and save: the pages point at the site's own address
from the next page load. Then, if the name is not to be answered at all, take
`media_hostname` out of the registry and run Prepare Host, which removes the
site. The certificate is left to Certbot (`sudo certbot delete --cert-name
<name>` removes it).

Take the address out of the site first. The other way round every picture is
gone from the pages until it is done.

## The certificate

Certbot gets it over HTTP-01, from the webroot `/var/www/html` the host's other
certificates are issued over, and renews it by itself, reloading Nginx after.
Both need the name to lead to this host. The run asks that first, with a file
of its own in the webroot, so an issuer is never asked for a name that leads
elsewhere — it counts its refusals.

If the certificate expires while the name leads elsewhere, the next Prepare
Host takes the site out rather than leave Nginx a certificate it cannot serve.

## By hand, on the host

From an extracted bundle, as root:

```bash
sudo infrastructure/scripts/install-media-host --check  --target staging-main
sudo infrastructure/scripts/install-media-host --apply  --target staging-main
sudo infrastructure/scripts/install-media-host --verify --target staging-main
```
