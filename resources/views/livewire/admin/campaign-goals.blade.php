@php
    /*
     * Traffic sources → Campaigns, Campaigns by goal, the table under its
     * goals (CampaignGoals): a row for each campaign, banner and link with
     * visits or a price in these days — the goal it is judged by, whether its
     * network is told of it, its visits and spend, and for each goal chosen how many reached it, the share and
     * what one cost. A figure not read yet is a skeleton in its place. The
     * table scrolls sideways inside the card where it is narrower.
     */
@endphp

<div class="rg-admin-campaign-goals" data-testid="campaign-goals">
    @unless ($counts)
        <x-admin.ui.inline-notice tone="info">The steps of the visits are being brought up to date, so no goal can be counted for now.</x-admin.ui.inline-notice>
    @endunless
    @if ($tooLong !== null)
        <x-admin.ui.inline-notice tone="info" data-testid="campaign-goals-too-long">Goals are counted over {{ $tooLong }} days at most. Choose a shorter period to see them.</x-admin.ui.inline-notice>
    @endif
    @foreach ($notes as $note)
        <x-admin.ui.inline-notice tone="warning"><strong>{{ $note['of'] }}.</strong> {{ $note['note'] }}</x-admin.ui.inline-notice>
    @endforeach
    @if ($failed)
        <x-admin.ui.inline-notice tone="danger">
            The visits and the spend couldn’t be read.
            <x-slot:actions><x-admin.ui.button size="sm" icon="refresh-cw" wire:click="refreshFigures">Read again</x-admin.ui.button></x-slot:actions>
        </x-admin.ui.inline-notice>
    @endif

    @if ($none)
        <x-admin.ui.empty-state icon="megaphone" title="No campaigns to judge">
            @if ($quiet > 0)
                None of them had a visit or a price in these days{{ $narrowed ? ' among those the stage and the filters above leave' : '' }}. Choose a longer period.
            @elseif ($narrowed)
                None is of the stage and the filters chosen above. Unpaid traffic has no campaign here.
            @else
                A campaign shows here by itself with its first click. Unpaid traffic has no campaign here.
            @endif
        </x-admin.ui.empty-state>
    @else
        <div class="rg-admin-table__scroll">
            <div class="rg-admin-table__grid rg-admin-campaign-goals__table" style="--rg-admin-goal-columns: {{ count($columns) }}" role="table" aria-label="Campaigns by goal" aria-busy="{{ $waiting > 0 ? 'true' : 'false' }}">
                <div class="rg-admin-table__row rg-admin-table__row--head" role="row">
                    <div class="rg-admin-table__cell" role="columnheader">Campaign</div>
                    <div class="rg-admin-table__cell" role="columnheader">Its goal</div>
                    <div class="rg-admin-table__cell" role="columnheader">Postback</div>
                    <div class="rg-admin-table__cell rg-admin-table__cell--numeric" role="columnheader">Visits</div>
                    <div class="rg-admin-table__cell rg-admin-table__cell--numeric" role="columnheader">Spend</div>
                    @foreach ($columns as $column)
                        <div class="rg-admin-table__cell rg-admin-table__cell--numeric rg-admin-campaign-goals__first" role="columnheader" title="{{ $column['title'] }}"><span class="rg-admin-campaign-goals__clip">{{ $column['head'] }}</span></div>
                        <div class="rg-admin-table__cell rg-admin-table__cell--numeric" role="columnheader">Share</div>
                        <div class="rg-admin-table__cell rg-admin-table__cell--numeric" role="columnheader">Cost of one</div>
                    @endforeach
                </div>

                @forelse ($rows as $row)
                    <div class="rg-admin-table__row" role="row" wire:key="campaign-goals-{{ $row['key'] }}" data-testid="campaign-goals-row">
                        <div class="rg-admin-table__cell rg-admin-table__cell--padded rg-admin-campaign-goals__name" role="cell">
                            @if ($row['campaign'] === null)
                                <span class="rg-admin-campaign-goals__title">{{ $row['name'] }}</span>
                            @else
                                <button type="button" class="rg-admin-campaign-goals__title rg-admin-campaign-goals__title--link" aria-label="Open campaign {{ $row['name'] }}" x-on:click="$dispatch('open-campaign', { id: {{ $row['campaign'] }} })">{{ $row['name'] }}</button>
                            @endif
                            <span class="rg-admin-campaign-goals__meta">{{ $row['sub'] }}</span>
                        </div>
                        <div class="rg-admin-table__cell rg-admin-table__cell--padded rg-admin-campaign-goals__name" role="cell">
                            <a class="rg-admin-campaign-goals__goal" href="{{ $row['goal']['href'] }}">{{ $row['goal']['name'] }}</a>
                            <span class="rg-admin-campaign-goals__meta">{{ $row['own'] ? 'Its own' : 'As every campaign' }}{{ $row['goal']['archived'] ? ' · archived' : '' }}</span>
                        </div>
                        <div class="rg-admin-table__cell rg-admin-table__cell--padded rg-admin-campaign-goals__name" role="cell" data-testid="campaign-goals-told">
                            @if ($row['told'] === null)
                                <span class="rg-admin-campaign-goals__meta">No postbacks</span>
                            @else
                                <span class="rg-admin-campaign-goals__told"><x-admin.ui.icon :name="$row['told']['of'] === 'nothing' ? 'unplug' : 'plug'" :size="13" />{{ ['goal' => 'Told of it', 'game' => 'The game’s goal', 'nothing' => 'Not told'][$row['told']['of']] }}</span>
                                @if ($row['told']['but'] !== null)<span class="rg-admin-campaign-goals__meta">{{ $row['told']['but'] }}</span>@endif
                                @if ($row['told']['of'] !== 'goal' && ! $row['goal']['archived'])
                                    <button type="button" class="rg-admin-campaign-goals__tell" aria-label="Tell the network of {{ $row['name'] }} of “{{ $row['goal']['name'] }}”" x-on:click="$dispatch('tell-network', { source: {{ $row['source'] }}, goal: {{ $row['goal']['id'] }}, campaign: {{ $row['campaign'] }} })">Tell the network…</button>
                                @endif
                            @endif
                        </div>
                        <div class="rg-admin-table__cell rg-admin-table__cell--numeric" role="cell">{{ $row['visits'] }}</div>
                        <div class="rg-admin-table__cell rg-admin-table__cell--numeric" role="cell">{{ $row['spend'] }}</div>
                        @foreach ($row['cells'] as $cell)
                            @if ($cell['state'] === 'read')
                                <div class="rg-admin-table__cell rg-admin-table__cell--numeric rg-admin-campaign-goals__first" role="cell">
                                    <span class="rg-admin-campaign-goals__figure">{{ $cell['reached'] }}</span>
                                    @if ($cell['waiting'] !== null)<span class="rg-admin-campaign-goals__meta">{{ $cell['waiting'] }}</span>@endif
                                </div>
                                <div class="rg-admin-table__cell rg-admin-table__cell--numeric" role="cell">{{ $cell['share'] }}</div>
                                <div class="rg-admin-table__cell rg-admin-table__cell--numeric rg-admin-campaign-goals__figure" role="cell">{{ $cell['cost'] }}</div>
                            @elseif ($cell['state'] === 'reading')
                                @foreach (['44px', '44px', '52px'] as $width)
                                    <div @class(['rg-admin-table__cell rg-admin-table__cell--numeric', 'rg-admin-campaign-goals__first' => $loop->first]) role="cell"><x-admin.ui.skeleton :width="$width" height="14px" class="rg-admin-campaign-goals__skeleton" /></div>
                                @endforeach
                            @else
                                @foreach ([$cell['state'] === 'failed' ? 'Not counted' : '—', '—', '—'] as $text)
                                    <div @class(['rg-admin-table__cell rg-admin-table__cell--numeric rg-admin-campaign-goals__meta', 'rg-admin-campaign-goals__first' => $loop->first]) role="cell">{{ $text }}</div>
                                @endforeach
                            @endif
                        @endforeach
                    </div>
                @empty
                    @foreach (range(1, 3) as $line)
                        <div class="rg-admin-table__row" role="row" wire:key="campaign-goals-waiting-{{ $line }}">
                            @foreach (['120px', '96px', '88px', '44px', '52px', ...array_merge(...array_fill(0, count($columns), ['44px', '44px', '52px']))] as $width)
                                <div class="rg-admin-table__cell rg-admin-table__cell--padded" role="cell"><x-admin.ui.skeleton :width="$width" height="14px" /></div>
                            @endforeach
                        </div>
                    @endforeach
                @endforelse
            </div>
        </div>
    @endif

    <div class="rg-admin-campaign-goals__foot">
        <p>
            People are counted here, each once, by the click they entered on; the tables above count visits. The share is of those whose time for the goal is over, and one costs all that was spent on the campaign by how many got there.
            @if ($quiet > 0 && $rows !== [])
                {{ number_format($quiet) }} more had no visits in these days{{ $narrowed ? ' among those the filters above leave' : '' }}.
            @endif
        </p>
        <span class="rg-admin-campaign-goals__read">
            @if ($waiting > 0)
                <span aria-live="polite" data-testid="campaign-goals-counting">Counting…</span>
                <span wire:key="campaign-goals-read-{{ $asked }}" x-init="$wire.readNext()" hidden></span>
            @elseif ($readAt !== null)
                <span data-testid="campaign-goals-read-at">Figures read {{ $readAt }} UTC</span>
            @endif
            {{-- There while they are counted, or can't be: it reads all of it again, for a request that never came back too. --}}
            <x-admin.ui.button variant="ghost" size="sm" icon="refresh-cw" wire:click="refreshFigures" wire:loading.attr="disabled" wire:target="refreshFigures" data-testid="campaign-goals-refresh">Refresh</x-admin.ui.button>
        </span>
    </div>
</div>
