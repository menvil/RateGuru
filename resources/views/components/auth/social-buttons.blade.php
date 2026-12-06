{{--
    The Google and Facebook entry points, and nothing else: the divider, the
    error line and the login/sign-up switch belong to the panel that composes
    them. The same links serve both modes — the provider flow decides on its
    own whether the person is signing in or signing up. Only the providers
    that are available right now are passed in (SocialProviderAvailability).
    While Google's own button is on (GoogleSignInButton), Google's link stands
    in a wrapper google-sign-in.js draws that button into, the link left for
    when Google's script cannot load.
--}}
@use('App\Enums\SocialProvider')
@use('App\Support\Auth\AuthSurfaceContext')
@use('App\Support\Auth\GoogleSignInButton')

@props([
    'providers' => [],
    'surface' => 'page',
    'mode' => 'login',
    'returnTo' => null,
])

@php
    $isModal = $surface === AuthSurfaceContext::MODAL;

    // Only the modal tells the provider round trip where it started. The
    // path is a hint for the server, which vets it before trusting it.
    $origin = $isModal
        ? [
            AuthSurfaceContext::SURFACE_FIELD => AuthSurfaceContext::MODAL,
            AuthSurfaceContext::MODE_FIELD => $mode,
            AuthSurfaceContext::RETURN_FIELD => $returnTo,
        ]
        : [];
    // Google's own button in place of its link while it is on: the surface it was pressed on goes with the token.
    $googleButton = app(GoogleSignInButton::class)->enabled();
    $googleSurface = $origin === [] ? [AuthSurfaceContext::SURFACE_FIELD => 'page'] : $origin;
@endphp

<div {{ $attributes->class(['space-y-3']) }} data-testid="social-buttons">
    @foreach ($providers as $provider)
        @if ($googleButton && $provider === SocialProvider::Google)
            <div class="rg-google-sign-in" data-google-sign-in="{{ json_encode($googleSurface) }}" data-testid="google-sign-in">
        @endif
        <a
            href="{{ route('auth.social.redirect', ['provider' => $provider->value] + $origin) }}"
            class="inline-flex h-[38px] w-full items-center justify-center gap-2 rounded-rgControl border border-rg-border2 bg-rg-card px-4 text-[13px] font-semibold text-rg-text2 transition-colors hover:bg-rg-card2 hover:text-rg-text focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-rg-accent focus-visible:ring-offset-2 focus-visible:ring-offset-rg-card"
            data-testid="social-{{ $provider->value }}"
            @if ($isModal) data-auth-return-link @endif
        >
            <x-auth.social-provider-icon :provider="$provider" />
            {{ __('auth.social.continue_with', ['provider' => $provider->label()]) }}
        </a>
        @if ($googleButton && $provider === SocialProvider::Google)
            </div>
        @endif
    @endforeach
    @if ($providers !== [])
        {{-- Signing in with a provider can make an account: doing so confirms what the email form's box asks. --}}
        <x-auth.social-age-terms class="text-center text-xs leading-5 text-rg-muted" />
    @endif
</div>
