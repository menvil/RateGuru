{{--
    The game's content sets down the left, as a list: a search over their
    names; each set a link that opens it — a page load, so unsaved changes
    are asked about — with its rounds and the versions made from it, the one
    on screen marked; the archived ones folded away, each with Restore; then
    the set on screen's name, a copy of it or a new empty set, and delete or
    archive as far as its versions allow, with why.
--}}
@php
    // The set on screen stays in the list, archived or not.
    $shown = collect($sets)->filter(fn (array $item): bool => ! $item['archived'] || $item['current'])->values();
    $archived = collect($sets)->where('archived', true)->reject(fn (array $item): bool => $item['current'])->values();
@endphp
<div class="rg-admin-games__sets" x-data="{ archived: false, search: '' }">
    <div class="rg-admin-games__sets-head">
        <span class="rg-admin-games__rounds-title">Content sets <span class="rg-admin-games__rounds-count">· {{ $shown->count() }}</span></span>
    </div>

    @if ($shown->count() > 1)
        <div class="rg-admin-games__sets-search">
            <x-admin.ui.icon name="search" :size="14" />
            <input type="search" x-model="search" placeholder="Search sets" aria-label="Search content sets" class="rg-admin-games__sets-search-input">
        </div>
    @endif

    <ul class="rg-admin-games__set-list rg-admin-games__set-column" aria-label="Content sets">
        @foreach ($shown as $item)
            <li x-show="search === '' || {{ \Illuminate\Support\Js::from(mb_strtolower($item['name'])) }}.includes(search.toLowerCase())">
                <a href="{{ $item['url'] }}" @class(['rg-admin-games__set-item', 'rg-admin-games__set-item--current' => $item['current']]) @if ($item['current']) aria-current="true" @endif>
                    <span class="rg-admin-games__set-item-text">
                        <span @class(['rg-admin-games__set-item-name', 'rg-admin-games__set-item-name--archived' => $item['archived']])>{{ $item['name'] }}</span>
                        <span class="rg-admin-games__note">{{ $item['use'] }}</span>
                    </span>
                    <span class="rg-admin-games__set-check">
                        @if ($item['current'])
                            <x-admin.ui.icon name="check" :size="16" />
                        @endif
                    </span>
                </a>
            </li>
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

    <div class="rg-admin-games__set-manage">
        <x-admin.ui.text-field label="Name of this set" id="rg-admin-game-set-name" :value="$setName" wire:model="setName" x-on:change="$wire.renameSet()" />
        <div class="rg-admin-games__set-tools">
            <x-admin.ui.button size="sm" icon="copy" wire:click="createSet(true)">Copy set</x-admin.ui.button>
            <x-admin.ui.button size="sm" icon="plus" wire:click="createSet(false)">New set</x-admin.ui.button>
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
</div>
