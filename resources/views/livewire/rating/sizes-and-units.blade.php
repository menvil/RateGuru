{{-- Sizes and units (App\Livewire\Rating\SizesAndUnits): the settings page's card, or the dialog a question's
     "Change" opens (rg-sizes-and-units, x-voting.rating-options). --}}
<div>
    @if ($layout === 'dialog')
        {{-- Drawn empty on every page, reading nothing, until a question's Change opens it. --}}
        <div x-data="{ sizesOpen: false }" x-on:rg-sizes-and-units.window="sizesOpen = true; if (! $wire.opened) $wire.open()" data-testid="sizes-and-units-dialog">
            <x-ui.modal :title="__('ui.settings.sizes')" state="sizesOpen" size="sm" trap-focus close-on-escape sheet-on-phones>
                <p class="text-sm leading-6 text-rg-muted">{{ __('ui.settings.sizes_description') }}</p>
                @if ($opened)
                    @include('livewire.rating.sizes-and-units-form', ['dialog' => true])
                @else
                    <div class="mt-4 h-10 w-full max-w-xs animate-pulse rounded-rgControl bg-rg-card2" aria-hidden="true"></div>
                @endif
            </x-ui.modal>
        </div>
    @else
        <section data-testid="sizes-and-units-settings">
            <header>
                <h2 class="text-base font-semibold text-rg-text">{{ __('ui.settings.sizes') }}</h2>
                <p class="mt-1 text-sm text-rg-muted">{{ __('ui.settings.sizes_description') }}</p>
            </header>
            @include('livewire.rating.sizes-and-units-form', ['dialog' => false])
        </section>
    @endif
</div>
