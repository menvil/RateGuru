# Search engines

What search engines are told about the site's pages: which ones to keep out
of their index, what to never fetch, what each page is called and what it is,
which address is its one, and which show what is not safe for work.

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
  `noindex, follow`, on the home page and on the SFW feed alike. Every
  combination would be the feed again under another address. A page number
  alone is still the feed (`Indexing::FEED_FACETS`).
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
  all point at the page itself. The number is the page shown: a list asked for
  a page past its last shows the last (`ShowsAPageThatExists`), names that
  one and is left out of the index, so `/?page=99` is never a copy of it in
  search results. At a language edition's address (`/de/…`) it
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

## What a page is

Besides the home page's site and organisation (above), schema.org JSON-LD says
what two kinds of page are, encoded as every page's is so nothing in a title or
a name can close its script (`StructuredData`):

- **A post** (`PostStructuredData`) is a `SocialMediaPosting`: its canonical
  address, its title, its picture, when it was published, its language, who
  posted it — their name, @username and, while the account is active, their
  profile — and its votes and comments as interaction counters. It is
  `isFamilyFriendly` only when it is known to be safe.
- **A profile worth a search result** (`ProfileStructuredData`,
  `Indexing::profileIsIndexable`) is a `ProfilePage` about a `Person`: their
  name, @username, picture, own words, and how many posts and followers they
  have — what the page shows, so not when the account was opened. Its first
  page alone says so, as the home page's does; a profile below the bar says
  nothing.

## Adult content

A page that shows a picture not known to be safe for work — NSFW, or not
rated yet, since a doubtful case is NSFW — carries the RTA label
(`App\Support\Seo\AdultContent`), and a page that shows only safe pictures,
or none, does not:

- **In its head:** `<meta name="rating" content="RTA-5042-1996-1400-1577-RTA">`.
  Google reads it as `adult` and keeps the page out of SafeSearch; parental
  and network filters read the RTA label to block it.
- **In its headers:** `Rating: RTA-5042-1996-1400-1577-RTA`, for the filters
  that read no page.

`SendContentRating` adds both.

Only what the page draws decides: a post card (the feed, a profile, Saved
posts), a post's own page, a shared result, and a game's pictures
(`x-games.picture`) — the pair on screen, and the next one, which the page
holds out of sight to fetch it ahead. A post without a picture, and a picture
only prepared, such as the cover of a game whose pair is on screen, label
nothing. Both labels are added once the page is drawn whole, so a
picture drawn after the page's head counts too. So the home page in its NSFW
default is labelled, the SFW feed and `?mode=sfw` are not, and the static
pages never are. A label on the whole site would keep its safe pages out of
SafeSearch too.

The label is the page's as it was asked for, which is what search engines and
filters read. What a visitor then opens on it — a later pair of a game,
another page of the feed — is drawn into the same page and does not relabel
it: a game that starts with safe pairs and comes to one that is not later is
unlabelled at its address.

## The SFW feed

`/sfw` (`FeedPage::SFW_ROUTE`) is the feed of what is known to be safe at an
address of its own, so search engines index it beside the home page and can
show it where adult results are filtered out — `?mode=sfw` is a choice in the
home page's address and is left out:

- It shows SFW posts whatever the visitor chose — and, as in every mode, an
  author signed in sees their own posts too
  (`docs/architecture/content-rating.md`) — and keeps SFW as their choice in
  the browser, as a link with `?mode=sfw` does. Choosing another mode on it
  takes the visitor to the home page, which shows that mode.
- It names itself as its canonical address, has a title and description of
  its own (`seo.sfw_feed`), and links its later pages at its own address
  without naming the mode.
- It is listed in the sitemap's `pages` file while it has a published post to
  show, and is left out of the index until then, and every page links to it by an ordinary link, at the foot of the
  menu.
- It carries no adult label for a guest or a search engine, as it shows them
  nothing that is not known to be safe; only an author who sees their own post
  that is not gets the label with it.
- A paid click lands on it, and an arrival on it is recorded, as on the home
  page (`CaptureTrafficArrival::SITE_ROUTES`).

## One address per page

A page asked for at a second address is sent to its one address for good
(301) by its path, on the host it was asked on, its query exactly as it was
sent — a signed link's signature reads it so (`RedirectToCleanAddress`) —
before anything else reads the request:

- through the front script: `/index.php`, `/index.php/about`;
- with a slash at its end: `/about/`, `/posts/7/`.

The address sent to starts with exactly one slash, whatever was asked: a
browser reads `//name/…` as an address on the host `name`, and
`/index.php//name/` would lead there.

Only a GET or a HEAD is sent on; a form's POST is answered where it was sent.
A post's address holds only an id a post can have — a number without a
leading zero that fits in the key (`Post::ROUTE_KEY_PATTERN`) — so `/posts/abc`,
`/posts/07` or a number past the key's range is not found before the database
is asked, and its share address likewise.

## Links crawlers follow

Crawlers follow links, not clicks:

- A post card's title is a link to the post's own page. A plain click still
  opens the post's panel, as anywhere on the card; a click with a modifier key
  opens the page itself — in a new tab if asked — and leaves the panel shut.
- The pagination is links too, in an endless feed as well, where it is in the
  page but out of sight (`docs/architecture/performance.md`, "The endless
  feed"; `vendor/livewire/tailwind.blade.php`): each
  page's own full address — Livewire's paginator path has no leading slash, so
  a relative one would lead nowhere off the home page — with
  `rel="prev"`/`rel="next"` on the arrows. A click still turns the page in
  place, and an arrow takes no second click or Enter while the first is on
  its way (`aria-disabled` while loading).

## Sitemap

`/sitemap.xml` is an index of files under `/sitemaps/` (`SitemapController`,
`SitemapQuery`). Each lists the pages of one kind that search engines may
index, by the same rules the pages keep themselves:

- `pages` — the home page, the SFW feed while it has a post, and the static pages;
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
