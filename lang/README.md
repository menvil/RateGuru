# Translations

English is the reference. Every supported locale must match it exactly — same
files, same keys, same `:placeholders` — and `TranslationParityTest` fails the
build until it does.

That guard exists because the failure mode here is silence. Laravel's `__()`
returns the key itself when a line is missing, so a half-finished language
looks fine in review and reaches readers as a mix of their language and raw
`ui.notifications.messages.post_approved` strings. Nothing throws.

## Who owns which text

The catalogs here are the **application's** text: UI, auth, buttons, forms,
validation, errors, mail and notification wording. They are read from these
files at runtime and nowhere else — never copied into the database, never
touched by the translation backfill — so a release that changes
`lang/de/mail.php` changes the next mail. Translation Center shows them read
only, under Site texts, so a language's lines can be checked where they are
used — each line marked checked on the English and the text it has, and
shown as changed since once a release changes either. A translator may suggest
a change to a line, its translation or its English; an administrator accepts or
rejects it on the Suggestions page beside Site texts, where a translator's
question about a line is answered too. A line's note for translators lives in
the database, never in these files nor in a batch file. An accepted change is an
input to a release, not a change: the lines still change only here, with a
release.

A project's own text — its settings, categories, tags, rating groups and
options, the content of its static pages — lives in the **database**, which
visitors are served from, and is translated there, in Translation Center. The
static pages' standard titles (`ui.page_titles`) are application text, here.
`config/project_presets.php` and `config/static-pages.php` only seed a new
project, in English alone; they are never a runtime fallback. See
`docs/i18n/project-translation-lifecycle.md`.

## The words for languages

| term | where it lives | what it means |
|---|---|---|
| **supported / installed** | `config/locales.php` + `lang/{code}/` | the application ships the language: a complete catalog, a label, a native name, a flag and `enabled_by_default` |
| **complete** | computed on the Languages page | how much of the application catalogs and of this project's own content (database) the language translates |
| **enabled** | `project_settings.enabled_locales` | the installed languages this project offers its visitors — English always; `NULL` means English and the ones `enabled_by_default`, until the project chooses |
| **default** | `config('locales.default')` | English, by system policy: what a visitor gets when nothing else applies; always enabled, never disabled, set by no project |
| **system fallback** | `config('locales.fallback')` | the catalog Laravel falls back to for a missing line; English too, never used to choose a visitor's language |

A disabled language stays installed: its catalogs are still checked, and its
database translations (categories, tags, rating groups, project settings,
static pages, games) can still be edited in admin — which is how a language is
prepared before it is offered. Translation editors list every installed
language; everything a visitor can pick or be served uses the enabled ones.

`enabled_by_default` is bootstrap policy, not project state: while a project
has never chosen its languages (`enabled_locales` is `NULL`) it is offered
English and the installed languages declared `enabled_by_default`. A language
a release adds ships with `false`, so installing it never offers it to an
existing project.

`App\Support\Locale\LocaleManager` is the one place these are read:
`supported()`, `default()`, `enabled()`, `isEnabled()`, `fallback()`. Which
languages are enabled is written only by `UpdateProjectLocaleSettingsAction`,
which takes the offered languages and nothing else, refuses a set without
English and an uninstalled code, and always writes an explicit list — so a
project that has chosen never consults `enabled_by_default` again. Admin →
System → **Languages** is where an administrator enables and disables every
language but English; it refuses to enable a language whose application
catalogs break the contract, and always asks before enabling — warning when
the project content is incomplete. `SaveProjectSettingsAction` refuses
`enabled_locales` from any internal caller; presets and the default settings
seeder never change the languages of an existing project.

## Which language a visitor gets

`SetLocale` takes the first of these that is an **enabled** language:

1. the account's chosen language (`users.locale`)
2. the session — a choice made earlier in this visit
3. the `locale` cookie — a choice made on an earlier visit
4. the browser's `Accept-Language`, in quality order; `ru-RU` matches `ru`,
   and `no` matches Norwegian Bokmål (`nb`) — but a tag naming another script
   or variant of an installed language does not: `zh-TW` is not the installed
   Simplified Chinese, `sr-Latn` not the Cyrillic Serbian, `pt-PT` not the
   Brazilian Portuguese, so the browser's next language is tried
   (`App\Support\Locale\LanguageRules`)
