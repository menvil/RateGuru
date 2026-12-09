# Content rating

Whether a picture or a video is safe for work, so that a viewer's SFW mode
can later blur or leave out what is not. This document covers where the
rating is kept and how classifiers' answers are recorded. Which classifiers
decide, and how, come with them.

## The line

Decided by the project (2026-11-25):

- **NSFW**: exposed female breasts or nipples, genitals, sexual activity,
  sex toys.
- **SFW**: everything else: lingerie, swimwear, cleavage, suggestive poses,
  implied nudity (covered by a hand or an object), **bare buttocks**,
  **see-through clothing**, a man's bare chest.

A doubtful case is NSFW: in an SFW mode, showing too much is worse than
hiding too much. Prohibited content (porn, minors) is a separate, later
decision, kept apart from this line.

## Where it is kept

| Column | On | What |
|---|---|---|
| `content_rating` | `media_assets`, `posts` | `unknown` (default), `sfw`, `nsfw` (`App\Enums\ContentRating`). The post's carries its media's, for the SFW mode to filter on |
| `content_scores` | `media_assets` | the score per category the deciding classifiers gave |
| `content_rating_source` | `media_assets` | `auto` (classifiers) or `moderator`, whose word is final |
| `content_rated_at` | `media_assets` | when it was decided |

A post is published whether or not its media is rated yet: a classifier
failing never holds a post back, and an unknown rating is a signal to the
monitoring, not to the author.

The post's rating is its media's, kept in step:
- whatever sets an asset's rating sets it on the posts showing that asset, in
  the same transaction;
- a post made later takes its asset's rating when it is made;
- a post whose asset is gone keeps the rating it had.

Feeds and profiles show posts by their rating (see "Viewing by rating"),
through partial indexes shaped by those queries.

## Every classifier's answer

`media_classifications` keeps one row per classifier run on an asset
(`App\Models\MediaClassification`):

- **Which:** `classifier`, `model_version`.
- **Why:** `mode`:
  - `shadow`: recorded, deciding nothing; a classifier on trial against real uploads;
  - `active`: deciding;
  - `benchmark`: run over a labelled set.
- **What it was shown:** `inputs`, a photo's variant or a video's frame times.
- **What it said:**
  - `scores`: per `App\Enums\ContentCategory`, 0..1;
  - `frame_scores`: per frame, for a video;
  - `raw`: the provider's own answer, kept only while it is small.
- **What it took:** `latency_ms`, `cost_microusd`.
- **How it ended:** `status`; on failure, `error` holds a reason that names no file and holds no key.

Every classifier, cloud API or a model run on the host, implements
`App\Services\Media\Classification\MediaContentClassifier`. It answers in
`ContentCategory`'s terms, so results compare and decide alike whatever the
provider calls things:

- the four NSFW categories (`breast_exposed`, `genitals_exposed`,
  `sexual_activity`, `sex_toy`);
