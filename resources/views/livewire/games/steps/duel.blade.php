{{--
    Duel: the ladder's screens are not drawn yet, so a version can't be
    published with this step (GamePublishReadiness); only a preview of a
    draft flow reaches it, and goes on past it.
--}}
<section class="rg-game__card" data-testid="game-step-{{ $data['type'] }}">
    <button type="button" class="rg-game__button rg-game__button--primary rg-game__button--wide" wire:click="continue" wire:loading.attr="disabled" data-testid="game-continue">{{ __('games.play.continue') }}</button>
</section>
