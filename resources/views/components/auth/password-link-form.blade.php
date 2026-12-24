{{--
    Emails the link to choose a password to the address the sign-in screen
    already knows: one press, and the next screen says that the link was sent
    (reset-link-sent). Asking for the address again would make the person type
    it twice.

    The form itself shows nothing. The buttons that send it stand where the
    screen has them, inside its other forms, and name it by its id. The one
    that sets a first password says so with its own name (SET_FIELD), sent
    only when it is the one pressed. In the dialog's surface the answer comes
    in place, without a reload (resources/js/password-link.js).
--}}
@use('App\Enums\AuthModalMode')
@use('App\Support\Auth\AuthSurfaceContext')

@props([
    'surface' => 'page',
    'returnTo' => null,
    'email' => '',
])

<form method="POST" action="{{ route('password.email') }}" data-submit-once @if ($surface === AuthSurfaceContext::MODAL) data-password-link @endif hidden {{ $attributes }}>
    @csrf

    @if ($surface === AuthSurfaceContext::MODAL)
        <input type="hidden" name="{{ AuthSurfaceContext::SURFACE_FIELD }}" value="{{ AuthSurfaceContext::MODAL }}">
        <input type="hidden" name="{{ AuthSurfaceContext::MODE_FIELD }}" value="{{ AuthModalMode::ForgotPassword->value }}">
        <input type="hidden" name="{{ AuthSurfaceContext::RETURN_FIELD }}" value="{{ $returnTo }}" data-auth-return-input>
    @endif
    <input type="hidden" name="email" value="{{ $email }}">
</form>
