{{--
    The leaderboards running now: each with its game, its period and how long
    it has left, how many play, and the viewer's own place.
--}}
@use('App\Support\Locale\LocalNumber')
<div data-testid="boards-page" class="mx-auto w-full max-w-[820px] min-w-0 px-4 py-6 sm:px-6">
    <h1 class="text-xl font-bold text-rg-text">{{ __('engagement.boards.title') }}</h1>
    <p class="mt-1 text-sm text-rg-text2">{{ __('engagement.boards.description') }}</p>

    @if ($boards === [])
        <p class="mt-6 rounded-xl border border-rg-border bg-rg-card p-5 text-sm text-rg-muted">{{ __('engagement.boards.none') }}</p>
    @else
        <ul class="mt-4 space-y-3">
            @foreach ($boards as $board)
                <li>
                    <a href="{{ route('boards.show', $board['key']) }}" wire:navigate class="block rounded-xl border border-rg-border bg-rg-card p-4 hover:bg-rg-card2" data-testid="boards-item">
                        <div class="flex items-start justify-between gap-3">
                            <div class="min-w-0">
                                <h2 class="text-base font-semibold text-rg-text">{{ $board['name'] }}</h2>
                                <p class="mt-0.5 text-xs text-rg-muted">
                                    {{ $board['game'] ?? __('engagement.boards.all_games') }} · {{ __('engagement.boards.period_'.$board['period']) }}
                                    @if ($board['endsIn'] !== null)
                                        · {{ __('engagement.boards.ends_in', ['time' => $board['endsIn']]) }}
                                    @endif
                                </p>
                            </div>
                            @if ($board['mine'] !== null)
                                <span class="shrink-0 rounded-full border border-rg-accentBorder bg-rg-accentSoft px-2 py-0.5 text-xs font-semibold text-rg-accent">{{ __('engagement.boards.your_place', ['place' => LocalNumber::format($board['mine'])]) }}</span>
                            @endif
                        </div>
                        <p class="mt-2 text-xs text-rg-muted">{{ __('engagement.boards.players', ['count' => LocalNumber::format($board['players'])]) }}</p>
                    </a>
                </li>
            @endforeach
        </ul>
    @endif
</div>
