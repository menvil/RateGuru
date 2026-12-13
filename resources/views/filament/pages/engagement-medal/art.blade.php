{{--
    A medal's picture at one size: the picture uploaded, or the placeholder —
    a medal on a ribbon in the tier's metal (Bronze to Diamond), the plain one
    for a medal without tiers. $url is null for none; $tier is 0 for a medal
    without tiers, else its position; $size is in pixels.
--}}
@php
    $metal = [1 => 'bronze', 2 => 'silver', 3 => 'gold', 4 => 'platinum', 5 => 'diamond'][$tier] ?? 'plain';
@endphp
<span class="rg-admin-medal-art rg-admin-medal-art--{{ $metal }}" style="inline-size: {{ $size }}px; block-size: {{ $size }}px">
    @if ($url !== null)
        <img src="{{ $url }}" alt="{{ $alt }}" width="{{ $size }}" height="{{ $size }}" />
    @else
        <svg viewBox="0 0 48 48" role="img" aria-label="{{ $alt }}: the placeholder" width="{{ $size }}" height="{{ $size }}">
            <path d="M15 3h7l4 13h-7z" class="rg-admin-medal-art__ribbon" />
            <path d="M33 3h-7l-4 13h7z" class="rg-admin-medal-art__ribbon rg-admin-medal-art__ribbon--back" />
            <circle cx="24" cy="30" r="14" class="rg-admin-medal-art__disc" />
            <circle cx="24" cy="30" r="10" class="rg-admin-medal-art__rim" />
            <path d="M24 23.5l2 4.2 4.6.6-3.4 3.1.9 4.5-4.1-2.3-4.1 2.3.9-4.5-3.4-3.1 4.6-.6z" class="rg-admin-medal-art__star" />
        </svg>
    @endif
</span>
