@php
    /* One funnel of the list (FunnelList): what it counts in words, its figures or their skeletons, and its menu. */
    $figures = $row['figures'];
@endphp

<div @class(['rg-admin-table__row rg-admin-funnels__row', 'rg-admin-funnels__row--built-in' => $row['builtIn']]) role="row" wire:key="funnel-{{ $row['id'] }}" data-testid="funnel-row" data-funnel="{{ $row['id'] }}">
    <div class="rg-admin-table__cell rg-admin-table__cell--padded rg-admin-funnels__name" role="cell">
        @if ($row['broken'] !== null)
            <span class="rg-admin-funnels__title">{{ $row['name'] }}</span>
        @else
            <button type="button" id="rg-admin-funnel-open-{{ $row['id'] }}" class="rg-admin-funnels__title rg-admin-funnels__title--link" x-on:click="$dispatch('open-funnel', { id: '{{ $row['id'] }}' })">{{ $row['name'] }}</button>
        @endif
        <span class="rg-admin-funnels__meta">
            @if ($row['goal'])
                <span class="rg-admin-funnels__goal"><x-admin.ui.icon name="target" :size="12" />Goal</span>
            @endif
            {{ $row['meta'] }}
        </span>
    </div>
    <div class="rg-admin-table__cell rg-admin-table__cell--padded" role="cell">
        @if ($row['broken'] !== null)
            <span class="rg-admin-funnels__broken">{{ $row['broken'] }}</span>
        @else
            <span class="rg-admin-funnels__steps">
                @foreach ($row['steps'] as $step)
                    @unless ($loop->first)
                        <x-admin.ui.icon name="arrow-right" :size="12" class="rg-admin-funnels__to" />
                    @endunless
                    <span class="rg-admin-funnels__step" title="{{ $step['line'] }}">{{ $step['name'] }}@if ($step['of'] !== null)<span class="rg-admin-funnels__step-of">{{ $step['of'] }}</span>@endif</span>
                @endforeach
            </span>
        @endif
    </div>
    <div class="rg-admin-table__cell rg-admin-funnels__text" role="cell">{{ $row['order'] }}</div>
    <div class="rg-admin-table__cell rg-admin-funnels__text" role="cell">{{ $row['window'] }}</div>
    <div class="rg-admin-table__cell rg-admin-table__cell--padded rg-admin-funnels__text" role="cell">{{ $row['who'] }}</div>

    @if ($figures['state'] === 'read')
        <div class="rg-admin-table__cell rg-admin-table__cell--numeric rg-admin-funnels__figure" role="cell" data-testid="funnel-entered">{{ $figures['entered'] }}</div>
        <div class="rg-admin-table__cell rg-admin-table__cell--numeric" role="cell" data-testid="funnel-converted">
            <span class="rg-admin-funnels__figure">{{ $figures['converted'] }}</span>
            <span class="rg-admin-funnels__share">{{ $figures['share'] }}</span>
        </div>
        <div class="rg-admin-table__cell rg-admin-table__cell--numeric" role="cell" data-testid="funnel-change">
            @if ($figures['change'] === null)
                <x-admin.ui.skeleton width="48px" height="14px" class="rg-admin-funnels__skeleton" />
            @else
                <span @class(['rg-admin-funnels__change', 'rg-admin-funnels__change--up' => $figures['change']['tone'] === 'up', 'rg-admin-funnels__change--down' => $figures['change']['tone'] === 'down'])>{{ $figures['change']['text'] }}</span>
            @endif
        </div>
    @elseif ($figures['state'] === 'reading')
        @foreach (['44px', '52px', '48px'] as $width)
            <div class="rg-admin-table__cell rg-admin-table__cell--numeric" role="cell" aria-busy="true"><x-admin.ui.skeleton :width="$width" height="14px" class="rg-admin-funnels__skeleton" /></div>
        @endforeach
    @else
        @foreach ([$figures['state'] === 'failed' ? 'Not counted' : '—', '—', '—'] as $text)
            <div class="rg-admin-table__cell rg-admin-table__cell--numeric rg-admin-funnels__share" role="cell">{{ $text }}</div>
        @endforeach
    @endif

    <div class="rg-admin-table__cell rg-admin-table__cell--end" role="cell">
        <x-admin.ui.row-menu id="rg-admin-funnel-menu-{{ $row['id'] }}" :label="'More actions for '.$row['name']">
            @if ($row['broken'] === null)
                <x-admin.ui.menu-item icon="eye" x-on:click="$dispatch('open-funnel', { id: '{{ $row['id'] }}' })">Open</x-admin.ui.menu-item>
            @endif
            @if (! $row['builtIn'] && ! $row['archived'] && $row['broken'] === null)
                <x-admin.ui.menu-item icon="pencil" x-on:click="$dispatch('build-funnel', { what: '{{ $row['id'] }}' })">Edit</x-admin.ui.menu-item>
            @endif
            @if ($row['broken'] === null)
                <x-admin.ui.menu-item icon="copy-plus" :hint="$row['builtIn'] ? 'A funnel of your own to change' : null" x-on:click="$dispatch('build-funnel', { what: 'copy-{{ $row['id'] }}' })">Duplicate</x-admin.ui.menu-item>
            @endif
            @if (! $row['builtIn'])
                @if ($row['archived'])
                    <x-admin.ui.menu-item icon="archive-restore" :hint="$row['told'] ? 'Its postbacks stay off' : null" wire:click="unarchive({{ $row['id'] }}, {{ $row['version'] }})">Take out of the archive</x-admin.ui.menu-item>
                @else
                    <x-admin.ui.menu-item icon="archive" :hint="'Kept to be read, offered nowhere'.($row['told'] ? '; its postbacks are switched off' : '')" wire:click="archive({{ $row['id'] }}, {{ $row['version'] }})">Archive</x-admin.ui.menu-item>
                @endif
                <div class="rg-admin-menu__separator" role="separator"></div>
                <x-admin.ui.menu-item icon="trash-2" tone="danger" :disabled="$row['keptFor'] !== null" :hint="$row['keptFor']" wire:click="delete({{ $row['id'] }}, {{ $row['version'] }})">Delete</x-admin.ui.menu-item>
            @endif
        </x-admin.ui.row-menu>
    </div>
</div>
