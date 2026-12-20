# Language editions

Every language the site offers besides English can have an edition of its own: the same site at an address with the
language in front of its path — `/de/`, `/de/posts/12`, `/de/u/anna`. An edition and the interface language are two
separate things:

- the **edition** is the prefix: which side of the site a page belongs to — the links it keeps, and later its own
  feed, posts and comments;
- the **interface language** is the visitor's own: the one they chose, on every address.

`App\Support\Locale\LanguagePrefix` holds the rules below; `App\Http\Middleware\ReadLanguagePrefix` applies them to a
request.

## The switch

The whole feature sits behind **Project settings → Feature flags → Language editions at /de/…**
(`project_settings.feature_flags.language_editions`, `LanguagePrefix::SWITCH`). It is off on every installation until
an administrator switches it on. While it is off:

- every prefixed address answers **302** to the plain one, its query kept;
- no link carries a prefix;
- the site behaves exactly as it does without editions.

## Which languages have an edition

A language has an edition while the switch is on, the project offers the language (Admin → System → Languages,
`LocaleManager::isEnabled()`), and it is not the default (`LanguagePrefix::hasEdition()`). English, the default, is the
plain address.

| Address | Answer |
|---|---|
| `/de/…`, German offered, switch on | the German edition's page |
| `/en/…` | **301** to the plain address, query kept: English's edition is the plain address |
| `/es/…`, Spanish installed but not offered | **302** to the plain address, query kept: it may be offered again |
| any installed language's prefix, switch off | **302** to the plain address, query kept |
| `/xx/…`, no installed language | just a path: not found |

Only a page asked for (GET, HEAD) is redirected. A form sent to such an address — from a page drawn at an edition
since switched off or withdrawn, a sign-out among them — is served at its plain address in place, with its token
checked as anywhere: a redirect would bring it back as a page asked for, without what it sent. A route that takes no
prefix finds no page there either.

No redirect ever depends on the visitor's language, and a shared `/de/…` link is never sent anywhere because of who
opens it.

## The interface language on an edition's page

`App\Http\Middleware\SetLocale` decides, first match wins, among the languages the project offers:

1. the account's language (`users.locale`);
2. the session's (`locale`), a choice made earlier in this visit;
3. the `locale` cookie, a choice made on an earlier visit;
4. at an edition's address, the edition's language;
5. the browser's `Accept-Language`;
6. English.

So a visitor whose language the site knows reads every address in it, an edition's too: a member who chose Russian
reads `/de/…` in Russian, and the page is still the German edition — its links stay at `/de/`. A visitor with no saved
choice — a newcomer, a crawler — reads an edition entirely in its language, whatever their browser asks for. Entering
through `/de/` writes nothing: not the account, not the session, not the cookie. The language is never inferred from
the visitor's country or IP address. An account created on an edition's page takes the language its owner was reading,
as an account created anywhere does — through Google or Facebook too: the provider's callback is a plain address, so the
edition and the language being read are kept in the session as the visitor leaves for the provider
(`App\Support\Auth\ProviderRoundTripLanguage`) and used only for the way back and for an account the callback creates.
They are not a choice of language: `SetLocale` never reads them, and a visitor who comes back without signing up has
saved nothing.

## The language switcher

`POST /locale` saves the choice as before — session, a year-long cookie, the account. Chosen on an edition's page, it
also moves the visitor to the same page in the chosen language's edition: `/de/x?y=1` to `/fr/x?y=1`, and to `/x?y=1`
for English (`LanguagePrefix::afterChoosing()`). Chosen at a plain address, the visitor goes back to it, plain.

## Links stay in the edition

Every link a page drawn at an edition generates to a page that takes a prefix carries it, so a visitor who came in
through `/de/` stays in the German edition while browsing. A Livewire update keeps the page's edition: the component's
snapshot carries it (`LanguagePrefix::MEMO`, `App\Livewire\Hooks\SupportLanguagePrefix`), and the snapshot is signed,
so an update cannot be moved to another language's edition; a language that has lost its edition since is served
plain.

What is shared names the plain address, whichever edition the page asking is drawn in (`LanguagePrefix::plain()`):
`og:url` (`Canonical::plainUrl()`, `PostUrl::shareable()`), the post's share panel and providers, a game's link and
its result's. Whoever opens a share reads the site in their own language. What search engines are told is below
(*Search*); what a mail or a push leads to, under *Mail and push*.

## Which addresses take a prefix