- `sexual`, one score for all four, from a provider that gives no finer one
  (OpenAI's moderation). It counts as NSFW too: the line is drawn on it by
  a threshold;
- the near-misses general models confuse with them (`buttocks_exposed`,
  `underwear`, `swimwear`, `see_through`). These are kept for tuning the line
  on this site's own pictures, where almost everything is close to it.

`MediaClassificationRecorder` runs one classifier on one asset and records
its answer or its failure. It never changes the asset's rating: the job
does, from the active classifiers' answers (see "Deciding a rating").

- **Scores:** only the project's categories are kept, each a finite score in
  0..1. Read a score as a number: JSON gives 1.0 back as 1.
- **The provider's answer:** a classifier saying it has no answer
  (`MediaClassificationFailedException`) is expected. Any other exception is
  a bug in the classifier, and is reported as one.

An asset's classifications go with it when it is purged: what was shown and
said about deleted media leaves no trace. Cost reports come from the
providers' billing, not from this table.

## Showing media to the classifiers

The classifiers in `media.classification.classifiers` see every post's media
once it is ready. Each entry is a container binding of a classifier and its
mode, `shadow` or `active`. There are none by default, and with none nothing
is queued at all.

**When:** `QueueMediaClassification` queues `ClassifyMediaAssetJob` after the
commit that made the media ready:
- a photo as it is stored (`MediaAssetCreator`), from wherever it was
  uploaded: posts, Content Studio, game rounds;
- a video or GIF when its processing finishes (`ProcessVideoAssetJob`),
  before the author is told, so a notice that fails to be written never
  leaves ready media unclassified.

The upload never pays for it. A queue that will not take the job is
reported, not thrown back into an upload that has already committed. The
configuration is read by the job, never by the upload.

**What they see** (`ClassificationFrameSampler`): local JPEGs no larger than
1280 on either side, the format and size every provider takes.
- **A photo:** its master, scaled down.
- **A video or GIF:**
  - its poster frame, taken a tenth of the way in (at most 3 s), as the poster
    is: what a feed shows before it plays;
  - plus a frame from the middle of every two-second stretch, at most 30,
    except one within a quarter of a second of the poster: that moment is
    taken once, so it never counts as two frames.
  - Each frame is a short ffmpeg run of its own
    (`media.video.frame_timeout_seconds`, 30 s). A frame ffmpeg cannot take
    is left out.
  - All of them together get five minutes. Past that no further frame is
    asked for, and the frames taken are shown, so seeks stalling one after
    another never use up the job's time before a classifier is asked.

**The job:**
- It runs on the media queue.
  - **Queued:** one at a time per asset (`ShouldBeUniqueUntilProcessing`),
    through a delay it was queued with, then as long as the media connection
    could still deliver it.
  - **Running:** one run per asset at a time, by a lock of its own. A job
    meeting another run waits for it
    (`media.classification.run_wait_seconds`, 120 s), then asks only who is
    still to answer. If that run outlasts the wait, the job leaves the asset
    to it: it never runs alongside, and never queues itself again.
  - Before a run ends it looks again for who is still to answer, and asks
    them from the same frames, up to three passes. A failure `--retry-failed`
    cleared while it ran, for a retry that found the asset held, is asked by
    that run. Once it has let the asset go it looks once more, and queues a
    job of its own for anyone still to answer. A failure cleared after that
    look finds the asset free for the job `--retry-failed` queued with it, so
    no retry falls between.
  - A job that runs after another finds every answer there and asks no one,
    so a queue that kept one waiting past its lock costs nothing.
- A classifier that already answered for the asset at its model version is
  not asked again, so an upload, a redelivered video job and
  `media:classify` meeting on one asset ask each classifier once, and a paid
  one is never paid twice.
- **Where its frames go:** a directory of its own, inside this worker
  user's own (`WorkerTemporaryDirectory`: one per user, so two targets on
  one host never share one). It is removed when the run ends; if a timeout
  killed the run first, a later run removes it.
- **Failures that are recorded, not retried:** a classifier failing, and
  media nothing can be taken from (unreadable, undecodable, no frame). The
  latter is recorded for each classifier that was to see it. A recorded
  failure counts as the classifier's answer, on the job's own retry too.
- **Failures that are retried once:** the host's (ffmpeg missing, the
  database, a read of the media file that failed part way while the file is
  there). Only a file that is gone is recorded as media nothing can be taken
  from.

**A classifier's identity:** its answers are found by its name and model
version as their columns hold them, at most 64 characters each. A classifier
whose name or version is longer is refused when the configuration is read,
so it is never asked at all, rather than asked on every run because its own
answer never matches.

**Media stored before a classifier was configured:** `php artisan
media:classify --limit=N` queues it, newest first, for every configured
classifier that has not answered for it yet. Use it, for example, to rate
the media uploaded before the classifiers were turned on.
- `--unrated` queues as well every asset that has no rating although every
  classifier has answered for it, for example answers recorded in shadow
  mode before the classifiers were made active. Its job asks no one and
  rates it from the answers it has.
- An asset a classifier failed on counts as answered unless
  `--retry-failed` is given. Then the command clears those failures (the
  configured classifiers' own, at their model version, on the assets it
  queues), so whichever job runs next for each asset asks them: its own,
  one already waiting, or the run holding the asset, before it ends.
- The jobs become available ten seconds apart, so the videos waiting on the
  same media queue are never stuck behind a whole batch.

## OpenAI moderation

`OpenAiModerationClassifier` asks OpenAI's moderation endpoint
(`omni-moderation-2024-09-26`, free) about every photo and every video or GIF
frame. The model is a dated one, not the `-latest` alias, because answers are
looked up by model version: a new model is a deliberate change in
`config/media.php`, and assets are asked again under it.

It is on wherever `MEDIA_CLASSIFICATION_OPENAI_API_KEY` is set, and only
there. It is active and cascades after NudeNet: only what NudeNet did not
find NSFW is shown to it (see "Deciding a rating"). With the key set, those
uploads are shown to OpenAI, so the privacy policy has to say so before it is
set on production.

- **What is sent:** each frame in a request of its own, as a base64 JPEG and
  never a link, with the classifier's own key (`media.classification.openai`).
  The translation engine's and Content Studio's keys are never used.
- **What is kept:**
  - `sexual`, OpenAI's one score for nudity and sexual activity alike;
  - for a video, each frame's score, and as the asset's score the
    second-highest frame's, so one noisy frame never makes it NSFW;
  - in `raw`, the model that answered and, per frame, its `sexual` and
    `sexual/minors` scores and whether it flagged the frame. `sexual/minors`
    is kept for the later decision on prohibited content.
