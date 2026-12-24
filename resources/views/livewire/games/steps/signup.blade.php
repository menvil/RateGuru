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

    The email is asked about first, as on the site's sign-in screen
    (resources/js/email-first.js): with no account it goes on to the name
    and password; with an account and its password, to that password, posted
    to the site's login instead; with an account made through Google or
    Facebook, to that provider, or the way to set a password. A preview asks
    nothing and goes straight on to the name and password.

    The Registration step sets it in under its own title (intro false), with
    its own button for the account and its own log-in link, or none.

    The save block — on the result of a version with a Duel, and on the
    Duel's own screens — is the same sign-up drawn shorter: the providers and
    an Email button, which opens the email form in place. Its clicks count the
    screen it stands on (signup.screen) along with the way chosen. Result
    Preview, asking before the result, draws it as short (signup.folded), its
    button reading Continue with email; it counts no screen.

    While Google's own button is on (GoogleSignInButton), each Google link
    stands in a wrapper google-sign-in.js draws Google's button into: the
    person signs up over the page, and a press counts as the link's click
    does, before the sign-in goes on. The link stays for when Google's script
    cannot load.
--}}
@use('App\Enums\AuthModalMode')
@use('App\Enums\SocialProvider')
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
    // A failed login comes back on its password, a failed sign-up on the step its first error belongs to.
    $failedLogin = $failed && old(AuthSurfaceContext::MODE_FIELD) === AuthModalMode::Login->value;
    $step = match (true) {
        $failedLogin => 'password',
        $failed && ! $bag->has('email') => 'details',
        default => 'email',
    };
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
    // The email first, asked about; then the name and password for the site's registration, or the password for its login.
    $onSubmit = "if (step === 'email') { \$event.preventDefault(); ask(\$el) }"
        .($preview ? " else { \$event.preventDefault(); \$wire.signUp(step === 'password' ? 'login' : 'register') }" : '');
    $asking = [
        'preview' => (bool) $preview,
        'screen' => $screen,
        'messages' => [
            'failed' => __('auth.email_first.failed'),
            'tooMany' => __('auth.email_first.too_many'),
            'switchedOff' => collect(SocialProvider::cases())->mapWithKeys(fn (SocialProvider $provider): array => [$provider->value => __('auth.social.unavailable_notice', ['provider' => $provider->label()])])->all(),
        ],
    ];
    // A provider, counted before the browser leaves for it.
    $onProvider = $preview
        ? "\$wire.signUp('register')"
        : '$wire.signUpStarted(link.dataset.provider'.$counted.').finally(() => window.location.assign(link.href))';
    // Opening the email form counts nothing: sending the email does, as everywhere.
    $onEmail = 'mail = true; $nextTick(() => $refs.email.focus())';
    // Google's own button in place of its link while it is on (GoogleSignInButton) — never in a preview, which signs no one up here.
    // A press counts as the link's click does (signUpStarted, with the screen), before the sign-in goes on.
    $googleButton = ! $preview && app(\App\Support\Auth\GoogleSignInButton::class)->enabled();
    $googleCount = json_encode(['google', ...($screen !== null ? [$screen] : [])]);
@endphp
<form method="POST" action="{{ route($failedLogin ? 'login' : 'register') }}" @class(['rg-game__signup', 'rg-game__signup--plain' => ! $intro]) data-testid="game-signup"
    @if ($screen !== null) data-signup-screen="{{ $screen }}" @endif
    data-email-step-url="{{ route('auth.email') }}"
    x-bind:action="step === 'password' ? @js(route('login')) : @js(route('register'))"
    wire:ignore wire:key="game-signup-{{ $stepKey }}"
    x-data="{ step: @js($step), email: @js($failed ? (string) old('email', '') : ''), password: '', shown: false, mail: @js($mail), ...rgGameSignIn(@js($asking)) }"
    x-bind:data-signup-step="step"
    x-effect="step === 'details' && $nextTick(() => window.rgMountTurnstile?.($el))"
    @if ($failed) x-init="$nextTick(() => $el.scrollIntoView({ block: 'start' }))" @endif
    x-on:submit="{{ $onSubmit }}"
    data-submit-once
    x-on:click="const link = $event.target.closest('a[data-provider]'); if (link) { $event.preventDefault(); {{ $onProvider }} }"
