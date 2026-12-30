# Admin v1 → Admin v2 Migration Plan

The admin moves from Filament's stock look (Admin v1) to the Admin v2 design in
[`design-contract.md`](design-contract.md) one vertical at a time. There is no big-bang rewrite: at every step the
admin works, and every screen is either fully v1 or fully v2.

## Principles

- **Incremental.** A screen is migrated in one change and stays usable before and after it.
- **Additive CSS.** Admin v2 styles apply only through `.rg-admin-*` classes; nothing restyles Filament's `.fi-*`
  components globally. The theme's only rules for Filament's own components are the pointer cursors carried over
  from the old inline stylesheet and the hidden Filament sidebar overlay (the frameless records-per-page chooser
  went with the last Filament table). One side effect is
  intended: the theme compiles Tailwind from the admin's own views, so utilities that v1 views already used but
  Filament's prebuilt stylesheet lacked (for example `space-y-2`, `lg:grid-cols-5`) now render as written.
- **Filament stays.** Screens keep Filament's routing, authorization and Livewire; v2 replaces what they look
  like, not the framework under them. A migrated screen confirms with OVL-01 and reports with FBK-01 instead of
  Filament's actions and notifications, which the v1 screens keep.
- **The kit first.** A screen is built from `x-admin.ui.*` components and `.rg-admin-*` primitives. Anything a
  screen needs that the kit does not have is added to the kit, under its reference ID, in the same change.
- **No business changes hidden in a redesign.** A migration that needs a domain change (a new state, a new
  table) does it in its own step.

## Sequence

### Phase 0/1 — design contract, theme and UI kit

**Status: done.**

- The two references are filed under `docs/design/admin/reference/original/`.
- `design-contract.md`, `ui-review-checklist.md` and this plan are written.
- Filament uses the custom Vite theme `resources/css/filament/admin/theme.css` with the `--rg-admin-*` tokens and
  the `.rg-admin-*` component CSS. The old inline stylesheet render hook is gone; its fixes live in the theme.
- The live developer UI kit, local and testing only, lives at `/admin/dev/ui-kit`: FND-01–04, ACT-01–03, STS-01–03 and STS-05, FRM-01–03,
  NAV-01–04, LAY-01–03, TBL-01, TBL-02, TBL-04–06, FBK-01–02 and DOM-01. Later screens add the elements they need
  under their reference IDs.
- No existing screen, navigation item, translation form or database table changes.

### Phase 2 — Admin v2 shell and navigation

**Status: done.** The contract's [Production shell](design-contract.md#production-shell) describes what runs.

- Filament's sidebar and top bar are replaced by `App\Livewire\Admin\Sidebar` and `Topbar`, registered through
  the panel API: the 300 sidebar, the 68 rail from 1024 px, an overlay drawer below 1024 px, the 62 top bar with
  breadcrumb, and an account menu that signs out through Filament.
- Navigation is regrouped into Overview, Moderation, Content, Localization, Configuration and System, read from
  Filament's registered navigation so access rules stay where they were.
- Every v1 screen renders inside the v2 shell with its content unchanged; the panel is light only.
- The search sits under the workspace as in the reference, with `⌘K` / `Ctrl+K`, drawing Filament's global
  search over the records each user may find.
