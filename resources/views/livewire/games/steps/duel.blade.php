{{--
    Duel: the screen the attempt's fights lead to (DuelPlayView) — the ladder
    with its rivals, a fight drawn as the game's round is with the rival's
    pick in its reveal, the fight won or lost with each pair as both played
    it, the gate a guest meets on the way to the rival behind it, and the
    ladder beaten. A guest's save block sits on the screens the step asks for
    it on. Continue goes on from the Duel to the next step of the flow.
--}}
@use('App\Support\Locale\LocalNumber')
@php
    $duel = $data['duel'];
    $count = count($duel['rivals'] ?? []);
    $texts = $duel['texts'] ?? [];
@endphp
@if ($duel === null)
    <section class="rg-game__card" data-testid="game-step-duel">
        <button type="button" class="rg-game__button rg-game__button--primary rg-game__button--wide" wire:click="continue" wire:loading.attr="disabled" data-testid="game-continue">{{ __('games.play.continue') }}</button>
    </section>
@elseif ($duel['phase'] === 'round')
    <section class="rg-game__duel rg-game__duel--fight" data-testid="game-step-duel" data-duel-phase="round">
        <div class="rg-game__duel-vs" aria-label="{{ __('games.duel.score', ['you' => $duel['fight']['score']['you'], 'rival' => $duel['fight']['rival']['name'] ?? '', 'them' => $duel['fight']['score']['them']]) }}">
            <span class="rg-game__duel-side"><x-ui.avatar :name="__('games.duel.you')" size="base" /><span>{{ __('games.duel.you') }}</span></span>
            <span class="rg-game__duel-score rg-game__duel-score--small" aria-hidden="true">{{ $duel['fight']['score']['you'] }} : {{ $duel['fight']['score']['them'] }}</span>
            <span class="rg-game__duel-side rg-game__duel-side--end"><bdi>{{ $duel['fight']['rival']['name'] ?? '' }}</bdi><x-ui.avatar :src="$duel['fight']['rival']['avatar'] ?? null" :name="ltrim($duel['fight']['rival']['name'] ?? '', '@')" size="base" /></span>
        </div>
        @include('livewire.games.steps.game', ['data' => [...$data, 'round' => $duel['fight'], 'settings' => $duel['roundSettings']]])
    </section>
