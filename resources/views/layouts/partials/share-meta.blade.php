{{--
    A page's canonical address and the card it is shared with, for every page
    that writes none of its own (a post and a game do). The feed keeps its
    page number and drops the visitor's choices (Canonical); the card is the
    page's title and description over the site's own picture, and names the
    plain address, whichever language edition draws it. A page offered to
    search engines in more than one language links its languages to one
    another (Canonical::alternates()). The home page also says what the site
    is (SiteStructuredData).
--}}
@php
    $canonicalUrl = \App\Support\Seo\Canonical::url(request());
    $shareUrl = \App\Support\Seo\Canonical::plainUrl(request());
    $alternates = \App\Support\Seo\Canonical::alternates(request());
    $shareImage = asset(config('share.open_graph.fallback_path'));
@endphp
<link rel="canonical" href="{{ $canonicalUrl }}">
@foreach ($alternates as $hreflang => $alternate)
    <link rel="alternate" hreflang="{{ $hreflang }}" href="{{ $alternate }}">
@endforeach
<meta property="og:type" content="website">
<meta property="og:site_name" content="{{ $projectSettings->siteName() }}">
<meta property="og:title" content="{{ $shareTitle }}">
@if ($shareDescription !== null && $shareDescription !== '')
    <meta property="og:description" content="{{ $shareDescription }}">
@endif
<meta property="og:url" content="{{ $shareUrl }}">
<meta property="og:image" content="{{ $shareImage }}">
<meta name="twitter:card" content="summary_large_image">
<meta name="twitter:title" content="{{ $shareTitle }}">
@if ($shareDescription !== null && $shareDescription !== '')
    <meta name="twitter:description" content="{{ $shareDescription }}">
@endif
<meta name="twitter:image" content="{{ $shareImage }}">
@if (request()->routeIs('feed') && app(\App\Support\Locale\LanguagePrefix::class)->current() === null && $canonicalUrl === url('/'))
    <script type="application/ld+json">{!! \App\Support\Seo\SiteStructuredData::json($projectSettings) !!}</script>
@endif
