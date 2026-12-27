{{--
    The reset link is on its way: the address it went to, what to do if it
    does not come, and nothing to fill in — so nobody wonders whether the
    form did anything. Change puts the form back, the address in it, to be put
    right; Send again asks for another link for the same address, said to be
    another once it is sent. An address is sent one a minute: asked for sooner,
    by Send again or by a second press on the form, it comes back here all the
    same, `wait` being the minutes until another can be asked for. An account
    without a password is told of setting one (`setsPassword`). Shared by the
    standalone /forgot-password page and the authentication modal.
--}}
@use('App\Enums\AuthModalMode')
@use('App\Support\Auth\AuthSurfaceContext')
@use('Illuminate\Support\ViewErrorBag')

@props([
    'email',
    'surface' => 'page',
    'returnTo' => null,
    'active' => true,
    'again' => false,
    'wait' => null,
    'setsPassword' => false,
])

@php
    $isModal = $surface === AuthSurfaceContext::MODAL;
    $testId = $isModal ? 'auth-modal-reset-link' : 'reset-link';
    $bag = ($errors ?? new ViewErrorBag)->getBag($isModal ? AuthSurfaceContext::ERROR_BAG : 'default');
@endphp

<div x-data="{ changing: false }" {{ $attributes }}>
    <div x-show="! changing" class="text-center" data-testid="{{ $testId }}-sent">
        <span class="mx-auto flex h-12 w-12 items-center justify-center rounded-full bg-rg-card2 text-rg-good">
            <x-ui.icon name="mail" class="h-6 w-6" />
        </span>

        {{-- Takes the focus as the first field of a form does, by the dialog's script or on the page of its own by
             itself, so it is read out; a text shows no ring. --}}
        <p class="mt-4 text-sm font-semibold break-words text-rg-text focus:outline-none" role="status" tabindex="-1" data-auth-initial-focus @unless($isModal) autofocus @endunless @if ($wait !== null) aria-describedby="{{ $testId }}-wait" @endif>
            {{ match (true) {
                $again => __('auth.forgot_password.sent_again'),
                $setsPassword => __('profile.password.set_sent', ['email' => $email]),
                default => __('passwords.sent'),
            } }}
        </p>

        <p class="mt-2 flex flex-wrap items-center justify-center gap-x-2 text-sm">
            {{-- Said with the words above, where a first password is set. --}}
            @if ($again || ! $setsPassword)
                <span class="min-w-0 break-all text-rg-text2" dir="ltr" data-testid="{{ $testId }}-email">{{ $email }}</span>
            @endif
            {{-- On the page, a link to the empty form where there is no script. --}}
            <a
                href="{{ route('password.request') }}"
                class="cursor-pointer rounded-md font-semibold text-rg-accent2 hover:text-rg-text focus:outline-none focus-visible:ring-2 focus-visible:ring-rg-accent"
                x-on:click.prevent="changing = true; $nextTick(() => window.rgFocusWhenShown($root.querySelector('input[type=email]')))"
                data-testid="{{ $testId }}-change"
            >{{ __('auth.email_first.change') }}</a>
        </p>

        <p class="mt-4 text-sm text-rg-muted">{{ __('auth.forgot_password.not_arrived') }}</p>

        <form method="POST" action="{{ route('password.email') }}" class="mt-6" data-submit-once @if ($isModal) data-password-link @endif>
            @csrf

            @if ($isModal)
                <input type="hidden" name="{{ AuthSurfaceContext::SURFACE_FIELD }}" value="{{ AuthSurfaceContext::MODAL }}">
                <input type="hidden" name="{{ AuthSurfaceContext::MODE_FIELD }}" value="{{ AuthModalMode::ForgotPassword->value }}">
                <input type="hidden" name="{{ AuthSurfaceContext::RETURN_FIELD }}" value="{{ $returnTo }}" data-auth-return-input>
            @endif
            <input type="hidden" name="{{ AuthSurfaceContext::RESEND_FIELD }}" value="1">
            @if ($setsPassword)
                <input type="hidden" name="{{ AuthSurfaceContext::SET_FIELD }}" value="1">
            @endif
            <input type="hidden" name="email" value="{{ $email }}">

            <x-secondary-button type="submit" class="w-full" data-testid="{{ $testId }}-resend">
                {{ __('auth.verify_email.resend') }}
            </x-secondary-button>
            <x-auth.link-wait :minutes="$wait" id="{{ $testId }}-wait" class="mt-2" data-testid="{{ $testId }}-wait" />
            <x-input-error :messages="$active ? $bag->get('email') : []" class="mt-2" role="alert" data-testid="{{ $testId }}-refused" />
            @if ($isModal)
                {{-- For password-link.js, which has the answer without a reload: what was refused, said here. --}}
                <template data-refusal data-too-many="{{ __('auth.email_first.too_many') }}"><x-input-error :messages="['']" class="mt-2" role="alert" /></template>
            @endif
        </form>
    </div>

    <div x-show="changing" style="display: none">
        <x-auth.forgot-password-form :surface="$surface" :return-to="$returnTo" :active="false" :email="$email" />
    </div>
</div>
