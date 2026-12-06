{{--
    Full Result keeping the result from a guest until they sign up: the
    step's own headline with the player's numbers under it, or the numbers
    alone, or the site's line, as the headline; the result's
    place locked, the profile's name in it where the step shows that, the prompt and the sign-up drawn short — Google, Facebook,
    then Continue with email — and then what the step offers meanwhile under
    its "Not now?", in its order: the Duel's challenge, a post to rate, the
    feed, playing again, each drawn as the result draws it. Last, when the
    step lets them, the result without an account: Not now, which shows it
    here and keeps it theirs on this attempt. Signing up or logging in
    brings the page back with the card open, their name on it. Where the
    step asks for it, Google offers its sign-in card by itself, too.
--}}
@php($locked = $data['locked'])
<section class="rg-game__card" data-testid="game-step-full_result" data-result-locked>
    <x-games.headline :text="$locked['headline']" data-testid="game-locked-headline" />
    @if ($locked['score'] !== null)
        <p class="rg-game__lead" {{ $locked['score']->dir() }} data-testid="game-locked-score">{{ $locked['score'] }}</p>
    @endif
    {{-- The card's place, locked: the profile's name in it where the step shows that before sign-up, the rest still hidden. --}}
    <div class="rg-game__locked" @if ($locked['profile'] === null) aria-hidden="true" @endif>
        <x-ui.icon name="lock" class="size-7" aria-hidden="true" />
        @if ($locked['profile'] !== null)
            <p class="rg-game__locked-profile" {{ \App\Support\Locale\WrittenText::dir($locked['profile']) }} data-testid="game-locked-profile">{{ $locked['profile'] }}</p>
        @else
            <span class="rg-game__locked-line"></span>
        @endif
        <span class="rg-game__locked-line rg-game__locked-line--short" aria-hidden="true"></span>
    </div>
    @if ($data['signup'] !== null)
        @if ($locked['googleCard'])
            {{-- Google's sign-in card, offered by itself (google-sign-in.js): a sign-in through it counts as a press on the sign-up's Google does, and comes back to this page. --}}
            <div hidden wire:ignore data-google-sign-in-card="{{ json_encode([\App\Support\Auth\AuthSurfaceContext::SURFACE_FIELD => \App\Support\Auth\AuthSurfaceContext::EMBEDDED, \App\Support\Auth\AuthSurfaceContext::MODE_FIELD => \App\Enums\AuthModalMode::Register->value, \App\Support\Auth\AuthSurfaceContext::RETURN_FIELD => $data['signup']['returnTo']]) }}" data-google-sign-in-count="{{ json_encode(['google', ...(($data['signup']['screen'] ?? null) !== null ? [$data['signup']['screen']] : [])]) }}" data-testid="game-locked-google-card"></div>
        @endif
        <p class="rg-game__signup-title" {{ $locked['prompt']->dir() }} data-testid="game-locked-prompt">{{ $locked['prompt'] }}</p>
        @include('livewire.games.steps.signup', [
            'signup' => $data['signup'],
            'preview' => $data['preview'],
            'stepKey' => $data['stepKey'],
            'intro' => false,
        ])
    @endif
    @if ($locked['offers'] !== [])
        <p class="rg-game__signup-or" {{ $locked['more']->dir() }} data-testid="game-locked-more">{{ $locked['more'] }}</p>
        @foreach ($locked['offers'] as $offer)
            @switch ($offer['kind'])
                @case('duel')
                    @include('livewire.games.steps.duel.challenge', ['challenge' => $data['duel']])
                    @break
                @case('post')
                    @include('livewire.games.steps.onward', ['onward' => $offer['onward'], 'go' => "takeOffer('post')", 'goTestid' => 'game-offer-post'])
                    @break
                @case('feed')
                    <button type="button" class="rg-game__button rg-game__button--wide" wire:click="takeOffer('feed')" wire:loading.attr="disabled" data-testid="game-offer-feed"><span>{{ $offer['button']->inline() }} <span class="rg-mirror-rtl" aria-hidden="true">→</span></span></button>
                    @break
                @case('replay')
                    <button type="button" class="rg-game__link" wire:click="replay" data-testid="game-replay">{{ __('games.play.play_again') }}</button>
                    @break
            @endswitch
        @endforeach
    @endif
    @if ($locked['notNow'] !== null)
        <button type="button" class="rg-game__link" wire:click="revealResult" wire:loading.attr="disabled" data-testid="game-reveal-result">{{ $locked['notNow']->inline() }}</button>
    @endif
</section>
