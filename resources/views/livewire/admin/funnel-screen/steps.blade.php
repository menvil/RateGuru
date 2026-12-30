@php
    /* The steps of a funnel as bars (FunnelReport::steps()): who got to each, who may still, and under each how long it took and how many are lost there. */
@endphp

<x-admin.ui.card flush class="rg-admin-funnel__card">
    <div class="rg-admin-funnel__card-head">
        <div class="rg-admin-funnel__card-about">
            <h3 class="rg-admin-card__title">Steps</h3>
            <p class="rg-admin-card__description">People who did the first step {{ $days['in'] }} ({{ $days['range'] }}), and how far they got {{ lcfirst($funnel['window']) }}{{ $funnel['inOrder'] ? '' : ', in any order' }}.</p>
        </div>
        <div class="rg-admin-funnel__key" aria-hidden="true">
            <span><i class="rg-admin-funnel__key-fill"></i>Got to the step</span>
            @if ($now !== null && $now->open > 0)
                <span><i class="rg-admin-funnel__key-wait"></i>Still have time</span>
            @endif
            @if ($earlier !== null)
                <span><i class="rg-admin-funnel__key-before"></i>{{ ucfirst($days['before']) }}</span>
            @endif
        </div>
    </div>
    <div class="rg-admin-funnel__columns" aria-hidden="true"><span>People at each step</span><span>People</span><span>Of the step before</span><span>Of the first</span></div>
    <ol class="rg-admin-funnel__steps" data-testid="funnel-steps">
        @if ($steps === [])
            @foreach ($names as $name)
                <li class="rg-admin-funnel__step" wire:key="funnel-step-{{ $loop->index }}" aria-busy="true">
                    <div class="rg-admin-funnel__row">
                        @include('livewire.admin.funnel-screen.step-name', ['name' => $name, 'number' => $loop->iteration, 'last' => $loop->last])
                        <span class="rg-admin-funnel__bars"><span class="rg-admin-analytics__track rg-admin-funnel__track"></span></span>
                        <span class="rg-admin-funnel__people"><x-admin.ui.skeleton width="44px" height="14px" class="rg-admin-funnel__skeleton" /></span>
                    </div>
                </li>
            @endforeach
        @endif
        @foreach ($steps as $step)
            <li @class(['rg-admin-funnel__step', 'rg-admin-funnel__step--lost' => $step['lost'] !== null]) wire:key="funnel-step-{{ $loop->index }}" data-testid="funnel-bar">
                <div class="rg-admin-funnel__row">
                    @include('livewire.admin.funnel-screen.step-name', ['name' => $step, 'number' => $step['number'], 'last' => $step['last']])
                    <span class="rg-admin-funnel__bars" aria-hidden="true">
                        <span class="rg-admin-analytics__track rg-admin-funnel__track">
                            <span @class(['rg-admin-analytics__fill', 'rg-admin-analytics__fill--strong' => $step['last']]) style="width: {{ $step['width'] }}%"></span>
                            @if ($step['waitingWidth'] > 0)
                                <span class="rg-admin-funnel__wait" style="width: {{ $step['waitingWidth'] }}%"></span>
                            @endif
                        </span>
                        @if ($step['before'] !== null)
                            <span class="rg-admin-funnel__before"><span style="width: {{ $step['before']['width'] }}%"></span></span>
                        @endif
                    </span>
                    <span class="rg-admin-funnel__people" data-testid="funnel-step-people">
                        <span class="rg-admin-sr-only">People:</span>
                        {{ $step['people'] }}
                        @if ($step['before'] !== null)
                            <small>{{ $step['before']['people'] }}</small>
                        @endif
                    </span>
                    <span class="rg-admin-funnel__kept" data-testid="funnel-step-kept">
                        <span class="rg-admin-sr-only">Of the step before:</span>
                        {{ $step['kept'] }}
                        @if ($step['before'] !== null && $step['before']['change'] !== null)
                            <small>@include('livewire.admin.funnel-screen.points', ['points' => $step['before']['change']])</small>
                        @endif
                    </span>
                    <span class="rg-admin-funnel__reached" data-testid="funnel-step-reached"><span class="rg-admin-sr-only">Of the first:</span> {{ $step['reached'] }}</span>
                </div>
                <div class="rg-admin-funnel__about">
                    @if ($step['after'] !== null)
                        <span>{{ $step['after'] }}</span>
                    @endif
                    @if ($step['waiting'] !== null)
                        <span class="rg-admin-funnel__still"><i aria-hidden="true"></i>{{ $step['waiting'] }}</span>
                    @endif
                    @if ($step['lost'] !== null)
                        <span class="rg-admin-funnel__lost" data-testid="funnel-lost"><x-admin.ui.icon name="circle-alert" :size="14" />Most people are lost here: {{ $step['lost'] }}</span>
                    @endif
                    @if (in_array($step['number'], $unfolds, true))
                        @php($open = $unfolded !== null && $unfolded['step'] === $step['number'])
                        <x-admin.ui.button variant="ghost" size="sm" :icon="$open ? 'chevron-up' : 'chevron-down'" class="rg-admin-funnel__who" id="rg-admin-funnel-unfold-{{ $step['number'] }}" aria-expanded="{{ $open ? 'true' : 'false' }}" aria-label="{{ $open ? 'Fold the game' : 'Unfold the game' }}: {{ $step['line'] }}" x-on:click="$dispatch('look-at-funnel', { inside: '{{ $open ? '' : $step['number'] }}' })" data-testid="funnel-unfold">{{ $open ? 'Fold the game' : 'Unfold the game' }}</x-admin.ui.button>
                    @endif
                    @if ($step['someone'])
                        @php($who = $step['last'] ? ($funnel['goal'] ? 'Who reached the goal' : 'Who got to the end') : 'Who stopped here')
                        {{-- Over the screen, which stays as it is: the page opens the people by its address. --}}
                        <x-admin.ui.button variant="ghost" size="sm" icon="users" class="rg-admin-funnel__who" aria-label="{{ $who }}: {{ $step['line'] }}" id="rg-admin-funnel-people-of-{{ $step['number'] }}" x-on:click="$dispatch('look-at-funnel', { people: { step: '{{ $step['number'] }}' } })" data-testid="funnel-who">{{ $who }}</x-admin.ui.button>
                    @endif
                </div>
                @if ($unfolded !== null && $unfolded['step'] === $step['number'] && in_array($step['number'], $unfolds, true))
                    @include('livewire.admin.funnel-screen.inside')
                @endif
            </li>
        @endforeach
    </ol>
</x-admin.ui.card>
