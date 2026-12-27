<?php

return [
    'greeting' => 'Hei, :name!',
    'salutation' => 'Vennlig hilsen :app',
    'fallback_greeting' => 'Hei!',
    'error_greeting' => 'Oi da!',
    'rights_reserved' => 'Alle rettigheter forbeholdt.',
    'action_fallback' => 'Hvis knappen «:action» ikke virker, kan du kopiere denne lenken inn i nettleseren:',

    'verify' => [
        'subject' => 'Bekreft e-postadressen din',
        'line' => 'Bekreft e-postadressen din for å fullføre oppsettet av kontoen.',
        'action' => 'Bekreft e-postadressen',
        'expires' => 'En konto som ikke er bekreftet innen :days dager etter registreringen, blir slettet.',
        'ignore' => 'Hvis du ikke har opprettet en konto, trenger du ikke gjøre noe.',
    ],

    'reset' => [
        'subject' => 'Tilbakestill passordet ditt',
        'line' => 'Vi har fått en forespørsel om å tilbakestille passordet for kontoen din.',
        'action' => 'Tilbakestill passord',
        'expire' => 'Denne lenken for tilbakestilling av passord utløper om :count minutter.',
        'ignore' => 'Hvis dette ikke var deg, trenger du ikke gjøre noe.',
    ],

    'contact' => [
        'subject' => 'Ny melding via kontaktskjemaet: :subject',
        'heading' => 'Ny melding via kontaktskjemaet',
        'name' => 'Navn',
        'email' => 'E-post',
        'message_subject' => 'Emne',
        'body' => 'Melding',
    ],

    'challenge_prize' => [
        'subject' => 'Premien din fra :site er klar',
        'line' => 'Godt jobbet: du fullførte :challenge. Her er premien din:',
        'action' => 'Se premien din',
    ],
    'email_changed' => [
        'subject' => 'E-postadressen din på :site er endret',
        'line' => 'E-postadressen til :site-kontoen din er endret til :email.',
        'not_you' => 'Hvis dette ikke var deg, logger du inn og endrer den tilbake med en gang. Hvis du ikke kan logge inn, skriv til oss: :contact',
        'action' => 'Åpne profilen din',
    ],

    'social' => [
        'account' => ':provider-konto: :email',
        'action' => 'Se gjennom tilkoblede kontoer',
        'connected' => [
            'subject' => ':provider ble koblet til kontoen din',
            'line' => 'En :provider-konto ble koblet til :site-kontoen din. Den kan nå brukes til å logge inn.',
            'not_you' => 'Hvis dette ikke var deg, åpner du profilen din og kobler den fra med en gang.',
        ],
        'disconnected' => [
            'subject' => ':provider ble koblet fra kontoen din',
            'line' => 'En :provider-konto ble koblet fra :site-kontoen din. Den kan ikke lenger brukes til å logge inn.',
            'not_you' => 'Hvis dette ikke var deg, logger du inn og kontrollerer de tilkoblede kontoene og passordet ditt.',
        ],
    ],
    'set_password' => [
        'subject' => 'Angi et passord for kontoen din',
        'line' => 'Du har bedt om å få angi et passord for kontoen din. Etter det kan du også logge inn med e-postadressen og passordet ditt.',
        'action' => 'Angi et passord',
        'expire' => 'Denne lenken utløper om :count minutter.',
    ],
];
