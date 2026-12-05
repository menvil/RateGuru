<?php

namespace App\Enums;

/**
 * What comes after an email typed into the sign-in screen: its password, the
 * rest of a new account, or the provider the account signs in with.
 */
enum EmailSignInStep: string
{
    case Password = 'password';
    case Register = 'register';
    case Provider = 'provider';
}
