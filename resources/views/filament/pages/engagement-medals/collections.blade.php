{{--
    The collections drawer (OVL-02, wide): each collection in order — its name
    renamed as it is left, Up and Down, how many medals are in it and the
    medals earned by collecting it, with how many of its medals each asks for;
    Delete while it is empty. A new collection at the foot. Each change is
    saved as it is made; closing draws the list again if anything changed.
--}}
<x-admin.ui.drawer title="Collections" subtitle="How medals are grouped on a profile, in this order. A collection’s key is fixed when it is made: a medal earned records it." wide id="rg-admin-engagement-collections" x-on:dismiss="$wire.closeCollections()">
    <ol class="rg-admin-engagement-collections">
        @foreach ($collectionRows as $index => $collection)
            <li class="rg-admin-engagement-collections__row" wire:key="collection-{{ $collection['id'] }}">
                <div class="rg-admin-engagement-collections__name">
                    <x-admin.ui.text-field
                        hide-label
                        :label="'Name of the '.$collection['key'].' collection'"
                        :id="'rg-admin-collection-'.$collection['id']"
                        :value="$collectionNames[$collection['id']] ?? ''"
                        :error="$errors->first('collectionNames.'.$collection['id']) ?: null"
                        maxlength="40"
                        wire:model="collectionNames.{{ $collection['id'] }}"
                        wire:blur="renameCollection({{ $collection['id'] }})"
                        wire:keydown.enter="renameCollection({{ $collection['id'] }})"
                    />
                    <span class="rg-admin-table__meta rg-admin-mono">{{ $collection['key'] }}</span>
                </div>
                <span class="rg-admin-engagement-collections__actions">
                    <x-admin.ui.icon-button variant="ghost" size="sm" icon="arrow-up" :label="'Move '.($collectionNames[$collection['id']] ?? '').' up'" :disabled="$index === 0" wire:click="moveCollection({{ $collection['id'] }}, -1)" />
                    <x-admin.ui.icon-button variant="ghost" size="sm" icon="arrow-down" :label="'Move '.($collectionNames[$collection['id']] ?? '').' down'" :disabled="$index === count($collectionRows) - 1" wire:click="moveCollection({{ $collection['id'] }}, 1)" />
                    <x-admin.ui.icon-button variant="ghost" size="sm" icon="trash-2" :label="'Delete '.($collectionNames[$collection['id']] ?? '')" :disabled="$collection['medals'] > 0 || $collection['collectedBy'] !== []" wire:click="deleteCollection({{ $collection['id'] }})" />
                </span>
                <p class="rg-admin-hint rg-admin-engagement-collections__about">
                    {{ $collection['medals'] === 1 ? '1 medal' : $collection['medals'].' medals' }} in it.
                    @foreach ($collection['collectedBy'] as $meta)
                        @if ($meta['excludes'])
                            <span>{{ $meta['name'] }} is not given to a member who collected its medals.</span>
                        @elseif ($meta['needs'] === null)
                            <span>{{ $meta['name'] }} counts the medals earned in it.</span>
                        @else
                            <span @class(['rg-admin-engagement-medals__waiting' => $meta['needs'] !== $collection['medals']])>
                                {{ $meta['name'] }} is earned by collecting {{ $meta['needs'] }} of them{{ $meta['needs'] !== $collection['medals'] ? ' — not all '.$collection['medals'] : '' }}.
                            </span>
                        @endif
                    @endforeach
                </p>
            </li>
        @endforeach
    </ol>

    <form class="rg-admin-engagement-collections__new" wire:submit="addCollection">
        <x-admin.ui.text-field label="New collection" id="rg-admin-collection-new" :value="$collectionName" :error="$errors->first('collectionName') ?: null" maxlength="40" placeholder="Seasonal" wire:model="collectionName" />
        <x-admin.ui.button type="submit" variant="secondary" size="sm" icon="plus">Add collection</x-admin.ui.button>
    </form>
</x-admin.ui.drawer>
