{{--
    The one authentication dialog of the application, rendered once per page
    for guests. Anything that wants a guest to sign in only dispatches

        $dispatch('open-auth-modal', { mode: 'login' | 'register' | 'forgot-password' })

    and knows nothing else about it. Login and registration are one screen
    of this dialog — the email first, then what it needs (x-auth.email-first)
    — named by the state it is in: Log in, or Create account once the email
    turns out to have no account. The reset-link request is its other screen:
    the dialog comes back on it once a link is sent to the address typed, and
    the notice of a switched-off provider switches to it — not tabs, and not
    a second dialog. /login, /register and /forgot-password are the same
    screens on a page of their own.
--}}
@use('App\Enums\AuthModalMode')
@use('App\Support\Auth\AuthModalState')
@use('App\Support\Auth\AuthReturnUrl')
@use('App\Support\Auth\AuthSurfaceContext')

{{-- No session means the web middleware never ran (an error page for an
     unknown URL): a form posted from there could not pass CSRF, so the page
     keeps its plain links to /login and /register instead of a dialog. --}}
@if (request()->hasSession())
@php
    $state = AuthModalState::fromRequest(request());

    // The server's view of "this page"; the dialog refreshes it from the
    // address bar when it opens, because Livewire may have changed the URL.
    $returnTo = AuthReturnUrl::resolve(request()->getRequestUri());

    $titles = [
        AuthModalMode::Login->value => __('auth.login.title'),
        AuthModalMode::Register->value => __('auth.register.title'),
        AuthModalMode::ForgotPassword->value => $state->resetLinkSetsPassword ? __('profile.password.set_title') : __('auth.forgot_password.title'),
    ];
@endphp

<div
    x-data="rgAuthModal({ open: @js($state->open), mode: @js($state->mode->value), carried: @js((string) $state->resetLinkSentTo) })"
    x-on:open-auth-modal.window="show($event.detail)"
    x-on:auth-email-step="stepped($event.detail.step)"
    x-on:auth-password-link-sent.window="show({ mode: 'forgot-password', sent: $event.detail })"
    data-auth-modal
    data-auth-modal-open="{{ $state->open ? 'true' : 'false' }}"
    data-auth-modal-mode="{{ $state->mode->value }}"
    data-testid="auth-modal-root"
>
    <x-ui.modal state="open" size="md" trap-focus close-on-escape fit-viewport sheet-on-phones data-testid="auth-modal">
        <x-slot:title>
            @foreach (AuthModalMode::cases() as $mode)
                <span
                    x-show="mode === '{{ $mode->value }}'"
                    data-auth-title="{{ $mode->value }}"
                    data-testid="auth-modal-title-{{ $mode->value }}"
                    @style(['display: none' => $state->mode !== $mode])
                >{{ $titles[$mode->value] }}</span>
            @endforeach
        </x-slot:title>

        {{-- Log in and Create account: the one sign-in screen. --}}
        @php($signingIn = $state->open && $state->mode !== AuthModalMode::ForgotPassword)
        <div
            x-show="mode !== '{{ AuthModalMode::ForgotPassword->value }}'"
            data-auth-panel="sign-in"
            data-testid="auth-modal-sign-in-panel"
            @style(['display: none' => $state->mode === AuthModalMode::ForgotPassword])
        >
            {{-- The votes a guest has waiting, above the sign-in that counts them (docs/architecture/guest-votes.md). --}}
            @if (app(\App\Support\Votes\WaitingVoters::class)->waits(null))
                <livewire:votes.waiting-votes-summary />
            @endif
            <x-auth.panel
                :mode="AuthModalMode::Login->value"
                :surface="AuthSurfaceContext::MODAL"
                :return-to="$returnTo"
                :active="$signingIn"
                :notice="$signingIn ? $state->notice : null"
                :email="$state->resetLinkSentTo"
            />
        </div>
        <div
            x-show="mode === '{{ AuthModalMode::ForgotPassword->value }}'"
            data-auth-panel="{{ AuthModalMode::ForgotPassword->value }}"
            data-testid="auth-modal-{{ AuthModalMode::ForgotPassword->value }}-panel"
            @style(['display: none' => $state->mode !== AuthModalMode::ForgotPassword])
        >
            <x-auth.panel
                :mode="AuthModalMode::ForgotPassword->value"
                :surface="AuthSurfaceContext::MODAL"
                :return-to="$returnTo"
                :active="$state->isActive(AuthModalMode::ForgotPassword)"
                :notice="$state->isActive(AuthModalMode::ForgotPassword) ? $state->notice : null"
                :reset-link-sent-to="$state->resetLinkSentTo"
                :reset-link-sent-again="$state->resetLinkSentAgain"
                :reset-link-wait="$state->resetLinkWait"
                :reset-link-sets-password="$state->resetLinkSetsPassword"
            />
        </div>
    </x-ui.modal>
</div>
@endif
