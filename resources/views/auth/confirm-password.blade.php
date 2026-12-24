{{--
    Confirming that whoever holds the session holds the account too
    (RecentConfirmation): the password, or — for an account without one — a
    sign-in again with a provider connected to it. An account with neither
    available can still set a password: the link goes to its own mailbox.
--}}
<x-guest-layout>
    @if ($hasPassword)
        <div class="mb-4 text-sm text-rg-muted">
            {{ __('auth.confirm_password.intro') }}
        </div>

        <form method="POST" action="{{ route('password.confirm') }}" data-submit-once>
            @csrf

            <!-- Password -->
            <div>
                <x-input-label for="password" :value="__('auth.fields.password')" />

                <x-text-input id="password" class="block mt-1 w-full"
                                type="password"
                                name="password"
                                required autocomplete="current-password" />

                <x-input-error :messages="$errors->get('password')" class="mt-2" />
            </div>

            <div class="flex justify-end mt-4">
                <x-primary-button>
                    {{ __('auth.confirm_password.action') }}
                </x-primary-button>
            </div>
        </form>
    @else
        <div class="mb-4 text-sm text-rg-muted">
            {{ __('auth.confirm_identity.intro') }}
        </div>

        <x-input-error :messages="$errors->get('provider')" class="mb-4" role="alert" data-testid="confirm-identity-error" />

        @if ($providers !== [])
            <div class="space-y-3" data-testid="confirm-identity-providers">
                @foreach ($providers as $provider)
                    <form method="POST" action="{{ route('password.confirm.provider', ['provider' => $provider->value]) }}" data-submit-once>
                        @csrf

                        <button
                            type="submit"
                            class="inline-flex h-[38px] w-full items-center justify-center gap-2 rounded-rgControl border border-rg-border2 bg-rg-card px-4 text-[13px] font-semibold text-rg-text2 transition-colors hover:bg-rg-card2 hover:text-rg-text focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-rg-accent focus-visible:ring-offset-2 focus-visible:ring-offset-rg-card"
                            data-testid="confirm-identity-{{ $provider->value }}"
                        >
                            <x-auth.social-provider-icon :provider="$provider" />
                            {{ __('auth.confirm_identity.continue_with', ['provider' => $provider->label()]) }}
                        </button>
                    </form>
                @endforeach
            </div>
        @else
            <p class="text-sm text-rg-text2" data-testid="confirm-identity-no-method">
                {{ __('auth.confirm_identity.no_method') }}
            </p>

            <form method="POST" action="{{ route('password.set-link') }}" class="mt-4 space-y-3" data-submit-once>
                @csrf

                <x-input-error :messages="$errors->passwordSetLink->get('email')" />

                @if (session('status') === 'password-set-link-sent')
                    <p class="text-sm text-rg-good" data-testid="confirm-identity-set-password-sent">{{ __('profile.password.set_sent', ['email' => auth()->user()?->email]) }}</p>
                @endif

                <x-auth.link-wait :minutes="session('password-set-link-wait')" data-testid="confirm-identity-set-password-wait" />

                <div class="flex justify-end">
                    <x-primary-button data-testid="confirm-identity-set-password">
                        {{ __('auth.social.unavailable_set_password') }}
                    </x-primary-button>
                </div>
            </form>
        @endif
    @endif
</x-guest-layout>
