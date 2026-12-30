@props([
    'id',
    'label' => 'More actions',
    // A menu of a toolbar rather than a row: its button says this, after the icon given.
    'text' => null,
    'icon' => null,
])

{{--
    TBL-04. A row's ellipsis menu: everything the row offers beyond its one or
    two inline actions. The trigger is a ghost sm icon button named by
    `label` (“More actions for Dogs”); the menu is 264 wide, right-aligned
    under it, and flips above it when the window has no room below.

    The default slot holds the items, x-admin.ui.menu-item, with a
    `.rg-admin-menu__separator` (role="separator") before destructive ones.
    An unavailable item stays in the menu with its reason as the hint. With
    `text` the trigger is a button that says it, for a toolbar's menu.

    A menu button: Enter, Space or Down opens it on the first item, Up on the
    last; Up, Down, Home and End move; Escape closes it back to the trigger.
    Choosing an item, Tab, a click outside, a scroll that moves its button or
    resizing the window closes it. The menu is fixed to the window rather than
    the row, so a table card that scrolls sideways never clips it, and never
    past the window's left edge. A page drawn anew while it is open leaves it
    open: its items are, not the menu.

    What it does is the admin script's (rgAdminRowMenu,
    resources/js/admin/row-menu.js).
--}}
<div
    {{ $attributes->class(['rg-admin-row-menu']) }}
    x-data="rgAdminRowMenu"
    x-on:click.outside="close(false)"
>
    <button
        type="button"
        id="{{ $id }}"
        class="{{ $text === null ? 'rg-admin-icon-button rg-admin-icon-button--ghost rg-admin-icon-button--sm' : 'rg-admin-button rg-admin-button--secondary rg-admin-button--md' }}"
        @if ($text === null)
            aria-label="{{ $label }}"
            title="{{ $label }}"
        @endif
        aria-haspopup="menu"
        aria-expanded="false"
        aria-controls="{{ $id }}-menu"
        x-ref="trigger"
        x-bind:aria-expanded="expanded ? 'true' : 'false'"
        x-on:click="expanded ? close(true) : show()"
        x-on:keydown.arrow-down.prevent="show()"
        x-on:keydown.arrow-up.prevent="show(true)"
    >
        @if ($text === null)
            <x-admin.ui.icon name="ellipsis" :size="16" />
        @else
            @if ($icon !== null)
                <x-admin.ui.icon :name="$icon" :size="16" />
            @endif
            {{ $text }}
            <x-admin.ui.icon name="chevron-down" :size="16" />
        @endif
    </button>

    <div
        id="{{ $id }}-menu"
        role="menu"
        aria-labelledby="{{ $id }}"
        class="rg-admin-menu rg-admin-row-menu__menu"
        x-ref="menu"
        wire:ignore.self
        hidden
        x-on:click="chose($event)"
        x-on:keydown.arrow-down.prevent="step(1)"
        x-on:keydown.arrow-up.prevent="step(-1)"
        x-on:keydown.home.prevent="reach(items()[0])"
        x-on:keydown.end.prevent="reach(items().at(-1))"
        x-on:keydown.escape.prevent.stop="close(true)"
        x-on:keydown.tab="close(false)"
    >
        {{ $slot }}
    </div>
</div>
