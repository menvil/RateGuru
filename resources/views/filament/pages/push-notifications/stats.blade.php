@php
    /*
     * Growth → Notifications, Stats (docs/architecture/push.md, "Statistics"):
     * who is subscribed, what became of the asking and install windows, what
     * became of each kind of push, and how much the installed app is used,
     * over the days chosen. What people did after a notification or the app
     * is in Analytics, under the sources Notifications and Installed app.
     */
    $percent = fn (int $part, int $whole): string => $whole > 0 ? round($part * 100 / $whole).'%' : '—';
    $stepNames = ['shown' => 'Shown', 'accepted' => 'Accepted', 'how_to' => 'Show me how', 'dismissed' => 'Not now', 'allowed' => 'Allowed', 'blocked' => 'Blocked', 'no_answer' => 'No answer'];
    $askColumns = '--rg-admin-table-columns: minmax(200px, 1.4fr) repeat(7, minmax(80px, 1fr)); --rg-admin-table-min-width: 860px';
    $pushColumns = '--rg-admin-table-columns: minmax(160px, 1.4fr) repeat(6, minmax(80px, 1fr)); --rg-admin-table-min-width: 760px';
@endphp

<div class="rg-admin-toolbar" data-testid="push-stats">
    <span class="rg-admin-label">The last {{ $stats['days'] }} days</span>
    <div x-data="{ days: @js((string) $stats['days']) }" x-init="$watch('days', (value) => $wire.set('statsDays', Number(value)))">
        <x-admin.ui.segmented label="Days" :options="['7' => '7 days', '30' => '30 days', '90' => '90 days']" :value="(string) $stats['days']" x-model="days" compact />
    </div>
</div>

<x-admin.ui.card title="Subscribed now" description="Devices with notifications on, whatever the days chosen.">
    <dl class="rg-admin-stats">
        <div class="rg-admin-stat">
            <dt class="rg-admin-stat__label">Devices</dt>
            <dd class="rg-admin-stat__value">{{ number_format($stats['subscribers']['total']) }}</dd>
        </div>
        <div class="rg-admin-stat">
            <dt class="rg-admin-stat__label">Members’</dt>
            <dd class="rg-admin-stat__value">{{ number_format($stats['subscribers']['members']) }}</dd>
        </div>
        <div class="rg-admin-stat">
            <dt class="rg-admin-stat__label">Guests’</dt>
            <dd class="rg-admin-stat__value">{{ number_format($stats['subscribers']['total'] - $stats['subscribers']['members']) }}</dd>
        </div>
        <div class="rg-admin-stat">
            <dt class="rg-admin-stat__label">In the installed app</dt>
            <dd class="rg-admin-stat__value">{{ number_format($stats['subscribers']['inApp']) }}</dd>
        </div>
    </dl>
    @if ($stats['subscribers']['total'] > 0)
        <p class="rg-admin-push__notice">
            By device: {{ collect($stats['subscribers']['platforms'])->map(fn (int $count, string $platform): string => $platform.' '.number_format($count))->implode(' · ') }}.
            By language: {{ collect($stats['subscribers']['locales'])->map(fn (int $count, string $locale): string => $locale.' '.number_format($count))->implode(' · ') }}.
        </p>
    @endif
</x-admin.ui.card>

