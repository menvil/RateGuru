# Static files

The scripts, styles and fonts a page loads are what Vite built: files under
`public/build/assets/`, each named after its content. A changed file has another
name, so a browser and a CDN may keep one for good.

## The static address

`project_settings.static_url` is the host pages load them from:
`https://static.example.com`, or null for the site's own. An administrator sets
it in Settings → Media, beside the media address
([media.md](media.md), "The media address"). A file is at
`{address}/build/assets/{name}`, the path the site itself has it at, so whatever
answers at the host — this server's Nginx, or a CDN that asks it — can change
without a page changing.

- **Pages.** `BuiltFiles` gives Vite's tags the address as each is made. A page
  opens the connection first; a browser asks another host for a module script
  and a font without cookies in any case, so all of them share one connection.
- **Styles** are not loaded from there at all: the site's (`app.css`) and a
  game's (`game.css`) are written into the page itself
  ([performance.md](performance.md), "Styles in the page"). The fonts they name
  from the build's root, `url(/build/assets/…)`, are named at this address
  instead, where the stylesheet was linked from before.
- **Scripts loaded later** are named by where the script that loads them came
  from (`vite.config.js`, `renderBuiltUrl`), so nothing is loaded twice, from
  two hosts.
- **What stays on the site:** the administration's own styles, so an address
  that has stopped answering can be taken out there; icons, the manifest and
  the service worker, which a browser wants from the site; and everything else
  under `public/`.

Before an address is saved it is asked for one script, one style and one font of
this release (`StaticAddressProbe`). Each has to come back as it is on this
server, as the kind of file a browser takes it for, and with
`Access-Control-Allow-Origin: *`: without it no page of the site may run the
script or draw with the font.

How this server answers at the host — `static_hostname` of the target,
`install-file-host --host static` — is
[`infrastructure/runbooks/file-hosts.md`](../../infrastructure/runbooks/file-hosts.md).

**A release.** Pages of a new release name new files, which are at the address
the moment the release is live: a CDN has none of them yet and asks this server.
A page opened before the release goes on with the files it has; one it asks for
later is the earlier release's, which this server no longer gives and a CDN may
still have.
