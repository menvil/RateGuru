# Project translation lifecycle

Where each translated text lives, who owns it, and how a language goes from a
release to a project's visitors.

## Who owns which text

Three kinds of localized text, kept apart on purpose:

| | runtime source | changed by | examples |
|---|---|---|---|
| **Application** | `lang/{locale}/*.php` | a release | UI, auth, buttons, forms, validation, errors, mail wording, password reset, email verification, notification wording, the standard titles of the static pages |
| **Project content** | the database | an administrator | project settings, categories, tags, rating groups and options, static page content, games |
| **Bootstrap donors** | — (not read at runtime) | a release | `config/project_presets.php`, `config/static-pages.php` — English alone |

**Application text** is the release's. It is never copied into the database
and the backfill never touches it: a release that changes `lang/de/mail.php`
changes the next mail. In-app notifications store their message key and
parameters, not a rendered sentence, and are rendered with the catalog of the
running release in the reader's language. Translation Center shows it read
only, under Site texts (`SiteTextsPage`): every line each language translates,
English beside one language, with where the code names it and what every other
language says — to be checked there (Looks right, kept per language and line in
`site_text_reviews` with the English and the text it was checked on, so a
release that changes either shows the line as changed since review), and changed
with a release. Whoever translates may suggest a change to a line — its
translation or its English — with why (`site_text_suggestions`); an
administrator decides on Translation Center's Suggestions page, accepting it as
proposed or edited, or rejecting it with a reason the translator reads. An
accepted change waits for a release; nothing the site reads changes until then.
Accepted changes are put in a batch (`site_text_batches`) and the batch is
downloaded as a `rateguru-translation-review/1` file — made from the database on
every download and stored nowhere — for whoever makes the next release to apply
to `lang/`; only `lang/` is committed, never the file. A change in a batch is
taken out of it before it is taken back. `php artisan
rateguru:translations:apply-reviews <file>` applies a batch to `lang/`, each
line only while it reads what it read when the change was accepted. Once a
release reads an accepted change, `translations:settle-reviews` (hourly) marks
it as on the site; Revert takes one back by accepting the change back, to come
with a release in turn. `translations:purge-reviews` (daily) deletes what
closed more than 12 months ago, and the batches it leaves empty; a change
waiting or accepted is never deleted, nor a translator's check of a line.
A translator may ask about a line instead (Ask): the question waits on the
Suggestions page beside the changes and is answered there; the answer may be
kept as the line's note (`site_text_notes`), which every translator of the line
reads in every language and an administrator edits in Site texts' drawer. A
note never goes into `lang/` or a batch file.
A translator is told what became of their suggestions and questions —
accepted, not accepted, answered, on the site — by Translation notices, a bell
in the admin panel's top bar (database notifications of type
`SiteTextReviewNotice`, never shown in the site's own bell); opening the list
reads them. An acceptance taken back takes its notice with it; one replaced by
another change, and a change on the site reverted, are told too. A notice
carries the administrator's reason or answer, and is deleted with the
suggestions, 12 months on.
A translator may start from the translation engine's draft of a line (AI
translate, Suggest alternative): drafted form by form, as many forms as the
language has, it is stored nowhere and becomes a suggestion only when sent.

**Project content** is the database's. Visitors are served from it and from
nothing else: a category name is its `name` and `name_translations`, what a
static page says is `project_settings.static_pages`. Content an administrator
creates needs no counterpart anywhere in the repository.

**Bootstrap donors** seed a new project, in English alone. They ship no other
language: a project translates its own content in Translation Center — what a
preset seeded and what an administrator created alike — so no language is
half-shipped in the repository and half-made in a project, and adding a
language never means translating presets (`RepositoryProjectContentLanguageTest`
holds them to that). They are not a runtime fallback: once a value is in the
database, the database owns it, and a later release that changes the donor
changes nothing an existing project shows.

## English is the default

English (`en`, `config/locales.php` `default`) is the default by system
policy: always installed, always enabled, never disabled, and what a visitor
gets when nothing they chose or their browser asks for is offered. No project
setting changes it — there is no per-project default language.

`fallback` in the same file is English too, but a different thing: the
catalog Laravel falls back to for a missing line.

## Three facts about a language

| | what it means | where it comes from |
|---|---|---|
| **Installed** | the release ships it | `config/locales.php` + `lang/{code}/` |
| **Complete** | how much of it is translated, for this project | computed live, never stored |
| **Enabled** | whether this project offers it to visitors | `project_settings.enabled_locales`, English always |