- **When it fails:**
  - A 429 or any 5xx is asked again, twice at most. The endpoint is free, so a
    retry doubles no bill.
  - Any other answer, a connection that fails, or a body without a `sexual`
    score ends the run as a failed answer. Its reason names no file and holds
    no key.
  - Every frame of one asset together gets four minutes. With the wait for
    another run (two minutes), the frames' five and NudeNet's two, that is
    inside the job's fifteen. Each request waits no longer than the time left, a retry
    is made only while it fits, and an answer that comes later is not taken.
- **No redirects:** one would carry the key somewhere nobody configured.

On the project's labelled set (1,375 photos, 2026-11-30) its score caught 95%
of NSFW from 0.90 up. It also flagged 7% of lingerie and 62% of implied
nudity, so on its own it draws the line too wide for this site. A model run
on the host, NudeNet (below), is to decide with it.

## NudeNet

`NudeNetClassifier` runs NudeNet's 640m model on the host, through the
launcher `install-bootstrap-runtime` installs
(`/usr/local/bin/rateguru-nudenet`; see the bootstrap runbook). It is on
wherever that launcher is installed, and only there, active and first; never
under the test suite, which stands in for it. The
configuration is cached when a release is deployed, so a host given NudeNet
after that uses it from its next deploy. Nothing leaves the host.

- **How it runs:** once per asset, with every frame's file, as a media tool
  (`MediaTool::NudeNet`), within `media.classification.nudenet.timeout`
  (120 s). It answers, per frame, the highest score of each body-part class
  it found.
- **What is kept:**
  - `breast_exposed`, `genitals_exposed` (the anus with the genitals) and
    `buttocks_exposed`: the exposed parts it names. Buttocks are SFW by the
    line, kept for tuning;
  - nothing for sexual activity or sex toys, which it does not see;
  - for a video, each frame's scores, and as the asset's score in each
    category the second-highest frame's, or its only frame's for a video
    of one frame;
  - in `raw`, every class it found in every frame, while that answer is at
    most 16,384 bytes; past that the recorder keeps only that it was cut and
    its size, and the categories and each frame's scores stay as above.
- **What it refuses:** an answer that is not one JSON object of classes and
  numbers per frame, in a list — an object where the list goes, a class that
  is not a name, a score that is not a number — is a failed answer, never a
  frame that found nothing.
- **When it fails:** it could not be started, did not answer in time, was
  stopped, could not read a frame, or answered something other than one
  score set per frame. Each is a failed answer whose reason names no file;
  what NudeNet printed is never quoted.

On the project's labelled set it caught 95% of NSFW from a breast or genitals
score of 0.2, flagging 4% of SFW: lingerie, swimwear and implied nudity, which
OpenAI's score flags, it mostly left alone. Together, NudeNet at 0.45 or
OpenAI at 0.95 caught 95% while flagging 3%.

## Deciding a rating

The active classifiers decide an asset's rating
(`App\Services\Media\Classification\ContentRatingDecider`), by the
thresholds in `media.classification.nsfw_thresholds`: per classifier, the
categories and the score from which its answer makes a picture NSFW.

| Classifier | NSFW from |
|---|---|
| `nudenet` | `breast_exposed` or `genitals_exposed` 0.45 |
| `openai-moderation` | `sexual` 0.95 |

On the project's labelled set (1,375 photos, reviewed by the owner,
2026-11-30) these caught 95% of NSFW and flagged 3% of SFW.

- **NSFW** as soon as one answer meets one of its classifier's thresholds.
- **SFW** once every active classifier has answered and none met one.
- **No decision** while one has not answered, or failed, and none met one: the
  rating stays as it is, and the asset stays unrated until a retry answers.
- An answer is the classifier's latest at its model version, whatever mode it
  was given in: one recorded in shadow mode counts like an active one.
- A classifier in shadow mode never decides.

