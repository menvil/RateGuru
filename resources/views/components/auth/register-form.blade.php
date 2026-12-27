{{--
    The one registration form: the register step of the sign-in screen
    (x-auth.email-first), on the standalone pages and in the authentication
    modal alike. See login-form for what the surface changes. The email was
    typed on the screen's first step: the form carries it, shows what was
    wrong with it, and asks for the rest of the account.
--}}
@use('App\Enums\AuthModalMode')
@use('App\Support\Auth\AuthSurfaceContext')
@use('Illuminate\Support\ViewErrorBag')

@props([
    'surface' => 'page',
    'returnTo' => null,
    'active' => true,
])

@php
    $isModal = $surface === AuthSurfaceContext::MODAL;
    $idPrefix = ($isModal ? 'modal' : 'page').'-register';
    $testId = $isModal ? 'auth-modal-register' : 'register';
    $bag = ($errors ?? new ViewErrorBag)->getBag($isModal ? AuthSurfaceContext::ERROR_BAG : 'default');
@endphp

<form method="POST" action="{{ route('register') }}" data-testid="{{ $testId }}-form" data-submit-once {{ $attributes }}>
    @csrf

    @if ($isModal)
        <input type="hidden" name="{{ AuthSurfaceContext::SURFACE_FIELD }}" value="{{ AuthSurfaceContext::MODAL }}">
        <input type="hidden" name="{{ AuthSurfaceContext::MODE_FIELD }}" value="{{ AuthModalMode::Register->value }}">
        <input type="hidden" name="{{ AuthSurfaceContext::RETURN_FIELD }}" value="{{ $returnTo }}" data-auth-return-input>
    @else
        <input type="hidden" name="{{ AuthSurfaceContext::MODE_FIELD }}" value="{{ AuthModalMode::Register->value }}">
    @endif

    {{-- The email typed on the first step, as the account's username: a real field a password manager saves the
         password under, out of sight and out of reach — the screen shows the email above the step. --}}
    <input type="email" name="email" value="{{ $active ? old('email') : '' }}" x-bind:value="email" autocomplete="username" class="sr-only" tabindex="-1" aria-hidden="true" readonly data-testid="{{ $testId }}-email">
    <x-input-error :messages="$active ? $bag->get('email') : []" class="mb-4" data-testid="{{ $testId }}-email-error" />

    <div>
        <x-input-label :for="$idPrefix.'-name'" :value="__('auth.fields.name')" />
        <x-text-input
            :id="$idPrefix.'-name'"
            data-testid="{{ $testId }}-name"
            data-auth-initial-focus
            class="mt-1 block w-full"
            type="text"
            name="name"
            dir="auto"
            :value="$active ? old('name') : null"
            required
            autocomplete="name"
        />
        <x-input-error :messages="$active ? $bag->get('name') : []" class="mt-2" />
    </div>

    <div class="mt-4">
        <x-input-label :for="$idPrefix.'-password'" :value="__('auth.fields.password')" />
        <x-text-input
            :id="$idPrefix.'-password'"
            data-testid="{{ $testId }}-password"
            class="mt-1 block w-full"
            type="password"
            name="password"
            required
            autocomplete="new-password"
        />
        <x-input-error :messages="$active ? $bag->get('password') : []" class="mt-2" />
    </div>

    <div class="mt-4">
        <x-input-label :for="$idPrefix.'-password-confirmation'" :value="__('auth.fields.password_confirmation')" />
        <x-text-input
            :id="$idPrefix.'-password-confirmation'"
            data-testid="{{ $testId }}-password-confirmation"
            class="mt-1 block w-full"
            type="password"
            name="password_confirmation"
            required
            autocomplete="new-password"
        />
        <x-input-error :messages="$active ? $bag->get('password_confirmation') : []" class="mt-2" />
    </div>

    <x-auth.age-terms :id="$idPrefix.'-age-terms'" :checked="$active && old('age_terms')" :error="$active && $bag->has('age_terms') ? $idPrefix.'-age-terms-error' : null" class="mt-4" :testid="$testId.'-age-terms'" />
    <x-input-error :messages="$active ? $bag->get('age_terms') : []" :id="$idPrefix.'-age-terms-error'" class="mt-2" />

    <x-auth.registration-guard />
    <x-input-error :messages="$active ? $bag->get('registration') : []" class="mt-4" data-testid="{{ $testId }}-refused" />

    <x-primary-button class="mt-6 w-full" data-testid="{{ $testId }}-submit">
        {{ __('auth.register.action') }}
    </x-primary-button>
</form>
