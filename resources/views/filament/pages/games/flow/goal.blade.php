{{--
    The flow's goal, over the canvas, as the reference draws it: the goal in
    force and Change, which opens every goal with whether this flow reaches
    it — or leaves the goal to the steps; what makes it count and on which
    step; and, when nothing in the flow can reach it, the step that would —
    or, when that step doesn't fit yet, what to change first. The goals of
    Analytics → Funnels are in the menu beside those the game counts itself,
    in groups; of one in force the card says what it asks for from the start
    of this game on.

    Change works from the keyboard as the kit's filter dropdown does: Enter,
    Space or Down opens the goals on the one in force, Up and Down, Home and
    End move through them, Enter or Space chooses and goes back to Change,
    Escape closes them back to Change, and Tab or a click outside closes them.
--}}
<section
    @class(['rg-admin-games__goal', 'rg-admin-games__goal--missing' => ! $goalCard['reachable']])
    data-testid="game-flow-goal"
    x-data="{
        open: false,
        upward: false,
        {{-- Under the trigger, or over it when the room under it is too short and the room over it longer; never taller than the room it opens into, scrolling inside instead, whatever it comes to hold while open. --}}
        place(trigger, panel) {
            const box = trigger.getBoundingClientRect()
            const ceiling = Math.max(0, ...[...document.querySelectorAll('[data-admin-ceiling]')].map((bar) => bar.getBoundingClientRect().bottom))
            const floor = Math.min(window.innerHeight, ...[...document.querySelectorAll('[data-admin-floor]')].map((bar) => bar.getBoundingClientRect().top))
            const below = floor - box.bottom - 16
            const above = box.top - ceiling - 16

            panel.style.maxHeight = ''
            {{-- Its own most height, where its stylesheet sets one. --}}
            const most = parseFloat(getComputedStyle(panel).maxHeight) || Infinity
            this.upward = panel.offsetHeight > below && above > below
            panel.style.maxHeight = `${Math.max(0, Math.min(most, this.upward ? above : below))}px`
        },
        options() {
            return [...this.$refs.menu.querySelectorAll('[role=option]')]
        },
        show() {
            this.open = true
            // Focused once it is drawn where it was placed: focused sooner, the window scrolls to where it is leaving.
            this.$nextTick(() => {
                this.place(this.$refs.trigger, this.$refs.menu)
                requestAnimationFrame(() => (this.options().find((option) => option.getAttribute('aria-selected') === 'true') ?? this.options()[0])?.focus())
            })
        },
        close(returnFocus) {
            if (! this.open) {
                return
            }

            this.open = false

            if (returnFocus) {
                this.$refs.trigger.focus()
            }
        },
        step(by) {
            const options = this.options()
            const at = options.indexOf(document.activeElement)

            options[(at + by + options.length) % options.length]?.focus()
        },
    }"
    x-on:click.outside="close(false)"
