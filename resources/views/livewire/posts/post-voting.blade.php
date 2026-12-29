<div
    data-testid="post-voting"
    x-on:click.stop
    x-on:keydown.enter.stop
    x-on:keydown.space.stop
    class="{{ $variant === 'rail' ? 'flex flex-col items-center gap-1' : ($variant === 'pill' ? 'flex flex-col items-start gap-1' : 'flex flex-wrap items-center gap-2') }}"
>
    @if(! $available)
        <span data-testid="post-voting-unavailable" class="text-xs text-rg-muted">{{ __('ui.voting.unavailable') }}</span>
    @else
    @php
        $baseClass = 'rg-tap inline-flex min-w-[3.5rem] items-center justify-center gap-1 rounded-rgControl border px-3 py-1.5 text-sm font-semibold transition-colors focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-rg-accent focus-visible:ring-offset-2 focus-visible:ring-offset-rg-bg disabled:cursor-not-allowed disabled:opacity-60';
        $idleClass = 'border-rg-border bg-rg-card2 text-rg-text2 hover:border-rg-accentBorder hover:bg-rg-cardHover hover:text-rg-text';
        $upClass = $upActive
            ? 'border-rg-goodBorder bg-rg-goodSoft text-rg-good'
            : $idleClass;
        $downClass = $downActive
            ? 'border-rg-dangerBorder bg-rg-dangerSoft text-rg-dangerText'
            : $idleClass;
        // A vote that waits for an account (docs/architecture/guest-votes.md): the viewer's arrow, in a dashed ring.
        $waitingRing = 'outline-1 -outline-offset-1 outline-dashed outline-current';
        $upRing = $waiting && $upActive ? $waitingRing : '';
        $downRing = $waiting && $downActive ? $waitingRing : '';
        $upShown = \App\Support\Locale\LocalNumber::format((int) $upvotes);
        $downShown = \App\Support\Locale\LocalNumber::format((int) $downvotes);
    @endphp

    @if($variant === 'rail')
        @include('livewire.posts.partials.vote-rail', ['wiring' => 'livewire'])
    @elseif($variant === 'pill')
        @include('livewire.posts.partials.vote-pill', ['wiring' => 'livewire'])
    @else
    <button
        type="button"
        wire:click.stop="vote('up')"
        wire:target="vote"
        wire:loading.attr="disabled"
        wire:loading.class="opacity-60 cursor-not-allowed"
        @disabled($votingDisabled)
        aria-pressed="{{ $upActive ? 'true' : 'false' }}"
        data-state="{{ $upActive ? 'active' : 'idle' }}"
        data-testid="post-upvote-button-{{ $postId }}"
        class="{{ $baseClass }} {{ $upClass }} {{ $upRing !== '' ? 'border-dashed' : '' }}"
    >
        <span wire:loading.remove wire:target="vote">▲ {{ __('ui.voting.up') }} {{ $upShown }}</span>
        <span wire:loading wire:target="vote">…</span>
    </button>

    <span class="sr-only" data-testid="post-upvote-count-{{ $postId }}">{{ $upShown }}</span>

    @include('livewire.posts.partials.waiting-vote-mark')

    <button
        type="button"
        wire:click.stop="vote('down')"
        wire:target="vote"
        wire:loading.attr="disabled"
        wire:loading.class="opacity-60 cursor-not-allowed"
        @disabled($votingDisabled)
        aria-pressed="{{ $downActive ? 'true' : 'false' }}"
        data-state="{{ $downActive ? 'active' : 'idle' }}"
        data-testid="post-downvote-button-{{ $postId }}"
        class="{{ $baseClass }} {{ $downClass }} {{ $downRing !== '' ? 'border-dashed' : '' }}"
    >
        <span wire:loading.remove wire:target="vote">▼ {{ __('ui.voting.down') }} {{ $downShown }}</span>
        <span wire:loading wire:target="vote">…</span>
    </button>
    @endif
    @endif

    @if($variant !== 'rail' && $error !== '')
        <span data-testid="post-voting-error" class="text-xs text-rg-danger">{{ $error }}</span>
    @endif
</div>
