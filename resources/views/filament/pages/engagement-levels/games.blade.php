{{--
    What a finished game is worth, the same in every game
    (docs/architecture/engagement.md, "XP and levels"): one settings row a
    value, in two flush cards side by side — the XP in a game, then replays and
    the daily cap that games and duels share.
--}}
@php
    use App\Actions\Engagement\SaveEngagementXpSettingsAction;
    use App\Filament\Pages\EngagementLevelsPage;
@endphp

<x-admin.ui.inline-notice tone="info">
    Games count in their own ways, so each turns a finished game into one score, from 0 to 100% of the best possible: how well the member played. A game’s XP is paid on that score, and every game uses the values below, games added later included.
</x-admin.ui.inline-notice>

<div class="rg-admin-engagement-levels__cards">
    <x-admin.ui.card title="XP in a game" description="The values every game uses." flush>
        @foreach (EngagementLevelsPage::GAME_XP as $key => [$label, $hint])
            @isset($saved['games'][$key])
                @include('filament.pages.engagement-levels.setting', ['group' => 'games', 'key' => $key, 'label' => $label, 'hint' => $hint, 'max' => SaveEngagementXpSettingsAction::MOST_XP, 'unit' => 'XP'])
            @endisset
        @endforeach
    </x-admin.ui.card>

    <x-admin.ui.card title="Replays and the daily cap" description="So XP rewards playing, not repeating." flush>
        @foreach (EngagementLevelsPage::GAME_LIMITS as $key => [$label, $hint])
            @isset($saved['games'][$key])
                @include('filament.pages.engagement-levels.setting', $key === 'replay_percent'
                    ? ['group' => 'games', 'key' => $key, 'label' => $label, 'hint' => $hint, 'max' => 100, 'unit' => '% of the XP']
                    : ['group' => 'games', 'key' => $key, 'label' => $label, 'hint' => $hint, 'max' => SaveEngagementXpSettingsAction::MOST_DAILY_CAP, 'unit' => 'XP a day', 'none' => 'No cap'])
            @endisset
        @endforeach
    </x-admin.ui.card>
</div>
