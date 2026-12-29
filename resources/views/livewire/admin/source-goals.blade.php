@php
    /*
     * Analytics → Overview, under Traffic sources: the goal its column counts
     * (SourceGoals). Its figures go to the cells of the table, which is the
     * page's, each time they change; here is what they are, and when they
     * were read.
     */
@endphp

<div class="rg-admin-source-goals" data-testid="source-goals">
    <span wire:key="source-goals-of-{{ md5(json_encode([$state, $figures])) }}" x-init="$nextTick(() => $dispatch('source-goals', @js($figures)))" hidden></span>
    <p>
        @if ($state === 'uncounted')
            @if ($name === null)
                The goal chosen is gone. Choose another.
            @else
                “{{ $name }}” can’t be counted of this device alone, or not any more.
            @endif
        @elseif ($state === 'unread')
            The steps of the visits are being brought up to date, so no goal can be counted for now.
        @else
            <a href="{{ $href }}">{{ $name }}</a>: how many reached it, and their share of those who entered it and whose time is over. Each person counts once, for the source they came by when they started.
        @endif
    </p>
    <span class="rg-admin-source-goals__read">
        @if ($state === 'reading')
            <span aria-live="polite" data-testid="source-goals-counting">Counting…</span>
            <span wire:key="source-goals-read-{{ $asked }}" x-init="$wire.readFigures()" hidden></span>
        @elseif ($state === 'failed')
            <span>Not counted</span>
        @elseif ($readAt !== null)
            <span data-testid="source-goals-read-at">Goal read {{ $readAt }} UTC</span>
        @endif
        @if (in_array($state, ['reading', 'failed', 'read'], true))
            <x-admin.ui.button variant="ghost" size="sm" icon="refresh-cw" wire:click="refreshFigures" wire:loading.attr="disabled" wire:target="refreshFigures">Count again</x-admin.ui.button>
        @endif
    </span>
</div>
