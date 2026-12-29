<?php

return [
    'greeting' => 'Hello, :name!',
    'salutation' => 'Regards, :app',
    'fallback_greeting' => 'Hello!',
    'error_greeting' => 'Something went wrong.',
    'rights_reserved' => 'All rights reserved.',
    'action_fallback' => 'If the “:action” button does not work, copy this link into your browser:',

    'verify' => [
        'subject' => 'Confirm your email address',
        'line' => 'Please confirm your email address to finish setting up your account.',
        'action' => 'Confirm email address',
        'expires' => 'An account that is not confirmed within :days days of signing up is deleted.',
        'ignore' => 'If you did not create an account, you do not need to do anything.',
    ],

    'reset' => [
        'subject' => 'Reset your password',
        'line' => 'We received a request to reset the password of your account.',
        'action' => 'Reset password',
        'expire' => 'This password reset link will expire in :count minutes.',
        'ignore' => 'If it was not you, you do not need to do anything.',
    ],

    'contact' => [
        'subject' => 'New message from the site: :subject',
        'heading' => 'New message from the contact form',
        'name' => 'Name',
        'email' => 'Email',
        'message_subject' => 'Subject',
        'body' => 'Message',
    ],

    'challenge_prize' => [
        'subject' => 'Your prize from :site is ready',
        'line' => 'Well done! You completed the challenge “:challenge”. Here is your prize:',
        'action' => 'See your prize',
    ],
    'email_changed' => [
        'subject' => 'Your :site email address was changed',
        'line' => 'The email address of your :site account was changed to :email.',
        'not_you' => 'If this was not you, log in and change it back right away. If you cannot log in, write to us: :contact',
        'action' => 'Open your profile',
    ],

    'social' => [
        'account' => ':provider account: :email',
        'action' => 'Review connected accounts',
        'connected' => [
            'subject' => ':provider was connected to your account',
            'line' => 'A :provider account was connected to your :site account. It can now be used to log in.',
            'not_you' => 'If this was not you, open your profile and disconnect that account right away.',
        ],
        'disconnected' => [
            'subject' => ':provider was disconnected from your account',
            'line' => 'A :provider account was disconnected from your :site account. It can no longer be used to log in.',
            'not_you' => 'If this was not you, log in and check your connected accounts and your password.',
        ],
    ],
    'set_password' => [
        'subject' => 'Set your password',
        'line' => 'You asked to set a password for your account. After that you can also log in with your email and password.',
        'action' => 'Set a password',
        'expire' => 'This link will expire in :count minutes.',
    ],
];
