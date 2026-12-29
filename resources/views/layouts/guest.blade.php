<!DOCTYPE html>
<html lang="{{ str_replace('_', '-', app()->getLocale()) }}" dir="{{ app(\App\Support\Locale\LocaleManager::class)->direction() }}" data-theme="{{ $appliedTheme }}" data-theme-preference="{{ $themePreference }}" data-theme-source="{{ $themeSource }}">
    <head>
        <meta charset="utf-8">
        <meta name="viewport" content="width=device-width, initial-scale=1">
        <meta name="csrf-token" content="{{ csrf_token() }}">
        @include('layouts.partials.google-sign-in')
        @if ($trafficArrival = app(\App\Support\Traffic\Capture\TrafficArrival::class)->pending())
            <meta name="rg-arrival" content="{{ $trafficArrival }}">
        @endif
        {{-- An arriving page measures what its visitor sees and does while that is switched on (traffic.js). --}}
        @if (app(\App\Support\Traffic\Capture\TrafficArrival::class)->arrived() && \App\Models\TrafficSetting::captureFlags()['presence'])
            @include('layouts.partials.presence-meta')
        @endif

        @php($pageTitle = \App\Support\Seo\PageMeta::title($title ?? null, $projectSettings))
        <title>{{ $pageTitle }}</title>
        {{-- Its address in search results and its card where it is shared, as every page has (layouts.app). --}}
        @include('layouts.partials.share-meta', ['shareTitle' => $pageTitle, 'shareDescription' => null])

        @include('layouts.partials.favicons')

        <script>{!! file_get_contents(resource_path('js/theme-bootstrap.js')) !!}</script>

        {{-- The site's styles, written into the page (App\Support\Assets\InlineStyles), and its bundle, Livewire and
             Alpine in it: the sign-in screen steps from the email on to what it needs (x-auth.email-first), though
             these pages have no Livewire component. --}}
        @inlineStyles('resources/css/app.css')
        @vite('resources/js/app.js')

        @livewireStyles
    </head>
    <body class="min-h-screen bg-rg-bg font-sans text-rg-text antialiased">
        <main class="flex min-h-screen items-center justify-center px-4 py-10 sm:px-6" data-screenshot="auth-page">
            <section class="w-full max-w-md">
                <div class="mb-8 flex justify-center">
                    <a href="{{ url('/') }}" class="rounded-rgControl px-2 py-1 text-[22px] font-extrabold tracking-tight text-rg-text transition-colors hover:text-rg-accent focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-rg-accent focus-visible:ring-offset-2 focus-visible:ring-offset-rg-bg">
                        <x-brand-wordmark />
                    </a>
                </div>

                <div class="rounded border border-rg-border bg-rg-card p-6 shadow-xl shadow-black/20 sm:p-8">
                    {{ $slot ?? '' }}
                    @yield('content')
                </div>
            </section>
        </main>
        @livewireScriptConfig
    </body>
</html>
