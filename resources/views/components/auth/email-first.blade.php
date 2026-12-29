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

    "Forgot your password?" and "Set a password" email the link to that same
    email at once (password-link-form). "Forgot your password?" stands on the
    email step too, under the field, for whoever knows before Continue: with
    an address typed it emails the link to it, and what is refused of it comes
    back on that step; with none, it leads to the form that asks for one.

    `email` is an address to start with, behind the screen that says where a
    link went.
--}}
@use('App\Enums\AuthModalMode')
@use('App\Enums\SocialProvider')
@use('App\Http\Requests\Auth\EmailSignInRequest')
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
    $prefix = $isModal ? 'modal' : 'page';
    // The form that failed names itself; one drawn before it did is known by its fields. The email
    // step's own failure (an address it refused, without a script) comes back on the email step.
    $emailStepFailed = $active && old(EmailSignInRequest::STEP_FIELD) !== null;
    $failed = ! $active || $emailStepFailed ? null : (AuthModalMode::tryFrom((string) old(AuthSurfaceContext::MODE_FIELD)) ?? match (true) {
        old('name') !== null => AuthModalMode::Register,
        old('email') !== null => AuthModalMode::Login,
        default => null,
    });
    $emailStepErrors = $emailStepFailed ? ($errors ?? new ViewErrorBag)->getBag($isModal ? AuthSurfaceContext::ERROR_BAG : 'default')->get('email') : [];
    $step = match ($failed) {
        AuthModalMode::Login => 'password',
        AuthModalMode::Register => 'register',
        default => 'email',
    };
    $email = $failed !== null || $emailStepFailed ? (string) old('email', '') : (string) $email;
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
        {{-- Names this step's own submission, posted without a script, so a refusal comes back here. --}}
        <input type="hidden" name="{{ EmailSignInRequest::STEP_FIELD }}" value="1">
        <x-input-label :for="$prefix.'-email-first'" :value="__('auth.fields.email')" />
        <x-text-input
            :id="$prefix.'-email-first'"
            data-testid="{{ $prefix }}-email-first-email"
            data-auth-initial-focus
            class="mt-1 block w-full"
            type="email"
            name="email"
            x-model="email"
            x-bind:readonly="checking"
            required
            :autofocus="! $isModal && $step === 'email'"
            autocomplete="username"
            x-on:input="if ($el.value !== $el.defaultValue) { $el.form.querySelectorAll('[data-server-error]').forEach((error) => error.remove()) }"
        />
        <x-input-error :messages="$emailStepErrors" class="mt-2" x-show="error === ''" />
        <p class="mt-2 text-sm text-rg-danger" role="alert" x-show="error !== ''" x-text="error" style="display: none" data-testid="{{ $prefix }}-email-first-error"></p>
        @if ($isModal)
            {{-- For password-link.js, which has the answer without a reload: what was refused of the link asked for
                 below — an address with no account — said under this field. --}}
            <template data-refusal data-too-many="{{ __('auth.email_first.too_many') }}"><x-input-error :messages="['']" class="mt-2" role="alert" /></template>
        @endif
        {{-- Who knows already that the password is gone looks for this before Continue. Once an address is typed, the
             link goes to it (password-link-form), and the field says first when it is not one. Its name marks the
             request as this step's, so a refusal comes back here, under the field, and not on the password step; the
             words of a Continue that went wrong go, since they are not about this.
             With none typed, it leads to the form that asks for the address: in the dialog its own screen for it,
             switched to in place; on a page, the page of its own, by a link, since it goes there. That link stands
             without a script as well, whatever is typed: the script is what puts the address into that other form. --}}
        <div class="mt-2 flex justify-end">
            <x-auth.forgot-password-button
                :form="$prefix.'-password-link'"
                :name="EmailSignInRequest::STEP_FIELD"
                value="1"
                x-cloak
                x-show="email !== ''"
                x-bind:disabled="checking"
                x-on:click="if ($el.closest('form').elements.email.reportValidity()) { error = '' } else { $event.preventDefault() }"
                data-testid="{{ $prefix }}-email-first-forgot-password"
            />
            @if ($isModal)
                <x-auth.forgot-password-button
                    x-cloak
                    x-show="email === ''"
                    x-on:click="error = ''; $dispatch('open-auth-modal', { mode: '{{ AuthModalMode::ForgotPassword->value }}' })"
                    data-testid="modal-email-first-forgot-password-switch"
                />
            @else
                <x-auth.forgot-password-button :href="route('password.request')" x-show="email === ''" data-testid="page-email-first-forgot-password-page" />
            @endif
        </div>
        <x-primary-button class="mt-6 w-full" x-bind:disabled="checking" data-testid="{{ $prefix }}-email-first-continue">
            {{ __('auth.email_first.continue') }}
        </x-primary-button>
    </form>

    {{-- The email the step is for, and the way back to it. --}}
    <p class="mb-4 flex flex-wrap items-center gap-x-2 text-sm text-rg-text2" x-show="step !== 'email'" @style(['display: none' => $step === 'email'])>
        <span class="min-w-0 break-all font-semibold text-rg-text" dir="ltr" x-text="email" data-testid="{{ $prefix }}-email-first-shown">{{ $email }}</span>
        <button
            type="button"
            class="cursor-pointer rounded-md font-semibold text-rg-accent2 hover:text-rg-text focus:outline-none focus-visible:ring-2 focus-visible:ring-rg-accent"
            x-on:click="change()"
            data-testid="{{ $prefix }}-email-first-change"
        >{{ __('auth.email_first.change') }}</button>
    </p>

    <div x-show="step === 'password'" @style(['display: none' => $step !== 'password']) data-email-first-panel="password">
        <x-auth.login-form :surface="$surface" :return-to="$returnTo" :active="$failed === AuthModalMode::Login" />
    </div>

    <div x-show="step === 'register'" @style(['display: none' => $step !== 'register']) data-email-first-panel="register">
        <x-auth.register-form :surface="$surface" :return-to="$returnTo" :active="$failed === AuthModalMode::Register" />
    </div>

    <div class="space-y-3 text-sm text-rg-text2" x-show="step === 'provider'" style="display: none" data-email-first-panel="provider" data-testid="{{ $prefix }}-email-first-provider">
        {{-- The step has no field: its words take the focus, to be read out, and a text shows no ring as a link would. --}}
        <div class="space-y-3 focus:outline-none" tabindex="-1" data-auth-initial-focus data-testid="{{ $prefix }}-email-first-provider-lines">
            <template x-for="provider in providers" x-bind:key="provider.value">
                <p x-text="providerLine(provider)"></p>
            </template>
        </div>
        <p>
            <button
                type="submit"
                form="{{ $prefix }}-password-link"
                name="{{ AuthSurfaceContext::SET_FIELD }}"
                value="1"
                class="{{ $setPasswordClasses }}"
                data-testid="{{ $prefix }}-email-first-set-password"
            >{{ __('auth.social.unavailable_set_password') }}</button>
        </p>
    </div>

    <x-auth.password-link-form :id="$prefix.'-password-link'" :surface="$surface" :return-to="$returnTo" :email="$email" x-on:submit="$el.elements.email.value = email" />
</div>
