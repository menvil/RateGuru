{{--
    Words in another language inside the administration's English: isolated,
    and read the way that language is (LocaleManager::direction()), so a
    right-to-left name keeps its letters and the punctuation around it in
    order without moving the line it sits in.
--}}
@props(['code'])
<bdi lang="{{ $code }}" dir="{{ app(\App\Support\Locale\LocaleManager::class)->direction($code) }}" {{ $attributes }}>{{ $slot }}</bdi>
