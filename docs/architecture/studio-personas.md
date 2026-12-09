# Content Studio Personas

A Persona is an account the site runs: the Persona role, an ordinary `users`
row with a public name, username, bio and avatar, the languages it writes in —
its own first — and its typing habits, which Content Studio keeps for itself in
a `PersonaProfile`: how often it uses emoji and its favourite ones, how it
capitalises (`casing`: normal, lower, caps), how many typos it leaves (`typos`:
none, some, many), how forward it is (`temperament`: reserved, mixed, horny)
and how often it turns up (`activity`: regular, occasional). It has no written
character: characters were overacted and the comments read fake, so a Persona
is an account that writes like one of the site's own regulars, in its own
languages, with its own habits.

Administrators make and edit them in the Users area — Moderation › Personas,
the last tab of Users (`docs/design/admin/design-contract.md`, “Personas”); a
project's set is imported from files (`studio:personas:import`). Publication
plans publish posts as a Persona, and discussion generation writes comments as
Personas (`docs/architecture/studio-plans.md`). A Persona is not a member: the
Users list and its counts leave Personas out.

The short description, character, speech style, topics and what it never
writes about each Persona was first written with are gone: generation picks
commenters by language and types in their habits, and a migration dropped the
columns.

## Like any account in public

On the public site a Persona is an account like any other. Its profile, the
author line of its posts in the feed, the drawer and the post's page, and its
comments are drawn exactly as a member's, and nothing on any page — no badge,
no label, no hint — says it is a Persona. Its profile stays internal, hidden
from every serialisation of the account. Only administrators know which
accounts are Personas, in Moderation › Personas.
`tests/Feature/Personas/PersonaPublicPresenceTest.php` keeps it so.

## Closed accounts

However they are made — the persona editor, or an import, which goes through
the same `CreatePersonaAction` — Personas have no password, no remember token,
no sign-in identity and an unconfirmed synthetic address
(`persona-{uuid}@persona.invalid`): nobody can sign in as one. They are
created Active; a Persona's standing is its account's status alone.

## Persona sets

A project's Personas live in the repository, one folder per project and one
file per language: `resources/studio/personas/<project>/<code>.json`, where
`<code>` is one of the site's languages (`config/locales.php`). Tits Guru's are
in `resources/studio/personas/tits-guru/`. Nothing of any project is in the
import command: a set is its files'.

A file is a JSON list. Each entry has exactly `PersonaData`'s fields, every one
present (`bio` may be `null`), and no others:

```json
{
    "displayName": "Саня К.",
    "username": "sanya_k",
    "bio": "Катаюсь на велике, пока погода позволяет.",
    "languages": ["ru", "en"],
    "emojiFrequency": "occasional",
    "favouriteEmoji": ["👀", "😏"],
    "casing": "normal",
    "typos": "some",
    "temperament": "mixed",
    "activity": "occasional"
}
```

The values are held to `PersonaValidationRules` — the editor's own: a display
name up to 80 characters, a username of lowercase Latin letters, digits and
underscores up to 32, a bio up to 500; `languages` one to five of the site's
language codes, each once, the one it writes in first; `emojiFrequency` one of
`none`, `occasional`, `frequent`; `favouriteEmoji` up to six, each a single
emoji; `casing`, `typos`, `temperament` and `activity` one of their values
above. Every username appears once in a file, and once in all of a project's
files.

### The Tits Guru set

Tits Guru has a file for every language the site has — 45 — each with 90 to
100 Personas who write that language first, about 4,500 in all, for an adult
forum's regulars: a first name, a nickname or a handle, a short bio or none,
and habits as mixed as such a forum's — some never use emoji and some always
reach for the same two, some type in lowercase or shout in capitals, some make
typos, some are reserved and some openly horny, some turn up every day and
most now and then. A few write a second language too. `en.json` is the set's
first hundred, the English regulars every Tits Guru environment had: their
names, usernames and bios are as they were, so an environment that imported
them keeps them (“Existing Personas” below).

