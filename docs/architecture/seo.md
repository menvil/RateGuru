# Search engines

What search engines are told about the site's pages: which ones to keep out
of their index, what to never fetch, and what each page is called.

## Indexing

A page is kept out of the index by the `X-Robots-Tag` header, which
`SendRobotsTag` adds to the response once the page has been drawn
(`App\Support\Seo\Indexing`). A header works the same for the site's
layouts, Filament and any response that is no page at all.

- **Not production.** Every response gets `noindex, nofollow`. Staging and a
  local copy are never anyone's search result.
- **Pages for one person, or only for members.** These get `noindex, follow`
  (`Indexing::PRIVATE_ROUTES`):
  - signing in, signing up and the password pages;
  - the account pages;
  - Saved posts, Recently deleted and the Notifications settings;
  - the admin.
  - **Game results.** A shared game result is made to be shared, not found:
    the game's own page is indexed instead.
- **The feed with a choice in its address.** Search, a category, a tag, a
  sort, the content mode, rating filters or the following feed get
  `noindex, follow`. Every combination would be the feed again under another
  address. A page number alone is still the feed (`Indexing::FEED_FACETS`).
- **Profiles that aren't worth a result.** A profile is indexed only when all
  of these hold (`Indexing::profileIsIndexable`):
  - the account is active;
  - it has at least one published post;
  - it is past its first seven days;
  - the site still trusts it (`trust_level` of 1 or more). Every account
    starts trusted, and moderation takes the trust away.

  Most sign-ups that never post, the bots above all, stay out. The page
  decides this itself while it is drawn, through `Indexing::leaveOut()`.
- **A language edition not in search.** Every page of an edition that is
  not in search gets `noindex, follow` (`Indexing::atEditionOutOfSearch()`,
  `SearchableEditions`). An edition enters search fully translated and leaves
  only after a grace period short of it, or at once when its language is
  withdrawn (`docs/architecture/language-editions.md`, "Search").
- **A post its author deleted after it was public** answers `410 Gone`, so
  search engines drop it at once. The `posts.show` route binds trashed posts
  for this, `PostShow` refuses them, and the Gone page is no arrival: the
  traffic capture leaves its request alone (`CaptureTrafficArrival`), so no
  paid click, visit or view is counted for it. A post
  that is hidden, rejected or awaiting review, or deleted before it was ever
  public, still answers `404`, as before.

`follow` stays on, so a page left out still leads crawlers to the posts and
profiles it links to.

### robots.txt

`/robots.txt` is a route (`RobotsTxtController`), not a file, so it follows
the environment. Like the web manifest, it sits outside the web middleware:
a crawler gets no session, no cookie and no visit for it. The noindex header
comes from global middleware (`SendRobotsTag`), so these too, the push
routes, the admin and a redirect a guard returns early all carry it anywhere
but production.

- **Production** keeps crawlers only off addresses that are never pages:
  - shares on their way to a provider;
  - notification opens;
  - the admin.

  A page left out of the index must still be fetchable, or its noindex
  header is never seen.
- **Anywhere else**, nothing is fetched (`Disallow: /`).

Links that lead away from the site carry `rel="nofollow"`: the share buttons
of a post and of a game's result, and a member's own website on their
profile, which is also marked `ugc`. A game's onward links lead to the site's
own posts and games, so crawlers follow them.

## Titles and descriptions

Every title ends with the site's name. The home page's title is the name
and the tagline (`App\Support\Seo\PageMeta`). A page gives its own part in
one of three ways:

- Livewire's `->title()`;
- the view's `title` section;
- the guest layout's `title` attribute.

Titles that already name the site, a post's or a game's, are left as they
are.

The layout's descriptions are one line of plain text, at most 160
characters. Pages that write their own meta give none to the layout: a post's
is cut to the same 160 (`PostOpenGraph::searchDescription()`), and a game's is
the description its editor wrote, as long as `GameGeneralRules` lets it be.

- **Home page.** The project's own site description, or its tagline. Both
  are translated in Translation Center.
- **Profile.** The member's bio, or `seo.profile.description`.
- **Static pages.** `seo.pages.{page}`.
- **A post without a description.** Its title and `seo.post.description`, so
  each one differs from the next (`PostOpenGraph::searchDescription`). Its
  share card keeps the shorter fallback, since the card shows the title
  beside it.

