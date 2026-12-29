{{--
    A rival of the Duel, drawn as any player is: its picture and @name, its
    place on the ladder — the last one named the boss — and its target, or
    the score it was beaten by. $state: current, next or beaten — or plain,
    a row of a card of its own, such as the challenge.
--}}
@use('App\Support\Locale\LocalNumber')
@php($state ??= 'next')
<div @class(['rg-game__rival', 'rg-game__rival--'.$state]) data-testid="game-duel-rival-{{ $rival['place'] }}">
    <x-ui.avatar :src="$rival['avatar']" :name="ltrim($rival['name'], '@')" size="xl" />
    <span class="rg-game__rival-who">
        <bdi class="rg-game__rival-name">{{ $rival['name'] }}</bdi>
        <span class="rg-game__rival-meta">{{ __('games.duel.rival_of', ['place' => LocalNumber::format($rival['place']), 'count' => LocalNumber::format($count)]) }}@if ($rival['boss']) · {{ __('games.duel.boss') }}@endif</span>
    </span>
    @if ($rival['beaten'] !== null)
        <span class="rg-game__rival-beaten">{{ __('games.duel.beaten', ['you' => LocalNumber::format($rival['beaten']['you']), 'them' => LocalNumber::format($rival['beaten']['them'])]) }}</span>
    @else
        <span class="rg-game__rival-aim">
            <span class="rg-game__aim-dots" aria-hidden="true">
                @for ($i = 0; $i < $rival['rounds']; $i++)
                    <i @class(['rg-game__aim-dot', 'rg-game__aim-dot--on' => $i < $rival['target']])></i>
                @endfor
            </span>
            {{ trans_choice('games.duel.target', $rival['target'], ['count' => LocalNumber::format($rival['target'])]) }}
        </span>
    @endif
</div>
