{{-- Sizes and units (App\Livewire\Rating\SizesAndUnits): the settings page's card, or the dialog a question's
     "Change" opens (rg-sizes-and-units, x-voting.rating-options). --}}
<div>
    @if ($layout === 'dialog')
        <div x-data="{ sizesOpen: false }" x-on:rg-sizes-and-units.window="sizesOpen = true" data-testid="sizes-and-units-dialog">
            <x-ui.modal :title="__('ui.settings.sizes')" state="sizesOpen" size="sm" trap-focus close-on-escape sheet-on-phones>
                <p class="text-sm leading-6 text-rg-muted">{{ __('ui.settings.sizes_description') }}</p>
                @include('livewire.rating.sizes-and-units-form', ['dialog' => true])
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
