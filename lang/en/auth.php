<?php

return [
    'failed' => 'Wrong email or password.',
    'password' => 'Wrong password.',
    'throttle' => 'Too many attempts. Please try again in :seconds second.|Too many attempts. Please try again in :seconds seconds.',
    'username_unavailable' => 'Unable to create a unique username. Please try a different name.',
    'session_ended' => 'You were logged out because the login details of this account changed. Please log in again.',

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
        'password_confirmation' => 'Confirm password',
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
        'signs_in_with' => 'For this email, log in with :provider.',
        'failed' => 'We could not check this email. Try again.',
        'too_many' => 'Too many attempts. Wait a minute and try again.',
    ],

    'forgot_password' => [
        'title' => 'Reset password',
        'intro' => 'Enter your email address and we will send you a link to choose a new password.',
        'action' => 'Email me a link',
        'not_arrived' => 'If the email has not arrived in a few minutes, check your spam folder.',
        'sent_again' => 'We have sent the email again.',
    ],

    'reset_password' => [
        'action' => 'Reset password',
    ],

    'confirm_password' => [
        'intro' => 'Please confirm your password to continue.',
        'action' => 'Confirm',
    ],

    'confirm_identity' => [
        'intro' => 'For your security, confirm it’s you: log in again with an account connected to your profile.',
        'continue_with' => 'Continue with :provider',
        'mismatch' => 'That :provider account is not the one connected to your profile.',
        'no_method' => 'Your account has no password and no other way to log in that works right now. Set a password first — we will email you a link.',
        'confirmed' => 'Confirmed. You can continue now.',
    ],

    'verify_email' => [
        'intro' => 'Open the link we sent to your email address to confirm it. If the email has not arrived, we can send another.',
        'link_sent' => 'A new confirmation link has been sent to your current email address.',
        'resend' => 'Send the email again',
        'confirmed' => 'Your email address is confirmed.',
        'link_expired' => 'This confirmation link has expired. Request a new one below.',
        'throttled' => 'You can request a new link in :minutes min.',
        'notice_changed_address' => 'Confirm your new email address, :email, to post, comment, vote and follow. If the email has not arrived, request a new link.',
    ],

    'social' => [
        'continue_with' => 'Continue with :provider',
        'age_terms' => 'By continuing, you confirm that you are 18 or older and accept the :terms and the :privacy.',
        'unavailable' => 'Logging in with :provider is currently unavailable.',
        'unavailable_notice' => 'Logging in with :provider is turned off. If you used to log in with :provider, set a password for your account — we will email you a link.',
        'unavailable_set_password' => 'Set a password',
        'cancelled' => 'Logging in with :provider was cancelled. Please try again.',
        'failed' => 'We could not log you in with :provider. Please try again.',
        'expired' => 'Logging in with :provider took too long. Please start again.',
        'email_missing' => 'Your :provider account did not share an email address, so it cannot be used to log in.',
        'email_taken' => 'The email address of this :provider account belongs to another :site account. Log in to that account to connect :provider there.',
        'link_expired' => 'Your account connection session expired or changed. Please start connecting the account again.',
        'already_signed_in' => 'You are already logged in. To log in with :provider as well, connect it under Connected accounts.',
        'already_linked' => 'This :provider account is already connected to a different account.',
        'provider_already_linked' => 'Your account is already connected to a different :provider account.',
        'pending_link' => 'This email address already has an account. Log in the way you did before — with your password or with another social account — and your :provider account will be connected automatically.',
        'password_removed' => 'Your email is confirmed through :provider. A password that had been set for this email address was removed — you can set a new one in your profile.',
        'address_unconfirmed' => 'Confirm your email address first, then connect :provider.',
    ],
];
