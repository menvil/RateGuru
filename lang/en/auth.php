<?php

return [
    'failed' => 'These credentials do not match our records.',
    'password' => 'The provided password is incorrect.',
    'throttle' => 'Too many login attempts. Please try again in :seconds seconds.',
    'username_unavailable' => 'Unable to create a unique username. Please try a different name.',
    'session_ended' => 'Your session has ended because this account\'s sign-in details changed. Please sign in again.',

    'prompts' => [
        'no_account' => "Don't have an account?",
        'have_account' => 'Already have an account?',
        'remembered_password' => 'Remembered your password?',
    ],

    'fields' => [
        'name' => 'Name',
        'username' => 'Username',
        'email' => 'Email',
        'password' => 'Password',
        'password_confirmation' => 'Confirm Password',
    ],

    'login' => [
        'title' => 'Log in',
        'action' => 'Log in',
        'remember' => 'Remember me',
        'forgot_password' => 'Forgot your password?',
    ],

    'register' => [
        'title' => 'Sign up',
        'action' => 'Sign up',
        'refused' => 'We could not finish signing you up. Please try again later.',
        'javascript_required' => 'The security check did not load. Turn on JavaScript or reload the page to finish signing up.',
        'age_terms' => 'I am 18 or older, and I accept the :terms and the :privacy.',
        'age_terms_required' => 'Confirm that you are 18 or older and accept the Terms of Use and the Privacy Policy.',
        'terms_link' => 'Terms of Use',
        'privacy_link' => 'Privacy Policy',
    ],

    'divider' => 'or',

    'email_first' => [
        'continue' => 'Continue',
        'change' => 'Change',
        'signs_in_with' => 'This email signs in with :provider.',
        'failed' => 'We could not check this email. Try again.',
        'too_many' => 'Too many tries. Wait a minute and try again.',
    ],

    'forgot_password' => [
        'title' => 'Reset password',
        'intro' => 'Forgot your password? No problem. Just let us know your email address and we will email you a password reset link that will allow you to choose a new one.',
        'action' => 'Email Password Reset Link',
    ],

    'reset_password' => [
        'action' => 'Reset Password',
    ],

    'confirm_password' => [
        'intro' => 'This is a secure area of the application. Please confirm your password before continuing.',
        'action' => 'Confirm',
    ],

    'confirm_identity' => [
        'intro' => 'For your security, confirm it’s you: sign in again with an account connected to your profile.',
        'continue_with' => 'Continue with :provider',
        'mismatch' => 'That :provider account is not the one connected to your profile.',
        'no_method' => 'Your account has no password and no sign-in that works right now. Set a password first — we will email you a link.',
        'confirmed' => 'Confirmed. You can continue now.',
    ],

    'verify_email' => [
        'intro' => "Thanks for signing up! Before getting started, could you verify your email address by clicking on the link we just emailed to you? If you didn't receive the email, we will gladly send you another.",
        'link_sent' => 'A new confirmation link has been sent to your current email address.',
        'resend' => 'Resend Verification Email',
        'confirmed' => 'Your email address is confirmed.',
        'link_expired' => 'This confirmation link has expired. Request a new one below.',
        'throttled' => 'You can request a new link in :minutes min.',
        'notice_changed_address' => 'Confirm your new email address, :email, to post, comment, vote and follow. If you have no link, request a new one.',
    ],

    'social' => [
        'continue_with' => 'Continue with :provider',
        'age_terms' => 'By continuing, you confirm that you are 18 or older and accept the :terms and the :privacy.',
        'unavailable' => 'Sign-in with :provider is currently unavailable.',
        'unavailable_notice' => 'Sign-in with :provider is turned off. If you used to sign in with :provider, set a password for your account — we will email you a link.',
        'unavailable_set_password' => 'Set a password',
        'cancelled' => 'Sign-in with :provider was cancelled. Please try again.',
        'failed' => 'We could not sign you in with :provider. Please try again.',
        'expired' => 'Your :provider sign-in expired before it finished. Please start again.',
        'email_missing' => 'Your :provider account did not share an email address, so it cannot be used to sign in.',
        'email_taken' => 'The email address of this :provider account belongs to another :site account. Sign in to that account to connect :provider there.',
        'link_expired' => 'Your account connection session expired or changed. Please start connecting the account again.',
        'already_signed_in' => 'You are already signed in. To sign in with :provider as well, connect it under Connected accounts.',
        'already_linked' => 'This :provider account is already connected to a different account.',
        'provider_already_linked' => 'Your account is already connected to a different :provider account.',
        'pending_link' => 'This email address already has an account. Sign in the way you did before — with your password or with another social account — and your :provider account will be connected automatically.',
        'password_removed' => 'Your email is confirmed through :provider. A password that had been set for this email address was removed — you can set a new one in your profile.',
        'address_unconfirmed' => 'Confirm your email address first, then connect :provider.',
    ],
];
