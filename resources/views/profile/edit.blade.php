<x-app-layout>
    <x-slot name="header">
        <h2 class="text-xl font-semibold leading-tight text-rg-text">
            {{ __('profile.edit_profile') }}
        </h2>
    </x-slot>

    <div class="py-8">
        <div class="mx-auto max-w-4xl space-y-6 px-4 sm:px-6 lg:px-8">
            <div class="rounded-rgCard border border-rg-border bg-rg-card p-5 sm:p-6">
                <div class="max-w-xl">
                    @include('profile.partials.update-profile-information-form')
                </div>
            </div>

            <div class="rounded-rgCard border border-rg-border bg-rg-card p-5 sm:p-6">
                <div class="max-w-xl">
                    <livewire:profile.edit-profile-form />
                </div>
            </div>

            <div class="rounded-rgCard border border-rg-border bg-rg-card p-5 sm:p-6">
                <div class="max-w-xl">
                    @include('profile.partials.update-password-form')
                </div>
            </div>

            {{-- Shown when it has a provider to offer, and also when it has
                 something to say: a connect refused because the provider was
                 just turned off lands here with no provider left to list. --}}
            @if ($connectedAccounts->providers() !== []
                || session()->has(\App\Support\Profile\ConnectedAccountsResponse::STATUS_KEY)
                || $errors->getBag(\App\Support\Profile\ConnectedAccountsResponse::ERROR_BAG)->isNotEmpty())
                <div class="rounded-rgCard border border-rg-border bg-rg-card p-5 sm:p-6">
                    <div class="max-w-xl">
                        @include('profile.partials.connected-accounts')
                    </div>
                </div>
            @endif

            @if (app(\App\Support\Locale\LocaleManager::class)->offersChoice())
                <div class="rounded-rgCard border border-rg-border bg-rg-card p-5 sm:p-6">
                    <div class="max-w-xl">
                        <livewire:settings.user-locale-settings />
                    </div>
                </div>
            @endif

            {{-- Sizes and units, while a question has a regional scale (docs/rating/configurable-voting.md, "Regional scales"). --}}
            @if (app(\App\Support\Rating\RatingConfigurationManager::class)->activeGroups()->contains(fn ($group) => $group->currentScales()->isNotEmpty()))
                <div class="rounded-rgCard border border-rg-border bg-rg-card p-5 sm:p-6">
                    <div class="max-w-xl">
                        <livewire:rating.sizes-and-units />
                    </div>
                </div>
            @endif

            <div class="rounded-rgCard border border-rg-border bg-rg-card p-5 sm:p-6" data-testid="content-mode-settings">
                <div class="max-w-xl">
                    <h2 class="text-base font-semibold text-rg-text">{{ __('ui.content_mode.title') }}</h2>
                    <p class="mt-1 mb-4 text-sm text-rg-muted">{{ __('ui.content_mode.description') }}</p>
                    <livewire:feed.content-mode-switcher layout="menu" />
                </div>
            </div>

            <div class="rounded-rgCard border border-rg-border bg-rg-card p-5 sm:p-6">
                <div class="max-w-xl" data-testid="notification-settings-section">
                    <h2 class="text-base font-semibold text-rg-text">{{ __('ui.settings.notifications') }}</h2>
                    <p class="mt-1 text-sm text-rg-muted">{{ __('ui.settings.notifications_description') }}</p>
                    <a href="{{ route('push.settings') }}" class="{{ \App\Support\View\ButtonLook::classes('secondary', 'md') }} mt-4">{{ __('ui.notifications.choices.open') }}</a>
                </div>
            </div>

            @if (app(\App\Support\Engagement\EngagementOnSite::class)->isForMember(auth()->user()))
                <div class="rounded-rgCard border border-rg-border bg-rg-card p-5 sm:p-6">
                    <div class="max-w-xl">
                        <livewire:settings.level-visibility-form />
                    </div>
                </div>
            @endif

            <div class="rounded-rgCard border border-rg-border bg-rg-card p-5 sm:p-6">
                <div class="max-w-xl">
                    @include('profile.partials.delete-user-form')
                </div>
            </div>
        </div>
    </div>
</x-app-layout>
