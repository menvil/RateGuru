{{--
    A medal's picture as members see it: the one uploaded, or the placeholder
    — a medal on a ribbon in its tier's metal — and a hidden one not earned a
    silhouette, and one not earned yet greyed. $art is null for none; $artAvif
    its AVIF copy, null for none; $tier is 0 for a medal without tiers; $size
    in pixels; $silhouette true for a hidden medal not earned; $grey true for a
    medal not earned yet.
--}}
@php
    $artAvif ??= null;
    $silhouette ??= false;
    $grey ??= false;
    $metals = [0 => ['#9aa3ad', '#d7dce2'], 1 => ['#a8673a', '#e0a877'], 2 => ['#8e98a3', '#dfe4ea'], 3 => ['#c69214', '#f6d77a'], 4 => ['#6f8fa6', '#cfe1ee'], 5 => ['#3f8fc4', '#b9e3fb']];
    [$metal, $shine] = $metals[$tier] ?? $metals[0];
@endphp
<span class="inline-grid shrink-0 place-items-center overflow-hidden rounded-[22%] {{ $silhouette ? 'opacity-40 grayscale' : ($grey ? 'grayscale' : '') }}" style="inline-size: {{ $size }}px; block-size: {{ $size }}px">
    @if ($art !== null && ! $silhouette)
        <x-media.picture :avif-srcset="$artAvif">
            <img src="{{ $art }}" alt="{{ $alt }}" width="{{ $size }}" height="{{ $size }}" class="size-full object-cover" loading="lazy" />
        </x-media.picture>
    @else
        <svg viewBox="0 0 48 48" role="img" aria-label="{{ $alt }}" width="{{ $size }}" height="{{ $size }}">
            <path d="M15 3h7l4 13h-7z" class="fill-rg-text" />
            <path d="M33 3h-7l-4 13h7z" class="fill-rg-text2" />
            <circle cx="24" cy="30" r="14" fill="{{ $silhouette ? 'currentColor' : $metal }}" class="{{ $silhouette ? 'text-rg-muted' : '' }}" />
            @unless ($silhouette)
                <circle cx="24" cy="30" r="10" fill="none" stroke="{{ $shine }}" stroke-width="1.5" />
                <path d="M24 23.5l2 4.2 4.6.6-3.4 3.1.9 4.5-4.1-2.3-4.1 2.3.9-4.5-3.4-3.1 4.6-.6z" fill="{{ $shine }}" />
            @endunless
        </svg>
    @endif
</span>
