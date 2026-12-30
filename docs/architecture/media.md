# Media domain model

## MediaAsset is the master identity

Every uploaded file — a post image, a user avatar or a medal's picture — is
represented by one `media_assets` row. There is a single table for every kind
(`app/Enums/MediaKind.php`: `post_image`, `avatar` or `medal`), not separate
`post_images`/`avatar_images` models. A
`MediaAsset` records `disk`, `path`, `original_filename`, `mime_type`,
`extension`, `byte_size`, `width`, `height`, `aspect_ratio`, `orientation`,
`status`, `visibility`, and an optional `owner_user_id` (the uploader — not a
substitute for the `posts.image_asset_id` / `users.avatar_asset_id`
relationship, which is what actually attaches an asset to something). It is
soft-deletable. One exception to "the uploader": a Persona's avatar, uploaded
by an administrator in Content Studio, is owned by the Persona whose avatar it
is, so it follows that account's lifecycle — anonymization releases it — like
any member's own avatar. A Content Studio publication plan's photo is no
exception: it is owned by the administrator who uploaded it, never by the
Persona the plan is to be published as.

## MediaVariant is a derived file

`media_variants` holds files produced *from* a master asset — a resized feed
rendition, a resized detail size, a cropped avatar thumbnail, and (as of
PR-06) a cropped Open Graph image. Each variant belongs to one `MediaAsset`,
has a `name` unique per asset, and its own `disk`/`path`/dimensions/mime/byte
size. As of PR-06, six variant names are actually generated for JPEG/PNG/WebP
post-image/avatar assets — see "Responsive media variants" and "Open Graph
media variant" below for what, how, and when.

## Media type, duration and sound

