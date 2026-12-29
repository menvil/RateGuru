{{-- A press the connection dropped says so here until the button hears from the site again (resources/js/save-post-connection.js). --}}
<div
    class="inline-flex items-center gap-2"
    wire:click.stop
    x-data="{ unanswered: false }"
    x-on:rg-save-post-connection="unanswered = $event.detail.unanswered"
>
    @if($saved)
        <button
            type="button"
            wire:click="toggle"
            wire:loading.attr="disabled"
            wire:target="toggle"
            class="rg-tap inline-flex cursor-pointer items-center gap-1.5 bg-transparent p-0 text-[12.5px] font-medium text-rg-accent transition hover:text-rg-accent2 focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-rg-accent disabled:cursor-not-allowed disabled:opacity-60 [&_svg]:fill-current"
            data-testid="save-post-button"
            aria-pressed="true"
            {{-- One toggle, named as when it is not pressed: a screen reader tells the state itself, and the title says what another press does. --}}
            aria-label="{{ __('saved_posts.save') }}"
            title="{{ __('saved_posts.unsave') }}"
        >
            <x-ui.icon name="bookmark" class="size-4" />
            {{ __('saved_posts.saved') }}
        </button>
    @else
        <x-ui.action-button
            icon="bookmark"
            wire:click="toggle"
            wire:loading.attr="disabled"
            wire:target="toggle"
            data-testid="save-post-button"
            aria-pressed="false"
            aria-label="{{ __('saved_posts.save') }}"
            title="{{ __('saved_posts.save') }}"
        >
            {{ __('saved_posts.save') }}
        </x-ui.action-button>
    @endif

    <span x-cloak x-show="unanswered" class="text-xs text-rg-muted" role="status" data-testid="save-post-no-connection">{{ __('saved_posts.no_connection') }}</span>

    @if($this->displayMessage)
        <span class="text-xs text-rg-muted" role="status" data-testid="save-post-message">{{ $this->displayMessage }}</span>
    @endif
</div>
