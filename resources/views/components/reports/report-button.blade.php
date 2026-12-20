@props([
    // post | comment | user
    'type',
    'id',
    // menu: a row of an actions menu; link: a small word beside other actions
    'variant' => 'menu',
    // The Alpine state of the menu it sits in, closed as the dialog opens.
    'closes' => null,
])

{{-- Opens the page's one report dialog (livewire:reports.report-modal, variant dialog, in the layout) for this content.
     The menu it sits in closes, and the focus goes back to the menu's button first: the dialog hands the focus back
     to where it was when it opened, and this button is hidden by then. --}}
<button
    type="button"
    data-testid="report-button"
    x-on:click="{{ $closes ? '$el.closest(\'[x-show]\')?.parentElement?.querySelector(\'[data-menu-toggle]\')?.focus(); '.$closes.' = false; ' : '' }}$dispatch('open-report', { type: @js($type), id: {{ (int) $id }} })"
    @class([
        'cursor-pointer transition',
        'inline-flex h-5 items-center text-xs font-semibold leading-none text-rg-muted hover:text-rg-dangerText' => $variant !== 'menu',
        'flex w-full items-center rounded-rgSm px-3 py-1.5 text-start text-sm font-semibold text-rg-dangerText hover:bg-rg-dangerSoft focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-rg-dangerText' => $variant === 'menu',
    ])
>
    {{ __('ui.report.title') }}
</button>
