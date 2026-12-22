# Mobile UX Guidelines

Patterns and conventions established during Phase 48 Mobile UX Pass.

## Overflow Prevention

### Root containers

Every page-level Livewire component should have `min-w-0` on its outermost div to prevent flex/grid overflow:

```blade
<div class="min-w-0" data-testid="...">
```

> **Warning:** Do not add `overflow-hidden` to a component's root element if it contains `position: sticky` children or absolutely-positioned dropdowns — `overflow: hidden` disables sticky positioning and clips dropdowns that extend beyond the container bounds. Use `min-w-0` alone for overflow containment.

### Flex children

Any flex child that contains text or nested flex elements must carry `min-w-0` to participate correctly in flex shrinking:

```html
<div class="flex min-w-0 items-center gap-4">
    <div class="min-w-0 flex-1">...</div>
</div>
```

### Dropdowns

Floating dropdowns must be constrained to the viewport:

```html
<div class="absolute right-0 w-72 max-w-[calc(100vw-2rem)] ...">
```

## Tap Targets

All interactive elements must meet a minimum tap target of **40px** in height:

- Use `h-10` (40px) for buttons and form controls
- Use `!min-h-[40px]` to override component defaults where needed
- Vote buttons in non-compact mode use `!min-h-[40px]`

## Text Wrapping

Long text inside constrained containers must use `break-words`:

```html
<p class="break-words leading-5 text-rg-text2">{{ $comment->body }}</p>
```

Long single-word content (names, URLs) should use `truncate` on its immediate container:

```html
<h1 class="truncate text-2xl font-semibold text-rg-text">{{ $name }}</h1>
```

## Responsive Text Display

For header controls with text labels, show abbreviated text on mobile and full text on larger screens:

```blade
<span class="sm:hidden">{{ strtoupper($code) }}</span>
<span class="hidden sm:inline">{{ $fullName }}</span>
```

The header's own row is fitted rather than switched at breakpoints, because its labels change length with the language and the project's settings. Its optional controls carry `data-header-fit` (the higher, the more important) and `resources/js/header-fit.js` shows them in that order for as long as they fit: nothing runs past the row's end, the brand's whole name is drawn (measured to the fraction of a pixel), and the desktop search keeps the width its `data-header-fit-search` names, 240px, to type in. For a guest that is the upload button, then the content mode switcher beside the brand, Sign up, the upload button's words, the language switcher, the theme switcher and the language's full name; for a signed-in reader, the content mode switcher, the upload button's words, the language switcher, the theme switcher and the language's full name — the theme switcher in the row, where a guest has it, not in the account menu. While the full name is put away, the language's code stands in for it (`data-header-fit-short` / `data-header-fit-long`). Log in, a signed-in reader's upload button, the bell and the account menu are always shown, and so are the content mode, language and theme switchers from `lg` (`data-header-fit-always`), where the drawer that also holds them is gone. The brand's full size comes before every optional control: the brand link is drawn at `data-header-fit-brand-size`, 22px, while the controls are put away, and only once they are all put away and its name is still cut does it step down a pixel at a time, no lower than `data-header-fit-brand-min-size`, 15px, to the largest size at which its whole name is drawn. A guest on the narrowest phones gets the menu, the brand, the search button and Log in, and the sign-in dialog and page lead on to sign-up; A signed-in reader's upload button, bell and account menu are always shown. On a phone the row's gaps and ends are tight (4px and 8px), the content mode switcher beside the brand is its mode's name and an arrow with no box, on the brand's baseline and the row's gap away from it, and an upload button whose words are put away is square like the icon buttons beside it (the fit marks a put-away control `data-header-fit-away`), so at 320px the brand stays whole in every installed language, for a guest and a signed-in reader alike; where the row has room — in Russian, from 393px — the content mode switcher sits beside it. The drawer's first row holds the brand, the content mode, language and theme switchers and the close button, each the close button's height and 8px apart (6px below 360px), so their 40px touch areas do not overlap: the brand is drawn at 22px wherever its whole name fits beside them and a pixel smaller at a time, no lower than 15px, where it does not; the drawer is 85% of the screen, 92% below 390px and the whole width below 360px, so the brand keeps 22px down to 360px. The theme switcher is one button, a sun or a moon for the theme in use, which its label names too: the page follows the device until it is pressed, and each press turns it the other way. The breakpoint classes on those controls and on the brand (17px, 22px from `sm`) lay the row out until the script has run, and without JavaScript. From `lg`, the brand's column is never narrower than the name: the search narrows first, and once it would go below its minimum the optional controls are put away.

## Drawer (Bottom Sheet)

The `<x-ui.drawer>` component renders as a bottom sheet on mobile and a side panel on desktop. This is controlled by Tailwind classes in `resources/views/components/ui/drawer.blade.php`:

```text
mobile:  inset-x-0 bottom-0 max-h-[90vh] w-full rounded-t-rgCard border-t
desktop: md:inset-y-0 md:bottom-auto md:h-dvh md:max-h-none
```

Do not override these classes; use the component as-is.

## Breakpoints

| Name | Width  | CSS prefix |
|------|--------|------------|
| sm   | 640px  | `sm:`      |
| md   | 768px  | `md:`      |
| lg   | 1024px | `lg:`      |

There is no `mobile:` Tailwind prefix. **375px is a testing viewport**, not a CSS breakpoint — use it for browser/screenshot tests but not in templates. Mobile-first means styles without a prefix apply at 375px (and wider).

Primary mobile target is **375px** (iPhone SE / older iPhones).

## Testing

- Use `tests/Browser/Support/MobileViewports.php` for viewport constants
- Feature tests assert `data-testid` and CSS class presence via Livewire::test()
- Browser tests use `->resize(...MobileViewports::SMALL_MOBILE)` and JS scrollWidth check
