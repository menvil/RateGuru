{{--
    What a duel is worth: a win and a loss played through, one settings row
    each. Duels count towards the daily cap they share with games.
--}}
@php
    use App\Actions\Engagement\SaveEngagementXpSettingsAction;
    use App\Filament\Pages\EngagementLevelsPage;
@endphp

<x-admin.ui.inline-notice tone="info">
    Every win gives the same XP for now: who was beaten will change it once duels keep a rating for each player. Duel XP counts towards the daily cap from games and duels, on the Games tab.
</x-admin.ui.inline-notice>

<div class="rg-admin-engagement-levels__cards">
    <x-admin.ui.card title="XP for a duel" flush>
        @foreach (EngagementLevelsPage::DUEL_XP as $key => [, $label, $hint])
            @isset($saved['duels'][$key])
                @include('filament.pages.engagement-levels.setting', ['group' => 'duels', 'key' => $key, 'label' => $label, 'hint' => $hint, 'max' => SaveEngagementXpSettingsAction::MOST_XP, 'unit' => 'XP'])
            @endisset
        @endforeach
    </x-admin.ui.card>
</div>