- Deliberately not in this step (see the contract's
  [Transitional omissions](design-contract.md#transitional-omissions)): searching settings, pages, languages and
  media, which waits for a product-wide search contract; the Translation Center item, which arrived with its page;
  operational counts, which arrive with each screen's migration; and moving page headers and actions, which
  happens per page.

### Phase 3 — Languages v2

**Status: done.** `/admin/languages` is the first screen drawn entirely in Admin v2; the contract's Localization
section describes what runs.

- The Languages screen as in the prototype: page header with stats (Installed, Enabled, Project translations,
  Missing), status tabs (All, Enabled, Disabled, Incomplete) and a search in the URL, the languages table with
  application and project-content progress (STS-03), the missing-translations drawer with each item's English
  text, and the enable/disable confirmations (light, warning; a broken catalog blocks Enable in the row).
- Filament's table, actions, modals and notifications are gone from the screen; the page draws its own view and
  takes the whole main column.
- Business rules stay in `UpdateProjectLocaleSettingsAction` and the completeness services; only presentation
  moves. No migration, no new table, no change to how translations are stored.
- The kit elements it is the first to need, built as reusable components and shown live in the kit: the
  confirmation dialog (OVL-01), the drawer (OVL-02) and the toast stack (FBK-01), which the shell draws on every
  admin page.
- **Transitional bridge**, closed in Phase 4. Target design: a missing item opens Translation Center. Until it
  existed, the Languages drawer kept links to the existing editors so no editing capability was lost, with Translate
  and Translate all missing drawn disabled; Phase 4 replaced them with Translation Center filters. The translation
  forms in those editors stay as they are.

### Phase 4 — Translation Center

**Status: done.** `/admin/translation-center` translates the project's own content, one target language at a
time; the contract's Localization section describes what runs.

- **One catalog.** `ProjectTranslationCatalog` is the one list of translatable project content
  (`ProjectTranslationUnit`: a stable id from the record id, section, business key, English reference, stored
  translations, limits and placeholders). Translation Center edits these units and `ProjectTranslationCompleteness`
  counts them, so Languages' figures are unchanged and always about what Translation Center can edit.
- **Storage unchanged.** Translations stay where they were — the `{field}_translations` columns and the static
  pages JSON. No migration, no new table. `UpdateProjectTranslationAction` writes one language of one unit, found
  again under a lock on its row, held to that unit's limits, every other language left as it is.
- **The screen** as in the prototype, without AI: the target-language combobox (FRM-11) and its figures; search,
  Section (FRM-10) and Missing only / All (FRM-08) in the browser, kept in the URL; three-column rows with the
  DOM-01 Saved, Missing and Edited · not saved states; drafts in the browser only, with Discard, Discard all and a
  confirmation before switching language; Save and Save & next; the context drawer (OVL-02).
- **Languages bridge done.** Translate on a missing item opens Translation Center on that item, and Translate all
  missing on everything the language is missing; Edit source still opens the content's editor. Catalog issues
  never lead there. Each language's name opens Translation Center on that language, and the Languages table fits
  its card at every width — tightened columns, then one labelled block per language — without scrolling sideways.
- **Kit:** FRM-08, FRM-10 and FRM-11 are reusable components, live in `/admin/dev/ui-kit`.
- **Deliberately not in this step:** AI (Generate missing, AI translate, Regenerate, Save all generated, the AI
  suggestion state); review states; history and source hashes; the missing count on the navigation item (see the
  contract's [Transitional omissions](design-contract.md#transitional-omissions)). The editors that translate in
  place keep their translation tabs and write the same stored values until the cutover.

### Phase 5+ — AI suggestions, workflow and the translation cutover

**Status: in progress** — AI suggestions are done: 5A, the translation engine, 5B, interactive AI suggestions, 5C, background and bulk generation, and of 5D, 5D.1, Translation AI telemetry, and 5D.2, the Translation AI page. Budgets, limits and provider policies, and the workflow of step 6, are deferred. The translation cutover, step 7, is done.

In separate steps:

5. **AI suggestions**, in four steps. AI output stays a draft until an administrator saves it, through the same save
   Translation Center uses now.
   - **5A — Translation engine. Status: done.** A reusable, provider-neutral engine in
     `app/Support/TranslationEngine`, described in
     [`docs/architecture/translation-engine.md`](../../architecture/translation-engine.md): one batch-only API
     (`TranslationService::translate(TranslationBatchRequest)`), logical batches of up to 500 items cut into provider
     requests of up to 50 items and 60,000 characters, a provider router driven by `config/translation.php`, OpenAI's
     Responses API with strict structured output as the first provider, and every returned translation checked by id
     and against its item's constraints. It stores nothing, queues nothing, retries nothing and has no fallback.
     This step left Translation Center manual-only; 5B connects it.
   - **5B — Interactive AI suggestions. Status: done.** One row at a time: AI translate on a Missing row, Suggest
     alternative on a Saved row (the saved version stays stored until the alternative is saved) and Regenerate on
     an AI suggestion, the AI suggestion · not saved state, an AI-aware unsaved strip, and “What AI translate sends”
     in the context drawer. The generic engine is reused through a project adapter,
     `ProjectTranslationRequestFactory`, which describes catalog units to it as `public_content` — English source,
     the unit's limits, placeholders and usage, the other installed languages as context — and takes a list, so the
     interactive suggestion is simply a batch of one. `GenerateProjectTranslationSuggestionAction` takes only the
     unit, the language and the stored text the row shows from the browser — the text only compared, never sent —
     finds the unit again and refuses one whose stored translation changed meanwhile. A suggestion
     is a browser-only draft: it is never stored, the figures ignore it, and Save stays explicit, through the same
     `UpdateProjectTranslationAction` as any edit. No background work and no persistence: a reload drops it.
   - **5C — Background and bulk generation. Status: done.** Generate missing and Save all generated. Generate
     missing sends only the language: `StartProjectTranslationGenerationAction` takes every unit the catalog lists
     as missing, describes them through the same factory, plans them with the engine's chunker at the configured
     provider's limits — one chunk per provider request, any number of chunks — and queues one
     `GenerateProjectTranslationChunkJob` per chunk on the existing queue; it never waits for a provider. Each job
     claims its chunk once, re-checks the actor, the provider and every item (still listed, same English by source
     fingerprint, still missing) before sending, makes at most one provider call and is never retried. Suggestions
     are temporary workflow state in Redis (`translation.bulk.cache_store`), plain arrays under text-free keys, 48
     hours from creation — never the database, so no migration — kept per administrator and language, one running
     generation per language. The page restores them on load, polls while generation runs and fills only rows that
     are still missing and untouched; a partly failed batch keeps what it produced. Save, Save all generated (after
     OVL-01) and Discard go through the server, which holds the text: each suggestion is saved on its own through
     `UpdateProjectTranslationAction`, and one whose English or stored translation changed is skipped.
   - **5D — Observability, limits and provider policies.** What the engine's call metadata feeds: usage and cost
     visibility, budgets and limits, and the retry and fallback policies the engine deliberately leaves out. The
     visibility is done; the rest is deferred.
     - **5D.1 — Translation AI telemetry. Status: done.** Every request a provider was actually sent is one row of
       `translation_ai_provider_calls`, recorded by the consumer once the engine has returned — the engine itself
       still stores nothing — through one `TranslationAiCallRecorder`: AI translate, Suggest alternative and
       Regenerate as `interactive_ai`, Generate missing as `generate_missing`. A row is metadata only: provider,
       model, consumer, the installed language and the tag the provider was asked for, status and error code, HTTP
       status, the provider's request id, latency, items sent, succeeded and failed with failures by code, tokens,
       and an estimated cost in USD with the rates it used — never a text, a prompt, context, an item id or a
       credential. Provider success and item success are counted apart. The cost is priced from
       `translation.telemetry.pricing` for the model the provider reported, and is `null` — never $0 — when the
       rates or the tokens are unknown. Recording is best effort: a failed write is logged and dropped, and never
       changes, repeats or withholds a translation. `TranslationAiUsageQuery` reads it back for the page — summary,
       errors by code, an hourly or daily timeline, recent calls — and `translations:purge-ai-calls` deletes rows
       older than 90 days, daily.
     - **5D.2 — Translation AI page. Status: done.** `/admin/translation-ai` (`App\Filament\Pages\TranslationAiPage`),
       the third item of Localization, is read-only technical monitoring drawn in Admin v2 as in the prototype, for
       whoever may manage project settings; the contract's Localization section describes it. Provider health is
       the configuration translations run on now — Not configured, Configured, Healthy or Degraded, from the
       configuration and the calls of the configured model, never from the model filter; one rejected API key with
       no success since is Degraded, any other failure only in a series. Usage and cost, Failures
       and issues and Recent provider calls are the history a period (24 hours, 7 or 30 days) and an optional model
       choose, all from the database through `TranslationAiUsageQuery`, which gained the models recorded, the last
       success, failed calls in series (Isolated, Burst, Ongoing) and calls with issues; failed calls and failed
       items are counted apart, and an unknown cost is never $0. Background generations reads the generation of
       each installed language and the viewer's own through the store's pointers — never a scan — as counts and
       times only, re-read every few seconds only while one runs; an unreachable store takes that block alone.
       Configuration and guardrails shows the values configured, Not available for the worker's own timeout, and
       Not configured for limits and budgets. No provider is asked anything, no setting changes, no table or
       migration is added, and the engine and Generate missing are unchanged. Kit: NAV-04 is the reusable
       `x-admin.ui.pagination`, and FRM-11 options can lead with an icon.
     - **Deferred: budgets, limits and provider policies** — hourly limits, budgets, and the retry and fallback
       policies the engine deliberately leaves out, built when real traffic shows they are needed. Until then
       Translation AI shows them as Not configured or None. Deferred with them: a short-lived, opt-in journal of
       what each call sent and what came back, for reviewing translation quality from Recent provider calls — it
       would keep texts, which telemetry deliberately does not, so it needs its own decision first.
6. **Workflow** — review states, if the product needs them. **Status: deferred.**
7. **Translation cutover. Status: done.** In one change, in the editors as they are: Categories, Tags, Rating
  groups and options, Project settings and Static pages stop editing every language. Their per-language tabs go
  and each keeps its English reference content, with no note in their place: Translation Center is where
  translations are edited, and the navigation already leads there. No data moves: the stored translations stay
  where they are, and Translation Center already edits them, so it becomes the single admin editor for DB-owned
  translated content at once. Saving an editor never touches a translation: the settings page holds none, and
  `SaveProjectSettingsAction` refuses them and takes a static page's English alone, merging it, under the row's
  lock, with the other languages as stored — so one saved in Translation Center while the page was open is kept. Translation Center keeps listing what visitors can see, as it does now: the
  translations of inactive and archived content are kept as they are, edited nowhere while it is off, and come
  back into Translation Center with it. The translation status the prototype shows on these screens (locale
  chips, STS-05, and missing counts) arrives with their Admin v2 migration below.

### Then — freeze Admin UI Kit v1

**Status: in effect.** Localization runs on v2, so the kit is frozen as Admin UI Kit v1: components and tokens
change only through a reviewed design change that updates the contract, the kit and the screens using them
together. Elements the kit does not have yet are still added, each under its reference ID, with the first screen
that needs it.

### Then — the remaining sections

Migrated one at a time, in this order, each building any missing kit element first. The content screens come
first: after the translation cutover their prototype already has no language tabs, and each brings the
translation status that links into Translation Center. The moderation screens follow, then the system pages.

| Order | Section | Kit elements it brings |
|---|---|---|
| 1 | Categories and Tags — **done** | FRM-04 locked identifier, FRM-05 number stepper, FRM-06 switch, TBL-04 row menu, Undo on FBK-01, the danger level of OVL-01 |
| 2 | Rating groups and the group editor — **done** | STS-04 range slots (FRM-05 number stepper is built) |
| 3 | Project settings and Static pages — **done** | the settings-row layout of FRM-06 and icons on FRM-08 |
| 4 | Posts — **done** | TBL-03 bulk bar, FRM-07 checkbox, FRM-03 preset chips (TBL-04 row menu is built) |
| 5 | Comments — **done** | — |
| 6 | Reports — **done** | DOM-02 report chain, the docked 448 panel |
| 7 | Users and user edit — **done** | FRM-09 radio cards (FRM-06 switch and FRM-08 segmented control are built) |
| 8 | Media diagnostics — **done** | — |

**Categories and Tags. Status: done.** Each is one screen drawn entirely in Admin v2 (`ManageCategories`,
`ManageTags`), as the contract's [Content](design-contract.md#content) section describes: the header band with its
figures and Open Translation Center, the table with each record's locale chips and missing count over the offered
languages, the browser's search with Create “…” when it finds nothing, the row menu, and a drawer that creates and
edits — the slug generated from the name and locked once saved, Change slug with its warning, and for categories
the sort order and Active. Categories activate and deactivate from the menu with Undo; both delete only what no
post holds, and otherwise say why. The resources keep their routes, navigation, policies and global search, whose
results — like Edit source in Translation Center and Languages — open the record's drawer (`?edit=`). Moderators
curate tags as before; deleting and translating stay an administrator's. The kit elements it needed — FRM-04,
FRM-05 and FRM-06 earlier than this table first planned — are live in `/admin/dev/ui-kit`.

**Rating groups. Status: done.** The list (`ManageRatingGroups`), a new group (`CreateRatingGroup`) and one group
with its options (`EditRatingGroup`) are drawn in Admin v2, as the contract's
[Rating groups](design-contract.md#rating-groups) section describes: each group's options against its range
(STS-04), activation with Undo or the reason it cannot, and a group editor that saves its settings from the top bar,
checks the range as it is typed, lists its translations and holds its options — created and edited in a drawer,
activated with Undo, archived, unarchived and deleted only unused, with the maximum raised in one step when an
option needs it. The new actions keep the range: `CreateRatingGroupAction` creates a group inactive,
`UpdateRatingGroupAction` refuses a range or an activation that leaves an active group's options outside it,
`UnarchiveRatingOptionAction` and `ActivateRatingOptionRaisingMaximumAction`. Two changes of behaviour the
prototype asks for: a group's and an option's key are fixed once created, and a group starts inactive. A group is
still never deleted.

**Project settings. Status: done.** One screen (`ProjectSettingsPage`) drawn in Admin v2, as the contract's
[Project settings](design-contract.md#project-settings) section describes: eight tabs with addresses of their own —
Site identity, Object labels, Defaults, Feature flags, Sign-in providers, Language ranking, Guest votes and Static pages — over one draft saved
together from the top bar, which counts its unsaved changes. The installation preset is shown and compared with the
draft as it is typed, a setting reverted to it in one press, and never applied from the page. Each card and each
static page says which offered languages miss which of its texts and leads to Translation Center; Edit source
there opens a setting or a page on its tab. Pausing uploads, requiring sign-in for everyone and switching off a
sign-in provider ask first. Static pages are its last tab, edited as plain text, as the public pages show them. The
top bar of an editor is shared now (`filament.pages.editor.topbar`), and the group editor uses it too.

**Posts. Status: done.** One screen (`ListPosts`) drawn in Admin v2, as the contract's
[Posts](design-contract.md#posts) section describes: the queue and every other post by tab, searched, narrowed by
category and ordered on the server, 25 a page (`ModerationPostsQuery`, a registered stable pagination boundary);
Approve at once, Reject with an optional reason, Hide with a required one and Restore at once — Hide and Restore
with Undo — and Finalize removal behind the irreversible confirmation, each through its moderation action; rows
selected to approve or hide together; the original image in a viewer; and Refresh in the top bar. The navigation
item shows the pending count. The kit gained the bulk bar (TBL-03), the checkbox (FRM-07) and the preset chips of
the textarea (FRM-03).

**Comments. Status: done.** One screen (`ListComments`) drawn in Admin v2, as the contract's
[Comments](design-contract.md#comments) section describes: every comment by state, searched on the server, 25 a
page (`ModerationCommentsQuery`, a registered stable pagination boundary); Hide with an optional reason and
Restore at once, both with Undo, and Finalize removal behind the irreversible confirmation, each through its
action; a comment its author deleted listed read-only. The navigation item shows the reported comments still
visible. The moderation reason, its chips and the acknowledgement are one partial
(`filament.pages.moderation.reason`) that Posts uses too.

**Reports. Status: done.** One screen (`ListReports`) drawn in Admin v2, as the contract's
[Reports](design-contract.md#reports) section describes: the reports by status and kind of target, searched on the
server, 25 a page (`ModerationReportsQuery`, a registered stable pagination boundary), with the open report's
chain (DOM-02, `x-admin.ui.timeline-item`) docked as the 448 panel where there is room and over the list where
there is not; J and K step through reports; Resolve and Ignore close one report with Undo and open the next; Hide
target and Ban author leave it open. One action is new: `ReopenReportAction`, behind Reopen and Undo, which
clears who closed the report, when and why.

**Users. Status: done.** The list (`ListUsers`) is drawn in Admin v2 with a person's editor in the drawer over it
(`UserEditor`), as the contract's [Users](design-contract.md#users) section describes: everyone by status or trust, narrowed to a role or
to the suspicious and searched on the server, 25 a page (`ModerationUsersQuery`, a registered stable pagination
boundary); Limit, Shadowban, Ban and Mark trusted after a confirmation that says what they really do, Restore access
at once, with Undo where it reverses exactly; and a person's editor that edits their profile, role, trust and
password from the drawer's footer through the new `UpdateUserAccountAction`, with their status, account and
moderation history under it. The kit gained the radio cards (FRM-09) and the drawer's 680 editor width.

**Media diagnostics. Status: done.** One screen (`MediaDiagnosticsPage`) drawn in Admin v2, as the contract's
[Media diagnostics](design-contract.md#media-diagnostics) section describes: the library's health in the header
band, the overview's figures — those counting issues narrowing the list to them — and the last completed audit's
issues, the most severe first, searched and narrowed on the server, 25 a page (`MediaAuditIssuesQuery`, a
registered stable pagination boundary); the asset inspector in a drawer; Release, Force regenerate and the
irreversible Purge behind their confirmations, each checked again by the media lifecycle; the last audit, the runs
before it and the uploads that failed with Retry and Retry all; Refresh and Run full audit in the top bar. The
navigation item shows the missing masters of the last completed audit. With it the last Filament table left the
admin, and the theme's fix for Filament's records-per-page chooser went with it.

**Deferred, to discuss once every section is on v2: merging tags.** The prototype's Merge into… (pick the tag to
keep, move the posts, discard the merged tag's translations) needs a domain action of its own. Until it is
designed, the row menu shows Merge into… unavailable with “Not available yet”, and a tag posts still carry is
explained rather than offered a merge.

Each migration also brings its navigation item's operational count (see the contract's
[Transitional omissions](design-contract.md#transitional-omissions)).

Alongside, as a step of its own: Languages and Translation Center were built from the first delivery of the
prototype (`RateGuru-Admin-v1.html`) and are reviewed against the current one, which then becomes their
reference.

Planned on their own, once the screens above are on v2: the Dashboard, which is work of its own rather than a
migration.

### Growth

Growth is a section of its own, built from the current prototype rather than migrated from v1, one working screen at
a time like Content Studio; each screen brings its navigation item, and no item comes before its screen. The
contract's [Growth](design-contract.md#growth) section describes what runs, with the deviations from the fifth
delivery.

| Order | Screen | Status |
|---|---|---|
| 1 | Games — the library and the game editor with General, Content and Results, Flow, Versions, Traffic with splits for a source, Analytics and Preview with test links | **done** |
| 2 | Traffic sources — Report, Campaigns, Value, Spend, Sources and Logs, a source's and a campaign's editors | **done** |
| 3 | Experiments — the traffic periods and a period's results | **done** |
| 4 | Analytics — Overview, Site engagement, Campaigns with segments, Tracking links, Landings, Games, Experiments, Retention, Geography and Journeys | **done** |

**Games. Status: done.** `docs/architecture/games.md`; the operator guide is `docs/admin/games.md`.

**Traffic sources. Status: done.** `docs/architecture/traffic.md`; the operator guide is
`docs/admin/traffic-sources.md`. Record visits, Record site visits and Send postbacks ship off. The PopAds and
ExoClick connectors stay unverified until checked on a real account.

**Experiments. Status: done.** `ExperimentsPage` lists the periods of every game not archived through
`ComparisonPeriodsQuery`, a registered stable pagination boundary, and compares a period's versions with
`GameMetricsQuery::periodFunnel()` and `PeriodComparison` — the same rule the game's Analytics badges its periods
with. Delete period only hides an ended period (`HideGameTrafficPeriodAction`), with Undo. The operator guide is
`docs/admin/experiments.md`.

**Analytics. Status: done.** `GrowthAnalyticsPage` reads the visits Traffic sources records, the whole site's once
Record site visits is on, counting people rather than visits, with no rollup: each tab is read on its own once the
page is in a browser, a period is at most 93 days, and every raw read is a registered boundary
(`docs/architecture/analytics.md`). The operator guide is `docs/admin/analytics.md`.

**Not built, by decision.** The experiment editor, which rests on a default experience and a pause the traffic model
doesn't have; the Email tab and anything else on outside tools — PostHog, replays, heatmaps, analytics
integrations — since no outside API comes without a task of its own and the site sends no email; and the smaller
gaps the contract lists. Whether Record site visits is switched on in production is the owner's decision, after
the privacy page says what it records.

### Engagement

Engagement is a section of its own, built from the Engagement prototype rather than migrated from v1, one working
screen at a time like Growth; each screen brings its navigation item, and no item comes before its screen. The
contract's [Engagement](design-contract.md#engagement) section describes what runs.

| Order | Screen | Status |
|---|---|---|
| 1 | Signals — everything Engagement can count, read from code | **done** |
| 2 | Levels and XP — the XP rules for actions, games and duels, and the site's levels | **done** |

**Signals. Status: done.** `docs/architecture/engagement.md`; the operator guide is `docs/admin/engagement.md`.

**Levels and XP. Status: done.** Saved through `SaveEngagementXpSettingsAction`; the operator guide is
`docs/admin/engagement.md`. The prototype's Ranks in games and Try the numbers tabs, a game's own weight and a duel's
XP by the opponent's rating wait for the features they describe.

### Content Studio

Content Studio is a section of its own, built one working screen at a time from the current prototype rather than
migrated from v1; each screen brings its navigation item, and no item comes before its screen. The contract's
[Content Studio](design-contract.md#content-studio) section describes what runs.

| Order | Screen | Status |
|---|---|---|
| 1 | Personas — the list, a new persona and a persona's editor | **done** |
| 2 | Publications & plans with the publication editor | **done** |
| 3 | Action queue | **done** |
| 4 | Reply rules and Reply log | planned |

**Publications & plans. Status: done.** The list (`ListStudioPlans`), a new publication (`CreateStudioPlan`) and a
publication's editor (`EditStudioPlan`) are drawn in Admin v2 over `StudioPlan`, for an active administrator
(`manage-studio-plans`): searched over the title, the id and the author and narrowed by state, kind and photo on
the server, 25 a page (`StudioPlansQuery`, a registered stable pagination boundary); the editor's four steps — Image,
Post, Discussion, Publication — save a draft from the top bar through the plan's actions, refusing one drawn before
somebody else's save, and Delete draft asks first. The Image step stores a photo the moment it is uploaded,
dropped, or imported from a direct link or a social post, through the existing media path — a new publication's
Draft made for its first photo — and has it analysed through OpenAI at once, in a card of its own that alone polls
while an analysis runs; Re-run analysis and Try again are an administrator's. The Post step offers AI text
suggestions written from that analysis — ten titles and ten descriptions a batch, in the tone chosen, one paid
request asked for only by Generate, every batch kept for the photo and its analysis and the newest one shown —
beside the photo's context, as the prototype lays out Titles & texts, in a component of its own that alone polls
while a batch is on its way; choosing a title or a description puts it in the final field, unsaved, saved only
by Save draft. The Discussion step works as the prototype's: its settings, Generate tree, and the discussion tree
with Reply, Edit, Regenerate and Delete in a dialog or a confirmation, and its Timing — every change written to the
plan at once, what AI writes taken in the moment it is ready, the component alone polling while a generation is on
its way. The Publication step approves the plan and follows it (see Phase 4 below); the votes are Phase 6's. The kit
gained the `newspaper`, `arrow-left`, `share-2`, `image-up`, `replace`, `loader`, `file` and `file-image` icons and
the card's `aside` slot, a status beside its title; the steps, the drop zone, the upload's progress and the footer
kept at the foot of the window are the screen's own.

**Content Studio Phase 3 — OpenAI image understanding and post texts. Status: done, pending its staging check.**
The audit's Phase 3 (`docs/architecture/content-studio-phase-0.md`, section F) is complete in code: the photo's
analysis on the Image step and the title and description suggestions on the Post step, the final text chosen and
edited, both refused as not configured while the key is blank. It is recorded as finished once its staging
criterion has been checked on staging: the analysis and the suggestions appear in the editor, the final text is
chosen and edited, and with an empty key both say they are not configured while the rest of the application
works.

**Content Studio Phase 4 — Publishing & historical actions. Status: done in code; its staging check is what is
left.** A complete Draft is approved from its editor's Publication step: Review and confirm — held back with
anything unsaved on the page, refused at a version somebody else saved since, disabled while the approval preflight
(`StudioPlanApprovalPreflight`) finds anything, each problem said with the step that holds it — asks first with what
approval writes, then runs `ApproveStudioPlanAction`, which marks the plan Approved and writes every action of
Content Studio's business queue (`studio_plan_actions`) that will publish it: exactly the set `StudioPlanSchedule`
works out, the one source the step's Action plan previews before anything is written. Past dates are the post's,
its comments' and its votes' own (decision H1); every action whose moment has passed runs as soon as the plan is
approved, in plan order and within its Persona's limits, and the prototype's Spread from now and Skip overdue are
left out. The executor — `studio:dispatch-due` every minute as the schedule and the recovery, woken at once on an
approval, on a run done with actions due waiting for it, on Retry or Resume and on the executor switched on
(`StudioDispatchWake`), so a historical plan runs generation after generation without waiting a minute — writes the
Persona's post through `CreatePostAction` with the plan's stored photo and its planned dates, publishes it through
`ApprovePostAction` as the approving administrator on that date, scores it, then its comments, replies and votes,
each once however often its job is delivered or its worker dies (`docs/architecture/studio-plans.md`, "Running a
plan"). An approved plan opens closed on its Publication step, its own actions followed as they run.

The Action queue (`StudioActionQueue`) is the business queue itself: every action, narrowed by state, kind, plan kind and
publication and searched on the server, 25 a page, with Retry for a failed one, Resume for a held one, Cancel for
one not yet run — its branch with it, asked first — and the executor's switch, asked first too. The
`content_studio_execution_enabled` flag stays off by default, on staging and production too, so a deploy publishes
nothing until an administrator switches it on there (`docs/architecture/studio-plans.md`, "The Action queue").
What is left is the staging check, not more building: a plan approved with a past date, now and in the future, the
executor switched on for it, every action run once with its planned dates and its real `finished_at`, then the
executor switched off again.

**Content Studio Phase 5 — Discussion generation. Status: done in code, pending its staging check.** Its first step is in code: a Draft's
discussion — comments on the post and replies to them, two levels only, up to 40, each by a Persona, its moment kept
as seconds after the post — stored a row per comment in `studio_plan_discussion_nodes`, each keeping its id through
every edit. `SaveStudioDiscussionTreeAction` saves the whole discussion at once under the plan's lock and version,
held to one set of rules (`StudioDiscussionValidationRules`) for the editor and the AI generator alike
(`docs/architecture/studio-plans.md`, "The discussion"). Its second step is in code: the discussion written by OpenAI — a whole one by the
Personas an administrator chose, or one comment, reply or branch of it again — from the post's final texts, the
photo's stored analysis and each Persona's profile, on an explicit request, through the queue, one paid request
each. What comes back is a proposal, kept with every earlier one in `studio_plan_discussion_generations`; nothing
reaches the plan's discussion until an administrator takes it in (`ApplyStudioDiscussionGenerationAction`), and only
while the plan still has what it was written from (`docs/architecture/studio-plans.md`, "Discussion generation").
Its third step is in code: the editor's Discussion step (`StudioPlanDiscussionEditor`), working as the prototype's:
settings, Generate tree — asked first when it would replace comments, its tree taken in the moment it is ready —
and the discussion tree, each comment written, answered or edited in a dialog, written again by Regenerate or
deleted, Delete and Regenerate undone from their toast until the next change, every change written to the plan at
once, active Personas only for a new choice, and a tree written for an earlier title or description said so, with
Regenerate and Keep as is (`docs/architecture/studio-plans.md`, "The editor"). Its last step is in code: approving a
plan writes a `create_comment` for every comment and a `create_reply` for every reply under its post's action, once the
preflight finds the discussion publishable as it is, and the executor publishes each as a real comment or reply of its
Persona, dated as planned, after what it depends on, once — its branch cancelled with a parent cancelled for good
(`docs/architecture/studio-plans.md`, "Running a plan"). Nothing runs until the executor is switched on; the votes are
Phase 6's.

**Content Studio Phase 6 — Votes & ratings. Status: done in code; its staging checks are what is left.** Its first step is in code, on the server only: a
Draft's prepared votes — on the post, on a comment or reply of its discussion, or for a rating option, each by a
Persona at a moment kept as seconds after the post — stored a row per vote in `studio_plan_votes`, one per Persona and
target whichever way it goes, each keeping its id through every edit. `SaveStudioVotesAction` saves them all at once
under the plan's lock and version, held to one set of rules (`StudioVoteValidationRules`); a new date for the post and
a save of the discussion are held to the votes too (`docs/architecture/studio-plans.md`, "The votes"). Its second step is in code: the Post step's Votes tab
(`StudioPlanPostVotesEditor`), laid out and working as the prototype's StudioPostVotes beside Titles & texts — the
post's voters drawn at random or chosen, never its author; up and down votes, the answers to every active rating question
with Even split, and when the voters come — each voting and answering in one visit — each vote's moment changed in place on the Timing tab — saved as each setting moves, a
change that can't be made saving nothing until it is fixed or discarded, the discussion's votes kept
(`docs/architecture/studio-plans.md`, "The Post votes editor"). Its third step is in code: the Discussion step's
Comment voters and Comment votes cards beside the Discussion settings, and each comment's breakdown beside the tree
(`StudioPlanDiscussionVotesEditor`) — the voters drawn at
random or chosen, never on their own comment; each comment's and reply's up and down votes, set by hand or shared out
by priority, a total changed giving or taking only the difference, the totals what they add up to, and their timing
after each comment — made at once, shown on the tree, in the Generate strip and among the comments on the Timing tab, where every moment changes in place, as not
saved, saved exactly as shown with Save votes in a comment's breakdown, and the step left with them unsaved only after
asking what changed, the post's votes kept (`docs/architecture/studio-plans.md`, "The Comment votes editor"). The staging checks
of the second and third steps are still to be done. Its fourth step is in code, on the server only: a plan with votes
is approved once every vote can be cast as it is — each problem refused with a code of its own (`invalid_votes`) —
and approval writes an action for every prepared vote under the post's or its comment's; the executor casts each
through the site's own vote actions, dated as the plan said, never twice, never taking back or turning a vote already
there (`vote_conflict` for an administrator), within the voting limit (`docs/architecture/studio-plans.md`,
"Running a plan" → "Votes"). A rating option deleted, or moved, between the run's own check and its lock is cancelled
as `rating_option_unavailable`, never failed as unexpected. The Publication step approves the plan and the Action
queue retries, resumes or cancels its votes (Phase 4 above); the executor stays off on staging and production until
an administrator switches it on.

**Personas. Status: done.** The list (`ListPersonas`) and a persona's editor in the drawer over it
(`PersonaEditor`), new or existing, are drawn in Admin v2 over `User` narrowed to the Persona role, for an active administrator
(`manage-personas`): searched and narrowed by status and language on the server, 25 a page (`PersonasQuery`, a
registered stable pagination boundary); the editor saves its public profile, the languages it writes in and its
typing habits from the drawer's footer through `CreatePersonaAction` and `UpdatePersonaAction`, refusing a draft drawn
before somebody else's save, and its photo through `SetPersonaAvatarAction`. The drawer is the prototype's, 680
wide; geography, an hourly schedule, generated avatars and sample replies are left out. A persona's drawer in Users
leads to its editor. The avatar circle takes a photo and a 72 size. The list is the last tab of the Users area, right
after Users in the navigation, and Users counts members only.

## Definition of done for a migrated screen

- Passes every item of [`ui-review-checklist.md`](ui-review-checklist.md).
- Built only from `x-admin.ui.*` components, `.rg-admin-*` primitives and `--rg-admin-*` tokens.
- No v1 leftovers on the screen; no `.fi-*` overrides added for it.
- Its existing feature tests still pass, with new ones for any behaviour it adds.
