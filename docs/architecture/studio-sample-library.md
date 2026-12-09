# Content Studio sample library

Content Studio's generation writes titles, descriptions, comments and replies by imitating real samples of how
people on the site's kind of forum write. The sample library is where those samples live. An administrator
collects them — any time, from any source — and the site keeps them:

**upload → the model reads and labels → the administrator reviews → Save or Discard.**

Nothing reaches the library before Save. The generation picks samples from it by kind, language and labels
(`StudioSamplesQuery`, below).

There is no stop-list and no filtering on the administrator's behalf: the model drops only what is not a person's
writing — usernames, links, metadata, navigation, ads, bot and moderator notices, deleted placeholders — and the
administrator decides the rest.

## The screen

Content Studio → **Sample library** (`App\Filament\Pages\StudioSampleLibrary`, `/admin/studio-samples`), between
the Action queue and Personas; an active administrator's (`manage-studio-plans`). The design is the Admin v2
contract's “Sample library” section (`docs/design/admin/design-contract.md`).

1. **Add samples**, in the top bar, opens a drawer: a drop zone taking several files at once and a textarea “Or
   paste text”. **Read** creates one import a file, and one for the pasted text, and queues it.
2. The page lists the imports with their state — Queued, Reading, Ready to review, Saved, Discarded, Failed, or
   Stalled for one nothing has moved on for too long — and reads itself again every five seconds while one is being
   read. Any import not saved yet can be discarded; one still being read stops there.
3. **Review** opens a ready import's samples in a drawer: each with its kind, text, language and labels, and a box —
   all ticked, but those whose text the library already has, marked “Already in the library”. **Save** keeps the
   ticked ones; **Discard** drops the whole import. Both are asked first.
4. The library itself: searched over the text; Kind, Language and Intent filters; 25 a page, newest first; **Remove
   from library** (with Undo) and, among the removed, **Restore**.
5. The header counts the samples in the library, their languages and the imports waiting for review; a
   **Statistics** card shows, for the current filters and kind by kind, the share of each label on each axis, the
   median and 90th-percentile words of a sample, and the share with an emoji — of the samples the table shows, its
   search and its Show (in the library, or removed) included. Being a read of the whole library, it is kept for a
   minute for the same filters (`StudioSamplesQuery::cachedStatsByKind()`,
   `StudioSampleLibraryCache`) — not read again on every one of the page's requests and polls — and read afresh the
   moment a Save, a removal or a restore changes the library.

## Reading a file — always by the model

There is no code of any site's own. Reddit's JSON, any other JSON, HTML, a CSV with any columns, text, Markdown and
screenshots all go to the model as they are. The code only:

- tells a file's format by its extension — `.json`; `.html`, `.htm`; `.csv`; `.txt`; `.md`, `.markdown`; `.jpg`,
  `.jpeg`, `.png`, `.webp` — and a screenshot's by its own bytes too (`StudioSampleFile`); reads text as UTF-16 when
  it starts with a UTF-16 byte-order mark, as UTF-8 otherwise, or Windows-1252 when it is not valid UTF-8 — without
  a byte-order mark, and without NUL, which no text needs and no database column takes;
- refuses a file of another kind, an empty one, or one over `max_file_bytes`, by the drop zone, storing nothing;
- stores the file on the private `local` disk (`storage/app/private/studio-samples/<uuid>.<ext>`,
  `StudioSampleFileStore`) for the jobs to read, and deletes it the moment its import is read, saved, discarded or
  fails; pasted text is stored the same way, as a `.txt`. Those deletions follow the commit that lets go of the file,
  so a worker that dies in between — or a disk that refuses, which is logged as
  `studio.sample_import.file_not_deleted` — leaves a file no import points at: `studio:prune-sample-files`, hourly,
  deletes every file of the directory no import points at once it is an hour old;
