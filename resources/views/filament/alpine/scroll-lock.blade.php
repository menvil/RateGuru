{{--
    Every admin page: the page behind an open dialog or drawer does not
    scroll, and scrolls again as soon as the last one over it has gone.

    x-admin.ui.overlay holds the lock with x-admin-scroll-lock="! closing",
    from the moment it is drawn until it hides or leaves the page, whichever
    way it leaves: dismissed, removed by the server's next answer, or taken
    away with the rest of the page. The page stays still while any overlay
    holds the lock, whichever of them goes first.

    The focus trap's own noscroll is not used for this. Each trap notes the
    document's overflow as it found it and puts that back when it lets go,
    so two open at once — a confirmation over a drawer, removed together by
    the answer to Save — let go in the order they were drawn: the drawer
    puts back the page's own overflow, then the confirmation the hidden one
    it found over the drawer, and the page never scrolls again until it is
    reloaded. Here the overlays holding the lock are counted instead, and
    the lock is a class on the document (.rg-admin-scroll-locked) that the
    admin theme turns into overflow: hidden. Nothing else that sets the
    document's overflow, such as a Filament modal, can lift it or be lifted
    by it.

    Run once: a page wire:navigate brings in keeps this script and its
    hooks rather than adding them again.
--}}
<script data-navigate-once>
    (() => {
        const root = document.documentElement
        const holders = new Set()

        const update = () => {
            // An overlay no longer on the page holds nothing, even one whose clean-up never ran.
            holders.forEach((holder) => holder.isConnected || holders.delete(holder))

            const locked = root.classList.contains('rg-admin-scroll-locked')

            if (holders.size > 0 && ! locked) {
                // The scrollbar's room is kept as padding, so the page does not shift sideways under the overlay.
                root.style.setProperty('--rg-admin-scrollbar-width', `${Math.max(0, window.innerWidth - root.clientWidth)}px`)
                root.classList.toggle('rg-admin-scroll-locked', true)
            } else if (holders.size === 0 && locked) {
                root.classList.toggle('rg-admin-scroll-locked', false)
                root.style.removeProperty('--rg-admin-scrollbar-width')
            }
        }

        const register = (Alpine) => {
            Alpine.directive('admin-scroll-lock', Alpine.skipDuringClone((el, { expression }, { effect, evaluateLater, cleanup }) => {
                const holds = evaluateLater(expression || 'true')

                effect(() => holds((value) => {
                    value ? holders.add(el) : holders.delete(el)
                    update()
                }))

                cleanup(() => {
                    holders.delete(el)
                    update()
                })
            }))
        }

        window.Alpine ? register(window.Alpine) : document.addEventListener('alpine:init', () => register(window.Alpine), { once: true })

        // A net for an overlay whose clean-up never ran: checked again once each answer from the server is drawn —
        // after Alpine's own clean-up of what it took away, which runs first — and once each page wire:navigate
        // brings in is in, which no morph reports.
        const watch = () => window.Livewire.hook('morphed', update)

        window.Livewire ? watch() : document.addEventListener('livewire:init', watch, { once: true })
        document.addEventListener('livewire:navigated', update)
    })()
</script>