@else
    <section class="rg-game__duel" data-testid="game-step-duel" data-duel-phase="{{ $duel['phase'] }}">
        @switch($duel['phase'])
            @case('ladder')
                <div class="rg-game__duel-head">
                    <p class="rg-game__eyebrow">{{ trans_choice('games.duel.ladder_eyebrow', $count, ['count' => LocalNumber::format($count)]) }}</p>
                    <h1 class="rg-game__title" {{ $texts['ladder_title']->dir() }}>{{ $texts['ladder_title'] }}</h1>
                    {{-- It speaks of fights after fights and a boss at the end: a ladder of one rival has neither. --}}
                    @if ($count > 1)
                        <p class="rg-game__lead" data-testid="game-duel-ladder-text">{{ __('games.duel.ladder_text') }}</p>
                    @endif
                </div>
                <ol class="rg-game__ladder" aria-label="{{ trans_choice('games.duel.ladder_eyebrow', $count, ['count' => LocalNumber::format($count)]) }}">
                    @foreach ($duel['rivals'] as $rival)
                        <li>@include('livewire.games.steps.duel.rival', ['rival' => $rival, 'count' => $count, 'state' => $rival['beaten'] !== null ? 'beaten' : ($duel['at'] === $rival['place'] ? 'current' : 'next')])</li>
                    @endforeach
                </ol>
                @break

            @case('won')
            @case('lost')
            @case('champion')
                <div class="rg-game__duel-head rg-game__duel-head--center">
                    <p class="rg-game__eyebrow">{{ __('games.duel.rival_of', ['place' => LocalNumber::format($duel['rival']['place'] ?? 1), 'count' => LocalNumber::format($count)]) }}</p>
                    @php($title = $texts[['won' => 'win_title', 'lost' => 'lose_title', 'champion' => 'champion_title'][$duel['phase']]])
                    <h1 class="rg-game__title rg-game__title--verdict" {{ $title->dir() }} data-testid="game-duel-title">{{ $title }}</h1>
                    @if ($duel['phase'] === 'champion')
                        <p class="rg-game__lead" {{ $texts['champion_text']->dir() }}>{{ $texts['champion_text'] }}</p>
                    @endif
                </div>
                <div class="rg-game__card rg-game__duel-result">
                    @include('livewire.games.steps.duel.board', ['outcome' => $duel['outcome'], 'rival' => $duel['rival']])
                    @if ($duel['phase'] === 'lost')
                        <table class="rg-game__duel-pairs" data-testid="game-duel-pairs">
                            <thead><tr><th scope="col">{{ __('games.duel.pair') }}</th><th scope="col">{{ __('games.duel.you') }}</th><th scope="col"><bdi>{{ $duel['rival']['name'] ?? '' }}</bdi></th></tr></thead>
                            <tbody>
                                @foreach ($duel['outcome']['rows'] as $row)
                                    <tr>
                                        <th scope="row">{{ $row['pair'] }}</th>
                                        @foreach ([$row['you'], $row['them']] as $matched)
                                            <td>
                                                @if ($matched === null)
                                                    <span class="rg-game__duel-mark">–</span>
                                                @else
                                                    <span @class(['rg-game__duel-mark', 'rg-game__duel-mark--hit' => $matched, 'rg-game__duel-mark--miss' => ! $matched]) aria-label="{{ $matched ? __('games.duel.matched') : __('games.duel.missed') }}"><x-ui.icon :name="$matched ? 'check' : 'x'" class="size-4" /></span>
                                                @endif
                                            </td>
                                        @endforeach
                                    </tr>
                                @endforeach
                            </tbody>
                        </table>
                    @endif
                </div>
                @if ($duel['title'] !== null)
                    {{-- The title the fight won on its set, drawn as a game's result is: its description large, the card it goes out as, the ways to share it. --}}
                    <section class="rg-game__result-card" data-testid="game-duel-title-card">
                        @if ($duel['title']['description'] !== '')
                            <x-games.headline :text="$duel['title']['description']" as="p" size="result" data-testid="game-duel-title-description" />
                        @endif
                        <x-games.result-card :game="$game['title']" :name="$duel['title']['name']" :icon="$duel['title']['icon']" :picture="$duel['title']['image'] ?? $game['cover']" as="h2" name-testid="game-duel-title-name">
                            <span class="rg-game__share-card-line" data-testid="game-duel-title-score">{{ $duel['title']['score'] }} · <span class="rg-game__share-card-host" dir="auto">{{ $duel['title']['byline'] }}</span></span>
                        </x-games.result-card>
                        @if ($duel['title']['ways'] !== [])
                            @include('livewire.games.steps.share-buttons', ['share' => $duel['title']['share'], 'ways' => $duel['title']['ways'], 'counter' => 'sharedTitle'])
                        @endif
                    </section>
                @endif
                @if ($duel['phase'] === 'won' && $duel['next'] !== null)
                    @include('livewire.games.steps.duel.rival', ['rival' => $duel['next'], 'count' => $count, 'state' => 'current'])
                @endif
                @break

            @case('gate')
                <div class="rg-game__duel-head">
                    {{-- The gate stands before the boss, or before an earlier rival where the step says so. --}}
                    <p class="rg-game__eyebrow">{{ ($duel['next']['boss'] ?? false) ? __('games.duel.gate_eyebrow') : __('games.duel.rival_of', ['place' => LocalNumber::format($duel['next']['place'] ?? 1), 'count' => LocalNumber::format($count)]) }}</p>
                    <h1 class="rg-game__title rg-game__title--sm" {{ $texts['gate_title']->dir() }} data-testid="game-duel-title">{{ $texts['gate_title'] }}</h1>
                </div>
                @if ($duel['next'] !== null)
                    @include('livewire.games.steps.duel.rival', ['rival' => $duel['next'], 'count' => $count, 'state' => 'current'])
                @endif
                @unless ($texts['gate_text']->isEmpty())
                    <p class="rg-game__note" {{ $texts['gate_text']->dir() }}>{{ $texts['gate_text'] }}</p>
                @endunless
                @break
        @endswitch

        @if ($duel['save'] !== null)
            {{-- The gate's own title and line head the screen: its save block needs none of its own. --}}
            @include('livewire.games.steps.duel.save', ['save' => $duel['save'], 'title' => $duel['phase'] === 'gate' ? null : $texts['save_title'], 'text' => $duel['phase'] === 'gate' ? null : $texts['save_text'], 'stepKey' => $data['stepKey'], 'preview' => $data['preview']])
        @endif

        <div class="rg-game__actions rg-game__actions--stack">
            @switch($duel['phase'])
                @case('ladder')
                    <button type="button" class="rg-game__button rg-game__button--primary rg-game__button--wide" wire:click="fight" wire:loading.attr="disabled" data-testid="game-duel-fight">
                        <span>{{ __('games.duel.fight_button', ['rival' => $duel['rival']['name'] ?? '']) }} <span class="rg-mirror-rtl" aria-hidden="true">→</span></span>
                    </button>
                    @break
                @case('won')
                    <button type="button" class="rg-game__button rg-game__button--primary rg-game__button--wide" wire:click="fight" wire:loading.attr="disabled" data-testid="game-duel-next">
                        <span><bdi>{{ $texts['next_button'] }}</bdi> <span class="rg-mirror-rtl" aria-hidden="true">→</span></span>
                    </button>
                    @break
                @case('lost')
                    @if ($duel['rematchesLeft'] !== null && $duel['rematchesLeft'] > 0)
                        <p class="rg-game__note rg-game__note--center">{{ trans_choice('games.duel.rematches_left', $duel['rematchesLeft'], ['count' => LocalNumber::format($duel['rematchesLeft'])]) }}</p>
                        <button type="button" class="rg-game__button rg-game__button--primary rg-game__button--wide" wire:click="rematch" wire:loading.attr="disabled" data-testid="game-duel-rematch">
                            <span><bdi>{{ $texts['rematch_button'] }}</bdi> <span class="rg-mirror-rtl" aria-hidden="true">→</span></span>
                        </button>
                    @endif
                    @break
                @case('gate')
                    @if ($duel['gateSkips'])
                        <button type="button" class="rg-game__link" wire:click="skipGate" wire:loading.attr="disabled" data-testid="game-duel-gate-skip"><bdi>{{ $texts['gate_skip'] }}</bdi></button>
                    @else
                        <p class="rg-game__note rg-game__note--center" data-testid="game-duel-gate-account-only">{{ \App\Support\Locale\IsolatedTranslation::line('games.duel.gate_account_only', ['rival' => $duel['next']['name'] ?? '']) }}</p>
                    @endif
                    @break
            @endswitch
            @if ($duel['phase'] !== 'gate' || ! $duel['gateSkips'])
                <button type="button" @class(['rg-game__button rg-game__button--wide', 'rg-game__button--primary' => in_array($duel['phase'], ['champion'], true) || ($duel['phase'] === 'lost' && ! ($duel['rematchesLeft'] > 0))]) wire:click="continue" wire:loading.attr="disabled" data-testid="game-continue">{{ __('games.duel.continue') }}</button>
            @endif
        </div>
    </section>
@endif
