{{--
    Media diagnostics' Failed videos and photos (App\Livewire\Admin\FailedUploads):
    each with what it is for, why it failed, and Retry, or why trying again is
    no use.
--}}
<section id="rg-admin-media-failed" class="rg-admin-card rg-admin-media__failed" aria-labelledby="rg-admin-media-failed-title" data-testid="failed-uploads">
    <div class="rg-admin-card__body rg-admin-media__jobs-head">
        <div class="rg-admin-section-label"><h2 id="rg-admin-media-failed-title" class="rg-admin-section-label__text">Failed videos and photos</h2></div>
        @if ($retryAll)
            <x-admin.ui.button size="sm" icon="rotate-ccw" wire:click="retryAll" wire:loading.attr="disabled" wire:target="retryAll,retry">Retry all</x-admin.ui.button>
        @endif
    </div>
    @forelse ($rows as $row)
        <div class="rg-admin-media__job" wire:key="failed-{{ $row['key'] }}" data-testid="failed-upload">
            <span class="rg-admin-media__job-icon" aria-hidden="true"><x-admin.ui.icon name="circle-x" :size="16" /></span>
            <div class="rg-admin-media__job-body">
                <div class="rg-admin-media__job-head">
                    <span class="rg-admin-media__job-what">{{ $row['what'] }}</span>
                    @if ($row['assetId'] !== null)
                        <span class="rg-admin-media__mono">#{{ $row['assetId'] }}</span>
                    @endif
                    <span class="rg-admin-media__job-time">{{ $row['failedAt'] }}</span>
                </div>
                @if ($row['for'] !== null)
                    <p class="rg-admin-media__job-for">
                        @if ($row['for']['url'] !== null)
                            <a class="rg-admin-link" href="{{ $row['for']['url'] }}">{{ $row['for']['label'] }}</a>
                        @else
                            {{ $row['for']['label'] }}
                        @endif
                        @if ($row['from'] !== null)
                            · from <a class="rg-admin-link" href="{{ $row['from']['url'] }}" target="_blank" rel="noopener noreferrer nofollow">{{ $row['from']['host'] }}<span class="rg-admin-sr-only"> (opens in a new tab)</span></a>
                        @endif
                    </p>
                @endif
                <p class="rg-admin-media__exception">{{ $row['reason'] }}</p>
                @if ($row['note'] !== null)
                    <p class="rg-admin-media__job-for">{{ $row['note'] }}</p>
                @endif
            </div>
            @if ($row['retry'])
                <x-admin.ui.button size="sm" wire:click="retry({{ $row['assetId'] }})" wire:loading.attr="disabled" wire:target="retryAll,retry">Retry<span class="rg-admin-sr-only"> upload #{{ $row['assetId'] }}</span></x-admin.ui.button>
            @endif
        </div>
    @empty
        <p class="rg-admin-reports__note rg-admin-media__card-note">Nothing failed in the last {{ \App\Queries\Media\FailedUploadsQuery::DAYS }} days.</p>
    @endforelse
    @if ($more > 0)
        <div class="rg-admin-media__more">
            <x-admin.ui.button size="sm" variant="ghost" wire:click="showMore">Show {{ min($more, \App\Livewire\Admin\FailedUploads::STEP) }} more of {{ number_format($more) }}</x-admin.ui.button>
        </div>
    @endif
</section>
