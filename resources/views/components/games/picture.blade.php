{{--
    A picture an administrator chose, or a post's, on a game's screen: an
    <img> with its srcset and sizes, its AVIF copies before it for a browser
    that reads them (x-media.picture), and its own width and height unless the
    screen sizes it itself (:sized="false"). One not known to be safe for work
    labels the page that holds it (AdultContent).
--}}
@props(['image', 'alt' => '', 'sized' => true])
@php \App\Support\Seo\AdultContent::drawn(request(), $image); @endphp
<x-media.picture :avif-srcset="$image->avifSrcset" :sizes="$image->sizes"><img {{ $attributes }} src="{{ $image->src }}" @if ($image->srcset) srcset="{{ $image->srcset }}" sizes="{{ $image->sizes }}" @endif alt="{{ $alt }}" @if ($sized && $image->width) width="{{ $image->width }}" height="{{ $image->height }}" @endif></x-media.picture>
