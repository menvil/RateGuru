# RateGuru Admin v2 Design Contract

This contract defines the visual and interaction rules of the RateGuru admin (Admin v2). It is the admin's
counterpart of [`docs/design/design-contract.md`](../design-contract.md), which governs the public site. The two
are separate design systems on purpose: they share the Inter typeface and nothing else.

Every value below was taken from the reference files, not invented — for the screens migrated so far, from the UI
kit and the earlier deliveries of the admin prototype. Where production deliberately departs from them, the departure
is listed under [Deviations from the reference](#deviations-from-the-reference).

## Source of truth

The authoritative visual and UX references are:

| File | What it defines |
|---|---|
| [`reference/original/RateGuru-Dev-UI-Kit.html`](reference/original/RateGuru-Dev-UI-Kit.html) | Foundations, every component with a stable reference ID, measurements, tokens and rules |
| [`reference/original/RateGuru-Admin.html`](reference/original/RateGuru-Admin.html) | The full admin prototype: shell, navigation and every screen (Dashboard, Posts, Comments, Reports, Users, User edit, Categories, Tags, Rating groups, Rating group edit, Project settings, Languages, Translation Center, Translation AI, Media diagnostics, the Content Studio section: Publications & plans with the publication editor, Personas with the persona editor, Reply rules, Reply log and Action queue, and the Growth section: Games with the game editor — General, Content with Results, Flow with each flow's goal, Versions, Traffic, Value and Analytics — and its playable previews, Traffic sources with its Report, Campaigns, Value, Spend, Sources and Logs, Experiments with the experiment editor and its periods, Analytics, and the media picker) |
| [`reference/original/RateGuru-Admin-v4.html`](reference/original/RateGuru-Admin-v4.html) | The fourth delivery of the admin prototype, which Growth → Games — the game editor's General, Content with Results, Flow, Versions, Traffic, Analytics and Preview, and the Library — was built against. Superseded; kept as it was delivered, so a screen built on it can still be compared with what it was built from |
| [`reference/original/RateGuru-Admin-v3.html`](reference/original/RateGuru-Admin-v3.html) | The third delivery of the admin prototype, which Content Studio's Publications & plans with the publication editor, Action queue and Personas with the persona editor were built against. Superseded; kept as it was delivered, so a screen built on it can still be compared with what it was built from |
| [`reference/original/RateGuru-Admin-v2.html`](reference/original/RateGuru-Admin-v2.html) | The second delivery of the admin prototype, which Categories, Tags, Rating groups, Project settings, Posts, Comments, Reports, Users and Media diagnostics were built against. Superseded; kept as it was delivered, so a screen built on it can still be compared with what it was built from |
| [`reference/original/RateGuru-Admin-v1.html`](reference/original/RateGuru-Admin-v1.html) | The first delivery of the admin prototype, which Languages and Translation Center were built against. Superseded; kept as it was delivered, so a screen built on it can still be compared with what it was built from |

Rules for the reference files:

- They are kept byte for byte as delivered. Do not format, minify or edit them; a test pins their checksums. A
  new delivery replaces a file and its checksum together, in a change of its own; the delivery it replaces is
  kept beside it under its own name.
- They are self-unpacking bundles. Open them in a browser to view them; the readable source is inside, gzip
  compressed. They are references, not code: nothing from their runtime, data or React-like structure is used
  in production.
- When this document and a reference disagree, the reference wins unless the difference is listed as a
  deliberate deviation below.
- A screen already migrated keeps the delivery it was built from as its reference until it is reviewed against the
  current prototype; a screen migrated from now on is built from the current one.

Production builds the same design with Laravel, Filament, Livewire, Blade, Alpine and Tailwind:

| Piece | Location |
|---|---|
| Filament theme entry | `resources/css/filament/admin/theme.css` (registered with `->viteTheme()`) |
| Tokens | `resources/css/filament/admin/tokens.css` (`--rg-admin-*`) |
| Component CSS | `resources/css/filament/admin/components.css` (`.rg-admin-*`), which imports the building blocks from `kit/` and each screen's own rules from `screens/`, one subject to a file |
| Blade components | `resources/views/components/admin/ui/*` (`x-admin.ui.*`) |
| Live developer kit | `/admin/dev/ui-kit` (`App\Filament\Pages\AdminUiKit`), local and testing only |

## Separation from the public design system

| | Public UI | Admin v2 |
|---|---|---|
| Tokens | `--rg-*` in `resources/css/theme.css` | `--rg-admin-*` in `resources/css/filament/admin/tokens.css` |
| Components | `x-ui.*` | `x-admin.ui.*` |
| Developer kit | `/dev/ui-kit` | `/admin/dev/ui-kit` |
| Colour scheme | dark and light themes | light only |

Admin code never uses `x-ui.*`, `--rg-*` public tokens or `resources/css/theme.css`; public code never uses
`x-admin.ui.*` or `--rg-admin-*`. A test guards both directions.

Reusable admin components never hard-code Tailwind palette colours (`bg-gray-50`, `text-gray-600`,
`border-gray-200`, …). Colour comes from an `--rg-admin-*` token through a `.rg-admin-*` class, so a redesign
changes one file.

The admin CSS is additive. Every Admin v2 rule is scoped to a `.rg-admin-*` class; nothing restyles Filament's
own `.fi-*` components, so the existing screens keep their design until each one is migrated. The theme file
holds the only rules that touch Filament's own elements, all unlayered: a fix carried over from the old inline
stylesheet (pointer cursor on toggles, selects and file pickers — the frameless records-per-page chooser it
also carried went with the last Filament table), and one that fits Filament into the Admin v2 shell (hiding Filament's own sidebar overlay, which the shell
replaces). Because the theme compiles Tailwind
from `app/Filament` and `resources/views/filament`, utilities those views already used but Filament's prebuilt
stylesheet lacked now take effect as written.

## Foundations

### Colour (FND-01)

Ink and greys carry the interface. Colour appears only where it means a status. No gradients, no brand hue
besides ink, no colour on large surfaces. Text on a tint always uses the dark shade of the same hue.

| Token | Value | Use |
|---|---|---|
| `--rg-admin-gray-0` | `#FFFFFF` | card surface |
| `--rg-admin-gray-50` | `#F6F7FB` | app ground, sunken, hover |
| `--rg-admin-gray-100` | `#F3F4F9` | pill surface, segmented track |
| `--rg-admin-gray-200` | `#E1E4EB` | hairline, progress track, pressed text action |
| `--rg-admin-gray-300` | `#CACFD8` | strong border, “—” empty value |
| `--rg-admin-gray-400` | `#99A0AE` | edited-field border, info icons on ink; the reference's tertiary text colour (production text uses `--rg-admin-text-tertiary`, below) |
| `--rg-admin-gray-500` | `#7A818E` | ghost icon buttons, focus ring |
| `--rg-admin-gray-600` | `#525866` | secondary text, nav icons |
| `--rg-admin-gray-950` | `#0E121B` | ink: strong text, primary buttons, toasts |

Text tokens:

| Token | Value | Contrast on white / app ground |
|---|---|---|
| `--rg-admin-text-strong` | `#0E121B` (gray-950) | 18.73:1 / 17.50:1 |
| `--rg-admin-text-secondary` | `#525866` (gray-600) | 7.13:1 / 6.66:1 |
| `--rg-admin-text-tertiary` | `#68707D` (production; reference gray-400 `#99A0AE`) | 5.00:1 / 4.67:1 |
| `--rg-admin-text-inverse` | `#FFFFFF` (gray-0) | on ink |

Tertiary text deliberately departs from the reference; see
[Tertiary text contrast](#tertiary-text-contrast). Other semantic aliases:
`--rg-admin-surface-app|card|sunken|hover|pill|inverse|pressed`, `--rg-admin-border-default|strong|changed`.

### Status colours

| Tone | Background | Foreground | Dot | Meaning |
|---|---|---|---|---|
| success | `#E1FBEC` | `#1E6447` | `#21C06C` | healthy, published, saved |
| warning | `#FFFAEC` | `#7D5D17` | `#FD8549` | awaiting action, missing |
| danger | `#FFEBEC` | `#6E1A22` | `#E5484D` | failed, rejected, critical |
| info (admin addition) | `#EEF2FB` | `#2D4373` | `#2D4373` | system activity and unsaved AI output only |
| due time | — | `#7A4520` | — | ages past their threshold, “Required”, unsaved counts |

The info tint adds `--rg-admin-status-info-border` `#C9D5EE`, `--rg-admin-status-info-field` `#F4F7FD` (an
unsaved AI draft's field) and `--rg-admin-status-info-cell` `#FAFBFE` (its cell). The danger tint adds
`--rg-admin-status-danger-row` `#FFFBFB`, the faint ground of a critical row (Media diagnostics). Data colours: track
`#E1E4EB`, progress ink, complete `#21C06C` (only at 100%), missing `#FD8549`, invalid `#E5484D`, running
`#2D4373`.

### Typography (FND-02)

One family, Inter, falling back to `ui-sans-serif`. Eight sizes, three weights.

| Role | Size / line | Weight | Tracking |
|---|---|---|---|
| title | 24 / 32 | 500 | −0.02em |
| stat | 20 / 28, tabular | 500 | −0.02em |
| dialog title, workspace name | 16 / 24 (22) | 600 | −0.01em |
| card title, UI labels, nav, tabs | 15 / 20 | 500 (400 for nav and tabs) | −0.01em |
| body | 14 / 22 | 400 | — |
| meta | 13 / 18 | 400 | — |
| hint, badge | 12 / 16 | 400 (500 badge) | — |
| overline | 11 / 16 uppercase | 500 | .04em content, .12em sidebar |
| mono | 12–13 | 400 | IDs, keys, slugs, paths, exceptions |

Sentence case everywhere; uppercase only in 11px overlines. No sizes outside the scale; no bold 700. Figures use
`font-variant-numeric: tabular-nums`.

### Spacing, layout, radii and elevation (FND-03)

| Group | Values |
|---|---|
| Grid | 4 · 8 · 12 · 16 · 20 · 24 · 28 |
| Sidebar | 300; icon rail 68 below 1280 px |
| Top bar | 62 |
| Page gutter | 28 |
| Card gap | 24 |
| Detail panel | 448 (drawer, docked panel); 480 for long lists; 680 for a record's editor; 1120 for a list of several columns |
| Controls | sm 32 · md 36 · input 40 · nav item 40 · badge 24 |
| Rows | table 56–64 (60 default) · table header 40 · menu item 36 · detail row 36 |
| Radii | 5 checkbox and locale chip · 6 badge · 8 item (menu items, chips, text actions, thumbnails) · 10 control · 12 popover · 16 card · full pill |
| Shadows | `shadow-xs` `0 1px 2px rgba(14,18,27,.04)` · `button-dark` `0 1px 2px rgba(14,18,27,.24), inset 0 1px 0 rgba(255,255,255,.08)` · `popover` `0 16px 40px -8px rgba(14,18,27,.14), 0 2px 6px rgba(14,18,27,.04)` |
| Scrims | drawer `rgba(14,18,27,.2)` · dialog `.28` · lightbox `.56` |
| Motion | 120 ms ease for hover; skeleton pulse 1.2 s; no shimmer |

Cards have no shadow. Only popovers, menus, drawers, dialogs and toasts are elevated.

Z-index ladder from the prototype: popovers 50 → menus 60 → overlay panel 150 → drawer scrim 200 → drawer 210 →
dialog and lightbox 300 → toasts 400.

### Icons (FND-04)

- One outline set: Lucide 0.460.0. Production inlines the geometry of the icons it uses in
  `x-admin.ui.icon`; no icon package is installed. Add an icon there, with its Lucide geometry, when a screen
  needs it.
- Stroke 1.75; 3 inside checkboxes.
- Sizes: navigation 18, buttons 14–16, table 15–18, inline 12.
- Colour inherits `currentColor`; navigation gray-600 (secondary), rows tertiary.
- Navigation icons: `layout-grid` Dashboard · `image` Posts · `message-square` Comments · `flag` Reports ·
  `users` Users · `folder` Categories · `tag` Tags · `star` Rating groups · `globe` Languages · `languages`
  Translation Center · `book-a` Glossary · `bot` Translation AI · `settings-2` Project settings · `hard-drive` Media diagnostics.
- No emoji in the interface. Country flags appear only next to language names.
- Every icon-only control has a text label: `aria-label` and a tooltip. Decorative icons are `aria-hidden`.

## Shell and navigation

This section is the target design from the prototype. Production builds it as described under
[Production shell](#production-shell) below, which also lists what is deliberately not there yet.

- **Frame:** sidebar 300 · main column. The main column is a top bar (62), an optional header band, then a
  scrolling body on the app ground with a 28 gutter.
- **Sidebar (NAV-01):** the site's name (16/600, subtitle 13 tertiary), a link to its home page in a new tab, marked
  by a 14 arrow after the name (on the rail, the mark with an “Open the site” tooltip); global search (40, “Search
  posts, users”, `⌘K` focuses it; results popover 6 padding, rows 44 high, Escape closes, Enter opens the first
  result); navigation sections; user menu at the bottom (avatar 36, name 15/500, role 13 tertiary).
- **Navigation structure:**

  | Section | Items |
  |---|---|
  | Overview | Dashboard |
  | Moderation | Posts (pending count, warning) · Comments (reported count, warning) · Reports (open count, warning) · Users · Personas |
  | Content | Categories · Tags · Rating groups |
  | Content Studio | Publications & plans · Action queue · Sample library |
  | Growth | Games · Experiments (comparisons running, neutral) · Analytics · Traffic sources · Notifications |
  | Engagement | Overview · Levels and XP · Medals · Streaks · Quests · Challenges · Prizes · Leaderboards · Titles · Signals |
  | Localization | Languages · Translation Center (missing count, neutral) · Glossary · Translation AI |
  | Configuration | Project settings |
  | System | Media diagnostics (critical count, danger) |

- **Items:** 40 high, radius 10, icon 18, 15px label, 4px apart; active item gray-50 fill with ink 500 label and
  icon; sections 10 apart, labelled by an 11px overline at .12em.
- **Counts:** only operational counts — what is waiting. Pill 22 high, radius full, 12/500. Warning means
  awaiting action, danger means critical, neutral means backlog. No totals for their own sake.
- **Rail below 1280 px:** 68 wide, 44×40 icon buttons, separators between sections, an 8px status dot (orange for
  waiting, red for critical) instead of counts, labels as tooltips (“Posts · 8 pending”). An expand button opens
  the full sidebar as an overlay with a drawer scrim.
- **Top bar (NAV-02):** padding 0 24 0 28, breadcrumb (section › page, last item current) on the left, page
  actions on the right with gap 10 and the primary action last. Meta text 13 tertiary (“Updated 09:41”); unsaved
  state 13 due-colour (“2 unsaved changes”) next to Save. Edit pages save from the top bar; there is no sticky
  bottom save bar — a game's Flow tab repeats Save flow, enabled as the top bar's, at the foot of the selected
  step's settings, where a long panel ends. A record edited in a drawer over its list — a persona, a person — saves
  from the drawer's footer instead, which counts its own unsaved changes.
- **Toasts (FBK-01):** bottom centre of the main column, 24 from the bottom, at most three stacked, 5.2 s.

### Production shell

Every admin page except the developer kit is drawn inside the Admin v2 shell. Page content is still Filament's
until each page is migrated, so a page can show both the shell's breadcrumb and its own legacy heading for now.
Languages, Translation Center, Translation AI, Posts, Comments, Reports, Users with a person's editor, Categories,
Tags, Rating groups, Project settings and Media diagnostics are migrated: their content is Admin v2 too. Content
Studio's Publications & plans and Personas were built in Admin v2 from the start, and so was Growth: Games,
Experiments, Analytics, Traffic sources and Notifications.

- **Components:** `App\Livewire\Admin\Sidebar` and `App\Livewire\Admin\Topbar`, registered with the panel's
  `sidebarLivewireComponent()` and `topbarLivewireComponent()`. Filament keeps everything else: routing,
  authentication, authorization, page and resource rendering, actions, modals and notifications. No Filament view
  is published or copied, and Filament's own sidebar and top bar classes are not restyled.
- **Navigation source:** Filament's registered navigation (`filament()->getNavigation()`), reshaped by
  `App\Filament\Support\AdminShellNavigation`. Each resource and page still declares its section, label, sort
  and access; the sidebar draws only what Filament considers visible for the signed-in user, so a destination a
  user may not open is never offered. The section order is `AdminNavigationGroup::all()`. Nothing in the shell's
  Blade hard-codes a URL or an authorization rule.
- **Icons:** `AdminShellNavigation::ICONS` maps each destination (by its resource or page class) to its
  `x-admin.ui.icon`, in one place; a test fails if a production destination has none.
- **Widths:** one markup for every width. From 1280px the 300 sidebar; from 1024px the 68 rail (workspace mark,
  expand button, icons with section separators, avatar); below 1024px no sidebar, and a menu button in the top
  bar. The sidebar component's root is a spacer as wide as the sidebar inside Filament's layout row, so the page
  beside it is never covered; the top bar shifts by the same width.
- **Overlay:** the rail's expand button and the top bar's menu button open the same sidebar as a 300 overlay over
  the drawer scrim. Escape, the scrim, the close button and following a link close it; focus returns to the button
  that opened it. The scrim is not focusable.
- **Rail tooltips:** one tooltip element names the icon under the pointer or keyboard focus; each link also keeps
  its label for screen readers, so the tooltip is never the only name.
- **Workspace:** a static “RateGuru · Admin” identity. There is one workspace, so there is no switcher and no
  chevron. The sidebar header is as tall as the top bar (62), so their hairlines run as one line.
- **Search:** under the workspace, as in the reference: the FRM-01 field (40 high, “Search posts, users”, a `⌘K`
  hint, `Ctrl K` off macOS) drawing Filament's global search through `App\Livewire\Admin\GlobalSearch`. Which
  resources are searched and what each user may find stay Filament's. `⌘K` / `Ctrl+K` focuses the field from
  anywhere except a rich text editor, which keeps the shortcut for links, and an open dialog or drawer, which keeps
  focus inside itself; below 1280px it opens the sidebar first.
  Results open beneath the field as in the reference — rows 44 high, a 28 icon of the record's kind, title
  14/500, kind 12 tertiary — with the first one highlighted: Enter opens it, Down and Up move through the list,
  Escape closes it.
- **Account:** avatar initials, name and role of the signed-in user (no query; the user is already
  authenticated). The button opens a small menu with the name, email and **Sign out**, which posts to Filament's
  own logout route. There is no profile page, so none is offered.
- **Breadcrumb:** section › destination, taken from the active navigation item without loading any record. On a
  create or edit page the destination is the last step, linked back to its list.
- **Top bar right side:** the `TOPBAR_END` render hook, scoped to the current page and its resource, where a
  migrated page puts its actions: Categories and Tags put their Create action there, registered with the panel,
  which asks the page by a browser event to open its drawer; Rating groups puts Create group there, a link, and
  the group editor its unsaved state, Discard and Save; Project settings puts its count of unsaved changes, Discard
  and Save changes there; Posts puts when its list was read (“Updated 09:41”) and Refresh; Reports the keys that
  step through reports (J, K); Media diagnostics when it was read, Refresh and Run full audit; Publications & plans
  Create publication, a link; a new publication's page and a publication's editor their count of unsaved changes,
  Discard, and Create draft — which runs with nothing changed, since a draft may be saved empty, and becomes Save
  draft once the draft exists — or Save draft; Personas Create persona, and the Sample library Add samples, each of
  which asks the page by a browser event to open its drawer. The editors share one top bar (`filament.pages.editor.topbar`), which reads what is
  unsaved from the page through the `adminEditor` Alpine store. A page without a permanent action, such as
  Languages, leaves it empty.
- **Toasts (FBK-01):** the sidebar component carries the one toast stack of every admin page
  (`x-admin.ui.toast-stack`). It is not a stacking context and it knows the width the sidebar takes, so the stack
  centres on the main column at every width. A page raises a toast with a browser event; see
  [Overlays and feedback](#overlays-and-feedback).
- **Light only:** the panel's dark mode is off. Admin v2 defines no dark theme, and with Filament's user menu
  gone a dark page inside a light shell would leave no way back.
- **Layers:** top bar and sidebar 30, scrim 35, open drawer 36, rail tooltip 37 — all below Filament's modals (40)
  and notifications (50). The search results list sits above the navigation inside the sidebar. The Admin v2
  overlays of a migrated screen follow the reference ladder above all of these: content drawer 200 (its scrim
  included), confirmation dialog 300, toasts 400. A migrated screen has no Filament modal left for them to meet.

### Transitional omissions

These are the current migration state, not changes to the target design:

- **Global search.** The sidebar search runs Filament's global search, so it finds records of the resources the
  user may search: posts, comments, users, tags, categories and rating groups. The reference's index also lists
  settings, static pages, languages and media assets; those wait for a product-wide admin search contract rather
  than a partial imitation.
- **Operational counts** arrived with their screens: Posts shows its pending count, Comments its reported comments
  still visible and Reports its open reports (warning); Media diagnostics the masters the last completed audit
  found missing (danger), read from that audit's own tally; Experiments the comparisons running now (neutral), one
  count over the open periods. The shell draws a badge whenever a navigation item
  provides one, but adds no count queries of its own. Only Translation Center's is still missing, below.
- **Translation Center's missing count.** The reference badges Translation Center with the missing translations
  (neutral). Counting them means reading every unit of project content, and the navigation is drawn on every
  admin page, so the item has no badge for now rather than a full completeness read per page or a counter kept
  for it alone. Translation Center itself always shows the exact figures, and so does Languages.
- **Legacy page headers, breadcrumbs and actions** stay inside each page until that page is migrated; page
  actions are not moved into the top bar. Languages is migrated and has none of them left.

## Page anatomy

- **Page header (LAY-01):** band padding 22 28 20, white, bottom hairline. Title 24/32 500; one sentence of
  description 14/20 gray-600, max 640; two to four operational stats on the right, separated by vertical
  hairlines with 24 padding. No decorative charts or vanity totals. On a phone the stats stay on one line, sharing
  the width: a label wraps between words, never inside one, and the figures line up at the bottom; only a screen
  narrower than 360 px puts them in two columns.
- **A migrated screen in production:** its Filament page draws the whole view in Admin v2 (`.rg-admin-screen`)
  instead of inside Filament's page wrapper, so Filament's heading, breadcrumbs and action modals are not on it and
  the LAY-01 band is the page's only heading. It sets `$maxContentWidth = 'rg-admin-main'`, the class Filament puts
  on its `<main>`, so the band runs edge to edge under the top bar and the content sits on the app ground with the
  28 gutter (16 on a phone). Nothing restyles a `.fi-*` class for it.
- **Status tabs (NAV-03):** 40 high above the table card; 15px labels with a 12/500 count; 2px ink underline on the
  active tab. Counts are totals across all pages. Default tab: Posts → Pending, Reports → Open, others → All.
- **Card (LAY-02):** white, hairline, radius 16, no shadow. Header 16 20 with title 15/500 and subtitle 13
  tertiary, and a status such as a badge beside them when there is one (`aside`); sections split by full-width
  hairlines; a sunken footer for read-only notes. Edit screens use two
  columns: fluid plus a 448 panel, gap 24.
- **Detail rows (LAY-03):** min 36; icon 16 tertiary, label 14 gray-600, value 14/500 right-aligned; IDs and paths
  in 12px mono with ellipsis and a title. Section labels are 11px overlines with an optional rule and a 13px
  trailing value.

## Tables

- **Structure (TBL-01):** CSS grid rows; header and rows share one `grid-template-columns`, which each screen sets
  for itself. Production renders `role="table"`, `row`, `columnheader` and `cell` on the grid.
- **Header:** 40 high, 11px overline tertiary, bottom hairline.
- **Rows:** min 56–64, bottom hairline, hover gray-50; a selected row is sunken and shows a checked box.
- **Cells:** padding 0 12, first cell 16; two lines: 14/500 primary and 12–13 tertiary meta; actions cell
  right-aligned with padding 0 16 0 8 and 6 between buttons.
- **Overflow:** the grid has a `min-width`; the card scrolls horizontally. Never hide a column the moderator needs.
  The scroll container is positioned, so screen-reader-only text in the cells scrolls with it instead of widening
  the page.
- **Where a search runs:** a bounded list that is already on the page (installed languages, the units of one
  target language in Translation Center, sent once as data and drawn fifty rows at a time as the list is gone
  down) is searched in the browser; so is a bounded list too long to draw whole
  (a language's site texts), sent once as data and drawn a page at a time; a large or paginated list (posts, users, comments) is searched by a server query; the sidebar's global
  search keeps its own backend.
- **Toolbar (TBL-02):** padding 14 16, gap 10, wraps. Order: search (320) · filters (button + chevron-down, “Field:
  value”) · segmented control · active filter chips (28 high, radius 8, sunken, removable) · result count on the
  right (13 tertiary, “3 posts match”).
- **Bulk bar (TBL-03):** min 52, sunken, under the toolbar; “3 selected”, one primary sm action with the eligible
  count (“Approve selected (2)”), a note about skipped rows, “Clear selection” on the right. In production it is
  `x-admin.ui.bulk-bar`: the count a status region, the actions its slot, unavailable while none of the selected
  rows qualifies. A selection never outlives the list it was made on: another tab, search, filter or page clears
  it.
- **Row actions (TBL-04):** the one or two most used actions for the row's status inline as secondary sm buttons;
  everything else in an ellipsis menu (ghost sm). Menus are 248–272 wide, radius 12, padding 6; items carry a 16
  icon, a 14px label and an optional 12px hint. Unavailable actions stay visible, disabled, with the reason as a
  hint. Destructive items are red-950 after a separator. Menus flip up near the bottom and close on outside
  click, scroll and Escape. In production it is `x-admin.ui.row-menu` with `x-admin.ui.menu-item`: a menu button
  named for its row (“More actions for Dogs”) over a 264 menu fixed to the window, so a card that scrolls
  sideways never clips it. A toolbar's menu says its name on the button instead of the ellipsis (`text`, with an
  `icon` before it), and never reaches past the window's left edge. A page drawn anew under an open menu leaves it
  open. Enter, Space or Down open it on the first item, Up on the last; Up, Down, Home and End
  move; Escape closes it back to the button; a choice, Tab, a click outside, a scroll that moves its button or a
  resize close it. An item is a link or a button; an unavailable one keeps its place in the menu and in the
  keyboard order, marked `aria-disabled` as a menu's items are, so its reason is heard, and does nothing.
- **Pagination (NAV-04):** footer padding 12 16, 13 gray-600; “1–25 of 1,231” tabular; pages 32 min with the
  current one sunken, hairline and 500; ghost sm arrows disabled at the ends. Page size 25. In production it is
  `x-admin.ui.pagination` (NAV-04), over a length-aware paginator: the range with an optional note (“newest
  first”), the first and last pages and those either side of the current one, a gap where pages are left out;
  each page is a link to the paginator's URL, or, given a Livewire method, a button that calls it with the page.
  A list the browser holds whole takes the same footer drawn by the browser: `client` names the screen's
  `{ page, last, total, perPage }` and `action` the Alpine method each button calls with the page.
- **Empty states (TBL-05):** 40 circle icon, title 15/500, body 13/18 tertiary max 380. A finished queue (“The
  queue is clear”) differs from a search with no results (“No posts match these filters” + Clear filters); an
  action only when it changes the outcome.
- **Loading (TBL-06):** skeleton rows in the real row's grid; bars gray-200 and gray-100, radius full, 8–10 high;
  an opacity pulse of 1.2 s. Toolbar and tabs stay usable.
- **Ages:** time-sensitive rows show age (“Waiting 3 h 12 min”) in the due colour after 2 h.

Grid templates used in the prototype, for reference:

| Screen | Columns | Min width |
|---|---|---|
| Posts | `44px 56px minmax(200px,1fr) 160px 140px 80px 120px 192px` | 992 |
| Comments | `minmax(240px,1fr) 150px 180px 80px 150px 104px 140px` | 1044 |
| Reports | `100px minmax(240px,1fr) 150px 140px 100px 104px 176px` | 1010 |
| Users | `minmax(200px,1fr) 220px 110px 140px 120px 70px 80px 110px` | 1050 |
| Categories | `minmax(240px,1fr) 190px 120px 110px 90px 120px` | 870 |
| Tags | `minmax(240px,1fr) 240px 100px 120px` | 700 |
| Rating groups | `minmax(240px,1fr) 130px 170px 100px 150px 100px 64px 120px` | 1040 |
| Languages | `minmax(220px,1fr) 90px 150px 180px 190px 110px 130px` | 1060 |
| Translation Center | `240px minmax(0,1fr) minmax(0,1fr)` | — |
| Media diagnostics | `96px 170px 88px 132px 80px minmax(160px,1fr) 120px 210px` | 1056 |
| Translation AI recent calls (production) | `96px 172px 180px 96px 52px 116px 92px 72px minmax(200px,1fr)` | 1076 |

## Forms

- **Search (FRM-01):** 40 high, radius 10, search icon 18 tertiary, 15px text; filters as you type, no submit
  button; the placeholder names what is searched (“Search username, name or email”). `⌘K` only on global search.
  A list's search is clearable: while the field holds text, an `x` 16 button inside it (“Clear search”) empties it
  in one click and leaves focus in the field.
- **Text field (FRM-02):** label 13/500 6 above; field 40 high, radius 10; hint 12 tertiary 6 below; an error
  replaces the hint in red-950 and says what to do, not just what is wrong.
- **Textarea (FRM-03):** padding 10 12, 14/22, min 84 in dialogs, 64 in panels; a “Required” (due colour until
  valid) or “Optional” tag and a right-aligned 12px tabular counter (“0 / 500”); preset chips 28 high, radius 8,
  selected with an ink border.
- **Locked identifiers (FRM-04):** slugs and keys are generated on create and locked afterwards: sunken field,
  mono value, `lock` 12 with “Locked”, a “Change slug” text link that unlocks and shows a warning notice (“Links to
  /c/old will stop working after you save”). Never change a slug or key silently.
- **Number stepper (FRM-05):** 40 high, 132 wide, 36-wide minus and plus buttons with labels on a grey ground,
  the number between them on white, a field to type in.
- **Switch (FRM-06):** 36×20 track, 16 knob; ink on, gray-300 off; `role="switch"` and `aria-checked`; disabled at
  50% with the reason. Switches that remove access ask for confirmation when turned off.
- **Checkbox (FRM-07):** 18×18, radius 5; ink fill with a 12px white check (stroke 3); a minus for mixed.
- **Segmented control (FRM-08):** gray-100 track with hairline, padding 3, radius 10; segments 32 (28 compact),
  radius 8; the active one white with shadow-xs and 500. For two to four exclusive options.
- **Radio cards (FRM-09):** padding 12, radius 12; selected with an ink border, sunken fill and a 5px ink ring. In
  production `x-admin.ui.radio-cards`: a radiogroup as the segmented control is, each card a label and a line of
  explanation, the choice exposed to `wire:model` and `x-model`.
- **Filter dropdown (FRM-10):** popover radius 12, padding 6, 200–240 wide; items 36 high, radius 8, check on the
  selected one, optional count.
- **Searchable combobox (FRM-11):** 52-high trigger, radius 12, border gray-300, overline plus value; a 420-wide
  list with search first and a 340 max height. Built for the target language with 30+ languages.

In production the locked identifier, the number stepper and the switch are Blade components too:

- **`x-admin.ui.locked-identifier` (FRM-04):** label, the chip while generated, or a lock with “Locked” and the
  `unlock` slot (“Change slug”) once saved; the value in mono, read-only but focusable while locked; the hint or
  the error, and the warning notice once unlocked, all tied to the input. Attributes go to the input.
- **`x-admin.ui.number-stepper` (FRM-05):** minus and plus named after the field (“Decrease sort order”) that step
  within min and max and tell the input it changed, so `wire:model` and `x-model` see a step as typing. The number
  is typed straight in: focusing it selects it, so typing replaces it, and ↑ and ↓ step it as the buttons do; a
  whole number typed is the server's to validate. Anything else — the field emptied to type another number, a sign
  alone — is never told to `wire:model`, and a field left without a number gets back the last one it held. In a
  table's cell or a settings row, `hide-label` keeps its label for assistive technology alone, an `aria-describedby`
  given joins its own hint or error. A count the server works out and buttons beside it change — an option's answers,
  a question's, a comment's votes — is marked `data-rg-drawn` and sends itself through `rgAdminSent()`: it then shows
  what was drawn last, never over a number still being typed or saved. Its `unit` may be a slot whose attributes go to it, for a unit that follows
  the number (“a day”, “No limit” at 0). `x-admin.ui.text-field` takes `hide-label` too.
- **`x-admin.ui.switch` (FRM-06):** a real button with `role="switch"` and `aria-checked`, named by its label, the
  state in words beside it and a hint for each state; really disabled when disabled; its value exposed to
  `wire:model` and `x-model` (`x-modelable`).
- **`x-admin.ui.checkbox` (FRM-07):** a real `input type="checkbox"` under the drawn box, so the keyboard, a form,
  `wire:model` and `x-model` reach it; named by its label, which `hide-label` keeps for assistive technology only
  (a row's selection box); `mixed` is the input's indeterminate state, which a select-all box keeps live itself.
- **Preset chips (FRM-03):** `x-admin.ui.textarea` takes `presets`, texts offered above the field; choosing one
  fills the field as typing would and marks the chip chosen (`aria-pressed`) while the field holds it.

The segmented control, the filter dropdown and the combobox are Blade components, each with the keyboard
behaviour its ARIA role promises and its value exposed to `x-model` (`x-modelable`):

- **`x-admin.ui.segmented` (FRM-08):** a `radiogroup` of two to four `radio` buttons; only the checked one is a tab
  stop, the arrow keys, Home and End move the choice with the focus, and the checked option is raised and 500,
  not only differently coloured.
- **`x-admin.ui.filter-dropdown` (FRM-10):** a menu button (“Section: All”, `aria-haspopup="menu"`) over a 240 wide
  menu of `menuitemradio` items with a check and an optional count, which may be an Alpine expression kept live
  by the screen. Enter, Space or Down open it on the checked item; Up, Down, Home and End move; Escape returns to
  the button; a choice, Tab or a click outside closes it. It opens the way the combobox's list does, and stays
  inside the window's sides: a menu wider than the room beside its trigger moves along until it is whole on the
  screen, 16 from the edge.
- **`x-admin.ui.combobox` (FRM-11):** an option leads with a flag, or, for a list of things rather than languages,
  with an icon in a sunken square (28; 32 in the trigger), and an identifier such as a model name is set in mono.
  The trigger (`aria-haspopup="listbox"`) opens the list with focus in its
  search, an ARIA `combobox` over a `listbox` whose active option is its `aria-activedescendant`; the search
  filters in the browser, Up and Down move, Enter chooses, Escape returns to the trigger, and an always-present
  status region says when nothing matches. Choosing dispatches a cancelable `choose` event before the value is
  taken, so a screen can ask first or make the change on the server instead. The list opens under the trigger,
  or over it when there is more room there — measured between the bars kept at the window's top and foot
  (`data-admin-ceiling` on the top bar, `data-admin-floor` on the Content Studio editor's footer) — and is never
  taller than its room, so all of it can be reached. The Post step's author panel opens the same way, and so do
  the report pages' period picker, the game editor's flow, content-set and goal menus, the project settings'
  preset panel and the Content Studio comment dialog's Replies to list — each under its trigger while all of it
  fits there. The steps a flow's + offers rise beside it as far as they must, or open over it on a phone.

A plain choice from a short list on Growth → Games and Traffic sources (`.rg-admin-games__select`,
`.rg-admin-traffic__select`) stays a native `select`. Where the browser lets the page draw its list
(`appearance: base-select`, Chromium) it is the admin's menu: under the field, over it when the window has no room
under it, shorter and scrolling when all of it fits on neither side — never moved to set the chosen option over the
field, as a Mac's own menu is. Other browsers keep their own menu.

## Status

- **Badge (STS-01):** 24 high, padding 0 8, radius 6, 12/500; a 6px dot only on live healthy states, running
  work and unsaved AI output. Statuses map to tones in one place per screen; the badge knows tones, never
  statuses.

  | Tone | Labels |
  |---|---|
  | success | Published, Visible, Active, Enabled, Completed, Saved, Resolved, Healthy, Current |
  | warning | Pending, Open, Limited, Missing, Warning, Degraded, Burst |
  | danger | Rejected, Banned, Failed, Critical, Not configured, Ongoing, Systemic issue |
  | neutral | Hidden, Ignored, Disabled, Inactive, Shadowbanned, Removal finalized, Configured, Isolated, Not current |
  | outline | Draft, Deleted by author, Archived, Default |
  | info | AI suggestion · not saved, Running, Info |

  When time matters, a 12px note sits under the badge (“Restorable until 16 Oct”).
- **Counters (STS-02):** navigation pills as above; the report chip in rows is 24 high, radius 6, `flag` 12,
  warning for 1–2 and danger for 3+; zero shows “—” in gray-300.
- **Progress (STS-03):** one bar, no charts. 6 high in rows, 8 in summaries; ink progress, green only at 100%,
  red for an invalid catalog, info blue while running. The figure is always printed next to it.
- **Range slots (STS-04):** a rating group's active options against its minimum and maximum (12×12 slots in
  tables). In production it is `x-admin.ui.range-slots`:
  one picture named in words (“3 active, 2 to 4 allowed”) that the screen also says beside it, at table or editor size.
- **Locale chips (STS-05):** 18 high, padding 0 5, radius 5, mono 10/500 uppercase; translated chips white with a
  hairline, missing chips amber; a tooltip names the language and value; “1 missing” follows in the due colour.

## Overlays and feedback

- **Confirmation dialog (OVL-01):** 520 wide, radius 16, top 11vh, dialog scrim; Escape or the scrim cancels.
  Header: a 36px tone circle, title 16/24 600, body 14/22. Levels of friction: *light* (optional reason — Reject,
  Ignore, Limit), *firm* (required reason — Hide, Ban, Disable language), *irreversible* (red icon and callout,
  required internal reason, an acknowledgement checkbox or a typed ID, red confirm), *blocked* (explains why and
  offers the alternative; no confirm). The confirm label repeats the action (“Hide post”, never “OK”); the footer
  says where the action is recorded (“Recorded in the moderation log as …”). Reversible, low-risk actions are never
  confirmed; they get a toast with Undo.
- **Drawer (OVL-02):** 448 wide (480 for long lists, 680 for a whole record's editor in sections — a persona, a
  person —, 1120 for a list of several columns, never closer than 64 to the screen's left edge but on a phone), full height on the right, drawer scrim; header 62 high with title 15/500, 12px subtitle and close;
  scrolling body split by hairlines; footer with actions on the right and destructive actions on the left. Escape
  or the scrim closes it. Reports docks the same 448 panel inside the layout. A confirmation asked from an
  editor's drawer opens over it, as the reference draws it, and closing the confirmation leaves the drawer open.
- **Toast (FBK-01):** ink surface, white 14px, radius 12, popover shadow; icon green for success, `#FF9AA2` for
  errors, gray-400 for info (on ink); Undo only for reversible actions.
- **Inline notice (FBK-02):** radius 10, padding 10 12, 13/18, icon 16. Info (`info`), warning (`circle-alert`),
  danger (`triangle-alert`, 500, irreversible dialogs only), success (`circle-check`); a full-width strip variant
  under a card toolbar.

In production the confirmation dialog, the drawer and the toast stack are Blade components:

- **`x-admin.ui.confirm-dialog` (OVL-01)** and **`x-admin.ui.drawer` (OVL-02)** are open for as long as they are
  rendered; the screen decides when to draw them, usually from Livewire state, and they know nothing about what
  they confirm or list. Escape, the scrim, the close button and a Cancel that calls `dismiss()` hide them at once
  and dispatch a `dismiss` event for the screen to forget them (`x-on:dismiss="$wire.closeConfirmation()"`); an
  action that replaces one overlay with another calls `hide()`. A drawer with `asks` only dispatches it, so its
  screen can ask first when something typed would be lost — in the footer, where Cancel and Save were — and closes
  the drawer itself. Both are `role="dialog"` with `aria-modal`, named by
  their title (the dialog also described by its body). While one is open, Alpine's focus trap (`x-trap`, already
  in the Livewire runtime) moves focus inside, keeps it there and returns it to the trigger on close; the rest of
  the page is hidden from assistive technology and does not scroll. When the trigger has left the page by then —
  its row filtered away by the change it confirmed — focus goes to the page's heading. Both sit on
  `x-admin.ui.overlay`, the layer that holds this shared behaviour; besides them the Posts image viewer and the
  discussion editor's comment dialog are drawn on it. The layer keeps the page still itself, with the one counted
  scroll lock every overlay shares (`x-admin-scroll-lock`), never with the trap's `noscroll`: it holds from the
  moment the overlay is drawn until it hides or leaves the page, whichever way it leaves, and the page scrolls
  again once the last overlay over it has gone — a confirmation and the drawer under it removed together by one
  answer included. The dialog has the `default` (light),
  `warning` and `danger` tones — danger for a deletion that cannot be taken back, its confirm the danger button; a
  blocked dialog is one with no confirm action. In its `details`, `.rg-admin-dialog-subject` shows the record it
  acts on (an icon, its name, one line about it) and `.rg-admin-dialog-facts` what an alternative does, under a
  section label. The drawer is 448 wide, 480 with `wide`, or 680 with `editor` for a whole record's editor,
  never wider than the screen, with an optional `leading` and `footer`.
- **`x-admin.ui.toast-stack` (FBK-01)** is drawn once per page by the shell. A page raises a toast with a browser
  event — `$this->dispatch('rg-admin-toast', message: '…', tone: 'success')` from Livewire, or `$dispatch` from
  Alpine — with the tone `success`, `error` or `info`. At most three stay on screen, each for 5.2 s, waiting while
  the pointer or keyboard focus is on the stack. A status region (success, info) and an alert region (error), always
  present, announce each message once; the toasts themselves are not live regions. A toast is never the only record
  of a lasting error: the screen shows it too. A reversible action adds `action` — Undo, and the browser event the
  button dispatches with its params, which the screen listens for (`#[On('activate-category')]`); pressing it
  takes the toast away.

## Localization

Localization is the first production vertical of Admin v2:

```text
Localization
├── Languages
├── Translation Center
└── Translation AI
```

**Invariant.** Translation Center is the single admin editor for DB-owned translated content. Categories, Tags,
Rating groups and options, Project settings and Static pages edit their English reference content only — never
an editor for every language, and no note where one was. Their editors keep no copy of a translation, so saving
one never changes or overwrites a translation (`SaveProjectSettingsAction` refuses translations, and takes a
static page's English alone, keeping its other languages as stored). Translation Center lists what visitors can
see: the translations of inactive and archived content are kept, edited nowhere while it is off, and come back
with it.

**Languages** (prototype):

- Page header stats: Installed · Enabled · Project translations (%) · Missing. Tabs: All · Enabled · Disabled ·
  Incomplete.
- Table: Language (flag in a 32 circle, English and native name) · Locale (mono) · Status (Default, Enabled or
  Disabled, with “Reference language” / “Disabled 21 Sep” notes) · Application (catalog bar and “100% · valid” or
  “96% · catalog invalid”) · Project content (bar and “63% · 66 of 104”) · Missing (“38 missing ›”, opens a drawer)
  · Actions. English shows a lock and “Always on”.
- Interface strings are release-managed and read-only here; project content is translated in Translation Center.
- Enabling with missing project translations asks for confirmation and offers “Review missing”; an invalid
  application catalog blocks enabling and explains why; disabling explains that preferences and stored
  translations are kept.
- The missing-translations drawer is 480 wide, groups items by section and links each to Translation Center.

**Languages** (production, migrated): `/admin/languages` (`App\Filament\Pages\LanguagesPage`) is drawn entirely in
Admin v2, without Filament's table, actions, modals or notifications. Business rules stay in
`UpdateProjectLocaleSettingsAction`, `LocaleManager`, `TranslationCatalogInspector` and
`ProjectTranslationCompleteness`; every Livewire method checks the language against what is installed and offered
now, and the action remains the final safeguard.

- Header stats: Installed (installed languages), Enabled (offered languages, English included), Project translations
  (translated ÷ required over every installed language except English, disabled ones included, rounded down; 100%
  when nothing needs translating) and Missing (the missing project translations of the same languages).
- Tabs All · Enabled · Disabled · Incomplete, counted over every installed language; Incomplete is an application
  catalog that breaks the contract or project content without a translation. The tab is in the query string
  (`?status=…`, none for All) and in the browser history.
- The table card's toolbar (TBL-02) has a clearable search over the English name, native name and locale code
  within the open tab (“Search language or locale code”) and counts the result (“4 of 4 installed”); a search with no result offers
  Clear search. The search runs in the browser over the rows of the open tab already on the page: typing sends no
  Livewire request, so it never re-reads the catalogs or the project's content. The query is kept in the address
  (`?q=…`) with `history.replaceState`, opens filtered from a link, travels with the tab links and comes back with
  Back; only the tab is decided on the server. No pagination: installed languages are a bounded configuration
  list.
- The name of every language but English opens Translation Center on that language (`?locale=de`), complete or
  not: a stored translation can always be improved. English, the reference, has nothing to translate.
- The table fits its card at every width. From the reference's 1060 the columns tighten to fit a card beside the
  rail (1280 and 1024 keep the table); below 876 each language becomes a block — names, code and action first,
  then status, application, project content and missing, each under its own label — four across on a tablet and
  two on a phone. The screen never scrolls sideways.
- Rows as in the prototype, with these differences. Status shows Enabled (success, dot) or Disabled (neutral) with
  “Offered to visitors” / “Not offered to visitors”; English shows Default (success, dot) and “Reference language”,
  two lines like every other row.
  Application prints “100% · valid”, or “N% · catalog invalid” on a red bar for any catalog with issues, whatever
  its percentage. Missing opens the drawer from “N missing ›”, or from “Catalog issue ›” when only the catalog is
  wrong. Enable for a broken catalog stays visible, disabled, with “Fix the release first.”
- Confirmations: enabling a complete language is light; enabling with missing project content is a warning with
  Review missing (which opens the drawer and enables nothing) and Enable anyway; disabling is a warning that says
  where visitors go and that their preference and the stored translations are kept. No reason is asked for.
- The drawer is headed “Missing in German — Deutsch” with “18 of 104 project strings missing · disabled”. It lists
  the catalog's issues first (the first 50, then “… and N more”), then the missing content by section in the
  domain's order. Each item reads “Entity · Field” (the field left out where it would repeat the entity, as for a
  project setting) over “EN “…”” — the start of the English text it is translated from — with Edit source, which
  opens the editor of its English text, and Translate, which opens Translation Center on that item: its language,
  its section, Missing only and the item itself (`?locale=de&section=categories&mode=missing&unit=categories:17:name`).
  The footer's Translate all missing opens Translation Center on everything the language is missing
  (`?locale=de&mode=missing`), and is left out when no project content is missing. Catalog issues are the release's
  to fix: nothing sends them to Translation Center, which edits project content only. The items are
  `ProjectTranslationCompleteness`'s, counted over the same catalog Translation Center edits.
- Results are Admin v2 toasts: “German enabled”, “German disabled”, and an error toast for a refusal.

**Translation Center** (prototype):

- Top bar: “Generate missing (n)” (sparkles) and the primary “Save all generated (n)”.
- Header: the target-language combobox (FRM-11) and stats Total items · Translated · Missing plus a completion
  bar. One target language at a time; never a column per language.
- Toolbar: search (“Search source, key or translation”), Section filter, a “Missing only / All” segmented control
  and the result count. An info strip counts unsaved drafts (“2 AI suggestions and 1 edit not saved yet. Nothing
  changes for visitors until you save.”) with “Discard all”.
- Rows (`240px minmax(0,1fr) minmax(0,1fr)`): item (section badge, entity, field, mono key, constraint chips such
  as “Max 24”, “Single line”, `{contact_email}`, a Context link) · English reference in a sunken box with its
  length and “Edit source ↗” · the target field.
- The context drawer (448) shows where the text appears, its constraints, other languages (as AI context only)
  and exactly what AI translate sends.
- Switching the target language with unsaved drafts asks before discarding them.

**Translation Center** (production): `/admin/translation-center` (`App\Filament\Pages\TranslationCenterPage`) is
drawn entirely in Admin v2, without Filament's table, actions, modals or notifications, and is the second item of
the Localization section, after Languages, with the `languages` icon. It opens to whoever may manage project
settings (`manage-project-settings`), the boundary Languages uses.

- **One list of what is translatable.** `App\Support\Translations\ProjectTranslationCatalog` lists every
  translatable field of the project as a `ProjectTranslationUnit`: the translatable project settings, the content
  of every built-in static page (its title is application text, `ui.page_titles`, translated with the release),
  active categories, active rating groups, active unarchived options of active groups, and every tag — what a
  visitor can see. A unit carries a stable id built from the record id, not from anything an administrator can
  rename (`project_settings:site_tagline`, `static_pages:about:content`, `categories:17:name`,
  `rating_options:18:description`), its section, record and parent, its business key (slug,
  key, `group.option`, setting or page), the English reference, what each language stores, the maximum length and
  single line or multiline its editor enforces, the placeholders of the English text, and where it appears.
  `ProjectTranslationCompleteness` counts over the same units, so Languages counts exactly what Translation Center
  edits; it lists nothing of its own any more, and what it counts is unchanged.
- **Storage stays where it is.** A unit is read from and written to the place its content already keeps
  translations: the `{field}_translations` column of the settings row, a category, a tag, a rating group or option,
  or a language's entry in `project_settings.static_pages[page][locale][field]`. There is no translation table and
  no migration; repository config only names the built-in pages and seeds a project without a settings row.
- **One target language.** Every installed language but English, enabled or not — a language can be prepared
  before it is offered — in the FRM-11 combobox, kept in the URL (`?locale=de`, replaced, never pushed). Without a
  language in the URL, or with one that is not a target, the page opens on the first enabled target, else the
  first installed one; with no language besides English it says so. Choosing another language is the page's one
  re-render: it reads that language afresh. If that request fails, the page stays usable on the language it shows
  and says so in an error toast.
- **Header:** the combobox, then Total items, Translated, Missing and a completion bar for the target language —
  the same figures Languages shows for it, whatever the filters show — kept current as rows are saved.
- **Filters in the browser.** The toolbar (TBL-02) has the clearable search (“Search source, key or translation”:
  English text, the content's name, its field, its keys and the stored and drafted translation), Section (FRM-10, with
  each section's missing count), Game (FRM-10, each game whose texts are listed, with its missing count; shown only
  when a game's texts are listed) and Missing only / Needs update / All (FRM-08), and the result count. They run over
  the units already on the page — a bounded list — and send nothing to the server; the URL keeps them with
  replaceState (`q`, `section`, `game`, `mode`), and a value the page does not know is dropped.
- **Rows** (`240px minmax(0,1fr) minmax(0,1fr)`): the item (section badge, entity, field, mono key, constraint
  chips — “Max 80”, “Single line” or “Multiline”, each placeholder — and Context), the English reference in a
  sunken box with its length and Edit source ↗ to the editor of its English text, and the target field — an input
  for a single-line unit, a textarea for a multiline one — level with the English text, with the error right under
  it and then one line, as the length is under the English text: the counter, the DOM-01 state badge and its note,
  and Discard, Save and Save & next at the end (wrapping under them where the column is too narrow for the counter,
  the badge and the actions together). The note stays beside the badge when it fits (“Missing · Visitors see the
  English text”) and otherwise moves whole onto the next line, starting under the badge — never under the counter —
  so a long note (“Generated 09:41 · AI suggestions are drafts until saved.”) never pushes the actions aside. When
  the list's own width leaves the fields too narrow, each row stacks Item, English and the target in that order;
  the page never scrolls sideways.
- **Drawn as the list is gone down.** Every unit comes with the page once, as data — its text, limits and stored
  translation, never its markup — and the browser draws the rows the filters show from it: the first fifty as the
  page opens and after any change of a filter, fifty more each time the end of the list nears the screen or focus
  reaches its last rows, and with Show more under them (“Show 50 more · 50 of 343 shown”), which moves focus to the
  first of them. A row focus has to go to — a link to it, Save & next — is drawn first. The table's
  `aria-rowcount` counts every row shown, drawn or not. A row keeps nothing of its own, so one drawn again shows
  its draft as it was left; the browser's own find on the page reaches only the rows drawn, the search all of them.
- **Drafts live in the browser.** Typing changes nothing stored and sends nothing: Saved or Missing becomes
  Edited · not saved (“Saved version is kept until you save”), an info strip counts the drafts (“2 AI suggestions
  and 1 edit not saved yet. Nothing changes for visitors until you save.”, with sparkles once one of them is an AI
  suggestion) with Discard all, and Discard goes back to what is stored. A draft hidden by a filter stays a draft,
  and an unsaved AI suggestion stays in Missing only. Choosing another language with drafts asks first (OVL-01,
  “Discard unsaved translations?”, Keep editing / Discard and switch); leaving the page with drafts gets the
  browser's own question. AI suggestions are drafts like any other in all of this. The one exception is a
  suggestion Generate missing made: the server keeps it (a persisted draft, below), so only the drafts this page
  alone holds — typed, interactive, or a generated one edited since (volatile drafts) — make it ask.
- **AI suggestions.** A Missing row offers AI translate (sparkles), a Saved row Suggest alternative — another
  version of its translation, for when the saved one may not be right. Either sends the unit id, the language and
  the stored text the row shows (none for a missing one), nothing else; the stored text is only compared, never
  sent for translation. `GenerateProjectTranslationSuggestionAction` finds the unit again and refuses when the
  stored translation is no longer the one shown (“This translation was saved by someone else. Reload the page to
  review it.” for a missing row, “This translation was changed by someone else. …” for a saved one), builds a
  batch of one through `ProjectTranslationRequestFactory` — English source, the unit's limits, placeholders and
  usage, the other installed languages as context (never the target's own translation), public content — and asks
  the translation engine. Nothing is stored: the text lands in the row's field as AI suggestion · not saved (info
  badge with dot, info field and cell, “Generated 09:41 · AI suggestions are drafts until saved.”, or “… · Saved
  version is kept until you save.” for an alternative, whose saved version stays stored and served until the
  alternative is saved), and the figures, which count stored translations, stay as they are. An alternative that
  is the saved text word for word changes nothing and says so in an info toast.
  While it is on its way only that row waits: its field is read-only, its target cell `aria-busy`, AI translate
  paused (`aria-disabled`, keeping focus) and Save disabled, with “Generating a suggestion from context…” and the
  page's status region saying so; the rest of the screen stays usable. On success focus moves to the field. An AI
  suggestion offers Regenerate, which replaces it only once the new one has arrived — a failed Regenerate keeps it
  — and Discard, which goes back to what is stored: Missing, or the saved translation. Typing in it turns it into Edited · not saved: the AI mark and
  Regenerate go, so nothing can overwrite what was typed. It is saved by the ordinary Save, which turns the row
  Saved and only then changes the figures. A failure — not configured, the provider unavailable, a suggestion
  that broke the field's limits — is a toast in our words, and the row is exactly as it was; manual translation
  never depends on the provider. Nothing is retried automatically.
- **Save** sends the unit id, the language and the text, nothing else. `UpdateProjectTranslationAction` finds the
  unit again in the catalog under a lock on its row, holds the text to that unit's limits — its maximum length in
  characters, a single line, every placeholder of the English text (“Keep {contact_email}”, “4 over the limit”) —
  and writes that language's entry only; blank text removes it and the language is missing again — also once the
  English text has been cleared, so a stale translation can always be taken away, while new text for it is
  refused. The browser
  checks the same limits as you type and keeps Save disabled while one is broken; a refusal from the server is
  shown at the field too. Save turns the row Saved (or Missing), updates the figures and raises a toast (“German
  translation saved”); Save & next moves focus to the next item the filters show — in Missing only the saved one
  leaves the list — and on the last item simply saves.
- **Context** opens the OVL-02 drawer for one unit, read from the server when it opens: where the text appears,
  the item (section, entity, field, key, target language), the English reference, the constraints and the other
  languages' stored translations — read only, “AI context only”: they help AI with terminology and tone, and
  English remains the authoritative source — with Edit source in the footer. Last, on the sunken ground, **What AI
  translate sends**: the target, the source language (English, authoritative), the source text, the content type,
  the context, the maximum length, the format, the placeholders, the other translations supplied as context and the
  glossary (none yet). It is read from the very request the suggestion is made from, never written out separately,
  and shows content only — never a provider, a model, a credential or a raw request.
- **From Languages.** A language's name opens Translation Center on that language. Translate on a missing item
  opens Translation Center on that item (`locale`, `section`,
  `mode=missing` and `unit`): the row is shown — the filters loosened if they would hide it — scrolled to,
  focused and marked, and the URL drops `unit` once it has been followed. The unit in a link only decides where the
  page opens, never what is written. Translate all missing opens the language in Missing only.
- **Generate missing.** In the header band, after the figures: Generate missing (n) (sparkles) counts every
  translation the language is missing, whatever the filters show, and asks first (OVL-01, “Generate n
  suggestions?”, Cancel / Generate suggestions). It sends the language and nothing else:
  `StartProjectTranslationGenerationAction` reads what is missing from the catalog, plans it into provider-sized
  chunks and queues one job per chunk — the request never waits for a provider (see
  `docs/architecture/translation-engine.md`). An info notice (`role="status"`) shows the progress (“Generating 24
  of 39 translations…”, “You can leave this page. Generation will continue in the background.”); the missing rows
  wait, read-only and `aria-busy`, with “Generating in background…”, while every other row stays usable. The page
  polls about once a second while generation runs — never from a hidden tab — and stops when it is complete.
  Each suggestion lands in its row as AI suggestion · not saved, only while the row is still missing, untouched
  and showing the English it was generated from; a suggestion for English that has changed since is not shown
  (“English changed after this suggestion was generated. Generate a new translation.”), and nothing typed is ever
  overwritten. Then the notice sums up (“36 AI suggestions ready · 2 failed · 1 skipped”, “Generated drafts are
  temporary.”) with Discard generated, a white (secondary) button so it stands out on the info strip; a failed or
  skipped row stays Missing, says why under its field and stays fully usable. The figures change only when
  something is saved.
- **Persisted drafts.** Generated suggestions are kept on the server for 48 hours from when generation started,
  whoever reads them: a reload or a new visit restores them, leaving the page or switching language loses none
  of them and so asks about none. Each administrator has their own per language; one language is generated by
  one administrator at a time (“German translations are already being generated by another administrator. Try
  again when that generation finishes.”). Generate missing is offered again once nothing is running and nothing
  is waiting for review; until then it is replaced by the primary Save all generated (n).
- **Saving and discarding generated suggestions.** Save on an untouched generated suggestion, and Save all
  generated, send which suggestions — never their text: `SaveProjectTranslationGenerationAction` saves the text
  the server holds, each one on its own through `UpdateProjectTranslationAction`, and skips one whose English
  changed or whose translation someone saved meanwhile. Save all generated asks first (OVL-01, “Save n generated
  translations?”, “This publishes these AI suggestions to visitors. Anything whose English source or stored
  translation changed will be skipped.”, Cancel / Save n translations) and reports what it did in one toast.
  Typing in a generated suggestion makes it an ordinary edit, saved as typed and left out of Save all generated;
  saving it lets the server's copy go. Discard and Discard generated let suggestions go on the server too; if
  the server cannot be told, the draft stays.
- **Not in this step.** No review states and no translation history. A source fingerprint is kept with every
  saved translation (`project_translation_sources`): it keeps a generated suggestion from outliving the English it
  was made from, and tells an outdated translation — one made from English since changed — apart.
- **English changed.** An outdated row has the warning badge “English changed · update”, the note “Made from older
  English. Visitors see it until you save.”, Update with AI, and Save without an edit. Under the English, “Changed
  since it was translated”: each changed sentence whole, the words taken out struck through (danger tones), the
  words put in marked (success tones), every changed word of an edit marked; a long text — more than two sentences —
  lists the first six, counts the rest, says “A long text: read the whole translation again, since a change can
  alter the sentences around it.” and keeps the old English in full behind “The old English in full”.
- **Elsewhere.** Languages shows “n to update” under a language's missing count, linking to Needs update in that
  language; Categories, Tags and Rating groups show “Translations to update” beside
  their figures while any of their texts' translations need one, linking to Needs update on the section.
- **Site texts, a page at a time.** The second list, `/admin/translation-center/site-texts`
  (`App\Filament\Pages\SiteTextsPage`), holds every line of the application's text for the language — some nine
  hundred — so it never draws them all. Every line comes with the page once, as data (its key, area, text form by
  form, check and suggestions, never its markup), and the browser draws 25 rows of it at a time — NAV-04's page
  size — in the catalogs' order, with the NAV-04 footer under them (“26–50 of 904 texts”). The search (key,
  English, the language's text and the text a line was checked on, every form of each), Area and Not reviewed /
  Changed / Reviewed / All run over every line, never asking the server, and any change of them starts at the
  first page; the URL keeps them and the page (`q`, `area`, `mode`, `page`), so a reload or a way back lands where
  it was. A link to one line (`?key=`) opens on the page that holds it — the filters loosened if they would hide
  it — scrolled to, marked and focused, the URL keeping its page instead. A row keeps nothing of its own: the
  suggestion being written and the AI draft on its way are the screen's, so a row drawn again, on another page
  or after a search, shows them as they were left, and a line whose form is open stays in the list whatever the
  search says. With that form on another page, an info strip says so (“A suggestion for ui.nav.hot is still
  being written, on page 12. What is in it is kept.”) with Show it, which goes back to it and focuses it. Looks
  right and Review again move focus on to the next line to check on the page it is on now, which may be the next.
  A row out of sight is laid out and painted only as it comes near the screen (`content-visibility: auto`), so
  drawing a page, or clearing a search, lays out what is seen.

**Translation field states (DOM-01)** — they must never look alike:

| State | Badge | Field | Note and actions |
|---|---|---|---|
| Saved | success + dot “Saved” | white | “Stored translation” |
| Missing | warning “Missing” | white, placeholder “Missing · type a translation or use AI translate” | “Visitors see the English text” · AI translate |
| AI suggestion · not saved | info + dot | `#F4F7FD` field, `#C9D5EE` border, `#FAFBFE` cell | “Generated 09:38” · Regenerate · Discard |
| Edited · not saved | outline | gray-400 border | “Saved version is kept until you save” · Discard |

Errors turn the border red-950, name the fix (“Keep {contact_email}”, “4 over the limit”) and disable Save. The
counter turns red past the limit. AI output is a draft until an administrator saves it: it is never written to
the database before Save.

In production the field comes first, level with the English text beside it; under it come the counter, then the
state badge and its note, then the actions (see the deviations below).

**Translation AI** (prototype):

- Top bar: “Updated 09:41”, the period (24 h · 7 days · 30 days, a segmented control) and Refresh.
- Header: title, one sentence — technical monitoring for AI-assisted translation, read-only, translations are edited
  in Translation Center (a link) — and the AI model combobox (FRM-11 style: “AI model”, All models or one model, a
  status badge, a list with each model's calls in the period).
- One card of three sections side by side, each at least 320 wide: **Provider health** (status badge; provider,
  API key, last success, response time, success rate, retry policy, fallback provider), **Usage and cost**
  (provider calls, translated items, tokens in · out, estimated cost two by two; calls per hour or day as stacked
  bars, succeeded in ink under failed in red, with a legend), **Failures and issues** (a tinted line saying whether
  anything is systemic; each error type with its count and Isolated, Burst or Ongoing; “Burst: 5 or more of one
  type within 10 min. Ongoing: still failing in the last 15 min.”).
- **Recent provider calls**: All / Failed, then Time · Usage · Language · Items · Tokens in / out · Cost · Latency ·
  Result, newest first, 20 a page, with “Metadata only. Source text, prompts, translations and API keys are never
  shown here.”

**Translation AI** (production): `/admin/translation-ai` (`App\Filament\Pages\TranslationAiPage`) is the third item
of the Localization section, after Translation Center, with the `bot` icon, drawn entirely in Admin v2 for whoever
may manage project settings (`manage-project-settings`). It is read-only: nothing on it edits a translation or
changes a setting, and nothing is sent to a provider — not on opening, not on Refresh.
`App\Filament\Support\TranslationAiDiagnostics` works out everything it shows; the view queries nothing.

- **State in the URL.** The period (`?period=24h`, `30d`; 7 days by default), a model (`?model=`), All or With issues
  (`?calls=issues`) and the page of calls (`?page=`). Each change is a Livewire round trip that draws the page again;
  a new period, model or call filter goes back to the first page; a value the page does not offer is read as its
  default. A period is whole hours or days ending with the current one, so its chart has exactly 24, 7 or 30 points
  and covers the calls its figures count. Times are UTC, as the application's are.
- **Header band:** title, the sentence with the Translation Center link, then on the right the AI model combobox
  (FRM-11, icons instead of flags, model names in mono) and under it “Updated 09:41 UTC”, the period (FRM-08) and
  Refresh, which reads the records, the configuration and the background generations again and says so in a toast.
- **The model filter** narrows the history, never what translates: its options are All models, then every model
  recorded — by the name its provider reported, a dated snapshot included — with its calls in the period, the
  configured model (or its snapshot) first and badged Current, the others Not current with their last call. The
  configured model is listed before it has any call, “Configured now · no calls recorded”. Nothing is a fixed list.
- **Provider health** is the configuration translations run on now — the configured provider and model, with the
  model's dated snapshots — whatever the filter shows: Not configured (danger) when a public-content batch would be
  refused before sending, asked the way Generate missing asks before it plans; Degraded (warning) when the last call
  that tested the API key — a success, or a rejection of it (`authentication_failed`) — was a rejection, however few
  failures that makes, or while a series of one provider failure of the configured model is ongoing; Healthy
  (success, dot) after a successful call within 24 hours with neither; Configured (neutral) otherwise — a key alone
  is never Healthy. Rows: provider, model, API key (Configured, Not configured or Not required — never the key), last
  success, average response, p95 latency and success rate over the period, retry policy and fallback provider (None:
  the engine has neither). The reason sits in the section's sunken footer.
- **Usage and cost:** provider calls (and how many failed), translated items — succeeded, not sent — tokens in · out
  (and calls without reported usage) and the estimated cost: the sum of known costs, to the cent or “< $0.01”,
  with “n calls with unknown cost” in the due colour whenever any is unknown, and Unknown when all are — never $0
  for an unknown cost. Under them calls per hour (24 hours) or per day, succeeded in ink under failed in red, each
  bar named for screen readers; with no calls, an empty state instead of a chart.
- **Failures and issues** counts failed provider calls and failed items apart and never adds them up — a timeout of
  ten items is “1 failed call · 10 failed items”. Six types are always listed (constraint_violation,
  provider_timeout, invalid_provider_response, rate_limited, authentication_failed, provider_unavailable), any
  other error code once it happens. Failed calls have a pattern: Isolated; Burst — five or more with the same code
  within a sliding ten minutes; Ongoing — such a series reaching into the last fifteen minutes. An item failure
  only (“Provider answered”) has none, so a refused translation never reads as an outage. The line at the top says
  “No issues in this period.”, an isolated count, the latest burst and whether anything followed, or the ongoing
  series as a systemic issue.
- **Recent provider calls** (TBL-01, NAV-04): Time · Usage (Interactive AI or Generate missing) · Model · Language
  (and the tag the provider was sent, “as sr-Cyrl”) · Items · Tokens in / out · Cost · Latency · Result, newest
  first, 25 a page read by the server. A failed call shows its code and HTTP status, a successful one with failed
  items “9 of 10 translated” and the codes; an unknown token count or cost is “—”, named for screen readers. All /
  With issues counts both. Only what a call records is shown: no batch id, no item, no text.
- **Background generations** (`App\Livewire\Admin\TranslationAiGenerations`) is Generate missing as the temporary
  store has it now: the generation of each installed language, through the store's running pointers, and the
  viewer's own for each language until it expires, through theirs — a known list of keys read together, never a
  scan. Each shows the language, Queued, Running or Completed, a progress bar, processed of total, ready, failed,
  skipped, saved and discarded, who started it, and when its results expire; only counts and times reach the
  browser. It is read again every 5 seconds while one is queued or running and on screen, and not at all once
  none is. When the store cannot be reached it says Temporarily unavailable and the rest of the page is unaffected.
  There is no history beyond the 48 hours a generation's results are kept.
- **Configuration and guardrails**, folded away (a disclosure button): provider, model, pricing, provider timeout,
  translation job timeout, queue and its retry_after, queue worker timeout (Not available — set where the worker
  is started), temporary results store, batch TTL, retry policy, fallback provider, hourly limit and budget (Not
  configured — not built yet) and telemetry retention, each read where it is set.

## Content

```text
Content
├── Categories
├── Tags
└── Rating groups
```

Categories and Tags are drawn entirely in Admin v2 (`ManageCategories`, `ManageTags`, one screen each). Their
resources stay for routing, navigation, the policies and global search; the list, the editor and every
confirmation are the one screen's.

- **Header band (LAY-01):** the title and one sentence — the names are the English reference, other languages
  are managed separately — followed by “Open Translation Center” on that section, for whoever may open it. Stats:
  Categories show Active, Inactive and Missing translations; Tags show Tags, Unused and Missing translations.
- **Top bar:** the primary Create category / Create tag, through the `TOPBAR_END` hook, for whoever may create.
  It asks the page by a browser event to open its drawer.
- **Table (TBL-01, TBL-02):** the grids of the [table above](#tables). The list is bounded and already on the
  page, so the clearable search (“Search name or slug”, “Search tags”) runs in the browser and keeps `?q=`; the
  toolbar counts “N of M”. A search that finds nothing offers Create “…”, which opens the drawer with that name.
  Categories are in their sort order, tags by number of posts, then by name. The footer says so (“Sorted by sort
  order. Inactive categories stay attached to their posts.” / “Sorted by number of posts.”).
- **Name cell:** the English name — a real link to the record's drawer (`?edit=`), which a click opens in place;
  an inactive category's in secondary ink — and under it the locale chips (STS-05) of the languages the project
  offers besides English, each translated or missing, with “n missing” in the due colour. Missing translations,
  in the chips' count and the stat, are counted over offered languages only, and for categories over active ones
  only: an inactive category is not in Translation Center while visitors cannot see it, so it shows its chips but
  is not due.
- **Slug** in mono, as stored; **Active** (categories) a success badge with the live dot or a neutral Inactive;
  **Sort order** and **Posts** right-aligned and tabular.
- **Row actions (TBL-04):** Edit inline; the menu holds, for a category, Deactivate (“Hide from navigation and
  uploads”) or Activate (“Show to visitors again”), Translate, and after a separator Delete (“Has posts · deactivate
  instead” or “Unused”); for a tag, Merge into… unavailable (“Not available yet”), Translate, and Delete (“In use ·
  remove it from its posts first” or “Unused”). Translate opens Translation Center on the record — its section and
  unit, in the first offered language it is missing from — and is unavailable, with the reason, for an inactive
  category and for whoever may not open Translation Center. On Tags, Delete is unavailable to a moderator.
- **Activate and deactivate** apply at once, with no confirmation, and toast with Undo (FBK-01); Undo restores the
  previous state and says so (“Dogs is active again”).
- **Drawer (OVL-02):** “New category” / “Edit category” (tags alike), subtitled “Created in English. Translate it
  afterwards.” or “n posts · ID n”. Name, tagged “English · reference”. Slug (FRM-04): on create it follows the
  name — chip “Generated from name” — until the slug itself is typed; once saved it is locked, and Change slug
  unlocks it with a warning: changing it breaks existing links, and, once it differs, “Feed links filtered by
  “old” stop working once you save.” The server keeps a locked slug as stored whatever the browser sends. A tag's
  slug may be left blank: it is then made from the name. Categories add Sort order (FRM-05; a new one goes last)
  and Active (FRM-06, “Shown to visitors” / “Hidden from visitors”). Other languages lists, read-only, each offered
  language with its stored translation, or the English fallback a visitor gets, or “Not translated yet” on create,
  with a Missing badge, and Translate — unavailable, with the reason, until the record exists or while a category
  is inactive. The footer has Delete on the left (it replaces the drawer with its confirmation), Cancel, and
  Create category / Create tag or Save.
- **Errors** say what to do: “Enter a name.”, “This slug is already used by another category. Choose another
  one.”, “Use lowercase letters and numbers, with single hyphens between words: small-pets.”, “Enter a whole number
  from 0 to 999,999.” The English name is held to the length its translations are held to.
- **Delete (OVL-01):** read when the dialog is drawn. Unused, a danger confirmation — the record in a subject row,
  “Its stored translations are deleted with it.”, Delete category / Delete tag. A category any post holds — a
  deleted post that is kept included, which the database still counts — cannot be deleted: a warning dialog says
  how many posts are filed under it and offers Deactivate instead, with what that does; already inactive, it has
  nothing to confirm. A tag posts carry is a blocked dialog: remove it from those posts first. A delete that finds
  posts after the dialog was drawn shows that dialog instead of deleting.
- **Toasts:** “Dogs created. Translations are missing for n languages.” (n the offered languages besides
  English), “Dogs saved”, “Dogs deleted”, “Dogs deactivated” with Undo; tags as “#zoomies …”.
- **Access:** categories are an administrator's. Tags are curated by moderators and administrators; deleting a
  tag, and Translation Center, are an administrator's. Every write goes through its action, which checks the
  policy again.

### Rating groups

Rating groups are drawn entirely in Admin v2 too: the list (`ManageRatingGroups`), a new group
(`CreateRatingGroup`) and one group with its options (`EditRatingGroup`). The resource keeps the routes, the
navigation item, the policy and global search, whose results open a group's editor.

- **List header band:** “Voters pick one option in every active group. Each active group keeps from 2 to 15 active
  options.” Stats: Active groups, Active options (over active groups) and Votes. Create
  group in the top bar opens the new group's page.
- **List table (TBL-01):** groups in the order post pages show them (sort order, then id), no search — the list is
  short. Label (a link to the editor) with its description; Key in mono; Options — “n active” and the inactive and
  archived ones; Votes; Active range — the slots (STS-04, fifteen for every row alike, more for a group with more
  active options) and “2–15 allowed”, “· at maximum”, or “· needs n more” in the due colour; Active; Sort; Edit and the row menu. A legend
  of the slot states sits in the card's footer.
- **List row menu (TBL-04):** Manage options; Deactivate (“Hide from voters, keep the votes”) or Activate (with
  “Needs n more active options” when it has fewer than 2); Translate — Translation Center on the group's
  first missing label or description, unavailable for an inactive group; and Delete, unavailable (“Groups are
  kept · deactivate instead”): a group is never deleted, since its votes are the project's results.
- **Activate and deactivate:** activating a group with 2 to 15 active options is immediate, with Undo; one
  without is a blocked dialog — “Tricks can’t be activated yet”, what it has against the 2 to 15, what to do
  (activate or create n more, or deactivate or archive n) and Open Tricks. Deactivating
  is a warning confirmation (its votes stay stored) with Undo after it.
- **Editor header band:** the saved label with its Active or Inactive badge, then the key in mono, the votes and
  “Shown second on post pages” (its place among the active groups) or “Not shown on post pages”; stats Active
  options, as saved. A new group reads “New rating group”, inactive.
- **Save from the top bar (NAV-02):** the settings are a draft; the top bar shows “Unsaved group changes” in the due
  colour, Discard and Save group (Create group on a new one) while the draft differs from what is saved, compared in
  the browser against the server's `saved` copy through one Alpine store, since the top bar is a component of its
  own. Save also waits while the group would be active without 2 to 15 active options.
- **Group card (LAY-02):** “English reference text.”; Key (FRM-04) — made from the label on create until typed,
  then “Fixed after creation”, with nothing to unlock it; Label (“English · reference”); Description (FRM-03,
  counted to its translation limit); Sort order (FRM-05); Active (FRM-06), unavailable on a new group, which has
  no options yet. Active is sent as it changes, so its error — “1 option is active. An active group needs at least
  2.” — shows before Save.
- **Active options check:** the slots at editor size (STS-04, 15), “3 active · 2–15 allowed”, and a notice: valid
  with room for n more (success), at the most a group takes (info), or outside (warning — saving blocked while the
  group would be active, otherwise what to do before activating it).
- **Translations of this group:** each offered language besides English with “Label and description”, “Description
  missing” or “Label and description missing”, and Open in Translation Center on what is missing — unavailable,
  with the reason, for an inactive group.
- **Options card:** “n active · n inactive · n archived” and Create option; at the maximum an info strip says new
  and unarchived options stay inactive; the table (Label with description · Key · Active, Inactive or Archived ·
  Sort · Votes · Archived date · Actions) on the sunken ground for archived rows; the footer note that options with
  votes are archived, not deleted.
- **Option row menu (TBL-04):** Activate or Deactivate — with “Blocked · a group needs 2” or “Blocked · a group
  takes 15” in its hint when it will be refused — and Archive (“Hide from voters, keep votes”); for an archived option
  Unarchive (“Returns as inactive”); after a separator Delete unused option (danger, “Never voted on”, or “Has votes
  · archive instead”).
- **Option drawer (OVL-02):** “New option in Vibe” / “Edit Goofball”; Label; Key (FRM-04, made from the label on
  create, fixed after); Description; Sort order; Active (FRM-06) — unavailable, with the reason in an info notice,
  for an archived option, in a group with the most active options a group takes (15), or for an active option a
  group with the fewest (2) cannot spare; Archived at,
  read-only. A new option is active while the group has room.
- **Option dialogs (OVL-01):** Archive (warning, the option in a subject row, its votes stay); Delete (danger, never
  voted on, deleted with its translations); “has vote history” — only archived, offering Archive instead; “can’t be
  deactivated / archived / deleted” at 2 active options, with nothing to confirm; and “can’t be activated” at 15,
  with nothing to confirm either. Activating and deactivating an option toast with Undo.
- **The bounds:** every active group takes from 2 to 15 active options; a group sets no range of its own. The
  option actions keep a group's active options inside them, active or not, and making a group active is refused
  when its options fall outside them. A new group is created inactive.
- **Access:** rating groups are an administrator's; every write goes through its action, which checks the policy
  again.

### Project settings

Project settings (`ProjectSettingsPage`) is drawn entirely in Admin v2: one draft over eight tabs — Site identity,
Object labels, Defaults, Feature flags, Sign-in providers, Language ranking, Guest votes and Static pages — saved together from the top bar
through `SaveProjectSettingsAction`. Static pages are its last tab; they have no screen of their own.

- **Header band:** “Project settings”, the saved site name and host, and “English is the reference language”;
  beside it the installation preset.
- **Installation preset:** a button naming the preset applied at installation, with “Matches preset” (success,
  dot) or “Customized · n” (warning) as the draft is typed, or “Not applied”. Its panel says when the preset
  was applied, or that none was, and that presets are applied once from the server; it lists each setting the preset controls that the
  draft differs from — “Preset “Pet” → now “Critter”” — with Revert, which puts the preset's value back in the
  draft. Nothing here applies a preset: that is `php artisan rateguru:setup`. The site's identity is the project's
  own and is not compared.
- **Tabs (NAV-03):** links, so a tab has an address (`?tab=features`, `?tab=pages&page=terms`), switched in place.
  Edit source in Translation Center opens a setting or a static page on its tab. What is typed on one tab stays in
  the draft while another is open.
- **Save from the top bar (NAV-02):** “n unsaved changes” in the due colour, Discard and Save changes, counted in
  the browser — every changed setting and every changed static page field — against the server's `saved` copy.
  Save validates every tab; a refused field shows its error on its tab, and a warning notice above the tabs names
  the tabs that hold one (“Some settings can’t be saved yet: Object labels and Static pages.”). Saved: “Project
  settings saved. Visitors see the changes on their next page load.”
- **Site identity and Object labels (LAY-02):** each English text (FRM-02, the description FRM-03 counted to its
  translation limit) with what it is used for and “Differs from preset · “…”” while it does; in the card's sunken
  footer which offered languages miss which texts, and which have a translation to update since its English
  changed — “Translations: Русский complete · Български missing the description · to update in Deutsch.” — with
  Translate into Translation Center on the first missing one and Update on the first to update. One line however
  many languages are offered: past three, the languages missing a text or with one to update are named three at most
  and the rest counted (“missing in Русский, Deutsch, Français and 17 more”), and the complete ones only counted
  (“5 languages complete”). Static pages say the same of each page's content, and the list of pages says
  “n to update” of a page with nothing missing and a translation to update. Beside the card, “Where visitors
  see it”: the site header, the feed's title and count and a post's links drawn from the draft as it is typed.
- **Defaults:** Default theme (System, Light, Dark) and Default sort (Hot, New, Top), each a segmented control
  (FRM-08) with an icon per option and what the chosen one means under it.
- **Feature flags:** one settings row each (FRM-06, `layout="row"`) in a flush card: what it does, On or Off,
  “Differs from preset” while it does. Switching off Allow user uploads (“Pause all uploads?”) or Allow guest
  viewing (“Require sign-in for everyone?”) asks first (OVL-01, warning); the others switch at once. Every switch
  applies when the settings are saved, as the dialogs' footnote says. Under them, Blocked sites for links, then
  Content Studio: Site profile, a textarea of what the site is, in a few sentences — the head of every instruction
  Content Studio's generation sends, `{site}` filled with the site's name — the neutral line as its placeholder,
  saved as none when left empty. Its description says that Content Studio's own photos are always of verified
  adults, so the sentence saying so is added by itself, and for a member's post only once it was checked; there is no
  switch for it.
- **Sign-in providers:** “Email and password sign-in is always on.” and one row per provider — Configured or Not
  configured (with the server keys it needs), how many accounts sign in with it, Enabled or Off. Switching one off
  asks first: its buttons are hidden and its sign-ins refused, the accounts stay linked, and people who only ever
  signed in with it are shown on the login page how to set a password.
- **Language ranking:** the switch for the whole feature, comments in the visitor's language first and OpenAI's
  checks, one settings row each (FRM-06) in a flush card; under it the numbers it runs on — the fresh windows for
  guests and members, a strong post in another language every n places and how strong, the Hot floor and the
  OpenAI checks per day — each a number stepper (FRM-05) with its range and what it means, as many to a row as fit,
  held to its range on Save; under them how the languages look now — the published posts by language, where the
  checks of texts stand, how often the readings agreed (`docs/architecture/language-ranking.md`).
- **Guest votes:** the switch for the whole feature, the dashed +1 of a waiting vote and the taste match, one
  settings row each (FRM-06) in a flush card; under it when the sign-in dialog opens by itself — radio cards
  (FRM-09), After some votes or Only when the bar is tapped — with the numbers of waiting votes it opens at, typed
  as “3, 10”; under them how many days a guest's waiting votes are kept, a number stepper (FRM-05)
  (`docs/architecture/guest-votes.md`).
- **Static pages:** the list — each page's name, “n translations missing” or “Translated”, “· edited” while its
  draft differs — and the open page: its path, View page, the English Content (FRM-03, “Plain text. Line breaks
  are kept.”), and its translations in the footer with Translate. There is no title field: a page's title is
  application text (`ui.page_titles`), the same standard name in every project, translated with the release.
- **Access:** project settings are an administrator's (`manage-project-settings`); every write goes through
  `SaveProjectSettingsAction`, which refuses translations and the offered languages.

## Content Studio

```text
Content Studio
├── Publications & plans
├── Action queue
└── Sample library
```

Content Studio is where administrators prepare what the site publishes. The accounts its content comes from, the
Personas, are kept in the Users area beside the members ([Personas](#personas)), right after Users in Moderation.
Its section holds only screens that work: the prototype's Reply rules and Reply log arrive with their own screens,
never as items before them.

### Publications & plans

The list (`ListStudioPlans`), a new publication (`CreateStudioPlan`) and a publication's editor
(`EditStudioPlan`) are drawn in Admin v2 over `StudioPlan` (`StudioPlanResource`). A plan is a draft of a post, never
a post, until Review and confirm on its Publication step approves it; its actions then run, and are managed, in the
Action queue. Every write goes through the plan's actions (`docs/architecture/studio-plans.md`).

- **List header band:** “Prepare publication drafts before reviewing and publishing them.” Stats: Total plans,
  Drafts, With image and With author — figures that can be counted now; nothing about scheduled or published posts,
  comments or votes, which no plan has yet.
- **Toolbar (TBL-02):** the search over the title, the id (`#123` or `123`) and the author's username and names —
  never a deleted author's; State (All, Draft, Approved, Running, Completed, Cancelled) and Image (With image, Without
  image) as filter dropdowns with their
  chips, in the URL, a value the list does not offer dropped; 25 a page, the most recently saved first
  (`StudioPlansQuery`, a registered stable pagination boundary); a page past the end shows the last one.
- **Table (TBL-01):** the title — a link to the editor — or “Untitled draft #ID”, with the id; the author with
  avatar and username, “No author selected”, or “Deleted user” and nothing else of a deleted account; the photo at
  thumbnail size from its smallest variant, or a placeholder; the publication date — “When approved” for a plan
  published once it is approved, the date it will carry, or “Date not selected”; the state (STS-01, Draft
  outline); Last updated. A draft has Edit and the row menu — Edit draft and Delete draft; a plan past its draft
  has the two disabled with the reason.
- **Empty states (TBL-05):** “No publication plans yet” with Create publication; “No plans match” with Clear
  filters.
- **The editor (NAV-02):** one Admin v2 page for a new publication and for an existing one, saved from the top bar
  with the count of unsaved changes, Discard and Create draft or Save draft, and the browser's question before a
  page with unsaved changes is left. Three steps under the title — Post (Media, texts, author & votes), Discussion
  (Comments & their votes), Publication (Plan & timeline) — with Back (disabled on the Post step's first tab),
  “Step n of 3” and Continue — on the last step Review and confirm — in a footer kept at the foot of the window;
  moving between them saves nothing and loses nothing, and none is locked by an incomplete draft. Continue waits
  only while media is on its way — a photo or a video being uploaded and checked, or a link being imported —
  saying “Wait for the photo or video to finish uploading.”; a video still processed once it is stored holds
  nothing back. The Post step has two tabs,
  Media & texts and Votes, which Continue and Back go through in turn; Media & texts is the whole post on one page,
  in the order it is made — its language and author the whole width; then, the screen halved on a desktop (from
  1280 wide), its media with what the model sees of it folded under it on the left and Post text with Generate post,
  the options and the final texts on the right, one over the other, the media first, on anything narrower; then its
  category, tags and answers — the reading and keyboard order the same at every width — drawn once with the page and
  hidden on the other steps, so a photo on its way up and Generate post with
  the thread it waits for go on wherever the editor is. On a phone everything stands one over the other, nothing is
  wider than the screen, and every control of the step is at least 40 high — a chosen tag's Remove included, its
  chip as tall.
  - **Post · language and author:** first on Media & texts, the Post card: Language — the languages the site offers,
    its default first, each with its flag (FRM-11), and the plan's own when the site no longer offers it, marked “not
    offered to visitors” — beside Post author — the persona chosen on a trigger, the living personas found on the
    server in a panel under it, those whose own language is the post's first, then those who write it besides, each
    with its language codes after its username (a restricted one with “This persona cannot publish while
    restricted.”), Pick at random and Clear author at its foot; a language chosen that is not the author's own gives
    the post an author whose own it is — unless the author was chosen by hand on the page and writes it — said in a
    toast (“Author changed to @…, who writes …”) — one over the other on a phone, and under both one hint naming the
    language: “The post is written in English, and its author, commenters and voters are drawn from the personas
    whose own language it is, then from those who write it besides — others only when none is left.” Generate post
    writes the post in the language chosen here, above it. A language chosen is saved at once, alone — nothing else
    typed is saved with it, and it is no change left for Save draft — and a refused save says “Someone saved this
    draft after you opened it, so the language wasn’t saved.” with Reload. Once it has stayed chosen for about 2.5
    seconds — going through the list sends nothing — the post is written again in it, then its thread (see Post
    text).
  - **Post · media:** under the Post card — the left half beside Post text on a desktop — nothing waits for Save. While there is no photo, one block takes it, as the site's own upload form
    does, with no source to switch to first (FRM-08): the drop zone — Upload image, or a file dropped on it, the
    limit read from `uploads.images.max_kilobytes` — and under it, after “or paste a link”, one field for any link:
    a direct link to an image is taken as it is, a public post's or a page's link gives its picture, with the sites
    read directly (Instagram, X, Facebook, Pinterest) and the one the link is for marked. A file is previewed at once in place of the
    sources, which stay out of the way until it is stored, uploaded (“Uploading photo…” with its progress),
    stored (“Processing photo…”) and analysed, its preview kept until the saved photo has loaded in its place so
    the photo never blinks out; a link is imported (“Importing
    photo…”) once it is a whole address and typing has paused, never twice running. On a new publication the
    first photo makes its Draft, with the author the page started with — an active Persona drawn at random among
    those whose own language is the post's, then those who write it besides, to change, clear or Pick at random
    again — and the top bar's Create draft
    becomes Save draft, which then opens the
    publication's editor on the same step. Once there is a photo, the
    sources give way to it: the photo, its file name, dimensions, size and type, one line saying whether it is rated
    SFW or NSFW and by whom — “SFW · rated automatically”, “NSFW · set by a moderator” — or why not yet — “Checking
    whether it is SFW…” (the line alone read again every few seconds while on screen, and only while a check can
    still be on its way), “Not rated yet: the automatic check didn’t run — choose by hand” (warning colour) once none
    could, “Checked for SFW once it is processed”, “Not
    rated: the automatic check failed — choose by hand” (warning colour), “Not rated: the classifiers on this server
    only record their answers — choose by hand”, “Not checked: no classifier is configured on this server — choose by
    hand” — over Mark SFW and Mark NSFW, a Saved or Replaced badge, Replace
    — the sources again, with Cancel — a file dropped on the photo to replace it, and Remove from draft, taken off
    at once. A failed upload or import is said by its source (FBK-02 warning, “Upload failed.”) with Try again,
    apart from the analysis. A video or animated GIF — MP4, MOV, WebM or GIF, uploaded or from a link to a file or a
    post, within the upload form's size and length (`uploads.videos`), a clip refused in the browser before a byte
    is sent when it is too long or too large — goes through the media queue a member's video takes: its chosen
    frame, or its link's still, is shown with “Processing the video. It plays here once it is ready.” — read again
    every few seconds while on screen, and only then — until it plays with its poster, or “The video couldn’t be
    processed. Replace it with another file or link.”; its analysis, and its post, are written from frames of it
    once it is processed, the analysis card saying “The video is being processed. It is analysed as soon as it is
    ready.” and then “The video is ready. Its analysis starts in a moment.” meanwhile; it is replaced and removed as
    a photo is. At the card's foot, What the model sees — the analysis of the saved photo, its own component,
    technical context for the text generators rather than for the admin — folded to one line, the summary of a
    native fold (`details`): opened by keyboard or pointer, on a plan past its draft too, whose step disables its
    controls; open or folded as it was left through every redraw, and folded again for every new photo. The line
    holds the title, a badge (Not started, Analysing, Done, Failed, Not configured) and what the analysis has got
    to, each change read out as a status: “The analysis starts as soon as a photo is added.”; “Uploading photo…”,
    “Processing photo…” or “Importing photo…” while a new one is on its way, nothing of the old one shown; “Waiting
    for analysis…” and “Analysing photo…” (read again every few seconds while an attempt is on its way, the line on
    screen or not, and only then); once done, a count of what it found — “3 subjects · 1 action · 2 details”,
    with “· motion” for a video or GIF seen as frames, or “No subjects, actions or details noted” when none of the
    three has any, the rest still there to open; “Nothing noted” only for a stored result that is no description;
    “This photo has not been analysed yet.”;
    “Photo analysis is not configured.”. What needs the admin is said on that line, open or not, in warning
    colour, its action right under the fold: a failure in its own words, or “The analysis did not finish. Try
    again.”, with Try again and “The photo is sent to OpenAI again — a new, paid request.”; a photo changed elsewhere
    with Reload; a video that couldn't be processed. Opened, the rest: “Technical context for the text generators. Not
    shown to visitors.”, the description under Scene summary, Subjects, Actions, Setting, Composition, Notable
    details, Visible text and Uncertainties, with the date and the model in a hint and Re-run analysis, “a new, paid
    request” — also for a photo stored before analysis was on —; a re-run shown as the first run was — the result
    before it gone from the card at once, three placeholder lines while it waits and runs — and a failure shown with
    nothing of the result before it; and the photo's File, Dimensions, Size and Format (LAY-03). Neither the media
    nor its analysis is part of Save draft.
  - **Post · Post text:** beside the media on a desktop, under it below that, one card: Generate post in its header — the heading “Post text”, “Pick
    any title and any description; they don’t come in pairs. Both fields stay editable, and nothing is saved until
    Save draft.”, and the button beside it, under it on a phone — then how far the post and its thread have got,
    then the title options over Final title beside the description options over Final description, each final field
    level with the other, where the card is wide enough to read both — the whole width of a tablet, a half of a
    desktop from 1760 wide — and the titles and their field over the descriptions and theirs in a narrower desktop's
    half and on a phone. Every post written looks as the first did — Generate post, Generate post again, Write again,
    Try again or the post written again in a language chosen: both lists wait for it over as many placeholders as it
    writes options (“Waiting for the post’s texts…”, “Writing the post’s texts…” or “Writing in Russian…”,
    `aria-busy` on each list), the options already there kept aside and out of reach (refused on the server too); the
    media's analysis line is drawn again as the request starts and ends, so it says “Waiting for analysis…” or
    “Analysing photo…” over its own placeholders, as for a re-run, never a failure before and its Try again; and,
    while the request is on its way — not while a language just chosen settles — Final title and Final description
    are read-only, their box dimmed (a sunken surface, a dashed border) and their text at full contrast, since what
    lands may replace them. What lands takes the lists'
    place; when it fails, the options before come back, usable, under the failure; under them Write
    the thread again when it is offered, and Source URL. Generate post and the options are a component of their own
    about the saved media, drawn afresh for every media in the places the card keeps for them; the final fields are
    the page's, so a new media leaves what is typed in them as it is. Generate post: The post — “Not written yet.”, “Writing the post from
    its media: the analysis, the titles and the descriptions.” (FBK-02 info), “10 titles and 3 descriptions in
    English, with the analysis above.” — the language the options were written in, the post's when they were —, or
    why not (FBK-02 warning) — and The thread — “Written once the post is, for
    its first title unless you type or choose another, as the Discussion step’s settings ask.”, “Writing the thread
    for the post as it is saved. It replaces the discussion once it is ready — unless the post, its photo’s analysis
    or a persona changes first, which leaves it out of date.”, “The thread is written. It is taken in on the
    Discussion step.”, “n comments on the Discussion step.”, why not, or — for a thread the plan can no longer take
    in — “The last thread was written for the post as it was before a change — a save, a new analysis or a persona —
    so it wasn’t taken in.” (FBK-02 warning) with Write the thread again — then Generate
    post, Generate post again once anything is written, “Paid requests to OpenAI: one for the post from its media in
    English, the post’s language — the analysis, up to 10 titles and a few descriptions — then one for its thread,
    and one more when the checks turn some of its comments down. A title you typed or chose stays; one Generate post
    put in gives way to the new first option. The thread is written for the title, description, author and date as
    saved, so those are saved before it is asked for — nothing else.” It writes
    the post's request, waits for it — one already on its way is waited for, never sent twice — and then has the
    thread written for the title typed or chosen, or else for the first option, put in Final title as choosing it
    would — also in place of the title an earlier Generate post put there, still as it put it — and saved with the draft, a new
    publication's in place, the page staying where it is; no thread for options, or a title, written in another
    language than the post's now (an info toast says so); with comments in the discussion
    it asks “Write the post again?” (OVL-01, warning) first: how many comments are replaced, two or three paid
    requests — an answer for those comments alone: one saved since asks again. Media
    just kept on the page goes the same way once its own request has written — a video's once it is processed —
    replacing no comment unasked: with comments, the post stays written and a toast says to write the thread on the
    Discussion step. A language chosen on a new publication before its first media is saved with that media, on its
    own, the rest typed staying unsaved; one whose save was refused is saved first. Disabled while it waits for its
    own request, the post is about to be written again in a language just chosen, or a thread is on its way, or — a request
    of the options alone on its way is joined, never paid twice; with the thread's request not configured, Generate
    post is off and Write again still writes the options —
    while a video is processed (“The video is being processed. The post can be written once it is ready.”); read
    again every few seconds while the request or the thread is on its way, on whichever step the editor is, and
    only then. There is no tone and no author's voice. Then Titles and Descriptions, each list the newest batch for
    the media and its analysis as they are now under “Set n · English”, numbered; Titles has Write again — the
    options alone, the analysis with them, a paid request, no thread. Descriptions starts with No description, in
    use while the draft has none — what a new draft has — so the description may stay empty. Choosing one puts it
    in the final field under its list as typing would — unsaved, counted in the top bar, editable, saved only by
    Save draft — and marks it in use. A batch with no description says “No descriptions this time: most posts have
    none.” A batch written in another language than the post's is never shown: while the post is written again in
    the language chosen, both lists wait over their placeholders under “Writing in Russian…”, The post says “Writing
    the post again in Russian, its language now: the analysis, the titles and the descriptions, then its thread.”,
    Generate post and Write the thread again wait, and nothing in the language before is offered; with nothing on
    its way, the lists say “Written in English” and “The titles were written in English, and the post is in Russian
    now.”, with Write in Russian. The thread taken in, in another language, is said under The thread (“The thread’s
    12 comments are in English, and the post is in Russian now.”) with whether it is replaced with the post —
    nobody changed it since it was taken in — or was changed since and stays; a thread written to replace it while
    somebody changed it, voted on it or kept it as is meanwhile is not taken in: “A thread was written in Russian, but
    the discussion was changed by hand, voted on or kept as is meanwhile, so it was kept.” (FBK-02 info). Before any
    thread is asked for, what it is written from — title, description, author and date — is saved alone, said in a
    toast (“The title, description, author and date were saved, as the thread is written for them. Anything else not
    saved yet is still to save.”). A new batch takes the
    place of the one before once it is written. With no batch yet, while the request is on its way both lists wait
    for it (“Waiting for the post’s texts…” or “Writing the post’s texts…” over as many placeholders as the request
    writes options), and a failure is said in their place (“Generation failed”, its own words, “The final title and
    description are unchanged.”, Try again). With a batch already there, the lists wait just the same while a new
    one is on its way, its options kept aside; after it failed they come back, usable (“Set n · English · new
    options weren’t written”), the failure said in Generate post (“New options weren’t written: … The options below
    are still the media’s.”). With no media, “Add a photo or video
    above first: the post is written from it.”; unconfigured, “Post generation is not configured. The post can still
    be written by hand.”, the step working as before. Batches written for an earlier photo or analysis are neither
    shown nor used.
  - **Post · final texts:** in Post text, Final title (3 to 120, with its counter) under the titles and Final
    description (up to 2,000) under the descriptions. Written again in a language just chosen, the post puts its first
    option in Final title only while it is empty or still the one Generate post put there; a title or description
    typed or chosen stays, and says under its field, while the field holds it, “Your title was given in English, and
    the post is in Russian now. It stays as you gave it: choose or type one in Russian.” (FBK-02 info) — and no
    thread is written for such a title. Once a thread was taken in and the title, description or
    language changed since — as saved, or as typed — “The thread was written for an earlier title, description or
    language. It isn’t written again by itself.” (FBK-02 info) with Write the thread again — for a thread in another
    language “The thread was written in English, and the post is in Russian now.” and whether nobody changed it since,
    so the thread written with the post takes its place, or it was changed and isn’t replaced by itself, with Write
    the thread in Russian — which waits while the post or its thread is on its way, saves the title and description
    first and asks “Write the thread again?” (OVL-01, warning) before it replaces comments; then Source URL, never the
    link a photo is imported from. Last, Category and tags — the category (an inactive one kept and marked) and up to
    ten tags — beside the author's answer in each active rating group. The steps take the whole width, as the
    prototype's do.
  - **Discussion:** laid out and working as the prototype's Discussion step, in a component of its own drawn once with
    the page and hidden on the other steps; a new publication says “Save the draft first to prepare its discussion.”
    until its Draft exists. First, Discussion settings — “Comments are written in the post’s language, each by a
    persona who writes it while any is left, on the shape of a real comment from the sample library.” — in the first of three columns:
    Total comments (0–40, fifteen at first, with “No discussion: the post publishes without automated comments.” at
    none, “Some of them come as replies, as real threads have them.” from two, nothing more at one), Mood — Random,
    Admiring, Horny, Playful and Mixed as toggle buttons, Random chosen at first, then the one last set for the plan, or
    else the one the last whole tree was asked with; “Drawn at random for each tree.” or “Every tree leans this way until
    you pick another.” Horny leans a tree to horny comments and proposals: Content Studio’s own photos are always of
    verified adults, with no setting to say so. On a member’s post left unchecked in Generate tree’s question no comment
    is horny, a proposal or about her body, whatever the mood, so a Horny tree is drawn as a mixed one — and Personas, never chosen here: “Picked
    when the tree is generated: n active, those whose own language is the post’s first, then those who write it
    besides.”, then the ones picked for the
    current tree as chips, “Picked for the current tree, by the post’s language. Generate again to reshuffle.” Then a strip of its own, “Generate from the settings above”, with what they ask for (“15 comments · random mood · a
    persona each”, or “No discussion · the post publishes without automated comments”), a hint — why generation waits, “The tree has comments. You’ll be asked before it’s replaced.”, or “One
    request to OpenAI — a paid call.” — and Generate tree, or Regenerate tree once there is one. It waits while the
    post has unsaved changes or a generation is on its way; a tree that would replace comments asks “Replace the
    discussion?” (OVL-01) first. One asked for earlier, in another tab or by another administrator, is waited for as
    what it is, a whole tree or a comment written again, with an info toast saying nothing new was asked for; one
    finished while the editor was closed is taken in when it opens. While the tree is generated, six placeholder rows stand in for it; it is taken in the
    moment it is ready, and a failure is said over the tree with Try again. A tree taken in that was written for an
    earlier title or description says so over the tree (info): “The discussion was generated for an earlier title or
    description. It isn’t regenerated automatically.”, with Regenerate and Keep as is. Then Discussion tree, “n comments · n
    top-level” and + Comment, in two tabs. Comments: each comment on the post by its time, its replies indented under
    it on a guide, each a box with the persona's avatar, name, an Automated tag, its label (C1, C2, … in the order
    shown), “↳ C1 · name” for a reply, a deleted, non-persona or restricted persona marked, the time after the post
    (“+8 min”), its text, and Reply (comments on the post only), Edit, Regenerate — “Rewriting…” with the text faded,
    then the new text and a toast “New text for C3 · same author and time” with Undo, which gives that comment its
    text back — and Delete, which asks first
    (OVL-01, danger): “Delete C3?” or “Delete C1 and its 2 replies?”, “Replies can’t stay without their parent, so
    the whole branch leaves the plan.”, the comment, and “3 comments removed: C1, C2, C3”, then a toast with Undo,
    which brings them back; the next change, or a Reload, leaves nothing to undo. A comment whose text the
    generation's checks still turned down after asking again — a phrase the site already has, an opening the thread
    has, a second rating — is marked Needs a look (warning badge) beside its label, the tree's description counting
    them (“· 2 to look at”), until it is edited or written again and passes. A tree written in another language
    than the post's now says so in the same notice as earlier texts, in warning colour so it is never taken for the
    post's thread — “The discussion was generated in English, and the post is in Russian now. Nobody changed it
    since, so the thread the Post step writes in Russian takes its place once it is ready.” while that post is on its
    way, both requests configured, otherwise “… Nobody changed it since: Regenerate writes it in Russian in its
    place.”, or, changed by hand
    since, “… It isn’t regenerated automatically, so nothing changed by hand is lost.” — with Regenerate and Keep as
    is. A thread on its way in the language before, ended as the post is written again, settles as no failure. A generation on
    its way is read again also while the step is hidden, so the thread Generate post asked for is taken in there.
    Timing, drawn by the comment votes editor: every comment, reply and vote on them in one list by its time — #,
    Action (“Comment C1”, “Reply C2”, “Vote up”), Executor, Parent, Offset from post (a number with min, h or d,
    changed in place: a comment's saved at once with its votes moving along, a vote's saved at once too), After
    its parent, Dependency (“After the post”, “After C1 at +8 min”) and a comment's votes. A comment is written in a dialog, 560
    wide — “New top-level comment”, “Reply to C1” or “Edit C3” — with the persona as chips found by search (active
    ones, and the comment's own author whatever its status), Replies
    to, Text (1 to 1,000, with its counter) and “Appears after the post” in min, h or d with “+X after the post · Y
    after C1”, or a warning when a reply would come before its comment; Save writes it at once, “Saved to this draft
    at once. Nothing is published.”, each refusal kept by its field.
  - **Publication:** Publish now or On a chosen date (FRM-09) with the date and time in the application's time
    zone, “Publication date not selected” while there is none; Overdue actions, once any action's moment has
    passed — how many, and that they run as soon as the plan is approved, in plan order, keeping their planned
    dates, with no choice offered; Ready to approve? — every problem the approval preflight finds on the saved
    plan, each with a button to the step that holds it, or that everything is in order, and a warning while
    anything on the page is unsaved; the Final publication card — the photo, title and description, author,
    category, date and how many actions, then the post's votes and answers and the discussion's comments,
    replies and votes, each part with Edit — with “Saving the draft publishes and schedules nothing. Review and
    confirm approves it.”; and beside them the Action plan (`StudioPlanActionPlan`): Total actions, Overdue and
    In the future, a legend, the post's and the discussion's lanes on a timeline with a line for now, All · Post
    · Discussion (FRM-08), and a table of every action laid out as the prototype's — its columns, a 36 high
    head and 50 high rows, 13/18 type and 12/16 under it, moments as Today, Yesterday, Tomorrow or 20 Oct 12:00
    — Planned, Part, Action (in two lines: Publish post, Comment · C1, Reply to C1 · C2, Upvote C1 or Answer · the
    question · the option, a comment's text when it is pointed at; and after what: the post, C1), Executor,
    Runs at (On approval, or its moment) and State (Ready to run or Scheduled, Overdue under it) — 25 a page
    (NAV-04), with Recalculate; a preview of exactly what approval writes, nothing written. Review and confirm (OVL-01) asks “Confirm this publication?” with the post, its author and
    date, the comments and replies, the votes and answers, how many actions, how many overdue and how many wait
    for later, and whether the executor is on; Approve and publish approves the plan as saved. It is disabled
    while the preflight finds anything, held back with anything unsaved — “Save your changes before approving.”
    — and refused with Reload for a version somebody else saved since. An approved plan opens here, closed: its
    Publication status — the state, who approved it and when, its post with Open post, a warning while the
    executor is off — with Open in Action queue and Stop remaining actions (OVL-01, warning), over its own actions
    as they stand, each with when it ran or why it stopped and Open post or Open comment; it reads itself again
    while the executor is on and anything waits or runs. The date is chosen in
    the prototype's date and time field (`x-admin.ui.date-time-field`), never the browser's own: a 48-high trigger
    with the moment and how far it is from now — the past in the due colour — over a dialog of quick picks (Now,
    Today 18:00, Tomorrow 09:00, In 2 days, A week ago, A month ago), the month as a grid of days from Monday, the
    time in hours and five-minute steps with 09:00, 12:00, 14:00, 18:00 and 21:00, and the moment as it stands;
    Apply takes it, Cancel, Escape or a click outside leave the date as it was. A screen's own moments come first
    among the picks (`quick-picks`): comments for a published post offer “Post published”, the moment it was
    published, and no day, pick or time before it can be taken. The days are an ARIA `grid` with
    one tab stop: the arrows move a day or a week, Home and End to the week's ends, Page Up and Page Down a month
    (with Shift a year). The dialog opens under the trigger, over it when only there is room for all of it, and
    otherwise wherever it is whole between the top bar and the footer.
- **Saving:** the texts through `CreateStudioPlanAction` or `UpdateStudioPlanAction`; the photo the moment it is
  chosen through `SetStudioPlanImageAction` or `RemoveStudioPlanImageAction` — each handed the version the editor
  last read or wrote, so neither is in conflict with the other, and the texts typed stay unsaved until Save. Each
  error stays by its field, and Save shows the step it is on. A save or a photo drawn before somebody else's save
  is refused with a toast and a warning notice whose Reload draws the plan as it is, keeping what was typed until
  then; a draft deleted meanwhile can no longer be saved; a plan past its draft opens closed. A new publication's
  editor opens once it is saved, and Save sent twice, or a photo sent twice, makes one plan. The discussion is
  written the moment it changes, as the photo is, through `SaveStudioDiscussionTreeAction`, and what AI wrote taken in
  through `ApplyStudioDiscussionGenerationAction`; the plan has one version, and each of the page's writes takes the
  version the other's left — once the plan is at it and still holds what that editor drew — so none is in conflict
  with another, while one drawn before somebody else's save is refused, the discussion's with Reload discussion. A
  Reload of either editor is said to the other, so one Reload brings the page up to date.
- **Delete draft (OVL-01):** from the row menu and the editor's header, “Delete this draft?” — “The draft will be
  removed. Its image will be released if nothing else uses it.” — Cancel and Delete draft, through
  `DeleteStudioPlanDraftAction`, refused for a draft changed since and harmless for one already gone.
- **Access:** an active administrator's (`manage-studio-plans`): the navigation item, every page and every
  Livewire request ask, and so do the actions.


### Action queue

The Action queue (`StudioActionQueue`, `/admin/studio-actions`) is drawn in Admin v2 over Content Studio's business
queue itself (`studio_plan_actions`), never Laravel's jobs: every action approved plans wrote.

- **Header band:** “Every action approved publications run: posts, comments, replies, votes and rating answers.
  Planned and actual times are kept apart.” Stats: Pending, Running (sent or running), Held and Errors.
- **Executor:** a band under it says whether the executor is on — each action sent the moment it is due, the
  minute's run sending whatever was missed — or off, nothing sent or run; Switch on or Switch off asks first
  (OVL-01, warning), with how many actions are pending (`SwitchStudioExecutionAction`).
- **Toolbar (TBL-02):** the search over the publication's title, the action's id (`#123` or `123`) and its persona's
  username and names — never a deleted account's; State, Kind and Publication as filter dropdowns with their chips,
  in the URL, a value the list does not offer dropped; Planned: latest first or earliest first; 25 a page
  (`StudioActionsQuery`, a registered stable pagination boundary).
- **Table (TBL-01):** Publication — a link to the plan — with its id and the action's; Action — what it does and its
  kind, after what; Executor — avatar, username and name; Planned, the due colour while it waits past its moment;
  Runs — Due now, its moment, Sent, Since, Ran or Failed, with its attempt; State (STS-01) with its failure code;
  Retry for a failed action, Resume for a held one, Cancel for one not yet run, and Details, which opens in place:
  why it stopped, its planned and earliest moments, when it finished, its attempts, the action it depends on, Open
  plan and Open post or Open comment.
- **Cancel (OVL-01, warning):** “Cancel this action?” — cancelled for good with every action of its branch still
  waiting; nothing already published is taken back — Keep it and Cancel action (`CancelStudioActionAction`).
- **Reading itself again:** every five seconds while the executor is on and anything waits or runs.
- **Access:** an active administrator's (`manage-studio-plans`); the switch also asks `manage-project-settings`.

### Sample library

The Sample library (`StudioSampleLibrary`, `/admin/studio-samples`) is drawn in Admin v2 over Content Studio's own
library of real writing (`studio_samples`, `docs/architecture/studio-sample-library.md`): the titles, descriptions,
comments and replies the generation imitates, collected by an administrator from any source and kept only once
reviewed.

- **Header band:** “Real titles, descriptions, comments and replies that Content Studio imitates. Upload them from any
  source; nothing joins the library until you review and save it.” Stats: In the library, Languages and Waiting for
  review. While reading is not configured, a warning notice says so; the library itself works as before.
- **Add samples (OVL-02, 480):** opened from the top bar. A drop zone takes several files at once — picked, or dropped
  on it — JSON, HTML, CSV, text, Markdown and JPEG, PNG or WebP screenshots, up to the configured size each, twenty at
  a time; the files chosen, each with Remove; then “Or paste text”, a textarea read as one more import. Read queues
  one import a file and one for the text (`RequestStudioSampleImportAction`); a file not taken — of a kind the
  library does not read, empty or too large, or one whose job the queue would not take — is named by the drop zone
  with why (FBK-02 warning), and the drawer stays open on it, those refused as they were picked included; once
  everything is read, it closes with a toast. Read waits while any file is on its way; closing the drawer cancels
  the uploads still on their way, and one finishing after it is dropped.
- **Imports (LAY-02 with TBL-01):** every import still open — Queued (neutral), Reading (info, with its dot),
  Ready to review (warning) and Failed (danger) — newest first, then the five decided last, Saved (success) and
  Discarded (outline). Each with its file and type, its state with how many pieces are read, how many samples it
  gave, how many were kept, or why it failed in its own words; Stalled (warning) for one waiting or reading with
  nothing moving for longer than any part could; when it was added and by whom; Review for one ready, and Discard
  for any not decided yet — one still being read stops there, the dialog saying so. The page reads itself again
  every five seconds while an import is being read, and only then.
- **Review (OVL-02, 480):** “Review comments.json”, how many were found; every sample in the order read, each with a
  box (FRM-07) — all ticked, but one whose text the library already has, marked “Already in the library” on a
  sunken row — its kind and place (“Comment 3”), its language, the sample a reply answers (“↳ answers Comment 1”),
  its text exactly as written and its labels axis by axis; Tick all and Tick none over the list. The footer has
  Discard on the left, Cancel, and Save to library with how many are ticked. Save asks “Save n samples to the
  library?” (OVL-01) — those the library already has are left out, the rest of the import dropped — with Keep
  reviewing and Save to library (`SaveStudioSampleImportAction`); Discard asks “Discard this import?” (OVL-01,
  warning) with Keep it and Discard import (`DiscardStudioSampleImportAction`). Each opens over the drawer.
- **Toolbar (TBL-02), in a bar of its own over the statistics and the table:** the search over the text; Kind,
  Language (each with its count), Intent and Show (In the library, Removed) as filter dropdowns, with chips for the
  first three, in the URL, a value the list does not offer dropped, and how many samples they leave; 25 a page, newest
  first (`StudioSamplesQuery`, a registered stable pagination boundary). Filters first, so the page reads from what is
  chosen down to what it shows.
- **Statistics (LAY-02), under the toolbar:** for the samples the table shows — the search, filters and Show above
  included — kind by kind — chosen beside the title (FRM-08) when there are several: the samples, the median and
  90th-percentile words of one, the share with an emoji, and, for Intent, About, Form and Tone, the share of samples
  carrying each label, the most common first (STS-03, the figure beside each bar). Kept for a minute for the same
  filters, and read afresh once the library changes.
- **Table (TBL-01):** the text — three lines at most — with the file it came from; Kind; Language (mono); its labels
  axis by axis; Words, with Emoji under them when it has one; Remove from library, with Undo in its toast
  (`ExcludeStudioSampleAction`), or, among the removed, Restore (`RestoreStudioSampleAction`).
- **Empty states (TBL-05):** “The library is empty” with Add samples; “No samples removed”; “No samples match” with
  Clear filters; and in the imports card “No imports yet”.
- **Access:** an active administrator's (`manage-studio-plans`): the navigation item, the page, every Livewire request
  and the actions ask.

## Growth

```text
Growth
├── Games
├── Experiments
├── Analytics
└── Traffic sources
```

Growth holds the games visitors play to discover the site, the comparison of their versions, where the site's
visitors come from and what they do, and the paid traffic that brings them. Its section holds only screens that work:
of the prototype's Growth, the experiment editor and the Email tab of Analytics are not built (see their
deviations below), and no item stands for them. Every figure is counted by RateGuru itself; nothing on these
screens comes from, or leads to, an outside analytics tool.

Every day chosen in Growth is chosen in a drop-down calendar, never the browser's own, and nothing in it waits for
an Apply or a Cancel. A range of days is chosen as a booking site has it, in the date range field
(`x-admin.ui.date-range-field`): one calendar of the date field's month grids — two months side by side where they
fit, one on a phone — whose first click starts the range and whose next ends it, a day before the start starting it
again; while only the start is chosen the days from it to the pointer or the focus are lightly filled, and a range
chosen shows its two ends filled and the days between lightly. The range is taken the moment its end is clicked;
Escape or a click outside keep what was taken before. It keeps the date field's keys (the arrows, Home and End, Page
Up and Page Down, with Shift a year; Enter or Space chooses), marks today, disables the days outside min and max, and
its days are Y-m-d, so what the server reads and validates is unchanged. It is the period picker's custom range on
Traffic sources, Growth → Analytics and a game's Analytics — drawn in the picker's own panel beside the presets, so
the period is one drop-down, applied at once within the days visits are kept and, on Analytics, no longer than the
range it reads at a time: past that the days can't end the range, and the calendar says “Up to 93 days at a time”.
It is also a source's fixed price, whose end may stay open: the start is taken the moment it is clicked, the
calendar says “Pick the end date, or close for no end”, the field then reads “From 12 Nov 2026 · no end”, and No end
takes the end off a range that has one. A single day — a campaign's price From, and the day corrected on Spend, one
of the network's last fourteen in its own time zone — is the date field (`x-admin.ui.date-time-field`) with
`date-only`: the same trigger and dialog, with the day and how many days it is from today, quick picks named for
the field, the month or the months of a year, and no time; a day clicked or a quick pick is taken at once and the
dialog closes. Every calendar opens whole on the screen and inside a drawer's scrolling body.

### Games

The library (`ListGames`) and a game's editor — one page per tab — are drawn in Admin v2
over `Game` (`GameResource`, group Growth, `gamepad-2`, not globally searchable). Every write goes through the
games' actions (`docs/architecture/games.md`); the operator guide is `docs/admin/games.md`.

- **Library header band:** “Run interactive games.” Stats: Total (not archived), Live, Drafts and Paused. No
  New game: the library lists the games there are.
- **Toolbar (TBL-02):** the search over the title, the internal name and the address; Status and Mechanic as filter
  dropdowns with their chips; Sort (Last updated, Name A–Z); 25 a page (`GamesQuery`, a registered stable
  pagination boundary).
- **Table (TBL-01):** the game's icon — its mechanic's, on a 40 tile — and its title, a link to its editor, with
  the internal name, mechanic and address; the newest version and where its traffic stands; the status (STS-01);
  Plays, Completion and Sign-ups of the last 30 days, a dash for none; Last updated; the row menu (TBL-04) with
  Edit, Preview, Analytics and Versions. The status is changed in the editor, not in the library.
- **Editor band:** the game's icon on a 44 tile, the title and status; under the title the mechanic, the address and
  the internal name, each behind its icon; the status menu (Go live, Pause,
  Resume, Archive, Restore — each asked first, Go live only with traffic) and the tabs (NAV-03): General, Content,
  Flow, Versions, Traffic, Analytics and Preview. Save, Discard and the unsaved count sit in the top bar on the tabs
  that edit, and the browser asks before unsaved changes are left. Under the tabs, edge to edge, a warning strip
  (FBK-02) while a tab holds saved changes players don't see: “n changes since Vm:” in medium weight and the changes
  as the editors name them — each while there are three at most, else the first three and “and n more” — then which
  versions players play and Publish Vn…; past three, a native disclosure, “All n changes”, lists every change under
  its flow or content set.
- **General:** General information across the page: Title and Internal name side by side, Address (FRM-09, locked
  once first published), Description (FRM-03, 240) and the cover image as a row — its thumbnail, file name and
  size, Upload or Replace and Remove; stored the moment it is chosen. Beside it, 320 wide and below it under 1280,
  Example round: the mechanic as a badge, a round of it drawn from placeholders with the game's title, and the
  mechanic in a sentence. There is no page for a new game.
- **Content:** three panes under the band, the side ones running the page's height and staying in view under the
  top bar. Left (320): the content set — “Content set”, its name, its rounds and the versions made from it (“5 rounds ·
  Used in V1”) — opening a 440-wide menu over the page: the sets, each with the same line and a check on the one on
  screen; Show archived with Restore on each; Name of this set, Copy set, New set, and Delete set for a set no version
  used or Archive set for one a version used, with why; then Rounds or Results (FRM-08, Results counting what is
  to fix) and that results belong to the set; then the rounds — “Rounds · n” with Add round, each round with its grip,
  its number (ink when on screen), its name and whether it can be published (green Complete or the first issue in
  the due colour), dragged onto the round whose place it takes with a line where it goes, or moved with Move up and
  Move down in its menu, which has Duplicate and, after a separator, Delete; at the foot how many are ready. Middle (up to 1040, centred): “Round n of m” with Previous and Next; a round's Round name, Question,
  Description, Round mode as two cards (the crowd or a correct answer) and Play without points; its two options as
  cards — the option's letter, its picture as a 260-high tile showing the whole picture, upright or wide, that opens the picker over published posts with a picture
  (their upvote share and votes) or the upload, Post or Upload (FRM-08), the post or the upload, Answer label and,
  for a correct answer, Mark correct; then Reveal message, Show each post's upvote share and the crowd pick — each
  post's share and votes, the rule, the verdict with Choose another post or Use a correct answer, and that
  publishing freezes the votes; Choose another post names the option it changes — the one short of votes or off
  the site, or either when the shares are too close. Results: Points per round, the crowd limits, and the result
  profiles in a drawer (OVL-02) with their match ranges (range slots), the checks and Fit ranges. Right (360, from
  1360 up): Live preview — an iPhone as the reference draws it (402 × 820 at 0.7463: the island, the status bar, the
  home indicator) with the site's own game screen below the status bar, played from the draft as it stands, unsaved
  edits and pictures chosen but not yet stored included, without the preview banner; Reset and Full game above it, Theme (Dark, Light) and Photos (As
  uploaded, Landscape, Mixed — square frames —, Portrait) below; below 1360
  it opens over the page from Preview round. Round mode is two cards padded 10 and 12, radius 10, each with a 16
  radio, its name and a 12px line.
- **Flow:** as the reference draws it. A band: the flow on screen — “Flow”, its name and the versions made from it —
  opening a 480-wide menu with a search over names and steps, the active flows (their steps in order and versions),
  Show archived, a new flow from a template (Result First, Email Before Result, Direct Play) and a footing; the ⋯ menu
  with Archive flow and Delete flow, each with why when it can't; Copy flow and Preview. Then three panes running the
  page's height: the step library (250) — “Steps”, each kind a row with its sign, name and one line, ticked when in
  the flow, + when it can be added where it fits best, greyed with the reason when it fits nowhere; the flow down the
  middle (up to 520, centred) — its name renamed in place, the versions as a badge, what keeps it from being
  published, and its steps as cards joined by a line (each its sign, name, audience, one-line summary and problems;
  Move up, Move down and Remove; the game on the sunken ground, “Same in every flow”), the + on the line between two
  cards opening the steps that fit there beside it; and the selected step (360) — its sign, name and place, Settings
  (Show to with who skips it, Next pair as rows, the delay with − and +, sign-up as rows, the texts, then Remove step
  and Save flow at the far end of its foot) or
  Preview (Preview as Anonymous or Logged in; Theme Dark or Light, kept from step to step; the step in an iPhone from
  the flow as it stands, unsaved edits included; Open full preview).
- **Versions:** a content set and a flow, the checks (rounds, results, flow) and Publish Vn — asked first, with
  “take over Vm's traffic” as an option; under the checks a warning notice (never a hold) when the texts the version
  would freeze are not all translated: a line per offered language, “Russian: 3 missing · 1 needs an update”, each
  figure a link to Translation Center narrowed to the game and to Missing only or Needs update, and the languages
  named again in the publish dialog; the note when the set or flow, or a translation of it, changed since the
  newest version made from them, naming the changes as the notice under the tabs does; the versions with their set, flow, rounds, traffic, attempts, publisher and
  Preview, Retire and Restore (retired versions behind Show archived).
- **Traffic:** per audience — anonymous visitors and logged-in players — the shares of the active versions (FRM-05,
  whole percentages adding up to 100), Add, Remove, Split evenly, Reset and Apply shares; under anonymous visitors,
  Splits for a source — each split's source and campaign (“Every campaign of the source”), its shares, Edit, End
  split (asked first) and Results, and Split for a source opening a new one with the same share controls and Save
  split, with a notice while Record visits is off; the periods, newest first, each Current or Ended with the
  visitors it assigned, the attempts started and completed, and Results, which opens the period in Experiments.
- **Analytics:** Group (FRM-08), the period picker (7, 30, 90 days, all time, or a range on its calendar), Versions,
  Device and Country (FRM-10, a country or a country group); the figures against the window before; Versions on paid
  traffic with its own paid source; Traffic sources with its own device; the funnel, each rate naming the step it is
  a share of; Sign-ups; The game, step by step, comparing up to three versions by the share of the way or every round
  (a segmented switch), and After the result, both as one table with a bar per version, each version told by its tone;
  Rounds reached and Results for the chosen version or the busiest one; Break down by version,
  flow, content set, device, country or country group; the traffic periods, each with its data badge — One version,
  No visitors yet, Too early, Enough data, by the rule Experiments follows — a split's source and campaign, and
  Results; last, while Funnels are on, Funnels and goals with this game: the name, the steps as chips, This game or
  Any game, Entered and Converted, and New funnel with this game. Empty states say there is nothing to measure before
  a version is published, and nobody of a group in a period. Growth → Analytics → Games draws the same partials from the same view model (`GameAnalyticsView`).
- **Preview:** as the reference draws it. A band of switches — “Preview mode”; Source (Draft or a version), Content
  set and Flow for a draft; Theme (Dark, Light); View (Mobile, Desktop) and, on a desktop, Display (Browser window,
  Full page); Visitor (Anonymous, Logged in); Language — with Restart, Open and Fullscreen, and before them, for a
  published version still active of a live or paused game, Copy test link (its toast: “Test link copied. It plays
  V7 for 7 days and records nothing.”). Then the
  stage on the sunken ground: the site's own game page in an iPhone (402 × 820), in a dark Chrome window (1000 × 660,
  the game's tab and address) fitted to the stage, or across it; Fullscreen lays the whole screen over the window,
  Journey scrolling within it. Beside it Journey (300): the flow's steps, the one on screen marked and the ones
  before it done as the frame moves, each starting the game again there; the result for a number of matches; and
  that nothing is recorded.
  Inside a frame the game page leaves out its own preview banner.
- **Access:** an active administrator's (`manage-games`): the navigation item, every page, every Livewire request
  and the preview route ask, and so do the actions.

### Experiments

`ExperimentsPage` (`/admin/experiments`, `flask-conical`, after Games), drawn in Admin v2 from the start, its figures
read once the page is in a browser (`wire:init`, TBL-06 skeleton until then). Everything on screen is in the
address — `q`, `show`, `status`, `page`, and `period` for a period's results, with `goal` for the goal its versions are
compared by — and anything it can't read is the default. The architecture is `docs/architecture/analytics.md`
("Experiments"); the operator guide is `docs/admin/experiments.md`.

- **List header band:** “Experiments” and “Every Apply in a game’s Traffic tab starts a period. When a period has two
  or more versions, it compares them on the same metrics. Nothing to set up here.”
- **Toolbar (TBL-02):** the search over the game's title, internal name and address (FRM-01, “Search games”); Show
  (All periods, Comparisons) and Status (All, Current, Ended) as segmented controls (FRM-08); the count of periods.
- **Table (TBL-01):** Game; Group — the audience behind its icon (`user-round`, `user-check`) and, for a split, its
  source and campaign, a general period beside a split reading “Everyone else”; Period and its days; Versions with
  their shares; Visitors; Data (STS-01: One version outline, No visitors yet neutral, Too early warning, Enough data
  success); Status (Current with its dot, Ended); Results. The latest started first across every game, 50 a page
  (NAV-04, `ComparisonPeriodsQuery`, a registered stable pagination boundary). A click on the row opens the period.
  Empty: “No periods match these filters.”, or before any “No traffic periods yet. Each Apply in a game’s Traffic
  tab starts one.” The footnote says shares change in each game's Traffic tab.
- **A period's results:** the breadcrumb leads back to the list; the top bar holds Delete period, for an ended period
  not hidden, and Open Traffic. The header band names the game, the audience and a split's scope (“Trust Your Taste ·
  Anonymous visitors · ExoClick tests”), Current or Ended and the data badge, then the days, shares and visitors.
  Periods for the same game, audience and scope switch in a strip; a hidden period has an FBK-02 strip, “Hidden from
  Experiments.” with Show in Experiments; a second strip says what the figures show so far. The table (TBL-01, one
  grid scrolling sideways inside its card) has Version (the reference marked), Share, Visitors, then Game starts,
  Completions, Email captured, Registrations, Activated · 7 days and Goal reached — each the rate of those assigned,
  the count, and “· +0.3 pp” against the reference, toned once the period has enough data and the difference is 0.3
  points or more; a dash names why (Not in this flow, Already signed up, Needs 7 days, No visitors yet). The footnote:
  “Rates use the visitors assigned to each version. Deltas compare with V7, the version with the largest share. The
  data badge follows accounts.” (players who reached the goal, for logged-in players). Under it, while Funnels are on
  and to whoever may open Analytics, Compare by any goal: Goal (FRM-10, the administrators' own, then the built-in),
  what it counts in words, and Version, Visitors, Reached it, Of visitors, Difference — the points and the evidence,
  toned on strong evidence alone — with Refresh and Open the goal; skeleton rows while it is counted, a strip that
  says why a goal can't be counted here. Versions and Analytics lead to
  the game's tabs, Analytics on the period's days. A period that doesn't exist: “Period not found” / “This period
  doesn’t exist any more.”
- **Delete period:** hides the period (`HideGameTrafficPeriodAction`) and comes back to the list with a toast, “Period
  deleted. Its numbers stay in the database.”, and Undo.
- **Navigation count:** the comparisons running now (neutral), “Comparisons running now” as its label.
- **Access:** an active administrator's (`manage-games`): the navigation item, the page, every Livewire request and
  the action ask.

### Analytics

`GrowthAnalyticsPage` (`/admin/analytics`, `chart-no-axes-column`, after Experiments), drawn in Admin v2 from the
start. The architecture is `docs/architecture/analytics.md`; the operator guide is `docs/admin/analytics.md`.

- **Header band:** “Analytics” and “Where visitors come from and what they do. RateGuru counts every figure here
  itself.”; the period picker (its presets — Yesterday, Last 7, 30 and 90 days, This month, Last month — beside the
  range calendar, up to 93 days); Device, Source and Campaign as filter dropdowns (FRM-10); the chosen source as a
  chip with × (“Remove source filter”); “Counted by RateGuru” behind `shield-check`; “Figures read HH:MM UTC” with
  Refresh (ghost, `refresh-cw`) on a tab whose figures are kept. Then the tabs (NAV-03, `x-admin.ui.tabs`,
  scrolling sideways when they don't fit): Overview, Site engagement, Campaigns, Tracking links, Landings, Games,
  Experiments, Retention, Geography, Journeys, Funnels — only tabs that are built.
- **State:** everything is in the address — the tab, `period` or `from` and `to`, `device`, `source`, `campaign`,
  and each tab's own (Overview `sort`; Site engagement `a` and `b`; Campaigns `csort`, `creative`, `link`, `segment`;
  Tracking links `q`, `edit`, `show`; Games `game` and the game's filters; Experiments `exp`; Retention `dim`;
  Geography `gsort`, `open`; Journeys `who`, and the funnel it was opened from; Funnels as below) — and anything it can't read is the default. Only the rows of the
  Campaigns tree opened or closed by hand stay with the page.
- **Reading:** asking for the page reads no visit; the open tab alone is read once the page is in a browser
  (`wire:init`), with TBL-06 skeletons until then; figures of every tab but Journeys are kept per administrator for
  10 minutes, and Refresh, or saving, deleting or restoring a segment or saving a tracking link, reads them again.
  FBK-02 notices say when Record visits is off (warning, with the way to Traffic sources), when Record site visits is
  off (“Only game visits and paid clicks are recorded. Switch on Record site visits to see the whole site.”) and
  since when visits are recorded; TBL-05 empty states say “No visits recorded yet”, “Too early for these days” and,
  for a tab reading visits, “No visitors for these filters” with Clear filters — never an empty chart or table.
  Games and Retention say “The source and campaign filters don’t apply on this tab.” while one is chosen.
- **Overview:** eight figures (Visitors, New visitors, Game starters, Game completers, Accounts created, Activated
  users — a Too early badge while accounts can still activate — Visitor → registration, Visitor → activation), the
  first six with “+18% vs the previous 30 days”; the acquisition funnel of eight steps with Of previous and Of
  visitors and See an example journey; Visitors per hour, day or week as bars with their markers, on a scale of round
  values, with a readout line of the busiest bar or the one pointed at, tapped or arrowed to; Traffic sources
  (Source · medium, group badge, Attribution basis, Visitors, Started, Completed, Registered, Activated, Human-like; Sort; a row
  filters the page; while a source or a campaign is chosen, titled All traffic sources, the source the page is narrowed
  to lit — info background, a bar at its start — and the other rows set back to 45 % until pointed at; Other referrals;
  All sources); Referral performance; Data notes; Tracking with Tracking settings.
- **Site engagement:** the scope line; nine cards, each with its unit as a pill (Visitors, Actions, Accounts) and the
  change against the window before but Unique post viewers; Website funnel; Compare sources (sides A and B, each a
  choice of the six biggest sources); Content engagement (Post as `#id`, views, viewers, votes, comments, engagement,
  registrations), its footnote naming the accounts not attributed; Registration funnel (Landing — all, Home feed, Any post,
  the posts landed on most as `#id title`, Other pages — in the address; Landed, Opened sign-in or sign-up with what
  opened it under it, Saw the registration form, Started signing up with Sent the email form and Went on to Google or
  Facebook under it, Signed up, Confirmed the account, Activated; Count, Of the step before, Of landed; its foot
  Signed up by any way and the reasons refused).
- **Campaigns:** the tracking link banner when opened from one, with Back to tracking links; Where spend comes from;
  Paid sources with Settings and Segments; a chosen paid source's Segments (Add segment, Source settings; the
  segments' rows with their Rule chips, verdict badges and pencil; Not in any segment); Campaign performance, a tree
  of campaign › creative › game with Sort, “estimated” tags, Unpaid, Spend with no visits and Best activation rate.
  The segment editor is an OVL-02 drawer (`TrafficSegmentEditor`) previewing its catch as it is typed; deleting
  leaves an FBK-01 toast with Undo.
- **Tracking links:** Create tracking link, the search (“Search name, campaign or creative”), the count; rows of Link
  · destination (New for a day), Source · medium, Campaign · creative, Visitors or “No visits yet”, Registrations,
  Activated, Created and the row's Copy URL, View analytics, Edit or Rename, and Duplicate. The editor
  (`TrackingLinkEditor`) and the details are OVL-02 drawers: Destination (Game, Site page, Custom), Source, Medium,
  the campaign parameters, the Generated URL with Copy link and a preview; once a visit came, only the name, under an
  FBK-02 strip (`lock`): “This link already has visits, so its URL is locked to keep reports comparable. You can
  rename it, or duplicate it to change parameters.”; after saving, the link's details.
- **Landings:** Landing page performance (Landing page with its note, Game, Experience, Visitors and the rates) and,
  beside it, the latest open comparison with Experiment results.
- **Games:** the game's own Analytics (as under Games above) with Game on the segmented track (FRM-08), the games
  not archived wrapping onto more lines; Open Games when there is none.
- **Experiments:** the comparisons as chips (up to twelve, “Current · day 8”, “Paused · day 8”, “Ended 22 Sep”) and
  All in Experiments; the heading with its status; Duration, Traffic, Primary metric and Assigned; each version's
  panel with its steps; the verdict strip (`circle-pause` while the game is paused); the table — Metric · share of
  assigned, the Reference column, then per version its rate, k of n, relative change and Evidence badge — the
  primary row marked Primary on a sunken ground, scrolling sideways with Metric fixed; Conditional rates ·
  secondary; the footnote with the thresholds.
- **Retention:** the definition strip (“Retention counts a qualifying return: …”); New users, Returning users, Day 1,
  Day 7 and Day 30; the chips; Registration cohorts with its legend and, on Last 30 days and every device, the line
  that adds the cohorts up to New users; Retention by acquisition source and by originating game.
- **Geography:** the strip on how a place is known, with the IP database's credit; Countries and cities with Sort,
  the open country's cities under it, share bars, Other countries and Location unknown last.
- **Journeys:** the search (“Look up a visitor_… or user_… ID”), “Admins only · lookups are logged”, Examples; the
  journey's heading, the timeline (`x-admin.ui.timeline-item`) beside Attribution and Identity.
  Opened from the people of a funnel's step: Back to the funnel over it all, with what became of them there.
- **Funnels** (while `analytics.funnels.enabled` is on; last of the tabs; `only`, `funnel`, `split`, `with`,
  `traffic`, `over`, `before`, `inside`, `people` and `build` in the address): “Funnels and goals” with All or Goals, Start from a template
  and New funnel (primary); each row its name — a goal's behind `target` — the steps as chips with an arrow between
  them, the time they have, who enters, Entered, Converted with its share (“Too early” while everyone still has time)
  and Change; Built-in goals and Archived fold. The editor is a drawer (OVL-02) that asks before it closes with
  something changed. One funnel: Back; its name over chips saying how it counts; Compare with…, Edit, Duplicate and the
  row menu; Entered, Got to the end (Reached the goal), Conversion and Still have time; Compare with the period before
  (a pale bar under each step) and Breakdown. The steps are bars on one scale, the last one ink, those who still have
  time hatched, the step most are lost from on the due colour's ground with a line saying how many; on a phone each
  step's figures stand under its bar. Under them the breakdown — Best and Lowest marked where a share is shown — and
  What each step costs. Two funnels stand side by side, or one over the other: ours filled, the other an outline.
  Unfold the game (ghost, `chevron-down`) under a step that starts one opens Inside the game under its bar: the
  Game and Version they started, each a choice (FRM-10) where there are several, then a thin bar for each round and
  the result with its people, share and how many are lost there, the most on the due colour; The whole game leads to
  the game's own analytics.
  Who stopped here (ghost, `users`) under a step opens its people in the widest drawer (OVL-02): Stopped after this
  step or Got to the end, each with its count; a sentence with their share; Who they are on the segmented track, each
  value a row to press — its bar, people, share, and how often it stops here, the highest on the due colour; The
  people with the search by ID, a select each for Source, Device, Country, Landing and Day, and Clear; the rows fifty
  a page with Open journey. On a phone the bars go, each person's lines stand under one another, and the drawer takes
  the whole width.
- **Elements:** what the kit has no component for is the screen's own, under `resources/views/filament/pages/analytics`
  and `…/experiments`, on `.rg-admin-analytics*` and `.rg-admin-experiments*` classes. The kit grew the icons the
  screens ask for (`flask-conical`, `user-round`, `user-check`, `chart-no-axes-column`, `link-2`, `radio`,
  `circle-pause` among them) and, for every Growth date, the date range field above. Text is sized only by the
  `--rg-admin-text-*` tokens.
- **Access:** an active administrator's who may manage traffic sources (`manage-traffic-sources`): the navigation
  item, the page, every Livewire request — the drawers' included — and the actions ask. A moderator sees neither
  Growth page.

Deviations from the fifth delivery for Experiments and Analytics, each for the reason given:

| Prototype | Built | Why |
|---|---|---|
| Experiment editor: Draft, Running, Paused, Completed; Setup, Variants, Audience, Goals, Results; Create and Duplicate; global search “Experiment · …” | not built; a period's results page instead | an experiment is a traffic period, set up on a game's Traffic tab; the editor rests on a default experience and a pause that sends everyone back to it, which the traffic model doesn't have |
| Experiments list: Data from 1,000 visitors and 7 days; no paging | the application's bar — 10 confirmed accounts on every version, or 10 players who reached the goal for logged-in players; 50 a page | one rule for Experiments and the game's own Analytics |
| A period's Group: the audience | the audience and a split's source and campaign; the general period beside a split reads “Everyone else” | the owner's splits for a source: each split is a comparison of its own |
| Period view without a goal; “No single goal: compare the metrics side by side.” | plus Goal reached; “… The data badge follows accounts” (players who reached the goal) | every flow has a goal, and the badge needs a primary metric |
| Breadcrumb “Growth › Experiments › {game}” | “Growth › Experiments”, the game and audience in the heading | the shell's breadcrumb is built from the navigation |
| Delete period on any period | only on an ended one; the game's own tabs still list it | an open period is where visitors go now; the game's tabs are its record |
| The navigation counts running experiments | the comparisons running now: open periods with two versions or more | there is no experiment of its own to run |
| Analytics → Experiments: experiments X-1 to X-3, A/B only, always “Balanced”, an unpooled z-test from 400 visitors | comparison periods of two to four versions, each against the reference; the split checked (`SampleRatioCheck`); a pooled two-proportion test from 10 conversions on each side | what the application compares, by the bar it already uses |
| Evidence: Strong, Ahead not sure yet | also “Behind, not sure yet” for a version trailing the reference, and No clear difference; a winner only on strong evidence, the reference itself when every other version is strongly behind | “ahead” for a trailing version would say the opposite of the figures |
| Analytics → Experiments: Paused pauses the experiment | Paused is an open period of a paused game | there is no pause of its own |
| In Growth → Games: Comparing V7 · V8 and Running experiments in the library, a data badge and Delete on the Traffic tab's periods, All in Experiments, a hidden period gone from the game's tabs | Results on each period of the Traffic tab and of Analytics' Traffic periods, nothing else | the Games screens change only by the way into Experiments |
| Open in PostHog, Analytics integrations (PostHog, Umami, OpenPanel, GA4, ad spend imports), Session replays, Heatmaps, Paths, View session in PostHog, Blocked browser events | none; the Tracking card: Record visits, Record site visits, Send postbacks, the IP database, API connections, Visits recorded since | no outside analytics without a task of its own; every figure is the site's own |
| 11 tabs | 10, without Email; no Users returning through email in Retention | the site sends no email, and delivery figures would need a mail provider's webhooks |
| “…anything from an external tool is marked” | “Where visitors come from and what they do. RateGuru counts every figure here itself.” | there is no external figure |
| Nothing | “Figures read … UTC” and Refresh | the slow tabs are kept for a few minutes, and the page says since when |
| A two-month calendar, figures up to yesterday, the period kept across pages | the shared period picker: presets beside the range calendar (two months, one on a phone), taken at the second click; today included; the period in the address; at most 93 days | Analytics reads the visits themselves, with no totals kept aside |
| Hidden Site and Language filters; Tablet; Demo data; € | none; mobile and desktop; $ | one deployment is one brand; a browser's language is kept 90 days; the owner's decisions; a prototype artefact |
| Sources as “Name · medium” from a tag dictionary; Instagram and Google Ads found automatically by fbclid and gclid | a key of network and class of traffic — tagged and untagged traffic of a network one row, its paid traffic another (Google Ads beside Google); a paid source by its `rg_src` link; an unknown site by its domain, folded into Other referrals | a person counts once per source; a click ID without spend gives neither a price nor a postback |
| A campaign silently wins over the source; the campaign list never narrows | both apply together; the list narrows to the source's campaigns; choosing another source drops a campaign that isn't its | a filter is never silently ignored |
| Overview's Traffic sources: the chosen source's row sunken | while a source or a campaign is chosen, “All traffic sources”: every source still, the one the page is narrowed to — a paid campaign's own too — lit and listed (in the last place when past the ten biggest), the rest set back | the table never narrows, so the chosen source reads against all the others; campaigns and creatives are on the Campaigns tab |
| A tab ignores a filter without saying so; Landings ignore the source and campaign, Geography the campaign | Games and Retention say so; Landings and Geography read every filter | honest filters; one population, by the session's entry |
| Registration and activation of every visitor; “Rates use unique visitors”, “{x}% of visitors” | of new visitors; “Start rate uses visitors; registration and activation use new visitors”, “{x}% of new visitors”, “Registered · of new visitors” | a known visitor can't make a new account |
| A registration rate marked below 4.5 % | below two thirds of the table's rate, from 30 new visitors | an absolute line depends on the site |
| Funnel: Result viewers, Registration CTA clicks, Registration starts | Reached the goal, Saw the sign-up form, Signed up; Site engagement's Registration funnel adds what opened the sign-in dialog, the registration form seen and the sign-up started (the email form sent, or Google or Facebook) | the milestones a visit records — a few named steps of registration, never a record of every click |
| Source rows add up to the total | a person in every source they came from; the total counts each person once | people, not visits |
| Referral: share links generated, valid codes | Share clicks, Results shared, Visits from shared results and how far they went | shared links carry no code |
| Data notes: consent, blocked events, duplicates, “Ad spend isn't connected” | Unattributed, Crawlers and previews, Pages that never ran, Opened in the background, never seen, Automated browsers, From datacenters, Spend — the spend no visit took included, as Traffic sources counts it | what the application records |
| Demo chart markers | a version published, a paid campaign's first click, a comparison started (a split named by its scope); at most six | what is recorded |
| The chart as the screen draws it | the screen's own bars (`rg-admin-analytics__bars`), as Translation AI's | the kit reference names no chart, and the frozen kit takes one only through a reviewed design change |
| Advertising cost data with four modes; the ExoClick settings drawer | “Where spend comes from”, read only; Settings opens the source's editor | demo modes; a source's settings live in Traffic sources |
| Segments only for ExoClick; ×1.25 and ×0.5 from 100 visitors | any paid source; Strong from 125 % and Block candidate at 50 % of the source's accounts per new visitor, Too little data below 100 new visitors or 10 accounts on the source; up to 20 segments of 8 conditions | every paid source can be sliced; a verdict needs both sides measured |
| A game row's spend “Organic”; a campaign without spend “Organic” | the game's share of the spend; “Unpaid” | the prototype's mistake; Traffic sources' word, and an email is not organic |
| A search campaign's creative is `utm_term` | `utm_content`, else `utm_term` | one level of creative |
| Tracking links: five site paths and a games hub; an exact duplicate URL only warned; a Tracking link button in the game editor | the home feed, hot and top posts and each active category; a duplicate set of tags refused (“Another link already uses these tags: TL-12”); links made on the Tracking links tab | how the feed is built; one set of tags is one link's visits; the Games screens are unchanged |
| Landings: Experience “Result First r3”, a site column, a static Too early, an A vs B card | “{flow} · V{n}” with notes from the periods, no site; Too early while none of the row's accounts has matured; the reference against each other version | flows have no revisions; one brand; a rule instead of a flag; a period has two to four versions |
| Journeys: `visitor_8f31c2`, Consent, PostHog, “Variant A of Result Gate Test”, activation 7 minutes after signing up, a table of lookups | `visitor_` and 8 hex digits of the visitor hash, no Consent or PostHog, “Assigned V8 in the period from 08 Oct”, “Came back on day 3 and voted — activation rule met”, a log line per lookup | opaque IDs from the hash; no consent is asked; activation is an action on days 1 to 7 |
| Site engagement: Vote cast before signing up, a Site column, five fixed sources in Compare, post figures for any period | no vote step, no Site, the six biggest sources, post figures for the last 90 days and “—” before | a vote needs an account; one brand; a browser's posts are kept 90 days |
| Retention: fixed chips and sentences about Reddit and Instagram | the biggest sources and games as chips, sentences from the figures | honest wording |
| Global search “Campaign · …”, “Journey · …”; breadcrumbs “Games › {game} › Analytics” | neither | Filament's global search doesn't search pages; each game has its own Analytics tab |


### Traffic sources

`TrafficSourcesPage` (`/admin/traffic-sources`, `megaphone`), for active administrators
(`manage-traffic-sources`). The header band carries the period and the source filter; the tabs are Report,
Campaigns, Value, Spend, Sources and Logs, each read once the page is in a browser. The top bar holds only
Add source. Editors — a source, a campaign — are OVL-02 drawers with a draft saved by their footer. Sources →
Tracking holds Record visits, then Record site visits as a row under it, off on a new installation and on only
while Record visits is — what Growth → Analytics reads the whole site's visitors from, changing nothing on this
page — then Record what visitors see and do as a row under it the same way (landing pages measure whether they
were on screen and used, and what contradicts the browser; off until the privacy page says so), and Send
postbacks. Below the IP database a networks line names the networks' database build, the hosting and VPN
networks and Private Relay ranges it holds, any last error, and DB-IP's credit.

Deviations from the fifth delivery, each for the reason given:

| Prototype | Built | Why |
|---|---|---|
| Full Result: one "Action on the card" choice | sign-up and share switches kept, plus "Way on": next step, a post, the feed | the app already keeps them apart |
| "Email the card" | not built | nothing is ever sent |
| Go to Page → Games catalog | a feed category, a tag, a page of the site, another site | the site has no catalog |
| Feeds Main / Top today / Newest | the site's sorts Newest / Top / Hot | that is how the feed sorts |
| Post `/p/{id}-{slug}` | `/posts/{id}`, shown as `#id` | the site's own address |
| ExoClick blocks sites by API | sites, by their domain, and zones | its API blocks both |
| Draft / Tracking only source states | no draft; "Tracking only" is an active network without rules | a state too many |
| The report's period in calendar days | each network's own day, in its reporting time zone | the figures match the network's |
| Country only in the report | country › city | the owner's decision |
| Losing always judged | only once 30 accounts are measured on the site | otherwise the first weeks block everything |
| Likely bots after 30 clicks, below one share of pages opened | from 100 clicks, below both the general share and a share of the source's own average (50 %), or below a floor whatever the average (5 %) | pop traffic opens the page far less often than banners, and a few dozen clicks say too little; below the floor a site can't pay back on pop prices |
| Losing once the minimum spend or clicks are reached | not before 3 days after the site's first click in the rule's 30 days, and with a target price of an account (the campaign's, else the source's) once it has cost twice the target | an account takes days to confirm, and a target says what losing means for that traffic |
| One block rule for every source | the general rule in Report → Worth blocking, and any threshold set for one network in its editor's Blocking pane, empty keeping the general one | sources differ too much for one line |

### Notifications

`PushNotificationsPage` (`/admin/notifications`, `bell-ring`), for active administrators
(`manage-push-notifications`); web push is described in `docs/architecture/push.md`. Three tabs, Setup,
Messages, Asking and Stats, kept in the address (`?tab=`). Setup's cards, top to bottom: Who
gets notifications — FRM-08 Off, Test (administrators' devices only) and On, every option off until the keys
exist; Keys — Create keys, then the creation time, the count of active subscriptions and the public key as a
locked identifier, with Replace keys only while no browser is subscribed; My devices — Subscribe this browser,
which asks the browser's permission from the click itself, and Send a test to my devices, over a table of the
administrator's own subscriptions with Remove; Recent tests — each test's state and when it was sent, shown and
opened. Messages: Preview in — FRM-11 over every installed language (`?preview=`) — then a card for each kind of
push in the order of its priority, numbered, each with Send it, its English title and text with their limits, Save,
a preview of the notification in the chosen language with example values (and a line when it would go in English),
how many languages it is translated into with the first missing ones, and a link to Translation Center's Push
Notifications. Asking: When to ask — a checkbox per moment, the days of quiet after Not now (1 to 90) and Save; Installing
the app — FRM-08 Off, Test and On for who is offered the app, a checkbox per kind of device (Android, iPhone and iPad,
computers) and Save — then the window's four texts in English, read only. A game's Versions tab carries Tell players
about a new duel (`docs/architecture/push.md`, "Duel pushes") for those who may manage notifications: FRM-09 for whom
it tells, the push's English preview, a warning while it can't be sent, and Tell players — or, while a campaign runs,
which version and rival it tells about, to whom and until when. Stats: FRM-08 7, 30 or 90 days (`?days=`); Subscribed now —
stats of devices, members', guests' and the installed app's, with a line by device and by language; a table for each offer,
the asking window and the install offer, of its steps by moment with the share that said yes; a table of pushes by kind
with a link to Analytics; and the installed app's people by kind of device with a line of the days opened. Every change answers with a toast; a refused one (no keys, a stale save,
too many tests) names why.

## Engagement

Engagement is a section of its own, built from the Engagement prototype one working screen at a time, like Growth;
each screen brings its navigation item, and no item comes before its screen. The architecture is
`docs/architecture/engagement.md`; the operator guide is `docs/admin/engagement.md`.

### Levels and XP

`EngagementLevelsPage` (`/admin/engagement/levels`, `trophy`), drawn in Admin v2 from the start: what each fact is
worth in XP and the site's levels, the rows `engagement_xp_rules`, `engagement_xp_groups` and the site's
`engagement_ladder_steps` hold, in one draft over four tabs, saved together from the top bar through
`SaveEngagementXpSettingsAction`.

- **Header band:** “Levels and XP” and “XP measures taking part and only grows. It comes from games, duels and actions
  on the site, and sets the site level.”, with Members with XP and Median level (“Level 4”, or a dash while nobody has
  XP) as its figures — both over the members with more than 0 XP, read with the Members column in one grouped count
  (`EngagementLevelMembersQuery`) once a request.
- **Tabs (NAV-03):** Actions on the site, Games, Duels and Site levels — links, so a tab has an address (`?tab=games`),
  switched in place; what is typed on one tab stays in the draft while another is open.
- **Save from the top bar (NAV-02):** “n unsaved changes” in the due colour, Discard and Save, enabled only while the
  draft differs from the server's `saved` copy. Save validates every tab — whole numbers in range (XP to 10,000, a
  daily limit to 1,000, the daily cap to 100,000, the replay share to 100), names of 1 to 40 characters once trimmed,
  each level between its neighbours, said on the threshold that moved (“Enter more than 300”, “Enter less than
  1,500”) — and a refused value shows its error on its tab, with a warning notice above the tabs naming the tabs that
  hold one. Only the values changed are written, so one another administrator saved meanwhile keeps theirs. Saved:
  “XP rules saved. They apply from now on; XP already given stays.” Saving never counts XP again. Refused, a danger
  toast: “You can no longer manage Engagement.”, or why the levels as another administrator left them do not climb.
- **Actions on the site (TBL-01):** the rules of the `actions` group in the signals' order — Action (the signal's name
  and what one fact is), XP and Daily limit, each a number stepper (FRM-05) labelled for assistive technology alone;
  the limit's unit follows it, “a day” or “No limit” at 0, and a rule given once says “Once · In an account's life”.
  The footer: a change applies from now on, a limit counts in the member's own day and 0 is none.
- **Games:** an info notice (FBK-02) that a game turns a play into one score, 0 to 100% of the best possible, and is
  paid on it; then two flush cards side by side, one above the other where both do not fit, of settings rows
  (FRM-06, the stepper on the right, under the text on a phone): XP in a game — Finished the game, Full score,
  Perfect game, Beat your own best — and Replays and the daily cap — Replaying a version already finished (% of the
  XP) and Daily cap from games and duels (“No cap” at 0).
- **Duels:** an info notice that every win gives the same until duels keep a rating for each player, and that duel XP
  shares the games' cap; a flush card of settings rows, Duel won and Duel lost, every round played.
- **Site levels (TBL-01):** Level, Name (FRM-02, English, 40 characters), From (a number stepper; level 1 says “0 XP ·
  Every member” and is never edited), Members and Share. The footer: names are the English reference, other
  languages in Translation Center's Levels section, and a member's level is looked at again when they next
  get XP, a level once reached staying. Every table's grid scrolls inside its card where it is narrower; the page never does.
- **Access:** an active administrator's (`manage-engagement`): the navigation item, the page on every request, and
  the action, which asks again on the administrator's locked row.

### Signals

`EngagementSignalsPage` (`/admin/engagement/signals`, `radio`), drawn in Admin v2 from the start: everything
Engagement can count, read from code (`App\Enums\EngagementSignal`, `EngagementSignalsReference`), nothing asked of
the database and nothing to edit.

- **Header band:** “Signals” and “Everything Engagement can count. Signals come from code: a new kind of action needs
  a developer once, then works in every rule built from it.”, with Recorded and Not recorded yet as its figures.
- **Notice (FBK-02, info):** that nothing records a fact yet, and that a signal says Not recorded yet until its action
  is connected.
- **Toolbar (TBL-02):** the search over the name, the key and the meaning (FRM-01, “Search signal name, key or
  meaning”); Group (FRM-10, All groups and each group); the count of signals shown. Both run in the browser over the
  rows on the page and are kept in the address (`?q=`, `?group=`) with replaceState; a group the page does not offer
  is read as all of them.
- **Table (TBL-01):** Signal — its name, and its key in mono, breaking after a dot or an underscore; One fact is;
  Group; Counted as; Filters; Guests (Yes or a dash); Status (STS-01: Recorded success, Not recorded yet neutral,
  Arrives with friend duels and Not planned · no referrals outline). In the enum's order; the grid scrolls inside its
  card below 1440. Empty: “No signal matches these filters” with Clear filters. The footer says what Guests means.
- **Access:** an active administrator's (`manage-engagement`): the navigation item and the page.

`EngagementMedalsPage` (`/admin/engagement/medals`, `award`), drawn in Admin v2 from the start: every medal, a few
dozen at most, so the tabs, search and filter run in the browser.

- **Top bar:** Create medal (a draft, opened at once).
- **Header band:** “Medals” and “A medal remembers what a member did. Changing a threshold later never takes back a
  medal already given.”, with Active and Drafts as its figures.
- **Tabs (NAV-03, toggles):** All · Active · Draft · Archived, each with its count.
- **Toolbar (TBL-02):** the search over the name and the key (“Search medal name or key”); Collection (FRM-10, All
  collections and each); Collections (BTN secondary sm, opens the collections drawer); the count of medals shown. All three kept in the address (`?status=`, `?q=`, `?collection=`)
  with replaceState.
- **Table (TBL-01):** Medal — its name, a link to its page, and its key in mono; Collection; Given (Once, 5 tiers,
  Each week or Each month); Condition — its first row in words, a medal in tiers' thresholds under it, and “Waits for
  a signal not recorded yet” in the warning tone where it does; Members have it, with the share of members; Status
  (STS-01: Active success, Draft neutral, Archived outline). By collection, then as made; the grid scrolls inside
  its card below 960. Empty: “No medal matches these filters” with Clear filters.

- **Collections drawer (OVL-02, wide):** a row a collection in order — FRM-01 name, saved on leaving it, its key in
  mono, Up, Down and Delete (icon buttons; Delete off while a medal is in it), and under them how many medals are in
  it and each medal earned by awards from it with how many it asks for, in the warning tone where that is not the
  number of medals in it, and each medal whose exclusion counts them;
  then New collection with Add collection. Closing draws the list again where anything changed.

`EngagementMedalPage` (`/admin/engagement/medals/{key}`), one medal, the Medals item active in the navigation and
the breadcrumb:

- **Top bar:** the unsaved state, Discard and Save (`save-engagement-medal`).
- **Header band:** the name and its status badge, the description; Have it now (Have a tier of it, for tiers) and
  Of members.
- **Tabs (NAV-03, links):** General · Condition (Condition and tiers for a medal in tiers) · Artwork · Preview, kept
  in `?tab=`.
- **General:** two cards side by side — Medal (FRM-01 Name, 40; FRM-04 Key, locked with “Fixed: members have it”
  once given; textarea Description, 160; Collection; its footer the translations status line, as Project settings
  has it, with Translate → and Update →, or that a draft's texts are translated once it is switched on) and How it
  is given (FRM-09 Once · Tiers · Again, with Each
  week / Each month FRM-08 for Again, read-only once given; XP for earning it as a settings row, not for tiers;
  FRM-06 Hidden until earned; Can be earned FRM-08 Always / Only in a period with the two days) — and Status
  (FRM-08 Draft · Active · Archived, with what switching it on or archiving it does).
- **Condition:** Given by hand only (FRM-06, not for tiers), the condition editor; for tiers, a table of Bronze to
  Diamond — FRM-05 threshold and XP, members now — with what reaching a tier at once does in its footer.
- **Artwork:** a slot a picture — the medal's, or Bronze to Diamond — each the picture at 88 or the placeholder (a
  medal on a ribbon in the tier's metal), its name or “Placeholder”, Upload or Replace (BTN secondary sm over a
  hidden file input, stored on choosing) and Remove (icon button); then Sizes on the site: 96 Showcase, 48
  Notification, 20 Next to a nickname.
- **Preview:** a bar a tier (or Would have it), members and their share, with what switching it on does.
- **Access:** an active administrator's (`manage-engagement`).

`EngagementQuestsPage` (`/admin/engagement/quests`, `list-checks`): the quests by kind.

- **Top bar:** Create quest — a draft of the kind shown, opened.
- **Header band:** “Quests” with Completed, 7 days and Members who played from a quest, 7 days.
- **Tabs:** Daily · Weekly · Seasonal · Personal, each with its count.
- **Table (TBL-01):** Quest (opens it), Tasks, Reward, When — Offered to for personal quests — Completed, 7 days,
  Status.

`EngagementQuestPage` (`/admin/engagement/quests/{key}`): one quest, one draft saved from the top bar
(`save-engagement-quest`).

- **Header band:** the name with its status badge, its kind and reward; Offered to (personal), Completed, Completed,
  7 days.
- **Cards:** Quest — Name, Status (Draft · Active · Archived), the translations footer; When it is offered — Kind,
  then the weekdays as pill toggles, the season's From and To, or Offered to everyone; Offered to (the condition
  editor) for a personal quest not for everyone; Tasks (the condition editor in its tasks mode: every row required,
  no Exclude, the period the kind sets hidden); Reward — a row a reward: its kind, its value, remove; Add reward.
- **Offered already:** an info notice with Duplicate; the kind, schedule, audience, tasks and reward read as text.

`EngagementChallengesPage` (`/admin/engagement/challenges`, `flag`): every challenge.

- **Top bar:** Create challenge — a draft, opened.
- **Header band:** “Challenges” with Running now and Prizes waiting for a check.
- **Table (TBL-01):** Challenge (opens it), When (its dates and the days each member has), Prize (how many and what),
  Joined (of its seats, with a prize), Done, Prizes out, Status (Draft · Scheduled · Live · Paused · Closed ·
  Finished).

`EngagementChallengePage` (`/admin/engagement/challenges/{key}`): one challenge, one draft saved from the top bar
(`save-engagement-challenge`).

- **Header band:** the name with its stage badge, its reward and prize; Joined, Did it, Prizes waiting once members
  were shown it.
- **Report** once members were shown it: a detail list — shown, kept out, joined (seats taken), doing it, did it, out
  of time, prizes waiting · given · refused, did it once the prizes ran out, the share who did it of those whose time
  is up — the overbooking that share leaves room for, and, with a control group, the share of each group who did its
  tasks in its days.
- **Cards:** Challenge — Name, Description, Status (Draft · Live · Paused · Finished), the translations footer; When
  and for whom — Opens, Closes, Days each member has, For (Every member · New members · Members away, with Away at
  least), Countries of sign-up; Tasks (the condition editor in its tasks mode, every row counted in the member's days
  in the challenge, the period hidden); Reward — as a quest's; Prize — A prize, What it is, Prizes, Overbooking with
  the seats it leaves; Control group — Kept out; Rules.
- **Shown already:** an info notice with Duplicate; who it is for, its days, tasks, reward, control group, opening and
  prize read as text or locked, and its rules once a member joined.

`EngagementBoardsPage` (`/admin/engagement/boards`, `trophy`): every leaderboard.

- **Top bar:** Create leaderboard — a draft, opened.
- **Header band:** “Leaderboards” with Active.
- **Table (TBL-01):** Board (opens it; its game and countries under it), Ranks by, Period, Players (the running
  period's), Awards, Status.

`EngagementBoardPage` (`/admin/engagement/boards/{key}`): one board, one draft saved from the top bar
(`save-engagement-board`).

- **Header band:** the name with its status badge, what it ranks by and its period, a link to its page on the site
  while active; Playing now, Periods closed.
- **Cards:** Leaderboard — Name, Status, the translations footer; What it ranks — Game, Ranks by (segmented), Least
  rounds for accuracy, Period, a season's From and To, Countries; Awards at close — a row an award: places 1 to N and
  the medal, remove; Add award.
- **Tables (TBL-01):** Standings — Place, Member, Score; Closed periods — Period, Winner, Score, Members.
- **Switched on:** an info notice with Duplicate; what it ranks is read-only.

`EngagementOverviewPage` (`/admin/engagement`, `gauge`): Engagement at a glance.

- **Header band:** “Engagement” with Members with XP, Quests running, Leaderboards running, Showing a title, Money
  prizes (Off).
- **Cards side by side:** Needs attention (flush) — a row a link: its icon, what waits, a chevron; Medals earned, last
  7 days — a bar a medal, most first.
- **Table (TBL-01):** Quests running — Quest, Kind, Completed, 7 days.

`EngagementTitlesPage` (`/admin/engagement/titles`, `crown`): every title.

- **Top bar:** Create title — a draft, opened.
- **Header band:** “Titles” with Titles and Members showing a title.
- **Table (TBL-01):** Title (opens it; who holds a holder title under it), Unlocked by, Kind, Holders, Showing it,
  Status.

`EngagementTitlePage` (`/admin/engagement/titles/{key}`): one title, one draft saved from the top bar
(`save-engagement-title`). Cards: Title — Name (24), Status, the translations footer; Unlocked by — A medal · A level
· A place on a leaderboard (segmented), then the medal and its tier, the level, or the board and the place; Kind —
Kept once unlocked · Held by one at a time. Switched on: an info notice, what unlocks it read-only.

`TranslationGlossaryPage` (`/admin/translation-glossary`, `book-a`): the terms machine translations give a set form.

- **Header band:** “Glossary” with Terms, For every language and Languages with their own.
- **Add a term / Change a term (card):** Language (every language first, then each installed one), English term,
  Required form, Note; Add term, or Save term and Cancel while changing one.
- **Terms (TBL-01):** English term (opens it in the card), Language, Required form, Note, and Change and Remove;
  filtered by language.
- **Access:** an administrator who manages project settings (`manage-project-settings`).

**Translation Center, creative names:** a medal's, a level's or a collection's name comes from AI translate in three
versions; the first fills the field and the rest sit under it as Versions — pill buttons, the one in the field
pressed — and one click puts another in the field as the AI suggestion.

`EngagementStreaksPage` (`/admin/engagement/streaks`, `flame`): the streaks' rules, one draft saved from the top bar
(`save-engagement-streaks`).

- **Header band:** “Streaks” with On a streak now, Longest current and Freezes used, 7 days.
- **Cards side by side (flush):** An active day — an FRM-06 switch row an act; Freezes — Free each week and Most a
  member holds as FRM-05 settings rows, One more for every week in a row a switch row; Reminder — the switch and At
  (18:00 to 21:00, the member's own time), off while the reminder is.
- **Milestones (TBL-01):** Days, Medal (a link to its page), XP, Members have it, Status — the Loyalty medals whose
  condition counts the streak.
- **Access:** an active administrator's (`manage-engagement`).

**Condition editor** (`EngagementConditionEditor`, a Livewire component bound to its screen's condition with
`wire:model`, taking it as it holds one on every request, and following the screen's tiers; the screen saves it):

- **Summary:** the condition in words on the sunken surface (“Earned for: …”), or “Not complete yet.” with what is
  wrong where a row or the whole is.
- **Match:** FRM-08 compact, All conditions / Any condition, where there are two rows or more of what must be true.
- **Rows:** a numbered card each (“Not” for a row of what must not be true, edged in the danger tone): the signal
  (grouped by part of the site, a signal not recorded yet marked so), how it is counted, the comparison and FRM-05
  threshold (a share in %, “at least once” for whether there is one, “each tier’s threshold” for a medal in tiers),
  the period, and Remove — off for the last row of what must be true. The row tiers climb is never counted as
  whether there is one. Under them the period's days (FRM-05) or
  dates, the least number of answers for a share, In one play for a game's signals, the details as chips with a
  remove button and a “+ Detail” choice of the signal's own, the signal's meaning, and the row's problem in the
  danger tone.
- **Add:** Add condition and Exclude members who… (BTN ghost sm), off at 10 rows.
- **Preview:** “Matches about N members now · x% of M · each member’s days read as UTC days”
  (`EngagementConditionPreviewQuery`, held a minute), none for a medal in tiers; and how the first row's values
  spread, a bar a step among the members who have any.
- **Access:** an active administrator's (`manage-engagement`).

## Moderation

### Posts

Posts (`ListPosts`) is drawn entirely in Admin v2: the moderation queue and every other post, a tab at a time,
searched, narrowed and read 25 at a time on the server (`ModerationPostsQuery`). The resource keeps the route, the
navigation item — with the pending count, warning — the policy and global search, whose results open the post
in the list by its id.

- **Header band:** “Posts wait here before publishing while their author isn’t trusted or hasn’t confirmed their
  email. Everyone else publishes at once.” Stats: Waiting, Oldest waiting (“3 h 12 min”) and Reported. The top
  bar says when the list was read and has Refresh, which reads it again with skeleton rows meanwhile (TBL-06).
- **Tabs (NAV-03):** All · Pending · Published · Hidden · Reported (reported, or flagged for review after their
  reports were dismissed) · Deleted by author, each with its count; links with an address (`?status=hidden`).
  Pending opens first and reads oldest first; every other tab newest first.
- **Toolbar (TBL-02):** the search over the title, the author's username and the post's id (“#4821”); Category
  and Sort (Oldest first · Newest first · Most reported) as filter dropdowns (FRM-10); the category as a removable
  chip; “n posts”, or “n posts match” while filtered.
- **Table (TBL-01):** the selection box (FRM-07); the thumbnail — the smallest variant — which opens the original;
  the title, a link to the public post while it is published, over “#id · category”; the author with whether they
  publish at once (Trusted, Not trusted, Email not confirmed) and how many posts they have, a link to their user
  page for whoever may manage them; the status (STS-01) with its note — Restorable, the rejection reason,
  Retained for audit, Retained internally; the reports (STS-02); when it came in, and “Waiting 3 h 12 min” on a
  pending post, in the due colour after two hours.
- **Row actions (TBL-04):** Approve and Reject on a pending post, Hide on a published one, Restore on a hidden
  one; a finalized removal shows “Final” and nothing else. The menu: Open public post, Open original image, View
  author, and for an administrator Finalize removal — on a hidden post (“Irreversible”), unavailable on a
  published one (“Hide the post first”).
- **Approve** publishes at once, with no confirmation and no Undo: approving notifies the author and the
  author's followers. **Restore** is immediate, with Undo, which hides the post again.
- **Confirmations (OVL-01):** Reject is light — an optional reason; Hide is firm — a required reason, for one post
  or for every published one selected, with Undo after it; Finalize removal is irreversible — the danger callout,
  what happens, a required internal reason and the acknowledgement checkbox, with the danger confirm. Reasons are
  up to 500 characters, at least 3 when given; the chips are the reasons visitors report with (Spam, Offensive,
  Fake, Copyright, Wrong category). The confirm button waits for what is required, and each dialog says it is
  recorded in the moderation log.
- **Bulk bar (TBL-03):** “n selected”, Approve selected (n) and Hide selected (n) with the posts each applies to,
  and how many selected posts neither applies to.
- **Image viewer:** the original over a darker scrim, with its size in pixels, type, file size and disk, and Open
  original; Escape, the scrim and Close dismiss it.
- **A post that changed meanwhile** — moderated by someone else since the list was drawn — is not acted on; the
  toast says so, and the list shows it as it is now. A post the list does not hold is never acted on.
- **Access:** posts are moderated by moderators and administrators; finalizing is an administrator's. Every change
  goes through its moderation action, which checks the moderator, locks the post and writes the moderation log.

### Comments

Comments (`ListComments`) is drawn entirely in Admin v2: every comment, a tab at a time, searched and read 25 at a
time on the server (`ModerationCommentsQuery`), newest first. The resource keeps the route, the navigation item —
with the reported comments still visible, warning — the policy and global search, whose results open the comment
in the list by its id.

- **Header band:** “Comments publish immediately. Moderation happens after the fact, mostly from reports.” Stats:
  Reported and Hidden.
- **Tabs (NAV-03):** All · Visible · Hidden (a finalized removal included) · Author deleted · Reported (reported
  and not removed for good), each with its count and an address of its own.
- **Toolbar (TBL-02):** the search over the text, the author's username, the post's title and the comment's id
  (“#90412”); “n comments”, or “n comments match”.
- **Table (TBL-01):** the text in two lines — a link to it under the public post while it is visible there — over
  its id and, once its author deleted it or its removal is final, “Read-only” (“· kept for audit” for the author's
  deletion); the author, a link to their user page for whoever may manage them; the post's title and id; the
  reports (STS-02); the state (STS-01) — Visible, Hidden by moderation (“Restorable”), Deleted by author, Removal
  finalized (“Retained internally”); when it was written.
- **Row actions (TBL-04):** Hide on a visible comment, Restore on a hidden one; a finalized removal shows “Final”.
  The menu: Open in thread, View author, Open post in moderation — the post in the Posts list — and for an
  administrator Finalize removal, on a hidden comment, its author's deleted one included (“Irreversible”), and
  unavailable on a visible one (“Hide the comment first”).
- **Hide** is a warning confirmation with an optional reason — the chips are the reasons visitors report a
  comment with — and Undo after it; **Restore** is immediate, with Undo; **Finalize removal** is the irreversible
  confirmation Posts has. Each says it is recorded in the moderation log.
- **A comment that changed meanwhile** is not acted on, and the toast says so: hiding one already hidden would
  otherwise toast a hide, and an Undo, that were someone else's.
- **Access:** comments are moderated by moderators and administrators; finalizing is an administrator's. Nothing
  here deletes a comment: that is its author's alone.

### Reports

Reports (`ListReports`) is drawn entirely in Admin v2: each report points to one post, comment or person, and the
screen reads them a tab at a time on the server (`ModerationReportsQuery`), beside the open report's chain. The
resource keeps the route, the navigation item — with the open reports, warning — and the policy.

- **Header band:** “Each report points to one post, comment or person, and its author. Acting on the content and
  closing the report are separate steps.” Stats: Open, Targets (what the open reports point to) and Oldest open.
  The top bar shows the keys: J for the next report, K for the previous, from anywhere but a field or a dialog.
- **Tabs (NAV-03):** Open (oldest first) · Resolved · Ignored · All (newest first), each with its count and an
  address of its own.
- **Toolbar (TBL-02):** the search over the reported content, the reporter, the reason, the reporter's message and
  the report's id; Type (All, Posts, Comments, People) as a filter dropdown (FRM-10); “n reports”.
- **Docked or over the list:** where the main column leaves 1048 for the list, the open report's chain docks
  beside it as the 448 panel, sticky as the page scrolls, and the list condenses to Target · Reason · reporter ·
  Status · Created; no report opens by itself, so the page opens on the full list. Otherwise the list keeps Type ·
  Target · Reason · Reporter · Status · Created · Actions (Resolve and Ignore on an open report, Open details),
  scrolling inside its card, and the chain floats over it on the right, 472 wide with its card's shadow. A report's
  target opens its chain; the report is in the address (`?report=2284`).
- **Report chain (DOM-02):** the report — “Reported as spam”, who reported it, their message, and “3 open reports
  point to this post. Each one is closed separately.”; the target — its text, what it is, its state, Open target
  while visitors can see it and Hide target while it can be hidden, and the info notice that a hidden target's
  report stays open; the author — or the person reported — with their status, whether they are trusted, their
  posts and the reports on their content, View user and Ban author (unavailable, with the reason: already
  banned, account deleted, administrators only). The panel's head has Previous, Next and Close.
- **Closing:** the footer takes an optional resolution note, stored with the report; Resolve and Ignore close that
  report only, toast with Undo — which opens it again — and open the next open report. A closed report says who
  closed it, when and with which note, and offers Reopen (`ReopenReportAction`).
- **Hide target** is a warning confirmation — a required reason for a post, an optional one for a comment, the
  report's own reason filled in; **Ban author** is a danger confirmation with what a ban does and an optional
  reason. Both leave the report open, and say so in their toast.
- **Something that changed meanwhile** — a report someone else closed, a target already hidden — is not acted on;
  the toast says so.
- **Access:** reports are processed by moderators and administrators; banning is an administrator's. Every change
  goes through its action.

### Users

Users (`ListUsers`) is drawn entirely in Admin v2, with a person edited in the drawer over the list
(`UserEditor`) in the style of a persona's; a person's old address (`EditUser`) leads there. The list reads
every member with an account a tab at a time on the server (`ModerationUsersQuery`) — personas are not members, and
no tab, count, header figure or the dashboard's Suspicious users counts them; status changes only through the
moderation actions, which go through their actions and log themselves. The resource keeps the routes, the
navigation item, who may edit whom (`UserPolicy::manage`) and global search, whose results open the person's
editor — or the list on them where they are not the viewer's to edit.

- **List header band:** “Status changes only through moderation actions. Trust decides whether a person’s posts
  skip review.” Stats: Total, Restricted (limited, banned, shadowbanned) and Staff.
- **Tabs (NAV-03):** All · Active · Limited · Banned · Shadowbanned · Deleted · Trusted (active and at the trusted
  level), newest accounts first, then Personas with how many there are — for an active administrator
  (`manage-personas`) only — leading to [Personas](#personas), whose page shows the same tabs (`UsersAreaTabs`).
- **Toolbar (TBL-02):** the search over the username, the name and the email address; Role as a filter dropdown —
  every role but Persona;
  the Role and Suspicious chips — Suspicious, as the dashboard's Suspicious users opens the list
  (`?suspicious=1`): shadowbanned, or with reported posts or comments.
- **Table (TBL-01):** the avatar, the username — which opens the person's editor for whoever may edit it — the name
  and when they joined, to the minute; the email address (“Removed on deletion” for a deleted account), with “Not
  confirmed” under an address nobody confirmed; Location — the flag, city and country the
  account was made from, and under it “Last visit: …” with its day when the latest visit started somewhere else; the
  role, staff as an outline badge; the status (STS-01); trust as a two-step bar and its word (Trusted, Not trusted); posts,
  post votes, answers (to the questions asked on posts, one for each question answered), comments, comment votes and
  reports filed; the reports on their posts and comments (STS-02, “Reports received”); Edit and the row menu. As the
  card narrows the less needed columns give way — reports filed, role, comment votes, trust, post votes, comments,
  answers, posts, then Location — before the card scrolls sideways.
- **Row menu (TBL-04):** the person, their status and trust as its caption; Edit user, View posts (the Posts list
  on them), then Mark trusted, Restore access, Limit, Shadowban and Ban as their status allows — each unavailable
  one kept with why: “This is your account”, “Administrators can’t be sanctioned”, “Administrators only”, “Already
  trusted”, “Restore access first”.
- **Moderation (OVL-01):** Limit (warning), Shadowban and Ban (danger) say what they do as the lifecycle has it —
  no new posts, comments, votes, reports or follows, the content kept, never a locked account — with an optional
  reason; Mark trusted (light) has no reason to give. A sanction on an active person toasts with Undo, which
  restores access; Restore access is immediate and toasts with Undo, which applies the sanction again. The same
  actions and dialogs are in the person's editor, the dialogs over it; Undo is the list's, which shows the change
  in its row and in the drawer.
- **A person's editor (OVL-02, 680):** a row's Edit or username opens it, the address saying on whom
  (`?user=12`); titled with the username, the name and when they joined under it, then stats Posts, Post votes,
  Answers, Comments, Comment votes, Reports filed and Reports received — the votes they cast up and down, the
  questions asked on posts they answered, the reports filed by them and those on their content — on a phone three
  to a row: posts with their votes and answers, comments with their votes, then the reports.
- **The draft (NAV-02):** Profile — Name, Username (“Public as @name”), Email (a new address has to be confirmed
  again); Role & trust — Role as a segmented control (FRM-08) with what it allows, Trust as radio cards (FRM-09):
  Not trusted, Trusted; Password — a new one, shown or hidden, empty to keep the current one. The drawer's footer
  counts the unsaved changes, with Cancel and Save changes; a change of role is asked about first (warning). Saved
  through `UpdateUserAccountAction`, after which the drawer closes. A persona's account is drawn read-only, with
  Edit in Content Studio and Close.
- **Where they stand:** Status — the badge, since when and by whom (the decision that set it, with its reason),
  that status is changed only by a moderation action, and those actions; Account — sign-in methods, language,
  joined (to the minute), Signed up from and Last visit (when it started) — the flag, city and country, the IP
  address while Project settings keep them, “N other accounts from this IP” leading to the list searched for it, or
  “From the visits recorded” for an account made before places were kept — and Last seen, the email address confirmed and when — or not, and for an account the cleanup of
  unconfirmed accounts removes, when it does — posts by status; Moderation history (DOM-02) — the moderation of the person and of their posts and
  comments, newest first, then when the account was created.
- **Access:** moderators see the list; editing an account and every moderation action are an administrator's,
  never on their own account nor another administrator's, and never on a deleted one.

### Personas

The list (`ListPersonas`) is drawn in Admin v2 as the last tab of the Users area, with a persona — new or existing —
edited in the drawer over it (`PersonaEditor`), as the reference draws it; the old addresses of a new persona and of a
persona's editor (`CreatePersona`, `EditPersona`) lead there. `PersonaResource` is over `User`, narrowed to the Persona
role — a persona is a regular account, not a second kind of one — and keeps the routes, the navigation item (right
after Users, in Moderation) and the access check; global search stays with Users, whose result for a persona opens
its editor for an administrator. A persona is an account, the languages it writes in and its typing habits; it has no
character of its own to edit.

- **List header band:** “Accounts run by Content Studio, each writing in its own languages. They never sign in, are
  not counted as users, and their status changes only through moderation in Users.” Stats: Total, Languages covered
  (the languages some persona writes in) and Active today (posted, commented or voted since the day began — a
  persona never signs in, so a visit says nothing of it) — figures that can be counted now; none about plans or
  replies yet.
- **Tabs (NAV-03):** the Users area's — All · Active · Limited · Banned · Shadowbanned · Deleted · Trusted, each with
  the members' count and leading back to Users on that tab — then Personas, chosen, with how many there are
  (`UsersAreaTabs`), so the two read as one area.
- **Toolbar (TBL-02):** the search over the username and the names, and the language codes exactly (`ru` finds every
  persona that writes Russian, wherever it has it); Status (Active, Limited, Banned, Shadowbanned) and Language
  (“Language: ru”, each language some persona writes in, with how many do) as filter dropdowns with their chips, in
  the URL, a value the list does not offer dropped; 25 a page, newest first (`PersonasQuery`, a registered stable
  pagination boundary).
- **Table (TBL-01):** the avatar or initials, the display name — which opens the editor — and the username; the codes
  of its languages, its own first (their names as a tooltip); the status (STS-01); its posts, its comments and the
  votes it cast — on posts and comments, and its answers to the questions asked on posts; Last active, to the
  minute — the newest of its posts, comments, votes and answers — or “—”; Edit and the row menu — Edit persona,
  View public profile, and Moderate in Users (Limit, ban or restore access). Status is changed only there: Content
  Studio has no moderation of its own and no Deactivate.
- **Empty states (TBL-05):** “No personas yet” with Create persona; “No personas match” with Clear filters.
- **The editor (OVL-02, 680):** one drawer over the list for a new persona and for an existing one — opened by
  Create persona in the top bar or a row's Edit, the address saying which (`?persona=new`, `?persona=12`) — titled
  “New persona” or “Edit Night Owl”, “A regular account on the site, run by Content Studio”. Its footer counts the
  unsaved changes — a language added, taken off or put first included — with Cancel and Create persona or Save
  persona, and the browser asks before a page with unsaved changes is left. Profile — the photo (Upload photo, kept
  with the draft until Save), Display name (required), Username (made from the display name when left empty on
  create; the public profile address as its hint) and Public bio; Languages — Writes in, the chosen languages as
  removable chips (flag, name, code) in order, the first marked Primary and each other with Make primary, a counter
  (“2 / 5”), and a search over the site's languages offering the matching ones as chips to add (FRM-03's preset chips),
  a new persona starting with the site's default language; Habits — Emoji (FRM-08: None, Occasional, Frequent),
  Favourite emoji (FRM-02, up to six, a space between them), Casing (Normal, Lowercase, Caps), Typos (None, Some,
  Many), Temperament (Reserved, Mixed, Horny) and Activity (Regular, Occasional), each FRM-08 with what the choice
  means under it, all internal and never shown on the site; Account — its status with Moderate in Users, View public
  profile, and what it never does — sign in, receive mail, administer.
- **Saving:** through `CreatePersonaAction`, `UpdatePersonaAction` and `SetPersonaAvatarAction`, which check
  everything again whatever the page sent — a language the site has not installed, or something other than an emoji,
  refused by its field. Each error stays by its field; a draft drawn before somebody else's save is refused with a
  toast and a warning notice whose Reload draws the persona as it is; a persona deleted meanwhile can no longer be
  saved. Saved, the drawer closes on the list showing it; a new persona whose photo could not be kept opens again on
  itself for the photo to be chosen again.
- **Access:** an active administrator's (`manage-personas`): the navigation item, the Personas tab in Users, every
  page and every Livewire request ask, and so do the actions. A moderator sees neither the tab nor the page, and
  global search finds them no persona.

## System

### Media diagnostics

Media diagnostics (`MediaDiagnosticsPage`) is drawn entirely in Admin v2. Every figure comes from aggregate SQL or
the snapshot the last audit recorded — never a scan of the disks; the one exception is the asset inspector, which
checks the files of the one asset it shows. The page keeps its route, its navigation item and who may open it
(`view-media-diagnostics`, administrators).

- **Header band:** the title with the library's health (STS-01: Healthy, Degraded, Critical, Unknown before any
  audit), when the last audit completed and how many issues it found — or that a full audit is running — and the
  media disks.
- **Overview:** ten figures in one card — health with its critical and warning counts, assets, variants, tracked
  storage, missing masters (Critical), missing variants (Warning), active unreferenced, purgeable, physical orphan
  candidates and the yt-dlp sites. A figure that counts issues is a button that narrows the issues to it.
- **Processing:** the uploads on their way, five figures each for videos and GIFs and for photos — in progress, stuck
  (Warning), ready and failed in 24 h (Failed, unless every one broke the upload rules) and the usual time. Read again
  every half minute on its own, the page staying as it is. The failed figure leads to the list of them.
- **Audit issues (TBL-01, TBL-02):** the issues of the last completed audit, the most severe first, 25 a page
  (`MediaAuditIssuesQuery`, a registered stable pagination boundary), each kept in its address — searched by asset
  id or path, narrowed by Severity and Issue type as filter dropdowns with counts. A critical row has the faint
  danger ground. Each row offers only what can be done about it: Regenerate on a missing variant, Release on an
  active unreferenced asset, Purge on a purgeable one, and Inspect wherever there is an asset.
- **Last audit, Audit history, Failed videos and photos:** the last run whatever its status — started, completed,
  duration, status, assets, variants and issues; the five runs before, each with its tally; the uploads that failed,
  ten at a time, each with what it is for, where it was taken from, its reason, and Retry — or, in its place, why
  trying again is no use. Retry all from two that can be tried on.
- **Asset inspector (OVL-02):** what the issue means for the asset, its details — kind, what uses it, disk, path,
  size, dimensions, type, uploaded, lifecycle — and its files, the master and each variant, there or missing.
  Under the files, Force regenerate all variants for an asset still active; in the footer Copy path, then Release
  asset, Purge asset or Regenerate missing variants as the issue allows, or “No automatic fix” for a missing master.
  A confirmation asked for here replaces the drawer.
- **Confirmations (OVL-01):** Release (warning) and Force regenerate (warning) say what they do; Purge is
  irreversible — the danger callout, what it deletes and an acknowledgement. Each is checked again when confirmed:
  an asset something uses again is not released, and only an asset still purgeable is purged.
- **Top bar (NAV-02):** when the page was read, Refresh, and Run full audit, which dispatches an audit unless one
  is already running.

## Responsive rules

- Verified widths: 1440, 1280 and 1024; Translation AI, Posts, Comments, Reports, Users, Categories, Tags, Rating
  groups and Project settings also at 768 and 390; Personas and the persona editor, and Publications & plans with
  every step of the publication editor, also at 390; Engagement → Signals also at 768 and 390, and Levels and XP at
  390.
- At 1280 px and wider the sidebar is 300; below it collapses to the 68 rail.
- Tables keep every column and scroll horizontally inside their card — except Languages, whose rows tighten and then
  stack into labelled blocks (see Localization), so it never scrolls at all.
- A grid without a minimum width — Translation Center's rows — stacks its cells in their own order once its own
  width (a container query, not the window's) leaves them too narrow, rather than scrolling or reshuffling.
- Toolbars wrap; auto-fit grids reflow; drawers cap at `100vw`.
- Reports docks its 448 panel only when the main column leaves at least 1048 px for the table — from 1348 px with the
  full sidebar, from 1116 px with the rail — otherwise the panel floats over the list.

## Accessibility baseline

- Icon-only controls have an `aria-label` and a tooltip; decorative SVGs are `aria-hidden`.
- Every input has an associated `<label>`; hints and errors are tied with `aria-describedby`; errors set
  `aria-invalid`.
- Disabled controls are really `disabled`, not only greyed out. A disabled link renders as a disabled button.
- Buttons are `<button>`, links are `<a>`.
- Every focusable control shows a visible focus state.
- State is never encoded by colour alone: badges carry words, notices carry tone icons, missing locale chips carry
  “missing” for screen readers, errors carry an icon and text.
- No ARIA that promises behaviour the markup does not have: menus, comboboxes and tabs get their roles only
  together with their keyboard behaviour.

## Deviations from the reference

| Topic | Reference | Production | Why |
|---|---|---|---|
| Focus | fields darken their border to gray-300; buttons show none | fields: gray-500 border with a 3px halo; controls: 2px gray-500 outline offset 2 on `:focus-visible` | the reference focus is too faint to find with a keyboard |
| Text field size | FRM-02 spec table says 15px | 14px, as the reference's rendered TextField and every textarea | follows the rendered component |
| Ghost button | not a Button variant; drawn as a text action (ACT-03) | `variant="ghost"` of `x-admin.ui.button`, 8px radius | one component for all buttons |
| Status tabs | Sable Tabs use `role="tab"` without tab panels | links with `aria-current` or toggles with `aria-pressed` | they filter a list rather than switch panels |
| Tertiary text | gray-400 `#99A0AE` (2.63:1 on white) | `--rg-admin-text-tertiary` `#68707D` (5.00:1 on white, 4.67:1 on the app ground) | WCAG AA for normal text; see below |
| Dark mode | not defined | the admin is light only; the kit draws its own light canvas | no reference to follow |
| Row menus | live in the prototype; an unavailable item is greyed | built with Categories and Tags (`x-admin.ui.row-menu`); an unavailable item stays focusable, `aria-disabled` | a menu's items are reached with the arrow keys, and the reason an item is unavailable has to be heard |
| Disable language confirmation | *firm*: a required reason | a warning confirmation with no reason field | nothing stores a reason for a language change; asking for one and discarding it would be for show |
| Confirmation footnote | “Recorded in the … log as …” | none on Languages | no log records a language change |
| Languages status notes | “Disabled 21 Sep”, “Never enabled” | “Offered to visitors” / “Not offered to visitors” | no date of a language change is stored |
| Languages top bar and drawer actions | “Open Translation Center”, Translate per item, “Show all in Translation Center”, “Translate all missing” | Translate per item and Translate all missing; no “Open Translation Center” in the top bar and no “Show all” | the navigation already opens Translation Center, and Translate all missing is the drawer's one way into it |
| Translation Center AI | Generate missing and Save all generated in the top bar, AI translate and Regenerate in each row, the AI suggestion state, “What AI translate sends” in the context drawer, sparkles on the unsaved strip | the same controls, with Generate missing and Save all generated in the header band after the figures, one at a time — Save all generated replaces Generate missing while suggestions wait for review — and sparkles on the strip while an AI suggestion is unsaved (the info icon otherwise) | the actions belong to the target language the header band chooses, and the top bar holds no screen's actions; generating again while suggestions wait would pay for them twice |
| Translation Center Generate missing | Generate missing starts at once | it asks first (OVL-01), saying it covers every missing item whatever the filters show, runs in the background, and saves nothing | one press starts paid work for a whole language, and the filters on screen could suggest it covers less |
| Translation Center AI button | AI translate shown on every row, labelled Regenerate once a suggestion exists | AI translate on a Missing row, Suggest alternative on a Saved row, Regenerate on an AI suggestion; none on a typed draft | the label says what the suggestion will do to the row, and a suggestion never overwrites text somebody typed |
| Translation Center while generating | the target field is replaced by a box: spinner and “Generating a suggestion from context…” | the field stays where it is, read-only, its cell `aria-busy`; the spinner and the same words take the note's place under it — “Generating in background…” for a row waiting for Generate missing | a field that disappears takes focus and the suggestion being regenerated with it |
| Translation Center figures | the result count reads “… on this page” and the footer “1–N of M missing items” | the toolbar counts “N of M items”; the footer keeps only the note about interface strings | every unit of the language is on the page; there is no pagination |
| Translation Center title | none: the header band holds the combobox and the figures | the same, with the page's `h1` visually hidden | the screen still needs a heading for assistive technology and for focus to return to |
| DOM-01 placement | the state badge and note above the target field | under the field, after the counter and before the actions; a note too long for the line wraps under the badge | the target field starts level with the English text it translates, and a long note never pushes the actions aside |
| Languages table on narrow widths | the card scrolls the grid horizontally | tightened columns down to 876, then one labelled block per language | the screen never scrolls sideways; the locale code moves beside the names, so no column is lost |
| Translation Center and Languages search | a plain search field | a clearable one, with × while it holds text | a query is cleared in one press |
| Toast Undo | Undo restores silently | Undo restores and says so (“Dogs is active again”) | the change is a write like any other, and is confirmed like one |
| Category and tag slugs | `/c/dogs`, `/t/zoomies`, and a `pawrank.com/c/` prefix in the slug field | the slug as stored, no prefix; the warning names feed links filtered by it | categories and tags are feed filters (`/?category[]=dogs`, `/?tag=zoomies`); there are no `/c/` or `/t/` pages |
| Categories and Tags translations note | “Translations are edited in Translation Center. Changing the English name doesn’t change them.” beside Translate | Translate alone | Translation Center is already the single editor of translations, and the cutover put no note where the language tabs were |
| Categories and Tags locale chips | every language the prototype knows | the languages the project offers besides English; for categories, missing counted over active ones | visitors meet the offered languages, and Translation Center lists only what visitors can see |
| Merge into… | merges a tag into another, and a tag in use offers “Merge into another tag” | unavailable (“Not available yet”); a tag in use is a blocked dialog | merging tags needs a domain action of its own, to be designed once every section is on v2 (migration plan) |
| Categories and Tags delete footnote | “Recorded in the audit log as …” | none | no log records a category or tag deletion |
| Delete from the drawer | the dialog opens over the drawer | the dialog replaces the drawer | Categories and Tags: the drawer's one destructive action replaces it; an editor's drawer keeps its confirmations over it |
| Translate on Categories and Tags | opens Translation Center on the section | opens it on the record, in the first offered language it is missing from | the record is what was asked about |
| Rating group slots | 6 slots in the list, 8 in the editor | one past the widest range in the list, alike for every row; 15 in the editor | a group's range goes up to 10 active options, and every row's slots line up |
| Rating group and option limits | description counted to 120, option label to 20, ranges 1–8 | description to 1,000, label to 120, ranges 2 to 15 | the limits the content had before the redesign, which its translations are held to |
| Rating group Delete | a group without votes can be deleted | unavailable: “Groups are kept · deactivate instead” | a group is never deleted; deactivating keeps its votes and its place in results |
| Rating group and option hints | “Shown as the question above the options on post pages”, “Tooltip on the vote button. Also given to AI translation as context.” | “What the group asks voters about.”, “What a vote for this option means.” | descriptions are not shown on post pages; the hint says what they are |
| Group card translations note | “English reference text. Translations are managed in Translation Center.” | “English reference text.” | as on Categories and Tags: Translation Center is already the one editor of translations |
| Group key on create | a read-only key | made from the label until typed (FRM-04), fixed once saved | a new group needs a key, and nobody should have to type one |
| Active options check outside the range | a danger strip | a warning notice | FBK-02 keeps danger for irreversible dialogs |
| Option range for inactive groups | blocked only while the group is active | refused for every group | the option actions hold every group's active options within the 2 to 15 a group takes |
| New option | inactive by default | active while the group has room for one more | an option is usually made to be voted for; at the maximum it is inactive and says why |
| Archive Undo | Undo restores an archived option | no Undo: the archive is confirmed, and Unarchive is in the row menu | archiving asks first, so it is not a reversible action that toasts with Undo |
| Translate on Rating groups | opens Translation Center on the section | on the group's first missing label or description | the record is what was asked about |
| Create group | the new group's page saves in place | Create group opens the group's editor, where its options are made | options belong to a group that exists |
| Static page content | a rich text editor (headings, bold, italic, lists) | a plain textarea: “Plain text. Line breaks are kept.” | the public pages show the content as plain text with its line breaks; markup typed here would be shown as typed |
| Static page “last edited” | “last edited 12 Sep 2026 by Daria Kovaleva” | the page's path only | nothing records who changed a static page, or when |
| Unconfigured sign-in provider | turning it on is refused in a dialog: the server has no key | it can be on; its row says Not configured with the keys it needs, and its buttons stay hidden until they are set | switching a provider on is the project's decision, and setting the keys is the server's; either can come first |
| Setting text limits and counters | site name 40, tagline 60, description 200, each field counted | the limits the translations of each text are held to; a counter on the multi-line fields, `maxlength` on single-line ones | one limit for a text and its translations; a single-line field stops at its limit as it is typed |
| Installation preset | “Preset” over the name; compared with every setting | “Installation preset”; the site's identity is not compared | the preset is applied once at installation, and the site's name and copy are the project's own |
| Posts author trust | New, Regular or Trusted | Trusted, Not trusted or Email not confirmed | the application knows trust as a threshold, and a post waits when its author is below it or has not confirmed their email |
| Posts header text | “Posts from new and regular users wait here before publishing. Trusted users skip the queue.” | “Posts wait here before publishing while their author isn’t trusted or hasn’t confirmed their email. Everyone else publishes at once.” | it states the rule the application applies |
| Post ids | “P-48213” | “#48213”, and the search finds “#48213” or “48213” | the id as stored |
| Restore window | “Restorable until 16 Oct”, 14 days after hiding | “Restorable”, until the removal is finalized | nothing closes the window but finalizing |
| Approve Undo | Undo after approving, alone or selected | none | approving notifies the author and the author's followers; Hide takes a post back down |
| Reject and Hide reasons | “Shared with the author”; the author is notified of a rejection | “Stored in the moderation log.” | neither is sent to the author |
| Moderation reason chips | Not a pet, Spam or advertising, Animal sale, Graphic content, Duplicate, Low quality | Spam, Offensive, Fake, Copyright, Wrong category | the reasons visitors report with, for a project about anything |
| Finalize removal | on hidden, rejected and author-deleted posts | on hidden posts only, by an administrator | FinalizePostRemovalAction finalizes a hidden post only |
| View author | opens Users filtered to the author | opens the author's user page, for whoever may manage them | the person is what was asked about |
| Original image | a placeholder lightbox | the original, with its size, type, file size and disk | the file is there to show |
| Posts empty queue | “New submissions appear here automatically.” | “New submissions appear here when you refresh.” | the list is read on load and on Refresh |
| Posts grid | `44px 56px minmax(200px,1fr) 160px 140px 80px 120px 192px`, 992 | Author 176 and Created 136, 1024 | the trust words and “Waiting 3 h 12 min” fit without wrapping |
| Comment ids | “C-90412”, the post's “P-48166” | “#90412”, the post's “#48166” | the ids as stored, as Posts shows them |
| Comment restore window | “Restorable until 17 Oct” | “Restorable”, until the removal is finalized | as for posts |
| Comment Hide reasons | Spam or advertising, Harassment, Off-topic, Misinformation | Spam, Offensive, Fake, Copyright | the reasons visitors report a comment with |
| Finalize a comment | on hidden and on any author-deleted comment | on a hidden comment, its author's deleted one included | FinalizeCommentRemovalAction finalizes a hidden comment only |
| Comments grid | `minmax(240px,1fr) 150px 180px 80px 150px 104px 140px`, 1044 | State 170 and Created 120, 1080 | “Hidden by moderation” and the time fit without wrapping |
| Report ids | “R-2284”, the target's “P-48090” | “Report #2284”, the target's “#48090” (“@name” for a person) | the ids as stored, as the other lists show them |
| Report targets | posts and comments | posts, comments and people, with Type: People | a person can be reported, and their report reads as their chain |
| Report order | oldest first in every tab | Open oldest first; Resolved, Ignored and All newest first | the queue waits oldest first, and a closed report is looked up by when it came in |
| The first report's chain open on arrival | nothing open until a report is chosen (a click, J or K, or `?report=`); closing one still opens the next open one | no admin row or panel opens by itself, the owner's decision |
| Hide target reasons | “Shared with the author.”; pet-specific chips | “Stored in the moderation log.”; the reasons visitors report with | a hide's reason is not sent to the author |
| Ban reasons | Repeated spam, Harassment, Animal sale, Ban evasion | Repeated spam, Harassment, Scam, Ban evasion | for a project about anything |
| What a ban does | “Signs them out everywhere and blocks sign-in.” | “They can still sign in, browse and manage their account.”, and no new posts, comments, votes, reports or follows | a ban stops participation and never locks anyone out of their account (docs/architecture/user-lifecycle.md) |
| Reports empty queue | “New reports appear here as they arrive.” | “New reports appear here when you open the page again.” | the list is read on load |
| Trust levels | New, Regular and Trusted, with upload caps | Not trusted and Trusted | trust is one threshold: at or above it a person's posts publish at once, once their email is confirmed; nothing caps uploads |
| What Limit and Shadowban do | Limit: posts reviewed, uploads capped; Shadowban: activity visible only to them, not notified | both stop new posts, comments, votes, reports and follows, and keep the content visible | the lifecycle as it is (docs/architecture/user-lifecycle.md): no viewer-dependent visibility exists |
| Sanctioning staff | “Change the role to User first” | moderators can be sanctioned; administrators can’t, and nobody their own account | UserPolicy as it is |
| Mark trusted Undo | Undo after marking someone trusted | none | nothing takes trust back but an edit of the person |
| Sanction Undo | Undo after any sanction | Undo from an active account only | restoring access returns someone to Active, not to the sanction they had before |
| Last active | “Last active Today 08:15” | not shown | nothing records when someone was last active |
| New password | at least 10 characters; signs other sessions out | the application's password rule; other sessions stay | the rule people's own passwords follow, and saving does not end sessions |
| Person's editor | User edit, a page of its own with Cancel and Save changes in the top bar | a 680 drawer over the list, Cancel and Save changes in its footer | edited the way a persona is, over the list it is opened from |
| Users grid | `minmax(200px,1fr) 220px 110px 140px 120px 70px 80px 110px`, 1050 | Trust 150, 1080 | “Not trusted” beside its bar fits without wrapping |
| Next scheduled audit | “Next scheduled audit Tomorrow 04:00” in the header band | not shown | no audit is scheduled; one runs from the top bar or `media:audit` |
| Asset ids | “A-208113” | “#208113”, and the search finds “#208113” or “208113” | the id as stored, as the other lists show theirs |
| Issue type names | Missing master, Missing variant, Unreferenced asset, Purgeable asset, Physical orphan | Missing master file, Missing variant file, Active unreferenced asset, Purgeable asset, Physical orphan candidate, Failed generation job | the issue types the audit records |
| Asset preview | a 168 high preview at the top of the inspector | none | the inspector checks files, it does not render them |
| Force regenerate | not in the reference | in the inspector, under the files of an asset still active, after a warning confirmation | the page has always offered replacing an asset's variants from its master |
| Media diagnostics grid | `104px 160px 104px 104px 96px minmax(200px,1fr) 104px 210px`, 1100 | `96px 170px 88px 132px 80px minmax(160px,1fr) 120px 210px`, 1056 | the variant names as stored (`post_detail_1920`) and “Yesterday 23:39” fit, and the grid fits the card at 1440 |
| Overview figures | at least 180 wide | at least 160 wide | two figures a row on a phone instead of ten one under another |
| Purge confirmation | a typed asset id and an acknowledgement; “Recorded in the audit log as …” | the acknowledgement alone; no footnote | the acknowledgement is the irreversible level, as Finalize removal has it; no log records a purge |
| Release facts | “Checked just now: no post, avatar or static page uses this file.” | “Checked again when you confirm: an asset something uses now is left as it is.” | the references are checked on confirming, not on opening the dialog |
| Failed job attempts | “attempt 3 of 3” | not shown | the failed job record keeps no attempt count |
| Run full audit progress | a progress bar while the audit runs | “A full audit is running” in the header band; Refresh reads the outcome | the audit runs in the background and reports no progress |
| Translate on Project settings | opens Translation Center on the section | on the first missing text of the card or the page, in the first offered language it is missing from | the text is what was asked about |
| Global search | sidebar search over records, settings, pages, languages and media | the same field and results, over the records Filament's global search finds | see [Transitional omissions](#transitional-omissions) |
| Sidebar header | ~73 high, its hairline below the top bar's | 62, as tall as the top bar | the two hairlines run as one line |
| Workspace switcher | a switcher button with a chevron | a link to the site's home page, with an arrow after the name | there is only one workspace, and the site is what its admin goes to look at |
| Translation AI period and Refresh | “Updated”, the period and Refresh in the top bar | in the header band, under the model filter | they drive this page's own state, and the top bar holds no screen's controls |
| Translation AI model statuses | Default, Active and Retired models, from a fixed list | Current or Not current, from the models recorded and the one configured | the application knows which model is configured and which were used, not a lifecycle of models |
| Translation AI health | Configured (success, dot) before telemetry existed; Degraded in red | Configured is neutral; Degraded is warning, as STS-01 has it | a configured key is not proof that translation works |
| Translation AI recent calls | eight columns, a batch id under Generate missing, 20 a page, All / Failed | a Model column, no batch id, 25 a page, All / With issues | the call records its model and no batch; NAV-04's page size; a successful call with failed items has issues too |
| Translation AI failures | one count per error type | failed calls and failed items side by side, item-only types without a pattern | one timeout of ten items is one failed call and ten failed items, and a refused translation is not an outage |
| Translation AI systemic issue | a danger-tinted line in Failures and issues | the FBK-02 danger strip, outside a dialog | FBK-02 keeps danger for irreversible dialogs; the Translation AI reference draws an ongoing outage in it, and nothing else on the page is danger-toned |
| Translation AI chart | bars drawn by the screen | the same, as the screen's own element | the kit reference names no chart, so none is a kit component; Analytics' Overview draws its own bars the same way (`rg-admin-analytics__bars`): with the kit frozen as Admin UI Kit v1, a chart shared by both would be a reviewed design change of its own |
| Translation AI background generations and configuration | not in the prototype | a Background generations card and a folded Configuration and guardrails card | the technical monitoring the page is for, from the store and configuration that already exist |
| Publications & plans figures | Total publications, Drafts, Scheduled, Published | Total plans, Drafts, With image, With author | the figures a plan's own row counts; what ran is the Action queue's |
| Publications & plans columns and states | Date · launch, Comments; Scheduled, Publishing, Published, Plan running, Error; Open plan, Unschedule, View errors, View post | Image, Publication date and Last updated; the plan's own status — Draft, Approved, Running, Completed, Cancelled; Edit draft and Delete draft, or Open | how a plan runs is shown on its Publication step and in the Action queue; Unschedule is Stop remaining actions there, never back to a draft |
| Publication editor footer | Back, Step n of 4, Continue, and Review and confirm on the last step | Back, Step n of 3 — the Image and Post steps are one, Post — Continue, and Review and confirm, disabled while the approval preflight finds anything and held back with anything unsaved on the page, each said in the footer; Continue waits only for a photo or video on its way up | approval publishes the plan as it is saved, and only once nothing stops it; no step is locked by an incomplete draft |
| Image sources | Upload, From link and From social post, “up to 20 MB”, Re-run analysis | the prototype's three sources as one block — the drop zone and, after “or paste a link”, one field that tells a file from a post itself, no source switch — the limit `uploads.images.max_kilobytes` sets, a link imported once it is complete instead of Load image or Import image, and the sites the importer reads directly marked; Re-run analysis or Try again after the first analysis, which starts by itself | the upload limit is the site's; a social post's image is found by the site's own import (`ImportFromUrlAction`), which reads four sites directly and any other public page by its preview image |
| Post texts | Tone of new variants, 10 titles, 10 descriptions, Generate 10 more and a Generate of its own on each column, the first set written on entering the step; Final description up to 500 | the post’s language and author first, then the media with its analysis folded under it to one line, then the texts, on one step; one Generate post in place of the Context card, in the header of one Post text card — the media's request, which writes the analysis, ten titles and three descriptions together, then the thread for the first title — also once media is kept; the titles over Final title beside the descriptions over Final description; Write again of the options alone on the titles; No description first and in use by default; the newest batch shown, each earlier one kept on the server but no longer in view; Final description up to 2,000 | the owner's one button: a batch is one paid request with the photo, kept on the server so reopening the draft shows it again without another; the owner's order: what the post is written in, and by whom, before what is written from it, and the analysis is the model's context rather than the admin's; most posts have no description; a post's description takes 2,000 characters |
| Tones, the author's voice and the discussion's team | five tones, on the Post step only; suggestions with no author; Discussion settings with Top-level comments and personas picked at random or checked by hand | no tone and no author's voice anywhere; Discussion settings with Total comments and a Mood (Random, Admiring, Horny, Playful, Mixed), the personas picked by the code by the post's language | the texts are written as the site's regulars write, on the shape of real samples; who writes which comment, and how it is typed, is the code's |
| Post author picker | Editorial accounts, Users and Personas, Pick random | living personas, searched on the server | a plan's author is a persona and nothing else |
| Votes tab and Discussion | post votes, voters, timing; Comment votes and Comment voters cards, Comment votes and Voters tabs, priorities Normal, High and Main with a total, a positive share and distribution modes, a reply to a reply | post votes, voters and timing on Post · Votes, saved as each setting moves, every active rating question on, each voter voting and answering in one visit, and every vote listed on its Timing tab with its moment changed in place; the Comment voters and Comment votes cards beside the Discussion settings, each comment of the tree with its up and down votes as set, "Not saved" while a change to them can't be saved, and See breakdown opening the comment's votes, priority, timing and voters beside the tree; the tree's Comments, Voters and Timing tabs, Timing listing every comment, reply and vote in one list by its time, each moment changed in place, a comment moved taking its votes along; the comment votes said in the Generate strip, with "Not saved" while a change can't be; priorities Low, Normal and High, Total up and Total down always what the comments' votes add up to, a total changed giving or taking only the difference by priority, one timing after each comment or one of a comment's own; the votes made and saved at once, as the post's are, and the step left with a change that can't be saved only after asking, what keeps it listed; a reply answers a comment on the post; Generate writes from saved texts only | a vote is one Persona's on one target, so up and down are set as counts of Personas and saved exactly as shown; a discussion has two levels |
| Publication step | overdue actions with Run overdue now, Spread from now and Skip overdue, an action plan, and a note that real timestamps are never backdated | the mode, the date, what is overdue said as a count with no choice, Ready to approve?, the final card and the action plan — a preview of what approval writes, then the plan's own actions as they run | every action whose moment has passed runs as soon as the plan is approved, keeping its planned date — the post, its comments and votes take the plan's dates as their own (H1); spreading or skipping them would contradict that, and the note would not be true |
| Action queue | demo states Pending, Running, Done, Error, Cancelled; Cancel and Retry; Open post on site | the business queue's own states — Pending, Dispatched, Running, Done, Held, Failed, Cancelled — with Retry, Resume, Cancel asked first, Details in place, Pending, Running, Held and Errors counted, and the executor's switch, asked first | the states are the queue's own, a held action needs Resume, and the executor stays off until an administrator switches it on |
| Sample library | none: the prototype has no such screen | built from the contract's own parts — the header band, a card of imports, then the search and filters in a bar of their own over a card of statistics and the TBL-01 list, OVL-02 drawers to add and review samples, OVL-01 to save or discard | Content Studio's generation needed a library of real writing before a delivery drew one; nothing on it is new except its arrangement |
| Publication date field | a calendar stepping a month at a time, any date | the same, with its title opening the months of a year, and only the dates a post's timestamps hold, 1970 to 2038 | a past date is as much an editorial choice as a future one, and decades away is too many months to step through |
| Persona editor fields | City, Country, Active from and until, Generate avatar, Use initials and Try it with Another reply | none of them | geography and an hourly schedule are not part of a persona; generated avatars and sample replies wait for AI, and no button is drawn that does nothing |
| Personas figures and columns | Inactive, Replies a day, Replies · 7 days; Plans, 7 days and Now a day columns | Total, Languages covered and Active today; languages, posts, comments, votes and last active in the row; no plan or reply columns | nothing records plans or replies yet, and no figure is drawn that cannot be counted |
| Personas status | Active or Inactive, with Deactivate and Activate in the row | the account's lifecycle status, changed in Users | a persona's standing is its account's status alone, and there is no inactive account |
| Personas engagement and limit | segmented control and stepper editable in each row, and in the editor | none: a persona is an account, its languages and its typing habits | replies of a persona's own were never built, and a setting that starts nothing is not drawn |
| Persona character | Short description, Character, Speech style, Topics and Never writes about in the editor and the row | none: languages and habits instead | written characters were overacted and the comments read fake; a persona writes as a forum regular in its own languages |
| Personas place | Content Studio › Personas | Moderation, right after Users, and the last tab of the Users area | a persona is an account; it is kept with the accounts, apart from the members it is never counted with |
| Games library | a Site filter; Duplicate in the row menu; the status changed from the row's badge | no Site filter; Versions in the row menu instead of Duplicate; the status changed in the editor only | one deployment is one brand; duplicating a game needs a domain action of its own; the library is for finding a game, its editor for running it |
| Games General | a new game made from it; a Site and a Language select; a mechanic picker over five mechanics; “Round 1 of 5” in the example; the site, round, experience and translation counts under the title | no new game; no Site or Language; the mechanic named in the Example round's badge and sentence; “Round 1”; the mechanic, address and internal name under the title | one deployment is one brand and English is the source text; only Versus is built, and a picker with one choice offers nothing; the example's count would not be the game's; the counts are on the tabs |
| Game editor Save | “Save draft” beside the tabs, status changed in one click | Save, Discard and the unsaved count in the top bar; every status move asked first | the editor shell every Admin v2 editor uses; a status move changes what visitors see |
| Crowd rounds | one vote is enough, and the reveal says how players picked | at least 10 votes each, and a gap between the shares only where the content set asks for one (both per content set); the reveal shows each post's share of upvotes on the site | a round needs a crowd that has decided; the site's votes are not the players' picks |
| Result profiles | ranges in points, profiles of the game | ranges in matches, the points beside them; profiles of each content set | a range in matches cannot hold a score no player can reach, and a set's rounds decide its results |
| Versions | Delete version | Retire and Restore | attempts and results keep their version |
| Traffic periods | Hide a period, and a data badge, on the game's Traffic tab | neither there: each period is Current or Ended with Results, which opens it in Growth → Experiments; its data badge is on the game's Analytics periods and in Experiments, and Delete period there only hides it from Experiments | the game's tabs are the record of what visitors were given; comparing them is Experiments' |
| Game analytics | a Source filter for the page, Activated in 7 days, PostHog links, figures for “playing now” and “better than X%” | Group, the period, Versions, Device and Country (or a country group), each figure against the window before; breakdowns by version, flow, content set, device, country or country group; a paid source chosen only on Versions on paid traffic; no Activated, no links out; the funnel in people, a replay no second start, with Sign-up begun before New account, by how it began | only what playing and the recorded visits record is shown, and nothing estimated; activation is read in Experiments and Analytics; a step of a funnel is a share of the one before only when both count the same thing |
| Growth text sizes | raw sizes in Traffic sources, Experiments and Analytics (10.5, 12, 12.5 and 13px) | the FND-02 scale through the `--rg-admin-text-*` tokens by role — 14 cells and names, 13 notes, 11 uppercase headers and tile labels, 15 card titles, 20 figures; where the prototype's size for a role differs from the other pages', the other pages' | the admin reads as one product, and the raw sizes read smaller than every other page |
| Game flow | Preview as Anonymous, Email known or Logged in, without a theme; the flow's revisions (r1, r2) and a Result card over the tab | Preview as Anonymous or Logged in, with Theme (Dark, Light); no revisions; results edited in Content | a visitor is either logged in, their email known, or anonymous until they sign in; a version keeps its own copy of the flow, and a set's results are saved with its rounds |
| Game result screens | “Your result” over Result Preview and beside Full Result; the result's address on the card; Show agreement on the content set and on Full Result, with the agreement line under the card; the profile's description under the card | no “Your result”; no agreement; the description large above the card, on the result and on the page a share opens; the card names the player by their @username once they have an account, as the reference does, and the site by its domain otherwise, never the result's address; with Show partial score off, Result Preview's teaser on one line in the headline's place | the card's score already says how many picks matched, and the result opens with the profile's own words; an address cut short on a card is no use to anyone, and the share carries the link |
| Game result sign-up | Full Result's sign-up for anonymous visitors: an email field with Continue with email, Google and Apple, Log in; sharing only after signing up; the Registration step a button and a log-in link | Google / Facebook (those switched on) first, then the email, or Log in; then a name and one password with Show, sent as its own confirmation — the site's real registration, coming back to the game; Apple left out; sign-up above sharing, sharing still there; the same sign-up on the Registration step, under its title, with its own button and log-in link | the site registers with a name, an email and a confirmed password, and the screen is for getting the visitor an account quickly: one field first, two after, never four at once; the site has no Apple sign-in; hiding sharing would cost the shares of everyone who doesn't sign up |
| Game preview | a Player switch between game concepts; Desktop · in site; an Email known visitor; Picks and Score under Journey; each language's completeness beside it | the one player; Mobile and Desktop, the game alone; Anonymous and Logged in; Journey and the result jump; the languages by name | only the Versus player is built, and the game page never sits inside the site's shell; a visitor is either logged in or anonymous; the frame's own page shows the picks |
| Content rounds and live preview | Results as a tab of its own; Delete round asked first | Results beside Rounds in Content; Delete takes the round out of the draft at once | a set's rounds and results are one draft, saved together; Discard brings a deleted round back until Save |
| Content set menu | a set a live version uses can't be archived until that version is retired | a set any version used can be archived; the versions keep their own copy | archiving only keeps a set out of new versions, and a published version never reads its set again |

### Tertiary text contrast

The reference draws tertiary text — meta lines, hints, overlines, table headers, placeholders and the icons
beside them — in gray-400 `#99A0AE`. That is 2.63:1 on white and 2.45:1 on the `#F6F7FB` app ground, below
WCAG AA's 4.5:1 for normal text.

Production deliberately draws it in `#68707D` instead: `--rg-admin-text-tertiary` is `#68707D`, which reaches
5.00:1 on white and 4.67:1 on the app ground. It stays visibly lighter than secondary text (`#525866`, 7.13:1),
so the three-step hierarchy of strong, secondary and tertiary text is kept.

The reference palette is unchanged: `--rg-admin-gray-400` is still `#99A0AE` and is used where contrast rules
for text do not apply (the edited-field border, icons on the ink toast). Accessibility takes precedence over an
exact reproduction of the reference for functional text. A test checks both contrast ratios and the palette
value.

## Reference ID registry

The Dev UI kit reference names 42 elements. IDs never change and are never reused. The production kit at
`/admin/dev/ui-kit` shows the elements built so far under the same IDs; nothing is shown under an ID that is not
built.

| Group | IDs | In the production kit |
|---|---|---|
| Foundations | FND-01 Colour tokens · FND-02 Typography · FND-03 Spacing, radii, elevation · FND-04 Icons | all |
| Actions | ACT-01 Button · ACT-02 Icon button · ACT-03 Links and text actions | all |
| Status | STS-01 Status badge · STS-02 Counters · STS-03 Progress bar · STS-04 Active range slots · STS-05 Locale chips | all |
| Forms | FRM-01 Search field · FRM-02 Text field · FRM-03 Textarea with counter · FRM-04 Locked identifier · FRM-05 Number stepper · FRM-06 Toggle switch · FRM-07 Checkbox · FRM-08 Segmented control · FRM-09 Radio cards · FRM-10 Filter dropdown and chips · FRM-11 Searchable combobox | all |
| Navigation | NAV-01 Sidebar · NAV-02 Top bar and breadcrumb · NAV-03 Status tabs · NAV-04 Pagination | all; NAV-01 and NAV-02 also run as the production shell; NAV-04 as a live, reusable component |
| Layout | LAY-01 Page header · LAY-02 Card and sections · LAY-03 Detail rows and section labels | all |
| Tables | TBL-01 Table row · TBL-02 Table toolbar · TBL-03 Bulk action bar · TBL-04 Row actions and menu · TBL-05 Empty states · TBL-06 Loading skeleton | all; TBL-03 and TBL-04 as live, reusable components |
| Overlays & feedback | OVL-01 Confirmation dialog · OVL-02 Drawer · FBK-01 Toast · FBK-02 Inline notice | all; OVL-01, OVL-02 and FBK-01 as live, reusable components |
| Admin-specific | DOM-01 Translation field states · DOM-02 Report chain | all; DOM-02 as a live, reusable component (`x-admin.ui.timeline-item`) |

The [migration plan](migration-plan.md) says when the remaining elements are built.
