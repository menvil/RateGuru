# When somebody has emptied the media

A site's pictures and video are at a cloud store, and whole copies of them at
every other connected one and on its own host (`docs/architecture/media.md`,
"Copies"). Whoever takes the site, or its host, can empty all of them with the
keys it has, but one: at Backblaze B2 the site's key only hides a file, and B2
destroys what is hidden seven days later. Until then the copy there can be read
as it was at any moment.

Two things make those days worth something:

| | Where it runs | What it does |
|---|---|---|
| `watch-media-copy` | GitHub, every three hours (**Watch the media copy**) | fails when unusually many files were hidden or one was written over, and says since when |
| `restore-media-copy` | the target's host, by hand | brings the files back as they were at that moment |

## Which moment

**Everything depends on one moment: the last one at which all was well.** The
failed run of **Watch the media copy** ends with it:

```text
  hour (UTC)         hidden  written over
  2026-12-22 14:00        1             0
  2026-12-23 05:00     2000             1

Just before it began: 2026-12-23T05:22:49Z
```

There is no version of a picture to look for. A media file's name is used once,
so there is one good file under each, and the moment decides which files there
were:

- **hidden before it** — a post a moderator hid, a picture its author deleted —
  stays gone;
- **hidden after it** is back;
- **written over after it** is the earlier file again;
- **stored after it** is not brought. It is where the site stored it, if they
  left it there.

Look at the hours above it too. Somebody patient hides a few files first and
the rest a day later: then the moment is before the few. A run by hand looks no
further back than a day; from a checkout, with the watch's own key, the script
looks as far as thirty (`--hours 168`).

## In this order

1. **Stop the clock.** At Backblaze, for both buckets of the copy: Lifecycle
   Settings → *Keep all versions of the file*. From here on nothing is
   destroyed, however long the rest takes.
2. **Take their keys away.** At Backblaze delete the site's application key, at
   Cloudflare the R2 and the cache token, at Bunny change the passwords of both
   zones. New ones are made at the end, once the host is clean.
3. **The host.** If they had more than the site — root, or a deploy key —
   nothing on it can be believed: build a new one first
   ([`recover-host.md`](recover-host.md)), and go on there.
4. **The database**, when they changed it as well: the **Restore** workflow of
   the target ([`github-restore.md`](github-restore.md)), from the last backup
   before the moment. Whatever media it brings, the files of step 6 go over it.
   Its own time is then the moment for the files too: what was hidden between
   the two would be missing from what the older database names. It also names
   posts hidden, deleted or erased in those hours as if nothing had happened:
   do each of them again. When the database is as it was, leave it: it knows of
   everything since.
5. **A key to read the copy with**, for this once. In a terminal on your own
   computer:

   ```bash
   b2 account authorize
   b2 key create --bucket OPEN_BUCKET --bucket CLOSED_BUCKET --duration 259200 \
     media-restore listBuckets,listFiles,readFiles
   b2 account clear
   ```

   It stops working by itself after three days. On the host, as root:

   ```bash
   install -d -m 0700 /root/.config/rateguru
   install -m 0600 /dev/null /root/.config/rateguru/media-copy
   nano /root/.config/rateguru/media-copy
   ```

   ```text
   key_id=...
   key=...
   open_bucket=OPEN_BUCKET
   closed_bucket=CLOSED_BUCKET
   ```

6. **The files.** On the host, as root, from a fresh copy of this repository and
   not from what lay on the host (`develop` instead of `main` for staging):

   ```bash
   mkdir -p /root/rateguru-tools
   curl -fsSL https://github.com/menvil/RateGuru/archive/refs/heads/main.tar.gz \
     | tar -xz --strip-components=1 -C /root/rateguru-tools
   cd /root/rateguru-tools/infrastructure/scripts

   ./restore-media-copy --target TARGET --at MOMENT --check
   ./restore-media-copy --target TARGET --at MOMENT --apply
   ```

   `--check` says how many files it would bring and how large they are, and
   changes nothing. `--apply` goes on from where it was when it is run again. It
   deletes nothing: a file that is there already and is the same is left alone,
   and one that is not the same is replaced.

7. **Whether everything is back.** As the target's runtime user:

   ```bash
   cd /home/www/rateguru/TARGET_ROOT/current
   sudo -u RUNTIME_USER HOME=/tmp php artisan media:copy-to server --compare
   ```

   *Missing* are the pictures stored after the moment, or, with an older
   database, the ones hidden just before it. *The site has no more* are files
   the database does not name, of what was erased since: run it without
   `--compare` to take them away. It asks for `--take-away-all` when they are
   many; look at what they are first.

   **Do not go on to step 8 before *the site has no more* is 0.** Among those
   files are pictures hidden *after* the moment, by a moderator while all this
   went on: their open file came back with the others. Once the media address
   leads here, anybody who has its address can open it, whatever the site says
   of it. Their closed file was stored after the moment, so this open one may be
   the last: copy it aside first if the post may come back.