>
    @csrf
    {{-- The account's username for a password manager, whichever step asks for the password: the email, out of
         sight and out of reach, never sent — the email field of the first step is. --}}
    <input type="email" id="game-signup-username-{{ $stepKey }}" autocomplete="username" x-bind:value="email" value="{{ $failed ? old('email') : '' }}" class="sr-only" tabindex="-1" aria-hidden="true" readonly data-testid="game-signup-username">
    @foreach ($origin as $field => $value)
        @if ($field === AuthSurfaceContext::MODE_FIELD)
            {{-- The login's when the password of an account is asked for, the registration's otherwise. --}}
            <input type="hidden" name="{{ $field }}" value="{{ $failedLogin ? AuthModalMode::Login->value : $value }}" x-bind:value="step === 'password' ? @js(AuthModalMode::Login->value) : @js($value)">
        @else
            <input type="hidden" name="{{ $field }}" value="{{ $value }}">
        @endif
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
            @if ($googleButton && $provider === SocialProvider::Google)
                <div class="rg-google-sign-in" data-google-sign-in="{{ json_encode($origin) }}" data-google-sign-in-count="{{ $googleCount }}" data-testid="game-signup-google-sign-in">
            @endif
            <a href="{{ route('auth.social.redirect', ['provider' => $provider->value] + $origin) }}" class="rg-game__button rg-game__button--wide" data-provider="{{ $provider->value }}" data-testid="game-signup-{{ $provider->value }}">
                <x-auth.social-provider-icon :provider="$provider" />
                {{ __('games.play.continue_with', ['provider' => $provider->label()]) }}
            </a>
            @if ($googleButton && $provider === SocialProvider::Google)
                </div>
            @endif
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
                <input type="email" name="email" class="rg-game__input" autocomplete="email" x-bind:required="mail" @required(! $compact) x-model="email" x-ref="email" x-bind:readonly="checking" data-testid="game-signup-email">
            </label>
            @unless ($failedLogin)
                @foreach ($bag->get('email') as $message)
                    <p class="rg-game__error" role="alert" data-server-error>{{ $message }}</p>
                @endforeach
            @endunless
            <p class="rg-game__error" role="alert" x-show="error !== ''" x-text="error" style="display: none" data-testid="game-signup-email-error"></p>
            <button type="submit" class="rg-game__button rg-game__button--primary rg-game__button--wide" x-bind:disabled="checking" data-testid="game-signup-continue">{{ __('games.play.continue_with_email') }}</button>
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
            <span dir="ltr" x-text="email">{{ $failed ? old('email') : '' }}</span> ·
            <button type="button" class="rg-game__link" x-on:click="back()" data-testid="game-signup-change">{{ __('games.play.signup_change') }}</button>
        </p>
        <label class="rg-game__field">
            <span class="rg-game__field-label">{{ __('auth.fields.name') }}</span>
            <input type="text" name="name" class="rg-game__input" dir="auto" autocomplete="name" value="{{ $failed ? old('name') : '' }}" x-ref="name" x-bind:required="step === 'details'" data-testid="game-signup-name">
        </label>
        @foreach ($bag->get('name') as $message)
            <p class="rg-game__error" role="alert" data-server-error>{{ $message }}</p>
        @endforeach
        <div class="rg-game__field">
            <span class="rg-game__signup-password-head">
                <label class="rg-game__field-label" for="game-signup-password">{{ __('auth.fields.password') }}</label>
                <button type="button" class="rg-game__link" x-on:click="shown = ! shown" x-text="shown ? @js(__('games.play.hide_password')) : @js(__('games.play.show_password'))" data-testid="game-signup-show">{{ __('games.play.show_password') }}</button>
            </span>
            <input type="password" id="game-signup-password" name="password" class="rg-game__input" autocomplete="new-password" x-model="password" x-bind:type="shown ? 'text' : 'password'" x-bind:required="step === 'details'" x-bind:disabled="step !== 'details'" data-testid="game-signup-password">
            {{-- One password, seen when the visitor wants to check it: it is its own confirmation. --}}
            <input type="hidden" name="password_confirmation" x-bind:value="password" x-bind:disabled="step !== 'details'">
        </div>
        @foreach ([...$bag->get('password'), ...$bag->get('password_confirmation')] as $message)
            <p class="rg-game__error" role="alert" data-server-error>{{ $message }}</p>
        @endforeach
        <x-auth.age-terms id="game-signup-age-terms" :checked="$failed && old('age_terms')" :error="$bag->has('age_terms') ? 'game-signup-age-terms-error' : null" class="rg-game__consent" label-class="rg-game__consent-text" link-class="rg-game__link" testid="game-signup-age-terms" required-when="step === 'details'" />
        @if ($bag->has('age_terms'))
            <p id="game-signup-age-terms-error" class="rg-game__error" role="alert" data-server-error>{{ $bag->first('age_terms') }}</p>
        @endif
        @foreach ($bag->get('registration') as $message)
            <p class="rg-game__error" role="alert" data-server-error>{{ $message }}</p>
        @endforeach
        {{-- A preview signs nobody up, so it has nothing to screen. --}}
        @unless ($preview)
            <x-auth.registration-guard />
        @endunless
        <button type="submit" class="rg-game__button rg-game__button--primary rg-game__button--wide" data-testid="game-signup-submit"><bdi>{{ $submitLabel }}</bdi></button>
    </div>

    {{-- The email has an account with a password: that password, for the site's login. --}}
    <div class="rg-game__signup-step" x-show="step === 'password'" @style(['display: none' => $step !== 'password']) data-testid="game-signin">
        <p class="rg-game__signup-title">{{ __('games.play.welcome_back') }}</p>
        <p class="rg-game__signup-as">
            <span dir="ltr" x-text="email">{{ $failedLogin ? old('email') : '' }}</span> ·
            <button type="button" class="rg-game__link" x-on:click="back()" data-testid="game-signin-change">{{ __('games.play.signup_change') }}</button>
        </p>
        <div class="rg-game__field">
            <span class="rg-game__signup-password-head">
                <label class="rg-game__field-label" for="game-signin-password">{{ __('auth.fields.password') }}</label>
                <button type="button" class="rg-game__link" x-on:click="shown = ! shown" x-text="shown ? @js(__('games.play.hide_password')) : @js(__('games.play.show_password'))">{{ __('games.play.show_password') }}</button>
            </span>
            <input type="password" id="game-signin-password" name="password" class="rg-game__input" autocomplete="current-password" x-ref="secret" x-bind:type="shown ? 'text' : 'password'" x-bind:required="step === 'password'" x-bind:disabled="step !== 'password'" @disabled(! $failedLogin) data-testid="game-signin-password">
        </div>
        @if ($failedLogin)
            @foreach ([...$bag->get('email'), ...$bag->get('password')] as $message)
                <p class="rg-game__error" role="alert" data-server-error>{{ $message }}</p>
            @endforeach
        @endif
        <p class="rg-game__signup-login">
            <button type="submit" form="game-password-link-{{ $stepKey }}" class="rg-game__link" x-on:click="$el.form.elements.email.value = email" data-testid="game-signin-forgot">{{ __('auth.login.forgot_password') }}</button>
        </p>
        <button type="submit" class="rg-game__button rg-game__button--primary rg-game__button--wide" data-testid="game-signin-submit">{{ __('games.play.log_in') }}</button>
    </div>

    {{-- The email's account was made through Google or Facebook and has no password: that provider, or a password to set. --}}
    <div class="rg-game__signup-step" x-show="step === 'provider'" style="display: none" data-testid="game-signin-provider">
        {{-- No field here: whose account it is takes the focus, to be read out, and a text shows no ring as a link would. --}}
        <p class="rg-game__signup-as" tabindex="-1" data-signin-focus>
            <span dir="ltr" x-text="email"></span> ·
            <button type="button" class="rg-game__link" x-on:click="back()">{{ __('games.play.signup_change') }}</button>
        </p>
        @foreach ($signup['providers'] as $provider)
            @if ($googleButton && $provider === SocialProvider::Google)
                {{-- Shown as the link would be: Google's button drawn into it once it is on screen. --}}
                <div class="rg-google-sign-in" data-google-sign-in="{{ json_encode($origin) }}" data-google-sign-in-count="{{ $googleCount }}" x-show="offers(@js($provider->value))" style="display: none" data-testid="game-signin-google-sign-in">
                    <a href="{{ route('auth.social.redirect', ['provider' => $provider->value] + $origin) }}" class="rg-game__button rg-game__button--wide" data-provider="{{ $provider->value }}" data-testid="game-signin-{{ $provider->value }}">
                        <x-auth.social-provider-icon :provider="$provider" />
                        {{ __('games.play.continue_with', ['provider' => $provider->label()]) }}
                    </a>
                </div>
            @else
                <a href="{{ route('auth.social.redirect', ['provider' => $provider->value] + $origin) }}" class="rg-game__button rg-game__button--wide" data-provider="{{ $provider->value }}" x-show="offers(@js($provider->value))" style="display: none" data-testid="game-signin-{{ $provider->value }}">
                    <x-auth.social-provider-icon :provider="$provider" />
                    {{ __('games.play.continue_with', ['provider' => $provider->label()]) }}
                </a>
            @endif
        @endforeach
        <template x-for="provider in providers.filter((linked) => ! linked.available)" x-bind:key="provider.value">
            <p class="rg-game__lead" x-text="switchedOff(provider.value)"></p>
        </template>
        <p class="rg-game__signup-login">
            <button type="submit" form="game-password-link-{{ $stepKey }}" name="{{ AuthSurfaceContext::SET_FIELD }}" value="1" class="rg-game__link" x-on:click="$el.form.elements.email.value = email" data-testid="game-signin-set-password">{{ __('auth.social.unavailable_set_password') }}</button>
        </p>
    </div>
</form>
{{-- Where those two send the link from: the site's dialog says that it was sent, over the game the person comes back to. --}}
<x-auth.password-link-form id="game-password-link-{{ $stepKey }}" :surface="AuthSurfaceContext::MODAL" :return-to="$signup['returnTo']" :email="$failed ? old('email') : ''" wire:ignore wire:key="game-password-link-{{ $stepKey }}" data-testid="game-password-link" />
