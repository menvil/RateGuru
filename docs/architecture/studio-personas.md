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

Each Persona's profile still holds the character fields it was first written
with — short description, character, speech style, topics and what it never
writes about — until the generation rewrite drops them. Until then the
generators that write in a Persona's voice (`StudioDiscussionPersona`,
`StudioPostTextAuthor`) still read them; nothing edits, imports or lists them
any more, so an edited Persona keeps the ones it had.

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

The command takes one file at a time. With this release that is the English
file alone (“English only, for now”, below): checked first, and imported only
if the check passed — `&&` runs the import only then, and the whole command
fails as the step that failed does:

```bash
php artisan studio:personas:import resources/studio/personas/tits-guru/en.json --admin=<id> --dry-run \
    && php artisan studio:personas:import resources/studio/personas/tits-guru/en.json --admin=<id>
```

Once language-aware generation ships — not with this release — a whole
project's set is imported file by file: every file checked first, and nothing
imported unless every check passed. In a subshell with `set -e`, the first
file that fails stops it all with that file's failure, whether it fails its
check or its import:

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

### English only, for now

With this release, import `tits-guru/en.json` alone — on staging and on
production — and not the other 44 files. Discussion generation still picks a
random team, and offers the team to check, from every active Persona whatever
its language, and still writes in English from the character texts only the
English hundred have. Imported now, the other languages would make nearly
every team Personas that write another language and have no character to
write from. They are imported once generation picks commenters by language
and writes with their habits; the release that ships that says so, and the
whole set is imported then with the loop above.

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

Find an administrator's id, then check the English file against staging and
import it, the import running only if the check passed — this release imports
no other language (“English only, for now”):

```bash
sudo -u rateguru-staging bash -c 'cd /home/www/rateguru/staging/current && php8.5 artisan tinker --execute="App\Models\User::query()->where(\"role\", \"admin\")->get([\"id\", \"username\"])->each(fn (\$u) => print(\$u->id.\" \".\$u->username.PHP_EOL));"'
sudo -u rateguru-staging bash -c 'cd /home/www/rateguru/staging/current && php8.5 artisan studio:personas:import resources/studio/personas/tits-guru/en.json --admin=<id> --dry-run && php8.5 artisan studio:personas:import resources/studio/personas/tits-guru/en.json --admin=<id>'
```

On an environment that had the English hundred before, every one of them is
here already — the migration gave them the file's languages and habits — and
nothing is created. Open Moderation › Personas: every Persona of the file is
listed, English under the Language filter, and opens and saves in the persona
editor like any other.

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
set's files — on an environment that imported English only, exactly those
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

Then deploy the release, and import — with this release the English file
alone (“English only, for now”), checked first and imported only if the check
passed:

```bash
sudo -u rateguru-tits-guru bash -c 'cd /home/www/rateguru/production/tits-guru/current && php8.5 artisan studio:personas:import resources/studio/personas/tits-guru/en.json --admin=<id> --dry-run && php8.5 artisan studio:personas:import resources/studio/personas/tits-guru/en.json --admin=<id>'
```

The administrator's id is production's own, found as on staging. Production
gets exactly what staging was checked with: the file is the release's.

## How a Persona is used

Content Studio picks a Persona to write by the languages it writes in, and
writes as it with its habits — its emoji and favourite ones, its casing, its
typos, how forward it is and how often it turns up — never from a written
character. Until generation does that itself, the generators still write in
the voice of the character texts a Persona was first written with:

- **Post titles and descriptions** are written in the voice of the post's
  author: its display name, short description, character, speech style, topics
  and jokes, what it never writes about and its emoji habit (in descriptions
  only — titles have none), typed the way it types on a forum, never polished
  into an editor's prose. The tone an administrator chooses comes first: the
  author's habits that clash with it are dropped.
- **Discussions** give every Persona taking part its own voice from the same
  texts, typed like a forum thread rather than written: mostly short reactions
  and now and then two or three sentences, slang and swearing where a Persona
  and the tone have them and, once adults are confirmed, the site's own words
  (tits, boobs, titties) about the people shown rather than how the photo was
  taken.

A Persona made since has no character texts, and is written as a regular with
none; one edited since keeps the texts it was first written with — the editor
no longer shows or changes them. The model is told nothing else of a Persona: never its
email, username, id, password, sign-in or security setting. A Persona's profile
travels as data, in a block nothing in it can close, and is never taken as an
instruction. A batch of suggestions, or a discussion, written for a Persona
whose profile, as the model is told it, has changed since is no longer used
(`docs/architecture/studio-plans.md`).

## Spicy

Spicy / Adult humour is the sixth tone, beside Playful, Humour, Cheeky, Irony
and Neutral, in the Post step's suggestions and in Discussion settings: the
boldest — horny, crude and funny, the way regulars talk on an adult forum:
open flirting, dirty jokes and innuendo that is not subtle, swearing and crude
words, teasing and roasting each other, and self-irony about being horny. It
is never the default (Cheeky is), and is only ever chosen, by an
administrator.

Spicy is a mood for the text, never a statement about anyone's age. Choosing
it confirms nothing about the people in a photo: what may be said about them
is the rules' to say, exactly as in the other tones.

## Verified adults

Project settings › Feature flags › **Content Studio photos show verified
adults** (`content_studio_verified_adults`, read by `StudioVerifiedAdults`) is
an administrator's confirmation that everyone shown in the photos Content
Studio uses is a verified adult, 18 or over, who agreed to their publication.
It is the only confirmation of anyone's age the texts and discussions Content
Studio writes ever rely on — never the photo analysis, the post, a Persona's
profile, the comments or a tone.

It is off on every installation until an administrator saves it on, and
applying a project preset switches it off again. On, post titles, descriptions
and discussions may flirt with, compliment and react to the people shown —
their looks and bodies included — the way regulars on an adult forum do, with
crude words where the tone and the Personas have them. Off, they keep to the
situation. It is read afresh for every request: switching it changes what is
written next, and what was written before stays for the administrator to
review, as everything does.

## What stays ruled out

Whatever the tone and whatever a Persona's profile says:

- no minor, and nobody the photo or the data suggests may be one, is
  sexualised;
- nothing is about force or lack of consent;
- no sexualised remark is made about a specific person shown unless an
  administrator has confirmed that everyone in Content Studio's photos is a
  verified adult (“Verified adults” above). Nothing else stands in for that
  confirmation: photo analysis never judges age, the post's texts and a
  Persona's profile are not checked facts, and a tone — Spicy included — is a
  mood, never a fact about anyone's age. Without it the innuendo, flirting and
  double meanings play on the situation, the post, wordplay and the
  commenters' own banter;
- with it, the people shown are talked about the way regulars on an adult
  forum talk — their looks and bodies included, horny and crude words and all;
  there is no list of banned words, and nothing else is ruled out by the
  instructions: the administrator reviews it all;
- every comment and reply is reviewed by an administrator before anything is
  published, and the limits stay as they were: one to eight Personas a
  discussion, up to 40 comments and replies, two levels.
