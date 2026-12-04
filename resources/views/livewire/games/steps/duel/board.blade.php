{{-- A fight's score: the player's matches against the rival's target. --}}
<div class="rg-game__duel-board" data-testid="game-duel-board">
    <span class="rg-game__duel-side">
        <x-ui.avatar :name="__('games.duel.you')" size="2xl" />
        <span class="rg-game__rival-name">{{ __('games.duel.you') }}</span>
    </span>
    <span class="rg-game__duel-score" aria-label="{{ __('games.duel.score', ['you' => $outcome['you'], 'rival' => $rival['name'] ?? '', 'them' => $outcome['them']]) }}">{{ $outcome['you'] }} : {{ $outcome['them'] }}</span>
    <span class="rg-game__duel-side">
        <x-ui.avatar :src="$rival['avatar'] ?? null" :name="ltrim($rival['name'] ?? '', '@')" size="2xl" />
        <bdi class="rg-game__rival-name">{{ $rival['name'] ?? '' }}</bdi>
    </span>
</div>
