<?php

return [
    'greeting' => 'Hej, :name!',
    'salutation' => 'Venlig hilsen :app',
    'fallback_greeting' => 'Hej!',
    'error_greeting' => 'Noget gik galt.',
    'rights_reserved' => 'Alle rettigheder forbeholdes.',
    'action_fallback' => 'Hvis knappen „:action“ ikke virker, så kopiér dette link til din browser:',

    'verify' => [
        'subject' => 'Bekræft din e-mailadresse',
        'line' => 'Bekræft din e-mailadresse for at gøre oprettelsen af din konto færdig.',
        'action' => 'Bekræft e-mailadresse',
        'expires' => 'En konto, der ikke er bekræftet inden for :days dage efter tilmeldingen, bliver slettet.',
        'ignore' => 'Hvis du ikke har oprettet en konto, behøver du ikke gøre noget.',
    ],

    'reset' => [
        'subject' => 'Nulstil din adgangskode',
        'line' => 'Vi har modtaget en anmodning om at nulstille adgangskoden til din konto.',
        'action' => 'Nulstil adgangskode',
        'expire' => 'Dette link til nulstilling af adgangskoden udløber om :count min.',
        'ignore' => 'Hvis det ikke var dig, behøver du ikke gøre noget.',
    ],

    'contact' => [
        'subject' => 'Ny besked fra webstedet: :subject',
        'heading' => 'Ny besked via kontaktformularen',
        'name' => 'Navn',
        'email' => 'E-mail',
        'message_subject' => 'Emne',
        'body' => 'Besked',
    ],

    'challenge_prize' => [
        'subject' => 'Din præmie fra :site er klar',
        'line' => 'Godt gået! Du har gennemført udfordringen „:challenge“. Her er din præmie:',
        'action' => 'Se din præmie',
    ],
    'email_changed' => [
        'subject' => 'Din e-mailadresse på :site er blevet ændret',
        'line' => 'E-mailadressen på din :site-konto er blevet ændret til :email.',
        'not_you' => 'Hvis det ikke var dig, så log ind og skift den tilbage med det samme. Hvis du ikke kan logge ind, så skriv til os: :contact',
        'action' => 'Åbn din profil',
    ],

    'social' => [
        'account' => ':provider-konto: :email',
        'action' => 'Gennemgå forbundne konti',
        'connected' => [
            'subject' => ':provider er blevet forbundet med din konto',
            'line' => 'En :provider-konto er blevet forbundet med din :site-konto. Den kan nu bruges til at logge ind.',
            'not_you' => 'Hvis det ikke var dig, så åbn din profil, og afbryd forbindelsen til den konto med det samme.',
        ],
        'disconnected' => [
            'subject' => 'Forbindelsen mellem :provider og din konto er blevet afbrudt',
            'line' => 'Forbindelsen mellem en :provider-konto og din :site-konto er blevet afbrudt. Du kan ikke længere bruge :provider til at logge ind.',
            'not_you' => 'Hvis det ikke var dig, så log ind, og tjek dine forbundne konti og din adgangskode.',
        ],
    ],
    'set_password' => [
        'subject' => 'Opret din adgangskode',
        'line' => 'Du har bedt om at oprette en adgangskode til din konto. Derefter kan du også logge ind med din e-mail og adgangskode.',
        'action' => 'Opret en adgangskode',
        'expire' => 'Dette link udløber om :count min.',
    ],
];
