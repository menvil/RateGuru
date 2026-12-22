{{--
    A picture an administrator chose, or a post's, on a game's screen: an
    <img> with its srcset and sizes, and its own width and height unless the
    screen sizes it itself (:sized="false"). Drawing one not known to be safe
    for work labels the page (AdultContent); one only prepared does not.
--}}
@props(['image', 'alt' => '', 'sized' => true])
@php \App\Support\Seo\AdultContent::drawn(request(), $image); @endphp
<img {{ $attributes }} src="{{ $image->src }}" @if ($image->srcset) srcset="{{ $image->srcset }}" sizes="{{ $image->sizes }}" @endif alt="{{ $alt }}" @if ($sized && $image->width) width="{{ $image->width }}" height="{{ $image->height }}" @endif>
