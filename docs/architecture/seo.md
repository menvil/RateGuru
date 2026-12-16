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
