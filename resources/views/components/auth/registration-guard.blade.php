{{-- What every sign-up form carries for ScreenRegistrationAction (auth.human-check). --}}
<x-auth.human-check
    :action="\App\Support\Auth\TurnstileVerifier::ACTION"
    :failed="__('auth.register.javascript_required')"
    testid="registration-challenge"
/>
