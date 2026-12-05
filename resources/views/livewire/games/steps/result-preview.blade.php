{{--
    Result Preview: the player's numbers as the headline and the teaser under
    it, or, with partial score off, the teaser in the headline's place, on
    one line — each a game headline (x-games.headline); then the result
    itself kept back behind a lock until the way on. Asking an anonymous
    visitor for an account before the result, the way on is the sign-up
    itself, drawn short — Google, Facebook, then Continue with email — under
    a prompt, with Not now to see the result anyway while the step offers
    it; without it the result waits for an account. A preview draws it as
    set, and takes a sign-up there as done (PreviewGame::signUp), so the
    steps after can be seen. A signed-in player
    never stands here then: the result is theirs at once (GameFlowRunner).
--}}
@use('App\Support\Games\Play\StepText')
@php
    $asks = $data['signup'] !== null;
    $prompt = ($texts['notice'] ?? '') !== '' ? $shown['notice'] : StepText::own(__('games.play.result_signup_prompt'));
    $notNow = ($texts['secondary_label'] ?? '') !== '' ? $shown['secondary_label'] : StepText::own(__('games.play.result_not_now'));
@endphp
<section class="rg-game__card" data-testid="game-step-result_preview">
    @if ((bool) ($data['settings']['show_partial'] ?? true))
        <x-games.headline :text="$shown['title']" />
        @if (($texts['body'] ?? '') !== '')
            <p class="rg-game__lead" {{ $shown['body']->dir() }}>{{ $shown['body'] }}</p>
        @endif
    @else
        @php($teaser = ($texts['body'] ?? '') !== '' ? $shown['body'] : $shown['title'])
        <div class="rg-game__line">
            <x-games.headline :text="$teaser" />
        </div>
    @endif
    <div class="rg-game__locked" aria-hidden="true">
        <x-ui.icon name="lock" class="size-7" />
        <span class="rg-game__locked-line"></span>
        <span class="rg-game__locked-line rg-game__locked-line--short"></span>
    </div>
    @if ($asks)
        <p class="rg-game__signup-title" {{ $prompt->dir() }} data-testid="game-preview-signup-prompt">{{ $prompt }}</p>
        @include('livewire.games.steps.signup', [
            'signup' => $data['signup'],
            'preview' => $data['preview'],
            'stepKey' => $data['stepKey'],
            'intro' => false,
        ])
        @if ((bool) ($data['settings']['not_now'] ?? true))
            <button type="button" class="rg-game__link" wire:click="continue" wire:loading.attr="disabled" data-testid="game-continue">{{ $notNow->inline() }}</button>
        @endif
    @else
        <button type="button" class="rg-game__button rg-game__button--primary rg-game__button--wide" wire:click="continue" wire:loading.attr="disabled" data-testid="game-continue">{{ $shown['button_label']->inline() }}</button>
    @endif
</section>
