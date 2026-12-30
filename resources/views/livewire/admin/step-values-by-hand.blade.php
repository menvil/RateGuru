@php
    /*
     * Traffic sources → Value: the steps whose worth is set by hand, of every
     * game (StepValuesByHand), a line each with what is set, when it counts
     * and the note kept with it; and one form, for the value added or
     * changed, which takes the focus as it opens and gives it back to the
     * button that adds one. A game's Value tab leads here with the step to
     * open.
     */
    $wrong = fn (string $field): string => $errors->has($field) ? 'aria-invalid="true" aria-describedby="by-hand-'.$field.'-error"' : '';
@endphp

<section class="rg-admin-games__value-card rg-admin-by-hand" id="traffic-value-by-hand" data-testid="values-by-hand"
    x-data x-on:step-by-hand-closed.window="requestAnimationFrame(() => $el.querySelector('[data-testid=values-by-hand-add]')?.focus())"
    @if ($open !== '') x-init="$nextTick(() => $el.scrollIntoView({ block: 'start' }))" @endif>
    <header class="rg-admin-traffic__perf-head">
        <div class="rg-admin-games__value-card-head">
            <h3 class="rg-admin-games__value-card-title">Values set by hand</h3>
            <p class="rg-admin-games__note">For a new game or a new step, before enough accounts came to count its worth: the value stands in always, or while a slice has fewer than 30 accounts. It wins over the worth worked out, for every source, device and country of the game. An account and a sign-in have their prices above instead.</p>
        </div>
        @unless ($editing)
            <x-admin.ui.button size="sm" icon="plus" wire:click="add" data-testid="values-by-hand-add">Set a step</x-admin.ui.button>
        @endunless
    </header>

    @if ($editing)
        <form class="rg-admin-by-hand__form" wire:submit="save" wire:key="by-hand-form-{{ $changing ?? 'new' }}" data-testid="values-by-hand-form"
            x-data x-init="$nextTick(() => { $el.scrollIntoView({ block: 'nearest' }); $el.querySelector('select:not([disabled]), input')?.focus({ preventScroll: true }); })">
            @if ($of !== null)
                <p class="rg-admin-by-hand__of">{{ $of }}</p>
                @error('step')<p class="rg-admin-games__note rg-admin-games__note--danger" role="alert">{{ $message }}</p>@enderror
            @else
                <label class="rg-admin-field">
                    <span class="rg-admin-label">Game</span>
                    <select class="rg-admin-games__select" wire:model.live="game" aria-label="Game" {!! $wrong('game') !!}>
                        <option value="">Choose a game</option>
                        @foreach ($games as $id => $title)
                            <option value="{{ $id }}">{{ $title }}</option>
                        @endforeach
                    </select>
                    @error('game')<span id="by-hand-game-error" class="rg-admin-games__note rg-admin-games__note--danger">{{ $message }}</span>@enderror
                </label>
                <label class="rg-admin-field">
                    <span class="rg-admin-label">Step</span>
                    <select class="rg-admin-games__select" wire:model.live="step" wire:key="by-hand-steps-{{ $game }}" aria-label="Step" {!! $wrong('step') !!} @disabled($steps === [])>
                        <option value="">{{ $steps === [] ? 'Choose the game first' : 'Choose a step' }}</option>
                        @foreach ($steps as $key => $name)
                            <option value="{{ $key }}">{{ $name }}</option>
                        @endforeach
                    </select>
                    @error('step')<span id="by-hand-step-error" class="rg-admin-games__note rg-admin-games__note--danger">{{ $message }}</span>@enderror
                </label>
            @endif
            <label class="rg-admin-field rg-admin-by-hand__amount">
                <span class="rg-admin-label">Worth</span>
                <span class="rg-admin-by-hand__money">
                    <span aria-hidden="true">$</span>
                    <input type="text" inputmode="decimal" class="rg-admin-input" aria-label="Worth in dollars" wire:model="value" autocomplete="off" {!! $wrong('value') !!} />
                </span>
                @error('value')<span id="by-hand-value-error" class="rg-admin-games__note rg-admin-games__note--danger">{{ $message }}</span>@enderror
            </label>
            <div class="rg-admin-field">
                <span class="rg-admin-label">When</span>
                <x-admin.ui.segmented label="When" :options="['always' => 'Always', 'thin' => 'Under 30 accounts']" :value="$mode" wire:model="mode" wire:key="by-hand-mode-{{ $changing ?? 'new' }}" compact />
            </div>
            <label class="rg-admin-field rg-admin-by-hand__note-field">
                <span class="rg-admin-label">Note</span>
                <input type="text" class="rg-admin-input" maxlength="200" placeholder="Why, for whoever reads it later" aria-label="Note" wire:model="note" autocomplete="off" {!! $wrong('note') !!} />
                @error('note')<span id="by-hand-note-error" class="rg-admin-games__note rg-admin-games__note--danger">{{ $message }}</span>@enderror
            </label>
            <div class="rg-admin-traffic__rule-actions rg-admin-by-hand__actions">
                <x-admin.ui.button size="sm" variant="primary" type="submit">Save</x-admin.ui.button>
                <x-admin.ui.button size="sm" wire:click="cancel">Cancel</x-admin.ui.button>
                @if ($worked !== null)<span class="rg-admin-games__note" data-testid="values-by-hand-worked">Worked out from the traffic: {{ \App\Support\Traffic\Money\TrafficMoney::fine($worked) }}, every source, device and country.</span>@endif
            </div>
        </form>
    @endif

    @if ($rows === [])
        @unless ($editing)
            <p class="rg-admin-games__note">None: every step is worth what is worked out for it.</p>
        @endunless
    @else
        <ul class="rg-admin-by-hand__list">
            @foreach ($rows as $row)
                <li class="rg-admin-by-hand__row" wire:key="by-hand-{{ $row['id'] }}" data-testid="value-by-hand">
                    <span class="rg-admin-by-hand__step">
                        <span class="rg-admin-games__value-step-name">{{ $row['name'] }}</span>
                        <span class="rg-admin-games__note">@if ($row['href'] !== null)<a class="rg-admin-link rg-admin-link--quiet" href="{{ $row['href'] }}">{{ $row['game'] }}</a>@endif{{ $row['by'] === '' ? '' : ' · '.$row['by'] }}</span>
                        @if ($row['note'] !== null)<span class="rg-admin-by-hand__note">{{ $row['note'] }}</span>@endif
                    </span>
                    <span class="rg-admin-by-hand__worth">
                        <strong>{{ $row['value'] }}</strong>
                        <span class="rg-admin-games__note">{{ $row['mode'] }}</span>
                    </span>
                    <span class="rg-admin-by-hand__tools">
                        <x-admin.ui.icon-button icon="pencil" label="Change {{ $row['name'] }} of {{ $row['game'] }}" size="sm" wire:click="change({{ $row['id'] }})" />
                        <x-admin.ui.icon-button icon="trash-2" label="Take off the value of {{ $row['name'] }} of {{ $row['game'] }}" variant="ghost" size="sm" wire:click="remove({{ $row['id'] }})" />
                    </span>
                </li>
            @endforeach
        </ul>
    @endif
</section>
