@props(['asks' => false])

{{--
    The layer under the confirmation dialog (OVL-01) and the drawer (OVL-02):
    what both do the same way, so neither is used on its own. The Posts screen
    draws its image viewer on it too.

    It is open for as long as it is rendered. dismiss() — Escape, the scrim,
    the close button, a Cancel — hides it at once and dispatches `dismiss` for
    the screen to forget it; hide() hides it without a word, for an action that
    replaces it with something else. With `asks`, dismiss() hides nothing and
    only dispatches: the screen closes it, or asks first when something in it
    would be lost. The focus trap on the panel inside is
    bound to `closing`, so it lets go the moment the layer hides.

    The layer itself keeps the page behind it from scrolling
    (x-admin-scroll-lock, resources/js/admin/scroll-lock.js), from the
    moment it is drawn until it hides or leaves the page, whichever way it
    leaves; the page stays still while any overlay holds the lock, whichever
    of them goes first. The trap inside is never given noscroll, whose lock
    two overlays removed by one answer can leave on for good.

    The trap returns focus to whatever opened the overlay. When that control
    has left the page by then — its row filtered away by the change it
    confirmed — focus goes to the page's heading rather than nowhere.

    What it does is the admin script's (rgAdminOverlay,
    resources/js/admin/overlay.js): the layer passes it whether it asks.
--}}
<div
    {{ $attributes->class(['rg-admin']) }}
    x-data="rgAdminOverlay({ asks: @js((bool) $asks) })"
    x-show="! closing"
    x-admin-scroll-lock="! closing"
    x-on:keydown.escape.prevent.stop="dismiss()"
>
    {{ $slot }}
</div>
