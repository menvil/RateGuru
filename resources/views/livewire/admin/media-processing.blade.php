{{--
    Media diagnostics' Processing (App\Livewire\Admin\MediaProcessing): the
    videos and the pictures being made ready, each in one row of figures, read
    again every half minute while on screen, on its own. Failed leads to the
    list of them further down.
--}}
<section class="rg-admin-card rg-admin-card--clip" aria-labelledby="rg-admin-media-processing-title" data-testid="media-processing" wire:poll.{{ \App\Livewire\Admin\MediaProcessing::POLL_SECONDS }}s.visible>
    <div class="rg-admin-card__header">
        <h2 id="rg-admin-media-processing-title" class="rg-admin-card__title">Processing</h2>
        <p class="rg-admin-card__description">Uploads on their way to the pages that show them, as of now. Updates by itself.</p>
    </div>
    @foreach ($groups as $group)
        <div class="rg-admin-media__group" role="group" aria-labelledby="rg-admin-media-{{ $group['key'] }}" data-testid="media-processing-{{ $group['key'] }}">
            <h3 id="rg-admin-media-{{ $group['key'] }}" class="rg-admin-section-label__text rg-admin-media__group-title">{{ $group['title'] }}</h3>
            <div class="rg-admin-media__tiles">
                @foreach ($group['tiles'] as $tile)
                    @php($listed = $tile['listed'] ?? false)
                    <{{ $listed ? 'a' : 'div' }} @class(['rg-admin-media__tile', 'rg-admin-media__tile--action' => $listed]) @if ($listed) href="#rg-admin-media-failed" @endif>
                        <span class="rg-admin-overline">{{ $tile['label'] }}</span>
                        <span class="rg-admin-media__tile-value">
                            {{ $tile['value'] }}
                            @if ($tile['badge'] !== null)
                                <x-admin.ui.badge :tone="$tile['badge']['tone']">{{ $tile['badge']['label'] }}</x-admin.ui.badge>
                            @endif
                        </span>
                        <span class="rg-admin-table__meta rg-admin-table__meta--small">{{ $tile['note'] }}</span>
                    </{{ $listed ? 'a' : 'div' }}>
                @endforeach
            </div>
        </div>
    @endforeach
</section>
