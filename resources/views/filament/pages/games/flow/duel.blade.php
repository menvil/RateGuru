{{--
    A Duel step's settings: the ladder — each rival a Persona on a content set
    of its own, with its target, the number of that set's rounds it matches —
    then rematches and the sets they are played on, the account a guest is
    asked for and what Not now does, the screens a guest is reminded to save
    on, the share buttons, and the texts, each empty for the site's words.
    Part of the flow's draft, saved with it.
--}}
@php
    $settings = $step['settings'] ?? [];
    $gate = $settings['gate'] ?? 'before_boss';
@endphp

<div class="rg-admin-field">
    <span class="rg-admin-label">Mode</span>
    <p class="rg-admin-games__note">Ladder to the boss: rivals one after another, each on a set of its own, the last one the boss.</p>
</div>

<fieldset class="rg-admin-field rg-admin-games__ladder" data-testid="game-flow-duel-ladder">
    <legend class="rg-admin-label">Ladder · {{ count($duel['rungs']) }} {{ \Illuminate\Support\Str::plural('rival', count($duel['rungs'])) }}</legend>

    @if ($duel['rungs'] === [])
        <p class="rg-admin-games__note">No rival yet. A rival is a Persona that has answered every round of a content set; add Personas to a set in <a href="{{ $duel['contentUrl'] }}" class="rg-admin-link">Content → Personas</a>.</p>
    @endif

    <ol class="rg-admin-games__rungs">
        @foreach ($duel['rungs'] as $rung)
            <li class="rg-admin-games__rung" wire:key="duel-rung-{{ $rung['index'] }}-{{ $rung['set'] }}-{{ $rung['persona'] }}">
                <span class="rg-admin-games__rung-number">{{ $rung['index'] + 1 }}</span>
                <div class="rg-admin-games__rung-fields">
                    <label class="rg-admin-games__rung-field">
                        <span class="rg-admin-sr-only">Content set of rival {{ $rung['index'] + 1 }}</span>
                        <select class="rg-admin-games__select" wire:change="setRungSet({{ $rung['index'] }}, $event.target.value)">
                            @isset($duel['missingSets'][$rung['set']])
                                <option value="{{ $rung['set'] }}" selected>{{ $duel['missingSets'][$rung['set']] }}</option>
                            @endisset
                            @foreach ($duel['sets'] as $set)
                                <option value="{{ $set['id'] }}" @selected($set['id'] === $rung['set'])>{{ $set['name'] }} · {{ $set['rounds'] }} {{ \Illuminate\Support\Str::plural('round', $set['rounds']) }}</option>
                            @endforeach
                        </select>
                    </label>
                    <label class="rg-admin-games__rung-field">
                        <span class="rg-admin-sr-only">Persona of rival {{ $rung['index'] + 1 }}</span>
                        <select class="rg-admin-games__select" wire:change="setRungPersona({{ $rung['index'] }}, $event.target.value)">
                            @foreach ($rung['personas'] as $persona)
                                <option value="{{ $persona['id'] }}" @selected($persona['id'] === $rung['persona'])>{{ $persona['name'] }}{{ $persona['matches'] !== null ? ' · '.$persona['matches'].' right' : ' · hasn’t answered this set' }}</option>
                            @endforeach
                        </select>
                    </label>
                    <span class="rg-admin-games__note">
                        {{ $rung['boss'] ? 'Boss · ' : '' }}{{ $rung['target'] !== null ? 'Target '.$rung['target'].': the player needs as many matches or more.' : 'No target until this Persona answers the set.' }}
                    </span>
                </div>
                <div class="rg-admin-games__rung-tools">
                    <x-admin.ui.icon-button icon="arrow-up" :label="'Move rival '.($rung['index'] + 1).' up'" size="sm" :disabled="$rung['index'] === 0" wire:click="moveRung({{ $rung['index'] }}, -1)" />
                    <x-admin.ui.icon-button icon="arrow-down" :label="'Move rival '.($rung['index'] + 1).' down'" size="sm" :disabled="$rung['index'] === count($duel['rungs']) - 1" wire:click="moveRung({{ $rung['index'] }}, 1)" />
                    <x-admin.ui.icon-button icon="x" :label="'Remove rival '.($rung['index'] + 1)" size="sm" wire:click="removeRung({{ $rung['index'] }})" />
                </div>
            </li>
        @endforeach
    </ol>

    <div>
        <x-admin.ui.button size="sm" icon="plus" :disabled="count($duel['rungs']) >= $duel['mostRungs']" wire:click="addRung">Add rival</x-admin.ui.button>
    </div>
    <span class="rg-admin-games__note">A tie counts for the player. Personas stay out of the players’ statistics.</span>

    @foreach ($duel['notes'] as $note)
        <x-admin.ui.inline-notice tone="info">{{ $note }}</x-admin.ui.inline-notice>
    @endforeach
