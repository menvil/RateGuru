{{--
    An <img> (the slot) with the AVIF copies of its srcset before it, for a
    browser that reads AVIF; the slot alone when there are none — an asset
    made before the copies, or a host whose GD cannot write AVIF. The
    picture is display: contents, so it adds no box: the img stays the item
    of whatever flex, grid or inline box holds it, sized by its own classes,
    as it was without one. Its source would become an item of that box too,
    an empty one that takes the first cell of a grid, so it is hidden: a
    browser still reads it to choose the file. A source never reads the img's
    sizes, so it is given the same.
--}}
@props([
    'avifSrcset' => null,
    'sizes' => null,
])

@if (filled($avifSrcset))
<picture class="contents"><source hidden type="image/avif" srcset="{{ $avifSrcset }}" @if (filled($sizes)) sizes="{{ $sizes }}" @endif />{{ $slot }}</picture>
@else
{{ $slot }}
@endif
