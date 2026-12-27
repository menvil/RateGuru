{{--
    "Forgot your password?" on the sign-in screen: it sends the form that
    emails the link (password-link-form), named by `form`, to the address the
    screen has. The email step and the password step both have it, and look
    the same for it.
--}}
@props(['form'])

<button
    type="submit"
    form="{{ $form }}"
    {{ $attributes->class('cursor-pointer rounded-md text-sm text-rg-muted underline hover:text-rg-text2 focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-rg-accent disabled:cursor-default disabled:opacity-60') }}
>{{ __('auth.login.forgot_password') }}</button>