A route takes a prefix when its group says so (`LanguagePrefix::ROUTE_ACTION`, in `routes/web.php` and
`routes/auth.php`): the pages a visitor reads and the forms on them — the feed, a post, a profile, medals and
leaderboards, a game and its results, the static pages and the contact form, the notification settings, the account
pages, and signing in, signing up, resetting and confirming a password, logging out — with a provider too, up to the
provider: starting its round trip, Google's sign-in button, and connecting, disconnecting or confirming with one from the
profile. Their way back leads into the edition they started from.

Never prefixed, and not found at a prefix:

- the admin, and the pages only administrators and moderators open (a game's preview, withdrawn media);
- Livewire's endpoints and scripts, the built assets, stored files, the API, `/up`;
- `robots.txt`, the sitemaps, the web manifest;
- the language switch, what a page's script reports (visit signals, pushes and their receipts, installing the app,
  the member's time zone, the cookie choice);
- a share on its way to a provider;
- a provider's callback, the address registered with it, and the signed confirmation link a mail carries.

A new route takes no prefix until it is put in such a group.

## How a prefixed request is served

`ReadLanguagePrefix` is global middleware, so it runs before routing, after the trusted proxies have settled the
scheme and host. For an edition it mounts the prefix as the request's base URL, the way an application installed under
a folder is served: the router, the route names, `request()->is()` and the route cache read `/posts/12`, while
`url()`, `fullUrl()`, the paginator, the address kept to return to after signing in and the session's previous address
keep `/de/posts/12`. Until the page is found, the server's `REQUEST_URI` names the plain path as well: the route cache
matches a copy of the request read again from it (`CompiledRouteCollection`), and without that a cached route table
finds no page at a prefix. Once the route has matched it is the address as it came in again
(`ReadLanguagePrefix::routed()`), so a copy of the request made later — a form request, `duplicate()` — names the same
full address as the request itself, though its own path, read from the server alone, keeps the prefix in front. Generated links start from the site's root again (`URL::forceRootUrl()`), and `URL::formatPathUsing()` puts
the prefix back on the ones that lead to a page taking it. A prefixed request that matches a route taking no prefix is
not found (a `RouteMatched` listener in `App\Providers\LanguagePrefixServiceProvider`). Once the response is out, the
request and the URL generator are plain again.

A relative route (`route(..., absolute: false)`) on an edition's own request is the path within the site, without the
prefix — Laravel takes the request's base URL off it — and becomes the page's address again when `url()` or
`redirect()->to()` turns it back into one. On a Livewire update, whose request has no base of its own, the same route
carries the edition, so a path a page draws for the browser to keep — a sign-up's way back — is taken from the absolute
address instead. Laravel takes those letters off without looking where the segment ends, so on an edition's page a route that takes
no prefix and whose path begins with the edition's code (`/dev/…` at `/de/`, `/visit/…` at `/vi/`) is generated
absolute.

## Search

An edition enters search only when its language is fully translated (`App\Support\Seo\SearchableEditions`), as the
admin's translation screens measure it:

- the application's catalogs complete, as the Languages page holds them (`TranslationCatalogInspector`);
- every text of the project's content translated (`ProjectTranslationCompleteness`), and none made from English it no
  longer has — Translation Center's Needs update (`OutdatedProjectTranslationsQuery`);
- every site text there, and none checked once and left as it was while its English moved on (`SiteTextReviewStatus`:
  the English changed since the check, the language's text did not). A line never checked passes.

Reading that takes the whole project's content and every catalog, so it is worked out at most every ten minutes and
kept in the cache, by the languages offered. A reading stands for its first ten minutes; until it is an hour old, a
page that finds it older still takes it and has the next one worked out after its response, one at a time
(`Cache::flexible()`; a refresh that dies gives up its lock after two minutes). A reading missing altogether — the cache
flushed by a deploy, the languages offered changed, an hour without a page — is worked out by one page under a lock
while the others wait up to three seconds and take what it kept; one that waits longer goes by the editions the last
reading left in search (`editions_in_search`) rather than read everything too, and with no reading ever made, by none.
Offering or withdrawing a language begins a new offering of languages: no reading of an earlier one is taken again —
not even of the same languages, offered again — and the Languages page has the new one worked out after its response.
A page asks the cache twice, for the offering and for its reading; nothing is read while the switch is off.

Once in, an edition leaves search only after its language has been short of fully translated for a grace period
without a break — 7 days, `editions.search_grace_days` in `config/locales.php`
(`App\Actions\Languages\KeepEditionsInSearchAction`). An English text changed or added takes every edition short of
fully translated until its translations are made; without the grace, search engines would see each edition's noindex,
alternates and its posts' canonicals come and go with every such edit. A gap closed in time is forgotten, and the
next one starts the grace afresh. A language withdrawn leaves at once, with no grace — its addresses no longer serve an
edition — and offered again it enters only fully translated, as a new edition does. While the switch is off no edition is offered and nothing is read; switched on again, the editions pick up
where they were. Which editions are in search, since when, and since when each has been short of translated is kept in
the `editions_in_search` table rather than the cache, which a deploy may flush. One reading writes it at a time,
under one lock for the table, and a reading or a withdrawal begun in an earlier offering of languages writes nothing:
it would take out of search an edition a newer one entered. A withdrawal that waits its turn too long is finished by
the next reading, or the next warm-up — a reading of no language besides English too.

An edition not in search is still served, but its pages answer `X-Robots-Tag: noindex, follow`
(`Indexing::atEditionOutOfSearch()`), name the plain address as canonical, and appear in no sitemap and no hreflang.

| Page | Canonical on an edition offered | hreflang |
|---|---|---|
| the feed, a static page, a profile, a leaderboard or medal — every page whose canonical the layout writes | its own address: `/de/`, `/de/about`, `/de/u/anna` | the plain address as `en` and as `x-default`, and the page in each edition offered — on the plain page and on each offered edition's alike |
| a post | the edition of the post's own language (`posts.language`) while that edition is offered, the plain address otherwise — on every edition it is read at | none |
| a game, a game's result | the plain address | none |

The editions name themselves because they will grow posts and comments of their own. A post has no alternates: it is
the same text in every edition, so its one canonical — its language's edition — stands for all of them, and
alternates would name copies of one page as translations of it. A game keeps its plain canonical: whether a version is
wholly written in a language would have to be read from its frozen snapshot, which is more than a canonical is worth
now. A page left out of the index — a private page, the feed with a choice in it, a profile below the bar — names no
alternates.

The sitemap lists, for each edition offered, files of its own: `pages-de` (its home page and static pages) and
`profiles-de-1` on, a file's worth at a time as the plain ones are. A post is listed once, at its canonical address;
a game at its plain one. Per-language files rather than alternates inside the existing ones: every address of an
edition would need an entry of its own either way, and files of their own keep each file's size, its lock and its
hour as they are. The editions offered are part of a file's cache key, so an edition that stops being offered leaves
the sitemap at once.

## The edition's feed

An edition's feed ranks as the "own language first while fresh" feed does (`docs/architecture/language-ranking.md`),
with the edition's language in place of the viewer's: fresh posts in German first at `/de/`, then fresh English ones,
then the rest — whoever reads it, in whatever interface language, and whether or not ranking by language is on for the
site, since that is what makes the feed the edition's. It ranks with the saved ranking settings — the fresh windows,
Hot's floor, a strong post in another language every so many places — even while ranking by language is off for the
site. The plain feed keeps the ranking it had. With few posts in the
edition's language, the edition's feed reads much like the plain one.

## Mail and push

A mail or an in-app notification leads into the edition of its recipient's own language
(`App\Support\Notifications\ChannelInRecipientsEdition` wraps the `mail` and `database` channels): a member whose
language has an edition gets `/de/…` links, whichever edition the person whose action sent it was reading. English, a
language without an edition, a recipient with no language and the switch off give the plain addresses. The signed
confirmation link a mail carries is plain, as its route never takes a prefix.

A push opens into the edition of the language it was written in: its open is the plain signed address it always was
(`/push/open/{delivery}`), and the page it leads on to is put in the edition at the moment it is opened, so the switch
and the editions of then decide. A rematch push leads on into the edition of the language its game was played in.

## Analytics

A visit's landing path — an arrival's, a paid click's — is the path the request came in at, its edition's prefix in
front (`ReadLanguagePrefix::pathAsItCameIn()`), so a journey shows `/de/posts/12` for a visitor of the German edition.
The reports group by the landing's route (`landing_key`), which an edition's page shares with its plain one, so they
count both together, as before. Where a path is matched to a page — the place a sign-up was made (`SignupPlace`), the
admin's check of a paid link (`CaptureTrafficArrival::takesPaidClickAt()`) — an edition's address is its plain page's
at a prefix.

## Not built yet

A game's canonical per language, a thread's comments in the edition's language first, and a report that splits a
landing by edition. The edition's own posts and comments are still to come.
