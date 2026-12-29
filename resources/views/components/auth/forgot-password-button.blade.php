{{--
    "Forgot your password?" on the sign-in screen: it sends the form that
    emails the link (password-link-form), named by `form`, to the address the
    screen has. The email step and the password step both have it, and look
    the same for it. With `href` it is a link to that page instead, for a
    screen that has no address to send it to.
--}}
@props(['form' => null, 'href' => null])

@php
    $classes = 'cursor-pointer rounded-md text-sm text-rg-muted underline hover:text-rg-text2 focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-rg-accent disabled:cursor-default disabled:opacity-60';
@endphp

@if ($href !== null)
    <a href="{{ $href }}" {{ $attributes->class($classes) }}>{{ __('auth.login.forgot_password') }}</a>
@else
    <button type="submit" form="{{ $form }}" {{ $attributes->class($classes) }}>{{ __('auth.login.forgot_password') }}</button>
@endif
