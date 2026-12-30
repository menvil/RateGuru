@php
    /*
     * The funnels and goals of Analytics → Funnels with a step in this game,
     * or in any (GameFunnels), under the game's own figures: each opens on
     * its own screen, of the same days. A figure not read yet is a skeleton
     * in its place.
     */
@endphp

<div data-testid="game-funnels">
    <x-admin.ui.card title="Funnels and goals with this game" description="Funnels built on Analytics that have a step of this game, or of any. They belong there, not to the game: this is only a list of them. Of the choices above only the days apply here: each funnel says itself who enters.">
        <x-slot:aside>
            <div class="rg-admin-games__card-tools">
                <x-admin.ui.button size="sm" icon="plus" :href="$newUrl" data-testid="game-funnels-new">New funnel with this game</x-admin.ui.button>
            </div>
        </x-slot:aside>

        @if ($rows === [])
            <x-admin.ui.empty-state icon="filter" title="No funnel has this game yet" data-testid="game-funnels-empty">
                The figures above need none. Build one to follow people beyond the game: to a sign-up, a post or a return.
            </x-admin.ui.empty-state>
        @else
            <div class="rg-admin-table__scroll">
                <div class="rg-admin-table__grid rg-admin-games__funnels" role="table" aria-label="Funnels and goals with this game">
                    <div class="rg-admin-table__row rg-admin-table__row--head" role="row">
                        <div class="rg-admin-table__cell" role="columnheader">Funnel or goal</div>
                        <div class="rg-admin-table__cell" role="columnheader">Steps</div>
                        <div class="rg-admin-table__cell" role="columnheader">Counts</div>
                        <div class="rg-admin-table__cell rg-admin-table__cell--numeric" role="columnheader">Entered</div>
                        <div class="rg-admin-table__cell rg-admin-table__cell--numeric" role="columnheader">Converted</div>
                    </div>
                    @foreach ($rows as $row)
                        <div class="rg-admin-table__row" role="row" wire:key="game-funnel-{{ $row['id'] }}" data-testid="game-funnel">
                            <div class="rg-admin-table__cell rg-admin-table__cell--padded rg-admin-funnels__name" role="cell">
                                <a class="rg-admin-funnels__title rg-admin-funnels__title--link" href="{{ $row['href'] }}">{{ $row['name'] }}</a>
                                @if ($row['goal'])
                                    <span class="rg-admin-funnels__meta"><span class="rg-admin-funnels__goal"><x-admin.ui.icon name="target" :size="12" />Goal</span></span>
                                @endif
                            </div>
                            <div class="rg-admin-table__cell rg-admin-table__cell--padded" role="cell">
                                @include('livewire.admin.funnel-list.steps', ['steps' => $row['steps']])
                            </div>
                            <div class="rg-admin-table__cell rg-admin-funnels__text" role="cell">{{ $row['own'] ? 'This game' : 'Any game' }}</div>
                            @if ($row['figures']['state'] === 'read')
                                <div class="rg-admin-table__cell rg-admin-table__cell--numeric rg-admin-funnels__figure" role="cell">{{ $row['figures']['entered'] }}</div>
                                <div class="rg-admin-table__cell rg-admin-table__cell--numeric" role="cell">
                                    <span class="rg-admin-funnels__figure">{{ $row['figures']['converted'] }}</span>
                                    <span class="rg-admin-funnels__share">{{ $row['figures']['share'] }}</span>
                                </div>
                            @elseif ($row['figures']['state'] === 'reading')
                                @foreach (['44px', '52px'] as $width)
                                    <div class="rg-admin-table__cell rg-admin-table__cell--numeric" role="cell" aria-busy="true"><x-admin.ui.skeleton :width="$width" height="14px" class="rg-admin-funnels__skeleton" /></div>
                                @endforeach
                            @else
                                @foreach ([$row['figures']['state'] === 'failed' ? 'Not counted' : '—', '—'] as $text)
                                    <div class="rg-admin-table__cell rg-admin-table__cell--numeric rg-admin-funnels__share" role="cell">{{ $text }}</div>
                                @endforeach
                            @endif
                        </div>
                    @endforeach
                </div>
            </div>
            @if ($more > 0)
                <x-admin.ui.button size="sm" variant="ghost" wire:click="showMore" data-testid="game-funnels-more">Show more · {{ number_format($more) }} left</x-admin.ui.button>
            @endif
            <p class="rg-admin-games__note rg-admin-games__card-foot">
                Of those who entered {{ $range }}{{ $latest === null ? '' : ', the latest '.$latest.' of the days chosen: Analytics reads no more at a time' }}.{{ $reads ? '' : ' The steps of the visits are being brought up to date, so nothing can be counted for now.' }}
                @if ($waiting > 0)
                    <span aria-live="polite">Counting…</span>
                    <span wire:key="game-funnels-read-{{ $asked }}" x-init="$wire.readNext()" hidden></span>
                @elseif ($readAt !== null)
                    <span data-testid="game-funnels-read-at">Figures read {{ $readAt }} UTC.</span>
                @endif
                @if ($reads)
                    {{-- There while they are counted, or can't be: it goes on where a request that failed left off. --}}
                    <x-admin.ui.button variant="ghost" size="sm" icon="refresh-cw" wire:click="refreshFigures" wire:loading.attr="disabled" wire:target="refreshFigures" data-testid="game-funnels-refresh">Refresh</x-admin.ui.button>
                @endif
            </p>
        @endif
    </x-admin.ui.card>
</div>
