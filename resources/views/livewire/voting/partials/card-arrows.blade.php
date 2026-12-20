@inject('cardArrowsVoters', \App\Support\Votes\WaitingVoters::class)
{{-- A post card's arrows, as the post's own component draws them beside a card (livewire:posts.post-voting,
     variant rail): drawn with the card, and again by the list's one voting (livewire:voting.card-voting) after
     each vote, which the card puts in place of this (docs/architecture/performance.md, "One voting per list").
     The list's own redrawing leaves it alone (wire:ignore), as it left the component alone. --}}
<div data-testid="post-card-voting" data-card-arrows class="w-8 pt-1.5" wire:click.stop wire:keydown.stop wire:ignore>
    <div
        data-testid="post-voting"
        x-on:click.stop
        x-on:keydown.enter.stop
        x-on:keydown.space.stop
        class="flex flex-col items-center gap-1"
    >
        @if(! $available)
            <span data-testid="post-voting-unavailable" class="text-xs text-rg-muted">{{ __('ui.voting.unavailable') }}</span>
        @else
            @include('livewire.posts.partials.vote-rail', [
                'wiring' => 'card',
                'postId' => $postId,
                'upActive' => $currentVote === \App\Enums\VoteType::Up->value,
                'downActive' => $currentVote === \App\Enums\VoteType::Down->value,
                'score' => $upvotes - $downvotes,
                'votingDisabled' => ! $canVote,
                // The viewer's vote waits for an account: drawn as theirs, never in the counts.
                'waiting' => $waiting,
                'markWaiting' => $cardArrowsVoters->settings()->markWaiting,
            ])
        @endif
    </div>
</div>
