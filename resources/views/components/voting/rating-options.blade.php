@props([
    'group',
    'options',
    'selectedOptionId' => null,
    'guest' => false,
    // The answer chosen waits for an account (docs/architecture/guest-votes.md): marked as not counted yet.
    'waiting' => false,
    'disabled' => true,
    'isOwnPost' => false,
    'error' => '',
    'distribution' => [],
    'variant' => 'default',
    'testIdPrefix' => 'rating-option',
    // The buttons an answer given in another scale reads as, by their words (RatingVotingStateLoader::reading()):
    // the viewer's answer is none of these buttons, and is said so under them.
    'reading' => [],
    // The regional scale the viewer sees (ViewerRatingScales), or null for the question's own answers.
    'scale' => null,
    // Who an answer goes to: the question's own component (livewire:voting.rating-voting), or the post card's own
    // state, which hands it to the list's one voting (livewire:voting.card-voting).
    'wiring' => 'livewire',
])

@php($voted = $selectedOptionId !== null)
@php($isBinary = count($options) === 2)
@php($answersOnWire = $wiring !== 'card' && ! $disabled)
@php($answersOnCard = $wiring === 'card' && ! $disabled)
@php($cardQuestion = \Illuminate\Support\Js::from((string) $group->key))

@php($scaled = $group->relationLoaded('scales') && $group->currentScales()->isNotEmpty())
{{-- The country named is the one whose scale is shown: a visitor whose country has none sees the question's own. --}}
@php($sizesCountry = $scale !== null ? app(\App\Support\Rating\ViewerRatingScales::class)->country(auth()->user()) : null)

<div class="flex flex-col gap-3" data-testid="{{ $testIdPrefix }}-list">
    <h3 {{ \App\Support\Locale\WrittenText::dir($group->translatedLabel()) }} class="text-base font-semibold text-rg-text">{{ $group->translatedLabel() }}</h3>

    @if($scaled)
        {{-- A question with regional scales says whose sizes it shows, and opens Sizes and units to change them. --}}
        <p class="-mt-2 flex flex-wrap items-center gap-x-1.5 text-xs text-rg-muted" data-testid="{{ $testIdPrefix }}-sizes">
            <span>{{ $sizesCountry === null ? __('ui.voting.sizes_unknown') : __('ui.voting.sizes_in', ['country' => \App\Support\Rating\ViewerRatingScales::countryName($sizesCountry)]) }}</span>
            <span aria-hidden="true">&middot;</span>
            <button type="button" class="rg-tap font-medium text-rg-accent hover:underline" x-on:click.stop="$dispatch('rg-sizes-and-units')">{{ __('ui.voting.sizes_change') }}</button>
        </p>
    @endif

    @if(! $voted)
        {{--
            Vote buttons (no stats) while the user has not voted yet, in one row
            sharing the section's whole width equally: two answers are two wide
            buttons, eleven split it eleven ways — on a phone, closer together and in
            a smaller type, so a score's numbers still fit. A label longer than its
            share is cut short, whole in its title.
        --}}
        {{-- Every button of the question looks alike, and each is a plain <button> rather than an x-ui.button of its
             own: a page of the feed draws more than a hundred of them. Their look is the site's secondary button at an
             answer's size (ButtonLook), written once in the site's styles (rg-answer, rating-answers.css) rather than
             in each button's class list. While one waits, it is disabled, and looks it, by that look alone. --}}
        @php($buttonClass = $variant === 'compact' ? 'rg-answer-compact rg-tap rg-tap-row' : 'rg-answer')
        {{-- On a card, the row is a fieldset: one binding disables every answer in it while one is on its way, which
             then shows as any disabled button does, and one listener on it hears them all (rgPostCard's
             answerPressed, post-card.js), each button carrying its answer as its value — rather than three Alpine
             bindings on each of a feed's hundred and more answers. No group of its own to assistive technology
             (role none), as the row was before. --}}
        <fieldset
            role="none"
            class="{{ $variant === 'compact' ? 'flex gap-1 sm:gap-1.5' : 'flex gap-2' }} min-w-0"
            @if($answersOnCard)
                x-bind:disabled="answerPending[{{ $cardQuestion }}] === true"
                x-on:click="answerPressed($event, {{ $cardQuestion }})"
            @endif
        >
            {{-- Each answer on as few lines as it reads well on: a page carries this markup for every one. --}}
            @foreach($options as $option)
                @php($label = $option->translatedLabel())
                <button type="button" value="{{ $option->id }}" class="{{ $buttonClass }}" aria-pressed="false" data-state="idle" data-testid="{{ $testIdPrefix }}-{{ $option->id }}" title="{{ $label }}"
                    @if($answersOnWire) wire:click="vote({{ $option->id }})" wire:target="vote" wire:loading.attr="disabled" @endif @disabled($disabled)><span {{ \App\Support\Locale\WrittenText::dir($label) }} class="truncate">{{ $label }}</span></button>
            @endforeach
        </fieldset>
    @elseif($isBinary)
        {{-- Binary group: side-by-side percentages with a single split bar --}}
        @php($optionsList = collect($options)->values())
        @php($optionA = $optionsList[0])
        @php($optionB = $optionsList[1])
        @php($cntA = (int) ($distribution[$optionA->id]['count'] ?? 0))
        @php($cntB = (int) ($distribution[$optionB->id]['count'] ?? 0))
        @php($total = $cntA + $cntB)
        {{-- Compute percentages directly from the displayed counts so they always agree --}}
        @php($pctA = $total > 0 ? (int) round($cntA / $total * 100) : 0)
        @php($pctB = $total > 0 ? 100 - $pctA : 0)

        {{-- The split keeps its colours, the first answer's share filling the
             bar; the answer this person gave is marked on its own side. --}}
        @php($chosenA = (int) $selectedOptionId === (int) $optionA->id)
        @php($chosenB = (int) $selectedOptionId === (int) $optionB->id)

        <div data-testid="{{ $testIdPrefix }}-results">
            <div class="mb-1 flex justify-between">
                <span class="inline-flex items-center gap-1 text-sm font-semibold text-rg-good" @if($chosenA) aria-current="true" @endif>
                    <bdi>{{ $optionA->translatedLabel() }}</bdi>
                    @if($chosenA)<x-ui.icon name="check" class="size-3.5 shrink-0" />@endif
                </span>
                <span class="inline-flex items-center gap-1 text-sm font-semibold text-rg-text2" @if($chosenB) aria-current="true" @endif>
                    @if($chosenB)<x-ui.icon name="check" class="size-3.5 shrink-0" />@endif
                    <bdi>{{ $optionB->translatedLabel() }}</bdi>
                </span>
            </div>
            <div class="mb-1.5 flex justify-between">
                <span class="whitespace-nowrap text-[18px] font-bold text-rg-good">{{ \App\Support\Locale\LocalNumber::percent($pctA, 0) }} ({{ \App\Support\Locale\LocalNumber::format($cntA) }})</span>
                <span class="whitespace-nowrap text-[18px] font-bold text-rg-text2">{{ \App\Support\Locale\LocalNumber::percent($pctB, 0) }} ({{ \App\Support\Locale\LocalNumber::format($cntB) }})</span>
            </div>
            <div class="relative h-1.5 overflow-hidden rounded-rgPill bg-rg-card2">
                <div class="absolute bottom-0 inset-s-0 top-0 rounded-rgPill bg-rg-good" style="width: {{ $pctA }}%"></div>
            </div>
        </div>
    @else
        {{-- Multi-option group: per-option horizontal bars --}}
        @php($multiTotal = collect($options)->sum(fn ($o) => (int) ($distribution[$o->id]['count'] ?? 0)))
        <div class="flex flex-col gap-2">
            @foreach($options as $option)
                @php($active = (int) $selectedOptionId === (int) $option->id)
                @php($cnt    = (int) ($distribution[$option->id]['count'] ?? 0))
                @php($pct    = $multiTotal > 0 ? (int) round($cnt / $multiTotal * 100) : 0)
                <div
                    data-testid="{{ $testIdPrefix }}-{{ $option->id }}"
                    class="flex flex-col gap-1"
                >
                    <div class="flex items-center justify-between gap-2">
                        {{-- The answer this person gave is marked as in a two-answer group, not by its colour alone. --}}
                        <span @class([
                            'inline-flex min-w-0 items-center gap-1 text-sm font-medium',
                            'text-rg-accent' => $active,
                            'text-rg-text2'  => ! $active,
                        ]) @if($active) aria-current="true" @endif>
                            <span {{ \App\Support\Locale\WrittenText::dir($option->translatedLabel()) }} class="truncate">{{ $option->translatedLabel() }}</span>
                            @if($active)<x-ui.icon name="check" class="size-3.5 shrink-0" />@endif
                        </span>
                        <span class="shrink-0 text-xs text-rg-muted">{{ \App\Support\Locale\LocalNumber::percent($pct, 0) }} &middot; {{ trans_choice('ui.voting.votes_count', $cnt, ['count' => \App\Support\Locale\LocalNumber::format($cnt)]) }}</span>
                    </div>
                    <div class="h-1.5 w-full overflow-hidden rounded-rgPill bg-rg-card2">
                        <div
                            class="h-full rounded-rgPill transition-all duration-300 {{ $active ? 'bg-rg-accent' : 'bg-rg-border2' }}"
                            style="width: {{ $pct }}%"
                        ></div>
                    </div>
                </div>
            @endforeach
        </div>
    @endif

    @if($voted && $reading !== [])
        <p class="text-xs text-rg-muted" data-testid="{{ $testIdPrefix }}-reading">
            @if(count($reading) === 1)
                {{ __('ui.voting.answer_reads_one', ['option' => $reading[0]]) }}
            @elseif(count($reading) === 2)
                {{ __('ui.voting.answer_reads_two', ['first' => $reading[0], 'second' => $reading[1]]) }}
            @else
                {{ __('ui.voting.answer_reads_range', ['first' => $reading[0], 'last' => $reading[count($reading) - 1]]) }}
            @endif
        </p>
    @endif

    @if($voted && $waiting)
        <p class="inline-flex w-fit items-center gap-1.5 rounded-rgPill border border-dashed border-rg-border2 py-0.5 ps-2 pe-2.5 text-xs text-rg-muted" data-testid="{{ $testIdPrefix }}-waiting">
            <x-ui.icon name="clock" class="size-3.5 shrink-0" />{{ __('ui.waiting_votes.not_counted') }}
        </p>
    @endif

    @if($error !== '')
        <p class="text-xs text-rg-danger">{{ $error }}</p>
    @endif
</div>
