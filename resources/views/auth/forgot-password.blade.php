<x-guest-layout :title="__('auth.forgot_password.title')">
    <!-- Session Status -->
    <x-auth-session-status class="mb-4" :status="session('status')" />

    <x-auth.panel mode="forgot-password" />
</x-guest-layout>
