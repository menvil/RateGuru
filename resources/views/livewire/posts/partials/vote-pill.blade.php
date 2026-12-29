{{-- A post's arrows and score in one row, in a pill: under a post on its page and in its panel, and under a post
     card when Project settings put a card's votes there (feed_votes_under_post). Cast through the post's own
     component (livewire:posts.post-voting, `wiring` livewire) or the card's own state, which hands the vote to the
     list's one voting (livewire:voting.card-voting, `wiring` card): both disable the arrows while a vote is on its
     way. --}}
@php
    // A vote that waits for an account (docs/architecture/guest-votes.md): the viewer's arrow, in a dashed ring.
    $pillWaitingRing = 'outline-1 -outline-offset-1 outline-dashed outline-current';
    $pillUpRing = $waiting && $upActive ? $pillWaitingRing : '';
    $pillDownRing = $waiting && $downActive ? $pillWaitingRing : '';
    $pillCard = $wiring === 'card';
    $pillScore = \App\Support\Locale\LocalNumber::format((int) $score);
@endphp
<div class="inline-flex items-center gap-1.5 rounded-rgPill border border-rg-border2 bg-rg-card2 px-2.5 py-1" data-testid="post-voting-pill">
    <button
        type="button"
        aria-label="{{ __('ui.a11y.vote_up') }}"
        @if ($pillCard)
            x-on:click.stop="castVote('up')"
            @unless ($votingDisabled) x-bind:disabled="votePending" @endunless
        @else
            wire:click.stop="vote('up')"
            wire:target="vote"
            wire:loading.attr="disabled"
        @endif
        @disabled($votingDisabled)
        aria-pressed="{{ $upActive ? 'true' : 'false' }}"
        data-state="{{ $upActive ? 'active' : 'idle' }}"
        data-testid="post-upvote-button-{{ $postId }}"
        class="{{ $upActive ? 'text-rg-good' : 'text-rg-muted' }} {{ $pillUpRing }} rg-tap cursor-pointer rounded-rgSm p-0.5 transition hover:text-rg-good focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-rg-accent disabled:cursor-not-allowed disabled:opacity-60"
    >
        <x-ui.icon name="arrow-up" class="size-4" />
    </button>

    <span
        class="{{ $upActive ? 'text-rg-good' : ($downActive ? 'text-rg-accent2' : 'text-rg-text') }} min-w-4 text-center text-[13px] font-bold"
        title="{{ __('ui.voting.score') }}"
        aria-label="{{ __('ui.a11y.score', ['score' => $pillScore]) }}"
        data-testid="post-upvote-count-{{ $postId }}"
    >
        {{ $pillScore }}
    </span>
    @include('livewire.posts.partials.waiting-vote-mark')

    <button
        type="button"
        aria-label="{{ __('ui.a11y.vote_down') }}"
        @if ($pillCard)
            x-on:click.stop="castVote('down')"
            @unless ($votingDisabled) x-bind:disabled="votePending" @endunless
        @else
            wire:click.stop="vote('down')"
            wire:target="vote"
            wire:loading.attr="disabled"
        @endif
        @disabled($votingDisabled)
        aria-pressed="{{ $downActive ? 'true' : 'false' }}"
        data-state="{{ $downActive ? 'active' : 'idle' }}"
        data-testid="post-downvote-button-{{ $postId }}"
        class="{{ $downActive ? 'text-rg-accent2' : 'text-rg-muted' }} {{ $pillDownRing }} rg-tap cursor-pointer rounded-rgSm p-0.5 transition hover:text-rg-accent2 focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-rg-accent disabled:cursor-not-allowed disabled:opacity-60"
    >
        <x-ui.icon name="arrow-down" class="size-4" />
    </button>
</div>
