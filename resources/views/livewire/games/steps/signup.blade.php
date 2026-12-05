{{--
    The sign-up set into the result for an anonymous visitor, in two short
    steps instead of the site's whole form. First a provider, one tap — or
    the email, or logging in instead; then, in the same place, a name and one
    password the visitor can show to check it, which the site's registration
    takes as its confirmation too. It posts to that registration and comes
    back to the game, where the attempt becomes the new account's; a failed
    one comes back on the step its first error belongs to. Once drawn, the
    block is the browser's (wire:ignore): what was typed outlasts the page's
    own requests. A preview signs nobody up.

    The Registration step sets it in under its own title (intro false), with
    its own button for the account and its own log-in link, or none.

    The save block — on the result of a version with a Duel, and on the
    Duel's own screens — is the same sign-up drawn shorter: the providers and
    an Email button, which opens the email form in place. Its clicks count the
    screen it stands on (signup.screen) along with the way chosen. Result
    Preview, asking before the result, draws it as short (signup.folded), its
    button reading Continue with email; it counts no screen.
--}}
@use('App\Enums\AuthModalMode')
@use('App\Support\Auth\AuthSurfaceContext')
@use('Illuminate\Support\Js')
@use('Illuminate\Support\MessageBag')
@php
    $intro ??= true;
    $submitLabel ??= __('games.play.create_account');
    // Null: the site's own "Already have an account? Log in"; empty: none.
    $loginLabel ??= null;
    $failed = old(AuthSurfaceContext::SURFACE_FIELD) === AuthSurfaceContext::EMBEDDED;
    $bag = $failed ? $errors->getBag(AuthSurfaceContext::ERROR_BAG) : new MessageBag;
    $step = $failed && ! $bag->has('email') ? 'details' : 'email';
    $screen = $signup['screen'] ?? null;
    $folded = (bool) ($signup['folded'] ?? false);
    $compact = $screen !== null || $folded;
    // The save block opens the email form on its Email button; a failed sign-up comes back with it open.
    $mail = ! $compact || $failed;
    $counted = $screen !== null ? ', '.Js::from($screen) : '';
    $origin = [
        AuthSurfaceContext::SURFACE_FIELD => AuthSurfaceContext::EMBEDDED,
        AuthSurfaceContext::MODE_FIELD => AuthModalMode::Register->value,
        AuthSurfaceContext::RETURN_FIELD => $signup['returnTo'],
    ];
    // The email first, on to the name and password; those then go to the site's registration.
    $onSubmit = "if (step === 'email') { \$event.preventDefault(); step = 'details'; \$wire.signUpStarted('email'".$counted."); \$nextTick(() => \$refs.name.focus()) }"
        .($preview ? " else { \$event.preventDefault(); \$wire.signUp('register') }" : '');
    // A provider, counted before the browser leaves for it.
    $onProvider = $preview
        ? "\$wire.signUp('register')"
        : '$wire.signUpStarted(link.dataset.provider'.$counted.').finally(() => window.location.assign(link.href))';
    // Opening the email form counts nothing: sending the email does, as everywhere.
    $onEmail = 'mail = true; $nextTick(() => $refs.email.focus())';
@endphp
<form method="POST" action="{{ route('register') }}" @class(['rg-game__signup', 'rg-game__signup--plain' => ! $intro]) data-testid="game-signup"
    @if ($screen !== null) data-signup-screen="{{ $screen }}" @endif
    wire:ignore wire:key="game-signup-{{ $stepKey }}"
    x-data="{ step: @js($step), email: @js($failed ? (string) old('email', '') : ''), password: '', shown: false, mail: @js($mail) }"
    x-bind:data-signup-step="step"
    x-effect="step === 'details' && $nextTick(() => window.rgMountTurnstile?.($el))"
    @if ($failed) x-init="$nextTick(() => $el.scrollIntoView({ block: 'start' }))" @endif
    x-on:submit="{{ $onSubmit }}"
    x-on:click="const link = $event.target.closest('a[data-provider]'); if (link) { $event.preventDefault(); {{ $onProvider }} }"
