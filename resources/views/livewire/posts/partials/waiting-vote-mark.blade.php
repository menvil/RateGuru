{{-- The viewer's vote that waits for an account (docs/architecture/guest-votes.md): said to a screen reader always,
     shown as a dashed +1 or −1 beside the score unless Settings → Guest votes turns that off. --}}
@if ($waiting && ($upActive || $downActive))
    <span class="sr-only" data-testid="post-waiting-vote-{{ $postId }}">{{ __('ui.waiting_votes.mark') }}</span>
    @if ($markWaiting)
        <span
            aria-hidden="true"
            title="{{ __('ui.waiting_votes.mark') }}"
            data-testid="post-waiting-mark-{{ $postId }}"
            class="{{ $upActive ? 'text-rg-good' : 'text-rg-accent2' }} rounded-rgPill border border-dashed border-current px-1 text-[10.5px] font-bold leading-tight tabular-nums"
        >{{ $upActive ? '+1' : '−1' }}</span>
    @endif
@endif
