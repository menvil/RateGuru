<section data-testid="level-visibility-form">
    <form wire:submit="save" class="space-y-4">
        <div class="flex items-start gap-3">
            <x-ui.checkbox
                wire:model.live="show_level"
                id="show_level"
                data-testid="level-visibility-show"
                class="mt-0.5"
            />
            <div>
                <label for="show_level" class="cursor-pointer text-sm font-medium text-rg-text">
                    {{ __('engagement.settings.show_level') }}
                </label>
                <p class="mt-0.5 text-xs text-rg-muted">{{ __('engagement.settings.show_level_description') }}</p>
            </div>
        </div>

        <div class="flex items-center gap-4">
            <x-ui.button type="submit" wire:loading.attr="disabled" wire:target="save">
                {{ __('ui.actions.save') }}
            </x-ui.button>

            <p class="text-sm text-rg-muted" role="status" data-testid="level-visibility-saved">@if($saved){{ __('ui.actions.saved') }}@endif</p>
        </div>
    </form>
</section>
