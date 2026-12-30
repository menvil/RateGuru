{{--
    The line between two steps, or after the last, with its + in the middle;
    once open, the steps that fit there beside it, or why none does.
--}}
<li class="rg-admin-games__connector" aria-label="{{ $last ? 'After step '.$position : 'Between steps '.$position.' and '.($position + 1) }}">
    <span class="rg-admin-games__connector-line" aria-hidden="true"></span>
    <button type="button" @class(['rg-admin-games__connector-add', 'rg-admin-games__connector-add--open' => $open]) wire:click="{{ $open ? 'closeInsert' : 'openInsert('.$position.')' }}" aria-expanded="{{ $open ? 'true' : 'false' }}" title="Add a step here" aria-label="Add a step here">
        <x-admin.ui.icon name="plus" :size="14" />
    </button>
    <span class="rg-admin-games__connector-line" aria-hidden="true"></span>
    @if ($open)
        {{--
            Always between the bars kept at the window's top and foot, scrolling inside when it is taller than the room it
            has: beside the + it moves up or down just as far as it must; under the + on a phone, it opens over it when the
            room under it is too short and the room over it longer. Placed by the screen's script (rgAdminGameFlowInsert,
            resources/js/admin/game-flow-insert.js, which the panel loads on the flow's editor).
        --}}
        <div
            class="rg-admin-games__connector-panel"
            x-data="rgAdminGameFlowInsert"
            x-init="$nextTick(() => fit())"
            x-on:click.outside="$wire.closeInsert()"
        >
            <p class="rg-admin-games__note rg-admin-games__connector-title">{{ $types === [] ? ($last ? 'No step fits after the last one.' : 'No step fits between these two.') : 'Steps that fit here' }}</p>
            @foreach ($types as $type)
                <button type="button" class="rg-admin-games__connector-option" wire:click="insertStep('{{ $type['type'] }}', {{ $position }})">
                    <x-admin.ui.icon :name="$type['icon']" :size="15" />
                    {{ $type['label'] }}
                </button>
            @endforeach
        </div>
    @endif
</li>
