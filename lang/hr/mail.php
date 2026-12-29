<?php

return [
    'greeting' => 'Pozdrav, :name!',
    'salutation' => 'Lijep pozdrav, :app',
    'fallback_greeting' => 'Pozdrav!',
    'error_greeting' => 'Nešto je pošlo po zlu.',
    'rights_reserved' => 'Sva prava pridržana.',
    'action_fallback' => 'Ako gumb „:action“ ne radi, kopirajte ovu poveznicu i zalijepite je u adresnu traku preglednika:',

    'verify' => [
        'subject' => 'Potvrdite svoju adresu e-pošte',
        'line' => 'Potvrdite svoju adresu e-pošte da biste dovršili izradu računa.',
        'action' => 'Potvrdi adresu e-pošte',
        'expires' => 'Račun koji nije potvrđen u roku od :days dana od registracije briše se.',
        'ignore' => 'Ako niste izradili račun, ne trebate ništa učiniti.',
    ],

    'reset' => [
        'subject' => 'Resetirajte svoju lozinku',
        'line' => 'Primili smo zahtjev za resetiranje lozinke vašeg računa.',
        'action' => 'Resetiraj lozinku',
        'expire' => 'Ova poveznica za resetiranje lozinke istječe za :count min.',
        'ignore' => 'Ako to niste bili vi, ne trebate ništa učiniti.',
    ],

    'contact' => [
        'subject' => 'Nova poruka sa stranice: :subject',
        'heading' => 'Nova poruka s kontaktnog obrasca',
        'name' => 'Ime',
        'email' => 'E-pošta',
        'message_subject' => 'Predmet',
        'body' => 'Poruka',
    ],

    'challenge_prize' => [
        'subject' => 'Vaš poklon s :site je spreman',
        'line' => 'Bravo! Ispunili ste izazov „:challenge“. Evo vašeg poklona:',
        'action' => 'Pogledaj poklon',
    ],
    'email_changed' => [
        'subject' => 'Vaša adresa e-pošte na :site promijenjena je',
        'line' => 'Adresa e-pošte vašeg računa na :site promijenjena je u :email.',
        'not_you' => 'Ako to niste bili vi, prijavite se i odmah vratite prijašnju adresu. Ako se ne možete prijaviti, pišite nam: :contact',
        'action' => 'Otvori profil',
    ],

    'social' => [
        'account' => 'Račun na usluzi :provider: :email',
        'action' => 'Pregledaj povezane račune',
        'connected' => [
            'subject' => ':provider povezan je s vašim računom',
            'line' => 'Račun na usluzi :provider povezan je s vašim :site računom. Sada se njime možete prijaviti.',
            'not_you' => 'Ako to niste bili vi, otvorite svoj profil i odmah odspojite taj račun.',
        ],
        'disconnected' => [
            'subject' => ':provider odspojen je od vašeg računa',
            'line' => 'Račun na usluzi :provider odspojen je od vašeg :site računa. Više se njime ne možete prijaviti.',
            'not_you' => 'Ako to niste bili vi, prijavite se i provjerite povezane račune i svoju lozinku.',
        ],
    ],
    'set_password' => [
        'subject' => 'Postavite svoju lozinku',
        'line' => 'Zatražili ste postavljanje lozinke za svoj račun. Kada je postavite, moći ćete se prijavljivati i pomoću adrese e-pošte i lozinke.',
        'action' => 'Postavi lozinku',
        'expire' => 'Ova poveznica istječe za :count min.',
    ],
];
