# When a media service fails

A site that keeps its pictures and video at a cloud store has a whole copy of
them at every other connected one and on its own host
(`docs/architecture/media.md`, "Copies"). Any of them can take over. The
addresses of the pictures never change: only what answers at the media address,
and where the site stores, do.

When the files themselves are gone, and not one service, it is another day:
[`media-restore.md`](media-restore.md).

Nothing has to be copied first. Settings → Media says how each copy stands. A
copy is up to five minutes behind: what was uploaded in the last of them may be
at the store that failed and nowhere else. The site can go on without it (step
3), and gets it back once that store answers again.

## Going on without it

1. **The media address's DNS record**, to the next place:
   - this host: an A record with its address, not proxied;
   - Bunny: a CNAME to the pull zone of its open storage zone, with the media
     host added to the pull zone.

   A store that owns the record, as R2 does for a custom domain, has to let it
   go first: remove the domain from the bucket. If Cloudflare itself is what is
   lost, the domain's name servers go back to the provider it was at before,
   whose zone is kept and has the record ready.
2. **The certificate**, when this host takes over: run Prepare Host for the
   target. While the address led elsewhere the host could not renew its own, and
   it asks for one as soon as the name leads here
   ([`file-hosts.md`](file-hosts.md)).
3. **Settings → Media → Keep media there**, at the next place. It is refused
   until the address leads there and gives the site's files, so after the first
   two. If the last uploads are not at the next place and the one that failed no
   longer gives them, the dialog says how many and offers to go on without them:
   those pictures stay missing on the site. Once the failed one answers again,
   "Copy the rest" at the next place brings them.
4. **Disconnect the one that failed**, if it is not coming back: what only it had
   is then lost. Until then each hidden or erased picture waits for it: it is
   closed everywhere else at once, and is tried again there.

Between the first step and the last, pictures are served from the next place and
uploads still go to the one that failed: with that one gone, an upload is
refused. The whole of it takes minutes, and as long as a DNS record lives in the
resolvers.

## Back again

The same steps the other way. A store that answers again is brought up to date
by itself within the night, or at once with `media:mirror --whole`; the choice
is refused until it has every file.