Admin → System → **Languages** shows all three for every installed language
and is where a language other than English is enabled or disabled (always
through `UpdateProjectLocaleSettingsAction`, which refuses a set without
English). English shows as Enabled and Default, with nothing to disable. The
page only reads; opening it never changes the database.

Enabling always asks first. A language whose project content is complete
becomes available with a plain confirmation; one with missing project
translations is enabled after a warning that visitors may see English where a
translation is missing. A language whose application catalogs break the
contract cannot be enabled. Disabling a language sends its visitors to their
browser's language when that is enabled, and to English otherwise; their
choice stays stored and applies again once the language is enabled again.

### Enabled by default

Every installed language also declares `enabled_by_default`. It is bootstrap
policy, not project state: while a project has never chosen its languages
(`enabled_locales` is `NULL`) it offers English plus the installed languages
that are `enabled_by_default`. A language added in a later release is declared
`false`, so the deploy that installs it does not offer it to any existing
project. The first change on the Languages page writes an explicit list, and
from then on the project's own choice is all that counts — with English always
in it.

## Complete: two different measures

**Application** — the release's own text, `lang/{code}/*.php`. Measured by
`TranslationCatalogInspector`, the same code `TranslationParityTest` enforces
in CI: the same catalogs as English, the same keys and no others, a non-blank
string on every line, the same `:placeholders`, no catalog that is English
line for line, no JSON catalogs. The admin catalog is English-only and not
part of it. A language that breaks this contract cannot be enabled — CI should
never let such a release through, and `UpdateProjectLocaleSettingsAction`
fails closed if one reaches a server anyway.

**Project content** — this project's own translatable content, read from the
database as it is now (`ProjectTranslationCompleteness`):

| content | counted | translated when |
|---|---|---|
| project settings | site name, tagline, description, singular/plural object name, upload label, feed title | `*_translations[code]` |
| static pages | every built-in page's content — never its title, which is application text | `static_pages[page][code][content]` |
| categories | active | `name_translations[code]` |
| rating groups | active — label and description | `label_translations` / `description_translations` |
| rating options | active, not archived, in an active group — label and description | as groups |
| tags | all | `name_translations[code]` |
| games | not archived, drafts included — title and description | `title_translations` / `description_translations` |
| game rounds and their options | in an unarchived content set of a game that is not archived — question, description, reveal message; option label | `*_translations[code]` |
| game results | as rounds — name, description, share text | `*_translations[code]` |
| game flow steps | in an unarchived flow of a game that is not archived — only the texts the step's type uses | `*_translations[code]` |

A game is translated before and after it is published alike, but players
read a game from its published version, which keeps the translations it was
published with: a translation reaches them with the next version. Versions
says when a set or flow, or a translation of it, changed after the version
published from them, and warns before publishing when the texts it would
freeze are missing a translation, or have one made from older English, in a
language the project offers.

**When the English changes.** Every saved translation keeps the English it was
made from (`docs/architecture/translation-engine.md`). Once that English
changes, the translation still shows, but it needs an update: Translation
Center marks it **English changed**, shows what changed sentence by sentence,
and lists it under **Needs update**; Languages and the Categories, Tags and
Rating groups screens count it beside what is missing, and Project settings
says it of each group of settings and each static page, with Update leading
to it. The figures on
completeness below count presence only, so an outdated translation counts as
translated there.

A field whose English is blank needs no translation, and shows none: a
translation left from before its English was cleared stays stored, but no
visitor is served it in any language — on the site, on a static page or in a
game version, whichever version froze it. English is complete
through the base columns. A translation is any non-blank string — presence
only; nothing judges quality, and nothing compares it with the repository.
Content an administrator created counts exactly like preset content. Inactive
and archived content does not, because no visitor sees it. The Languages page
lists each missing translation with a link to the editor that already manages
it.

## Static pages

Which pages exist is the application's: `about`, `privacy`, `terms`,
`cookies`, `guidelines`, `copyright` and `contact` are routes, and the keys of
`config/static-pages.php` name them.

So is what each page is called. Its title is the standard name of that page —
"About us", "Privacy Policy", "Cookies", "Terms of Use", "Community
guidelines", "Copyright", "Contact" — and is application text:
`lang/{locale}/ui.php` `page_titles`, translated once in the repository into
every installed language, beside the links that lead to the pages
(`ui.nav`). A project neither edits nor translates it: the Project Settings
form has no title field, and Translation Center shows it read only, among the
site texts, as it shows every line of the application's text.

What a page says is the project's. Its content is Markdown — headings, lists,
links, tables — shown with any HTML stripped (`PageMarkdown`), so a
translation keeps the Markdown as it is:

```text
config/static-pages.php  →  copied into project_settings.static_pages  →  what visitors read
   (bootstrap / donor)          (once, or by the backfill when missing)       (the only source)
```

A visitor gets the page's title in their language from the release, and its
content as stored in their language, otherwise the stored English. The
Project Settings form shows exactly what is stored — a language with no text
shows empty — and requires the English content of every page, since nothing
falls back for English.

Titles a project stored while they were still project content stay in
`static_pages[page][code][title]`: no migration removes them, and nothing
reads them any more — not the pages, not Project Settings, not Translation
Center, not the backfill.

## The safe backfill

`php artisan rateguru:translations:backfill` (`BackfillProjectTranslationsAction`)
lends a project the repository's translations it does not have yet — for every
installed language, enabled or not, so a new language is filled in before
anyone enables it. The repository ships its project content in English alone
today, so on a deploy the backfill lends no translation: what it still does is
give a built-in page with no English the repository's English (below). Its
rules stand for whatever the repository holds. It writes a translation only
when **all** of these hold:

1. the content exists in the database, found by the identity preset
   application uses — a category by `slug`, a rating group by `key`, an option
   by its group's `key` and its own `key`, a tag by `Str::slug()` of its
   English name, a setting by field, a static page by key;
2. that language has no text for the field yet; a non-blank translation is
   never overwritten — not when the repository ships a different one later
   either;
3. the repository has text for that language;
4. the field's English text in the database is exactly the repository's
   English — compared field by field, not row by row, and exactly, with no
   fuzzy matching.

| case | outcome |
|---|---|
| the language has text | `already present` — kept as it is |
| missing, English unchanged, repository has it | `filled` |
| missing, the project rewrote the English | `skipped as customized` — the repository's text translates something the project no longer shows |
| the repository's content has no row in the database, the repository has no text for that language, or the stored translations are not a list | `skipped as unknown` |

The backfill starts from what the repository ships and looks up the one row
that holds each value; that is its whole scope. Content the repository has no
identity for — categories, tags, groups and options an administrator created
— is the project's alone: the backfill neither reads, fills nor counts it, so
its cost does not grow with what administrators create. No category, tag,
group or option is ever created. Static pages have one
addition: a built-in page with no English content in the database at all (a
page a later release adds, or a row saved before pages had content) gets the
repository's English, and with it the translations. That fills a gap and
replaces nothing; from then on the page is the project's. A page's title is
never filled: it is application text.

Settings and content come from the preset the project was set up with
(`active_preset_key`); a project on no known preset gets static pages only.
Each row is re-read under a row lock inside its own transaction before it is
written, so an administrator's edit cannot land between the comparison and
the write.

A second run fills nothing and changes nothing. That is what makes it safe to
run on every deploy. It keeps no record of where a translation came from —
ownership needs none: whatever is in the database is the project's.

### On deploy

Every ordinary deployment runs the backfill after Laravel preparation and any
requested migrations, so it sees the new release's schema, and before the
`current` switch. It logs

```text
backfilling repository-known project translations
Translation backfill: filled X, already present Y, skipped as customized Z, skipped as unknown N.
```

`filled 0` is a normal, successful run. A failing backfill fails the
deployment before the switch.

- **Historical releases.** The deploy script deploys older releases too. It
  asks the release whether it has the command (`artisan list --raw`); a
  release that predates it is deployed without the step.
- **Restore and recovery.** A controlled restore or recovery alignment
  installs the exact code the restored data belongs to and nothing else: it
  never runs the backfill.
- **Rollback.** Nothing to undo. Added language entries and pages are ignored
  by older code, so a deployment that fails its health check and returns to
  the previous release leaves a consistent database.

On a development checkout, run the command after pulling a release that adds a
language or a page.

Nothing in production translates text on its own: Translation Center's AI
suggestions are drafts, and every translation of project content is saved by
an administrator; every translation of the application comes with a release.

## Adding a language

German as the example:

1. Add `de` to `config/locales.php` with its label, native name, flag and
   `enabled_by_default => false`.
2. Add `lang/de/*` — every catalog English has except `admin.php`. Only a
   release can translate the application.
3. Map `de` to `de_DE` in `app/Support/Seo/PostOpenGraph.php`.
4. CI: application parity green.
5. Merge and deploy.
6. Languages page: German is installed and disabled, its project content not
   translated yet.
7. Translation Center, German: Generate missing, review the suggestions, and
   Save all generated — or translate item by item.
8. An administrator enables German.
