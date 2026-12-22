{{--
    Latest clicks on Traffic sources' Campaigns: the newest clicks on every
    network link, read again every half minute while on screen, on its own —
    the rest of the page is never read again for it. A click that came in
    since the previous read is marked New until the next one.
--}}
<section class="rg-admin-traffic__panel" data-testid="traffic-latest-clicks" wire:poll.{{ \App\Livewire\Admin\TrafficLatestClicks::POLL_SECONDS }}s.visible>
    <header class="rg-admin-traffic__perf-head">
        <div>
            <h2 class="rg-admin-traffic__panel-title">Latest clicks</h2>
            <p class="rg-admin-traffic__note">Every network link, newest first. Start a campaign and its first clicks show up here within a minute, already under its ID. Only this list updates by itself; the rest of the page stays as it is until you reload it or change a filter.</p>
        </div>
        <span class="rg-admin-traffic__live"><span class="rg-admin-traffic__live-dot"></span>Live</span>
    </header>
    @forelse ($clicks as $click)
        <div @class(['rg-admin-traffic__click', 'rg-admin-traffic__click--new' => $click['new']]) wire:key="traffic-latest-click-{{ $click['id'] }}" data-testid="traffic-latest-click">
            <span class="rg-admin-traffic__click-time">
                <span class="rg-admin-traffic__note">{{ $click['at']->format('H:i') }}</span>
                @if ($click['new'])
                    <span class="rg-admin-traffic__click-new" data-testid="traffic-latest-click-new">New</span>
                @endif
            </span>
            <span class="rg-admin-traffic__click-text">
                <span class="rg-admin-traffic__perf-title">{{ $click['name'] }}</span>
                <span class="rg-admin-traffic__mono rg-admin-traffic__note">{{ $click['query'] }}</span>
            </span>
            <span class="rg-admin-traffic__note">{{ $click['where'] }}</span>
        </div>
    @empty
        <p class="rg-admin-traffic__note">No paid click yet. Paste a source’s link into a campaign and its first clicks show here.</p>
    @endforelse
</section>