The page-type texts live in `lang/*/seo.php`, in every language the site
ships. Tabs and search results read the page in the visitor's language.

## Canonical addresses and share cards

Every page names one canonical address and carries one share card. A page that
writes its own — a post's (`canonical_post_url()`, `PostOpenGraph`), a game's,
a shared game result — says so with the `own-share-meta` section, and the layout
writes none. Any other page gets the site's (`layouts/partials/share-meta`), the
sign-in pages drawn in the guest layout too:

- **Canonical.** The page's path alone (`App\Support\Seo\Canonical`). A page
  number stays, so each page of the feed or of a profile's posts is a page of
  its own; every choice of the visitor's — search, tags, sort — goes, so those
  all point at the page itself. At a language edition's address (`/de/…`) it
  is the edition's own while the edition is in search, and the plain address
  while it is not; a post names its own language's edition, a game its
  plain address (`docs/architecture/language-editions.md`, "Search").
- **Languages.** While a language edition is in search, a page links its
  languages with `<link rel="alternate" hreflang>`: the plain address as `en`
  and as `x-default`, and the page in each edition in search
  (`Canonical::alternates()`). A post, a game and a page left out of the index
  link none.
- **Card.** `og:type` website, the page's title and description, the
  page's plain address (`Canonical::plainUrl()`) and the site's own picture
  (`share.open_graph.fallback_path`), with a large-image Twitter card.
- **What the site is.** The home page's first page also carries schema.org
  JSON-LD: the site (`WebSite`) and the organisation behind it with its logo
  (`Organization`), from `SiteStructuredData`. It is encoded so nothing in the
  site's name can close its script.

**Adult content.** A post's page carries `<meta name="rating" content="adult">`
unless the post is known to be safe (`ContentRating::Sfw`): nudity and a post
not rated yet both stay out of SafeSearch.

## Links crawlers follow

Crawlers follow links, not clicks:

- A post card's title is a link to the post's own page. A plain click still
  opens the post's panel, as anywhere on the card; a click with a modifier key
  opens the page itself — in a new tab if asked — and leaves the panel shut.
- The pagination is links too (`vendor/livewire/tailwind.blade.php`): each
  page's own full address — Livewire's paginator path has no leading slash, so
  a relative one would lead nowhere off the home page — with
  `rel="prev"`/`rel="next"` on the arrows. A click still turns the page in
  place, and an arrow takes no second click or Enter while the first is on
  its way (`aria-disabled` while loading).

## Sitemap

`/sitemap.xml` is an index of files under `/sitemaps/` (`SitemapController`,
`SitemapQuery`). Each lists the pages of one kind that search engines may
index, by the same rules the pages keep themselves:

- `pages` — the home page and the static pages;
- `games` — the live games, while games are on;
- `posts-N` — the published posts, each with its picture as an image entry
  and its publication date as `lastmod` (a vote touches a post's row, and a
  date that always moves is one search engines stop reading);
- `profiles-N` — the profiles worth a result (`Indexing::profileIsIndexable()`,
  asked of the database);
- `pages-de`, `profiles-de-N` — for each language edition in search
  (`SearchableEditions`), its home page, static pages and profiles at its own
  addresses (`docs/architecture/language-editions.md`, "Search"); an edition
  not in search has no files, and asking for one keeps nothing. A post is
  listed once, at its canonical address.

A posts or profiles file holds at most 5,000 addresses — they are what grows;
the games, counted in dozens, are one file. Each is built at most once an
hour, a file asked for that does not exist included, and only a count is read
for a numbered file past the last; the index lists only files with something
in them. A request that misses while another builds the same file waits for it
(a lock per file) and takes what it wrote. A file kept as missing that the index
then lists is dropped as the index is built, so the address it gives answers. Responses are `Cache-Control: no-cache`, so a crawler or proxy asks
again each time and gets the server's hour-old copy, never its own. Every address is on the site's
own origin (`app.url`, `SiteUrl`; a post's is its canonical), whatever host a
crawler asked. A file is kept per state of the switches that decide it —
guests viewing the site, games on, the language editions offered — so turning
one off takes its pages out at once. While
guests cannot view the site, only the static pages are open to a crawler, so
the index lists only `pages`, without the home page. Like `robots.txt`, the
sitemap sits outside the web middleware: no session, no cookie, no visit.
`robots.txt` names it in production.
