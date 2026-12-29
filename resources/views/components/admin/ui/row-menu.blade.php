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
--}}
<div
    {{ $attributes->class(['rg-admin-row-menu']) }}
    x-data="{
        expanded: false,
        items() {
            return [...this.$refs.menu.querySelectorAll('[role=menuitem]')]
        },
        show(last = false) {
            this.expanded = true
            // A scroll closes it only once its button has moved: the scroll that brought the
            // button into view is reported after it was pressed, and moves nothing.
            this.onScroll = () => this.position() !== this.anchor && this.close(false)
            this.onResize = () => this.close(false)
            window.addEventListener('scroll', this.onScroll, true)
            window.addEventListener('resize', this.onResize)

            // Shown, placed and focused at once, before anything is painted. Not x-show, which
            // shows on the next frame: the menu has to be on screen to be measured and focused.
            this.$refs.menu.hidden = false
            this.place()
            this.reach(this.items().at(last ? -1 : 0))
        },
        // Focus itself never scrolls: the menu is fixed, but the card that scrolls sideways is its
        // ancestor. Only the menu does, to an item out of its sight.
        reach(item) {
            if (! item) {
                return
            }

            item.focus({ preventScroll: true })
            const menu = this.$refs.menu
            const [box, frame] = [item.getBoundingClientRect(), menu.getBoundingClientRect()]

            if (item === this.items()[0]) {
                menu.scrollTop = 0
            } else if (box.top < frame.top) {
                menu.scrollTop -= Math.ceil(frame.top - box.top) + 6
            } else if (box.bottom > frame.bottom) {
                menu.scrollTop += Math.ceil(box.bottom - frame.bottom) + 6
            }
        },
        position() {
            const box = this.$refs.trigger.getBoundingClientRect()

            return `${Math.round(box.top)} ${Math.round(box.right)}`
        },
        place() {
            const box = this.$refs.trigger.getBoundingClientRect()
            const menu = this.$refs.menu
            const [under, over] = [window.innerHeight - 8 - box.bottom - 6, box.top - 6 - 8]
            menu.style.maxHeight = ''
            const height = menu.offsetHeight
            const below = height <= under || (height > over && under >= over)
            const room = Math.floor(below ? under : over)

            // Fits neither way: as high as there is room for on the roomier side, and scrolls.
            menu.style.maxHeight = height > room ? `${room}px` : ''
            menu.style.overflowY = height > room ? 'auto' : ''
            menu.style.top = below ? `${Math.round(box.bottom + 6)}px` : 'auto'
            menu.style.bottom = below ? 'auto' : `${Math.round(window.innerHeight - box.top + 6)}px`
            menu.style.right = `${Math.max(8, Math.min(Math.round(window.innerWidth - box.right), window.innerWidth - 8 - menu.offsetWidth))}px`
            this.anchor = this.position()
        },
        close(returnFocus) {
            if (! this.expanded) {
                return
            }

            this.expanded = false
            this.$refs.menu.hidden = true
            window.removeEventListener('scroll', this.onScroll, true)
            window.removeEventListener('resize', this.onResize)

            if (returnFocus) {
                this.$refs.trigger.focus()
            }
        },
        step(by) {
            const items = this.items()
            const at = items.indexOf(document.activeElement)

            this.reach(items[(at + by + items.length) % items.length])
        },
        chose(event) {
            const item = event.target.closest('[role=menuitem]')

            if (item && item.getAttribute('aria-disabled') !== 'true') {
                this.close(true)
            }
        },
        destroy() {
            this.close(false)
        },
    }"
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
