@php
    /*
     * Analytics → Funnels, a goal's own screen, Postbacks (GoalPostbacks):
     * the networks told of it, their clicks that got there in the page's
     * days and what became of the postback of each, and the latest of them.
     */
@endphp

<div @if ($state === 'reading') wire:init="load" @endif>
    @if ($state === 'reading' || $state === 'failed')
        <x-admin.ui.card flush class="rg-admin-funnel__card" data-testid="goal-postbacks">
            <div class="rg-admin-funnel__card-head">
                <div class="rg-admin-funnel__card-about">
                    <h3 class="rg-admin-card__title">Postbacks</h3>
                    <p class="rg-admin-card__description">{{ $state === 'failed' ? 'They couldn’t be read. Refresh to try again.' : 'Reading…' }}</p>
                </div>
            </div>
        </x-admin.ui.card>
    @elseif ($state === 'read')
        <x-admin.ui.card flush class="rg-admin-funnel__card" data-testid="goal-postbacks">
            <div class="rg-admin-funnel__card-head">
                <div class="rg-admin-funnel__card-about">
                    <h3 class="rg-admin-card__title">Postbacks</h3>
                    <p class="rg-admin-card__description">
                        @if ($rows === [] && $accounts !== null)
                            It has none of its own: the networks named below are told of it by the site’s own milestone.
                        @elseif ($rows === [])
                            None: this goal is only watched here, and no ad network is told of it.
                        @else
                            Which ad networks are told when a click of theirs brings this goal. Nothing is sent of those who came without an ad: they have no click ID, and count in the steps above all the same.
                        @endif
                    </p>
                </div>
                @if ($networks !== null && $networks !== [])
                    <x-admin.ui.row-menu id="rg-admin-goal-tell" label="Tell an ad network" text="Tell a network…" icon="plug" data-testid="goal-tell">
                        @foreach ($networks as $network)
                            <x-admin.ui.menu-item icon="arrow-up-right" :href="$network['href']" :hint="$network['hint']">{{ $network['name'] }}</x-admin.ui.menu-item>
                        @endforeach
                    </x-admin.ui.row-menu>
                @endif
            </div>

            @if ($accounts !== null)
                <div class="rg-admin-funnel__card-notice">
                    <x-admin.ui.inline-notice data-testid="goal-postbacks-accounts">Every account confirmed is told to {{ $accounts }} by the postback of “New account confirmed”. What became of those is in Traffic sources → Logs.</x-admin.ui.inline-notice>
                </div>
            @endif

            @if ($off && ($rows !== [] || $accounts !== null))
                <div class="rg-admin-funnel__card-notice">
                    <x-admin.ui.inline-notice tone="warning" data-testid="goal-postbacks-off">Postbacks are switched off for the whole site, so no network is told of anything. They are switched on in Traffic sources → Sources, Send postbacks.</x-admin.ui.inline-notice>
                </div>
            @endif

            @if ($rows === [])
                <p class="rg-admin-funnel__text">
                    {{ match (true) {
                        $networks === null => 'A goal in the archive is told to nobody. Take it out of the archive first.',
                        $networks === [] => 'There is no ad network yet. Add one in Traffic sources, and it can be told of this goal.',
                        default => 'Have a network learn from it: choose the network, and for which of its campaigns it is told. Only clicks that get there from then on are sent.',
                    } }}
                </p>
            @else
                <div class="rg-admin-table__scroll">
                    <div class="rg-admin-table__grid" role="table" aria-label="Postbacks" style="--rg-admin-table-columns: minmax(180px, 1.3fr) minmax(150px, 1fr) 96px 76px 88px 116px 88px 88px; --rg-admin-table-min-width: 882px">
                        <div class="rg-admin-table__row rg-admin-table__row--head" role="row">
                            <div class="rg-admin-table__cell" role="columnheader">Campaign</div>
                            <div class="rg-admin-table__cell" role="columnheader">When</div>
                            <div class="rg-admin-table__cell" role="columnheader" title="The ID the network gave the goal it is told of">Goal ID</div>
                            <div class="rg-admin-table__cell rg-admin-table__cell--numeric" role="columnheader" title="How long after a click the network can be told of it">Up to</div>
                            <div class="rg-admin-table__cell rg-admin-table__cell--numeric" role="columnheader">Got there</div>
                            <div class="rg-admin-table__cell rg-admin-table__cell--numeric" role="columnheader">Sent</div>
                            <div class="rg-admin-table__cell rg-admin-table__cell--numeric" role="columnheader" title="Got there after the network stopped taking the click">Too late</div>
                            <div class="rg-admin-table__cell rg-admin-table__cell--numeric" role="columnheader">Not sent</div>
                        </div>
                        @foreach ($rows as $row)
                            <div class="rg-admin-table__row" role="row" wire:key="goal-postback-{{ $row['key'] }}" data-testid="goal-postback">
                                <div class="rg-admin-table__cell rg-admin-table__cell--padded" role="cell">
                                    @if ($row['href'] !== null)
                                        <a class="rg-admin-link rg-admin-funnel__group" href="{{ $row['href'] }}" aria-label="Change the postback of {{ $row['network'] }}, {{ $row['campaign'] }}">{{ $row['campaign'] }}</a>
                                    @else
                                        <span class="rg-admin-funnel__group">{{ $row['campaign'] }}</span>
                                    @endif
                                    <span class="rg-admin-funnel__note">{{ $row['network'] }}{{ $row['state'] === null ? '' : ' · '.$row['state'] }}</span>
                                </div>
                                <div class="rg-admin-table__cell rg-admin-table__cell--padded" role="cell"><span class="rg-admin-funnel__wrap">{{ $row['when'] ?? '—' }}</span></div>
                                <div class="rg-admin-table__cell rg-admin-table__cell--padded" role="cell"><span class="rg-admin-funnel__wrap">{{ $row['code'] ?? '—' }}</span></div>
                                <div class="rg-admin-table__cell rg-admin-table__cell--numeric" role="cell">{{ $row['takes'] ?? '—' }}</div>
                                <div class="rg-admin-table__cell rg-admin-table__cell--numeric rg-admin-table__cell--padded" role="cell">
                                    <span class="rg-admin-funnel__group">{{ number_format($row['reached']) }}</span>
                                    @if ($row['forgotten'] > 0)<span class="rg-admin-funnel__note rg-admin-funnel__line" title="What became of a postback is kept for {{ config('traffic.retention_days.postbacks') }} days">{{ number_format($row['forgotten']) }} no longer kept</span>@endif
                                </div>
                                <div class="rg-admin-table__cell rg-admin-table__cell--numeric rg-admin-table__cell--padded" role="cell">
                                    <span class="rg-admin-funnel__group">{{ number_format($row['sent']) }}</span>
                                    @if ($row['waiting'] > 0)<span class="rg-admin-funnel__note rg-admin-funnel__line">{{ number_format($row['waiting']) }} on the way</span>@endif
                                </div>
                                <div class="rg-admin-table__cell rg-admin-table__cell--numeric" role="cell">{{ number_format($row['late']) }}</div>
                                <div class="rg-admin-table__cell rg-admin-table__cell--numeric" role="cell">{{ number_format($row['notSent']) }}</div>
                            </div>
                        @endforeach
                    </div>
                </div>
                <p class="rg-admin-funnel__text" data-testid="goal-postbacks-why">
                    Clicks that got there {{ $during }}, by UTC days, while a postback of it was on, whenever they were made. The steps above count who entered then, on or off.
                    @if ($why !== [])
                        Not told of: {{ collect($why)->map(fn (int $clicks, string $reason): string => number_format($clicks).' — '.lcfirst($reason))->implode('; ') }}.
                    @endif
                </p>

                @if ($latest !== [])
                    <div class="rg-admin-funnel__card-part">
                        <h4 class="rg-admin-label" id="rg-admin-goal-latest">Latest clicks that got there</h4>
                    </div>
                    <div class="rg-admin-table__scroll">
                        <div class="rg-admin-table__grid" role="table" aria-labelledby="rg-admin-goal-latest" style="--rg-admin-table-columns: 128px 156px 112px minmax(150px, 1fr) minmax(190px, 1.4fr); --rg-admin-table-min-width: 736px">
                            <div class="rg-admin-table__row rg-admin-table__row--head" role="row">
                                <div class="rg-admin-table__cell" role="columnheader">Got there</div>
                                <div class="rg-admin-table__cell" role="columnheader">Visitor</div>
                                <div class="rg-admin-table__cell rg-admin-table__cell--numeric" role="columnheader">After the click</div>
                                <div class="rg-admin-table__cell" role="columnheader">Came from</div>
                                <div class="rg-admin-table__cell" role="columnheader">The network</div>
                            </div>
                            @foreach ($latest as $click)
                                <div class="rg-admin-table__row" role="row" wire:key="goal-click-{{ $click['id'] }}" data-testid="goal-click">
                                    <div class="rg-admin-table__cell" role="cell"><span class="rg-admin-funnel__line">{{ $click['at'] }}</span></div>
                                    <div class="rg-admin-table__cell" role="cell">
                                        @if ($click['href'] !== null)
                                            <a class="rg-admin-link rg-admin-funnel__mono" href="{{ $click['href'] }}" title="Open this visitor’s journey">{{ $click['who'] }}</a>
                                        @else
                                            —
                                        @endif
                                    </div>
                                    <div class="rg-admin-table__cell rg-admin-table__cell--numeric" role="cell">{{ $click['took'] ?? '—' }}</div>
                                    <div class="rg-admin-table__cell rg-admin-table__cell--padded" role="cell"><span class="rg-admin-funnel__wrap">{{ $click['from'] }}</span></div>
                                    <div class="rg-admin-table__cell rg-admin-table__cell--padded" role="cell">
                                        <x-admin.ui.badge :tone="$click['outcome']->tone()">{{ $click['outcome']->label() }}</x-admin.ui.badge>
                                        @if ($click['why'] !== null)<span class="rg-admin-funnel__note">{{ $click['why'] }}</span>@endif
                                    </div>
                                </div>
                            @endforeach
                        </div>
                    </div>
                @endif
            @endif
        </x-admin.ui.card>
    @endif
</div>
