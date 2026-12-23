{{--
    A page for a request that failed: no access, a form gone stale, too many
    requests, a failure of the site's own, maintenance under way. It stands
    alone — no layout, no built files, nothing read from the database, the
    session or the account — so it can be drawn when any of those is what
    failed. Its language is settled before it is drawn (RequestLanguage).
    404 and 410 are the site's own pages, in its layout.
--}}
<!DOCTYPE html>
<html lang="{{ str_replace('_', '-', app()->getLocale()) }}" dir="{{ app(\App\Support\Locale\LocaleManager::class)->direction() }}" data-theme="dark" data-theme-preference="system" data-theme-source="default">
    <head>
        <meta charset="utf-8">
        <meta name="viewport" content="width=device-width, initial-scale=1">
        <title>@yield('title')</title>
        <script>{!! file_get_contents(resource_path('js/theme-bootstrap.js')) !!}</script>
        {{-- The colours of theme.css, which this page does not load. --}}
        <style>
            html { --bg: #0a0a0f; --text: #e8e8ee; --muted: #a0a0ae; --accent: #a855f7; --button: #9333ea; --button-hover: #7e22ce; color-scheme: dark; }
            html[data-theme="light"] { --bg: #f7f7fb; --text: #14141c; --muted: #64647a; --accent: #7c3aed; --button: #7c3aed; --button-hover: #6d28d9; color-scheme: light; }
            * { box-sizing: border-box; margin: 0; }
            body { display: flex; min-height: 100vh; align-items: center; justify-content: center; padding: 24px 16px; background: var(--bg); color: var(--text); font-family: ui-sans-serif, system-ui, -apple-system, "Segoe UI", Roboto, "Noto Sans", sans-serif; text-align: center; }
            main { max-width: 28rem; }
            .code { color: var(--accent); font-size: 3.75rem; font-weight: 800; line-height: 1; }
            h1 { margin-top: 16px; font-size: 1.25rem; font-weight: 700; line-height: 1.4; }
            .description { margin-top: 8px; color: var(--muted); font-size: .875rem; line-height: 1.6; }
            a { display: inline-flex; min-height: 38px; align-items: center; margin-top: 24px; border-radius: 10px; padding: 8px 16px; background: var(--button); color: #fff; font-size: 13px; font-weight: 600; text-decoration: none; }
            a:hover { background: var(--button-hover); }
            a:focus-visible { outline: 2px solid var(--accent); outline-offset: 2px; }
        </style>
    </head>
    <body>
        <main data-testid="error-@yield('code')">
            <p class="code">@yield('code')</p>
            <h1>@yield('title')</h1>
            @hasSection('description')
                <p class="description">@yield('description')</p>
            @endif
            @section('action')
                <a href="{{ url('/') }}">{{ __('ui.errors.back_home') }}</a>
            @show
        </main>
    </body>
</html>
