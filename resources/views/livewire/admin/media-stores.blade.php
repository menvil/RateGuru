{{--
    Settings → Media's services (App\Livewire\Admin\MediaStores): where the
    site keeps its pictures and video now, a row for this server and each cloud
    service it can keep them at, how far a copying is, the drawer one is
    connected in, and the questions before the site keeps its media at one or
    one is disconnected.
--}}
<div data-testid="media-stores" @if ($copying) wire:poll.5s @endif>
    <x-admin.ui.card
        title="Where they are kept"
        description="Services the site can keep its pictures and video at. Connecting one, or copying files there, changes nothing visitors see."
        flush
    >
        @foreach ($rows as ['service' => $row, 'store' => $store, 'chosen' => $inUse, 'copy' => $copy, 'mirror' => $mirror])
            @php
                $isServer = $row === \App\Enums\MediaStoreProvider::Server;
                $connected = $isServer || $store !== null;
                $going = $copy?->isGoing() === true;
            @endphp
            <div class="rg-admin-switch-row" wire:key="media-store-{{ $row->value }}" data-testid="media-store-{{ $row->value }}">
                <div class="rg-admin-switch-row__text">
                    <div class="rg-admin-switch-row__head">
                        <span class="rg-admin-switch-row__label">{{ $row->label() }}</span>
                    </div>
                    <p class="rg-admin-switch-row__hint">
                        @if ($isServer)
                            Its own disk. Nothing to connect.
                        @elseif ($store !== null)
                            {{ $store->public_bucket }} and {{ $store->private_bucket }} · last tried {{ $store->checked_at->format('j M Y H:i') }}
                        @else
                            Two {{ $row->placeName() }}s: one open to everybody, one closed.
                        @endif
                    </p>
                    @if ($mirror !== null && ! $inUse && ! $going)
                        <p class="rg-admin-switch-row__hint" data-testid="media-store-mirror">
                            @if ($mirror->followed_until === null && $mirror->complete_at === null)
                                A copy of every file is being made here{{ $mirror->checked_at !== null ? ': '.number_format($mirror->files - $mirror->missing).' of '.number_format($mirror->files).' so far' : '' }}. {{ $mirror->problem }}
                            @elseif ($mirror->problem === null && $mirror->missing === 0)
                                A copy is kept here: every one of {{ number_format($mirror->files) }} files, compared on {{ $mirror->checked_at?->format('j M Y H:i') }}.
                            @else
                                A copy is kept here, and is behind: {{ number_format($mirror->missing) }} of {{ number_format($mirror->files) }} files were missing on {{ $mirror->checked_at?->format('j M Y H:i') }}. {{ $mirror->problem }}
                            @endif
                        </p>
                    @elseif ($copy !== null)
                        <p class="rg-admin-switch-row__hint" role="status" data-testid="media-store-copy">
                            @if ($going && $inUse)
                                Bringing what was stored at {{ $copy->source->label() }} while the site was moving: {{ number_format($copy->copied) }} files so far. It looks again {{ \App\Jobs\CopyMediaToStoreJob::LOOKS_AGAIN_AFTER_MINUTES }} minutes after the move, and is done then.
                            @elseif ($going)
                                Copying: {{ number_format($copy->copied) }}{{ $copy->files !== null ? ' new of '.number_format($copy->files).' files' : ' files' }} so far.
                            @elseif ($copy->finished_at === null)
                                Copying stopped answering after {{ number_format($copy->copied) }} files. Copy again to go on.
                            @elseif ($copy->failed > 0 || $copy->problem !== null)
                                Copied {{ number_format($copy->copied) }} files on {{ $copy->finished_at->format('j M H:i') }}; {{ $copy->failed > 0 ? number_format($copy->failed).' would not go' : 'then it stopped' }}. {{ $copy->problem }}
                            @else
                                Copied on {{ $copy->finished_at->format('j M Y H:i') }}: {{ number_format($copy->copied) }} new of {{ number_format((int) $copy->files) }} files.
                            @endif
                        </p>
                    @endif
                </div>
                @if ($inUse)
                    <x-admin.ui.badge tone="success">In use</x-admin.ui.badge>
                    @if ($copy !== null && ! $going)
                        <x-admin.ui.button size="sm" wire:click="copyTo('{{ $row->value }}')" aria-label="Copy the rest to {{ $row->label() }}">Copy the rest</x-admin.ui.button>
                    @endif
                @elseif ($connected)
                    @unless ($isServer)
                        <x-admin.ui.badge tone="outline">Connected</x-admin.ui.badge>
                    @endunless
                    <x-admin.ui.button size="sm" wire:click="copyTo('{{ $row->value }}')" :disabled="$going" aria-label="Copy the files to {{ $row->label() }}">Copy files there</x-admin.ui.button>
                    <x-admin.ui.button size="sm" wire:click="askToChoose('{{ $row->value }}')" :disabled="$going" aria-label="Keep media at {{ $row->label() }}">Keep media there</x-admin.ui.button>
                @endif
                @unless ($isServer)
                    @if ($store !== null && ! $inUse)
                        <x-admin.ui.button size="sm" variant="ghost" wire:click="askToDisconnect('{{ $row->value }}')" aria-label="Disconnect {{ $row->label() }}">Disconnect</x-admin.ui.button>
                    @endif
                    <x-admin.ui.button size="sm" wire:click="edit('{{ $row->value }}')" aria-label="{{ $store !== null ? 'Edit' : 'Connect' }} {{ $row->label() }}">{{ $store !== null ? 'Edit' : 'Connect' }}</x-admin.ui.button>
                @endunless
            </div>
        @endforeach
    </x-admin.ui.card>

    @if ($service !== null)
        @php
            $error = fn (string $field): ?string => $errors->first('form.'.$field) ?: null;
            $place = ucfirst($service->placeName());
            $kept = $hasKeys ? 'Saved. Leave empty to keep it.' : null;
            $each = $service->hasAKeyForEachPlace();
        @endphp
        <x-admin.ui.drawer
            id="rg-admin-media-store"
            :title="$service->label()"
            :subtitle="'Two '.$service->placeName().'s, spoken to over S3'"
            wire:key="media-store-drawer-{{ $service->value }}"
            x-on:dismiss="$wire.close()"
        >
            <form id="rg-admin-media-store-form" class="rg-admin-settings__store" wire:submit="save" autocomplete="off">
                <p class="rg-admin-switch-row__hint">Before anything is saved, a small file is written, read and deleted in both places. What doesn’t work isn’t kept.</p>

                @if ($lockVersion > 0 && ! $hasKeys)
                    <x-admin.ui.inline-notice tone="warning">The saved keys can’t be read: the site’s application key is not the one they were encrypted with. Enter them again.</x-admin.ui.inline-notice>
                @endif

                @if ($problem !== null)
                    <x-admin.ui.inline-notice tone="danger" data-testid="media-store-problem">{{ $problem }}</x-admin.ui.inline-notice>
                @endif

                <x-admin.ui.text-field label="S3 endpoint" id="rg-admin-media-store-endpoint" :value="$form['endpoint']" :placeholder="$service->exampleEndpoint()" :error="$error('endpoint')" inputmode="url" spellcheck="false" wire:model="form.endpoint" />

                <x-admin.ui.text-field :label="$place.' for what everybody sees'" id="rg-admin-media-store-public" :value="$form['public_bucket']" hint="Pictures and video on the site." :error="$error('public_bucket')" spellcheck="false" wire:model="form.public_bucket" />
                @if ($each)
                    <x-admin.ui.text-field label="Its password" type="password" id="rg-admin-media-store-public-secret" hint="{{ $kept ?? 'The one that can write, not the read-only one.' }}" :error="$error('public_secret')" autocomplete="new-password" wire:model="form.public_secret" />
                @endif

                <x-admin.ui.text-field :label="$place.' for what nobody sees'" id="rg-admin-media-store-private" :value="$form['private_bucket']" hint="Pictures a moderator hid and videos as they were uploaded. It must not be open to the public." :error="$error('private_bucket')" spellcheck="false" wire:model="form.private_bucket" />
                @if ($each)
                    <x-admin.ui.text-field label="Its password" type="password" id="rg-admin-media-store-private-secret" hint="{{ $kept ?? 'The one that can write, not the read-only one.' }}" :error="$error('private_secret')" autocomplete="new-password" wire:model="form.private_secret" />
                @else
                    <x-admin.ui.text-field label="Key" id="rg-admin-media-store-key" :value="$form['key']" hint="One that can read and write in these two places and nowhere else." :error="$error('key')" spellcheck="false" wire:model="form.key" />
                    <x-admin.ui.text-field label="Secret" type="password" id="rg-admin-media-store-secret" :hint="$kept" :error="$error('public_secret')" autocomplete="new-password" wire:model="form.public_secret" />
                @endif

                @if ($service->hasACdnThatForgets())
                    <x-admin.ui.text-field label="Zone ID" id="rg-admin-media-store-zone" :value="$form['cdn_zone']" hint="Of the media address’s domain. With the token below, a picture that is hidden or erased leaves Cloudflare’s cache at once." :error="$error('cdn_zone')" :required="false" spellcheck="false" wire:model="form.cdn_zone" />
                    <x-admin.ui.text-field label="Cache token" type="password" id="rg-admin-media-store-cache-token" hint="{{ $form['cdn_zone'] !== '' && $kept !== null ? $kept : 'An API token with one permission, Zone → Cache Purge, for that domain alone. Needed before the site keeps its media here.' }}" :error="$error('cdn_token')" :required="false" autocomplete="new-password" wire:model="form.cdn_token" />
                @endif
            </form>

            <x-slot:footer>
                <span class="rg-admin-reports__spacer"></span>
                <x-admin.ui.button x-on:click="dismiss()">Cancel</x-admin.ui.button>
                <x-admin.ui.button variant="primary" type="submit" form="rg-admin-media-store-form" wire:loading.attr="disabled" wire:target="save">Try and save</x-admin.ui.button>
            </x-slot:footer>
        </x-admin.ui.drawer>
    @endif

    @if ($to !== null)
        <x-admin.ui.confirm-dialog id="rg-admin-media-store-choose" title="Keep pictures and video at {{ $to->label() }}?" x-on:dismiss="$wire.close()">
            Everything uploaded from now on goes there, and every picture on the site comes from there. First it is asked whether it has every file, and whether the media address leads to it: without either, nothing changes. This can take a minute.
            @if ($to !== \App\Enums\MediaStoreProvider::Server && ! $to->hasACdnThatForgets())
                A CDN in front of it is not asked to forget a hidden or erased picture: it can stay open at its address for up to a week.
            @endif
            @if ($problem !== null)
                <x-slot:details><x-admin.ui.inline-notice tone="danger" data-testid="media-store-problem">{{ $problem }}</x-admin.ui.inline-notice></x-slot:details>
            @endif
            <x-slot:actions>
                <x-admin.ui.button x-on:click="dismiss()">Cancel</x-admin.ui.button>
                <x-admin.ui.button variant="primary" wire:click="choose" wire:loading.attr="disabled" wire:target="choose">{{ $without === null ? 'Keep media there' : 'Keep media there without '.($without === 1 ? 'that file' : 'those '.number_format($without).' files') }}</x-admin.ui.button>
            </x-slot:actions>
        </x-admin.ui.confirm-dialog>
    @endif

    @if ($leaving !== null)
        <x-admin.ui.confirm-dialog id="rg-admin-media-store-leave" title="Disconnect {{ $leaving->label() }}?" tone="warning" x-on:dismiss="$wire.close()">
            The site forgets its keys. The files there stay as they are.
            @if ($problem !== null)
                <x-slot:details><x-admin.ui.inline-notice tone="danger">{{ $problem }}</x-admin.ui.inline-notice></x-slot:details>
            @endif
            <x-slot:actions>
                <x-admin.ui.button x-on:click="dismiss()">Cancel</x-admin.ui.button>
                <x-admin.ui.button variant="primary" wire:click="disconnect">Disconnect</x-admin.ui.button>
            </x-slot:actions>
        </x-admin.ui.confirm-dialog>
    @endif
</div>
