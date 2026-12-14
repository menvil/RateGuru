{{--
    My Guru Journey: the member's level — its number and name — their XP and
    a bar towards the next level, then their active days and games played.
--}}
<div data-testid="guru-journey" class="mx-auto w-full max-w-[820px] min-w-0 px-4 py-6 sm:px-6">
    <h1 class="mb-2 text-xl font-bold text-rg-text">{{ __('engagement.journey.title') }}</h1>
    <p class="mb-6 text-sm text-rg-muted">{{ __('engagement.journey.description') }}</p>

    <section class="rounded-xl border border-rg-border bg-rg-card p-5" aria-labelledby="journey-level">
        <div class="flex flex-wrap items-baseline justify-between gap-x-4 gap-y-1">
            <h2 id="journey-level" class="text-lg font-semibold text-rg-text">
                {{ __('engagement.level_named', ['level' => $level['level'], 'name' => $level['name']]) }}
            </h2>
            <p class="text-sm font-semibold text-rg-accent" data-testid="journey-xp">{{ __('engagement.journey.xp', ['xp' => number_format($level['xp'])]) }}</p>
        </div>

        <div class="mt-4 h-2 overflow-hidden rounded-full bg-rg-card2" role="progressbar" aria-valuemin="0" aria-valuemax="100" aria-valuenow="{{ $level['progress'] }}" aria-label="{{ $level['next'] !== null ? __('engagement.journey.to_next', ['xp' => number_format($level['next']['toGo']), 'level' => $level['next']['level'], 'name' => $level['next']['name']]) : __('engagement.journey.top') }}">
            <div class="h-full rounded-full bg-rg-accent" style="inline-size: {{ $level['progress'] }}%"></div>
        </div>

        <p class="mt-2 text-sm text-rg-muted" data-testid="journey-next">
            @if ($level['next'] !== null)
                {{ __('engagement.journey.to_next', ['xp' => number_format($level['next']['toGo']), 'level' => $level['next']['level'], 'name' => $level['next']['name']]) }}
            @else
                {{ __('engagement.journey.top') }}
            @endif
        </p>
    </section>

    <dl class="mt-4 grid grid-cols-2 gap-4">
        <div class="rounded-xl border border-rg-border bg-rg-card p-4">
            <dt class="text-xs text-rg-muted">{{ __('engagement.journey.active_days') }}</dt>
            <dd class="mt-1 text-2xl font-bold text-rg-text" data-testid="journey-active-days">{{ number_format($activeDays) }}</dd>
        </div>
        <div class="rounded-xl border border-rg-border bg-rg-card p-4">
            <dt class="text-xs text-rg-muted">{{ __('engagement.journey.games_played') }}</dt>
            <dd class="mt-1 text-2xl font-bold text-rg-text" data-testid="journey-games">{{ number_format($gamesPlayed) }}</dd>
        </div>
    </dl>
</div>