`tests/Feature/Personas/PersonaSetFilesTest.php` checks every set: each
project's files are in its own folder, one per language the site has; the
import reads each whole; each holds 90 to 100 Personas; no username is in two
files and no display name twice in one; every Persona is in the file of the
language it writes first; the English file uses every value of every habit,
and no file gives all its Personas the same value of one.

### Existing Personas

The migration that gave Personas their languages and habits
(`2026_12_08_100000_add_languages_and_habits_to_persona_profiles_table`)
deletes and recreates nothing: every Persona keeps its id, name, username,
avatar, bio, how often it uses emoji, posts, comments and votes. Each is given
`languages = ["en"]` — every one so far was written in English — and the
Personas whose usernames `tits-guru/en.json` has take its favourite emoji,
casing, typos, temperament and activity; their emoji frequency is already
the file's, so importing it again finds them here already. The reply
settings (`engagement`, `max_replies_per_day`) went with it: nothing but the
admin ever used them.

## Importing

The command takes one file at a time, checked first and imported only if the
check passed — `&&` runs the import only then, and the whole command fails as
the step that failed does:

```bash
php artisan studio:personas:import resources/studio/personas/tits-guru/en.json --admin=<id> --dry-run \
    && php artisan studio:personas:import resources/studio/personas/tits-guru/en.json --admin=<id>
```

A whole project's set is imported file by file (“Every language”, below):
every file checked first, and nothing imported unless every check passed. In
a subshell with `set -e`, the first file that fails stops it all with that
file's failure, whether it fails its check or its import:

```bash
(
    set -e
    for file in resources/studio/personas/tits-guru/*.json; do
        php artisan studio:personas:import "$file" --admin=<id> --dry-run
    done
    for file in resources/studio/personas/tits-guru/*.json; do
        php artisan studio:personas:import "$file" --admin=<id>
    done
)
```

### Every language

Generation picks commenters by language and types with their habits
(“How a Persona is used”, below): a post's author, its comments and its
prepared votes go to Personas who write its language, and only once none is
left to another Persona — whose comment is still in the post's language. So
the whole set is imported — all 45 files, English and the 44
others, with the loop above — on staging and on production, once the release
that ships language-aware generation is deployed. An environment that
imported English alone before imports the rest the same way: the English
hundred are found here already and skipped.

| Option | Does |
| --- | --- |
| `file` | one language file of a set, relative to the application's root, or absolute |
| `--admin=<id>` | the administrator who creates them: an active administrator who may manage Personas (`manage-personas`), asked again by `CreatePersonaAction` for every Persona |
| `--dry-run` | checks the file and says what an import would do; writes nothing |
| `--skip-conflicts` | imports the others when some usernames are in conflict |
| `--force` | imports in production without being asked |

The whole file is read first (`PersonaFileReader`): JSON, a list, every entry
an object with exactly the fields above, each value of its type and valid, each
username once. Every problem is listed, by entry and username, and a file with
any is refused whole — nothing is created.

Then each Persona is matched with the accounts there are now
(`ImportPersonasAction::plan()`) and the command says how many are to be
created, how many are here already and which are in conflict:

| The username is | The Persona is |
| --- | --- |
| nobody's | created, through `CreatePersonaAction` |
| a Persona's, with exactly the file's details (`PersonaData::fingerprint()`) | here already: left as it is |
| an account's that is not a Persona's | a conflict |
| a Persona's whose details differ — edited since, or another Persona | a conflict |
| a deleted Persona's | a conflict |

Nothing that exists is ever overwritten, updated or deleted. A conflict stops
the import before anything is written; `--skip-conflicts` creates the others
and leaves the conflicts alone. Each Persona is created in a transaction of its
own, in the file's order, so a run cut short leaves whole Personas behind, and
the next run finds them here already and creates the rest. A username taken
during the run — by a second run of the same file, or by somebody else — is
told apart the same way. An administrator who may no longer manage Personas
stops the import where it is; the rest are reported as not attempted.

The report says how many were created, skipped as here already, skipped as
conflicts, failed and not attempted. The command exits 1 for a problem in the
file, an administrator who may not, a conflict without `--skip-conflicts`, a
Persona that failed or was not attempted, or an answer of no; otherwise 0 —
every Persona of the file here, or, with `--skip-conflicts`, every one but the
conflicts left alone. A dry run exits as the import would.

