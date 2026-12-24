{{--
    One authentication screen, in the one order it is always shown:

        Google  →  Facebook  →  "or"  →  email  →  Continue  →  what the email needs

    The providers lead: most people sign up and come back with one of them,
    a tap instead of a form. Only those available right now are offered —
    with none, the "or" goes too and the email stands alone. Logging in and
    signing up are this one screen (x-auth.email-first): the email decides
    whether its password, the rest of a new account or a provider comes
    next, so there is no switch between them. A provider switched off while
    accounts still sign in with it is named in a notice where the providers
    are, pointing those people to setting a password — until the email turns
    out to be such an account's, and the step under it says the same. The reset-link request
    is the same screen without providers: its form — or, once the link is on
    its way, where it went — then the way back to logging in. The standalone
    pages and every mode of the modal are this component, so the two surfaces
    cannot drift apart.

    $socialProviders and $unavailableSocialProviders come from the view
    composer in AppServiceProvider.
--}}
@use('App\Enums\AuthModalMode')
@use('App\Support\Auth\AuthSurfaceContext')
@use('Illuminate\Support\ViewErrorBag')

@props([
    'mode' => 'login',
    'surface' => 'page',
    'returnTo' => null,
    'active' => true,
    'notice' => null,
    'resetLinkSentTo' => null,
    'resetLinkSentAgain' => false,
    'resetLinkWait' => null,
    'resetLinkSetsPassword' => false,
    'email' => null,
])

@php
    $mode = AuthModalMode::fromInput($mode);
    $isModal = $surface === AuthSurfaceContext::MODAL;
    $offersProviders = $mode !== AuthModalMode::ForgotPassword && $socialProviders !== [];
    $namesUnavailable = $mode !== AuthModalMode::ForgotPassword && $unavailableSocialProviders !== [];

    // A reset-link request leads back to logging in; the sign-in screen needs no switch.
    $other = AuthModalMode::Login;
    $socialErrors = $active
        ? ($errors ?? new ViewErrorBag)->getBag($isModal ? AuthSurfaceContext::ERROR_BAG : 'default')->get('social')
        : [];
    // A link asked for again that was refused comes back to where it was asked for.
    if ($active && $mode === AuthModalMode::ForgotPassword && old(AuthSurfaceContext::RESEND_FIELD) !== null && is_string(old('email'))) {
        $resetLinkSentTo ??= old('email');
    }
    $hasProviderBlock = $offersProviders || $socialErrors !== [] || $namesUnavailable;

    $prompt = __('auth.prompts.remembered_password');
    $switchLabel = __('auth.login.action');
    $switchClasses = 'cursor-pointer rounded-md font-semibold text-rg-accent2 hover:text-rg-text focus:outline-none focus-visible:ring-2 focus-visible:ring-rg-accent';
    $setPasswordClasses = 'cursor-pointer rounded-sm font-semibold text-rg-accent2 underline hover:text-rg-text focus:outline-none focus-visible:ring-2 focus-visible:ring-rg-accent';
@endphp

<div {{ $attributes }}>
    @if (filled($notice))
        <x-auth-session-status class="mb-4" :status="$notice" data-testid="auth-notice" />
    @endif

    {{-- What the providers have to say comes with them, before the form: a failed attempt, a provider switched off. --}}
    @if ($hasProviderBlock)
        <div @class(['space-y-4', 'mb-6' => ! $offersProviders])>
            @if ($offersProviders)
                <x-auth.social-buttons
                    :providers="$socialProviders"
                    :surface="$surface"
                    :mode="$mode->value"
                    :return-to="$returnTo"
                />
            @endif

            <x-input-error :messages="$socialErrors" data-testid="social-error" />

            @if ($namesUnavailable)
                <div
                    class="space-y-2 rounded-rgControl border border-rg-border bg-rg-card2 px-3 py-2.5 text-xs leading-relaxed text-rg-text2"
                    x-data="{ step: 'email' }"
                    x-on:auth-email-step.window="step = $event.detail.step"
                    x-show="step !== 'provider'"
                    data-testid="social-unavailable-notice"
                >
                    @foreach ($unavailableSocialProviders as $provider)
                        <p>
                            {{ __('auth.social.unavailable_notice', ['provider' => $provider->label()]) }}
                            @if ($isModal)
                                <button
                                    type="button"
                                    class="{{ $setPasswordClasses }}"
                                    data-testid="social-unavailable-set-password"
                                    x-on:click="$dispatch('open-auth-modal', { mode: '{{ AuthModalMode::ForgotPassword->value }}' })"
                                >{{ __('auth.social.unavailable_set_password') }}</button>
                            @else
                                <a
                                    class="{{ $setPasswordClasses }}"
                                    href="{{ route('password.request') }}"
                                    data-testid="social-unavailable-set-password"
                                >{{ __('auth.social.unavailable_set_password') }}</a>
                            @endif
                        </p>
                    @endforeach
                </div>
            @endif
        </div>
    @endif

    @if ($offersProviders)
        <x-auth.divider class="my-6" />
    @endif

    @if ($mode === AuthModalMode::ForgotPassword)
        @if (filled($resetLinkSentTo))
            <x-auth.reset-link-sent :surface="$surface" :return-to="$returnTo" :active="$active" :email="$resetLinkSentTo" :again="$resetLinkSentAgain" :wait="$resetLinkWait" :sets-password="$resetLinkSetsPassword" />
        @else
            <x-auth.forgot-password-form :surface="$surface" :return-to="$returnTo" :active="$active" />
        @endif
    @else
        <x-auth.email-first :surface="$surface" :return-to="$returnTo" :active="$active" :email="$email" />
    @endif

    @if ($mode === AuthModalMode::ForgotPassword)
    <p class="mt-6 text-center text-sm text-rg-muted">
        {{ $prompt }}

        @if ($isModal)
            {{-- Same dialog, other state: no navigation, no reload, no URL change. --}}
            <button
                type="button"
                class="{{ $switchClasses }}"
                data-testid="auth-switch-to-{{ $other->value }}"
                x-on:click="$dispatch('open-auth-modal', { mode: '{{ $other->value }}' })"
            >{{ $switchLabel }}</button>
        @else
            <a
                class="{{ $switchClasses }}"
                data-testid="auth-switch-to-{{ $other->value }}"
                href="{{ route($other === AuthModalMode::Register ? 'register' : 'login') }}"
            >{{ $switchLabel }}</a>
        @endif
    </p>
    @endif
</div>
