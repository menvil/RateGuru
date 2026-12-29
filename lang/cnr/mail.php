<?php

return [
    'greeting' => 'Zdravo, :name!',
    'salutation' => 'Pozdrav, :app',
    'fallback_greeting' => 'Zdravo!',
    'error_greeting' => 'Nešto je pošlo po zlu.',
    'rights_reserved' => 'Sva prava zadržana.',
    'action_fallback' => 'Ako dugme „:action“ ne radi, kopirajte ovaj link i nalijepite ga u adresnu traku pregledača:',

    'verify' => [
        'subject' => 'Potvrdite svoju e-mail adresu',
        'line' => 'Potvrdite svoju e-mail adresu da završite podešavanje naloga.',
        'action' => 'Potvrdi e-mail adresu',
        'expires' => 'Nalog koji nije potvrđen u roku od :days dana od registracije briše se.',
        'ignore' => 'Ako nijeste napravili nalog, ne morate ništa da radite.',
    ],

    'reset' => [
        'subject' => 'Resetujte svoju lozinku',
        'line' => 'Primili smo zahtjev za resetovanje lozinke vašeg naloga.',
        'action' => 'Resetuj lozinku',
        'expire' => 'Ovaj link za resetovanje lozinke ističe za :count min.',
        'ignore' => 'Ako to nijeste bili vi, ne morate ništa da radite.',
    ],

    'contact' => [
        'subject' => 'Nova poruka sa sajta: :subject',
        'heading' => 'Nova poruka preko kontakt forme',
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
        'line' => 'E-mail adresa vašeg naloga na :site promijenjena je u :email.',
        'not_you' => 'Ako to nijeste bili vi, prijavite se i odmah vratite prethodnu adresu. Ako ne možete da se prijavite, pišite nam: :contact',
        'action' => 'Otvori profil',
    ],

    'social' => [
        'account' => ':provider nalog: :email',
        'action' => 'Pregledaj povezane naloge',
        'connected' => [
            'subject' => ':provider je povezan s vašim nalogom',
            'line' => ':provider nalog je povezan s vašim :site nalogom. Od sada se može koristiti za prijavu.',
            'not_you' => 'Ako to nijeste bili vi, otvorite svoj profil i odmah isključite taj nalog.',
        ],
        'disconnected' => [
            'subject' => ':provider više nije povezan s vašim nalogom',
            'line' => ':provider nalog više nije povezan s vašim :site nalogom i ne može se koristiti za prijavu.',
            'not_you' => 'Ako to nijeste bili vi, prijavite se i provjerite svoje povezane naloge i lozinku.',
        ],
    ],
    'set_password' => [
        'subject' => 'Postavite svoju lozinku',
        'line' => 'Zatražili ste postavljanje lozinke za svoj nalog. Kada je postavite, moći ćete da se prijavljujete i pomoću e-maila i lozinke.',
        'action' => 'Postavi lozinku',
        'expire' => 'Ovaj link ističe za :count min.',
    ],
];
