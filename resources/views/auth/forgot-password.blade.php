@use('App\Support\Auth\AuthSurfaceContext')

{{-- A request that was refused says so with what it sent. --}}
@php($setsPassword = session(AuthSurfaceContext::RESET_LINK_SETS_PASSWORD) === true || old(AuthSurfaceContext::SET_FIELD) !== null)

<x-guest-layout :title="$setsPassword ? __('profile.password.set_title') : __('auth.forgot_password.title')">
    <x-auth.panel
        mode="forgot-password"
        :reset-link-sent-to="session(AuthSurfaceContext::RESET_LINK_SENT_TO)"
        :reset-link-sent-again="session(AuthSurfaceContext::RESET_LINK_SENT_AGAIN) === true"
        :reset-link-wait="session(AuthSurfaceContext::RESET_LINK_WAIT)"
        :reset-link-sets-password="$setsPassword"
    />
</x-guest-layout>
