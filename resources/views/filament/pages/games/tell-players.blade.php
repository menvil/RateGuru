{{--
    "Tell players about a new duel" on a game's Versions tab
    (docs/architecture/push.md, "Duel pushes"): the running campaign, or the
    newest version in traffic whose Duel brings a rival players weren't told
    about — offered over a running campaign of an earlier version, which
    telling about it ends. Pushes go at 19:00 in each player's own time, once each, for
    three days, to those who haven't played the version or met the rival.
--}}
@if ($tell['campaign'] !== null)
    <x-admin.ui.card title="Telling players about a new duel" data-testid="game-versions-tell-players">
        <x-admin.ui.inline-notice tone="info">
            {{ $tell['campaign']['version'] }} and {{ $tell['campaign']['rival'] }}: telling “{{ $tell['campaign']['audience'] }}” until {{ $tell['campaign']['until'] }}.
        </x-admin.ui.inline-notice>
    </x-admin.ui.card>
@else
    <x-admin.ui.card title="Tell players about a new duel" :description="$tell['version'].' brings '.$tell['rivals'].'. Each player is told once, at 19:00 in their own time, for 3 days — unless they already played '.$tell['version'].' or met the rival. The push opens the game; the duel comes after it.'" data-testid="game-versions-tell-players">
        <div class="rg-admin-games__publish">
            @if (($tell['running'] ?? null) !== null)
                <x-admin.ui.inline-notice tone="info" data-testid="game-versions-tell-players-running">
                    {{ $tell['running']['version'] }} and {{ $tell['running']['rival'] }}: telling “{{ $tell['running']['audience'] }}” until {{ $tell['running']['until'] }}. Telling players about {{ $tell['version'] }} ends that.
                </x-admin.ui.inline-notice>
            @endif

            <x-admin.ui.radio-cards label="Who hears about it" :options="$tell['audiences']" :value="$tellAudience" wire:model="tellAudience" />

            <div class="rg-admin-push__preview" aria-label="Preview, in English">
                <p class="rg-admin-push__preview-title">{{ $tell['preview']['title'] }}</p>
                <p class="rg-admin-push__preview-body">{{ $tell['preview']['body'] }}</p>
            </div>

            @if ($tell['off'] !== null)
                <x-admin.ui.inline-notice tone="warning">{{ $tell['off'] }}</x-admin.ui.inline-notice>
            @endif

            <div>
                <x-admin.ui.button variant="primary" icon="bell-ring" :disabled="$tell['off'] !== null" wire:click="tellPlayers({{ $tell['versionId'] }})">Tell players</x-admin.ui.button>
            </div>
        </div>
    </x-admin.ui.card>
@endif
