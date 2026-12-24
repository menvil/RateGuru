@use('App\Support\Auth\AuthSurfaceContext')

<x-guest-layout :title="__('auth.forgot_password.title')">
    <x-auth.panel
        mode="forgot-password"
        :reset-link-sent-to="session(AuthSurfaceContext::RESET_LINK_SENT_TO)"
        :reset-link-sent-again="session(AuthSurfaceContext::RESET_LINK_SENT_AGAIN) === true"
        :reset-link-wait="session(AuthSurfaceContext::RESET_LINK_WAIT)"
    />
</x-guest-layout>
