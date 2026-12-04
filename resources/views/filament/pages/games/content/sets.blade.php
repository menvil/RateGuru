{{--
    The game's content sets down the left, under their count and New set:
    each a link that opens it — a page load, so unsaved changes are asked
    about — with its rounds and the versions made from it. The set on screen
    is marked, holds its rounds under it on Rounds, and keeps its own
    settings a click away: its name, a copy of it, and delete or archive as
    far as its versions allow, with why. The archived sets fold away at the
    foot, each with Restore.
--}}
@php
    // The set on screen stays in the list where it is, archived or not.
    $shown = collect($sets)->filter(fn (array $item): bool => ! $item['archived'] || $item['current'])->values();
    $archived = collect($sets)->where('archived', true)->reject(fn (array $item): bool => $item['current'])->values();
@endphp
<div class="rg-admin-games__sets" x-data="{ archived: false, settings: false }">
    <div class="rg-admin-games__sets-head">
        <span class="rg-admin-games__rounds-title">Content sets <span class="rg-admin-games__rounds-count">· {{ $shown->count() }}</span></span>
        <x-admin.ui.button size="sm" icon="plus" wire:click="createSet(false)">New set</x-admin.ui.button>
    </div>

    <ul class="rg-admin-games__set-list rg-admin-games__set-column" aria-label="Content sets">
        @foreach ($shown as $item)
            @if ($item['current'])
                <li class="rg-admin-games__set-open" aria-current="true">
                    <div class="rg-admin-games__set-open-head">
                        <span class="rg-admin-games__set-item-text">
                            <span @class(['rg-admin-games__set-item-name', 'rg-admin-games__set-item-name--archived' => $item['archived']])>{{ $item['name'] }}</span>
                            <span class="rg-admin-games__note">{{ $item['use'] }}</span>
                        </span>
                        <button type="button" class="rg-admin-games__set-settings" x-on:click="settings = ! settings" x-bind:aria-expanded="settings" aria-controls="rg-admin-game-set-settings" title="Settings of this set">
                            <x-admin.ui.icon name="settings-2" :size="16" />
                            <span class="sr-only">Settings of this set</span>
                        </button>
                    </div>

                    <div id="rg-admin-game-set-settings" class="rg-admin-games__set-manage" x-cloak x-show="settings">
                        <x-admin.ui.text-field label="Name of this set" id="rg-admin-game-set-name" :value="$setName" wire:model="setName" x-on:change="$wire.renameSet()" />
                        <div class="rg-admin-games__set-tools">
                            <x-admin.ui.button size="sm" icon="copy" wire:click="createSet(true)">Copy set</x-admin.ui.button>
                            @if ($setManage['delete'] ?? false)
                                <x-admin.ui.button size="sm" icon="trash-2" wire:click="askSet('delete')">Delete set</x-admin.ui.button>
                            @endif
                            @if ($setManage['archive'] ?? false)
                                <x-admin.ui.button size="sm" icon="archive" wire:click="askSet('archive')">Archive set</x-admin.ui.button>
                            @endif
                        </div>
                        @if ($setManage !== null)
                            <p class="rg-admin-games__note rg-admin-games__set-manage-note">{{ $setManage['note'] }}</p>
                        @endif
                        <p class="rg-admin-games__note">Edits apply to this set only. Versions keep their own copy, so nothing live changes until a new version is published.</p>
                    </div>

                    @if ($pane === 'rounds')
                        <div class="rg-admin-games__set-rounds">
                            @include('filament.pages.games.content.rounds')
                        </div>
                    @endif
                </li>
            @else
                <li>
                    <a href="{{ $item['url'] }}" class="rg-admin-games__set-item">
                        <span class="rg-admin-games__set-item-text">
                            <span class="rg-admin-games__set-item-name">{{ $item['name'] }}</span>
                            <span class="rg-admin-games__note">{{ $item['use'] }}</span>
                        </span>
                        <x-admin.ui.icon name="chevron-right" :size="16" class="rg-admin-games__set-go" />
                    </a>
                </li>
            @endif
        @endforeach
    </ul>

    @if ($archived->isNotEmpty())
        <div class="rg-admin-games__set-foot">
            <button type="button" class="rg-admin-games__set-archived-toggle" x-on:click="archived = ! archived" x-bind:aria-expanded="archived">
                <x-admin.ui.icon name="archive" :size="14" />
                <span x-text="(archived ? 'Hide archived' : 'Show archived') + ' · {{ $archived->count() }}'">Show archived · {{ $archived->count() }}</span>
                <x-admin.ui.icon name="chevron-down" :size="14" x-bind:class="{ 'rg-admin-games__set-chevron--up': archived }" />
            </button>
            <ul class="rg-admin-games__set-list" aria-label="Archived content sets" x-cloak x-show="archived">
                @foreach ($archived as $item)
                    <li class="rg-admin-games__set-archived">
                        <span class="rg-admin-games__set-item-text">
                            <span class="rg-admin-games__set-item-name rg-admin-games__set-item-name--archived">{{ $item['name'] }}</span>
                            <span class="rg-admin-games__note">{{ $item['use'] }}</span>
                        </span>
                        <x-admin.ui.button size="sm" icon="rotate-ccw" wire:click="restoreSet({{ $item['id'] }})">Restore</x-admin.ui.button>
                    </li>
                @endforeach
            </ul>
        </div>
    @endif
</div>
