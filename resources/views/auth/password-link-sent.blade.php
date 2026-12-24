{{--
    The dialog's reset-link state once the link was sent, without the page
    around it: what PasswordResetLinkController answers the dialog's own script
    with (resources/js/password-link.js). The very panel a whole page draws.
--}}
@use('App\Enums\AuthModalMode')
@use('App\Support\Auth\AuthSurfaceContext')

<x-auth.panel
    :mode="AuthModalMode::ForgotPassword->value"
    :surface="AuthSurfaceContext::MODAL"
    :return-to="$returnTo"
    :active="false"
    :reset-link-sent-to="$email"
    :reset-link-sent-again="$again"
    :reset-link-wait="$wait"
    :reset-link-sets-password="$setsPassword"
/>
