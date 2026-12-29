{{--
    The Duel's challenge on the result: the ladder's first rival, its target
    and the button that takes the player into the Duel (acceptDuel). Going
    on from the result without it passes the Duel by.
--}}
<section class="rg-game__card rg-game__card--hot rg-game__duel-challenge" data-testid="game-duel-challenge">
    <p class="rg-game__eyebrow">{{ __('games.duel.challenge_eyebrow', ['place' => 1, 'count' => \App\Support\Locale\LocalNumber::format($challenge['count'])]) }}</p>
    @include('livewire.games.steps.duel.rival', ['rival' => $challenge['rival'], 'count' => $challenge['count'], 'state' => 'plain'])
    <h2 class="rg-game__title rg-game__title--sm" {{ $challenge['title']->dir() }}>{{ $challenge['title'] }}</h2>
    @unless ($challenge['text']->isEmpty())
        <p class="rg-game__note" {{ $challenge['text']->dir() }}>{{ $challenge['text'] }}</p>
    @endunless
    <button type="button" class="rg-game__button rg-game__button--primary rg-game__button--wide" wire:click="acceptDuel" wire:loading.attr="disabled" data-testid="game-duel-accept">
        <span><bdi>{{ $challenge['button'] }}</bdi> <span class="rg-mirror-rtl" aria-hidden="true">→</span></span>
    </button>
</section>