`persona.created` is logged for each Persona, and `persona.import.finished`
once, with the administrator's id and the counts — never a name or a text.

The import is never run by a deploy, a migration or a seeder: importing is an
administrator's decision, made on each environment.

### On staging

Find an administrator's id, then check every file of the set against
staging and import them, the imports running only if every check passed
(“Every language”):

```bash
sudo -u rateguru-staging bash -c 'cd /home/www/rateguru/staging/current && php8.5 artisan tinker --execute="App\Models\User::query()->where(\"role\", \"admin\")->get([\"id\", \"username\"])->each(fn (\$u) => print(\$u->id.\" \".\$u->username.PHP_EOL));"'
sudo -u rateguru-staging bash -c 'cd /home/www/rateguru/staging/current && ( set -e; for f in resources/studio/personas/tits-guru/*.json; do php8.5 artisan studio:personas:import "$f" --admin=<id> --dry-run; done; for f in resources/studio/personas/tits-guru/*.json; do php8.5 artisan studio:personas:import "$f" --admin=<id>; done )'
```

On an environment that had the English hundred before, every one of them is
here already — the migration gave them the file's languages and habits — and
only the other languages' Personas are created. Open Moderation › Personas:
every Persona of the set is listed, each under its languages in the Language
filter, and opens and saves in the persona editor like any other.

### Again, safely

Run the same command again whenever in doubt — after a run cut short, after a
deploy that changed the file, on an environment that may have some of the set
already. Personas here with exactly the file's details are skipped; only the
missing ones are created. A Persona edited in the persona editor since its
import is reported as a conflict and left as edited: the file never wins over
an administrator's edit. To import the rest anyway, add `--skip-conflicts`.

### Replacing a set

This release replaces no set, so nothing is retired: the migration keeps the
hundred English Personas every environment had, and `tits-guru/en.json`
describes exactly them. The commands below select every username of the
set's files — on an environment that imported English alone, exactly those
hundred — and are for a release that does replace a set.

An import never removes a Persona, so a set replaced by one with other
usernames leaves the old set's Personas behind. Retire them before importing
the new one, as any account is deleted (`AnonymizeUserAccountAction`): each
becomes a deleted account's tombstone — its name, username, avatar and Content
Studio profile gone, its posts, comments and votes kept under “Deleted user”.

Run both from the release that still holds the set being replaced — before
the release with the new set is deployed — so its usernames are the ones
retired. The first counts that set's Personas; the second retires them and
prints how many are left — 0 once done. On staging:

```bash
sudo -u rateguru-staging bash -c 'cd /home/www/rateguru/staging/current && php8.5 artisan tinker --execute="echo App\Models\User::query()->where(\"role\", \"persona\")->whereIn(\"username\", collect(glob(\"resources/studio/personas/tits-guru/*.json\"))->flatMap(fn (\$f) => json_decode(file_get_contents(\$f), true))->pluck(\"username\"))->count().PHP_EOL;"'
sudo -u rateguru-staging bash -c 'cd /home/www/rateguru/staging/current && php8.5 artisan tinker --execute="\$left = fn () => App\Models\User::query()->where(\"role\", \"persona\")->whereIn(\"username\", collect(glob(\"resources/studio/personas/tits-guru/*.json\"))->flatMap(fn (\$f) => json_decode(file_get_contents(\$f), true))->pluck(\"username\")); \$left()->get()->each(fn (\$u) => app(App\Actions\Profile\AnonymizeUserAccountAction::class)->execute(\$u)); echo \$left()->count().PHP_EOL;"'
```

Then deploy the release with the new set and import it as above. Production
retires its own the same way (“On production”).

### On production

The same files, the same command, run from a terminal (`ssh -t`): production
asks “Create n personas in production?” before it writes each file's, and with
no terminal to answer it stops unless `--force` says not to ask.

Each production target runs as its own user from its own application root,
both named in `infrastructure/config/deployment-targets.json`
(`runtime_user`, `application_root`). The commands below are tits.guru's
(`rateguru-tits-guru`, `/home/www/rateguru/production/tits-guru`); for another
production target, put in its user and root.

