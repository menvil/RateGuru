@php
    /*
     * Growth → Notifications: the mode, the VAPID keys and the
     * administrator's own devices. Everything shown is PushNotificationsPage's
     * view data; the subscription itself is the browser's, made by
     * rgAdminPushDevice (resources/js/admin/push-device.js, which the panel
     * loads on this screen) and handed to the page.
     */
    $columns = '--rg-admin-table-columns: minmax(200px, 1.4fr) 150px 150px 120px; --rg-admin-table-min-width: 640px';
    $testColumns = '--rg-admin-table-columns: minmax(180px, 1.2fr) 130px 130px 130px 130px; --rg-admin-table-min-width: 720px';
    $when = fn ($at): string => $at === null ? '—' : $at->timezone('UTC')->format('M j, H:i').' UTC';
@endphp

<div class="rg-admin rg-admin-screen rg-admin-push">
    <section class="rg-admin-page-header" aria-labelledby="rg-admin-push-title">
        <div class="rg-admin-page-header__text">
            <h1 id="rg-admin-push-title" class="rg-admin-page-header__title">Notifications</h1>
            <p class="rg-admin-page-header__description">
                Web push: at most one notification a day, sent at 19:00 in each person’s own time.
                Try it on your own devices first: the Test mode reaches administrators only.
            </p>
        </div>
    </section>

    <div class="rg-admin-screen__body">
        <x-admin.ui.tabs label="Notifications" :active="$tab" :items="$tabItems" />

        @if ($tab === 'messages')
            @include('filament.pages.push-notifications.messages')
        @elseif ($tab === 'asking')
            @include('filament.pages.push-notifications.asking')
        @elseif ($tab === 'stats')
            @include('filament.pages.push-notifications.stats')
        @else
            <x-admin.ui.card title="Who gets notifications" description="Off: nothing is asked and nothing is sent. Test: only administrators’ devices. On: everyone who subscribed.">
                <div x-data="{ mode: @js($mode->value) }" x-init="$watch('mode', (value) => $wire.setMode(value))" wire:key="push-mode-{{ $mode->value }}-{{ $lockVersion }}">
                    <x-admin.ui.segmented label="Who gets notifications" :options="$modes" :value="$mode->value" :disabled="! $hasKeys" x-model="mode" />
                </div>

                @unless ($hasKeys)
                    <x-admin.ui.inline-notice tone="info" class="rg-admin-push__notice">Create the keys below first: no browser can subscribe without them.</x-admin.ui.inline-notice>
                @endunless
            </x-admin.ui.card>

            <x-admin.ui.card title="Keys" description="The site’s VAPID key pair. Every browser subscribes with the public key, and every notification is signed with the private one, which is stored encrypted.">
                @if ($hasKeys && ! $keysReadable)
                    <x-admin.ui.inline-notice tone="danger">The private key can’t be read: the application key has changed since it was made. Nothing can be sent until there are new keys, and every browser then subscribes again.</x-admin.ui.inline-notice>
                    <x-admin.ui.button variant="primary" icon="key-round" wire:click="createKeys" wire:loading.attr="disabled">Create new keys</x-admin.ui.button>
                @elseif ($hasKeys)
                    <p class="rg-admin-table__meta">Created {{ $when($keysCreatedAt) }}. {{ $activeSubscriptions }} active {{ str('subscription')->plural($activeSubscriptions) }}.</p>
                    <x-admin.ui.locked-identifier id="rg-admin-push-public-key" label="Public key" :value="$publicKey" locked locked-note="Made once" />

                    @if ($activeSubscriptions === 0)
                        <x-admin.ui.button variant="secondary" icon="refresh-cw" wire:click="createKeys" wire:loading.attr="disabled">Replace keys</x-admin.ui.button>
                    @else
                        <p class="rg-admin-table__meta">The keys can’t be replaced while browsers are subscribed with them.</p>
                    @endif
                @else
                    <x-admin.ui.button variant="primary" icon="key-round" wire:click="createKeys" wire:loading.attr="disabled">Create keys</x-admin.ui.button>
                @endif
            </x-admin.ui.card>

            @if ($hasKeys && $keysReadable)
                <x-admin.ui.card title="My devices" description="Subscribe the browsers and installed apps you use, then send them a test: it arrives within seconds, whatever the mode.">
                    {{-- Keyed by the public key and the mode, so new keys or another mode draw the buttons afresh with them. --}}
                    <div
                        class="rg-admin-push__actions"
                        x-data="rgAdminPushDevice(@js($publicKey))"
                        wire:key="push-device-actions-{{ $publicKey }}-{{ $mode->value }}"
                    >
                        <x-admin.ui.button variant="secondary" icon="smartphone" x-on:click="subscribe()" x-bind:disabled="busy || {{ $mode === \App\Enums\PushMode::Off ? 'true' : 'false' }}" :disabled="$mode === \App\Enums\PushMode::Off">Subscribe this browser</x-admin.ui.button>
                        <x-admin.ui.button variant="primary" icon="play" wire:click="sendTest" wire:loading.attr="disabled" :disabled="$devices->isEmpty()">Send a test to my devices</x-admin.ui.button>
                        @if ($mode === \App\Enums\PushMode::Off)
                            <p class="rg-admin-table__meta">Choose Test or On above to subscribe a device. A test still goes to the devices already subscribed.</p>
                        @endif
                        <p class="rg-admin-table__meta" x-show="message !== ''" x-text="message" role="status"></p>
                    </div>

                    @if ($devices->isEmpty())
                        <p class="rg-admin-table__none">None of your devices is subscribed yet.</p>
                    @else
                        <div class="rg-admin-table">
                            <div class="rg-admin-table__scroll">
                                <div class="rg-admin-table__grid" role="table" aria-label="My devices" style="{{ $columns }}">
                                    <div class="rg-admin-table__row rg-admin-table__row--head" role="row">
                                        <div class="rg-admin-table__cell" role="columnheader">Device</div>
                                        <div class="rg-admin-table__cell" role="columnheader">Subscribed</div>
                                        <div class="rg-admin-table__cell" role="columnheader">Last seen</div>
                                        <div class="rg-admin-table__cell rg-admin-table__cell--end" role="columnheader">Actions</div>
                                    </div>
                                    @foreach ($devices as $device)
                                        <div class="rg-admin-table__row" role="row" wire:key="push-device-{{ $device->id }}">
                                            <div class="rg-admin-table__cell" role="cell">
                                                <span class="rg-admin-table__primary">{{ $device->browser->label() }} · {{ $device->platform->label() }}</span>
                                                <span class="rg-admin-table__meta">{{ $device->installed_app ? 'Installed app' : 'Browser' }} · {{ $device->timezone }}</span>
                                            </div>
                                            <div class="rg-admin-table__cell" role="cell">{{ $when($device->created_at) }}</div>
                                            <div class="rg-admin-table__cell" role="cell">{{ $when($device->last_seen_at) }}</div>
                                            <div class="rg-admin-table__cell rg-admin-table__cell--end" role="cell">
                                                <x-admin.ui.button variant="ghost" size="sm" icon="trash-2" wire:click="removeDevice({{ $device->id }})">Remove</x-admin.ui.button>
                                            </div>
                                        </div>
                                    @endforeach
                                </div>
                            </div>
                        </div>
                    @endif
                </x-admin.ui.card>

                @if ($tests->isNotEmpty())
                    <x-admin.ui.card title="Recent tests" description="Shown: the device displayed it. Opened: you clicked it.">
                        <div class="rg-admin-table">
                            <div class="rg-admin-table__scroll">
                                <div class="rg-admin-table__grid" role="table" aria-label="Recent tests" style="{{ $testColumns }}">
                                    <div class="rg-admin-table__row rg-admin-table__row--head" role="row">
                                        <div class="rg-admin-table__cell" role="columnheader">Device</div>
                                        <div class="rg-admin-table__cell" role="columnheader">State</div>
                                        <div class="rg-admin-table__cell" role="columnheader">Sent</div>
                                        <div class="rg-admin-table__cell" role="columnheader">Shown</div>
                                        <div class="rg-admin-table__cell" role="columnheader">Opened</div>
                                    </div>
                                    @foreach ($tests as $test)
                                        <div class="rg-admin-table__row" role="row" wire:key="push-test-{{ $test->id }}">
                                            <div class="rg-admin-table__cell" role="cell">{{ $test->subscription->browser->label() }} · {{ $test->subscription->platform->label() }}</div>
                                            <div class="rg-admin-table__cell" role="cell">
                                                <x-admin.ui.badge :tone="match ($test->status) { \App\Enums\PushDeliveryStatus::Sent => 'success', \App\Enums\PushDeliveryStatus::Pending, \App\Enums\PushDeliveryStatus::Sending => 'neutral', default => 'danger' }">{{ $test->status->label() }}{{ $test->http_status !== null && $test->status !== \App\Enums\PushDeliveryStatus::Sent ? ' · '.$test->http_status : '' }}</x-admin.ui.badge>
                                            </div>
                                            <div class="rg-admin-table__cell" role="cell">{{ $when($test->sent_at) }}</div>
                                            <div class="rg-admin-table__cell" role="cell">{{ $when($test->shown_at) }}</div>
                                            <div class="rg-admin-table__cell" role="cell">{{ $when($test->opened_at) }}</div>
                                        </div>
                                    @endforeach
                                </div>
                            </div>
                        </div>
                    </x-admin.ui.card>
                @endif
            @endif
        @endif
    </div>
</div>