@foreach ($stats['offers'] as $offer => $asks)
    <div class="rg-admin-table" data-testid="push-stats-{{ $offer }}">
        <div class="rg-admin-toolbar">
            <span class="rg-admin-label">{{ $asks['label'] }}</span>
            <span class="rg-admin-toolbar__count">
                {{-- Yes is the window's own yes: its main button, or Show me how where the browser has no question of its own. --}}
                {{ $percent($asks['total']['accepted'] + $asks['total']['how_to'], $asks['total']['shown']) }} of those shown said yes
                @if ($asks['total']['accepted'] > 0)
                    · {{ $percent($asks['total']['allowed'], $asks['total']['accepted']) }} of {{ $offer === 'push' ? 'Notify me' : 'Install' }} then {{ $offer === 'push' ? 'allowed by the browser' : 'installed' }}
                    @if ($offer === 'push')
                        · {{ $percent($asks['total']['no_answer'], $asks['total']['accepted']) }} got no answer from the browser
                    @endif
                @endif
            </span>
        </div>
        <div class="rg-admin-table__scroll">
            <div class="rg-admin-table__grid" role="table" aria-label="{{ $asks['label'] }}" style="{{ $askColumns }}">
                <div class="rg-admin-table__row rg-admin-table__row--head" role="row">
                    <div class="rg-admin-table__cell" role="columnheader">Moment</div>
                    @foreach ($stepNames as $name)
                        <div class="rg-admin-table__cell rg-admin-table__cell--numeric" role="columnheader">{{ $name }}</div>
                    @endforeach
                </div>
                @foreach ([...$asks['moments'], 'All moments' => $asks['total']] as $moment => $counts)
                    <div class="rg-admin-table__row" role="row" wire:key="push-stats-{{ $offer }}-{{ $loop->index }}">
                        <div class="rg-admin-table__cell" role="cell">{{ $moment }}</div>
                        @foreach (array_keys($stepNames) as $step)
                            <div class="rg-admin-table__cell rg-admin-table__cell--numeric" role="cell">{{ number_format($counts[$step]) }}</div>
                        @endforeach
                    </div>
                @endforeach
            </div>
        </div>
    </div>
@endforeach

<div class="rg-admin-table" data-testid="push-stats-pushes">
    <div class="rg-admin-toolbar">
        <span class="rg-admin-label">Pushes</span>
        @if ($stats['analyticsUrl'] !== null)
            <a href="{{ $stats['analyticsUrl'] }}" class="rg-admin-link">What people did next: Analytics, sources Notifications and Installed app</a>
        @endif
    </div>
    <div class="rg-admin-table__scroll">
        <div class="rg-admin-table__grid" role="table" aria-label="Pushes" style="{{ $pushColumns }}">
            <div class="rg-admin-table__row rg-admin-table__row--head" role="row">
                <div class="rg-admin-table__cell" role="columnheader">Kind</div>
                <div class="rg-admin-table__cell rg-admin-table__cell--numeric" role="columnheader">Sent</div>
                <div class="rg-admin-table__cell rg-admin-table__cell--numeric" role="columnheader">Shown</div>
                <div class="rg-admin-table__cell rg-admin-table__cell--numeric" role="columnheader">Opened</div>
                <div class="rg-admin-table__cell rg-admin-table__cell--numeric" role="columnheader">Opened of sent</div>
                <div class="rg-admin-table__cell rg-admin-table__cell--numeric" role="columnheader">Waiting</div>
                <div class="rg-admin-table__cell rg-admin-table__cell--numeric" role="columnheader">Didn’t go</div>
            </div>
            @foreach ($stats['pushes'] as $kind => $counts)
                <div class="rg-admin-table__row" role="row" wire:key="push-stats-kind-{{ $loop->index }}">
                    <div class="rg-admin-table__cell" role="cell">{{ $kind }}</div>
                    <div class="rg-admin-table__cell rg-admin-table__cell--numeric" role="cell">{{ number_format($counts['sent']) }}</div>
                    <div class="rg-admin-table__cell rg-admin-table__cell--numeric" role="cell">{{ number_format($counts['shown']) }}</div>
                    <div class="rg-admin-table__cell rg-admin-table__cell--numeric" role="cell">{{ number_format($counts['opened']) }}</div>
                    <div class="rg-admin-table__cell rg-admin-table__cell--numeric" role="cell">{{ $percent($counts['openedSent'], $counts['sent']) }}</div>
                    <div class="rg-admin-table__cell rg-admin-table__cell--numeric" role="cell">{{ number_format($counts['waiting']) }}</div>
                    <div class="rg-admin-table__cell rg-admin-table__cell--numeric" role="cell">{{ number_format($counts['dropped']) }}</div>
                </div>
            @endforeach
        </div>
    </div>
</div>

<x-admin.ui.card title="The installed app" description="Days on which a person opened the app, and the people — none for a browser that doesn’t let the site measure.">
    <dl class="rg-admin-stats">
        @foreach ($stats['app'] as $platform => $counts)
            <div class="rg-admin-stat">
                <dt class="rg-admin-stat__label">{{ $platform }}, people</dt>
                <dd class="rg-admin-stat__value">{{ number_format($counts['people']) }}</dd>
            </div>
        @endforeach
    </dl>
    <p class="rg-admin-push__notice">Days opened: {{ collect($stats['app'])->map(fn (array $counts, string $platform): string => $platform.' '.number_format($counts['opens']))->implode(' · ') }}.</p>
</x-admin.ui.card>
