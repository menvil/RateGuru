{{-- A post's arrows and score, upright beside a post card. Cast through the post's own component
     (livewire:posts.post-voting, `wiring` livewire) or the card's own state, which hands the vote to the
     list's one voting (livewire:voting.card-voting, `wiring` card): both disable the arrows while a vote is
     on its way. --}}
@php
    // A vote that waits for an account (docs/architecture/guest-votes.md): the viewer's arrow, in a dashed ring.
    $railWaitingRing = 'outline-1 -outline-offset-1 outline-dashed outline-current';
    $railUpRing = $waiting && $upActive ? $railWaitingRing : '';
    $railDownRing = $waiting && $downActive ? $railWaitingRing : '';
    $railCard = $wiring === 'card';
    $railScore = \App\Support\Locale\LocalNumber::format((int) $score);
@endphp
<div class="flex w-8 flex-col items-center gap-1 pt-1" data-testid="post-voting-rail">
    <button
        type="button"
        aria-label="{{ __('ui.a11y.vote_up') }}"
        @if ($railCard)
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
        class="{{ $upActive ? 'text-rg-good' : 'text-rg-muted' }} {{ $railUpRing }} rg-tap cursor-pointer rounded-rgSm p-1 transition hover:bg-rg-card2 hover:text-rg-good focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-rg-accent disabled:cursor-not-allowed disabled:opacity-60"
    >
        <x-ui.icon name="arrow-up" class="size-4" />
    </button>

    <span
        class="{{ $upActive ? 'text-rg-good' : ($downActive ? 'text-rg-accent2' : 'text-rg-text2') }} text-[13px] font-bold"
        title="{{ __('ui.voting.score') }}"
        aria-label="{{ __('ui.a11y.score', ['score' => $railScore]) }}"
        data-testid="post-upvote-count-{{ $postId }}"
    >
        {{ $railScore }}
    </span>
    @include('livewire.posts.partials.waiting-vote-mark')

    <button
        type="button"
        aria-label="{{ __('ui.a11y.vote_down') }}"
        @if ($railCard)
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
        class="{{ $downActive ? 'text-rg-accent2' : 'text-rg-muted' }} {{ $railDownRing }} rg-tap cursor-pointer rounded-rgSm p-1 transition hover:bg-rg-card2 hover:text-rg-accent2 focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-rg-accent disabled:cursor-not-allowed disabled:opacity-60"
    >
        <x-ui.icon name="arrow-down" class="size-4" />
    </button>
</div>
