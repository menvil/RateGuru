{{-- What a funnel being built counts (FunnelPreview): in a sentence, and the people of each step in its order. --}}
<div class="rg-admin-funnel-editor__preview" role="status" aria-live="polite" @if ($waiting) aria-busy="true" @endif data-testid="funnel-preview">
    <x-admin.ui.icon name="activity" :size="16" />
    <span>{{ $text }}</span>
    @if ($steps !== [])
        <span class="rg-admin-funnel-editor__preview-steps" title="The people of each step">
            @foreach ($steps as $people)
                @unless ($loop->first)<x-admin.ui.icon name="arrow-right" :size="12" />@endunless
                <span>{{ $people }}</span>
            @endforeach
        </span>
    @endif
</div>
