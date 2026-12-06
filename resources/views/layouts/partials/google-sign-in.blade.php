{{--
    Google's own sign-in button (GoogleSignInButton): what google-sign-in.js
    hands Google's script — the client, the script, this session's nonce and
    where the token goes — only for a guest, and only while it is on. Without it every Google button stays the site's own link.
--}}
@php($googleSignIn = app(\App\Support\Auth\GoogleSignInButton::class))
@if (auth()->guest() && $googleSignIn->enabled())
    <meta name="rg-google-sign-in" content="{{ json_encode([
        'client' => $googleSignIn->clientId(),
        'script' => $googleSignIn->scriptUrl(),
        'nonce' => $googleSignIn->nonce(session()->driver()),
        'endpoint' => route('auth.google.one-tap'),
    ]) }}">
@endif
