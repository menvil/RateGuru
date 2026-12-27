{{-- Asks traffic.js to measure what the visitor sees and does; with the hosts of the pictures and of the built files,
     so it can say which the page's largest picture came from. --}}
<meta name="rg-presence" content="1" data-media="{{ $projectSettings->mediaUrl() }}" data-static="{{ app(\App\Support\Assets\BuiltFiles::class)->host() }}">