</fieldset>

<x-admin.ui.number-stepper label="Rematches after a loss" id="rg-admin-duel-rematches" :value="(int) ($settings['rematches'] ?? 1)" :min="0" :max="$duel['mostRematches']" hint="A rematch is the same rival on a set the player hasn’t played with them, from the sets below." wire:model.live="{{ $path }}.settings.rematches" />

@if ((int) ($settings['rematches'] ?? 1) > 0)
    <fieldset class="rg-admin-field">
        <legend class="rg-admin-label">Rematch sets</legend>
        @forelse ($duel['rematchSets'] as $set)
            <x-admin.ui.checkbox :label="$set['name'].' · answered by '.$set['rivals'].' of '.count($duel['rungs']).' rivals'" :id="'rg-admin-duel-rematch-'.$set['id']" :checked="$set['on']" wire:click="toggleRematchSet({{ $set['id'] }})" />
        @empty
            <p class="rg-admin-games__note">No other set is free. Add one in Content and answer it with the rivals’ Personas.</p>
        @endforelse
    </fieldset>
@endif

@include('filament.pages.games.flow.choice', [
    'label' => 'Ask a guest for an account',
    'options' => collect($duel['gates'])->mapWithKeys(fn (array $gate): array => [$gate['value'] => $gate['label']])->all(),
    'value' => $gate,
    'model' => $path.'.settings.gate',
    'note' => 'Signed-in players are never asked. A ladder of one rival has no gate.',
])

@if ($gate !== 'never')
    @include('filament.pages.games.flow.choice', [
        'label' => 'A guest who says Not now',
        'options' => collect($duel['gateModes'])->mapWithKeys(fn (array $mode): array => [$mode['value'] => $mode['label']])->all(),
        'value' => $settings['gate_mode'] ?? 'play_unsaved',
        'model' => $path.'.settings.gate_mode',
        'note' => 'Fighting on without saving asks again after the fight. Going on only with an account ends the ladder for them; the server refuses the next fight to a guest.',
    ])
@endif

<fieldset class="rg-admin-field">
    <legend class="rg-admin-label">Save-progress reminder</legend>
    <div class="rg-admin-games__choices">
        @foreach ($duel['saveScreens'] as $screen)
            <x-admin.ui.checkbox :label="$screen['label']" :id="'rg-admin-duel-save-'.$screen['value']" :checked="$screen['on']" wire:click="toggleDuelChoice('save_screens', '{{ $screen['value'] }}')" />
        @endforeach
    </div>
    <span class="rg-admin-games__note">Guests only: a line with Google, Facebook and Email on each screen ticked.</span>
</fieldset>

<fieldset class="rg-admin-field">
    <legend class="rg-admin-label">Share buttons</legend>
    <div class="rg-admin-games__choices">
        @foreach ($duel['shareButtons'] as $button)
            <x-admin.ui.checkbox :label="$button['label']" :id="'rg-admin-duel-share-'.$button['value']" :checked="$button['on']" wire:click="toggleDuelChoice('share_buttons', '{{ $button['value'] }}')" />
        @endforeach
    </div>
</fieldset>

<div class="rg-admin-field">
    <span class="rg-admin-label">Texts</span>
    <span class="rg-admin-games__note">Leave a text empty and players read the site’s own words, in their language. {rival}, {target}, {count} and {wins} become the rival’s name, its target, the number of rivals and the player’s wins; {percent}, the share of players the game’s result beats — where there are too few players yet, or the player is behind half of them, a text with it shows the site’s words instead.</span>
</div>
@include('filament.pages.games.flow.texts', ['columns' => array_keys($stepTexts)])
