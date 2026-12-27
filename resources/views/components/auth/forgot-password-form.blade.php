{{--
    The one form that emails a password reset link, shared by the standalone
    /forgot-password page and the authentication modal. See login-form for
    what the surface changes. `email` is the address a link was just sent to,
    behind the screen that says so (reset-link-sent), to be put right. What the
    server refused goes once another address is typed.
--}}
@use('App\Enums\AuthModalMode')
@use('App\Support\Auth\AuthSurfaceContext')
@use('Illuminate\Support\ViewErrorBag')

@props([
    'surface' => 'page',
    'returnTo' => null,
    'active' => true,
    'email' => null,
])

@php
    $isModal = $surface === AuthSurfaceContext::MODAL;
    $idPrefix = ($isModal ? 'modal' : 'page').'-forgot-password';
    $testId = $isModal ? 'auth-modal-forgot-password' : 'forgot-password';
    $bag = ($errors ?? new ViewErrorBag)->getBag($isModal ? AuthSurfaceContext::ERROR_BAG : 'default');
@endphp

<form method="POST" action="{{ route('password.email') }}" data-testid="{{ $testId }}-form" data-submit-once @if ($isModal) data-password-link @endif x-data {{ $attributes }}>
    @csrf

    @if ($isModal)
        <input type="hidden" name="{{ AuthSurfaceContext::SURFACE_FIELD }}" value="{{ AuthSurfaceContext::MODAL }}">
        <input type="hidden" name="{{ AuthSurfaceContext::MODE_FIELD }}" value="{{ AuthModalMode::ForgotPassword->value }}">
        <input type="hidden" name="{{ AuthSurfaceContext::RETURN_FIELD }}" value="{{ $returnTo }}" data-auth-return-input>
    @endif

    <p class="mb-4 text-sm text-rg-muted">
        {{ __('auth.forgot_password.intro') }}
    </p>

    <div>
        <x-input-label :for="$idPrefix.'-email'" :value="__('auth.fields.email')" />
        <x-text-input
            :id="$idPrefix.'-email'"
            data-testid="{{ $testId }}-email"
            data-auth-initial-focus
            class="mt-1 block w-full"
            type="email"
            name="email"
            :value="$email ?? ($active ? old('email') : null)"
            required
            :autofocus="! $isModal && $email === null"
            autocomplete="username"
            x-on:input="if ($el.value !== $el.defaultValue) { $root.querySelectorAll('[data-server-error]').forEach((error) => error.remove()) }"
        />
        <x-input-error :messages="$active ? $bag->get('email') : []" class="mt-2" />
        @if ($isModal)
            {{-- For password-link.js, which has the answer without a reload: what was refused, said here. --}}
            <template data-refusal data-too-many="{{ __('auth.email_first.too_many') }}"><x-input-error :messages="['']" class="mt-2" role="alert" /></template>
        @endif
    </div>

    <x-primary-button class="mt-6 w-full" data-testid="{{ $testId }}-submit">
        {{ __('auth.forgot_password.action') }}
    </x-primary-button>
</form>
