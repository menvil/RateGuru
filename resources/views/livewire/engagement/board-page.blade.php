{{--
    A leaderboard's page: its running period's first places — the viewer's own
    row marked, and their place under the list where it is further down — how
    long the period has left, and the winners of the periods before.
--}}
@use('App\Support\Locale\LocalNumber')
<div data-testid="board-page" class="mx-auto w-full max-w-[820px] min-w-0 px-4 py-6 sm:px-6">
    <a href="{{ route('boards.index') }}" wire:navigate class="text-xs font-semibold text-rg-accent hover:underline">{{ __('engagement.boards.title') }}</a>
    <h1 class="mt-1 text-xl font-bold text-rg-text">{{ $name }}</h1>
    <p class="mt-1 text-sm text-rg-text2">
        {{ $game ?? __('engagement.boards.all_games') }} · {{ __('engagement.boards.period_'.$board->period) }}
        @if ($endsIn !== null)
            · {{ __('engagement.boards.ends_in', ['time' => $endsIn]) }}
        @endif
    </p>

    <section class="mt-4 rounded-xl border border-rg-border bg-rg-card p-5" aria-labelledby="board-standings">
        <div class="flex flex-wrap items-baseline justify-between gap-2">
            <h2 id="board-standings" class="text-base font-semibold text-rg-text">{{ __('engagement.boards.standings') }}</h2>
            <p class="text-xs text-rg-muted">{{ __('engagement.boards.players', ['count' => LocalNumber::format($standings['players'])]) }}</p>
        </div>

        @if ($standings['rows'] === [])
            <p class="mt-2 text-sm text-rg-muted">{{ $running ? __('engagement.boards.nobody') : __('engagement.boards.not_running') }}</p>
        @else
            <ol class="mt-3 divide-y divide-rg-border" data-testid="board-standings">
                @foreach ($standings['rows'] as $row)
                    <li class="flex items-center gap-3 py-2 {{ $row['mine'] ? 'rounded-lg bg-rg-accentSoft px-2' : '' }}" @if ($row['mine']) data-testid="board-mine" aria-current="true" @endif>
                        <span class="w-8 shrink-0 text-end text-sm font-bold tabular-nums {{ $row['place'] <= 3 ? 'text-rg-accent' : 'text-rg-muted' }}">{{ LocalNumber::format($row['place']) }}</span>
                        <a href="{{ route('profile.show', $row['user']->username) }}" wire:navigate class="flex min-w-0 flex-1 items-center gap-2">
                            <x-ui.avatar :src="$row['user']->resolved_avatar_url" :srcset="$row['user']->resolved_avatar_srcset" :avif-srcset="$row['user']->resolved_avatar_avif_srcset" :name="$row['user']->resolved_display_name" size="sm" />
                            <bdi class="truncate text-sm font-semibold text-rg-text">{{ '@'.$row['user']->username }}</bdi>
                            <x-user.level :user="$row['user']" />
                        </a>
                        <span class="shrink-0 text-sm font-semibold tabular-nums text-rg-text">{{ $row['score'] }}</span>
                    </li>
                @endforeach
            </ol>
        @endif

        @if ($standings['mine'] !== null)
            <p class="mt-3 rounded-lg bg-rg-accentSoft px-3 py-2 text-sm font-semibold text-rg-accent" data-testid="board-mine">
                {{ __('engagement.boards.your_place', ['place' => LocalNumber::format($standings['mine']['place'])]) }} · {{ $standings['mine']['score'] }}
            </p>
        @elseif ($running && auth()->check() && ! collect($standings['rows'])->contains('mine', true))
            <p class="mt-3 text-xs text-rg-muted">{{ __('engagement.boards.not_placed') }}</p>
        @endif
    </section>

    @if ($closed !== [])
        <section class="mt-4 rounded-xl border border-rg-border bg-rg-card p-5" aria-labelledby="board-closed">
            <h2 id="board-closed" class="text-base font-semibold text-rg-text">{{ __('engagement.boards.earlier') }}</h2>
            <ul class="mt-3 space-y-2" data-testid="board-closed">
                @foreach ($closed as $past)
                    <li class="flex flex-wrap items-baseline justify-between gap-x-3 gap-y-1 text-sm">
                        <span class="text-rg-text2 tabular-nums">{{ $past['period'] }}</span>
                        <span class="min-w-0 flex-1 truncate text-rg-text">
                            @if ($past['winners'] === [])
                                —
                            @else
                                {{ __('engagement.boards.winner', ['name' => collect($past['winners'])->map(fn ($winner) => '@'.$winner->username)->implode(', ')]) }}
                            @endif
                        </span>
                        <span class="shrink-0 text-xs text-rg-muted">{{ $past['score'] }} · {{ __('engagement.boards.players', ['count' => LocalNumber::format($past['players'])]) }}</span>
                    </li>
                @endforeach
            </ul>
        </section>
    @endif
</div>
