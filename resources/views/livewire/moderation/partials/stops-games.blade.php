{{-- Hiding the post would stop a live game: said once, and done when asked again. Expects $stopsGames (the games' titles) and $class. --}}
<div data-testid="moderation-stops-games" role="alert" class="{{ $class }}">
    <p class="text-xs text-rg-dangerText">{{ trans_choice('ui.moderation.hide_stops_games', count($stopsGames), ['games' => implode(', ', $stopsGames)]) }}</p>
    <x-ui.button type="button" variant="danger" size="sm" class="mt-2" wire:click="hideAnyway" data-testid="moderation-hide-anyway">
        {{ __('ui.moderation.confirm_hide') }}
    </x-ui.button>
</div>
