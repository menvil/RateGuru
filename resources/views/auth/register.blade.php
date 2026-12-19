<x-guest-layout :title="__('auth.register.title')">
    <x-auth.panel mode="register" />
    {{-- A sign-in or sign-up form shown: the traffic tracker counts the visit as having seen one. The
         page opens on the email, as Log in does; the sign-in screen counts the registration form once
         the email turns out to need one (resources/js/email-first.js). --}}
    <div hidden data-rg-traffic-signal="signup_form" data-rg-traffic-mode="login" data-rg-traffic-trigger="page"></div>
</x-guest-layout>