- cuts the file into **pieces** (`StudioSamplePieces`). What limits one request is what the model writes back —
  some 60 to 75 tokens a sample, against a 16,000-token ceiling and a 70-second timeout, so 100 to 200 samples — not
  what it reads. A piece is therefore sized by how much writing its format holds for its bytes:
  - **JSON**, mostly keys and metadata around a little writing, at most `piece_bytes` (120 KB): a list between its
    items, each item whole and written compactly — an item larger than a piece cut by the lines of its indented
    form; any other JSON (an object, or anything that does not decode) by lines, an object written indented one
    space a level so its nesting shows at little cost — at most 32, written from its compact form in one pass, so
    a deeply nested file is never blown up many times over as PHP's own pretty print would;
  - **text, CSV, Markdown, pasted text and HTML**, nearly all writing, at most `text_piece_bytes` (12 KB), by lines —
    HTML with its `<script>` and `<style>` blocks taken out first (found by plain string search in one pass, so a
    script of any size goes whole, and one never closed takes the rest of the page with it) and its whitespace
    collapsed;
  - a line longer than a piece is cut after its last space, `>` or comma in the piece's second half, never inside a
    character;
  - a screenshot is one piece, sent as an `input_image` data URL.

  A regular expression that gives up on a file's text (pcre's limits) refuses the file as unreadable; nothing is
  sent cut wrongly.

The same file and the same size always give the same pieces; the import keeps the size it was cut with
(`piece_bytes` on the import), so each job cuts the stored file again and reads its own part.

## Parts and jobs

An import's file is read a **part** at a time, one after another. A part is a piece (`3`), or — for a piece the
model could not read whole — a half of one (`3.0`, `3.1`), a half of that (`3.1.0`), at most three halvings deep:
eight parts of one piece. Parts are read in the file's order (`StudioSamplePieces::nextPart()`): a piece's first
half, its second, then the next piece.

`RequestStudioSampleImportAction` stores the file, writes the import — Queued, with `pieces_total`, the
`piece_bytes` it was cut with, `current_part` `0` and a new `attempt_id` — and dispatches, after the commit, one
`ReadStudioSampleImportPieceJob` for that first part. Each part kept queues the next, so an import has **one job on
the queue at a time**: the application's one `default` worker goes on with whatever else waits between them —
Content Studio's actions among it — however large the file, or however many files were added at once.