8. **Serve from this host.** The media address leads here, the certificate, and
   Settings → Media → *Keep media there* at **This server**: steps 1 to 3 of
   [`media-stores.md`](media-stores.md), "Going on without it". Then
   `media:audit` says what is still missing, by name.
9. **The other stores again**, under new keys: Settings → Media → *Edit* at each.
   Backblaze's has to be made without `deleteFiles` again, or the next one who
   gets it can destroy the copy at once. The panel cannot make such a key; on
   your own computer:

   ```bash
   b2 account authorize
   b2 key create --bucket OPEN_BUCKET --bucket CLOSED_BUCKET \
     media-site listBuckets,listFiles,readFiles,writeFiles
   b2 account clear
   ```

   The site fills them by itself within the night, or at once:

   ```bash
   sudo -u RUNTIME_USER HOME=/tmp php artisan media:mirror --whole --seconds=20000
   ```

   Once Settings → Media says that a copy has every file, the site can move back
   to it as it moved there first ("Back again").
10. **Clean up.** Delete `/root/.config/rateguru/media-copy` and
    `/root/rateguru-tools`, delete the key at Backblaze, and put the lifecycle
    rule of both buckets back to *Keep prior versions for this number of days*:
    7. The watch fails until it is back.

## Setting the watch up

Once the copy at Backblaze has every file: an empty bucket is an alarm.

1. **A key that lists names and nothing else**, on your own computer:

   ```bash
   b2 account authorize
   b2 key create --bucket OPEN_BUCKET --bucket CLOSED_BUCKET \
     media-watch listBuckets,listFiles
   b2 account clear
   ```

   Not one made in Backblaze's panel: *Read Only* there can read the pictures.
2. **A GitHub Environment** of its own, `staging-media-watch` for staging:
   Settings → Environments → New environment. No required reviewers, or the run
   would wait for one. Deployment branches and tags: the branch `develop`, and
   nothing else.
   - Secrets: `MEDIA_WATCH_KEY_ID`, `MEDIA_WATCH_KEY`, `MEDIA_WATCH_OPEN_BUCKET`
     and `MEDIA_WATCH_CLOSED_BUCKET`. The buckets' names as well: the repository
     is public, and a run's log prints what is a variable.
   - Variables: none.
3. **Run it once by hand**: Actions → **Watch the media copy** → Run workflow,
   from `develop`. It prints a line for each bucket.

GitHub writes about a failed run to whoever last changed the schedule in the
workflow file, and to nobody else. It also stops the schedules of a public
repository in which nothing has happened for sixty days.

Another target gets a job of its own beside staging's, with an Environment of
its own.

**What it does not see.** Somebody who hides fewer than three hundred files a
day: that is some thirty pictures, each up to ten files with its sizes and
formats, and a moderator's day has to stay below it, or nobody would read the
alarm. Nor does it know a good reason: a large clean-up, or a member with a
thousand posts who left, looks the same to it. It goes on failing until those
hours are a day old; compare what it says with what you know was done.

## The drill, on staging

Before production's pictures move to a cloud store, and once a year. It proves that
the way back works, not only that the files are there.

1. Wait until Settings → Media says that every copy has every file, and the
   watch passes. The site may be small: that everything is hidden at once is
   noticed in a bucket of ten files or more.
2. Note the time, in UTC, and hide a post: its picture is the legitimate
   deletion that has to stay hidden.
3. Ten minutes later note the time again: this is the moment. Then empty the
   places with the site's own keys, as they would: both R2 buckets, both Bunny
   zones, `shared/storage/app/public/media` and `shared/storage/app/private/media`
   on the host, and both Backblaze buckets under the **site's** key, which can
   only hide there:

   ```bash
   export RCLONE_CONFIG_DRILL_TYPE=b2 RCLONE_CONFIG_DRILL_ACCOUNT=KEY_ID RCLONE_CONFIG_DRILL_KEY=KEY
   rclone delete drill:OPEN_BUCKET/media
   rclone delete drill:CLOSED_BUCKET/media
   ```
4. Run the watch by hand. It has to fail, and its moment has to be the one noted.
5. Do steps 5 to 9 above. Leave the clock alone: a week is enough.
6. The picture of step 2 is still hidden, everything else is there, and
   `media:audit` finds nothing missing.
