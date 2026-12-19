{{--
    The root element must have the exact same shape on every render regardless of
    $variant. An earlier version branched the ROOT element itself
    (@if($variant === 'inline') @include(...) @else <div>...</div> @endif), and
    that alone broke Livewire's nested-child tracking for the 'menu'
    variant used in comment-item.blade.php ("Invalid Livewire child tag name"),
    even though that variant's own rendered output never changed — merely the
    possibility of a differently-shaped root was enough to confuse it. Keeping
    one unconditional root and branching only the content inside it avoids that.
--}}
<div
    class="leading-none"
    x-data="{ reportOpen: {{ $variant === 'inline' ? 'true' : 'false' }}, requested: null }"
    @if($variant === 'dialog')
        {{-- The page's one report dialog: shown at once, its form made fresh for what is reported. --}}
        {{-- What was asked to be reported (requested), against what the server opened the form for: until they
             agree — the request on its way, or failed — no form shows, so nothing is sent about the last one. --}}
        x-on:open-report.window="reportOpen = true; requested = $event.detail.type + ':' + $event.detail.id; $wire.open($event.detail.type, $event.detail.id)"
        data-testid="report-dialog"
    @endif
>
    @unless(in_array($variant, ['inline', 'dialog'], true))
        <button
            type="button"
            data-testid="report-button"
            @click="reportOpen = true"
            @class([
                'cursor-pointer transition',
                'inline-flex h-5 items-center text-xs font-semibold leading-none text-rg-muted hover:text-rg-dangerText' => $variant !== 'menu',
                'flex w-full items-center rounded-rgSm px-3 py-1.5 text-start text-sm font-semibold text-rg-dangerText hover:bg-rg-dangerSoft focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-rg-dangerText' => $variant === 'menu',
            ])
        >
            {{ __('ui.report.title') }}
        </button>
    @endunless

    @if($variant === 'inline')
        {{-- Inline variant renders just the form content; the caller owns the
             trigger button and the modal wrapper (see profile-page.blade.php). --}}
        @include('livewire.reports._report-modal-content')
    @else
        {{-- The page's dialog takes the focus: the menu it was opened from has closed. --}}
        <x-ui.modal title="{{ __('ui.report.modal_title') }}" state="reportOpen" close-on-escape :trap-focus="$variant === 'dialog'" :autofocus="$variant === 'dialog'" data-testid="report-modal">
            @if($variant === 'dialog')
                {{-- While it opens for what is reported, nothing of the last report shows: not its thanks, not its reason. --}}
                <div x-show="requested !== $wire.reportableType + ':' + $wire.reportableId" class="space-y-3" data-testid="report-dialog-loading">
                    <x-ui.skeleton shape="block" height="h-10" />
                    <x-ui.skeleton shape="block" height="h-24" />
                </div>
                <div x-show="requested === $wire.reportableType + ':' + $wire.reportableId" @if($reportableType === '') style="display: none" @endif data-testid="report-dialog-form">
                    @include('livewire.reports._report-modal-content')
                </div>
            @else
                @include('livewire.reports._report-modal-content')
            @endif
        </x-ui.modal>
    @endif
</div>
