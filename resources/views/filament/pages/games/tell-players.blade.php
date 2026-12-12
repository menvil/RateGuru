{{--
    "Tell players about a new duel" on a game's Versions tab
    (docs/architecture/push.md, "Duel pushes"): for the newest version in
    traffic whose Duel brings a new rival. Pushes go at 19:00 in each
    player's own time, once each, for three days, to those who haven't
    played the version.
--}}
<x-admin.ui.card title="Tell players about a new duel" :description="$tell['version'].' brings '.$tell['rivals'].'. Each player is told once, at 19:00 in their own time, for 3 days — unless they already played '.$tell['version'].'. The push opens the game; the duel comes after it.'" data-testid="game-versions-tell-players">
    @if ($tell['campaign'] !== null)
        <x-admin.ui.inline-notice tone="info">
            {{ $tell['campaign']['running'] ? 'Telling' : 'Told' }} “{{ $tell['campaign']['audience'] }}” until {{ $tell['campaign']['until'] }}.
        </x-admin.ui.inline-notice>
    @else
        <div class="rg-admin-games__publish">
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
    @endif
</x-admin.ui.card>
