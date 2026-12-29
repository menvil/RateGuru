<?php

return [
    'greeting' => 'Zdravo, :name!',
    'salutation' => 'Srdačan pozdrav, :app',
    'fallback_greeting' => 'Zdravo!',
    'error_greeting' => 'Nešto je pošlo po zlu.',
    'rights_reserved' => 'Sva prava zadržana.',
    'action_fallback' => 'Ako dugme „:action“ ne radi, kopirajte ovaj link i zalijepite ga u adresnu traku preglednika:',

    'verify' => [
        'subject' => 'Potvrdite svoju e-mail adresu',
        'line' => 'Potvrdite svoju e-mail adresu da završite postavljanje računa.',
        'action' => 'Potvrdi e-mail adresu',
        'expires' => 'Račun koji nije potvrđen u roku od :days dana od registracije se briše.',
        'ignore' => 'Ako niste napravili račun, ne morate ništa uraditi.',
    ],

    'reset' => [
        'subject' => 'Resetujte svoju lozinku',
        'line' => 'Primili smo zahtjev za resetovanje lozinke vašeg računa.',
        'action' => 'Resetuj lozinku',
        'expire' => 'Ovaj link za resetovanje lozinke ističe za :count min.',
        'ignore' => 'Ako to niste bili vi, ne morate ništa uraditi.',
    ],

    'contact' => [
        'subject' => 'Nova poruka sa stranice: :subject',
        'heading' => 'Nova poruka s kontakt-forme',
        'name' => 'Ime',
        'email' => 'E-mail',
        'message_subject' => 'Tema',
        'body' => 'Poruka',
    ],

    'challenge_prize' => [
        'subject' => 'Vaš poklon sa :site je spreman',
        'line' => 'Odlično! Ispunili ste izazov „:challenge“. Evo vašeg poklona:',
        'action' => 'Pogledaj poklon',
    ],
    'email_changed' => [
        'subject' => 'Vaša e-mail adresa na :site je promijenjena',
        'line' => 'E-mail adresa vašeg računa na :site promijenjena je u :email.',
        'not_you' => 'Ako to niste bili vi, prijavite se i odmah je vratite. Ako se ne možete prijaviti, pišite nam: :contact',
        'action' => 'Otvori profil',
    ],

    'social' => [
        'account' => ':provider račun: :email',
        'action' => 'Pregledaj povezane račune',
        'connected' => [
            'subject' => ':provider je povezan s vašim računom',
            'line' => ':provider račun je povezan s vašim :site računom. Od sada se njime možete prijaviti.',
            'not_you' => 'Ako to niste bili vi, otvorite svoj profil i odmah odspojite taj račun.',
        ],
        'disconnected' => [
            'subject' => ':provider je odspojen od vašeg računa',
            'line' => ':provider račun je odspojen od vašeg :site računa. Njime se više ne možete prijaviti.',
            'not_you' => 'Ako to niste bili vi, prijavite se i provjerite svoje povezane račune i lozinku.',
        ],
    ],
    'set_password' => [
        'subject' => 'Postavite svoju lozinku',
        'line' => 'Zatražili ste postavljanje lozinke za svoj račun. Kada je postavite, moći ćete se prijaviti i pomoću e-mail adrese i lozinke.',
        'action' => 'Postavi lozinku',
        'expire' => 'Ovaj link ističe za :count min.',
    ],
];