`kind` says what an asset is *for* (a post's media, an avatar); `media_type`
(`app/Enums/MediaType.php`) says what it *is*: `image`, `video`, or
`animation` — an animated GIF kept as a silent, looping video. They are
independent: a post's media may be any of the three, while an avatar stays an
image. `duration_ms` is how long a video or animation plays (null for an
image), and `has_audio` whether it carries sound (false for an image and
for every animation). A video variant records its own `duration_ms`.

Every asset stored before video existed is an image, which is the column's
default; `MediaAssetCreator`, the one path a stored upload becomes an asset
through, writes `image`, no duration and no sound explicitly, since every file
reaching it passed the image ingest. Video and animated-GIF uploads, their
processing and their variants are not built yet: nothing writes the other two
types so far.

## Canonical identity is disk + path, not a URL

Neither `media_assets` nor `media_variants` stores `url`, `public_url`,
`cdn_url`, or any absolute URL. The disk name (a Laravel filesystem disk, e.g.
`public`, or `media-public` once the site has chosen a store) plus the path inside that disk is the only identity a
file has. This is what makes it possible to move from local storage to S3/CDN
later without rewriting stored data: existing rows already carry everything
needed to resolve a URL under whatever disk they name. `(disk, path)` is
unique across `media_assets`, matching the fact that it *is* the identity.

Resolving a URL is `MediaUrlResolver`'s job (see below) — models, Blade, and
API resources never call `Storage::` themselves.

## Fingerprints

Two SHA-256 fingerprints are recorded as a file is stored:

- `checksum_sha256`, on an asset and on each of its variants: the stored file.
  It says that two rows hold the same picture, and that a copy kept elsewhere
  is the file it copies. A file moved between disks keeps it.
- `source_sha256`, on an asset: the file as it was uploaded. A picture is
  decoded and encoded again on its way in and a video is transcoded, so the
  same file uploaded twice is known by this one, not by what was stored. A
  video still being processed is its original, and has both the same.

Files stored before the fingerprints were have theirs read by
`media:record-checksums`, daily: it reads each such file once, and a run finds
nothing to do once all have theirs. What such a file was uploaded as is not
known any more, so its `source_sha256` stays empty.

### File names

No file is written over with another: a CDN, a browser and a copy of the
storage may keep what they were given for good. An upload has a UUID of its
own, and what is made of it is named by its own fingerprint too, its first
twelve characters:

- a variant — `<master without its extension>/post_feed_640-8da16411f166.webp`
  (`MediaVariantPathGenerator`);
- a video's master — `media/post-videos/Y/m/<uuid>/master-44c554d1e0aa.mp4`.

Made again and different, a file gets another name, the row follows it, and
the file before it is deleted; made again and the same, it is where it was.
Should that deletion fail, no row names the file any more, and it still answers
at its address. So whatever hides, erases or purges an asset also clears the
asset's own directory (`MediaAssetDirectory`), where all of them are.
Files stored before they were named so keep the names they have, until they
are made again. A page open in someone's browser since before that still asks
for the old name, and gets a 404 for the pictures it had not loaded yet.

## Post and User reference assets, not files

`posts.image_asset_id` and `users.avatar_asset_id` are nullable foreign keys
to `media_assets`, each `nullOnDelete()`. This PR intentionally does not use a
polymorphic/many-to-many media library: only one primary post image and one
primary avatar exist right now, so a direct FK is simpler than modeling a
general attachment relationship nothing yet needs.

A third reference came with Content Studio: `studio_plans.image_asset_id`, a
publication plan's photo before any post has it (see "A publication plan's
photo" below). It is `restrictOnDelete()`: only the media lifecycle removes an
asset row, and it never removes one a plan still points at.

Deleting a `Post` or `User` does not cascade-delete their asset via this FK —
the FK's `nullOnDelete()` only ever fires on a real SQL `DELETE`. Soft-
deleting a `Post` (the only kind of post deletion that exists in this app)
never touches `image_asset_id` at all — see "Media lifecycle" below for how
PR-07 handles asset release and physical cleanup.

## Filesystem writes are not transactional with the database

Storing a file and writing the database rows that reference it are two
separate operations, and only the second one can be rolled back. Upload
actions (`CreatePostAction`, `UpdateUserProfileAction`) always write the file
*first*, outside any `DB::transaction()`, then perform the `MediaAsset` insert
and the owning row's update inside a transaction. If that transaction fails
for any reason, the action compensates by deleting the just-written file
through `StoredMediaCleaner` (wrapping `MediaStorage::delete()`) — best-effort,
and a failure during that cleanup is reported but never replaces or
suppresses the original exception that triggered it. The cleanup also skips
deleting when another `MediaAsset` (active or soft-deleted) already
legitimately owns that exact `(disk, path)`, so a rare path collision can't
destroy a file a different, already-committed upload depends on.

Avatar replacement additionally locks the user row (`lockForUpdate()`) before
reading and replacing the current `avatar_asset_id`, so two concurrent
replacements can't both read the same "previous" asset and leave one of them
orphaned. It soft-deletes the previous avatar asset inline (unchanged by
PR-07) — physical cleanup happens later, on its own schedule, once the grace
period expires; see "Media lifecycle" below.

A Persona's avatar takes the same path through `SetPersonaAvatarAction`:
`ImageUploadStorer` checks, normalizes and stores the file under the Persona's
id before any transaction; the transaction locks the administrator's row and
the Persona's in ascending id order, asks again whether the administrator may
manage Personas and whether the account is still a living Persona — so an
avatar never lands on an account deleted during the upload — and whether it is
still what the editor was drawn from (its profile fingerprint and its avatar),
so a photo chosen before somebody else's save is refused; it then creates the
`avatar` asset owned by the Persona and points `users.avatar_asset_id` at it,
and only then releases the previous asset through
`MediaLifecycleService::releaseUnreferenced()` (soft-deleted unless something
else still references it). A failure or a refusal after the store removes the
stored file through `StoredMediaCleaner`; the variants are generated after the
commit (`GenerateMediaVariantsJob`, `afterCommit()`).

## A publication plan's photo

A Content Studio publication plan (`studio_plans`, see
`docs/architecture/studio-plans.md`) keeps its photo as an ordinary post image
from the moment it is uploaded, through `SetStudioPlanImageAction` — the path a
post's own image takes, not one of its own: `ImageUploadStorer` checks,
normalizes and stores the file (`MediaStoreRequest::forPostImage()`) before any
transaction; the transaction locks the administrator's row, then the plan, and
asks again whether the administrator may manage plans and whether the plan is
still a Draft at the version the editor was drawn from — so a photo chosen
before somebody else's save, another photo included, is refused; it then
creates the `post_image` asset (`MediaAssetCreator`, `Ready`), points
`studio_plans.image_asset_id` at it, raises the plan's version, and only then
releases the previous photo through `MediaLifecycleService::releaseUnreferenced()`.
A failure or a refusal after the store removes the stored file through
`StoredMediaCleaner::deleteIfUnclaimed()`; the variants are generated after the
commit (`GenerateMediaVariantsJob`, `afterCommit()`). A photo imported from a
web address arrives the same way: the caller downloads it with
`StoreImportedImageAction::download()`, passes the file in with
`ImageInputSource::UrlImport`, and calls `cleanup()` afterwards.

A plan's video or animated GIF takes the path a member's video post takes,
through `SetStudioPlanVideoAction`: an uploaded file passes ffprobe and the
upload policy and is stored on the private disk (`VideoUploadStorer`), a link
is read the way the upload form reads one (`ResolveMediaLinkAction`) and
fetched later; the asset is made waiting to be processed
(`MediaAssetCreator::createProcessing()` or `createAwaitingDownload()`) under
the same locks and version check as a photo, the previous one released the
same way, and `VideoProcessingQueue` — the one starter `CreatePostAction`
uses too — hands it to the media queue after the commit. Processing makes its
renditions and poster and rates it with the classifiers as for any post; once
it is Ready, `FinalizePostMediaAction::ready()` — which every video that
becomes Ready passes through: the job, its last attempt and the sweep — asks
for its analysis for every Draft still holding it
(`AnalyseReadyStudioMediaAction`): frames taken from its master — the
classifiers' frame run, into a work directory removed after — or its poster
when they cannot be taken (see "A video or GIF" in
`docs/architecture/studio-plans.md`). It publishes nothing, since no post
holds it yet. The plan
can be approved only once it is Ready, and its post is then made from it as
it is, published by the rule every post follows rather than waiting for its
video.

- **Owner.** The administrator who uploaded it (`owner_user_id`), never the
  Persona the plan is to be published as. A post image's path names no
  account (`media/post-images/Y/m/{uuid}`), so changing the plan's author does
  nothing to the photo: no new upload, no move, no new normalization, no new
  variants.
- **Reference.** `studio_plans.image_asset_id` is the third source
  `MediaReferenceChecker` checks: while a plan points at the photo, `media:audit`
  counts it as used — never `active_unreferenced_asset` — Media diagnostics
  offers no Release for it, and neither a Release nor `media:purge` removes it,
  whatever an older audit said.
- **Release.** Replacing the photo, taking it off (`RemoveStudioPlanImageAction`)
  or deleting the Draft (`DeleteStudioPlanDraftAction`) drops the plan's
  reference and, in the same transaction, calls `releaseUnreferenced()`: the
  photo is soft-deleted when no post, avatar or other plan still references
  it, and its files are purged by `media:purge` once the grace period is over —
  the ordinary lifecycle, with nothing removed at once.
- **Publication.** When a plan's post is published it takes the same asset;
  nothing is normalized again, and `GenerateMediaVariantsJob` skips the
  variants that already exist.

## Open Graph is a variant, not a post column

The legacy `posts.og_image_path` column and the generator/job that populated
it are gone. Architecturally, an Open Graph crop is a `MediaVariant` named
`open_graph` on a post's image asset — see "Open Graph media variant" below
for the actual pipeline (PR-06).

## MediaStorage and MediaUrlResolver

`app/Services/Media/` splits physical file I/O from URL resolution into two
separate, narrow contracts — never one combined "media manager":

- **`MediaStorage`** — `storeNormalized()`, `putContents()` (for in-process
  generated content, e.g. demo seeders), `exists()`, `size()`, `readStream()`,
  `delete()`. Never resolves a URL, and never decodes or validates image
  content — that's `ImageIngestor`'s job, upstream of this class (see below).
  There is deliberately no method that accepts a raw, unprocessed upload:
  `storeNormalized()` only takes an already-normalized `NormalizedImage`, so
  there's no production path for a user-controlled image to reach disk
  without going through the ingest pipeline first. A filesystem exception (not
  just a `false` return) from the underlying disk's `put()` is normalized into
  `MediaStorageException`, with the original exception preserved as
  `$previous`, in both `storeNormalized()` and `putContents()`.
- **`MediaUrlResolver`** — `publicUrl(MediaLocation $location, MediaVisibility $visibility)`
  (throws `MediaIsNotPublicException` when visibility isn't public) and
  `publicUrlOrNull(?MediaLocation $location, ?MediaVisibility $visibility)`
  (returns `null` instead, for a null location *or* null visibility). This is
  a **pure data boundary**: beside the site's media address (see "The media
  address" below), which it reads from the project settings once a request, it
  never touches the database, never lazy-loads a
  relation, and never decides what a `MediaAsset` or `MediaVariant`'s own
  visibility is. The caller — `PostImagePresenter`/`AvatarUrlResolver` today
  — already has the asset loaded and passes its disk/path/visibility in
  directly. A `MediaVariant` has no visibility column of its own; a future
  variant presenter passes its *parent* asset's visibility (via
  `$variant->asset?->visibility`, which is already `null` — not a crash — if
  the parent is missing or soft-deleted), never the variant.

Both are implemented by `Filesystem*` classes wrapping Laravel's
`FilesystemManager` — there is no AWS SDK integration, no S3 deployment, and
no CDN infrastructure here. Moving from local storage to S3, adding a CDN in
front of it, or switching to any other Laravel filesystem disk is a
`config/filesystems.php` disk change (driver/url), not a code change: neither
class ever hardcodes a disk name, both always use whichever disk the caller
specifies. `config/media.php` maps each media kind to a disk and base
directory (`MEDIA_PUBLIC_DISK`); there is deliberately no `MEDIA_DRIVER` — a
Laravel disk name *is* the configuration surface. There is no dedicated
private-disk flow yet (no `MEDIA_PRIVATE_DISK` — it had zero consumers and
was removed): `MediaVisibility::Private` and the not-public checks above
exist and are exercised, but nothing in this codebase currently uploads
anything as private, and there are no temporary/signed URLs.

### The media address

`project_settings.media_url` (Settings → Media) is the address
every public file is served from: `https://media.example.com`, and the file at
`{address}/{path}` with the same path the public disk keeps it under. The
address belongs to the site, not to a service: whatever answers at the host —
this server's Nginx, a CDN — serves the same paths, so changing the service
changes no link. Empty, which is the default, `MediaUrlResolver` asks the disk
for the address, as before the setting existed.

Every picture of the site moves to the address the moment it is saved, so
saving asks it first (`MediaAddressProbe`): for the newest picture whose file
is on the disk, with a page's `Origin`. The answer has to be that very file,
say it is a picture, and let the site's pages read it
(`Access-Control-Allow-Origin`) — the share buttons hand an app the picture
itself. A site without a picture has nothing to check an address by, and saves
none. An address already saved is not asked again, so a service that is down
never keeps the other settings from being saved.

A page preconnects to the address, and the sitemap's kept files are kept per
address. How this server's
Nginx answers the host is `infrastructure/runbooks/file-hosts.md`.

### Stores

Where the files are is one choice for the whole site, `project_settings.media_store`
(`MediaStoreProvider`), and `MediaDisks` is the one place that knows what it
means. Nothing else compares a row's disk with a disk's name.

- **Never chosen (null), the default:** the server's own disks under their own
  names, `config('media.disks')`. Nothing else in this section applies.
- **Chosen:** rows name `media-public` and `media-private`. Neither is a disk
  of its own: each is whatever store the site keeps its media at now, so
  another store is another choice and no row changes. A store holds the same
  files under the same paths as the one before it. `server` is a store too, the
  same folders as the server's own disks.

A store has two places, since a cloud service opens or closes one as a whole:
a public one, which the media address leads to, and a closed one for pictures
a moderator hid and videos as they were uploaded. A file that is hidden or put
back moves between the two of the store it is at (`publicBeside()`,
`privateBeside()`). Moderators are shown a hidden file of a cloud store by a
link the store signed, good for half an hour.

**The services** — Cloudflare R2, Bunny Storage, Backblaze B2 — are spoken to
over S3 (`MediaStoreDisks`). None of them keeps an access list for a file, so
the header that sets one is never sent. A cloud store is taken at the row's
word that a file is there when a post is opened, for its share picture: asking
would be a request over the network on every view.

An administrator connects one in Settings → Media (`SaveMediaStoreAction`).
What is typed is held to the service's own hosts, and a small file is written,
read and deleted in both places before anything is saved (`MediaStoreProbe`),
and the closed place is refused when it gives the file without a key. A CDN put
in front of it is not seen by that: nothing may ever lead to the closed place.
The keys are encrypted with the application key and never shown again: a
database restored without that key needs them typed again. A Bunny storage zone
is reached by its name and its own password, so its two places have a key each.
While the site keeps its media at a service, its keys can be replaced and
nothing else, and it cannot be disconnected.

Connecting a service moves no file and changes no page.

**A CDN keeps what it was asked for.** A file deleted from a bucket goes on
answering at the media address from Cloudflare's cache, for up to the week its
`Cache-Control` gives. So whatever hides, erases or purges a picture then asks
Cloudflare to forget its addresses (`MediaCdn`), and is not done until it has:
hiding is tried again by its job and the daily sweep, erasing by
`media:finish-erasures`. A hidden picture put back has its addresses forgotten
too: one opened while it was hidden would go on answering "not found" from the
cache. That is asked in the background, and again there until Cloudflare
does: the picture is back without waiting for it, and what the worker has next,
another picture to hide, does not wait for it either. Each address is named twice, since Cloudflare keeps
apart what a page of the site read of a picture to share it. The zone and a
token that may do nothing but that are part of the R2 connection. The site
keeps its media there only with them, and while it does neither they nor the
media address can be taken out. Before the site has moved Cloudflare is asked
all the same, because the address may lead to it already, but nothing waits for
its answer. Bunny's cache is not asked, and the administration says so before
it is chosen.

### Moving between stores

Two commands, neither of which changes what visitors see:

1. `media:name-by-store` has every row name the site's store instead of this
   server's disks (`MediaRowNames`). The store it names is this server, so no
   file moves; `--back` undoes it. It is what makes every later move a choice
   rather than a rewriting of rows.
2. `media:copy-to <store>` copies every file the rows name that the store does
   not have (`MediaStoreCopier`), from the store the site keeps them at now, and
   then says what is still missing (`MediaStoreComparison`; alone with
   `--compare`). `media:copy-to server` copies back. Nothing is written over at
   either end, and nothing deleted where it copies from. At the store it copies
   to, what was hidden, erased or purged since it was copied is taken away: it
   would be open to everybody again. Not what was stored there within the hour:
   its row may be about to name it. More than a few hundred such files, and than
   one in twenty, are told of instead, and `--take-away-all` takes them once
   somebody has looked. A file is held to its row's length and
   fingerprint: a damaged one, or another under the same name, is told of and
   left. Stopped at its time, it is run again and goes on.

An administrator does both from Settings → Media. **Copy files there** copies in
the background, two minutes at a time so that an uploaded video never waits long
(`CopyMediaToStoreJob`, `media_store_copies`). **Keep media there** has the site
keep its media at the store from then on (`ChooseMediaStoreAction`). It is
refused while the store lacks a file or has one the site has no more, and while
the media address leads elsewhere: a file put at the store has to come back from
the address. What was uploaded between that question and the choice is copied
right after, and once more twenty minutes later, when no job that began before
the move can still be storing a file at the store before. **Copy the rest**, or
`media:copy-to <store> --from=<the one before>`, does that again whenever asked.
Rows that still name this server's disks by then are named by the store as their
files arrive, and what was hidden or erased meanwhile is closed there. So a move
is: copy, point the address's DNS record at the store, choose. For the few
minutes between the last two a picture just uploaded may be missing for some
visitors.

A store is compared by listing it, a thousand files a request, against the
length each row gives. A video's original has no length of its own in its row
and is only looked for.

### Copies

Once a site has chosen a store, every other place it could keep its media at
holds a whole copy: this server, where its files were, and each other store that
is connected. Any of them can take the first one's place. Nothing switches it
on: connecting a store does. A site that never chose one has no copies and none
of this runs.

- **What is stored** reaches the copies within minutes. `media:mirror` runs every
  five and brings the files of the rows changed since its last run
  (`MediaMirroring::follow()`). A store connected a moment ago is filled whole
  first, in as many runs as it takes, and so is one whose place was changed.
- **What is hidden, erased or purged** leaves every place in one go
  (`MediaRemover`, over `MediaDisks::everyPlace()`): the store the site serves
  from, then the CDN, then the copies. Before the site has chosen a store, from
  the connected ones too: its files may be on their way there. A copy that does not answer never keeps
  the picture open, but the hiding or erasing is not done until it has let the
  file go too, and is tried again. A cloud copy that fails once is asked nothing
  more that time.
- **Once a night** `media:mirror --whole` compares each copy with every row,
  brings what it lacks and takes away what the site has no more, held back by
  the same brake as a copying by hand. Settings → Media shows how each stands,
  and one that has not been whole for two days is told of by email, once a week
  (`MediaCopyIncompleteNotification`). A file the site's own store has lost makes
  no copy incomplete: that is `media:audit`'s to tell.

A picture the site's own store has lost is read from a copy when it is hidden
or put back. One found nowhere while a copy does not answer stays named where it
is until that copy does, and the hiding is tried again: the copy may have the
only one.

A deleted file's address is known only while the file is there to be listed. So
an address the CDN did not forget is asked for again in the background for a day
(`ForgetMediaAddressesJob`), whatever becomes of the picture meanwhile.

When the store the site is at does not answer at all, the site goes on from
another as it moves between any two: neither the comparison nor the choice needs
the one it leaves. What was uploaded in its last minutes may be missing at the
next one. While it can still be copied the choice is refused; once the store it
is at does not give it any more, the administrator is told how many files and
may go on without them. The steps are in
`infrastructure/runbooks/media-stores.md`.

**Backblaze B2 lets nothing be destroyed from here.** Its key is made without
the right to delete (`deleteFiles`), so a deletion only hides the file. B2 keeps
what is hidden and deletes it by its own clock, by the bucket's lifecycle rule:
`daysFromHidingToDeleting`, 7. So somebody who has taken this server can empty
every place but that one, and there are seven days to notice. GitHub asks B2
every three hours what was hidden (`watch-media-copy`), away from this server,
and the files come back from there as they were at a moment before it
(`infrastructure/runbooks/media-restore.md`). A picture its author deleted is
therefore gone from everywhere about 28 days after that: 21 in which the post
can come back, and these, which begin once B2 has been reached.

`MediaPathGenerator` builds the collision-resistant object key a file is
stored at (a fresh UUID, never the client-supplied filename) from a single
`now()` instant (not two separate calls, which could straddle a
year/month rollover), nested by year/month for post images and by owner
user id for avatars — except for demo seeders, which pass an explicit
deterministic path so reruns land on the same key instead of accumulating
one new asset per run.

`MediaAssetCreator`, `PostImagePresenter`, and `AvatarUrlResolver`
(`app/Support/Media/`) are the only things that know a post's image comes
from `imageAsset` or a user's avatar comes from `avatarAsset`. The presenters
read the asset's own disk/path/visibility and hand `MediaUrlResolver` plain
data — the resolver itself never touches either relation. Rendering a
fallback when there's no avatar (initials, in this app) is a presentation
concern (`resources/views/components/ui/avatar.blade.php`), not something any
of these classes know about. Every query that renders avatars or post images
in a list (main feed, saved posts, comments, matched-user search results)
eager-loads `imageAsset.variants`/`user.avatarAsset.variants` — the presenters
read an already-loaded relation, they don't trigger the query themselves.

`Post::public_image_url` and `User::resolved_avatar_url` remain as thin
compatibility accessors — kept because Blade views and API resources already
call them in a dozen-plus places — but they carry no filesystem knowledge of
their own; they just delegate to `PostImagePresenter`/`AvatarUrlResolver`.
New code should inject the presenter/resolver directly rather than adding new
callers of the accessors. `PostOpenGraph` already does, calling
`PostImagePresenter` rather than the model accessor.

The previous `ImageStorage`/`LocalImageStorage` abstraction (including its
`cloudinary` driver branch, which resolved to a class whose only method
always threw at call time) has been removed outright — there is exactly one
storage/URL abstraction in this codebase now.

## ImageIngestor: one normalization pipeline in front of MediaStorage

Before PR-04, `MediaStorage` wrote a client's uploaded bytes to disk more or
less verbatim — it read dimensions afterward purely as metadata, but never
validated, decoded, or re-encoded anything. The app stored a user-supplied
image as a trusted original blob: client MIME/extension weren't fully
distrusted, EXIF orientation was never corrected, and EXIF/GPS/XMP metadata
was never stripped.

```text
any supported input (upload, URL import)
  -> ImageInput (App\Services\Media\ImageInput)
  -> ImageIngestor::ingest()
  -> NormalizedImage (App\Services\Media\NormalizedImage)
  -> MediaStorage::storeNormalized()
  -> MediaAssetCreator -> MediaAsset
```

`ImageIngestor` (`app/Services/Media/ImageIngestor.php`, sole implementation
`GdImageIngestor`) is the single boundary every user-controlled image passes
through, for post uploads, avatar uploads, and URL-imported images alike —
there is no `PostImageProcessor`/`AvatarImageProcessor`/`ImportedImageProcessor`
split. `CreatePostAction` and `UpdateUserProfileAction` both build an
`ImageInput` from the `UploadedFile` they already have (`ImageInput::fromUploadedFile()`),
call `ImageIngestor::ingest()` with a policy built from `config('uploads.images')`
(`ImageIngestPolicy::fromConfig()`), and pass the resulting `NormalizedImage`
to `MediaStorage::storeNormalized()`. `ImageIngestor` never touches the
filesystem itself — it's a pure transform from bytes to bytes, decoupled from
`UploadedFile` entirely (it only knows about `ImageInput`), which is what lets
`FilesystemMediaStorage::storeNormalized()` stay a plain "write these known,
trusted bytes" operation with no decode step, and no post-write cleanup for a
decode failure — there isn't one anymore, since decoding happens before a
byte ever reaches storage.

**Supported formats**: JPEG, PNG, and WebP only — in and out. A JPEG input
produces a JPEG output, PNG stays PNG (alpha preserved), WebP stays WebP
(alpha preserved); the ingestor never converts between formats. No AVIF, GIF,
SVG, BMP, TIFF, or HEIC. Format is determined purely from the actual bytes
(`getimagesizefromstring()` cross-checked against `finfo`) — a client's
declared `Content-Type`, `getClientMimeType()`, and original filename/extension
are never consulted for this. The saved extension is always the canonical one
for the detected MIME (`image/jpeg`→`jpg`, `image/png`→`png`,
`image/webp`→`webp`); `original_filename` is stored as metadata only, it never
determines path, MIME, or output extension.

**Limits** (`config/uploads.php`'s `images` array): a hard byte cap before any
decode is attempted, `max_width`/`max_height`, and a `max_pixels` cap
(default 16,000,000 — not the 36,000,000 a naive 6000×6000 might suggest).
GD's truecolor bitmap costs 4 bytes/pixel, and an EXIF orientation correction
needs a second buffer of the same size simultaneously (source + rotated/
flipped destination), so peak ingest memory is roughly 8 bytes/pixel: 16MP
peaks around 128MiB, comfortably under the 256M `memory_limit` configured for
php-fpm in production/staging (`infrastructure/config/php-fpm/rateguru-{production,staging}.conf`),
where 36MP's ~288MiB would already exceed it before accounting for any
framework overhead. The pixel check runs on the header-parsed dimensions
*before* the full decode — this doubles as the memory-safety guard; there's
no separate dynamic budgeting mechanism. The normalized *output* is also
capped against the same byte limit after re-encoding (no quality-reduction
retry loop if it doesn't fit).

**EXIF orientation**: read via `exif_read_data()` for JPEG (the only format
that function understands). Its warnings are ignored — an illegal format code
in one IFD entry, a non-Exif APP1 segment before the Exif one — and the tags
it returns decide. All 8 standard values are handled — not just the
axis-aligned 3/6/8, but the mirrored 2/4/5/7 too — via `imageflip()`/
`imagerotate()`. No EXIF data, or no `Orientation` tag, is the common, valid
case for an image with no EXIF at all and is treated as orientation 1
(normal); a tag that's *present* but not one of the 8 recognized values is an
explicit rejection (`ImageOrientationException`), never a silent default.
Width/height are re-derived after the transform, since orientations 5–8 swap
them. PNG (`eXIf` chunk) and WebP (`EXIF` RIFF chunk) can legally carry the
same Orientation tag, but `exif_read_data()` can't parse either container —
rather than silently treating such a file as already correctly oriented, a
lightweight chunk-type scan (not a full parse) detects the chunk's mere
presence and rejects the image outright.

**Known limitation**: that scan only detects whether an `eXIf`/`EXIF` chunk
exists, not what it contains — a PNG/WebP whose chunk has no `Orientation`
tag at all, or carries `Orientation: 1` (already normal, a no-op), is
rejected exactly the same as one that would actually need correcting. A real
parser for either container would resolve this, but isn't worth building for
what's a rare case in practice (EXIF-in-PNG/WebP is uncommon outside tools
that deliberately copy it over from a source JPEG); rejecting a technically
harmless file is judged safer than the alternative of building a second,
less-battle-tested metadata parser.

**Metadata stripping** happens as an unavoidable consequence of the pipeline
shape, not extra logic: `imagecreatefromstring()` decodes into a plain GD
bitmap that carries no EXIF/GPS/XMP/comment/thumbnail data at all, and
`imagejpeg()`/`imagepng()`/`imagewebp()` only ever write image data back out —
there is no code path by which the re-encoded output could carry any of the
input's original metadata forward. No color-profile (ICC) management is
attempted; that stays out of scope.

**Re-encode settings** come from the same `config('uploads.images')`:
`jpeg_quality` (default 90, written progressive via `imageinterlace()`),
`png_compression` (default 6), `webp_quality` (default 90).

**Error handling**: a small `ImageIngestException` hierarchy
(`UnsupportedImageFormatException`, `ImageTooLargeException`,
`ImageDimensionsExceededException`, `ImagePixelLimitExceededException`,
`ImageDecodeException`, `ImageEncodeException`, `ImageOrientationException`,
all under `app/Services/Media/Exceptions/`) — each preserves the original
exception as `$previous`, and messages never embed a filesystem path or raw
GD warning text. GD warnings are converted to catchable exceptions with a
*scoped* error handler (`set_error_handler()`/`restore_error_handler()`
around just the relevant call), never a global one, so a bad image can never
be silently trusted just because a caller forgot to check a return value.
`UploadPostForm`/`EditProfileForm` catch `ImageIngestException` specifically
and show a dedicated, safe validation message
(`ui.upload.error_invalid_image`) rather than the fully generic upload-error
message.

**Trusted, server-generated content still bypasses the ingestor** —
`DemoFillSeeder`'s raw-GD-drawn placeholder JPEGs and
`DemoPostMediaGenerator`'s hand-built SVGs both call `MediaStorage::putContents()`
directly, exactly as before. This is intentional: they're not user input,
they're not photographs with EXIF/orientation concerns, and running them
through the same decode/re-encode pipeline would add cost with no benefit.
`putContents()` remains a real, un-gated method on `MediaStorage` for this
reason — what changed is that the two *user-facing* entry points
(`CreatePostAction`, `UpdateUserProfileAction`) can no longer reach it or any
raw filesystem write directly, which
`tests/Unit/Actions/UserFacingImageFlowsUseIngestorTest.php` enforces the same
grep-based way `tests/Unit/Models/MediaModelsDoNotUseFilesystemTest.php`
already enforced for the model layer.

**URL-imported images converge on the same pipeline for free.**
`StoreImportedImageAction::download()` fetches bytes via
`SafeImportHttpClient`/`UrlImportValidator`, then wraps the result as a real
`UploadedFile` so it can flow through `UploadPostForm`'s existing
`WithFileUploads` validation. By the time that `UploadedFile` reaches
`CreatePostAction`, it's indistinguishable from a directly-uploaded file, so
the same `ImageInput::fromUploadedFile()` → `ImageIngestor::ingest()` call
already covers it — and, since PR-08, the remote download itself never
fetches more bytes than `ImageIngestor` would accept anyway. See
`docs/import/url-import.md`'s "Security Architecture" section for the full
network-layer threat model (DNS rebinding/TOCTOU pinning, redirect
hardening, streaming byte caps) — that document owns the import-security
details; this one only covers what happens to the bytes once they're
already safely in hand.

## Video probe and the ffmpeg tools

Video and animated-GIF uploads are read with **ffprobe** and transcoded with
**ffmpeg**: a pinned static build (FFmpeg 8.1, `FFMPEG_*` in
`infrastructure/config/external-runtimes/versions.env`) that
`install-bootstrap-runtime` installs in `/usr/local/bin` on every host and CI
installs from the same pin, so tests run on the build production runs (see
"Managed external runtime: ffmpeg" in `infrastructure/runbooks/bootstrap-host.md`);
locally, Homebrew's ffmpeg. `config/media.php`'s `video` section names them; a
bare name is looked up on `PATH` and then in `search_directories`
(`/usr/local/bin`, then `/usr/bin`), since PHP-FPM workers have no `PATH`.

- **`MediaToolRunner`** (`ProcessMediaToolRunner`) is the only way either
  tool runs: an argument list started directly by PHP, never a shell line;
  the binary resolved before it runs, so a missing tool is
  `MediaToolUnavailableException` rather than a shell's exit code; a timeout
  per run (`MediaToolTimedOutException`); `LC_ALL=C`. A non-zero exit comes
  back in the result for the caller to judge, and no message carries a path
  or the tool's output.
- **`FfmpegInput`** is the only way a file is handed to either tool:
  `-protocol_whitelist file -format_whitelist <demuxers> -i file:<path>`.
  The demuxers are those of the formats an upload may be — MP4/MOV (with
  their 3GP relatives), Matroska/WebM and GIF. Both tools pick a demuxer by
  the bytes, not the name, so a playlist saved as `.mp4` is read as a
  playlist and its entries opened as further inputs. On ffmpeg 4.4 (Jammy's
  package, which the hosts ran before the pinned build) that is not
  hypothetical: without the format whitelist, ffprobe reads
  such a file as HLS and tries its first entry (`file:///etc/hosts` in the
  container rehearsal), stopped only by the HLS demuxer's extension check;
  with it, the file is refused as "Format not on whitelist" before any entry
  is parsed.
- **`VideoProbe`** runs `ffprobe -show_format -show_streams -of json` and
  returns a `VideoProbeResult`: format, duration, the picture as shown
  (width and height after the rotation a phone records — ffmpeg 4.4 reports
  it as a `rotate` tag and a display matrix, later versions as the matrix),
  frame rate, codecs and stream counts. A cover picture embedded in an MP4
  (`attached_pic`) is not the video. A file ffprobe cannot read is
  `VideoUnreadableException`.
- **`VideoIngestPolicy`** (`config/uploads.php`'s `videos` section) refuses a
  file over 100 MB before any tool opens it, then — from the probe — a
  format off the list, a file with no video stream or no length, more than
  90 seconds, a picture beyond 3840 on either side, or more than 60 frames a
  second (a GIF's rate is left alone: converting it sets the rate). Extra
  streams are allowed; transcoding keeps the first video and audio stream.
  Every rejection is a `VideoIngestException`.

None of this is wired to an upload yet: the transcoding job and the upload
form arrive next. The `RATEGURU_REAL_FFMPEG=1` tests run the probe against the
real tools; CI's PostgreSQL tests job installs the pinned build and sets it.

## Video processing

`VideoAssetProcessor` (run by `ProcessVideoAssetJob`) turns a video or
animated-GIF upload into what pages play — the counterpart of the image ingest
and `MediaVariantGenerator` for a photo:

```text
the original (private disk, media/originals/Y/m/<uuid>.<ext>), asset Processing
  -> copied to a work directory (MediaStorage::copyToFile)
  -> VideoProbe + VideoIngestPolicy
  -> the master: H.264/AAC MP4 at most 1080 on the short side, <= 30 fps,
     public at media/post-videos/Y/m/<uuid>/master-<fingerprint>.mp4 (MediaStorage::putFile)
  -> renditions below it: video_720, video_480 (only those smaller than the master)
  -> a PNG poster frame -> the photo variants (post_feed_640/960/1280,
     post_detail_1920, open_graph; no AVIF copies — see "Not for a video's
     poster" below) through GdImageVariantProcessor
  -> the asset Ready: the master's picture, length (duration_ms) and sound (has_audio)
```

- **Encoding** (`VideoTranscoder`, `VideoRendition`): libx264 `veryfast`,
  CRF 23 (24 for 480) under a bitrate cap (5000/2500/1200 kbit/s), AAC
  128/128/96 kbit/s stereo, a keyframe every two seconds, `+faststart`, two
  threads (codecs and filters), `-map_metadata -1` (a phone recording's location never reaches the
  output). The rotation a phone records is applied to the pixels, so width and
  height are the picture as shown. Sizes are scaled down to the rendition's
  short side, never up, to even numbers. An animation (a GIF) has no sound.
- **The poster** is taken a tenth of the way in (at most three seconds), from
  the master, and goes through the same image variants as a photo — so
  everything that shows a still (thumbnails, share cards, Open Graph, the game
  picker) works for a video unchanged. A cover variant too large for the
  master's picture is skipped, as for a photo.
- **Retries:** the original's location is recorded in `metadata.original`
  before anything else, because the asset's disk and path move to the master
  partway through; a retry reads the same original, and the master of the run
  before it goes once another is stored. One run per asset at a time (a
  `database` cache lock that expires at 930 s, past the job's timeout and
  before the media connection's retry window); a job that finds another run
  holding the asset is released to come back two minutes later instead of
  being acknowledged while the asset still waits.
- **Failures:** a file the policy or ffmpeg refuses (`VideoIngestException`)
  leaves the asset `Failed` with a safe reason and is not retried; anything
  else (storage, a stalled tool) is thrown, retried once a minute later, and
  after the last attempt the job's `failed()` leaves the asset `Failed` with a
  generic reason.
- **The queue:** a transcode runs for minutes, far past the default
  connection's 90-second `retry_after`, so on Redis `ProcessVideoAssetJob`
  goes to `redis-media` (`App\Support\Media\MediaQueue`): its own queue,
  `<target queue>-media`, and a 960-second retry window over the job's
  900-second timeout; a database queue goes to `database-media`, its
  counterpart. Sync (development, tests) runs it inline. `RunsOnMediaQueue` marks such jobs, and
  `QueuedWorkRetryWindowTest` holds them to that connection's window.
- **Variants from files:** `MediaVariantWriter::writeFile()` stores a file a
  tool produced (`ProducedMediaFile`) under the same lock, path and failure
  cleanup as `write()`, which now also takes the source's MIME type when the
  bytes are not the asset's own file (the poster, a PNG, for a video asset).

### A video post

The upload form takes a video or animated GIF in place of a picture
(`UploadPostForm::$video`; the dropzone sends each file to its own field by
type). From there:

```text
UploadPostForm: mimetypes (uploads.videos.mimetypes), <= 95 MB (max_upload_kilobytes);
                the browser checks a clip's length from its metadata first
  -> CreatePostAction
       VideoUploadStorer: size limit, ffprobe + VideoIngestPolicy on what the
         file really is, then the original as it arrived on the private disk
         (media.disks.private, media/originals/Y/m/<uuid>.<ext>)
       MediaAssetCreator::createProcessing: asset Processing, private
       the post: Draft, published_at null
       ProcessVideoAssetJob dispatched after commit (no variant job, no
         follower notification yet)
  -> ProcessVideoAssetJob -> VideoAssetProcessor (above)
  -> FinalizePostMediaAction
       Ready:  the draft is published at once or sent to moderation under
               PostPublicationRule, decided on the author's row as it is now;
               followers and the first-post bonus as for any published post
       Failed: the post stays a draft
       either way the author gets VideoPostProcessedNotification
```

- **One rule for every new post:** `PostPublicationRule` (trusted, confirmed
  address or staff, never a Persona) decides both a picture post at creation
  and a video post once its media is ready. A post deleted meanwhile, or an
  author who may no longer post, publishes nothing.
- **Safe to repeat:** only a draft is ever published, so a settled asset
  always reaches the finalize step — also when an earlier run stopped between
  the two — and changes nothing a second time.
- **The author hears of each outcome once per asset**, ready or failed,
  whichever run settles it. The notice is claimed on the asset
  (`metadata.ready_notified_at`, `metadata.failure_notified_at`) in the same
  transaction that writes it. A notice that cannot be written takes the claim
  back and fails the job, so its next attempt sends it; the post's status is
  never undone for it.
- **Fair use of the one media worker:** an author may have at most
  `uploads.videos.max_processing_per_author` (2) videos processing at once,
  checked before the file is read and again under the author's lock.
  Livewire's temporary uploads take up to 95 MB
  (`livewire.temporary_file_upload.rules`), 15 minutes, and 20 a minute.
- **What a browser may send, and what the site takes:** a video a browser
  sends goes up in one request, and Cloudflare's proxy refuses any request
  over 100 MB, so the forms and Livewire take 95 MB
  (`uploads.videos.max_upload_kilobytes`). What the site fetches itself (an
  import) and what it processes keep 100 MB (`uploads.videos.max_kilobytes`),
  so a video already taken is never refused later by the smaller figure. A
  batch the studio's sample library sends at once is one request too: behind
  the proxy, the whole batch must stay under 100 MB.
- **What the author is told:** a refused file says why (too long, too large,
  unreadable); a draft says it is being processed; the notification says
  published, waiting for moderation, or not processed.

### A video by link

The form's link takes a picture's link, as it always did, and also a video
file's or a post's on another site — X, Instagram, any page with Open Graph
tags. A post is read for what it carries (`ImportFromUrlAction`): X's
syndication data gives the video or GIF a post leads with (the highest MP4
bitrate no larger than 1080 on its short side); otherwise its picture is
fetched at once, as a picture link is. A video file's link (`direct_video`:
`.mp4`, `.m4v`, `.mov`, `.webm`, `.gif`) fetches nothing at all while
posting. A link that names no file and gives nothing to take is tried as a
picture's, as it always was. Instagram gives a post's photo; its videos wait
for the yt-dlp import.

What a link brings is decided by `ResolveMediaLinkAction`: a picture to
fetch now, a video to download once the post exists, and the post's source.
It counts the link against the author's link imports first, and refuses
with `MediaLinkRefusedException` when there is nothing it may take. The form
keeps the field's validation and what the author is told.

```text
UploadPostForm -> ResolveMediaLinkAction -> CreatePostData::videoUrl -> CreatePostAction
  asset Processing, private, under a reserved path, metadata.import.url;
  the post a Draft; the per-author and import limits count it
  -> ImportVideoAssetJob (media queue)
       SafeImportHttpClient::download(): every hop validated and pinned, the
       body streamed to a file, never past the upload limit
       (import.video_timeout_seconds for the time it takes)
       VideoUploadStorer::storeFile(): ffprobe and the policy on what arrived
       -> the asset as any upload's, metadata.import.downloaded_at
       -> ProcessVideoAssetJob, and from there as any video
     a file refused, or a link still failing on the second try: the asset
     fails and the author is told; a redelivered job that finds the file
     downloaded hands it on to processing
```

The link is kept as the post's source when the author named none. Until it
is downloaded the asset has no file, which the media audit does not count as
a missing master.

Where the author sees it: on their own profile, on the first page of their
posts, each video or GIF post still processing is listed with a
"Processing" mark (`AuthorProcessingVideosQuery`). It is shown to the
author alone; a draft is nobody else's. One whose processing failed leaves
the list, and its author hears of it in their notifications.

#### From a site's page, with yt-dlp

Any link to a page — not a file's, and not a post on X, whose own reader
takes its video best — is asked of yt-dlp first (`App\Support\Import\YtDlp`,
`YtDlpSites`):
- **Which extractors:** the sites in `import.ytdlp.sites` (RedGifs,
  Instagram, YouTube with its Shorts) with their own one. Any other page,
  with every extractor yt-dlp has but the generic one (`default,-generic`,
  `import.ytdlp.any_site`), only where yt-dlp runs as its own account behind
  the firewall. A host in `import.ytdlp.blocked_domains` is never asked.
- **One rule for every site, by what yt-dlp says:**
  - a video: taken. Its length and size are read before anything is
    downloaded, so a clip the site says is too long is refused while
    posting. A length the site does not say (an Instagram reel read from its
    page) is held to the limit once the file is there: processing refuses a
    longer one and tells the author;
  - no video on the page (a photo post), or a site yt-dlp does not know:
    the link goes on as any link, its picture;
  - a site yt-dlp knows but could not read: refused, to be tried again,
    never its poster posted for its video.

`ImportVideoAssetJob` then downloads the video with yt-dlp instead of the
plain client: an MP4 of at most 1080 lines, `--max-filesize` and
`--match-filters duration<=?…` at the upload limits (a length it does not
know passes, for processing to check), joined with the pinned ffmpeg.

yt-dlp opens addresses itself, outside the pinned client, so it only ever
runs with the extractors named for it (`--use-extractors`): its generic
extractor, which would take a file from any address — an internal one
included — is never among them. Every extractor but that one is used only
where the firewall below holds yt-dlp's account; elsewhere only the named
sites are asked. The link must be
https — one pasted over plain http is asked at its https address — and a
public address first (`UrlImportValidator`). Every run ignores
user and system configuration, plugins and the cache, takes one video (no
playlist), and gets the link after `--`.

What is left is a listed site answering with an internal address. On a host
prepared for it, each target's worker therefore runs yt-dlp as an account of
that target's own: its runtime user's name and `-fetch`
(`import.ytdlp.isolation_suffix`, `YtDlpIsolation`), so one target's yt-dlp
never reaches another's downloads.
- **How it starts:** `sudo -n -u rateguru-staging-fetch -- /usr/local/bin/yt-dlp …`,
  through the one sudo rule that lets the target's runtime user run yt-dlp
  as its account and nothing else.
- **Its network:** the host's firewall keeps every such account off this
  host's own addresses and every loopback, private and link-local one, its
  resolver aside.
- **Only with the firewall loaded:** the firewall's unit keeps a marker,
  `/run/rateguru-media-fetch.armed`, while the table is loaded. Where the
  account exists but the marker does not, yt-dlp is not run at all; it never
  runs as the account without the table.
- **Its files:**
  - a download's directory, inside the worker's own, is opened to the account
    by ACL for the run. The worker's own directory keeps only a traverse
    right for it;
  - after the run, also one a timeout ended, the download directory is closed
    to the account again, so it can neither add, replace nor remove anything
    there;
  - the file it wrote is taken only as a plain file with one name, no link,
    no larger than an upload may be, and copied, so what the worker stores is
    its own.
- **A refused run:** sudo refusing it (the rule missing) is reported as
  yt-dlp being unavailable, never taken for a page without a video. A
  warning sudo prints before running the command is not a refusal.
- **Why a page could not be read** is logged (`YtDlp: a page could not be
  read.`): yt-dlp's last error line, or what was wrong with its answer.
- **When yt-dlp cannot answer while posting:** the link is refused, to be
  tried later, never posted as the page's picture. An Instagram reel would
  otherwise go out as its poster.
  - Only yt-dlp's own "there is no video in this post" counts as a page
    without one. Any other failure, or an answer it cannot read, is a
    refusal.
  - An Instagram carousel with a video among its photos is refused ("cannot
    be imported automatically"). One of photos alone goes on as a photo post.
- **A download yt-dlp fails at** goes back to the job, to try once more. A
  page with no video, or a video its filters refuse, is final.
- **A silent video** downloads too: its video alone is the last format
  chosen, after every choice with sound.
- **Where the account does not exist:** in development, tests, or a host not
  yet prepared (no marker), yt-dlp runs as the worker, as before. A prepared
  host with no account for this worker runs no yt-dlp at all.
- **Remaining risk:** what a compromised account leaves in a download
  directory it was given could be made unremovable for the worker, for
  example by `chmod 000` on a subdirectory. It stays inside that target's own
  temporary directory.

The accounts, the rule and the firewall table are installed with the host
(`install-media-fetch-isolation`).

YouTube hides a video's real address behind a JavaScript challenge in its
player, which yt-dlp solves in Deno:

- **Where it comes from:** the pinned Deno that `install-bootstrap-runtime`
  puts at `/usr/local/bin/deno`.
- **How yt-dlp gets it:** by path (`--js-runtimes deno:…`,
  `import.ytdlp.deno_binary`, looked up as ffmpeg's is), since a worker's
  `PATH` need not lead to it.
- **How it runs:** yt-dlp starts it for a YouTube link only, as a child under
  the same account. It has no file system or network permission, and exits
  once the challenge is solved.
- **Without it:** yt-dlp still answers, from a client that lists fewer
  formats, and says so.
- **Reported** (`YtDlpChallengeUnsolvedException`), whatever came of the run:
  a probe or download whose stderr says yt-dlp found no runtime, Deno failed,
  or a challenge went unsolved. The cause is usually a host without Deno, or a
  solver YouTube broke, which a newer yt-dlp fixes.

Sites change, and yt-dlp's extractors break with them until a newer yt-dlp
catches up. `import:check-ytdlp-sites` (`YtDlpSiteCheck`, daily at 04:20)
asks each site about the pages its videos were last imported from — real
links that worked, so no list of reference pages is kept: one still giving a
video means the site works; the last few all giving none means its extractor
most likely broke.

- **Which pages:** only those yt-dlp itself took (never a link straight to a
  file), and only those of posts still on the site, so a source taken down is
  never asked for again. They are found in one pass over the newest imports
  (at most `import.ytdlp.check_scan_limit`), so a site imported from rarely
  is still found. A site is asked about its three newest at most.
- **A slow page** is passed over for the next.
- **One run at a time:** a lock holds the check from reading the last counts
  to saving the new ones, whether the schedule or a person started it. The
  lock lasts 30 minutes:
  - a run asks no page after 20, and then counts, saves and says nothing,
    reporting only that it ran out of time;
  - a run whose lock lapsed anyway saves and says nothing. The write of its
    results and the check that it still holds the lock are one transaction,
    committed only if it does. Another run can take the lock only once that
    transaction ends: PostgreSQL and MariaDB hold the lock's row, and on
    SQLite the write holds its one writer's lock. A run paused after its
    check therefore never writes over a later one
    (`tests/Feature/Concurrency/YtDlpSiteCheckRaceTest.php`). That needs the
    cache's locks on its own connection: the check refuses to run with
    `DB_CACHE_LOCK_CONNECTION` set to another.
- **Reported** (`YtDlpSiteBrokenException`: Sentry, and Nightwatch where it
  runs), only once the run's results are saved:
  - a site taking nothing on two calendar days running, once a day however
    often the check runs. A day nobody checked, or a run where it worked,
    starts the count again;
  - yt-dlp itself failing to start, said as that and counted against no site,
    not even one asked before it in that run.
- **Media Diagnostics** shows every site's last result and when it was
  checked. A site with no recent imports to ask about is named too, marked
  when it was failing before.

The fix is usually a newer pinned
yt-dlp (`infrastructure/config/external-runtimes/versions.env`), installed by
the Prepare host workflows.

## Responsive media variants

PR-05 generates five fixed variants from the master image, stores them as
`media_variants` rows, and switches post-image/avatar rendering to
`srcset`/`sizes`/real `width`/`height` instead of always serving the master.

**Variants** (`MediaVariantSpecificationRegistry`): four post-image variants
(`post_feed_640`, `post_feed_960`, `post_feed_1280`, `post_detail_1920`, all
`Contain` mode — scaled down to fit within bounds preserving aspect ratio,
capped at the source's own size, never upscaled; within 640x1280, 960x1600,
1280x1920 and 1920x2400, the feed sizes' height cap 640 above their width), a
fifth post-image-only variant (`open_graph`, see below), two avatar variants (`avatar_128`,
`avatar_256`) and two medal variants (`medal_96`, `medal_192`, a medal's
showcase size and twice it), all four `CoverSquare` mode — the largest
centered square cropped out of the source, then resized to an exact size. A
medal's picture is uploaded by an administrator to `media/medals`
(`SetMedalArtAction`, docs/architecture/engagement.md, "Medals"). A `CoverSquare`/`Cover`
spec is skipped entirely when the source is smaller than the target size in
either dimension (`MediaVariantSpecification::wouldUpscale()` — never
upscaled, never generated undersized-but-mislabeled); a `Contain` spec always
generates, since capping at the source's own size *is* its no-upscale
behavior. `MediaKind::Avatar` never gets an `open_graph` variant — the
registry's `for(MediaKind::Avatar)` array simply doesn't declare one, so
there is no runtime branch to get wrong.

**Generation** (`GdImageVariantProcessor`, mirroring `GdImageIngestor`'s own
scoped-error-handling and alpha-preservation idioms rather than sharing code
that was never exported): decode the master, resample per spec in a single
`imagecopyresampled()` call, re-encode, then re-derive and cross-check
mime/dimensions from the output bytes before returning — the same
belt-and-suspenders validation `GdImageIngestor` applies to its own output.
Every spec's crop/resize is one of two plans: `planContain()` (no crop, just
scale-to-fit) or `planCover(srcW, srcH, targetW, targetH)` (scale-to-cover
plus a centered crop to the target's own aspect ratio) — `CoverSquare`'s
"largest centered square" is just `planCover()` called with an equal
width/height target, not a separately-implemented case.

**Storage and idempotency** (`MediaVariantPathGenerator`, `MediaVariantWriter`):
a variant's path is its master's own, its name and the first of its
fingerprint ("File names" above), so a variant regenerated differently is
another file. The DB row is
upserted on `(media_asset_id, name)`. There's no atomic file-move primitive on
`MediaStorage`, so ordering is best-effort rather than transactional: generate/
encode/validate fully in memory first, write the file, then upsert the row. A
DB failure after the write deletes the new file (best-effort, reported but
never replacing the original exception, the same shape as
`StoredMediaCleaner`) and leaves the row its previous one; a success deletes
the previous one. A variant that came out the same is written to where it is,
and a DB failure leaves it there.

**Dispatch** (`MediaVariantGenerator`, `GenerateMediaVariantsJob`): generation
is a plain service
(`MediaVariantGenerator::generateAll(MediaAsset $asset, ?MediaVariantName $only = null, bool $force = false)`),
not job logic itself, so both the queued job and `DemoFillSeeder` can call the
identical code path — the seeder synchronously (this app's
`QUEUE_CONNECTION=sync` locally makes a real dispatch pure indirection there),
real uploads via `GenerateMediaVariantsJob::dispatch($mediaAssetId)->afterCommit()`
from both `CreatePostAction` and `UpdateUserProfileAction`. The optional
`$only` filter exists so the CLI's `--variant=` option and a future targeted
retry can regenerate a single named variant without touching the others.

By default (`$force = false`), `generateAll()` skips a spec whose row *and*
physical file both already exist (`MediaStorage::exists()`) — it never
re-encodes or rewrites something that's already correct. For a brand-new
asset (the job/seeder's own call sites) nothing exists yet, so "missing" is
simply "everything", making this identical to full generation there, at the
cost of one cheap extra query per call to check what (if anything) already
exists. `$force = true` (the CLI's `--force`) bypasses that check entirely
and rewrites every applicable spec regardless — used deliberately, not the
default, since rewriting an already-correct variant is wasted work the vast
majority of the time this command runs.

A failure on any one spec inside `generateAll()` propagates immediately
rather than being caught per-spec: `updateOrCreate()` makes redoing
already-succeeded specs on a retry a safe, cheap no-op (and, since PR-06,
the skip-if-already-generated check above means a clean retry doesn't even
attempt to redo them) — failing the whole call is a simple, deliberate
tradeoff over partial-success bookkeeping. The registry lists `open_graph`
last for `MediaKind::PostImage`, so the three feed/detail specs always
generate first (and are never touched again on a retry) even on a run where
`open_graph` specifically fails.

**Reliability** (PR-06): `GenerateMediaVariantsJob` declares `tries = 4`,
`backoff = [10, 60, 300]`, `timeout = 80` — real retry semantics for a real
queue driver. The timeout sits inside the Redis queue's 90-second
`retry_after` with a 10-second margin, like every queued class's (pinned by
`QueuedWorkRetryWindowTest`): a run still going when `retry_after` passes is
handed to another worker. Four attempts for three backoff tiers, because a delay is spent
BETWEEN attempts: with `tries = 3` the 300-second tier would never be
reached. Today's `QUEUE_CONNECTION=sync`, however, has no worker process
and no retry loop at all: `Illuminate\Queue\SyncQueue` runs the job inline and
rethrows synchronously on failure, so `$tries`/`$backoff` are currently
inert, declared for whenever this app moves to a real queue connection. The
`JobFailed` event that would normally populate `failed_jobs` is only ever
recorded by `Illuminate\Queue\Console\WorkCommand`, which nothing in this
app runs — so `failed_jobs` is schema/config-present (the standard
mechanism is used, nothing custom replaces it) but not actually populated
today. The real, present-day safety net is the dispatch call site's own
`catch (Throwable)` in `CreatePostAction`/`UpdateUserProfileAction`
(`report()` + `Log::error('Failed to dispatch or run media variant
generation.', ...)`), plus two more logging layers added in PR-06:
`GenerateMediaVariantsJob::handle()` logs `media_asset_id`, the job's own
UUID (`$this->job?->uuid()` — reliable even under `sync`, unlike
`getJobId()`, which `SyncJob` hardcodes to `''`), attempt number, and the
exception class before rethrowing; `MediaVariantGenerator` logs
`media_asset_id`/`variant`/exception class for a per-spec failure, and
`media_asset_id`/exception class if the master file itself can't be read.
None of these ever log image bytes, URLs, or EXIF data, and there is no log
line on the success path (only the CLI's own end-of-run summary). No outbox,
no custom failed-job table, no `ShouldBeUnique` — the existing
`MediaVariantWriter` lock (see above) already fully serializes concurrent
writers for the same asset+variant, and under `sync` there is no scenario
where two dispatches for the same asset genuinely overlap in time.

**Presentation** (`PostImagePresenter::responsive()`, `AvatarUrlResolver::responsive()`,
`ResponsiveImage`): each reads the already-loaded `variants` relation only
(no query, no storage I/O — a stale row whose file is gone still renders an
`<img>` pointing at it) and returns a `src`/`srcset`/`sizes`/`width`/`height`
DTO. `PostImagePresenter::openGraph()` (see "Open Graph media variant" below)
is the one exception to "no storage I/O": every OG candidate is checked with
`MediaStorage::exists()` before use, since a crawler that 404s on a stale
`og:image` is a worse, longer-lived problem than the extra check costs. Post
images pick a different variant set per context (feed/drawer prefer
`post_feed_640` and offer `post_feed_640`/`post_feed_960`/`post_feed_1280`;
standalone prefers `post_feed_1280` and offers
`post_feed_640`/`post_feed_960`/`post_feed_1280`/`post_detail_1920`;
fullscreen prefers `post_detail_1920`, adding the master to its `srcset` only
when the master isn't drastically larger). An asset made before the 960
existed simply offers the others until it has one (see "Backfilling new
variants"). A `srcset` never lists one width twice: variants of
a small upload that all keep its size are one candidate. `sizes` is the width
the picture is drawn at in that context — measured off the rendered pages,
switching at Tailwind's own `sm`/`lg` breakpoints (`min-width` in rem), never
less than the box, so the browser never fetches a copy smaller than the
picture is drawn —
capped at the widest file offered and at the width the context's height cap
(`max-h-[75vh]`, the drawer's `70vh`) leaves a photo of its shape. The picture
fills a box of its own (`post-image.blade.php`), drawn before it loads from the
variant's width and height: an `aspect-ratio` of the picture's shape, as wide
as the room up to the widest copy the `srcset` offers and the width the height
cap leaves it; a video is boxed the same way, up to its own width. Only a
picture whose size is not known has no box, and is sized by the picture itself
once it loads. The post's
panel has two contexts: `drawer` beside the feed and `overlay` over a page (a
profile, the saved posts, or the feed in overlay mode), which is wider;
`ResponsiveMediaBrowserTest` compares each slot with the drawn width. Avatars
always prefer `avatar_128`/`avatar_256`; `x-ui.avatar` sets `sizes` to the
size it draws the avatar at (`24px` to `64px`), on the `<img>` and its AVIF
`<source>` alike, so the browser picks the copy for that size rather than for
a `100vw` default, which would always fetch the largest (`AvatarUrlResolver`
itself returns `sizes` as `null`: only the call site knows the size). Whenever
an expected variant hasn't been generated yet (e.g. an
older or in-flight asset), presentation falls back to the master image
gracefully — never a broken `<img>`. `width`/`height` on the rendered `<img>`
always match whichever source was actually chosen, not always the master's.
The first image in a feed/list loop gets `fetchpriority="high"` — derived
from the same `loading === null` (eager) signal the `:eager-image="$loop->first"`
mechanism already set, not a separate prop.

**CLI**: `php artisan media:generate-variants {--asset=} {--kind=post_image|avatar|medal} {--variant=} {--missing-only} {--force} {--chunk=200}`
backfills variants for existing assets — `--missing-only` (default, and also
accepted explicitly; passing both `--force` and `--missing-only` together is
rejected as a contradiction) skips assets that already have every applicable
variant and, per asset, skips only the specs that are already valid (see
`generateAll()`'s `$force` parameter above); `--force` regenerates everything
matching the filters regardless of what already exists; `--variant=` (PR-06)
restricts processing to one named variant (e.g. `--variant=open_graph`, to
backfill just the Open Graph crop for assets created before PR-06 without
touching their already-generated feed/detail variants). There is deliberately
no separate `media:generate-og` command — one command with a filter, not a
second command, per the same reasoning that keeps generation itself as one
shared service rather than a variant-specific job. Runs synchronously,
chunked, logging and continuing past a single asset's failure rather than
aborting the run.

**Missing-file recovery** (PR-06): "missing" (both the command's own
per-asset skip check and `generateAll()`'s own per-spec skip check) means a
variant whose `media_variants` row doesn't exist *or* whose row exists but
the physical file at `(disk, path)` is gone (`MediaStorage::exists()`) —
recovering from a variant whose row survived but whose file was lost (e.g. a
wiped staging disk) as well as from one that was simply never generated.
`PostImagePresenter::openGraph()` (see "Open Graph media variant" below) also
checks existence, but only for its own three OG-image candidates — never
`responsive()`, and never on every page render for anything but that specific
DTO. There is still no corruption/integrity scanner (a `media_variants` row
whose file exists but is truncated or corrupted is not detected) — that
remains unimplemented (the orphan scanner and `media:purge --orphans`
cover files without DB rows — history: media PR-07 — but nothing verifies
content integrity of existing variant files).

**Operational recovery step**: if variants for existing assets are ever found
missing or lost on staging/production, the fix is running
`php artisan media:generate-variants --missing-only` (optionally scoped with
`--asset=`/`--kind=`/`--variant=`) by hand. This is a manual, human-triggered
operational step, documented here rather than wired into any deploy or
release automation — there is no migration/backfill script that runs it
automatically.

## Display variants are WebP

The variants a page shows (`post_feed_640`, `post_feed_960`,
`post_feed_1280`, `post_detail_1920`, `avatar_128`, `avatar_256`, `medal_96`,
`medal_192`) are encoded as `image/webp`
at the same fixed quality, whatever format the upload was. They used to keep
the master's format, so a photo uploaded as PNG made PNG variants: one
1280x853 feed variant on staging weighed 1 075 KB, where WebP at quality 82
is 85 KB. WebP keeps transparency, so a PNG with an alpha channel is
resampled with it intact, not flattened. Only `open_graph` stays JPEG, the
one format every link-preview crawler reads.

Changing a variant's format changes its file extension, and with it its
path. `MediaVariantWriter` treats that as a move: once the row names the new
file, it deletes the previous one if no row claims it any more. If the
database write fails instead, it deletes the new file, because the row still
names the previous one.

Variants generated before the change keep their old format until they are
regenerated:

```bash
php artisan media:generate-variants --force
```

## AVIF copies

Each display variant also has an AVIF copy of the same size, a variant of its
own name — `post_feed_640_avif`, `post_feed_960_avif`, `post_feed_1280_avif`,
`post_detail_1920_avif`, `avatar_128_avif`, `avatar_256_avif`,
`medal_96_avif`, `medal_192_avif` (`MediaVariantName::avif()`) — so the
`(media_asset_id, name)` key and every code path that reads variants by name
stay as they were. `open_graph` has none: it stays the JPEG crawlers read.

**Only where GD can write AVIF.** Images are processed with ext-gd alone,
and AVIF needs a GD built with libavif. `AvifEncoding` asks the running PHP
(`function_exists('imageavif')` and `gd_info()['AVIF Support']`) and, since a
libavif built without an AV1 encoder passes both and then fails every encode,
encodes a 1x1 picture once per process too; where any of it says no, the
registry does not list the copies at all, so nothing makes them,
nothing counts them as missing, and pages serve WebP alone. A host whose PHP
gains AVIF later starts making them, and the backfill below gives existing
pictures theirs. The tests make none unless a test turns them on
(`withAvifCopies()` for a processor that encodes nothing,
`withGdAvifEncoder()` for one that does, skipped where GD cannot), so variant
counts never depend on the machine.

**Quality and speed.** Quality 52 on GD's 0-100 scale, speed 6 (libavif's
default). Measured on real photos against their WebP at 82: at 52 the
AVIF's SSIM came out the same on average, at 67-88% of the WebP's bytes (a
2008x1142 photo's 1920 variant: 170.6 KB WebP, 127.4 KB AVIF). At 6 that
1920 copy took about 0.9 s of CPU across libavif's threads, 0.2-0.3 s on the
clock, as long as its WebP; speeds 7 and 8 saved CPU but made files about 3%
larger per step at a lower SSIM.

**Kept only when smaller.** The registry lists the copies after every other
variant, and each names the WebP it copies
(`MediaVariantSpecification::$alternativeOf`). `MediaVariantWriter` weighs a
copy against that WebP's `byte_size` and keeps it only when it is smaller.
A copy no smaller — a flat picture at an avatar's size, where the AVIF
container alone outweighs a WebP — is not written, a copy kept before is
removed with its file, and the asset's metadata lists it under
`variants_not_kept` (`MediaVariantWriter::NOT_KEPT`), through
`MediaAssetMetadata` like every other key there; a copy kept clears the mark,
decided from the metadata as it is then. Either happens under the same locks
as the row and the file, so a write that keeps the copy and one that does
not never end with the row there and the mark saying otherwise. A copy listed there
is not missing: `--missing-only` and the backfill pass it, and only
`--force` weighs it again (clearing the mark if it is kept this time). A copy
whose WebP does not exist yet is not made and not marked: it is weighed once
that WebP is made. A copy the processor fails to make — a libavif that fails
on one picture — is logged and recorded the same way: the upload keeps its
WebP, and its job neither fails nor retries over it.

**Not for a video's poster.** `VideoAssetProcessor` makes a poster's WebP
variants and skips their copies: a `<video poster>` takes one address, never
a `<picture>`, so they would only cost the run its CPU.

**Markup.** `ResponsiveImage::$avifSrcset` is the srcset in AVIF, set only
when every file of the WebP srcset has its copy: a browser that takes a
`<source>` picks from it alone, so a partial set would hand a phone a larger
file than the WebP it would have chosen. `x-media.picture` draws it as
`<picture class="contents"><source type="image/avif" srcset sizes>` before
the `<img>`, which keeps every attribute it had — src, srcset, sizes, width,
height, loading, decoding, fetchpriority, alt, classes and test ids — and
the `<img>` alone when there are no copies. `display: contents` gives the
picture no box: the img stays the item of the button, flex or grid box that
held it, sized by its own classes (`ResponsiveMediaBrowserTest` and
`ImageViewerLayoutBrowserTest` measure the pictures as drawn). The post card,
drawer and post page (`post-image`), every avatar (`ui.avatar`, from
`resolved_avatar_avif_srcset`), a medal's picture (`engagement.medal-art`,
from `MedalArtPresenter::avifUrl()`) and a game's pictures (`games.picture`)
use it. A game fetches its next pair once the pictures of the one on screen
are in, by drawing it out of sight (`hidden`), so the browser picks each file as it will when the pair
is shown; a `<link rel="prefetch">` names one file for every screen, which is
rarely the one then drawn. The fullscreen viewer keeps its
WebP `<img>`: its srcset may end in the master, which has no copy to offer in
its place. The share picture (`shareUrl()`, `post_detail_1920`) and the Open
Graph image are unchanged.

## Backfilling new variants

`media:backfill-variants` gives the pictures uploaded before a variant
existed that variant — the 960, and the AVIF copies once the host's GD writes
AVIF — a few at a time, so a shared host never spends more than a slice of a
core on it. Scheduled every ten minutes (`routes/console.php`,
`withoutOverlapping(30)`, in the background), each run:

- makes the missing variants (`MediaVariantGenerator::missing()`, the same
  check `--missing-only` uses) of at most `--assets=50` pictures, and starts
  none after `--seconds=240`;
- runs at a lower CPU priority than the site (`--niceness=10`, as the media
  queue's worker does);
- walks the assets once, by id, from where the last run stopped, kept in the
  cache under the set of variants the registry lists on this host. A complete
  picture, or one whose variants could not be made (logged), is passed and
  not met again, so the walk ends; from then on a run reads one empty page. A
  new variant, or a PHP that gains AVIF, changes that set and starts a new
  walk from the first asset, as `--from-start` does. A lost cache entry
  starts one too, which costs only a check of each asset's files;
- saves its place before each picture's variants are made, so a picture that
  kills the process — out of memory, a crash in the encoder — is passed by
  the next run rather than met by every run after;
- reads a picture again just before making its variants, not from the page
  it read minutes earlier, and passes one deleted, no longer ready, or
  withdrawn to the private disk meanwhile. `MediaVariantWriter` reads the
  asset's disk, path and visibility again for every variant it writes, and
  writes the file and the row, under the asset's files lock
  (`MediaLifecycleService::assetFilesLock()`, the per-asset lock purge,
  withdrawal and reinstatement take): a variant lands where the asset is,
  and no withdrawal runs between the read and the write — one that finds
  the lock held is tried again by its caller;
- leaves a picture uploaded within the hour to its own upload job.

It starts at minutes 3, 13, 23… on production and 8, 18, 28… on staging
(`MediaBackfillVariantsCommand::cron()`, by `APP_ENV`): off the minute the
other ten-minute commands start on, and never at once on the host the two
targets share.

At 50 pictures every ten minutes, 7,200 pictures a day gain their variants.
A video's poster gains them only when the video is processed again: the
generator makes variants from a still master alone. For one asset or a
whole run by hand, `media:generate-variants --missing-only` (optionally with
`--variant=post_feed_960` or an AVIF copy's name) does the same work in one go.

## Rolling back past new variant names

A `media_variants` row's name is read as `null` when the running code does
not know it (`MediaVariant::name()`), and every place that picks variants by
name passes such a row over (`MediaVariant::byName()`); Media diagnostics
lists it under its stored name. So code rolled back past a variant added
later keeps serving the variants it knows. Code older than that reading
threw on every page that loads such a row — the 960 and the AVIF copies are
the first names it does not know — so before rolling back to it, delete
those rows. Stop every writer of variants first, and keep them stopped until
the older release serves: an upload, a regeneration or the scheduled
`media:backfill-variants` writes those names again after the rows are gone.
Pause the scheduler's backfill and let a running one finish (its overlap lock
says so), then delete:

```sql
DELETE FROM media_variants
WHERE name IN (
    'post_feed_960',
    'post_feed_640_avif', 'post_feed_960_avif', 'post_feed_1280_avif', 'post_detail_1920_avif',
    'avatar_128_avif', 'avatar_256_avif',
    'medal_96_avif', 'medal_192_avif'
);
```

It runs as written on PostgreSQL, MariaDB and SQLite. Their files stay on
disk with no row naming them: `media:purge --orphans` lists them once they
are older than `orphan_grace_hours`, and `media:purge --orphans --force`
deletes them. The assets' `variants_not_kept` metadata key means nothing to
the older code and can stay. Rolling forward again, the backfill's walk is
remembered as finished: `php artisan media:backfill-variants --from-start`
(or `media:generate-variants --missing-only`) makes the variants again.

## Open Graph media variant

PR-06 adds a fourth post-image variant, `open_graph`, and wires it into the
`og:image`/`twitter:image` meta tags rendered on the post-show page.

**Specification** (`MediaVariantSpecificationRegistry`, last entry under
`MediaKind::PostImage`): exact `1200x630`, `Cover` mode (crop-to-fill, not
letterboxed), always encoded as `image/jpeg` regardless of the master's own
format (`MediaVariantSpecification::$outputMimeType`, a spec-level override;
the variants a page shows set it to `image/webp`, see "Display variants are
WebP" below). The
1200x630/`image/jpeg` values match `config/share.php`'s pre-existing
`open_graph.*` block (already read by the SEO placeholder fallback before
PR-06); a registry test cross-checks the two so they can't silently drift
apart. Quality reuses the same fixed quality constant every other post-image/
avatar variant uses — there is no separate, more complex quality-negotiation
engine.

**Crop**: `GdImageVariantProcessor::planCover(srcW, srcH, targetW, targetH)`
generalizes the existing avatar `CoverSquare` math to an arbitrary (non-
square) target aspect ratio — scale so the source fully covers the target
rectangle, then crop the centered excess on whichever axis overflows.
`planCoverSquare()` (still used by avatars) is now a thin call into
`planCover()` with an equal width/height target; the two are verified
(by test) to produce identical output for the same source, so avatar
behavior is unchanged.

**Format normalization**: when a spec declares `outputMimeType`, encoding
uses that instead of the source's own mime type. For a JPEG-source master
this is a no-op (opaque source, no alpha to lose). For a PNG/WebP master with
transparency, the canvas is explicitly filled white
(`imagecolorallocate(255,255,255)` + `imagefill()`) before the resample —
without this, GD's default canvas fill (black, with alpha blending on) would
let a transparent region bleed through as black once flattened to JPEG
(which has no alpha channel at all). This flatten-to-white behavior is
covered by a dedicated test asserting the previously-transparent corner
pixel is white, not black, in the encoded JPEG output.

**Upscale guard**: like avatars, `open_graph` is skipped (not generated,
never generated undersized) when the source is smaller than 1200x630 in
either dimension (`MediaVariantSpecification::wouldUpscale()`) — e.g. the
demo seeder's own 800x600 generated placeholder images never get an
`open_graph` variant, only the three `Contain` feed/detail variants, exactly
as expected.

**Path**: like every other variant, under the master's own path
(see "File names" above).

**SEO presentation** (`PostImagePresenter::openGraph()`, `PostOpenGraph::image()`):
fallback chain is `open_graph -> post_detail_1920 -> master -> the static
placeholder image` — `post_feed_640`/`post_feed_1280` are never considered
(too small for a social-share preview). This mirrors `responsive()`'s own
private-safety shape exactly: `MediaUrlResolver::publicUrlOrNull()` is
checked *before* any variant lookup, so a private post's image never leaks a
URL as `og:image` regardless of whether `variants` happens to be
eager-loaded, and `variants` is never lazy-loaded (an asset loaded without
`imageAsset.variants` falls back to the master, not an N+1 query). Unlike
`responsive()`, every candidate here — `open_graph`, `post_detail_1920`, and
the master — is additionally checked with `MediaStorage::exists()` before
being used, moving on to the next candidate (and ultimately to `null`, i.e.
the static placeholder) when a row's file has been lost; a social crawler
caching a 404'd preview is a worse, longer-lived outcome than the extra
existence check costs on a post-show render. All URLs still go through
`MediaUrlResolver` exclusively — nothing manually builds a `/storage/...`
path. `og:image:width`/`height`/`type` — already conditionally rendered in
`post-show.blade.php` since PR-05 — now receive real values (`1200`/`630`/
`image/jpeg` for the dedicated variant, the source's own dimensions/mime for
a master/detail fallback) instead of always `null`; `twitter:image` reuses
the exact same resolved image and `og:image:alt`/`twitter:image:alt`, since
this app doesn't maintain a separately-cropped Twitter asset. A post with no
image, or a private image, never reaches any of the above —
`PostImagePresenter::openGraph()` returns `null` immediately, and
`PostOpenGraph::image()`'s existing (unchanged) `null` branch supplies the
static placeholder — the same one used before PR-06, not a new
auto-generated placeholder.

**Regression fix bundled with this work**: `PublishedPostDetailsQuery` (backs
both the standalone post page and the drawer) never eager-loaded
`imageAsset.variants`/`user.avatarAsset.variants` at all — unlike every list
query (`FeedQuery`, `SavedPostsQuery`, etc.), which already did this in
PR-05. This meant the standalone/drawer pages' own `responsive()` srcset (and
now `openGraph()`) silently fell back to the master image only, since PR-05
shipped. Fixed by adding the same eager-load PR-05's list queries already
use.

## Media lifecycle

PR-07 adds the other half of the lifecycle PR-05/06 never touched: actually
deleting media, safely. `MediaAsset` has used `SoftDeletes` since the schema
was introduced, but nothing physically removed a file until now — avatar
replacement soft-deleted the previous asset and left its file on disk
forever, and `MediaVariant` (no `SoftDeletes` at all) never had application-
level cleanup of its own file when its parent was force-deleted (only the
row auto-cascaded via the DB FK).

**Lifecycle states**: active (not soft-deleted) → soft-deleted, within grace
→ soft-deleted, grace-expired and unreferenced ("purgeable") → physically
purged (row and files both gone). Soft-delete is never physical delete — a
grace period (`MEDIA_PURGE_GRACE_DAYS`, default 7 days,
`config('media.lifecycle.purge_grace_days')`) always sits between them. This
is a recovery window against mistakes and races, not a user-facing undo
feature.

**Withdrawn pictures**: once a moderator takes a post out of view — hides it
(`HidePostAction`), rejects it (`RejectPostAction`) or finalises its removal
(`FinalizePostRemovalAction`) — `MediaLifecycleService::withdraw()` takes its
picture off the public disk, so its address stops answering rather than
whenever the post is purged. It is queued once the decision commits (the
outermost transaction, should the action run inside one) as
`ReconcilePostPictureJob`, which brings the picture to where the post as it
then stands says it belongs — so a quick hide and restore land right in
whichever order their moves run — and tries again a few times while it
cannot yet: a video still being made (status `processing`, or its processing
lock held), or another move or a purge holding the picture. A failure is
reported and never undoes the decision. The master and every
variant are copied to the private disk under `media/withdrawn/`
(`WITHDRAWN_DIRECTORY`, the public path kept beneath it), the asset and
variant rows are moved to those copies in one transaction — the asset made
`Private`, which no public URL resolver serves — and only then are the
public files deleted: a failure before the rows move takes the copies back.
Nothing is soft-deleted or purged: the post still references its picture,
and `media:audit` finds every file where its row says. The post's purge only
releases the asset (`releaseUnreferenced()`, in the database alone). The files
of a post its author deleted are deleted by `posts:purge` right after; those of
a post a moderator removed by `media:purge` once the media grace period has
passed, as for any released asset.

A hidden post a moderator restores (`RestorePostAction`) gets its picture
back: `MediaLifecycleService::reinstate()` does the reverse in the same
order, to the very path it had on the public disk, the asset made `Public`
again.

A picture anything but posts out of view (hidden, finalised or rejected) and
Content Studio plans done with — completed or cancelled — still shows
(`MediaReferenceChecker::isServedBeyondRemovedPosts()`) stays where it is;
so does one whose purge lock is held. A public copy whose deletion failed
after the rows moved is deleted on a later call — its place is the withdrawn
path less `media/withdrawn/`, on the public disk — and the call says false
until it is gone. A variant a run wrote to the public disk after its picture
moved, having read the asset before, is moved by the next call too, which also deletes a public copy an earlier call left behind. `media:withdraw-removed` (daily) reconciles both ways: it
takes off whatever is still public of posts out of view — those decided
before pictures moved at once, and any whose move failed or found the lock
held — and puts back the withdrawn picture of a published post whose move
back failed; for a month after a move it also tries again a public copy left
behind. `MediaOrphanScanner` scans `media/withdrawn/` too, so a copy a failed
move left behind shows as an orphan. Browsers that already fetched a picture
may keep showing it for the week nginx lets them cache `/storage/media/`;
the address itself no longer answers.

Moderators still see a withdrawn picture: the admin's posts page renders
through `PostImagePresenter::forModeration()`, whose
`ModerationMediaUrlResolver` gives a withdrawn file the address
`/moderation/withdrawn-media/{path}` (`WithdrawnMediaController`, behind the
`moderate-content` gate). It serves only a path under `media/withdrawn/`
that a media row names, never cached, `nosniff`, under a sandboxing
Content-Security-Policy, and a byte range as asked, which a video needs to
play in every browser.

**`MediaReferenceChecker`** (`app/Services/Media/MediaReferenceChecker.php`)
is the single source of truth for "is this asset still owned by anything" —
checked against the real FK usages that exist in this app:
`posts.image_asset_id`, `users.avatar_asset_id`,
`studio_plans.image_asset_id` (a publication plan's photo), a game's cover,
round uploads and result share images, `engagement_medals.art_asset_id` and
`engagement_medal_tiers.art_asset_id` (a medal's and a tier's picture), and
the pictures a published game version keeps. No reflection/schema scanning,
no invented future relations. Its batched form, `referencedAssetIds()`,
issues one query per source, for any number of asset ids, and none for no
ids at all. Critically, the post check uses
`Post::withTrashed()`: a soft-deleted-but-restorable post must still count
as referencing its image, or every soft-deleted post's image would look
orphaned the instant the post itself is soft-deleted, even though both may
still be restored.

**`MediaLifecycleService`** (`app/Services/Media/MediaLifecycleService.php`)
is the single owner of every purge decision and action — nothing else force-
deletes a `MediaAsset`/`MediaVariant` row or purges its physical files.
`StoredMediaCleaner` and `MediaVariantWriter::deleteQuietly()` remain
separate, pre-existing, narrowly-scoped create-flow compensation (deleting a
just-written file after a DB failure moments later), not part of this
lifecycle — delete logic isn't smeared across actions/jobs/commands, but
compensation and lifecycle purge are deliberately still two different
things with two different triggers.

- `isPurgeable(MediaAsset $asset, ?int $graceDays = null): bool` — a pure
  decision (no lock, no mutation): trashed, `deleted_at` past the grace
  cutoff, and unreferenced. Safe to call repeatedly for reporting
  (`media:audit`, `media:purge --dry-run`).
- `purge(MediaAsset $asset, ?int $graceDays = null): MediaPurgeResult` — the
  real thing. See "Purge algorithm" below.
- `releaseUnreferenced(Collection $assetIds): void` — the hook
  `DeleteUserAccountAction` calls once, with every asset id that may have
  just become unreferenced by a hard user delete. One reference-check pass
  (`MediaReferenceChecker::referencedAssetIds()`) plus a single bulk
  soft-delete for whichever ids are still unreferenced, rather than one
  release call per asset id. Soft-deletes only (starts the grace period;
  physical purge still waits for `media:purge`). Deliberately *not*
  best-effort: `DeleteUserAccountAction` runs this inside the same DB
  transaction as the user delete itself, so a failure here propagates and
  rolls the whole transaction back rather than being swallowed — see
  "`DeleteUserAccountAction`" below for why. Content Studio's plan actions
  call it the same way, inside their own transaction, once a Draft's photo is
  replaced or taken off or the Draft is deleted (see "A publication plan's
  photo" above).
- `purgeOrphanFile(MediaLocation $location): void` — deletes a physical
  orphan found by `MediaOrphanScanner`. No DB row is involved by definition.

**Purge algorithm**: acquire a per-asset lock → reload the asset (including
trashed) fresh from the DB, since the caller's own copy may be stale by the
time a chunked sweep reaches it → re-verify grace + references under the
lock (the outer query in `media:purge` is just an efficient candidate
filter, never the source of truth) → delete each variant's physical file →
delete the master's physical file → one short `DB::transaction()` that
force-deletes only the asset row (`media_variants.media_asset_id` has
`->cascadeOnDelete()` at the DB level, so the variant rows disappear as part
of that same statement — no separate variant-row delete needed) → release
the lock. All physical file I/O happens *before* the one-statement DB
transaction — no remote I/O inside a long-held transaction.

**Locking**: the same `Cache::store('database')`/`LockProvider` pattern
`MediaVariantWriter` already uses for variant writes (see "Responsive media
variants" above), keyed `media-purge:{$assetId}`
(`config('media.lifecycle.purge_lock.ttl_seconds')`, default 60s). Unlike
the variant writer, purge takes a single **non-blocking** attempt
(`Lock::get()`, not `Lock::block()`): purge runs as a chunked batch sweep
over many assets, and blocking on one contended asset would stall the whole
run. A failed attempt just skips that asset for this pass — purge reruns
routinely (see "Scheduling" below), and eligibility remains valid on the
next attempt as long as the asset's trashed/grace-expired/unreferenced
state hasn't changed in the meantime (e.g. it wasn't restored, or a new
reference wasn't created since the last check). No additional coordination
with `MediaVariantWriter`'s own
per-variant lock is needed: `MediaVariantGenerator::generateAll()` already
refuses to touch a trashed asset (a PR-05 guard), and purge eligibility
requires several days soft-deleted by construction — no code path in this
app dispatches generation anywhere near that late.

**Idempotency and partial-failure recovery**: every physical delete goes
through `MediaStorage::deleteIfExists()` (new in PR-07) — a missing file is
a no-op success, never an exception, so re-running purge on a
partially-completed asset only does the remaining work. A *real* storage
failure (not just "already gone") still throws and aborts that asset's
purge immediately: no DB row is force-deleted, and the exception class plus
operation context (`media_asset_id`/`media_variant_id`/`disk`/`path`/
`operation`/`exception_class`, never bytes, never signed URLs) is logged.
The exception itself is not written to the log — it's returned to the
caller via `MediaPurgeResult`, and its message reaches an operator only
when `MediaPurgeCommand` prints it to the console for that failed asset.
The next `media:purge` run retries from scratch — already-deleted files
simply no-op on the retry.

The one state this can't fully protect against — files successfully deleted
but the DB transaction itself then fails — is explicitly a recoverable,
expected state: the row stays trashed, and the
next purge run finishes the DB step alone (every file delete it attempts is
already a no-op by then). This is a deliberate choice, not an oversight:
building an actual distributed transaction between Postgres and the
filesystem is out of scope, and "file gone, row pending" is always safely
recoverable by a retry, unlike the reverse.

**`media:audit`** (`app/Console/Commands/MediaAuditCommand.php`) — always
read-only, always exits successfully (finding problems is its job, not a
failure). Chunks every `MediaAsset` (including trashed) and reports counts
for: healthy/referenced, active-but-unreferenced (a gap-state alarm — should
never happen given the design, worth surfacing if it ever does),
soft-deleted-within-grace, soft-deleted-purgeable, assets with a missing
master file, variants with a missing physical file, and (via
`MediaOrphanScanner`) physical-orphan candidates.

**`media:purge`** (`app/Console/Commands/MediaPurgeCommand.php`) —
`{--asset=} {--older-than=} {--dry-run} {--orphans} {--force} {--chunk=200}`.
Two independent modes:
- Default: soft-deleted, grace-expired, unreferenced assets — real and
  destructive by default, since eligibility itself (re-verified under lock)
  is the safety gate; no extra confirmation flag is needed on top of it.
  `--older-than=` overrides the configured grace period (in days) for one
  run; `--asset=` scopes to a single id; `--dry-run` reports via
  `isPurgeable()` without calling `purge()`.
- `--orphans`: switches to physical-orphan mode (see below) instead of the
  DB-driven query. Deletion only ever happens with `--orphans --force`;
  `--dry-run` always wins if both are somehow passed together.

**Physical orphan detection** (`app/Services/Media/MediaOrphanScanner.php`)
is deliberately separate from purge, and from "a DB row whose file is
missing" (that's `media:generate-variants --missing-only` recovery
territory, and `media:audit`'s missing-master/missing-variant counts) — a
physical orphan is a file with **no matching row at all**. `MediaOrphanScanner`
scans `config('media.disks.public')` (the only disk this app's config
declares) across each `config('media.directories')` entry, builds a known-
locations set from every `MediaAsset` (including trashed — a grace-period
asset still legitimately owns its file) and every `MediaVariant`, and
reports files absent from that set that are also older than
`MEDIA_ORPHAN_GRACE_HOURS` (default 24h,
`config('media.lifecycle.orphan_grace_hours')`) — an in-flight upload from
moments ago is never flagged. Read-only by itself; `media:audit` only
reports its findings, `media:purge --orphans --force` is the only thing that
ever deletes what it finds, and that's always an explicit, human-triggered
operational decision — there is no automatic physical-orphan deletion
anywhere in this PR.

**`DeleteUserAccountAction`** (`app/Actions/Profile/DeleteUserAccountAction.php`)
is the one existing deletion flow this PR changes. `User` has no
`SoftDeletes` — account deletion is a real hard `$user->delete()`, and
`posts.user_id`/`comments.user_id` both `cascadeOnDelete()` at the DB level,
bypassing `Post`'s own `SoftDeletes` entirely: every post a deleted user
owned is hard-deleted outright, not soft-deleted, immediately making that
post's image (and the user's own avatar) truly unreferenced with no prior
cleanup hook anywhere.

The user delete and the media release both run inside one `DB::transaction()`:
the user row is re-queried with `lockForUpdate()` (never trusting the
caller's own possibly-stale `$user` instance), the avatar/post-image asset
ids are captured *after* that lock is held (via `$locked->posts()->withTrashed()`,
since a post the user had already soft-deleted themselves is about to be
hard-cascade-deleted too, and would never be captured otherwise), then
`$locked->delete()` runs, then `MediaLifecycleService::releaseUnreferenced()`
soft-deletes whatever in that batch is now unreferenced — all inside the same
transaction, with no filesystem/storage I/O anywhere in it. Either everything
commits together, or a failure at any point (including a release failure,
which no longer swallows its own exceptions the way it used to) rolls
everything back: the user row, its cascade-deleted posts/comments, and the
media soft-deletes all land back exactly where they started. Account deletion
never touches physical files either way — it only ever moves a `MediaAsset`
from active to soft-deleted; physical cleanup still waits for the normal
grace period via `media:purge`.

`lockForUpdate()` on the user row also closes a race the plain
capture-then-delete sequence had: inserting a post requires the same
`posts.user_id` foreign key to hold a reference lock on that exact user row
(both PostgreSQL and MariaDB/InnoDB enforce this for any FK-constrained
insert), so a concurrent "create post" transaction either completes and is
captured before the lock is acquired, or blocks until the account-deletion
transaction commits — at which point the user row it referenced no longer
exists and its own insert fails its foreign key constraint, rather than
silently creating a post whose image is never captured here.

`DeletePostAction`/`DeletePostInAdminAction` are untouched: both are
soft-delete-only (a post force-delete path doesn't exist anywhere in this
app), and a restorable soft-deleted post correctly keeps "owning" its image
per `MediaReferenceChecker`'s own `withTrashed()` check — there is nothing to
hook there. Avatar replacement (`UpdateUserProfileAction`) is also
untouched — its existing inline soft-delete-the-previous-asset behavior
already does the right thing.

There is deliberately no additional authorization check inside the action
itself: its one call site, `ProfileController::destroy()`, sits behind the
`auth` middleware and always passes `$request->user()` (re-confirmed via
`current_password` in `DeleteUserRequest`) — there is no route parameter or
other path by which a caller could target a different user's account, so
there is nothing for an in-action guard to actually defend against today.

**Scheduling**: `routes/console.php` registers
`Schedule::command('media:purge')->daily()->withoutOverlapping()` — the
first Laravel-scheduler entry in this repo (previously all periodic tasks
were external bash scripts under `infrastructure/`), made possible because
the staging/production cron already runs `php artisan schedule:run` every
minute, so no infra/deploy change was needed for it to take effect. The
scheduled default mode performs *real, destructive* deletion — rows and
files are actually removed — it is safe to run unattended because its own
eligibility gates (grace-expired, re-verified reference check, all under a
lock) are what make it safe, not any absence of destruction. Only that
default mode is scheduled — never `--orphans`, never `--force`. Physical-
orphan deletion stays a deliberate, human-triggered `--orphans --force`
operation, on purpose.

### Video files

A video upload leaves more files behind than a photo: its original on the
private disk (`media.disks.private`, `media/originals/…`), recorded in
`metadata.original` once processing moves the asset to its public master;
the master under `media/post-videos/`; its renditions and poster variants.
`media:sweep-videos` (`VideoMediaSweeper`, hourly, never overlapping)
settles them:

| What | When | What happens |
|---|---|---|
| A processed video's original | `media.lifecycle.video_original_retention_days` (7) after `metadata.processed_at` | the file is deleted; `metadata.original` gives way to `original_deleted_at` |
| A failed upload's files — original, any master and variants written before it failed | the same period after it last failed | under the processor's lock, which an administrator's retry takes too, and only while it is still Failed: the files and variant rows go; the row stays, `metadata.files_removed_at` set, since the draft post that holds it still points at it — and the audit counts no missing master for it |
| An upload still Processing a day after it arrived, or was last tried again (`media.lifecycle.video_stuck_after_hours`, `MediaAsset::scopeVideosProcessingSince`) | each run | its job was lost: it fails, unless the processor's own lock (`VideoAssetProcessor::lockFor`) shows a run working on it now, and its author is told (`FinalizePostMediaAction::failed`, once per asset). A worker down or a queue backed up for a few hours delays uploads; it does not fail them |
| An outcome its author was not told of — ready or failed, its notice unclaimed because it could not be written on the job's last attempt | within `VideoMediaSweeper::UNTOLD_WITHIN_HOURS` (48) of it, each run | the author is told, once per asset; a ready video's draft still waiting is published on the way. A notice that cannot be written again stays unclaimed for the next run |

A file that will not delete fails the run, as it fails `media:purge`.

An asset's `metadata` has several writers.
- **While the asset is Processing:** the processor and the import write
  their keys, before anything below can touch it.
- **Once it is settled:** these sweeps' markers and the author notices'
  claims change only their own keys, through `MediaAssetMetadata::change`.
  It reads the column under a lock on the row and writes it back in the same
  transaction. Two of them meeting on one asset take turns, and neither
  writes back a copy older than the other's key.

A marker never moves `updated_at`, which the sweeps read as the time an
upload failed.

The rest of the lifecycle knows about video files too:

- `MediaLifecycleService::purge()` deletes a video's kept original with its
  master and variants (`VideoOriginal`).
- `MediaOrphanScanner` also scans the private disk's originals, and counts a
  processed video's kept original as known.
- Media Diagnostics counts the videos on their way, the stuck ones among
  them, and lists the failed ones, each with a retry while one is of use
  ("Processing and failed uploads" below).

### Erasing everywhere

`MediaEraser` erases an asset's files for good, whatever still names it
(moderation-content-lifecycle.md, "Erasing everywhere"). `record()`, inside
the caller's transaction, writes every file of it into `media_erasures` — the
master, the variants, a video's original, each also where a moderator's hiding
would have it — and every fingerprint into `media_erasure_fingerprints`, and
leaves the asset deleted, with no variants and nothing said of whose it was or
what it was called.

`finish()` deletes the files once that is committed, under the asset's files
lock, and with them whatever the asset has got since: a variant whose job was
under way, or a picture that was just being moved. After it a variant job
writes nothing (`MediaVariantWriter`); an asset whose video is being made is
refused until it is done. `media:finish-erasures`, hourly, goes on with what
would not go.

The erasure's rows are kept for good: `ImageUploadStorer` and
`VideoUploadStorer`, the one way in for every upload, refuse a file whose
fingerprint is there. An upload's temporary file is deleted as soon as it is
stored, so its original, with where it was taken still in it, does not wait
for the daily clean-up.

## Media observability and admin diagnostics

**One audit implementation, reached three ways.** `MediaAuditService::run()`
(`app/Services/Media/MediaAuditService.php`) is the entire audit sweep —
the same chunked DB scan (`MediaReferenceChecker`/`MediaLifecycleService`),
physical-orphan scan (`MediaOrphanScanner`), and failed-job scan
(`FailedMediaJobReader`) `media:audit` already did before this section
existed. `media:audit` and `RunMediaAuditJob` call this method directly,
and every test that needs audit behavior calls it the same way; nothing
duplicates its classification logic anywhere else. The Filament diagnostics
page never calls it directly at all — it only ever dispatches
`RunMediaAuditJob` and reads the `MediaAuditRun`/`MediaAuditIssue` snapshot
that run persists, which is what keeps a page request cheap (see below). It
takes an optional `$onIssue` callback (called once per issue found, in
discovery order, never held in memory as one collection) and always returns
a `MediaAuditSummary` DTO with the aggregate counts — `media:audit` uses the
summary alone and discards issues via a no-op callback; `RunMediaAuditJob`
uses the callback to persist rows.

**Persisted snapshot, not a live view.** `media_audit_runs` and
`media_audit_issues` (migrations `2026_08_12_100000`/`_100001`) hold the
result of one `MediaAuditService::run()` call. Both tables use plain
`string` columns for their enum-shaped fields (`status`, `issue_type`,
`severity`) — never a native DB `ENUM` type, which isn't portable across
PostgreSQL/MariaDB/SQLite without driver-specific DDL — cast to
`MediaAuditRunStatus`/`MediaAuditIssueType`/`MediaAuditIssueSeverity` in
the Eloquent models instead, the same convention `media_assets`/
`media_variants` already use for `kind`/`status`/`visibility`/`name`.
`media_audit_issues.media_asset_id`/`media_variant_id` are deliberately
**unconstrained** (no foreign key): an issue row is a historical snapshot,
and the asset/variant it names may legitimately be purged (or, for a
variant, regenerated under a new row id) long after the issue was
recorded — a `nullOnDelete()`/`cascadeOnDelete()` constraint would either
silently rewrite or delete that history. `MediaAuditIssue::asset()`/
`variant()` are ordinary `belongsTo()` relations built on those same
unconstrained columns purely for convenience querying; they resolve to
`null` for an old issue whose target is gone, which is expected, not an
error.

**Issue types and severity** (`App\Enums\MediaAuditIssueType::severity()`)
is a fixed mapping, not a scoring engine:

| Issue type | Severity |
| --- | --- |
| `missing_master_file` | critical |
| `missing_variant_file` | warning |
| `active_unreferenced_asset` | warning |
| `physical_orphan_candidate` | warning |
| `failed_generation_job` | warning |
| `purgeable_asset` | info |

A soft-deleted asset still within its grace period produces **no** issue
row at all — it's a normal, expected lifecycle state (see "Media
lifecycle" above), only ever reflected in `media_audit_runs.soft_deleted_within_grace`.

**Health status** (`MediaHealthResolver::resolve(?MediaAuditRun $latestCompletedRun)`)
is three rules, in order, not a weighted score: no completed run yet →
`unknown`; `missing_masters > 0` → `critical`; any of
`missing_variant_files`/`active_unreferenced_assets`/`physical_orphan_candidates`/`failed_media_jobs`
nonzero → `warning`; otherwise `healthy` (a nonzero `purgeable_assets`
alone never prevents `healthy` — it's info-severity, a normal state, not a
problem). Pure function, takes the run rather than querying for it, so
every caller (the widget, the diagnostics page) resolves health from the
exact same rule set.

**`RunMediaAuditJob`** (`app/Jobs/RunMediaAuditJob.php`) is the only place
`MediaAuditService::run()`'s expensive sweep actually executes outside the
CLI — never inline on a Filament page request. `ShouldQueue`, no
constructor properties (every dispatch is identical — "audit everything,
right now" — so there's no Eloquent model to serialize and nothing that
can go stale between dispatch and execution). A single non-blocking
`Cache::store('database')` lock keyed `media-audit:full`
(`config('media.diagnostics.audit_lock.ttl_seconds')`, default 30
minutes) — the same pattern `MediaLifecycleService::purgeLock()` already
uses — means a second full audit dispatched while one is running fails
fast (`MediaAuditAlreadyRunningException`) instead of queueing up behind
it or running concurrently. Issues are buffered and flushed via raw
`MediaAuditIssue::insert()` in batches of 500, not one `create()` call
per row. A run that fails partway through is marked `status: failed` and
left in place — visible, not deleted — and the exception always
propagates (Laravel's own queue failure handling records it too); only a
**successful** completion prunes `media_audit_runs` down to
`config('media.diagnostics.audit_run_retention')` rows (default 30,
`media_audit_issues` cascades with its parent run), with no separate
scheduler for that pruning.

**`Admin → Media Diagnostics`** (`app/Filament/Pages/MediaDiagnosticsPage.php`,
gated by `Gate::allows('view-media-diagnostics')` →
`MediaDiagnosticsPolicy::view()` → `$user->isAdmin()`, the same
Gate/Policy pattern `ProjectSettingsPage`/`manage-project-settings`
already uses — admin-only, not moderator, since this page's repair
actions are real destructive-but-safe-by-construction operations) is
**not** a filesystem scan on page load. Every card comes from aggregate
SQL (`MediaAsset::withTrashed()->count()`/`sum('byte_size')`,
`MediaVariant::count()`/`sum('byte_size')` — labeled "Tracked storage
size," deliberately not "physical disk usage," since it's DB metadata,
not a `du`) or the latest persisted `MediaAuditRun`; the issues table
reads `media_audit_issues` scoped to the latest *completed* run, paginated
and filterable (`severity`, `issue_type`) and searchable
(`media_asset_id`, `path`) like any other Filament table. "Run full
audit" only dispatches `RunMediaAuditJob` (disabled while a recent
`Running` row exists — a UX hint, not the real safety net, which is the
job's own lock); "Refresh" just re-renders. The **asset inspector**
(`MediaAssetInspector::inspect()`, opened per-issue via a modal) is the
one place this page does live I/O: targeted `MediaStorage::exists()`
calls for the single asset being inspected — never a sweep — showing the
master's full metadata, every variant's existence, the actual referencing
`Post`/`User` rows, and lifecycle state (`purgeable_at`, computed as
`deleted_at + purge_grace_days`).

**Repair actions delegate, they don't reimplement**: "Regenerate missing
variants" and "Force regenerate variants" both dispatch the existing
`GenerateMediaVariantsJob` (extended with an optional `bool $force =
false` constructor parameter, defaulting to `false` so every pre-existing
`dispatch($id)` call site is unaffected) rather than calling
`MediaVariantGenerator` directly; force mode requires confirmation with
an explicit warning that the master is never touched, only generated
variants are replaced. "Release" calls
`MediaLifecycleService::releaseUnreferenced()` (re-checking the reference
state at click time, never trusting the audit snapshot's possibly-stale
"unreferenced" verdict). "Purge" calls `MediaLifecycleService::purge()`,
which re-verifies grace/references/lock itself — a stale "purgeable" row
in the table is not a bypass, `purge()` simply reports `NotEligible` and
deletes nothing if the asset no longer qualifies. There is deliberately
**no** one-click physical-orphan deletion anywhere in the admin UI —
`media:purge --orphans --force` stays CLI-only, unchanged.

**Failed media jobs** (`FailedMediaJobReader`) reads Laravel's own
`failed_jobs` table (via a minimal `App\Models\FailedJob` Eloquent model,
not a raw `DB::table()` call — this codebase's PHPStan rules restrict
direct query-builder/DB-facade access to a short, reviewed allowlist of
infrastructure classes), filtered in PHP to the two actual job classes
it counts (`GenerateMediaVariantsJob`, `RunMediaAuditJob`) —
never a generic queue browser. It never calls `unserialize()` on
`payload.data.command` (the job's literal serialized-object bytes):
`GenerateMediaVariantsJob::$mediaAssetId` is a public readonly `int`, so
PHP's `serialize()` format holds it as literal, regex-matchable text
(`s:12:"mediaAssetId";i:42;`) that a bounded, safe regex extracts without
ever reconstructing the object.

### Processing and failed uploads

Two blocks of Media Diagnostics say how uploads get from their author to the
pages that show them. Neither asks the queue anything: they read the uploads
themselves, so they say the same whatever carries the jobs. Queues, alerts
and who is told of them are not theirs.

**Processing** (`App\Livewire\Admin\MediaProcessing`, read again every half
minute while on screen) shows what `MediaProcessingQuery` counts, videos and
GIFs apart from pictures. `videos()` and `photos()` each return a
`MediaProcessingFigures`. The query asks no permission of its own and reads no
titles or reasons, so other screens and checks may read it too, every minute.

| Figure | Videos and GIFs | Pictures (posts', avatars, medals') |
|---|---|---|
| Waiting | Processing, not begun: no `metadata.processing_started_at`, which `VideoAssetProcessor` writes as a run begins. One given by a link waits while it is downloaded too | no copy yet, of those copies are always made of |
| Being made | Processing, begun | not told apart: it takes seconds |
| Stuck | Processing past `uploads.videos.processing_window_minutes`, the window past every retry; `media:sweep-videos` fails it a day on | no copy `PICTURE_STUCK_AFTER_MINUTES` after it came, and no failed job either; only those that came, or were tried again, in the last week |
| Ready in 24 h, and the last one | `metadata.processed_at` | its first copy, of those that came, or were tried again, in the last week; the last one whenever it was |
| Failed in 24 h, and the last one | status Failed, by `MediaFailureCause`; not one its author has deleted since | a failed `GenerateMediaVariantsJob` and no copy since (`FailedCopiesQuery`): the copies may have been made some other way, and the failed job stays |
| Usual time | the median of the last 50 made ready, from upload to ready | the same, to the last of the copies made in one go: those of a kind added later say nothing of it |

A video failed for one of three causes, told apart by what to do about them:

- **Refused** — the file breaks the upload rules (`metadata.refused_at`, set
  where a `VideoIngestException` says it `refusesTheFile()`): another file is
  needed. One ffprobe or ffmpeg could not read is not this: the tool may be
  what is broken.
- **Download** — given by a link and never brought from it.
- **Processing** — everything else: this host's to look at.

**Failed videos and photos** (`App\Livewire\Admin\FailedUploads`) lists them
from `FailedUploadsQuery`: the last 30 days, the newest first, each with its
reason, the post or plan it is for, the page it was taken from, and Retry — or
why trying again is no use. A picture that failed is still shown on the site,
as it came. An audit that failed to run is listed among them.

`RetryFailedUploadAction` is the one way to try again:

- A video goes back to Processing and through `VideoProcessingQueue`, from its
  link if it never came, from its original otherwise. Once ready its post is
  published or sent to moderation as any is. Its author, told once that it
  failed, hears next that it is ready, and nothing if it fails again.
- It is refused for a file the rules refuse; for one whose files were cleared
  (`metadata.files_removed_at`); when no draft post or unfinished plan waits
  for it; when its author may not post now, since it would stay a draft; and
  when its author has the same file or link in another post made since, as the
  notice of the failure asked them to, or tried again since — a second one
  would be published in their name.
- An upload's wait counts from `metadata.retried_at` once it was tried again,
  not from when it first came (`MediaAsset::waitingSince()`), so neither the
  figures nor `media:sweep-videos` take it for a lost one.
- A picture gets a **fresh** `GenerateMediaVariantsJob` by asset id, rather
  than Laravel's generic `queue:retry` replaying the original (possibly stale)
  payload, and its failed jobs are deleted: if the fresh one fails, that is
  what is listed.

**`MediaHealthWidget`** (`app/Filament/Widgets/MediaHealthWidget.php`,
added to the main `Dashboard`'s existing header-widgets row alongside the
moderation stats — the moderation dashboard itself gains exactly one
small widget, not a media console) shows only status, last-audit time,
missing masters/variants, purgeable count, and failed-job count, reading
the same latest-completed `MediaAuditRun` the diagnostics page uses — no
separate computation, no filesystem access. Its own stat card links to
`Admin → Media Diagnostics` for everything else.

**Explicitly out of scope for this section**: SSRF/DNS/redirect
hardening (PR-08, unrelated layer), a rewritten URL downloader, Sentry/
Datadog/Nightwatch, Horizon, Redis, S3/CDN migration, AVIF, smart crop,
face detection, a generic Laravel queue dashboard, a generic server
dashboard, backup/deploy monitoring, automatic missing-master recovery,
automatic self-healing, and automatic orphan deletion — every repair
action here is human-triggered, one asset (or one CLI invocation) at a
time.

## What this schema/storage work does not do

Focal points/AI cropping, a crop UI, AVIF or other format negotiation,
`<picture>` markup, an actual S3/CDN deployment, imgproxy, temporary signed
URLs, legacy data backfill beyond the CLI command above, video/GIF variants,
a general third-party media library/schema redesign, an outbox/durable
event bus/workflow engine or any queue-infrastructure migration (Horizon,
automatic repair of a missing master, a corruption/integrity scanner,
storage tiering, backup integration, retention UI, polymorphic attachments).
New `MediaAsset` rows are still created synchronously
as `ready` the moment a file is stored — there is no processing pipeline for anything to
be `processing` or `failed` in normal operation (those statuses exist for
later use); variant *generation* is what's now asynchronous (queued) or
synchronous-by-design (seeders, the CLI command), not asset creation itself.

The media domain schema change (PR-02) was destructive with no production
data to protect (staging only); existing staging posts/avatars and their
uploaded files were not migrated forward, and staging was reset after that
PR landed.

## Roadmap

- **PR-04** (done) — Image ingest/normalization: the `ImageIngestor` pipeline
  described above. Format detection from actual bytes, byte/dimension/pixel
  limits, full decode validation, EXIF orientation correction, re-encode,
  metadata stripping — for post uploads, avatar uploads, and URL-imported
  images alike. No variants, no resizing of already-valid images, no format
  conversion.
- **PR-05** (done) — Responsive variants: generating the five fixed
  `MediaVariant` rows described above and switching post-image/avatar
  rendering to `srcset`/`sizes`/real `width`/`height`. No Open Graph, no
  format negotiation, no crop UI.
- **PR-06** (done) — Open Graph variant: the `open_graph` `MediaVariant`
  (exact `1200x630`, cover crop, JPEG-normalized), SEO fallback chain
  (`open_graph -> post_detail_1920 -> master -> static placeholder`), and
  background-generation reliability hardening (structured failure logging at
  both the job and generator layers, `--variant=`/missing-file recovery on
  the CLI). No outbox, no queue-infrastructure migration, no admin
  diagnostics — see "Open Graph media variant" and "Reliability" above.
- **PR-07** (done) — Asset lifecycle: `MediaLifecycleService` owns every
  purge decision/action, a grace period before any physical delete
  (`MEDIA_PURGE_GRACE_DAYS`, default 7 days), reference checking against the
  two real FK usages that exist (`posts.image_asset_id`,
  `users.avatar_asset_id`), idempotent/retry-safe purge with a per-asset
  lock, `media:audit` (read-only report) and `media:purge` (safe by default,
  explicit `--orphans --force` for physical-orphan deletion). See "Media
  lifecycle" above. No integrity/checksum scanner, no automatic repair of a
  missing master, no admin dashboard — see PR-09.
- **PR-08** (done) — URL import security hardening: DNS pinning/rebinding
  protection (connection pinned via `CURLOPT_RESOLVE` to the exact IP
  `UrlImportValidator` resolved and validated for that hop), per-hop
  redirect re-validation with RFC 3986 relative-URL resolution, a
  centralized binary-CIDR `PublicIpClassifier`, scheme/userinfo/port/
  ambiguous-numeric-host rejection, and a three-layer streaming byte cap.
  See `docs/import/url-import.md`'s "Security Architecture" section for the
  full design and threat model.
- **PR-09** (done) — Media pipeline observability/admin diagnostics:
  `MediaAuditService` extracted as the single audit implementation shared by
  `media:audit`, `RunMediaAuditJob`, and `Admin → Media Diagnostics`;
  persisted `media_audit_runs`/`media_audit_issues` snapshots; a centralized
  health status; a paginated/filterable issues table and asset inspector; a
  small `MediaHealthWidget` on the main Dashboard; repair actions
  (regenerate/force-regenerate/release/purge) that all delegate to the
  existing lifecycle/variant-generation services; safe (never-unserialize)
  failed-media-job surfacing. See "Media observability and admin
  diagnostics" above. No integrity/checksum scanner, no automatic repair of
  a missing master, no automatic orphan deletion, no generic queue
  dashboard.

## Moderation content lifecycle (PR-G)

Hide and Finalize never release media: the asset stays referenced and
active with its physical files in place. Only the physical purge of a
finalized (or author-retention-expired) post releases the reference via
`releaseUnreferenced()` — shared assets stay active, a final reference
soft-deletes, and physical files still wait for `media:purge` after
`MEDIA_PURGE_GRACE_DAYS`. See
[moderation-content-lifecycle.md](moderation-content-lifecycle.md).
