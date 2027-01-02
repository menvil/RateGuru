{{-- A comment's vote buttons and its score: drawn with the comment (x-comments.comment-item), and alone by
     CommentsSection::voteOnComment() after a vote, which the section's script (rgCommentsSection,
     resources/js/comment-threads.js) puts in place of this. The buttons listen to nothing themselves: the section
     hears a press on any of them, by the button's value and the comment named here.

     $commentId is null for a comment not saved yet (a preview); $state is what CommentsSection::votingStateFor()
     says of it, null once the comment is gone; $error is why the vote was refused. --}}
@php
    $voted = \App\Enums\VoteType::tryFrom($state['vote'] ?? '');
    $votedUp = $voted === \App\Enums\VoteType::Up;
    $votedDown = $voted === \App\Enums\VoteType::Down;
@endphp
<div data-testid="comment-voting" @if($commentId !== null) data-comment-voting="{{ $commentId }}" @endif class="flex items-center gap-1.5">
    @if($state === null)
        <span data-testid="comment-voting-unavailable" class="text-xs text-rg-muted">{{ __('ui.voting.unavailable') }}</span>
    @else
        <button
            type="button"
            value="up"
            aria-label="{{ __('ui.a11y.vote_up') }}"
            @disabled($state['refused'])
            aria-pressed="{{ $votedUp ? 'true' : 'false' }}"
            data-state="{{ $votedUp ? 'active' : 'idle' }}"
            class="{{ $votedUp ? 'text-rg-good' : 'text-rg-muted' }} rg-tap cursor-pointer bg-transparent p-0.5 transition hover:text-rg-good focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-rg-accent disabled:cursor-not-allowed disabled:opacity-60"
        >
            <x-ui.icon name="arrow-up" class="size-3.5" />
        </button>

        <span class="{{ $votedUp ? 'text-rg-good' : ($votedDown ? 'text-rg-accent2' : 'text-rg-text2') }} text-[12.5px] font-semibold">
            {{ \App\Support\Locale\LocalNumber::format($state['score']) }}
        </span>

        <button
            type="button"
            value="down"
            aria-label="{{ __('ui.a11y.vote_down') }}"
            @disabled($state['refused'])
            aria-pressed="{{ $votedDown ? 'true' : 'false' }}"
            data-state="{{ $votedDown ? 'active' : 'idle' }}"
            class="{{ $votedDown ? 'text-rg-accent2' : 'text-rg-muted' }} rg-tap cursor-pointer bg-transparent p-0.5 transition hover:text-rg-accent2 focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-rg-accent disabled:cursor-not-allowed disabled:opacity-60"
        >
            <x-ui.icon name="arrow-down" class="size-3.5" />
        </button>
    @endif

    @if($error !== '')
        <span data-testid="comment-voting-error" class="text-xs text-rg-danger">{{ $error }}</span>
    @endif
</div>
