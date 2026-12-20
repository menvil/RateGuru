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

What is made for someone else names the plain address, whichever edition the page asking is drawn in
(`LanguagePrefix::plain()`):

- a page's canonical link and `og:url` (`App\Support\Seo\Canonical`, `PostUrl::canonical()`, a game's link and its
  result's) — one canonical link on every page, as before;
- every share: the post's share panel and providers, a game's result;
- the sitemap and robots.txt (`SiteUrl`);
- a mail or in-app notification (`App\Support\Notifications\ChannelWithPlainLinks` wraps the `mail` and `database`
  channels).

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

## Not built yet

Canonical and hreflang links per edition, a sitemap per language, an edition's own feed ranking, and mail and push
links that lead into an edition. Until then every one of them names the plain address.

Nor can analytics tell editions apart yet: a visit's landing path is recorded without its prefix
(`CaptureTrafficArrival`), and a sign-up from an edition's page counts as made elsewhere (`SignupPlace` finds no page at
a prefixed path).
