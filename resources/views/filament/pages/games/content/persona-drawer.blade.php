{{--
    Add Personas (OVL-02): active Content Studio Personas not on the set yet,
    found by search and ticked, or a number of them at random. Those added
    get strengths spread from none right to all right, as the set's answers
    stand; the editor changes any choice afterwards. Part of the set's draft.
--}}
<x-admin.ui.drawer id="rg-admin-game-personas" title="Add Personas" :subtitle="$personaPicker['room'].' more can join this set'" wide x-on:dismiss="$wire.closePersonas()">
    <div class="rg-admin-games__form">
        <div class="rg-admin-games__personas-random">
            <x-admin.ui.number-stepper label="At random" id="rg-admin-personas-random" :value="$randomPersonas" :min="1" :max="max(1, $personaPicker['room'])" unit="Personas" wire:model.live="randomPersonas" />
            <x-admin.ui.button size="sm" icon="shuffle" :disabled="$personaPicker['room'] === 0" wire:click="addRandomPersonas">Add at random</x-admin.ui.button>
        </div>

        <x-admin.ui.search-field placeholder="Search Personas" label="Search Personas" name="persona-search" id="rg-admin-personas-search" :value="$personaSearch" wire:model.live.debounce.300ms="personaSearch" clearable />

        @if ($personaPicker['choices'] === [])
            <p class="rg-admin-games__note">{{ $personaSearch === '' ? 'Every active Persona is on this set already.' : 'No active Persona matches the search.' }}</p>
        @else
            <ul class="rg-admin-games__persona-choices" aria-label="Personas to add">
                @foreach ($personaPicker['choices'] as $choice)
                    <li class="rg-admin-games__persona-choice" wire:key="persona-choice-{{ $choice['id'] }}">
                        <span class="rg-admin-avatar" aria-hidden="true">
                            @if ($choice['avatar'] !== null)
                                <img src="{{ $choice['avatar'] }}" alt="" class="rg-admin-avatar__image" loading="lazy" />
                            @else
                                {{ $choice['initials'] }}
                            @endif
                        </span>
                        <x-admin.ui.checkbox :label="$choice['name']" :id="'rg-admin-persona-choice-'.$choice['id']" value="{{ $choice['id'] }}" wire:model.live="personaChoice" />
                    </li>
                @endforeach
            </ul>
        @endif
    </div>

    @if ($personaPicker['over'] !== null)
        <x-admin.ui.inline-notice tone="warning" data-testid="game-personas-over-room">{{ $personaPicker['over'] }}</x-admin.ui.inline-notice>
    @endif

    <x-slot:footer>
        <x-admin.ui.button x-on:click="dismiss()">Cancel</x-admin.ui.button>
        <x-admin.ui.button variant="primary" :disabled="$personaChoice === [] || count($personaChoice) > $personaPicker['room']" wire:click="addChosenPersonas">Add {{ count($personaChoice) > 0 ? count($personaChoice).' ' : '' }}{{ \Illuminate\Support\Str::plural('Persona', max(1, count($personaChoice))) }}</x-admin.ui.button>
    </x-slot:footer>
</x-admin.ui.drawer>
