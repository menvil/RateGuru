# Project Settings

## What ProjectSettings controls

`project_settings` is a singleton table (one row, `id = 1`) that controls:

- `site_name` — displayed in browser title, header brand, and page meta
- `site_tagline` — short descriptor for the project
- `site_description` — longer description (used in future meta tags)
- `object_singular_name` — what a single rated item is called (e.g. "post", "photo", "animal")
- `object_plural_name` — plural form (e.g. "posts", "photos", "animals")
- `upload_cta_label` — text of the upload button (e.g. "Upload post")
- `feed_title` — heading above the main feed (e.g. "Latest posts")
- `static_pages` — the content of each built-in page (about, privacy, cookies, terms, guidelines, copyright, contact) per language; the only source visitors read it from. A page's title is application text (`lang/{locale}/ui.php` `page_titles`), never stored or edited here; a title stored before then stays in the row, unread
- `enabled_locales` — the languages offered to visitors, English always among them; written only from Admin → System → Languages
- `default_theme` — one of `system`, `light`, `dark`
- `default_sort` — one of `hot`, `new`, `top`
- `active_preset_key` — which preset was last applied (informational only)
- `preset_applied_at` — successful one-time preset installation timestamp
- `feature_flags` — JSON object controlling UI visibility
- `sign_in_providers` — JSON object of the social sign-in providers switched on or off (see [Sign-in methods](#sign-in-methods))
- `language_ranking` — JSON object of how the feed and the threads put the visitor's language first (`docs/architecture/language-ranking.md`)
- `guest_votes` — JSON object of whether guests vote and how their waiting votes are shown: the switch, the dashed +1, when the sign-in dialog opens by itself, the taste match and how many days a guest's waiting votes are kept (`docs/architecture/guest-votes.md`); off until an administrator switches it on
- `media_url` — the address pictures and video are served from, as `https://media.example.com`; empty, the public disk's own, which is the site's unless the disk is configured with another. Saving a new one first asks it for a picture the site has, and a site without a picture saves none (`docs/architecture/media.md`, "The media address")
- `media_store` — where the site keeps its pictures and video: `server`, `r2`, `bunny` or `b2`; null, this server's own disks as before there were stores. Nothing in the administration writes it yet. The services themselves are connected on the same tab and kept in `media_stores`, their keys encrypted (`docs/architecture/media.md`, "Stores")

## Installation preset status

Project presets are installed from the server with
`php artisan rateguru:setup`. The Project Settings admin page exposes the
installed preset label (for example, “Nature & travel photography”) and
`preset_applied_at` as read-only status; it cannot apply or replace a preset.
The label is resolved from the stored `active_preset_key`.

This separation is intentional: a preset also synchronizes categories, rating
groups, rating options, and tags, so it is not a normal settings-form operation. See
`docs/admin/project-presets.md` for the command workflow and safety guards.

There is no default-language setting: English is the default language by
system policy (`config/locales.php`).

## Bootstrap defaults

`ProjectSettingsManager::defaults()` is the one bootstrap: every writer that
creates the row — `rateguru:setup`, the default settings seeder, the Project
Settings and Languages pages on an installation without a row — starts from
it, and an installation with no row runs on it. It includes a copy of the
content of every page of `config/static-pages.php` in every language the
repository ships; once stored, the pages are the project's, and a later change
to that file does not reach them (the deploy's translation backfill only fills
what is missing — see `docs/i18n/project-translation-lifecycle.md`).

```text
site_name = RateGuru
site_tagline = Rate anything
object_singular_name = post
object_plural_name = posts
upload_cta_label = Upload post
feed_title = Latest posts
enabled_locales = null (English and the languages enabled by default)
static_pages = config/static-pages.php
default_theme = system
default_sort = hot
active_preset_key = generic
preset_applied_at = null
feature_flags:
  show_comments = true
  show_share_buttons = true
  show_vote_breakdown = true
  show_follow_buttons = false
  show_saved_posts = false
  allow_user_uploads = true
  allow_guest_viewing = true
  endless_feed = true
```

## How to read settings in code

Always use `ProjectSettingsManager`, never query `ProjectSettings` directly:

```php
// Correct
$settings = app(ProjectSettingsManager::class)->current();
$siteName = $settings->siteName();

// Also correct for feature flags
$canUpload = app(ProjectSettingsManager::class)->featureEnabled('allow_user_uploads');

// WRONG — do not do this
$settings = \App\Models\ProjectSettings::first();
$siteName = $settings->site_name;
```

## How to read settings in Blade views

Use `@inject`:

```blade
@inject('settingsManager', \App\Support\Settings\ProjectSettingsManager::class)
{{ $settingsManager->current()->feedTitle() }}
```

Or share via view composer in `AppServiceProvider` (already done for `layouts.app` and `layouts.guest`):

```blade
{{ $projectSettings->siteName() }}
```

## Why not query ProjectSettings directly in Blade

- Missing DB row would crash the view — the manager handles the fallback
- Direct queries bypass the in-memory cache
- Future: the manager is the single caching/invalidation point

## Feature flags

Feature flags are stored in `feature_flags` JSON column:

| Flag | Default | Controls |
|------|---------|----------|
| `show_comments` | true | Comment form and section visibility |
| `show_share_buttons` | true | Share button and share modal |
| `show_vote_breakdown` | true | Vote distribution display |
| `show_follow_buttons` | false | Follow/unfollow UI |
| `show_saved_posts` | false | Saved/bookmarked posts UI |
| `allow_user_uploads` | true | Whether members can create posts: the upload button, and the upload form itself |
| `allow_guest_viewing` | true | Whether guests can see the content: off, the feed, posts, share links and profiles ask to sign in (the legal and contact pages stay open) |
| `guest_actions_open_sign_up` | false | A guest's vote, rating or comment vote opens the sign-up form instead of sign-in, for a browser no account has signed up or signed in with — to try which brings more accounts; the registration funnel shows what opened the dialog and what came of it |
| `feed_votes_under_post` | false | A post card in a feed shows its up and down votes in its bottom row beside comments and sharing, as a post's own page does, and the post takes the card's whole width; off, the votes stand upright at the card's left side |
| `endless_feed` | true | The feed goes on by itself as someone nears its last post; off, it is split into numbered pages (`docs/architecture/performance.md`, "The endless feed") |
| `google_one_tap` | false | Google's own button takes the place of Continue with Google, in the sign-in dialog, on the sign-in pages and in a game's sign-up: it names the visitor's Google account and signs them in in Google's window over the page. A game's Full Result may also let Google offer its sign-in card by itself (**Google's sign-in card**). Needs this site in the Google client's **Authorized JavaScript origins**; the privacy page should name Google sign-in. See [Google's own button](../dev/social-login.md#googles-own-button-over-the-page) |
| `live_updates` | false | A signed-in member's open page shows a new notification on the bell the moment it happens. Needs the live-updates service on the server (`infrastructure/runbooks/live-updates.md`); without it an open page asks the site every 30 seconds instead. See [Live updates](../architecture/live-updates.md) |
| `keep_ip_addresses` | false | Keeps the IP address each member signed up from and the one their latest visit started from, shown to admins in the person's editor (Admin → Users). Off, only the country, the city and a one-way hash of the address are kept — enough to count the accounts sharing an address. Switching it off, or applying a preset, forgets the addresses kept so far. **Update the privacy page first** (below) |

### Before keeping IP addresses

The privacy texts suggested so far (`docs/admin/traffic-sources.md`) end with
"we don't keep your IP address". Before switching `keep_ip_addresses` on,
change that on the privacy page (Project settings → Static pages), for example:
"When you sign up, and each time you come back, we keep the IP address you came
from and the country and city it points to, to protect the site from fake and
duplicate accounts. Only our administrators see it, and it is deleted with your
account." Even off, the site keeps the country and city of where an account was
made and last visited from, and a one-way hash of the address that can't be
turned back into it — worth a sentence too: "We keep the country and city you
signed up and last visited from, worked out from your IP address."

### Security warning for feature flags

**UI flags are not security by themselves.**

A flag that only hides a control does not stop the action behind it: a page
drawn before the change, or a request made by hand, still reaches the server.
A flag that has to stop something is checked where the action happens too.

`allow_guest_viewing` is: switched off, `RequireSignInWhileGuestViewingIsOff`
sends a guest to sign in on those pages and answers nothing to a component
drawn on one before the change.

`allow_user_uploads` is too: switched off, the upload form (`UploadPostForm`)
refuses to open and to submit, so no member creates a post — even from a page
drawn before the pause. Content Studio publishes on its own schedule and is not
paused by it.

## Sign-in methods

The **Sign-in methods** section has one switch per social provider, stored in
`sign_in_providers` as `{"google": true, "facebook": false}`. A provider
missing from it — or the column being null — is on. It is a separate column
from `feature_flags` on purpose: applying a preset replaces the feature flags
and must never switch a way of signing in off.

Email and password sign-in is always on. A provider is **available** only
while its switch is on *and* its keys (`GOOGLE_CLIENT_ID` /
`GOOGLE_CLIENT_SECRET`, `FACEBOOK_CLIENT_ID` / `FACEBOOK_CLIENT_SECRET`) are
set in the server's `.env`; the section says so under a provider whose keys
are missing, and shows how many accounts sign in with each provider.

Unlike the UI feature flags above, switching a provider off is enforced by
the server, not only hidden: its buttons disappear everywhere and its
redirect, callback and connections are refused. Nobody is locked out
silently — see [social sign-in](../dev/social-login.md#switching-a-provider-off).

## Relation to future phases

- **Phase 46**: May convert string labels to translatable JSON or a separate translations table. `ProjectSettings` string fields are designed to be compatible with this migration.
- **Theme implementation**: `default_theme` is stored but CSS theme switching is not implemented in Phase 45.