>
    <div class="rg-admin-games__goal-head">
        <span class="rg-admin-games__goal-sign" aria-hidden="true"><x-admin.ui.icon name="target" :size="16" /></span>
        <span class="rg-admin-games__goal-title">
            <span class="rg-admin-games__eyebrow">Goal of this flow</span>
            <span class="rg-admin-games__goal-name"><x-admin.ui.icon :name="$goalCard['goal']->icon()" :size="14" />{{ $goalCard['goal']->label() }}</span>
        </span>
        @unless ($flowArchived)
            <button type="button" class="rg-admin-button rg-admin-button--secondary rg-admin-button--sm" aria-haspopup="listbox" aria-expanded="false" aria-controls="rg-admin-games-goal-menu" x-ref="trigger" x-bind:aria-expanded="open ? 'true' : 'false'" x-on:click="open ? close(true) : show()" x-on:keydown.arrow-down.prevent="show()" data-testid="game-flow-goal-change">
                Change <x-admin.ui.icon name="chevron-down" :size="14" />
            </button>
            <div
                id="rg-admin-games-goal-menu"
                class="rg-admin-menu rg-admin-games__goal-menu"
                role="listbox"
                aria-label="Goal"
                x-ref="menu"
                x-cloak
                x-show="open"
                x-transition.opacity
                x-bind:class="{ 'rg-admin-games__goal-menu--up': upward }"
                x-on:keydown.arrow-down.prevent="step(1)"
                x-on:keydown.arrow-up.prevent="step(-1)"
                x-on:keydown.home.prevent="options()[0]?.focus()"
                x-on:keydown.end.prevent="options().at(-1)?.focus()"
                x-on:keydown.escape.prevent.stop="close(true)"
                x-on:keydown.tab="close(false)"
            >
                @foreach ($goalCard['groups'] as $group)
                    <div role="group" @if ($group['title'] !== null) aria-label="{{ $group['title'] }}" @endif>
                    @if ($group['title'] !== null)
                        <p class="rg-admin-games__goal-group" aria-hidden="true">{{ $group['title'] }}</p>
                    @endif
                    @foreach ($group['choices'] as $choice)
                    @php($picked = $choice['value'] === $goal)
                    <button type="button" role="option" tabindex="-1" @class(['rg-admin-games__goal-option', 'rg-admin-games__goal-option--on' => $picked]) aria-selected="{{ $picked ? 'true' : 'false' }}" wire:click="$set('goal', @js($choice['value']))" x-on:click="close(true)" data-testid="game-flow-goal-option-{{ $choice['value'] === '' ? 'steps' : $choice['value'] }}">
                        <x-admin.ui.icon :name="$choice['icon']" :size="14" class="rg-admin-games__goal-option-icon" />
                        <span class="rg-admin-games__goal-option-text">
                            <span class="rg-admin-games__goal-option-name">{{ $choice['label'] }}</span>
                            @if ($choice['short'] !== null)
                                <span class="rg-admin-games__goal-option-short">{{ $choice['short'] }}</span>
                            @endif
                            <span @class(['rg-admin-games__goal-option-state', 'rg-admin-games__goal-option-state--needs' => ! $choice['reachable']])>{{ $choice['status'] }}</span>
                        </span>
                        @if ($picked)
                            <x-admin.ui.icon name="check" :size="14" class="rg-admin-games__goal-option-check" />
                        @endif
                    </button>
                    @endforeach
                    </div>
                @endforeach
                <p class="rg-admin-games__goal-menu-foot">One goal per flow. A published version keeps its goal; a change here counts from the next version you publish.</p>
                <p class="rg-admin-games__goal-menu-foot">Your goals are made in Analytics → Funnels. Their prices and postbacks belong to Traffic sources and work without any game.</p>
            </div>
        @endunless
    </div>
    @if ($goalCard['gone'])
        <x-admin.ui.inline-notice tone="danger" data-testid="game-flow-goal-gone">The goal chosen here is no longer among the goals of Analytics → Funnels. Choose another.</x-admin.ui.inline-notice>
    @endif
    <p class="rg-admin-games__goal-counts">{{ $goalCard['goal']->counts() }}</p>
    @if ($goalSteps !== null && $goalSteps['steps'] !== [])
        <ol class="rg-admin-games__goal-steps" data-testid="game-flow-goal-steps">
            @foreach ($goalSteps['steps'] as $line)
                <li>{{ $line }}</li>
            @endforeach
        </ol>
        <p class="rg-admin-games__goal-counts">{{ $goalSteps['window'] }} of the start of this game. {{ $goalSteps['who'] === null ? '' : 'Only these visitors can reach it: '.$goalSteps['who'].'. ' }}A play begun on no recorded visit reaches nothing. <a class="rg-admin-link" href="{{ $goalSteps['href'] }}" target="_blank" rel="noopener">Open the goal</a></p>
    @endif
    @if ($goalCard['reachable'])
        <p class="rg-admin-games__goal-where" data-testid="game-flow-goal-where"><x-admin.ui.icon name="chart-no-axes-column" :size="12" />{{ $goalCard['where'] }} Game analytics, version comparison and postbacks use this goal.</p>
    @else
        <x-admin.ui.inline-notice tone="danger">
            {{ $goalCard['where'] }}
            @if ($goalCard['fixHint'] !== null && ! $flowArchived)
                <span data-testid="game-flow-goal-fix-hint">{{ $goalCard['fixHint'] }}</span>
            @endif
            @if ($goalCard['fix'] !== null && ! $flowArchived)
                <x-slot:actions>
                    <x-admin.ui.button size="sm" icon="plus" wire:click="addGoalStep" data-testid="game-flow-goal-fix">Add {{ $goalCard['fix']['label'] }}</x-admin.ui.button>
                </x-slot:actions>
            @endif
        </x-admin.ui.inline-notice>
    @endif
</section>
