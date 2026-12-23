{{--
    Notifications: what a member's bell tells them, then what this device
    gets. The browser's own state decides
    what shows first — notifications this browser can't receive, an iPhone
    outside its Home Screen app, notifications blocked, off, or on — and
    resources/js/push.js tells the page which subscription is this
    browser's; the choices are the page's.
--}}
<div
    data-testid="push-settings-page"
    class="mx-auto w-full max-w-[720px] min-w-0 px-4 py-6 sm:px-6"
    x-data="rgPushSettings({ publicKey: @js($publicKey), known: @js($subscription !== null), texts: @js(['failed' => __('push.settings.failed'), 'turnedOff' => __('push.settings.turned_off'), 'saved' => __('push.settings.saved')]) })"
    x-on:push-turned-off.window="state = 'off'"
    x-on:push-settings-saved.window="saved()"
>
    <h1 class="text-xl font-bold text-rg-text">{{ __('push.settings.title') }}</h1>

    @unless ($guest)
        <div class="mt-6 rounded-rgCard border border-rg-border bg-rg-card p-5 sm:p-6">
            <livewire:notifications.notice-choices />
        </div>
    @endunless

    {{-- A member's page has the bell's choices whatever pushes do; a guest's has nothing else. --}}
    <div
        data-testid="push-settings-device"
        @class([
            'mt-6 rounded-rgCard border border-rg-border bg-rg-card p-5 sm:p-6' => ! $guest,
            'hidden' => ! $guest && ! $available && $subscription === null,
        ])
    >
    @unless ($guest)
        <h2 class="text-base font-semibold text-rg-text">{{ __('ui.notifications.choices.device_heading') }}</h2>
    @endunless
    <p class="mt-1 text-sm text-rg-muted">{{ __('push.settings.lead') }}</p>

    <div @class(['space-y-4', 'mt-4' => ! $guest, 'mt-6' => $guest])>
        @if ($available)
            <p class="text-sm text-rg-text2" x-cloak x-show="state === 'unsupported'">{{ __('push.settings.unsupported') }}</p>
            <p class="text-sm text-rg-text2" x-cloak x-show="state === 'home-screen'">{{ __('push.settings.ios_home_screen') }}</p>
            <p class="text-sm text-rg-text2" x-cloak x-show="state === 'blocked'">{{ __('push.settings.blocked') }}</p>

            <div x-cloak x-show="state === 'off'" class="space-y-3">
                <p class="text-sm text-rg-text2">{{ __('push.settings.off') }}</p>
                <x-ui.button x-on:click="turnOn()" x-bind:disabled="busy" data-testid="push-settings-turn-on">{{ __('push.settings.turn_on') }}</x-ui.button>
            </div>
        @else
            {{-- Nobody new subscribes now; a device that has notifications on can still choose, rest or turn them off. --}}
            <p class="text-sm text-rg-text2" x-show="state !== 'on'" data-testid="push-settings-unavailable">{{ __('push.settings.unavailable') }}</p>
        @endif

        @if ($subscription !== null)
            <section x-cloak x-show="state === 'on'" class="space-y-4" data-testid="push-settings-choices">
                <p class="text-sm font-medium text-rg-text">
                    {{ $resting ? __('push.settings.paused_until', ['date' => $subscription->paused_until->timezone($subscription->timezone)->translatedFormat('j M')]) : __($subscription->installed_app ? 'push.settings.on_app' : 'push.settings.on') }}
                </p>

                <{{ $guest ? 'h2' : 'h3' }} class="text-base font-semibold text-rg-text">{{ __('push.settings.kinds_heading') }}</{{ $guest ? 'h2' : 'h3' }}>
                <ul class="space-y-3">
                    @foreach ($kinds as $kind)
                        <li class="flex items-start gap-3" wire:key="push-kind-{{ $kind->value }}">
                            {{-- The kit's checkbox shows no ring on a click; a keyboard's focus still shows. --}}
                            <x-ui.checkbox
                                id="push-kind-{{ $kind->value }}"
                                :checked="! in_array($kind->value, $subscription->kinds_off ?? [], true)"
                                wire:click="toggleKind('{{ $kind->value }}')"
                                class="mt-0.5 focus-visible:ring-2 focus-visible:ring-rg-accent focus-visible:ring-offset-2 focus-visible:ring-offset-rg-card"
                            />
                            <div>
                                <label for="push-kind-{{ $kind->value }}" class="cursor-pointer text-sm font-medium text-rg-text">{{ __('push.kinds.'.$kind->value.'.title') }}</label>
                                <p class="mt-0.5 text-xs text-rg-muted">{{ __('push.kinds.'.$kind->value.'.description') }}</p>
                            </div>
                        </li>
                    @endforeach
                </ul>

                <div class="flex flex-wrap items-center gap-3">
                    @if ($resting)
                        <x-ui.button variant="secondary" wire:click="resume">{{ __('push.settings.resume') }}</x-ui.button>
                    @else
                        <x-ui.button variant="secondary" wire:click="pause">{{ __('push.settings.pause') }}</x-ui.button>
                    @endif
                    <x-ui.button variant="ghost" x-on:click="turnOff()" x-bind:disabled="busy" data-testid="push-settings-turn-off">{{ __('push.settings.turn_off') }}</x-ui.button>
                    <p class="text-sm text-rg-muted" role="status" x-text="message"></p>
                </div>

                @if ($guest)
                    <p class="text-xs text-rg-muted">{{ __('push.settings.guest') }}</p>
                @endif
            </section>
        @endif

        <p class="text-sm text-rg-muted" role="status" x-cloak x-show="state !== 'on' && message !== ''" x-text="message"></p>
    </div>
    </div>
</div>

