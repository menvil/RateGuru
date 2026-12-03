{{--
    The set's Personas: Content Studio Personas, each with the option it
    chose in every round, whether that matches the round's answer as the
    draft stands, and how many rounds it matches — its strength. A choice
    switches with a click; a strength chosen in the list makes the Persona's
    choices again to match that many rounds (Fill from target). Personas
    added together get strengths spread from none right to all right. Part of
    the set's draft, saved with it.
--}}
@php($table = $personaTable)
<div class="rg-admin-games__round">
    <x-admin.ui.card title="Personas" :description="'Rivals in a duel, and the results players are compared with. A Persona’s strength is how many of the '.$table['scored'].' scored rounds it matches.'">
        <x-slot:aside>
            <x-admin.ui.button size="sm" icon="plus" :disabled="$rounds === []" wire:click="openPersonas">Add Personas</x-admin.ui.button>
        </x-slot:aside>

        <div class="rg-admin-games__form">
            @if ($rounds === [])
                <x-admin.ui.empty-state icon="users" title="Add a round first">
                    Personas answer the set’s rounds: once it has one, they can join it.
                </x-admin.ui.empty-state>
            @elseif ($table['rows'] === [])
                <x-admin.ui.empty-state icon="users" title="No Personas answer this set">
                    Add Personas to give the set rivals for a duel and results for players to beat. Their strengths are spread from none right to all right; any choice can be changed by hand.
                    <x-slot:action>
                        <x-admin.ui.button size="sm" variant="primary" wire:click="openPersonas">Add Personas</x-admin.ui.button>
                    </x-slot:action>
                </x-admin.ui.empty-state>
            @else
                @if ($table['undecided'] !== [])
                    <x-admin.ui.inline-notice tone="warning">
                        {{ \Illuminate\Support\Str::plural('Round', count($table['undecided'])) }} {{ implode(', ', $table['undecided']) }} {{ count($table['undecided']) === 1 ? 'has' : 'have' }} no answer yet, so a choice there counts for nobody until {{ count($table['undecided']) === 1 ? 'it has' : 'they have' }} one.
                    </x-admin.ui.inline-notice>
                @endif

                @if ($table['unanswered'] > 0)
                    <x-admin.ui.inline-notice tone="warning">
                        {{ $table['unanswered'] }} {{ \Illuminate\Support\Str::plural('Persona', $table['unanswered']) }} {{ $table['unanswered'] === 1 ? 'has' : 'have' }} a round without a choice. Choose one, or pick a strength to fill every round.
                    </x-admin.ui.inline-notice>
                @endif

                <div class="rg-admin-games__personas-scroll">
                    <div class="rg-admin-games__personas" role="table" aria-label="Personas’ choices" style="--rg-admin-games-persona-rounds: {{ max(1, count($table['rounds'])) }}">
                        <div class="rg-admin-games__personas-row rg-admin-games__personas-row--head" role="row">
                            <span class="rg-admin-games__personas-cell" role="columnheader">Persona</span>
                            @foreach ($table['rounds'] as $round)
                                <span class="rg-admin-games__personas-cell rg-admin-games__personas-cell--round" role="columnheader" title="{{ $round['name'] }}">
                                    <span>{{ $round['number'] }}</span>
                                    <span class="rg-admin-games__personas-answer">{{ ! $round['scored'] ? 'no points' : ($round['answer'] ?? '?') }}</span>
                                </span>
                            @endforeach
                            <span class="rg-admin-games__personas-cell" role="columnheader">Matches</span>
                            <span class="rg-admin-games__personas-cell" role="columnheader">Strength</span>
                            <span class="rg-admin-games__personas-cell" role="columnheader"><span class="rg-admin-sr-only">Remove</span></span>
                        </div>

                        @foreach ($table['rows'] as $row)
                            <div class="rg-admin-games__personas-row" role="row" wire:key="persona-{{ $row['id'] }}">
                                <span class="rg-admin-games__personas-cell rg-admin-games__personas-who" role="rowheader">
                                    <span class="rg-admin-avatar" aria-hidden="true">
                                        @if ($row['avatar'] !== null)
                                            <img src="{{ $row['avatar'] }}" alt="" class="rg-admin-avatar__image" loading="lazy" />
                                        @else
                                            {{ $row['initials'] }}
                                        @endif
                                    </span>
                                    <span class="rg-admin-games__personas-name">
                                        {{ $row['name'] }}
                                        @if ($row['problem'] !== null)
                                            <span class="rg-admin-games__status rg-admin-games__status--issue"><x-admin.ui.icon name="circle-alert" :size="12" />{{ $row['problem'] }}</span>
                                        @endif
                                        @if ($row['error'] !== null)
                                            <span class="rg-admin-games__status rg-admin-games__status--issue" role="alert"><x-admin.ui.icon name="circle-alert" :size="12" />{{ $row['error'] }} Remove it to save the set.</span>
                                        @endif
                                    </span>
                                </span>
                                @foreach ($row['cells'] as $index => $cell)
                                    <span class="rg-admin-games__personas-cell rg-admin-games__personas-cell--round" role="cell">
                                        <button
                                            type="button"
                                            @class([
                                                'rg-admin-games__pick',
                                                'rg-admin-games__pick--hit' => $cell['hit'] === true,
                                                'rg-admin-games__pick--miss' => $cell['hit'] === false,
                                                'rg-admin-games__pick--empty' => $cell['pick'] === null,
                                            ])
                                            wire:click="togglePick({{ $row['id'] }}, '{{ $cell['key'] }}')"
                                            aria-label="{{ $row['name'] }}, round {{ $index + 1 }}: {{ $cell['pick'] ?? 'no choice' }}{{ $cell['hit'] === true ? ', matches' : ($cell['hit'] === false ? ', misses' : '') }}. Switch the choice."
                                        >{{ $cell['pick'] ?? '–' }}</button>
                                    </span>
                                @endforeach
                                <span class="rg-admin-games__personas-cell rg-admin-games__personas-matches" role="cell">{{ $row['matches'] }} / {{ $table['decided'] }}</span>
                                <span class="rg-admin-games__personas-cell" role="cell">
                                    <select class="rg-admin-games__select rg-admin-games__personas-strength" aria-label="Strength of {{ $row['name'] }}: rounds it matches" wire:change="setStrength({{ $row['id'] }}, $event.target.value)">
                                        @for ($target = 0; $target <= $table['decided']; $target++)
                                            <option value="{{ $target }}" @selected($target === $row['matches'])>{{ $target }} right</option>
                                        @endfor
                                    </select>
                                </span>
                                <span class="rg-admin-games__personas-cell" role="cell">
                                    <x-admin.ui.icon-button icon="x" :label="'Remove '.$row['name']" size="sm" wire:click="removePersona({{ $row['id'] }})" />
                                </span>
                            </div>
                        @endforeach
                    </div>
                </div>

                <p class="rg-admin-games__note">{{ count($table['rows']) }} of at most {{ $mostPersonas }} Personas. A choice matches when it is the round’s answer: the correct option, or the crowd’s pick as the votes stand now.</p>
            @endif
        </div>
    </x-admin.ui.card>
</div>
