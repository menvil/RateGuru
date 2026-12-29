{{-- The votes a guest has waiting, above the sign-in in the dialog (docs/architecture/guest-votes.md). --}}
<div data-testid="waiting-votes-summary-root">
    @if ($count > 0)
        <section class="mb-4 border-b border-rg-border pb-4" data-testid="waiting-votes-summary" aria-labelledby="waiting-votes-summary-title">
            <h3 id="waiting-votes-summary-title" class="text-[17px] font-semibold text-rg-text [text-wrap:balance]">
                {{ trans_choice('ui.waiting_votes.title', $count, ['count' => \App\Support\Locale\LocalNumber::format($count)]) }}
            </h3>
            <p class="mt-1 leading-relaxed text-rg-text2">{{ trans_choice('ui.waiting_votes.intro', $count) }}</p>

            @if ($taste !== null)
                <div class="mt-3 flex items-center gap-3 rounded-rgCard bg-rg-accentSoft p-3" data-testid="waiting-votes-taste">
                    <span class="{{ $taste->known() ? 'text-rg-accent' : 'text-rg-muted' }} min-w-16 text-center text-2xl font-extrabold tabular-nums">
                        {{ $taste->known() ? \App\Support\Locale\LocalNumber::percent($taste->percent(), 0) : '?' }}
                    </span>
                    <span class="min-w-0 text-[13px] leading-snug">
                        <b class="block font-semibold text-rg-text">{{ __('ui.waiting_votes.taste_title') }}</b>
                        <span class="text-rg-text2">
                            @if ($taste->known())
                                {{ __('ui.waiting_votes.taste', ['agree' => \App\Support\Locale\LocalNumber::format($taste->agreed), 'count' => \App\Support\Locale\LocalNumber::format($taste->votes)]) }}
                            @else
                                {{ __('ui.waiting_votes.taste_more', ['count' => \App\Support\Locale\LocalNumber::format($taste->votesToGo())]) }}
                            @endif
                        </span>
                    </span>
                </div>
            @endif

            <div class="mt-3 flex flex-col gap-2">
                <span class="text-[11px] font-bold uppercase tracking-wider text-rg-muted">{{ __('ui.waiting_votes.your_votes') }}</span>
                @foreach ($votes as $vote)
                    <div class="flex items-center gap-2.5" data-testid="waiting-votes-summary-vote">
                        <span class="block size-9 shrink-0 overflow-hidden rounded-rgSm bg-rg-card2">
                            @if ($vote['thumbnail'] !== null)
                                <img src="{{ $vote['thumbnail'] }}" alt="" class="size-full object-cover" loading="lazy" decoding="async">
                            @endif
                        </span>
                        <span class="min-w-0 flex-1">
                            <b {{ \App\Support\Locale\WrittenText::dir($vote['title']) }} class="block truncate text-[13px] font-semibold text-rg-text">{{ $vote['title'] }}</b>
                            @if ($vote['up'] !== null)
                                <span class="{{ $vote['up'] ? 'text-rg-good' : 'text-rg-accent2' }} inline-flex items-center gap-1 text-xs">
                                    <x-ui.icon :name="$vote['up'] ? 'arrow-up' : 'arrow-down'" class="size-3" />{{ $vote['up'] ? __('ui.voting.up') : __('ui.voting.down') }}
                                </span>
                            @elseif ($vote['answer'] !== null)
                                <span class="block truncate text-xs text-rg-text2"><bdi>{{ $vote['answer']['group'] }}</bdi>: <bdi>{{ $vote['answer']['option'] }}</bdi></span>
                            @endif
                        </span>
                        <span class="inline-flex shrink-0 items-center gap-1 text-xs text-rg-muted">
                            <x-ui.icon name="clock" class="size-3" />{{ __('ui.waiting_votes.waiting') }}
                        </span>
                    </div>
                @endforeach
                @if ($count > count($votes))
                    <span class="text-xs text-rg-muted">{{ __('ui.waiting_votes.and_more', ['count' => \App\Support\Locale\LocalNumber::format($count - count($votes))]) }}</span>
                @endif
            </div>

            <p class="mt-3 text-xs text-rg-muted">{{ trans_choice('ui.waiting_votes.kept_for', $keepDays, ['count' => \App\Support\Locale\LocalNumber::format($keepDays)]) }}</p>
        </section>
    @endif
</div>