>
    @csrf
    @foreach ($origin as $field => $value)
        <input type="hidden" name="{{ $field }}" value="{{ $value }}">
    @endforeach

    <div class="rg-game__signup-step" x-show="step === 'email'" @style(['display: none' => $step !== 'email'])>
        @if ($intro)
            <p class="rg-game__signup-title" {{ $shown['title']->dir() }}>{{ $shown['title'] }}</p>
            @if (($texts['body'] ?? '') !== '')
                <p class="rg-game__lead" {{ $shown['body']->dir() }}>{{ $shown['body'] }}</p>
            @endif
        @endif
        {{-- The providers lead, as on the site's own sign-up: most people make their account with one. --}}
        @foreach ($signup['providers'] as $provider)
            <a href="{{ route('auth.social.redirect', ['provider' => $provider->value] + $origin) }}" class="rg-game__button rg-game__button--wide" data-provider="{{ $provider->value }}" data-testid="game-signup-{{ $provider->value }}">
                <x-auth.social-provider-icon :provider="$provider" />
                {{ __('games.play.continue_with', ['provider' => $provider->label()]) }}
            </a>
        @endforeach
        @if ($compact)
            {{-- The third way beside the providers; the email form opens under it, in place. --}}
            <button type="button" class="rg-game__button rg-game__button--wide" x-show="! mail" @style(['display: none' => $mail]) x-on:click="{{ $onEmail }}" data-testid="game-signup-email-open">
                <x-ui.icon name="mail" class="size-4" />
                {{ $folded ? __('games.play.continue_with_email') : __('auth.fields.email') }}
            </button>
        @endif
        @if ($signup['providers'] !== [])
            <x-auth.social-age-terms class="rg-game__consent-text rg-game__signup-terms" link-class="rg-game__link" testid="game-signup-social-age-terms" />
            @unless ($compact)
                <p class="rg-game__signup-or" aria-hidden="true" data-testid="game-signup-divider">{{ __('auth.divider') }}</p>
            @endunless
        @endif
        <div class="rg-game__signup-mail" x-show="mail" @style(['display: none' => ! $mail])>
            <label class="rg-game__field">
                <span class="rg-game__field-label">{{ __('auth.fields.email') }}</span>
                <input type="email" name="email" class="rg-game__input" autocomplete="email" x-bind:required="mail" @required(! $compact) x-model="email" x-ref="email" data-testid="game-signup-email">
            </label>
            @foreach ($bag->get('email') as $message)
                <p class="rg-game__error" role="alert">{{ $message }}</p>
            @endforeach
            <button type="submit" class="rg-game__button rg-game__button--primary rg-game__button--wide" data-testid="game-signup-continue">{{ __('games.play.continue_with_email') }}</button>
        </div>
        @if ($loginLabel === null)
            <p class="rg-game__signup-login">
                {{ __('auth.prompts.have_account') }}
                <button type="button" class="rg-game__link" wire:click="signUp('login')" data-testid="game-signup-login">{{ __('games.play.log_in') }}</button>
            </p>
        @elseif ($loginLabel !== '')
            <p class="rg-game__signup-login">
                <button type="button" class="rg-game__link" wire:click="signUp('login')" data-testid="game-signup-login"><bdi>{{ $loginLabel }}</bdi></button>
            </p>
        @endif
    </div>

    <div class="rg-game__signup-step" x-show="step === 'details'" @style(['display: none' => $step !== 'details'])>
        <p class="rg-game__signup-title">{{ __('games.play.signup_almost') }}</p>
        <p class="rg-game__signup-as">
            <span x-text="email">{{ $failed ? old('email') : '' }}</span> ·
            <button type="button" class="rg-game__link" x-on:click="step = 'email'; $nextTick(() => $refs.email.focus())" data-testid="game-signup-change">{{ __('games.play.signup_change') }}</button>
        </p>
        <label class="rg-game__field">
            <span class="rg-game__field-label">{{ __('auth.fields.name') }}</span>
            <input type="text" name="name" class="rg-game__input" dir="auto" autocomplete="name" value="{{ $failed ? old('name') : '' }}" x-ref="name" x-bind:required="step === 'details'" data-testid="game-signup-name">
        </label>
        @foreach ($bag->get('name') as $message)
            <p class="rg-game__error" role="alert">{{ $message }}</p>
        @endforeach
        <div class="rg-game__field">
            <span class="rg-game__signup-password-head">
                <label class="rg-game__field-label" for="game-signup-password">{{ __('auth.fields.password') }}</label>
                <button type="button" class="rg-game__link" x-on:click="shown = ! shown" x-text="shown ? @js(__('games.play.hide_password')) : @js(__('games.play.show_password'))" data-testid="game-signup-show">{{ __('games.play.show_password') }}</button>
            </span>
            <input type="password" id="game-signup-password" name="password" class="rg-game__input" autocomplete="new-password" x-model="password" x-bind:type="shown ? 'text' : 'password'" x-bind:required="step === 'details'" data-testid="game-signup-password">
            {{-- One password, seen when the visitor wants to check it: it is its own confirmation. --}}
            <input type="hidden" name="password_confirmation" x-bind:value="password">
        </div>
        @foreach ([...$bag->get('password'), ...$bag->get('password_confirmation')] as $message)
            <p class="rg-game__error" role="alert">{{ $message }}</p>
        @endforeach
        <x-auth.age-terms id="game-signup-age-terms" :checked="$failed && old('age_terms')" :error="$bag->has('age_terms') ? 'game-signup-age-terms-error' : null" class="rg-game__consent" label-class="rg-game__consent-text" link-class="rg-game__link" testid="game-signup-age-terms" required-when="step === 'details'" />
        @if ($bag->has('age_terms'))
            <p id="game-signup-age-terms-error" class="rg-game__error" role="alert">{{ $bag->first('age_terms') }}</p>
        @endif
        @foreach ($bag->get('registration') as $message)
            <p class="rg-game__error" role="alert">{{ $message }}</p>
        @endforeach
        {{-- A preview signs nobody up, so it has nothing to screen. --}}
        @unless ($preview)
            <x-auth.registration-guard />
        @endunless
        <button type="submit" class="rg-game__button rg-game__button--primary rg-game__button--wide" data-testid="game-signup-submit"><bdi>{{ $submitLabel }}</bdi></button>
    </div>
</form>