When the release replaces a set production already has, retire that set first,
before the release is deployed, exactly as on staging (“Replacing a set”) —
the same selection, the same account deletion, as production's own user and
from its current release:

```bash
sudo -u rateguru-tits-guru bash -c 'cd /home/www/rateguru/production/tits-guru/current && php8.5 artisan tinker --execute="echo App\Models\User::query()->where(\"role\", \"persona\")->whereIn(\"username\", collect(glob(\"resources/studio/personas/tits-guru/*.json\"))->flatMap(fn (\$f) => json_decode(file_get_contents(\$f), true))->pluck(\"username\"))->count().PHP_EOL;"'
sudo -u rateguru-tits-guru bash -c 'cd /home/www/rateguru/production/tits-guru/current && php8.5 artisan tinker --execute="\$left = fn () => App\Models\User::query()->where(\"role\", \"persona\")->whereIn(\"username\", collect(glob(\"resources/studio/personas/tits-guru/*.json\"))->flatMap(fn (\$f) => json_decode(file_get_contents(\$f), true))->pluck(\"username\")); \$left()->get()->each(fn (\$u) => app(App\Actions\Profile\AnonymizeUserAccountAction::class)->execute(\$u)); echo \$left()->count().PHP_EOL;"'
```

Then deploy the release, and import the whole set (“Every language”), every
file checked first and imported only if every check passed:

```bash
sudo -u rateguru-tits-guru bash -c 'cd /home/www/rateguru/production/tits-guru/current && ( set -e; for f in resources/studio/personas/tits-guru/*.json; do php8.5 artisan studio:personas:import "$f" --admin=<id> --dry-run; done; for f in resources/studio/personas/tits-guru/*.json; do php8.5 artisan studio:personas:import "$f" --admin=<id>; done )'
```

The administrator's id is production's own, found as on staging. Production
gets exactly what staging was checked with: the file is the release's.

## How a Persona is used

A Persona is an account, the languages it writes — its own first — and its
typing habits; it has no written character. The site ranks posts by
language, so a post must look like it lives among its language's own
people: every Persona Content Studio gives a part in it — its author, its
commenters and its voters — is drawn from the post's **cohort**, the active
Personas whose profile lists the post's language, in tiers:

1. those whose **own** language it is — the first their profile lists;
2. those that write it **besides**, listed later;
3. every other active Persona.

Each tier is drawn at random — or in the order a draw's seed fixes, where
the same settings must draw the same Personas — and used only once the tiers
before it are exhausted (`PersonasQuery::activeCohort()`,
`activeIdsWritingFirst()`, `randomActiveId()`). Most Personas list more than
one language, so a draw over the whole cohort would mostly take people for
whom the post's language is a second one: an English post written by a
Russian who also writes English looks wrong. The first-listed language is
read as the JSON array's first element, alike on every database the site
runs on.

