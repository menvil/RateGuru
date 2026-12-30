@php
    /* A step that starts a game, unfolded (UnfoldedGame): the same people through the rounds of one version of a game, and which of those they started to look at. */
@endphp

<div class="rg-admin-funnel__inside" role="group" aria-label="Inside the game" data-testid="funnel-inside">
    @if ($unfolded['state'] === 'reading')
        <div class="rg-admin-funnel__inside-head"><span class="rg-admin-funnel__inside-title"><x-admin.ui.icon name="gamepad-2" :size="14" />Inside the game</span></div>
        <div aria-busy="true">
            @for ($row = 0; $row < 4; $row++)
                <x-admin.ui.skeleton width="100%" height="14px" class="rg-admin-funnel__skeleton rg-admin-funnel__inside-skeleton" />
            @endfor
        </div>
    @elseif ($unfolded['state'] === 'failed')
        <p class="rg-admin-funnel__inside-text">It couldn’t be counted. <button type="button" class="rg-admin-link" wire:click="refreshFigures">Count again</button></p>
    @elseif ($unfolded['state'] === 'gone')
        <p class="rg-admin-funnel__inside-text">The versions these people started are no longer there, so there are no rounds to show.</p>
    @else
        <div class="rg-admin-funnel__inside-head">
            <span class="rg-admin-funnel__inside-title"><x-admin.ui.icon name="gamepad-2" :size="14" />Inside the game</span>
            @if (count($unfolded['games']) > 1)
                <div x-data="{ game: @js($unfolded['game']) }" x-init="$watch('game', (version) => $dispatch('look-at-funnel', { inside: '{{ $unfolded['step'] }}-' + version }))">
                    <x-admin.ui.filter-dropdown id="rg-admin-funnel-inside-game" label="Game" :value="$unfolded['game']" :options="$unfolded['games']" x-model="game" data-testid="funnel-inside-game" />
                </div>
            @else
                <b>{{ $unfolded['games'][0]['label'] }}</b>
            @endif
            @if (count($unfolded['versions']) > 1)
                <div x-data="{ version: @js($unfolded['version']) }" x-init="$watch('version', (version) => $dispatch('look-at-funnel', { inside: '{{ $unfolded['step'] }}-' + version }))">
                    <x-admin.ui.filter-dropdown id="rg-admin-funnel-inside-version" label="Version" :value="$unfolded['version']" :options="$unfolded['versions']" x-model="version" data-testid="funnel-inside-version" />
                </div>
            @else
                <span>{{ $unfolded['versions'][0]['label'] }}</span>
            @endif
            @if ($unfolded['href'] !== null)
                <x-admin.ui.button size="sm" variant="ghost" trailing-icon="arrow-right" :href="$unfolded['href']" class="rg-admin-funnel__inside-link" data-testid="funnel-inside-link">The whole game</x-admin.ui.button>
            @endif
        </div>
        <p class="rg-admin-funnel__inside-text">{{ $unfolded['about'] }}</p>
        <ol class="rg-admin-funnel__marks" data-testid="funnel-inside-rows">
            @foreach ($unfolded['rows'] as $row)
                <li @class(['rg-admin-funnel__mark', 'rg-admin-funnel__mark--most' => $row['most']]) wire:key="funnel-inside-{{ $row['key'] }}">
                    <span class="rg-admin-funnel__mark-name">{{ $row['label'] }}</span>
                    <span class="rg-admin-analytics__track rg-admin-funnel__mark-track" aria-hidden="true"><span class="rg-admin-analytics__fill" style="width: {{ $row['width'] }}%"></span></span>
                    <span class="rg-admin-funnel__mark-people"><span class="rg-admin-sr-only">People:</span> {{ $row['people'] }}</span>
                    <span class="rg-admin-funnel__mark-share"><span class="rg-admin-sr-only">Of those who started:</span> {{ $row['share'] }}</span>
                    <span class="rg-admin-funnel__mark-lost">@if ($row['lost'] !== null)<span class="rg-admin-sr-only">{{ $row['most'] ? 'Most are lost here:' : 'Lost here:' }}</span> {{ $row['lost'] }}@endif</span>
                </li>
            @endforeach
        </ol>
    @endif
</div>
