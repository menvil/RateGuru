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

    <section class="mt-4 rounded-xl border border-rg-border bg-rg-card p-5" aria-labelledby="journey-streak" data-testid="journey-streak">
        <h2 id="journey-streak" class="text-base font-semibold text-rg-text">{{ __('engagement.journey.streak') }}</h2>
        <p class="mt-2 text-2xl font-bold text-rg-accent" data-testid="journey-streak-days">{{ __('engagement.journey.streak_days', ['count' => number_format($streakDays)]) }}</p>
        <p class="mt-1 text-sm text-rg-muted">
            {{ __('engagement.journey.streak_best', ['count' => number_format($streak->best ?? 0)]) }}
            {{-- Those the days missed since will take are spoken for: the ones left to use. --}}
            · {{ __('engagement.journey.streak_freezes', ['count' => $streakFreezes]) }}
        </p>
        <p class="mt-2 text-xs text-rg-muted">{{ __('engagement.journey.streak_hint') }}</p>
        @if ($streakActs !== [])
            <p class="mt-1 text-xs text-rg-muted" data-testid="journey-streak-counts">{{ __('engagement.journey.streak_counts', ['acts' => implode(', ', $streakActs)]) }}</p>
        @endif
    </section>

    <section class="mt-4 rounded-xl border border-rg-border bg-rg-card p-5" aria-labelledby="journey-quests" data-testid="journey-quests">
        <h2 id="journey-quests" class="text-base font-semibold text-rg-text">{{ __('engagement.journey.quests') }}</h2>
        @if ($quests === [])
            <p class="mt-2 text-sm text-rg-muted">{{ __('engagement.journey.quests_none') }}</p>
        @else
            @foreach ($quests as $group)
                <div class="mt-4" data-testid="journey-quests-{{ $group['kind'] }}">
                    <div class="flex flex-wrap items-baseline justify-between gap-x-3 gap-y-1">
                        <h3 class="text-sm font-semibold text-rg-text">{{ __('engagement.journey.quests_'.$group['kind']) }}</h3>
                        @if ($group['refreshesIn'] !== null)
                            <p class="text-xs text-rg-muted">{{ __('engagement.journey.quests_refresh', ['time' => $group['refreshesIn']]) }}</p>
                        @endif
                    </div>
                    @foreach ($group['quests'] as $quest)
                        <article class="mt-2 rounded-lg border border-rg-border p-3 {{ $quest['done'] ? 'bg-rg-accentSoft' : '' }}" data-testid="journey-quest">
                            <div class="flex items-start justify-between gap-2">
                                <h4 class="min-w-0 text-sm font-semibold text-rg-text">{{ $quest['name'] }}</h4>
                                @if ($quest['done'])
                                    <span class="shrink-0 rounded-full border border-rg-accentBorder px-2 py-0.5 text-xs font-semibold text-rg-accent">{{ __('engagement.journey.quest_done') }}</span>
                                @endif
                            </div>
                            <p class="mt-0.5 text-xs text-rg-muted">
                                {{ __('engagement.journey.quest_reward', ['reward' => $quest['reward']]) }}
                                @if ($quest['endsIn'] !== null)
                                    · {{ __('engagement.journey.quest_ends', ['time' => $quest['endsIn']]) }}
                                @endif
                            </p>
                            <ul class="mt-2 space-y-2">
                                @foreach ($quest['tasks'] as $task)
                                    <li>
                                        <div class="flex items-baseline justify-between gap-2 text-xs">
                                            <span class="min-w-0 {{ $task['done'] ? 'text-rg-text2 line-through' : 'text-rg-text' }}">{{ $task['text'] }}</span>
                                            <span class="shrink-0 tabular-nums text-rg-muted">{{ __('engagement.medals.progress', ['counted' => number_format($task['counted']), 'needed' => number_format($task['needed'])]) }}</span>
                                        </div>
                                        <div class="mt-1 h-1.5 overflow-hidden rounded-full bg-rg-card2" aria-hidden="true">
                                            <div class="h-full rounded-full bg-rg-accent" style="inline-size: {{ (int) floor($task['counted'] * 100 / max(1, $task['needed'])) }}%"></div>
                                        </div>
                                    </li>
                                @endforeach
                            </ul>
                        </article>
                    @endforeach
                </div>
            @endforeach
        @endif
    </section>

    @if ($challenges !== [])
        {{-- The challenges the member can join or is in: a card each, its rules read and accepted in a dialog as they join. --}}
        <section class="mt-4 rounded-xl border border-rg-border bg-rg-card p-5" aria-labelledby="journey-challenges" data-testid="journey-challenges">
            <h2 id="journey-challenges" class="text-base font-semibold text-rg-text">{{ __('engagement.challenges.title') }}</h2>
            @foreach ($challenges as $challenge)
                <article
                    class="mt-3 rounded-lg border border-rg-border p-3 {{ $challenge['state'] === 'done' ? 'bg-rg-accentSoft' : '' }}"
                    data-testid="journey-challenge"
                    wire:key="challenge-{{ $challenge['key'] }}"
                    x-data="{ rules: false, joining: false, accepted: false }"
                >
                    <div class="flex items-start justify-between gap-2">
                        <h3 class="min-w-0 break-words text-sm font-semibold text-rg-text">{{ $challenge['name'] }}</h3>
                        @if ($challenge['state'] === 'done')
                            <span class="shrink-0 rounded-full border border-rg-accentBorder px-2 py-0.5 text-xs font-semibold text-rg-accent">{{ __('engagement.challenges.done') }}</span>
                        @elseif ($challenge['state'] === 'out')
                            <span class="shrink-0 rounded-full border border-rg-border px-2 py-0.5 text-xs font-semibold text-rg-muted">{{ __('engagement.challenges.out') }}</span>
                        @endif
                    </div>
                    @if ($challenge['description'] !== null)
                        <p class="mt-1 text-sm text-rg-text2">{{ $challenge['description'] }}</p>
                    @endif
                    @if ($challenge['prize'] !== null)
                        <p class="mt-2 text-sm font-semibold text-rg-text">{{ __('engagement.challenges.prize', ['prize' => $challenge['prize']]) }}</p>
                        @if ($challenge['prizesLeft'] !== null)
                            <p class="text-xs text-rg-muted">{{ __('engagement.challenges.prizes_left', ['count' => number_format($challenge['prizesLeft'])]) }}</p>
                        @endif
                    @endif
                    @php
                        // Its reward, if it gives one still, and how long is left: each said only when there is something to say.
                        $facts = array_values(array_filter([
                            $challenge['reward'] !== '' ? __('engagement.journey.quest_reward', ['reward' => $challenge['reward']]) : null,
                            $challenge['state'] === 'doing' && $challenge['timeLeft'] !== null ? __('engagement.challenges.time_left', ['time' => $challenge['timeLeft']]) : null,
                            in_array($challenge['state'], ['open', 'full'], true) ? __('engagement.challenges.days', ['count' => $challenge['days']]) : null,
                            $challenge['state'] === 'open' && $challenge['timeLeft'] !== null ? __('engagement.challenges.open_for', ['time' => $challenge['timeLeft']]) : null,
                        ]));
                    @endphp
                    @if ($facts !== [])
                        <p class="mt-1 text-xs text-rg-muted">{{ implode(' · ', $facts) }}</p>
                    @endif
                    <ul class="mt-2 space-y-2">
                        @foreach ($challenge['tasks'] as $task)
                            <li>
                                <div class="flex items-baseline justify-between gap-2 text-xs">
                                    <span class="min-w-0 {{ $task['done'] ? 'text-rg-text2 line-through' : 'text-rg-text' }}">{{ $task['text'] }}</span>
                                    <span class="shrink-0 tabular-nums text-rg-muted">{{ __('engagement.medals.progress', ['counted' => number_format($task['counted']), 'needed' => number_format($task['needed'])]) }}</span>
                                </div>
                                <div class="mt-1 h-1.5 overflow-hidden rounded-full bg-rg-card2" aria-hidden="true">
                                    <div class="h-full rounded-full bg-rg-accent" style="inline-size: {{ (int) floor($task['counted'] * 100 / max(1, $task['needed'])) }}%"></div>
                                </div>
                            </li>
                        @endforeach
                    </ul>
                    @if ($challenge['state'] === 'done' && $challenge['prizeState'] !== 'none')
                        <p class="mt-2 text-sm text-rg-text" data-testid="journey-challenge-prize">{{ __('engagement.challenges.prize_'.$challenge['prizeState']) }}</p>
                    @endif
                    @if ($challenge['code'] !== null)
                        {{-- The code given as their prize: theirs to copy. --}}
                        {{-- No clipboard outside a secure page, and a write can be refused: then the code is selected, to copy by hand. --}}
                        <div
                            class="mt-2 flex flex-wrap items-center gap-2"
                            x-data="{
                                copied: false,
                                async copy() {
                                    try {
                                        if (navigator.clipboard && window.isSecureContext) {
                                            await navigator.clipboard.writeText(this.$refs.code.textContent.trim());
                                            this.copied = true;
                                            setTimeout(() => this.copied = false, 2000);

                                            return;
                                        }
                                    } catch (error) {}

                                    const range = document.createRange();
                                    range.selectNodeContents(this.$refs.code);
                                    window.getSelection().removeAllRanges();
                                    window.getSelection().addRange(range);
                                },
                            }"
                            data-testid="journey-challenge-code"
                        >
                            <span class="text-sm text-rg-text2">{{ __('engagement.challenges.your_code') }}</span>
                            <code class="min-w-0 break-all rounded-md border border-rg-border bg-rg-card2 px-2 py-1 text-sm font-semibold text-rg-text" x-ref="code">{{ $challenge['code'] }}</code>
                            <x-ui.button variant="secondary" size="sm" x-on:click="copy()">
                                <span x-show="! copied">{{ __('engagement.challenges.copy') }}</span>
                                <span x-show="copied" x-cloak>{{ __('engagement.challenges.copied') }}</span>
                            </x-ui.button>
                        </div>
                    @endif
                    <div class="mt-3 flex flex-wrap items-center gap-2">
                        @if ($challenge['rules'] !== null)
                            <x-ui.button variant="secondary" size="sm" x-on:click="rules = true">{{ __('engagement.challenges.rules') }}</x-ui.button>
                        @endif
                        @if ($challenge['state'] === 'open')
                            <x-ui.button size="sm" x-on:click="joining = true; accepted = false" data-testid="journey-challenge-join">{{ __('engagement.challenges.join') }}</x-ui.button>
                        @elseif ($challenge['state'] === 'full')
                            <span class="text-xs text-rg-muted">{{ __('engagement.challenges.full') }}</span>
                        @endif
                    </div>

                    {{-- Its rules, to read; and, as the member joins, to accept with their age. --}}
                    <div
                        x-cloak
                        x-show="rules || joining"
                        x-on:keydown.escape.window="rules = false; joining = false"
                        class="fixed inset-0 z-50 flex items-end justify-center bg-rg-overlay px-4 pb-[max(1rem,env(safe-area-inset-bottom))] sm:items-center"
                        role="dialog"
                        aria-modal="true"
                        aria-labelledby="journey-challenge-rules-{{ $loop->index }}"
                    >
                        <div class="w-full max-w-md rounded-rgCard border border-rg-border bg-rg-card p-5 shadow-rgPopover" x-on:click.outside="rules = false; joining = false">
                            <h3 id="journey-challenge-rules-{{ $loop->index }}" class="text-base font-semibold text-rg-text">{{ $challenge['name'] }}</h3>
                            @if ($challenge['rules'] !== null)
                                <p class="mt-2 max-h-64 overflow-y-auto whitespace-pre-line break-words text-sm text-rg-text2">{{ $challenge['rules'] }}</p>
                            @endif
                            <template x-if="joining">
                                <label class="mt-4 flex items-start gap-2 text-sm text-rg-text">
                                    <input type="checkbox" class="mt-0.5" x-model="accepted" data-testid="journey-challenge-accept">
                                    <span>{{ __('engagement.challenges.accept') }}</span>
                                </label>
                            </template>
                            <div class="mt-4 flex flex-wrap justify-end gap-2">
                                <x-ui.button variant="secondary" size="sm" x-on:click="rules = false; joining = false">{{ __('engagement.challenges.close') }}</x-ui.button>
                                <template x-if="joining">
                                    <x-ui.button size="sm" x-bind:disabled="! accepted" x-on:click="$wire.joinChallenge({{ \Illuminate\Support\Js::from($challenge['key']) }}, accepted); joining = false" data-testid="journey-challenge-confirm">{{ __('engagement.challenges.join') }}</x-ui.button>
                                </template>
                            </div>
                        </div>
                    </div>
                </article>
            @endforeach
        </section>
    @endif

    <section class="mt-4 rounded-xl border border-rg-border bg-rg-card p-5" aria-labelledby="journey-titles" data-testid="journey-titles">
        <h2 id="journey-titles" class="text-base font-semibold text-rg-text">{{ __('engagement.journey.titles') }}</h2>
        @if ($titles === [])
            <p class="mt-2 text-sm text-rg-muted">{{ __('engagement.journey.titles_none') }}</p>
        @else
            <p class="mt-1 text-xs text-rg-muted">{{ __('engagement.journey.titles_hint') }}</p>
            <fieldset class="mt-3 flex flex-wrap gap-2">
                <legend class="sr-only">{{ __('engagement.journey.titles') }}</legend>
                @foreach ([['id' => null, 'name' => __('engagement.journey.title_show_none')], ...$titles] as $title)
                    <label class="inline-flex cursor-pointer items-center gap-2 rounded-full border px-3 py-1 text-sm has-[:focus-visible]:ring-2 has-[:focus-visible]:ring-rg-accent/40 {{ $shownTitle === $title['id'] ? 'border-rg-accentBorder bg-rg-accentSoft font-semibold text-rg-accent' : 'border-rg-border text-rg-text2 hover:bg-rg-card2' }}">
                        <input type="radio" name="journey-title" class="sr-only" value="{{ $title['id'] ?? '' }}" @checked($shownTitle === $title['id']) wire:click="chooseTitle({{ $title['id'] ?? 'null' }})">
                        {{ $title['name'] }}
                    </label>
                @endforeach
            </fieldset>
        @endif
    </section>

    <a href="{{ route('boards.index') }}" wire:navigate class="mt-4 flex items-center justify-between rounded-xl border border-rg-border bg-rg-card p-4 text-sm font-semibold text-rg-text hover:bg-rg-card2" data-testid="journey-boards">
        <span>{{ __('engagement.boards.title') }}</span>
        <span aria-hidden="true" class="text-rg-muted">→</span>
    </a>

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

    <section class="mt-4 rounded-xl border border-rg-border bg-rg-card p-5" aria-labelledby="journey-next" data-testid="journey-next-medals">
        <h2 id="journey-next" class="text-base font-semibold text-rg-text">{{ __('engagement.medals.next') }}</h2>
        @if ($next === [])
            <p class="mt-2 text-sm text-rg-muted">{{ __('engagement.medals.next_none') }}</p>
        @else
            <ul class="mt-3 space-y-3">
                @foreach ($next as $medal)
                    <li>
                        <a href="{{ route('medals.show', $medal['key']) }}" wire:navigate class="flex items-center gap-3 rounded-lg p-1 hover:bg-rg-card2">
                            @include('engagement.medal-art', ['art' => $medal['art'], 'tier' => $medal['tier'], 'size' => 40, 'alt' => $medal['name']])
                            <div class="min-w-0 flex-1">
                                <p class="truncate text-sm font-semibold text-rg-text">{{ $medal['name'].($medal['tierName'] !== null ? ' · '.$medal['tierName'] : '') }}</p>
                                <div class="mt-1 h-1.5 overflow-hidden rounded-full bg-rg-card2" aria-hidden="true">
                                    <div class="h-full rounded-full bg-rg-accent" style="inline-size: {{ $medal['progress'] }}%"></div>
                                </div>
                                <p class="mt-0.5 text-xs text-rg-muted">{{ __('engagement.medals.progress', ['counted' => number_format($medal['counted']), 'needed' => number_format($medal['needed'])]) }}</p>
                            </div>
                        </a>
                    </li>
                @endforeach
            </ul>
        @endif
    </section>
</div>
