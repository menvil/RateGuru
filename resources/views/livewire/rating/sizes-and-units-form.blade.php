<form wire:submit="save" class="mt-4 space-y-4">
    <div>
        <label for="sizes-and-units-country-{{ $dialog ? 'dialog' : 'card' }}" class="sr-only">{{ __('ui.settings.sizes') }}</label>
        <select
            wire:model="country"
            id="sizes-and-units-country-{{ $dialog ? 'dialog' : 'card' }}"
            class="block w-full max-w-xs rounded-rgControl border border-rg-border2 bg-rg-card px-3 py-2 text-sm text-rg-text focus:border-rg-accent focus:outline-none focus:ring-2 focus:ring-rg-accent/25"
        >
            <option value="">{{ $automatic }}</option>
            @foreach ($countries as $code => $name)
                <option value="{{ $code }}">{{ \App\Support\Geo\Countries::flag($code) }} {{ $name }}</option>
            @endforeach
        </select>

        @error('country')
            <p class="mt-1 text-xs text-rg-danger">{{ $message }}</p>
        @enderror
    </div>

    <div class="flex gap-2 {{ $dialog ? 'justify-end' : '' }}">
        @if ($dialog)
            <x-ui.button type="button" variant="ghost" x-on:click="sizesOpen = false">{{ __('ui.actions.cancel') }}</x-ui.button>
        @endif
        <x-ui.button type="submit" wire:loading.attr="disabled" wire:target="save">{{ __('ui.actions.save') }}</x-ui.button>
    </div>
</form>
