@php
    /*
     * Analytics → Funnels, the list (FunnelList): what a funnel is and how
     * the page's period applies, All or Goals, Start from a template and New
     * funnel; then a row for each funnel saved — its name, its steps in
     * words, whether they are in order, how long they may take, who enters,
     * how many entered and got to the end, the change — with its menu; the
     * site's own goals and the archived folded under them. A figure not read
     * yet is a skeleton in its place. The table scrolls sideways inside the
     * card where it is narrower.
     */
@endphp

<div class="rg-admin-funnels" x-init="restore($el)" data-testid="funnels">
    @unless ($reads)
        <x-admin.ui.inline-notice tone="info" data-testid="funnels-not-counted">
            The steps of the visits are being brought up to date, so nothing can be counted for now. Funnels can be built and saved all the same.
        </x-admin.ui.inline-notice>
    @endunless

    <x-admin.ui.card flush class="rg-admin-funnels__card">
        <div class="rg-admin-funnels__toolbar">
            <div class="rg-admin-funnels__about">
                <h2 class="rg-admin-card__title">Funnels and goals</h2>
                <p class="rg-admin-card__description">Each funnel follows the people who did its first step in the period through up to six steps the site already records, in a game or without one. A funnel marked “Use as a goal” is a goal: its last step is what counts. Device, source and campaign above don’t apply here: each funnel says itself who enters.</p>
            </div>
            <div class="rg-admin-funnels__tools">
                {{-- The page's own state, so the address names it: asked for by an event. --}}
                <div x-data="{ only: @js($goalsOnly ? 'goals' : 'all') }" x-init="$watch('only', (only) => $dispatch('list-funnels', { only }))">
                    <x-admin.ui.segmented label="What is listed" :options="['all' => 'All', 'goals' => 'Goals']" :value="$goalsOnly ? 'goals' : 'all'" x-model="only" id="rg-admin-funnels-only" data-testid="funnels-only" />
                </div>
                <x-admin.ui.row-menu id="rg-admin-funnel-templates" label="Start from a template" text="Start from a template" icon="files" data-testid="funnels-templates">
                    @foreach ($templates as $template)
                        <x-admin.ui.menu-item :icon="$template->isGoal() ? 'target' : 'filter'" :hint="$template->about()" x-on:click="$dispatch('build-funnel', { what: 'from-{{ $template->value }}' })">{{ $template->label() }}</x-admin.ui.menu-item>
                    @endforeach
                </x-admin.ui.row-menu>
                <x-admin.ui.button variant="primary" icon="plus" x-on:click="$dispatch('build-funnel', { what: 'new' })" data-testid="funnels-new">New funnel</x-admin.ui.button>
            </div>
        </div>

        <div class="rg-admin-table__scroll">
            <div class="rg-admin-table__grid rg-admin-funnels__table" role="table" aria-label="Funnels and goals">
                <div class="rg-admin-table__row rg-admin-table__row--head" role="row">
                    <div class="rg-admin-table__cell" role="columnheader">Funnel or goal</div>
                    <div class="rg-admin-table__cell" role="columnheader">Steps</div>
                    <div class="rg-admin-table__cell" role="columnheader">Order</div>
                    <div class="rg-admin-table__cell" role="columnheader">Time</div>
                    <div class="rg-admin-table__cell" role="columnheader">Who enters</div>
                    <div class="rg-admin-table__cell rg-admin-table__cell--numeric" role="columnheader">Entered</div>
                    <div class="rg-admin-table__cell rg-admin-table__cell--numeric" role="columnheader">Converted</div>
                    <div class="rg-admin-table__cell rg-admin-table__cell--numeric" role="columnheader">Change</div>
                    <div class="rg-admin-table__cell rg-admin-table__cell--end" role="columnheader"><span class="rg-admin-sr-only">Actions</span></div>
                </div>

                @foreach ($own as $row)
                    @include('livewire.admin.funnel-list.row', ['row' => $row])
                @endforeach

                @if ($own === [])
                    <div class="rg-admin-funnels__empty" role="row" wire:key="funnels-empty">
                        <div role="cell">
                            @if ($goalsOnly)
                                <x-admin.ui.empty-state icon="target" title="No goals of your own" data-testid="funnels-empty">
                                    Switch “Use as a goal” on in a funnel, or start from the Duelist or Retained member template. The goals the site comes with are listed below.
                                </x-admin.ui.empty-state>
                            @else
                                <x-admin.ui.empty-state icon="filter" title="No funnels saved" data-testid="funnels-empty">
                                    Build one with New funnel, or start from a template.
                                </x-admin.ui.empty-state>
                            @endif
                        </div>
                    </div>
                @endif

                @if ($more > 0)
                    <div class="rg-admin-funnels__group" role="row" wire:key="funnels-more">
                        <div role="cell">
                            <x-admin.ui.button size="sm" variant="ghost" wire:click="showMore" data-testid="funnels-more">Show more · {{ number_format($more) }} left</x-admin.ui.button>
                        </div>
                    </div>
                @endif

                <div class="rg-admin-funnels__group" role="row" wire:key="funnels-built-in">
                    <div role="cell">
                        <button type="button" class="rg-admin-funnels__fold" aria-expanded="{{ $builtInOpen ? 'true' : 'false' }}" wire:click="toggleBuiltIn" @disabled($goalsOnly) data-testid="funnels-built-in">
                            <x-admin.ui.icon :name="$builtInOpen ? 'chevron-down' : 'chevron-right'" :size="14" />
                            <span class="rg-admin-funnels__fold-text">
                                <span class="rg-admin-funnels__fold-title">Built-in goals · {{ $builtInCount }}</span>
                                <span class="rg-admin-funnels__fold-note">Ready to use. What they count doesn’t change; duplicate one to make your own.</span>
                            </span>
                        </button>
                    </div>
                </div>

                @foreach ($builtInGroups as $index => $group)
                    <div class="rg-admin-funnels__group rg-admin-funnels__group--sub" role="row" wire:key="funnels-built-in-{{ $index }}">
                        <div role="cell">
                            <span class="rg-admin-funnels__fold-title">{{ $group['title'] }}</span>
                            <span class="rg-admin-funnels__fold-note">{{ $group['text'] }}</span>
                        </div>
                    </div>
                    @foreach ($group['rows'] as $row)
                        @include('livewire.admin.funnel-list.row', ['row' => $row])
                    @endforeach
                @endforeach

                @if ($archivedCount > 0)
                    <div class="rg-admin-funnels__group" role="row" wire:key="funnels-archived">
                        <div role="cell">
                            <button type="button" class="rg-admin-funnels__fold" aria-expanded="{{ $archivedRows !== [] ? 'true' : 'false' }}" wire:click="toggleArchived" data-testid="funnels-archived">
                                <x-admin.ui.icon :name="$archivedRows !== [] ? 'chevron-down' : 'chevron-right'" :size="14" />
                                <span class="rg-admin-funnels__fold-text">
                                    <span class="rg-admin-funnels__fold-title">Archived · {{ number_format($archivedCount) }}</span>
                                    <span class="rg-admin-funnels__fold-note">Kept to be read. Nothing offers them.</span>
                                </span>
                            </button>
                        </div>
                    </div>
                    @foreach ($archivedRows as $row)
                        @include('livewire.admin.funnel-list.row', ['row' => $row])
                    @endforeach
                @endif
            </div>
        </div>

        <x-slot:footer class="rg-admin-funnels__foot">
            <p>Converted counts everyone who got to the end so far; its share leaves out those who still have time.{{ $compared === null ? '' : ' Change compares that share with '.$compared.', in percentage points.' }} Every step is recorded all the time, so a new funnel shows the past at once.</p>
            @if ($reads)
                <span class="rg-admin-funnels__read">
                    @if ($waiting > 0)
                        <span aria-live="polite" data-testid="funnels-counting">Counting…</span>
                        <span wire:key="funnels-read-{{ $asked }}" x-init="$wire.readNext()" hidden></span>
                    @elseif ($readAt !== null)
                        <span data-testid="funnels-read-at">Figures read {{ $readAt }} UTC</span>
                    @endif
                    {{-- There while they are counted too: it goes on where a request that failed left off. --}}
                    <x-admin.ui.button variant="ghost" size="sm" icon="refresh-cw" wire:click="refreshFigures" wire:loading.attr="disabled" wire:target="refreshFigures" data-testid="funnels-refresh">Refresh</x-admin.ui.button>
                </span>
            @endif
        </x-slot:footer>
    </x-admin.ui.card>
</div>
