@php
    /*
     * Review an import (OVL-02, wide for a long list): every sample the model
     * found in it, in the order it was read, each with a box (FRM-07) — all
     * ticked, but one whose text the library already has, marked “Already in
     * the library” — its kind, language, the sample it answers, its text
     * exactly as written and its labels. Tick all and Tick none over the
     * list; Discard on the footer's left, Cancel, and Save with how many are
     * ticked — both asked first (OVL-01), over the drawer. An import decided
     * or gone meanwhile says so, and offers nothing.
     */
@endphp

<x-admin.ui.drawer
    id="rg-admin-studio-samples-review"
    wide
    :title="'Review '.$review['name']"
    :subtitle="$review['gone'] ? 'Nothing to review' : number_format($review['found']).' '.\Illuminate\Support\Str::plural('sample', $review['found']).' found · tick the ones to keep'"
    x-on:dismiss="$wire.closeReview()"
>
    <x-slot:leading>
        <x-admin.ui.icon name="files" :size="18" />
    </x-slot:leading>

    @if ($review['gone'])
        <div class="rg-admin-editor-drawer">
            <div class="rg-admin-editor-drawer__notice">
                <x-admin.ui.inline-notice tone="warning">This import was saved, discarded or failed meanwhile, so there is nothing left to review. The list shows it as it is.</x-admin.ui.inline-notice>
            </div>
        </div>
    @elseif ($review['samples'] === [])
        <div class="rg-admin-editor-drawer">
            <x-admin.ui.empty-state icon="search-x" title="No samples found">
                The model found no writing by people in this file. Discard it, or save it to keep nothing.
            </x-admin.ui.empty-state>
        </div>
    @else
        <div class="rg-admin-samples__review-bar">
            <span class="rg-admin-samples__review-count" role="status"><span x-text="$wire.ticked.length">{{ count($ticked) }}</span> of {{ number_format($review['found']) }} ticked{{ $review['duplicates'] > 0 ? ' · '.number_format($review['duplicates']).' already in the library' : '' }}</span>
            <x-admin.ui.button size="sm" variant="ghost" wire:click="tickAll">Tick all</x-admin.ui.button>
            <x-admin.ui.button size="sm" variant="ghost" wire:click="tickNone">Tick none</x-admin.ui.button>
        </div>

        <ol class="rg-admin-samples__review" aria-label="Samples found">
            @foreach ($review['samples'] as $sample)
                <li @class(['rg-admin-samples__found', 'rg-admin-samples__found--known' => $sample['inLibrary']]) wire:key="studio-sample-found-{{ $sample['id'] }}" data-testid="studio-sample-found-{{ $sample['id'] }}">
                    <x-admin.ui.checkbox
                        :label="'Keep '.\Illuminate\Support\Str::lower($sample['kind']).' '.$loop->iteration"
                        hide-label
                        id="rg-admin-studio-sample-tick-{{ $sample['id'] }}"
                        value="{{ $sample['id'] }}"
                        wire:model="ticked"
                    />
                    <div class="rg-admin-samples__found-body">
                        <div class="rg-admin-samples__found-meta">
                            <x-admin.ui.badge tone="outline">{{ $sample['kind'] }} {{ $loop->iteration }}</x-admin.ui.badge>
                            <span class="rg-admin-mono">{{ $sample['language'] }}</span>
                            @if ($sample['replyTo'] !== null)
                                <span class="rg-admin-table__meta rg-admin-table__meta--small">↳ answers {{ $sample['replyTo'] }}</span>
                            @endif
                            @if ($sample['inLibrary'])
                                <x-admin.ui.badge tone="neutral">Already in the library</x-admin.ui.badge>
                            @endif
                        </div>
                        <p class="rg-admin-samples__found-text">{{ $sample['text'] }}</p>
                        @if ($sample['labels'] !== [])
                            <dl class="rg-admin-samples__labels">
                                @foreach ($sample['labels'] as $labels)
                                    <div class="rg-admin-samples__label-row">
                                        <dt class="rg-admin-samples__axis">{{ $labels['axis'] }}</dt>
                                        <dd class="rg-admin-samples__values">{{ $labels['values'] }}</dd>
                                    </div>
                                @endforeach
                            </dl>
                        @endif
                    </div>
                </li>
            @endforeach
        </ol>
    @endif

    @unless ($review['gone'])
        <x-slot:footer>
            <x-admin.ui.button variant="danger" icon="trash-2" wire:click="askToDiscard({{ $review['id'] }})">Discard</x-admin.ui.button>
            <span class="rg-admin-editor-drawer__note"></span>
            <x-admin.ui.button x-on:click="dismiss()">Cancel</x-admin.ui.button>
            <x-admin.ui.button variant="primary" icon="save" wire:click="askToSave">Save to library (<span x-text="$wire.ticked.length">{{ count($ticked) }}</span>)</x-admin.ui.button>
        </x-slot:footer>
    @endunless
</x-admin.ui.drawer>
