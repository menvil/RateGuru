{{--
    A cross over the corner of a chosen picture's, GIF's or video's preview: plain to see and to
    press, it lets what was chosen go and brings the choice of a file or a link back. Named
    "Remove" for screen readers and as its tooltip. The caller says what it does (x-on:click)
    and names it for tests (data-testid).
--}}
<button
    type="button"
    aria-label="{{ __('ui.upload.remove_media') }}"
    title="{{ __('ui.upload.remove_media') }}"
    {{ $attributes->merge(['class' => 'absolute top-2 inset-e-2 z-10 grid size-8 place-items-center rounded-rgPill border border-rg-border2 bg-rg-card/95 text-rg-text shadow-rgDropdown transition hover:bg-rg-cardHover focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-rg-accent']) }}
>
    <x-ui.icon name="x" class="size-4" />
</button>