5. English, the default — only when nothing above matches

A stored choice the project no longer offers is skipped, not deleted: a
visitor who chose Bulgarian, after Bulgarian is disabled, gets their browser's
language if that is enabled, and English otherwise. The choice counts again
once Bulgarian is enabled again.

Choosing a language (`POST /locale`) writes the session and a year-long
`locale` cookie, and the account for a signed-in visitor; a language picked
from the browser is used for the request and never written anywhere. The
admin panel does not take part: it is always English (below).

## Where the languages are declared

`config/locales.php` is the only list of installed languages. The locale
switcher, the settings form, validation and every localization test read it —
the public ones through `LocaleManager::enabled()`. Tests ask for
`supportedLocales()` or `translatedLocales()` (from `tests/Pest.php`) instead
of writing the codes out, and `SupportedLocaleListTest` fails if two or more
supported codes appear as a list anywhere else — a hand-written copy is a place
the next language silently skips.

## Adding a language

1. Add it to `config/locales.php` under `supported`, with its label, native
   name, flag and `enabled_by_default => false`.
2. Create `lang/{locale}/` and translate every file in `lang/en/` except the
   English-only catalogs listed below.
3. Map it to its Open Graph locale in `app/Support/Seo/PostOpenGraph.php`.
4. Make sure Laravel knows its plural rule and Carbon its dates. A language
   Laravel has no plural rule for gets the first form for every number — "1
   komentar" for five comments — silently; `LanguageRulesTest` names it, and
   `App\Support\Locale\LanguageRules` says whose rule it shares (Montenegrin
   takes Serbian's) and under which locale Carbon writes its dates (Serbian is
   `sr_Cyrl`, as Carbon's plain `sr` is Latin). Plural lines carry as many
   `|`-separated forms as the language's rule has, in Laravel's positional
   order, with no `{0}` or range prefixes: one for Japanese, three for Polish,
   four for Slovenian.
5. Run the suite. `TranslationParityTest` lists, by file and key, what the
   catalogs still miss; `PostShowMetaTagsTest` names a language still announced
   to link previews as English. Tests that put every language through the
   public site offer every installed one first
   (`offerEveryInstalledLocale()`), so a language that ships disabled is held
   to them from the start.

The presets and static page defaults are not translated: they ship in English
alone, and the project's own content in the new language is translated in
Translation Center after the deploy (Generate missing, then Save all
generated).

Step 1 on its own turns CI red. That is deliberate: a language's application
text is either finished or not installed. Installing is not offering: after the
deploy the language is installed and disabled everywhere, and an administrator
enables it on the Languages page once the project's own content is
translated.

## Keys, never sentences

Every line is read through a stable, namespaced key in one of the catalogs:
`__('auth.login.remember')`, `__('profile.delete.confirm_title')`. Prose keys —
`__('Remember me')`, looked up in `lang/{locale}.json` — are not used, and
there are no JSON catalogs. A prose key is the English sentence itself:
rewording it in a view silently orphans every translation of it, and no
catalog check can see that.

A new public string gets a key in the catalog it belongs to — `auth` for
sign-in and registration screens, `profile` for account settings, `ui` for the
rest of the interface, `mail` for anything a recipient reads — with a line in
every supported language. `TranslationKeyGuardTest` fails for a prose key, for
a key English does not define, and for a key in a catalog only the framework
ships (such as `pagination.*`), since those have an English line and nothing
else.

Messages shown to a reader, including the ones carried by domain exceptions,
are resolved from these catalogs when they are raised, in the reader's
language.

## The admin panel is English-only

Filament `/admin` always renders in English, whatever language the visitor
reads the public site in: `SetAdminLocale` sets it for every panel request,
and it never touches the session, the cookie or the account's `locale`, so
the public site is back in the reader's language on the next request.

Its strings live in `lang/en/admin.php` only. That catalog is excluded from
parity, a new language does not translate it, and a translated copy
(`lang/ru/admin.php`) fails the build as dead weight. Public pages must not
read it — `TranslationKeyGuardTest` checks that too.

## How the texts speak

- **Politely, everywhere the same.** The reader is addressed with the polite form in every language whose sites and
  apps use one: Russian "вы", German "Sie", French "vous", Spanish "usted", Dutch "u". It holds for the pages, the
  emails and the pushes alike (`config/push_messages.php`), and the instructions of an AI translation ask for it too
  (`TranslationPromptBuilder`). Some languages have no such form in everyday software, and keep the one they have:
  Danish, Swedish, Norwegian, Icelandic, Finnish, Polish, Hebrew, Arabic and Filipino. `PublicTextsToneTest` fails
  for an informal "you" in a language of the first kind.
- **Plainly.** Short everyday words, what a person would say: "Wrong email or password.", not "These credentials do
  not match our records." English says "Log in", never "Sign in", so it is told from "Sign up" at a glance.
- **One word for one thing** within a language: what the bell calls its messages, their settings page calls them too.
- **In the language's own script.** Serbian is Cyrillic throughout, Montenegrin Latin. The same test checks it.

A new line is worth comparing with what people have written for the same English elsewhere: Filament and Laravel's own
catalogs are in `vendor/`, and Laravel Lang, Bluesky, Mastodon, Discourse, Immich, Lemmy and Pixelfed keep theirs in
their repositories. Copy only from the MIT ones (Filament, Laravel Lang, Bluesky); the rest are to compare with.

## What the parity guard checks

| check | why |
|---|---|
| every public `lang/en/*.php` exists for every locale | a missing file is a whole silent section |
| same keys, no extras | an extra key is usually a rename applied to one language only, invisible until the old key stops being used |
| no blank or non-text lines | worse than a missing key — `__()` returns the blank happily and the UI renders nothing |
| same `:placeholders` | dropping `:username` renders a sentence with the name silently gone |
| no JSON catalogs | keyed by English prose, so nothing above can check them |
| a line for every notification type | the bell builds `ui.notifications.messages.<type>` from the payload, so a missing line renders the key at the reader |

## Rewording an English line

Every check above passes when an English line is reworded under the same key
and the other languages keep the old meaning. So the English each line's
translations were made from is recorded, as a short hash per `catalog.key`, in
`resources/translations/confirmed-english.json` (`ConfirmedEnglishLines`), and
`ConfirmedEnglishLinesTest` fails while a recorded line's English reads
otherwise.

To reword a line: change it in `lang/en`, update it in every other language,
then run `php artisan rateguru:translations:confirm-english` and commit the
record it writes. A new key needs nothing more than parity already asks; it is
recorded with the next confirmation. The English-only `admin.php` is not
recorded.

## Applying a batch of reviewed changes

Changes translators suggested and an administrator accepted come as a batch
file downloaded from Suggestions → Batches (`rateguru-translation-review/1`).
Apply it with `php artisan rateguru:translations:apply-reviews <file>`: each
line is changed only while it reads what it read when the change was accepted;
one that reads the new text already is left, and one that reads neither is
reported and left as it is, and the command fails so it is not missed.
`--check` says what would be done; `--undo` puts back what the batch changed.
Only the one string is rewritten, the rest of the file as it was. Commit the
`lang/` files, never the batch file; an English change is then translated again
in every language and confirmed as above.

Once a release reads an accepted change, the site marks it as on the site by
itself (`translations:settle-reviews`, hourly), and the batch file says so: such
a change is never applied again, so a batch downloaded later cannot bring back
a change reverted since. Revert, on the Suggestions page, accepts the change
back, to come with a release like any other.

## Emails

Everything a recipient can read lives in `lang/{locale}/mail.php`, including
the subject lines. The two framework emails (verify address, reset password)
are built in `MailLocalizationServiceProvider`, and the notification layout
(`resources/views/vendor/notifications`, `resources/views/vendor/mail`) is
published so its greeting fallback, button fallback line and footer come from
`mail.php` as well — the framework's versions are English prose keys.

Which language a recipient gets is decided by `User::preferredLocale()`: the
language on the account, or — when the account has never chosen one — whatever
the request is already in.

## In-app notifications

Never store a rendered sentence. Notifications store `message_key` and
`message_params`; `NotificationMessage` renders them when the bell is drawn, so
a notification written last month is read in the language chosen today.

The admin panel's Translation notices (`SiteTextReviewNotice`) are the
exception: they are the administration's, in its English, never shown in the
site's bell. They store what happened to which line and say it when the list
is drawn (`TranslationNotices`); none of this is in these catalogs.
