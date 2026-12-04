{{--
    The email first, then what it needs: the one sign-in screen behind Log in
    and Sign up alike. The email is asked about (EmailSignInController), and
    the screen goes on to one of three steps:

        password  — the account has one: the login form, its email the one typed
        register  — no account has the email: the rest of the registration form
        provider  — the account signs in with Google or Facebook and has no
                    password: which one, or the way to set a password

    The email stays on screen above the step, with Change to go back to it.
    Both forms are drawn with the page, hidden until their step: a failed
    submission comes back on its own step (its marker field names it), with
    what was typed and its errors.
--}}
@use('App\Enums\AuthModalMode')
@use('App\Enums\SocialProvider')
@use('App\Support\Auth\AuthSurfaceContext')

@props([
    'surface' => 'page',
    'returnTo' => null,
    'active' => true,
])

@php
    $isModal = $surface === AuthSurfaceContext::MODAL;
    $prefix = $isModal ? 'modal' : 'page';
    // The form that failed names itself; one drawn before it did is known by its fields.
    $failed = ! $active ? null : (AuthModalMode::tryFrom((string) old(AuthSurfaceContext::MODE_FIELD)) ?? match (true) {
        old('name') !== null => AuthModalMode::Register,
        old('email') !== null => AuthModalMode::Login,
        default => null,
    });
    $step = match ($failed) {
        AuthModalMode::Login => 'password',
        AuthModalMode::Register => 'register',
        default => 'email',
    };
    $email = $failed !== null ? (string) old('email', '') : '';
    $setPasswordClasses = 'cursor-pointer rounded-sm font-semibold text-rg-accent2 underline hover:text-rg-text focus:outline-none focus-visible:ring-2 focus-visible:ring-rg-accent';
    $messages = [
        'failed' => __('auth.email_first.failed'),
        'tooMany' => __('auth.email_first.too_many'),
        'signsInWith' => collect(SocialProvider::cases())->mapWithKeys(fn (SocialProvider $provider): array => [$provider->value => __('auth.email_first.signs_in_with', ['provider' => $provider->label()])])->all(),
        'switchedOff' => collect(SocialProvider::cases())->mapWithKeys(fn (SocialProvider $provider): array => [$provider->value => __('auth.social.unavailable_notice', ['provider' => $provider->label()])])->all(),
    ];
@endphp

<div
    x-data="rgEmailFirst({ step: @js($step), email: @js($email), page: @js(! $isModal), messages: @js($messages) })"
    x-bind:data-email-first-step="step"
    data-email-first-step="{{ $step }}"
    data-testid="{{ $prefix }}-email-first"
    {{ $attributes }}
>
    <form
        method="POST"
        action="{{ route('auth.email') }}"
        data-email-step-url="{{ route('auth.email') }}"
        x-show="step === 'email'"
        @style(['display: none' => $step !== 'email'])
        x-on:submit.prevent="check($el)"
        data-email-first-panel="email"
        data-testid="{{ $prefix }}-email-step"
    >
        @csrf
        <x-input-label :for="$prefix.'-email-first'" :value="__('auth.fields.email')" />
        <x-text-input
            :id="$prefix.'-email-first'"
            data-testid="{{ $prefix }}-email-first-email"
            data-auth-initial-focus
            class="mt-1 block w-full"
            type="email"
            name="email"
            x-model="email"
            required
            :autofocus="! $isModal && $step === 'email'"
            autocomplete="username"
        />
        <p class="mt-2 text-sm text-rg-danger" role="alert" x-show="error !== ''" x-text="error" style="display: none" data-testid="{{ $prefix }}-email-first-error"></p>
        <x-primary-button class="mt-6 w-full" x-bind:disabled="checking" data-testid="{{ $prefix }}-email-first-continue">
            {{ __('auth.email_first.continue') }}
        </x-primary-button>
    </form>

    {{-- The email the step is for, and the way back to it. --}}
    <p class="mb-4 flex flex-wrap items-center gap-x-2 text-sm text-rg-text2" x-show="step !== 'email'" @style(['display: none' => $step === 'email'])>
        <span class="min-w-0 break-all font-semibold text-rg-text" x-text="email" data-testid="{{ $prefix }}-email-first-shown">{{ $email }}</span>
        <button
            type="button"
            class="cursor-pointer rounded-md font-semibold text-rg-accent2 hover:text-rg-text focus:outline-none focus-visible:ring-2 focus-visible:ring-rg-accent"
            x-on:click="change()"
            data-testid="{{ $prefix }}-email-first-change"
        >{{ __('auth.email_first.change') }}</button>
    </p>

    <div x-show="step === 'password'" @style(['display: none' => $step !== 'password']) data-email-first-panel="password">
        <x-auth.login-form :surface="$surface" :return-to="$returnTo" :active="$failed === AuthModalMode::Login" email-first />
    </div>

    <div x-show="step === 'register'" @style(['display: none' => $step !== 'register']) data-email-first-panel="register">
        <x-auth.register-form :surface="$surface" :return-to="$returnTo" :active="$failed === AuthModalMode::Register" email-first />
    </div>

    <div class="space-y-3 text-sm text-rg-text2" x-show="step === 'provider'" style="display: none" data-testid="{{ $prefix }}-email-first-provider">
        <template x-for="provider in providers" x-bind:key="provider.value">
            <p x-text="providerLine(provider)"></p>
        </template>
        <p>
            @if ($isModal)
                <button
                    type="button"
                    class="{{ $setPasswordClasses }}"
                    x-on:click="$dispatch('open-auth-modal', { mode: '{{ AuthModalMode::ForgotPassword->value }}' })"
                    data-testid="{{ $prefix }}-email-first-set-password"
                >{{ __('auth.social.unavailable_set_password') }}</button>
            @else
                <a class="{{ $setPasswordClasses }}" href="{{ route('password.request') }}" data-testid="{{ $prefix }}-email-first-set-password">{{ __('auth.social.unavailable_set_password') }}</a>
            @endif
        </p>
    </div>
</div>