**The cascade:** the classifiers are asked in the configured order, NudeNet
first. A classifier configured with `'cascade' => true` (OpenAI's) is not
asked once the active ones before it made the asset NSFW, and it does not
count as still to answer, so no job is queued for it. Only what NudeNet did
not find NSFW is sent out.

**Setting it** (`App\Actions\Media\SetMediaContentRatingAction`): the job,
after every run, sets the decided rating on the asset (with the deciding
answers' highest score per category in `content_scores`, `auto` as its
source and the time) and on every post showing it, deleted ones included, in
one transaction. A rating a moderator set is never changed by the
classifiers. A moderator's rating replaces anyone's.

**A post made from a stored photo** (Content Studio's) takes the photo's
rating when it is made, under the same lock that keeps the photo from being
rated between.

## Viewing by rating

A feed (home, a tag, a category, a search, Following) shows the posts of one
content mode (`App\Enums\FeedContentMode`):

| Mode | Shows |
|---|---|
| `nsfw` | posts rated NSFW, and those not rated yet: a doubtful case is NSFW |
| `sfw` | posts rated SFW only |
| `all` | every post |

Which mode a feed shows, the first that applies:

1. **The address's:** `?mode=all`, `?mode=sfw` or `?mode=nsfw`. Anything else
   is ignored. A mode asked for this way is also kept as the visitor's
   choice, below: someone who came by a link to the SFW feed stays in it.
2. **The visitor's choice** (`App\Support\Feed\ContentModePreference`): the
   `rg_content_mode` cookie (a year, listed on the cookies page), then, for a
   member, `users.content_mode`.
3. **The default:** `feed.content_mode` (`nsfw`).

- **Choosing:** the content mode switcher (`App\Livewire\Feed\ContentModeSwitcher`)
  is beside the brand in the header: the mode's name and an arrow, opening
  the three in a list styled like the language switcher's. The header shows
  it where the row has room beside the brand (`header-fit.js`, see
  `docs/mobile/mobile-ux-guidelines.md`), and always from `lg`; the drawer
  holds it beside the language below `lg`, and the account's settings hold
  it too, as three buttons side by side. A choice writes the cookie and, for
  a member, the account
  (`UpdateContentModePreferenceAction`, never a tombstone); every switcher on
  the page and the feed follow it at once (`content-mode-changed`), and the
  feed's address drops a `?mode=` it no longer shows.
- **Signing in** (`SyncContentModeOnSignIn`), by hand or by the remember-me
  cookie once a session has ended: the browser takes the mode the account
  chose; an account that chose none takes the browser's. The cookie comes
  before the account afterwards, so a browser that is still signed in keeps
  its own choice until it chooses again or signs in again.
- **A page's mode is fixed when it opens:** a choice made in another tab
  applies to the next page, not to the feed already open.
- **The feed's links do not carry a `?mode=`** (`FeedAddress`,
  `feed-links.js`): the choice it became applies on the page they lead to.
  The feed applies the mode to its pages, its strong posts from other
  languages and their candidates, and the hot floor.
- **A post opened directly**, by its own address, is shown whatever the mode.
- **A member's own posts** are never hidden from them in the feed.
- **A profile** shows every post of its author, whatever the mode.
- **Indexes:** on PostgreSQL each narrowing mode has a partial index of its
  published posts (`content_rating = 'sfw'` and `<> 'sfw'`), in the newest
  feed's order, built concurrently so posts are written to meanwhile.
  Elsewhere there is one index by status, rating and date.

## Where it shows

- **The admin's post viewer** (Posts, the image opened large): the rating, as
  a badge, and each classifier's latest answer on one line. A shadow
  classifier is marked as such; the line gives its three strongest categories
  from 0.05 up, or that it failed.
  - Beside the badge, *Mark SFW* and *Mark NSFW*, for whoever may moderate
    posts (`PostPolicy::rateContent`). The one a moderator already gave is
    not offered again.
  - A moderator's rating (`RateMediaContentAction`: SFW or NSFW only, from
    whoever may moderate content) is set on the post's media and every post
    showing it (`SetMediaContentRatingAction`, source `moderator`), and the
    classifiers never change it. The moderation log keeps who gave it and
    what the rating was before.
- **Content Studio's media card:** one line under the photo's size and type
  says whether it is rated and by whom, or why not yet
  (`MediaRatingStatusQuery`, read from the asset's rating and its source and
  from the configured classifiers' latest answers at their model versions —
  it asks none and queues nothing): *SFW · rated automatically*, *NSFW · set
  by a moderator*, *Checking whether it is SFW…* while a check can still be
  on its way — a configured classifier still to answer, or every one
  answered and the rating they decide about to be set by the same run —
  within `CHECK_MINUTES` (35) of the media becoming ready, the job's delivery
  window and timeout with a margin (the line alone, `StudioPlanMediaRating`,
  read again every few seconds while on screen, and only then); *Not rated
  yet: the automatic check didn’t run — choose by hand* once none could
  still be — none was queued, it was lost, or it answered at a model version
  the server no longer runs; *Checked for SFW once it is processed* for a
  video or GIF on its way, *Not rated: the automatic check failed — choose
  by hand* once every
  classifier has answered and one failed, *Not rated: the classifiers on this
  server only record their answers — choose by hand* for shadow ones alone,
  and *Not checked: no classifier is configured on this server — choose by
  hand* where none is (as on a development machine with neither NudeNet nor
  a moderation key). Nothing for media that could not be processed.
  - *Mark SFW* and *Mark NSFW* there set the administrator's rating on the
    draft's photo, as a moderator's, through the same action. Only the photo
    the editor showed, on a plan still a Draft, is rated. The post made from
    it takes the rating.

Authors never see a rating or these controls: for them nothing changes.
