@php
    /*
     * Engagement's overview (EngagementOverviewPage): the header band with its
     * figures, what is waiting on someone, the medals earned most in the last 7
     * days, and the quests running.
     */
    $columns = '--rg-admin-table-columns: minmax(200px, 1.4fr) 120px 150px; --rg-admin-table-min-width: 480px';
    $most = max([1, ...array_column($earned, 'count')]);
@endphp

<div class="rg-admin rg-admin-screen">
    <section class="rg-admin-page-header" aria-labelledby="rg-admin-engagement-overview-title">
        <div class="rg-admin-page-header__text">
            <h1 id="rg-admin-engagement-overview-title" class="rg-admin-page-header__title">Engagement</h1>
            <p class="rg-admin-page-header__description">Levels, medals, streaks, quests, leaderboards and titles, built from one set of signals.</p>
        </div>
        <dl class="rg-admin-stats">
            <div class="rg-admin-stat">
                <dt class="rg-admin-stat__label">Members with XP</dt>
                <dd class="rg-admin-stat__value">{{ number_format($members) }}</dd>
            </div>
            <div class="rg-admin-stat">
                <dt class="rg-admin-stat__label">Quests running</dt>
                <dd class="rg-admin-stat__value">{{ number_format($quests) }}</dd>
            </div>
            <div class="rg-admin-stat">
                <dt class="rg-admin-stat__label">Leaderboards running</dt>
                <dd class="rg-admin-stat__value">{{ number_format($boards) }}</dd>
            </div>
            <div class="rg-admin-stat">
                <dt class="rg-admin-stat__label">Showing a title</dt>
                <dd class="rg-admin-stat__value">{{ number_format($titled) }}</dd>
            </div>
            <div class="rg-admin-stat">
                <dt class="rg-admin-stat__label">Money prizes</dt>
                <dd class="rg-admin-stat__value">Off</dd>
            </div>
        </dl>
    </section>

    <div class="rg-admin-screen__body">
        <div class="rg-admin-overview__cards">
            <x-admin.ui.card title="Needs attention" description="What is waiting on someone." flush>
                @if ($attention === [])
                    <p class="rg-admin-overview__none">Nothing is waiting.</p>
                @else
                    <ul class="rg-admin-overview__attention">
                        @foreach ($attention as $item)
                            <li>
                                <a href="{{ $item['href'] }}" class="rg-admin-overview__item">
                                    <x-admin.ui.icon :name="$item['icon']" :size="18" />
                                    <span>{{ $item['text'] }}</span>
                                    <x-admin.ui.icon name="chevron-right" :size="16" />
                                </a>
                            </li>
                        @endforeach
                    </ul>
                @endif
            </x-admin.ui.card>

            <x-admin.ui.card title="Medals earned, last 7 days" description="Most earned first.">
                @if ($earned === [])
                    <p class="rg-admin-hint">No medal was earned in the last 7 days.</p>
                @else
                    <dl class="rg-admin-overview__bars">
                        @foreach ($earned as $medal)
                            <div class="rg-admin-overview__bar">
                                <dt><a href="{{ $medal['href'] }}" class="rg-admin-link">{{ $medal['name'] }}</a></dt>
                                <dd><span style="inline-size: {{ round($medal['count'] * 100 / $most, 1) }}%"></span>{{ number_format($medal['count']) }}</dd>
                            </div>
                        @endforeach
                    </dl>
                @endif
            </x-admin.ui.card>
        </div>

        <div class="rg-admin-table">
            <div class="rg-admin-card__header">
                <h2 class="rg-admin-card__title">Quests running</h2>
            </div>
            <div class="rg-admin-table__scroll">
                <div class="rg-admin-table__grid" role="table" aria-label="Quests running" style="{{ $columns }}">
                    <div class="rg-admin-table__row rg-admin-table__row--head" role="row">
                        <div class="rg-admin-table__cell" role="columnheader">Quest</div>
                        <div class="rg-admin-table__cell" role="columnheader">Kind</div>
                        <div class="rg-admin-table__cell rg-admin-table__cell--end" role="columnheader">Completed, 7 days</div>
                    </div>
                    @forelse ($running as $quest)
                        <div class="rg-admin-table__row" role="row">
                            <div class="rg-admin-table__cell" role="cell"><a href="{{ $quest['href'] }}" class="rg-admin-table__name rg-admin-table__name--link">{{ $quest['name'] }}</a></div>
                            <div class="rg-admin-table__cell" role="cell">{{ $quest['kind'] }}</div>
                            <div class="rg-admin-table__cell rg-admin-table__cell--end rg-admin-tabular" role="cell">{{ number_format($quest['done']) }}</div>
                        </div>
                    @empty
                        <div class="rg-admin-table__row" role="row"><div class="rg-admin-table__cell" role="cell">No quest is running.</div></div>
                    @endforelse
                </div>
            </div>
        </div>
    </div>
</div>
