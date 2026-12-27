@use('App\Http\Requests\Auth\ResetPasswordRequest')

{{-- An account's first password: its letter's link says so, and the page speaks of setting one. --}}
@php($first = $request->query(ResetPasswordRequest::FIRST_FIELD) === '1')

<x-guest-layout :title="$first ? __('profile.password.set_title') : __('auth.forgot_password.title')">
    <form method="POST" action="{{ route('password.store') }}" data-submit-once>
        @csrf

        <!-- Password Reset Token -->
        <input type="hidden" name="token" value="{{ $request->route('token') }}">

        @if ($first)
            <input type="hidden" name="{{ ResetPasswordRequest::FIRST_FIELD }}" value="1">
        @endif

        <!-- Email Address -->
        <div>
            <x-input-label for="email" :value="__('auth.fields.email')" />
            <x-text-input id="email" class="block mt-1 w-full" type="email" name="email" :value="is_string($resetEmail = old('email', $request->email)) ? $resetEmail : ''" required autofocus autocomplete="username" />
            <x-input-error :messages="$errors->get('email')" class="mt-2" />
        </div>

        <!-- Password -->
        <div class="mt-4">
            <x-input-label for="password" :value="__('auth.fields.password')" />
            <x-text-input id="password" class="block mt-1 w-full" type="password" name="password" required autocomplete="new-password" />
            <x-input-error :messages="$errors->get('password')" class="mt-2" />
        </div>

        <!-- Confirm Password -->
        <div class="mt-4">
            <x-input-label for="password_confirmation" :value="__('auth.fields.password_confirmation')" />

            <x-text-input id="password_confirmation" class="block mt-1 w-full"
                                type="password"
                                name="password_confirmation" required autocomplete="new-password" />

            <x-input-error :messages="$errors->get('password_confirmation')" class="mt-2" />
        </div>

        <div class="flex items-center justify-end mt-4">
            <x-primary-button>
                {{ $first ? __('profile.password.set_title') : __('auth.reset_password.action') }}
            </x-primary-button>
        </div>
    </form>
</x-guest-layout>
