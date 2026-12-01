{{--
    A Sites & zones row's share of visits with any sign of a bot, and under it
    how many visits ($counted: "36 visits", or the bare count where the column
    is narrow). Where any visit was flagged, a card names the signs: each with
    how many visits carried it and a bar of its part of the flagged visits, a
    visit with more than one counted under each.

    The card is open while a mouse points at the figure or at the card itself
    (a moment's grace on leaving either, to cross the gap between them), or
    while the figure has the focus: a tab, a click or a tap gives it the
    focus. Escape, wherever the focus is, a tap elsewhere or the figure
    moving takes it away. It is teleported to the body and fixed to the
    window, so neither the list's sideways scroll nor a blocked row's fading
    reaches it. It is placed under the figure, or over it where there is no
    room under — on the roomier side where neither has room — and kept
    between the admin's sticky bars (`data-admin-ceiling`,
    `data-admin-floor`), its right edge on the figure's.

    The open card alone listens for scrolling, in any scrolling box, and
    closes once the figure has moved, as the row menu does; a cell the list
    drops lets go of its listeners. A screen reader reads the card as the
    figure's description.
--}}
@php
    $counted ??= true;
    $flagRate = $f->flaggedRate();
    $flags = $f->flags();
    $part = fn (int $count): int => max(2, min(100, (int) round($count * 100 / max(1, $f->flagged))));
@endphp
<span
    @class(['rg-admin-traffic__fig', 'rg-admin-traffic__flagged' => $flags !== []])
    role="gridcell"
    data-testid="traffic-site-flagged"
    @if ($flags !== [])
        tabindex="0"
        x-data="{
            id: null,
            hovered: false,
            focused: false,
            leaving: null,
            at: null,
            // Declared here, so Alpine keeps it on this cell rather than on the page's component, every cell's in turn.
            onMove: null,
            get open() {
                return this.hovered || this.focused
            },
            init() {
                this.id = this.$id('flag-tip')
                this.onMove = () => this.anchor() !== this.at && this.dismiss()
                this.$watch('open', (open) => open ? this.listen() : this.unlisten())
            },
            destroy() {
                this.unlisten()
                clearTimeout(this.leaving)
            },
            point() {
                clearTimeout(this.leaving)
                this.hovered = true
            },
            unpoint() {
                clearTimeout(this.leaving)
                this.leaving = setTimeout(() => this.hovered = false, 150)
            },
            anchor() {
                const box = this.$el.getBoundingClientRect()

                return `${Math.round(box.top)} ${Math.round(box.right)}`
            },
            listen() {
                this.at = this.anchor()
                window.addEventListener('scroll', this.onMove, true)
                window.addEventListener('resize', this.onMove)
                this.$nextTick(() => this.place())
            },
            unlisten() {
                window.removeEventListener('scroll', this.onMove, true)
                window.removeEventListener('resize', this.onMove)
            },
            dismiss() {
                clearTimeout(this.leaving)
                this.hovered = false
                this.focused && this.$el.blur()
            },
            place() {
                const tip = document.getElementById(this.id)
                const cell = this.$el.getBoundingClientRect()
                const ceiling = Math.max(0, ...[...document.querySelectorAll('[data-admin-ceiling]')].map((bar) => bar.getBoundingClientRect().bottom))
                const floor = Math.min(window.innerHeight, ...[...document.querySelectorAll('[data-admin-floor]')].map((bar) => bar.getBoundingClientRect().top))
                const height = tip.offsetHeight
                const under = floor - 8 - (cell.bottom + 6)
                const over = cell.top - 6 - (ceiling + 8)
                const below = height <= under || (height > over && under >= over)
                const top = below ? cell.bottom + 6 : cell.top - 6 - height

                tip.style.top = `${Math.round(Math.max(ceiling + 8, Math.min(top, floor - 8 - height)))}px`
                tip.style.left = `${Math.round(Math.min(window.innerWidth - tip.offsetWidth - 8, Math.max(8, cell.right - tip.offsetWidth)))}px`
            },
        }"
        x-id="['flag-tip']"
        x-bind:aria-describedby="id"
        x-on:pointerenter="$event.pointerType === 'mouse' && point()"
        x-on:pointerleave="$event.pointerType === 'mouse' && unpoint()"
        x-on:focus="focused = true"
        x-on:blur="focused = false"
        x-on:click="$el.focus()"
        x-on:keydown.escape.window="open && dismiss()"
    @endif
>
    <strong>{{ $flagRate === null ? '—' : number_format($flagRate * 100, 2).'%' }}</strong>@if ($f->flagged > 0)<small>{{ number_format($f->flagged) }}@if ($counted) {{ $f->flagged === 1 ? 'visit' : 'visits' }}@endif</small>@endif
    @if ($flags !== [])
        <template x-teleport="body">
            <span class="rg-admin-traffic__flag-tip" role="tooltip" x-bind:id="id" x-show="open" x-on:pointerenter="$event.pointerType === 'mouse' && point()" x-on:pointerleave="$event.pointerType === 'mouse' && unpoint()" data-testid="traffic-flag-tip">
                <span class="rg-admin-traffic__flag-tip-head">{{ number_format($f->flagged) }} of {{ number_format($f->visits) }} {{ $f->visits === 1 ? 'visit' : 'visits' }} with a sign of a bot</span>
                @foreach ($flags as $word => $count)
                    <span class="rg-admin-traffic__flag-tip-row">
                        <span class="rg-admin-traffic__flag-tip-word">{{ $word }}</span>
                        <span class="rg-admin-traffic__flag-tip-count">{{ number_format($count) }}</span>
                        <span class="rg-admin-traffic__flag-tip-bar" aria-hidden="true"><i style="width: {{ $part($count) }}%"></i></span>
                    </span>
                @endforeach
                @if (count($flags) > 1)
                    <span class="rg-admin-traffic__flag-tip-note">A visit with more than one sign counts under each.</span>
                @endif
            </span>
        </template>
    @endif
</span>
