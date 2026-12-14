{{-- The Home Screen app's first start with a hand-over code (ReceiveAppHandover): only a page running as the installed app hands the code in; a browser tab goes on without it. --}}
<!DOCTYPE html>
<html lang="{{ str_replace('_', '-', app()->getLocale()) }}">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="robots" content="noindex">
    <meta name="referrer" content="no-referrer">
    <title>{{ $siteName }}</title>
    <noscript><meta http-equiv="refresh" content="0;url={{ $onward }}"></noscript>
</head>
<body>
    <form method="POST" action="{{ route('app.handover.take', absolute: false) }}" data-testid="app-handover">
        @csrf
        <input type="hidden" name="code" value="{{ $code }}">
    </form>
    <script>
        (function () {
            var app = window.navigator.standalone === true || (typeof window.matchMedia === 'function' && window.matchMedia('(display-mode: standalone)').matches);

            if (app) {
                document.querySelector('[data-testid="app-handover"]').submit();
            } else {
                window.location.replace(@json($onward));
            }
        })();
    </script>
</body>
</html>