Each job (`$tries = 1`, `$timeout = 80`, `failOnTimeout`; the provider's 70 s timeout and 5 s connect inside it,
inside the Redis queue's 90 s `retry_after`) carries only the import's id, its attempt id and the part's name, and:

1. claims its part (`StartStudioSampleImportPieceAction`): the first claimed turns Queued into Reading, and a part
   goes on only while the import is Reading under that attempt id with that part its `current_part` — a job of an
   import failed, discarded or gone, or of a part read already (a job delivered twice), sends nothing
   (`studio.sample_import.piece_skipped`). Every claim is progress: it touches the import's `updated_at`, so a part
   that waited long on the queue is not taken for stalled while it is read;
2. checks that reading is still configured, reads the stored file, cuts it with the import's `piece_bytes`, takes
   its part, and sends it — no transaction is open while it waits;
3. keeps what came back (`CompleteStudioSampleImportPieceAction`): on the locked import, still Reading at that
   part, its samples are inserted as **pending**, a reply linked to the sample it answers when the model found both
   in the part — the sample answered written first, whatever order the model listed them in, so every link is
   written with its reply and nothing is updated afterwards — `found_count` grows by the samples, `current_part` moves to the next part and `pieces_done` counts
   the pieces finished; the next part's job is queued after the commit. After the last part the import turns
   **Ready to review** (`review`) and the file is deleted after the commit.

An answer **cut short** (`incomplete`: the output ceiling reached) or **too slow** (the provider's timeout) means the
part holds more writing than one answer can: it is read in halves instead
(`SplitStudioSampleImportPieceAction`) — `current_part` becomes its first half, whose job is queued, the tokens the
call spent added to the import's. A part halved three times already, or one that cannot be halved — a screenshot,
a few bytes — fails the import as **too dense** (`part_too_dense`): “split the file into smaller files”.

Any other failure — a provider error, a missing file, a job that died — marks the whole import **Failed** with an
error code (`FailStudioSampleImportAction`): what its other parts gave is deleted, and so is the file. The
administrator uploads the file again; nothing is retried by itself.

An import still Queued or Reading with nothing moving — since it was asked for, since its first part was claimed,
or since its last part was read — for `stale_after_seconds` (default 300) is **stale**
(`StudioSampleImport::isStale()`, as `StudioPlanDiscussionGeneration`'s): the page shows it as Stalled and stops
reading itself again for it. Measured from the latest progress, a large import whose next part waits behind a long
queue is stale only while it waits; its next part read, it moves on.

An import may be **discarded** at any time before it is saved — one still waiting or being read included, a file
added by mistake, or one far larger than meant: its next part claims nothing, a part being read when it was
discarded keeps nothing, and a failure after it changes nothing.

The tokens of a part read after its import failed or was discarded are spent all the same, but they are kept only
in that part's log line (`studio.sample_import.piece_skipped`, with the call's model, request id and tokens), never
on the import, whose figures stop where it was failed or discarded.

## The provider

`OpenAiStudioSampleReader` (interface `StudioSampleReader`, bound in `AppServiceProvider`) follows the
generation's requests (`StudioResponsesApi`): one ordinary request to the Responses API with the same key, base URL
and on/off switch as the generation, and the model of `content_studio.image_analysis.*`, and its own settings,
`content_studio.sample_library.*`:

| Setting | Default | |
|---|---|---|
| `connect_timeout` | 5 | seconds |
| `timeout` | 70 | seconds, inside the job's 80 |
| `max_output_tokens` | 16000 | a part that needs more comes back incomplete, and is read in halves |
| `piece_bytes` | 120000 | the most of a JSON file one request carries |
| `text_piece_bytes` | 12000 | the most of text, CSV, Markdown, pasted text or HTML one request carries |
| `max_file_bytes` | 4 MB | the largest file taken |
| `stale_after_seconds` | 300 | |

`store: false`; strict `json_schema` (`StudioSampleAnswer::schema()`); no retries; no redirects; the key only in the
Authorization header. Failures map to `StudioSampleImportError` — `authentication_failed` (401, 403),
`rate_limited` (429), `provider_timeout` (408, 504, cURL 28), `provider_rejected` (other 4xx),
`provider_unavailable` (5xx, unreachable), `provider_refused`, `provider_incomplete` (an answer cut short),
`invalid_provider_response` — and nothing the provider said is kept. `provider_incomplete` and `provider_timeout`
read the part in halves rather than failing the import, until it is `part_too_dense`. The call's metadata — model, request id, tokens, latency — is kept on the import: the model
and request id of the last piece read, the tokens and the latency of every piece **summed**.

The request carries the instructions, a line about the part (“Extract the writing samples from this file
(application/json, part 2 of 7), named "comments.json". Its content follows.” — “a section of part 2 of 7” for a
half) and the part itself.

### Instructions

```
You extract writing samples from a file a site administrator uploaded. The file may be anything: JSON from any site or tool, HTML, CSV with any columns, plain text, or a screenshot. Find every post title, post description, comment and reply written by people, and nothing else: no usernames, links, metadata, navigation, ads, or bot and moderator notices, and no deleted or removed placeholders.

For each sample:
- kind: title, description, comment or reply.
- text: exactly as written, with emoji, casing and typos kept.
- reply_to: for a reply, the index (0-based, in your list) of the sample it answers when it is in your list; otherwise -1.
- language: the ISO 639-1 code of the text.
- intent, about, form, tone: every label that fits, from these lists only.
  intent: {intents}
  about: {abouts}
  form: {forms}
  tone: {tones}
```

Each `{…}` is filled with its list from `StudioSampleLabels`, comma-separated.

### The answer

`{samples: [{kind, text, reply_to, language, intent[], about[], form[], tone[]}]}`, strict, every label array an
`enum` of its list. Read back (`StudioSampleAnswer::samples()`), an entry with no text, a text longer than 5,000
characters, or a kind not on the list is dropped; a label not on its list is dropped; NUL is taken out of a text; a
language that is no ISO 639 code reads as `und`; a reply's `reply_to` is kept only when it names another sample of
the same list that was kept. An answer that is no list of samples fails the import.

## Labels

`App\Support\StudioAi\StudioSampleLabels`, one class for the reader, the page and the generation:

| Axis | Column | Values |
|---|---|---|
| intent | `intents` | compliment, horny, rating, question, joke, observation, disagreement, sound, emoji_only, to_poster, confession, proposal, exaggeration, comparison, self_irony, title_riff, reply_to_other |
| about | `abouts` | face, eyes, lips, smile, hair, breasts, butt, legs, figure, skin_tan, tattoo_piercing, clothing_lingerie, pose, gaze, setting, title, other_commenter, nothing_specific |
| form | `forms` | one_word, exclamation, fragment, sentence, question, two_sentences, sound, emoji |
| tone | `tones` | tender, enthusiastic, crude, playful, dry, sarcastic, funny, naive |

## Data

`studio_sample_imports` — one per file or pasted text:

| Column | |
|---|---|
| `created_by_user_id` | the administrator; restrict on delete, as Content Studio's other tables (accounts become tombstones) |
| `source_name`, `source_mime` | the file's name (“Pasted text” for text) and its format |
| `file_path` | the stored file, nullable; cleared when it is deleted |
| `status` | `queued`, `reading`, `review`, `saved`, `discarded`, `failed` |
| `attempt_id` | unique; what each job claims by |
| `error_code` | string 64, nullable (`StudioSampleImportError`) |
| `pieces_total`, `pieces_done` | the pieces the file was cut into, and those read whole |
| `piece_bytes` | the size the file was cut with |
| `current_part` | the part being read now (`3`, `3.1`), the only one a job may claim; null once read, failed or discarded |
| `found_count`, `kept_count` | samples the model found; samples saved |
| `model`, `request_id`, `input_tokens`, `output_tokens`, `total_tokens`, `latency_ms` | the calls (above) |
| `requested_at`, `started_at`, `finished_at`, `decided_at` | UTC datetimes; `decided_at` is Save or Discard |

Indexes: `(status, id)` for the list, `created_by_user_id`.

`studio_samples` — the samples:

| Column | |
|---|---|
| `studio_sample_import_id` | cascade on delete |
| `kind` | `title`, `description`, `comment`, `reply` (`StudioSampleKind`) |
| `text` | exactly as written |
| `text_hash` | sha256 of the text lowercased, its whitespace collapsed (`StudioSampleText::hash()`) |
| `language` | string 12 |
| `intents`, `abouts`, `forms`, `tones` | JSON lists |
| `word_count`, `has_emoji` | worked out from the text |
| `reply_to_sample_id` | nullable self reference, null on delete |
| `status` | `pending` until its import is saved, `kept` after |
| `excluded_at` | when it was removed from the library; nullable |
| `random_key` | a float in [0, 1), drawn when the sample is written |

Indexes: `(status, kind, language, excluded_at)`, `random_key`, `(studio_sample_import_id, status)`, `text_hash`,
`reply_to_sample_id`.

The **library** is the samples `kept` and not excluded.

## Save, Discard, Remove and Restore

Every write is an Action that takes its locks in the project's order — the administrator's `users` row first, asked
again whether it may still manage Content Studio, then the import or the sample — and logs with `DomainLogger`.

- **Save** (`SaveStudioSampleImportAction`), on an import ready to review: a ticked pending sample becomes `kept`
  unless a kept sample with the same `text_hash` exists — a removed one included, so a removal is never undone by
  uploading the file again — or the import holds the same text twice, when the first is kept; either is counted as
  a duplicate and deleted. An unticked sample is deleted. The import becomes `saved` with its `kept_count` and
  `decided_at`. Saves run one at a time, for as long as their transactions last: each locks, after the
  administrator's row, every import ready to review — its own among them — one at a time in ascending id order, so
  two saved together each lock the other's import and the second waits for the first to commit, then reads what it
  kept. Two imports never both keep one text, and no lease can lapse under a slow save.
  `studio.sample_import.saved`.
- **Discard** (`DiscardStudioSampleImportAction`), on any import not saved or discarded yet: its samples are deleted,
  and it becomes `discarded` with `decided_at`; one being read stops there (above). `studio.sample_import.discarded`
  — logged for an administrator's Discard only.
- **Remove from library** (`ExcludeStudioSampleAction`) sets `excluded_at` on a kept sample; **Restore**
  (`RestoreStudioSampleAction`) clears it. `studio.sample.excluded`, `studio.sample.restored`.

The reading itself logs `studio.sample_import.requested`, `.started`, `.piece_read`, `.piece_split`, `.read`,
`.failed` and `.piece_skipped` (a part whose import was no longer being read at it) — the call's metadata, never a
sample, the file or the key.

## The API the generation uses

`App\Models\StudioSample`, its casts: `kind` → `StudioSampleKind`, the four label lists as arrays, `word_count` as
an integer, `has_emoji` as a boolean, `excluded_at` as an immutable datetime.

`App\Queries\Studio\StudioSamplesQuery`:

- `pick(StudioSampleKind $kind, ?string $language, array $intents = [], int $limit = 10, bool $neutralOnly = false): list<StudioSample>` — up
  to `$limit` different samples of the library of that kind (a `comment` request also takes `reply`), in the
  language when one is given, carrying any of the intents when some are given (an intent not on the list matches
  nothing). `$neutralOnly` leaves out, in the query itself and so before anything is drawn, every sample whose
  `intents` hold `horny` or `proposal` or whose `abouts` hold `breasts`, `butt`, `legs` or `figure`
  (`StudioSlotProfile::SEXUAL_INTENTS` and `BODY`, the rule of `needsVerifiedAdults()`; JSON containment as each
  database spells it) — what a request not known to show verified adults may show. Up to `PICK_WHOLE_SET` (20,000) matching samples, their ids are read and `$limit` of them drawn
  uniformly (a partial Fisher–Yates shuffle): every sample is as likely as any other, and any group of them may come
  back together. Past that, each sample is the first at or after a fresh random point on `random_key` (`where
  random_key >= ? order by random_key, id limit 1`, wrapping around), drawn again for one picked already, at most
  four points a sample: with that many samples their keys are close to evenly spread, so none is much likelier than
  another — and fewer than `$limit` may come back. Never `ORDER BY RANDOM()`. The generation picks with it the
  titles its title slots are made of and the real titles it shows (`StudioPostBriefs`), the comments and replies a
  thread's slots and their examples are made of (`StudioThreadPlanner`), and the real comments a thread's request
  shows (`StudioThreadBriefs`) — the post's language first, then any language: the title slots when it has too few,
  the built-in profiles filling what the library still lacks; the real titles only when it has none, and never
  built-in ones; the thread's slots when it has fewer than the thread has comments, the built-in profiles while the
  library has none (docs/architecture/studio-plans.md).
- `languages(): array<string, int>` — the library's samples per language, the most first.
- `stats(StudioSampleKind $kind, ?string $language, array $intents = [])` — for that kind **alone** (replies apart
  from comments, unlike `pick()`): `total`; `median_words` and `p90_words` (nearest rank, null with no samples);
  `emoji_share`; and `shares[axis][value]`, the share of the samples carrying each value, every value of every axis
  in `StudioSampleLabels` order. Shares are fractions in [0, 1], rounded to four places. `statsByKind()` gives
  several kinds in one read; `cachedStatsByKind()` is the page's, kept for a minute and read afresh once the
  library changes. The generation's own reads are never cached.
- `paginate(string $search, ?StudioSampleKind $kind, ?string $language, ?string $intent, bool $removed, int $page)`
  — the page's list: 25 a page, the newest first, ordered by the unique `studio_samples.id` (a registered stable
  pagination boundary); the search a literal `LIKE` with its own escape (a registered raw-SQL boundary).
- `imports()`, `review(int $importId)`, `headerStats()` — the page's imports, one import's pending samples with
  those the library already has, and the header's figures.