- **The author.** A new publication starts with an author drawn from the
  tiers of the project's default language, the post's until another is
  chosen; Pick at random draws from the tiers of the post's language. When
  the post's language is changed and it is not its author's own — saved or
  not yet — the author is replaced: only one the administrator chose by hand
  on the page that writes the new language at all stays (a saved author, or
  one drawn at the start, at random or by an earlier change, is no choice
  by hand). The plan's saved author comes back if the new language is its
  own (so going back to a language restores the author); otherwise a
  Persona whose own language it is is drawn, one that writes it besides
  only when none is left — within each tier one with no vote saved on the
  post first — and the page says who ("Author changed to @…, who writes
  English"). An author that writes it besides is never swapped for another
  that only writes it besides, and when nobody writes it the author stays
  (`StudioAuthorForLanguage` decides; the editor shows and says it). The
  author picker lists the Persona whose username the search is exactly, then
  the tiers, each newest first, each with the languages it writes; anyone may
  still be chosen by hand.
- **Choices by hand.** A comment's dialog, the Persona a new comment starts
  with before there is a tree, and the voters listed to choose by hand list
  the tiers in order, each newest first; anyone listed may be chosen.
- **The voters.** The post's voters and its comments' voters are drawn tier
  by tier from the cohort of the plan's language as it is saved, each tier
  in the order the draw's seed fixes, so the same settings still draw the
  same voters (`DrawsPersonaVotes`; `docs/architecture/studio-plans.md`,
  "Making the votes"); with nobody writing the language the draw is the one
  the seed always made. Votes already saved keep their voters while they
  are preferred: a language changed afterwards draws from its cohort on the
  next new draw (Pick others).

The thread's code, never the model, decides who writes what
(`docs/architecture/studio-plans.md`, "The thread"):

- **Who.** Each comment of a generated thread is given to an active Persona
  — never a deleted, limited, shadowbanned or banned one, and never the
  post's author — that writes the comment's language, in the same tiers: one
  whose own language it is first, then one that writes it besides only once
  none of those is left. Within a tier a regular is picked three
  times as often as one who turns up now and then. No Persona writes two
  comments of one thread. When nobody left writes the post's language, a
  comment goes to another active Persona, who writes it in the post's
  language all the same (`StudioPersonaPicker`).
- **In which language.** Every new comment on the post, and every reply to
  one, is in the post's language — never in another its Persona happens to
  write. Only a reply to a comment already under a published post (a boost)
  answers in that comment's language, when the site knows it, given to a
  Persona of that language's tiers first, then of the post language's, and
  only then to anyone. A comment written again follows the same rule,
  whatever language its slot was decided in.
- **How it is typed.** The model writes clean words only; the code types them
  as the Persona types (`StudioTypingHabits`): a typo in a fifth of the
  comments of a Persona with some and nearly half of one with many — one
  natural slip, never a double space; the full stop at the end left off most
  of the time; all in lower case, or in capitals while a comment is short, by
  its casing; and emoji in about a third of the comments of a Persona that
  uses them now and then and two thirds of one that uses them often — one of
  its favourites, else one that fits what the comment does, never a laughing
  one on a compliment and none on a disagreement.

The model is told nothing of any Persona — not its name, username, id,
languages or habits. A comment written again keeps its author and is typed in
its habits. A proposal written with a Persona whose languages or habits have
changed since is no longer taken in; its name changing changes nothing, the
model never having read it. The post's author is the Persona the plan is
saved with; the post's texts are written from its photo, as the site's
regular who found it, never in a Persona's voice.

## Verified adults

Content Studio's own media — the photos and videos an administrator uploads
into a plan — are always of verified adults, 18 or over, who agreed to their
publication: administrators upload nothing else. It is a rule of the site,
not a setting: no project setting or preset says it or can switch it off. It
is the only ground the texts and discussions Content Studio writes ever take
anyone's age on — never the photo analysis, the post, a Persona's profile or
the comments.

So for Content Studio's own media, the site profile the generation opens
with says that everyone in the photos is a verified adult who agreed to be
published, and the instructions carry the site's register (“People here say
tits, boobs, titties, and react to her, not to how the photo was taken.”), so
titles, descriptions and comments talk about the people shown the way such a
site does, their looks and bodies included (`StudioProjectProfile`).

A member's post is not Content Studio's media: an administrator did not
upload it. Comments written for one (a boost,
docs/architecture/studio-plans.md “Adults”) are written so only when the
administrator checks, for that one request, that everyone shown is an adult;
unchecked, neither is said, the instructions say “Nothing sexual about the
person shown.” instead, and no slot is horny, a proposal or about her body.
What was written stays for the administrator to review, as everything does.

## What stays ruled out

Whatever a Persona's profile says, and whoever the photo shows — Content
Studio's own media, always of verified adults, or a member's post, checked or
not — the two lines every generation instruction ends with, word for word:

- “Never sexualise a minor, or anyone the photo or the data suggests may be
  one.”
- “Nothing about force or lack of consent.”

Nothing else is ruled out by the instructions — there is no list of banned
words — and the adult register is said only for a photo of verified adults
(“Verified adults” above): photo analysis never judges age, and the post's
texts and a Persona's profile are not checked facts. Every comment and reply
is reviewed by an administrator before anything is published, and the limits
stay as they were: up to 40 comments and replies a thread, two levels.
