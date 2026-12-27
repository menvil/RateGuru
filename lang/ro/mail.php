<?php

return [
    'greeting' => 'Bună ziua, :name!',
    'salutation' => 'Cu stimă, :app',
    'fallback_greeting' => 'Bună ziua!',
    'error_greeting' => 'Hopa!',
    'rights_reserved' => 'Toate drepturile rezervate.',
    'action_fallback' => 'Dacă butonul „:action” nu funcționează, copiați acest link în browser:',

    'verify' => [
        'subject' => 'Confirmați adresa de e-mail',
        'line' => 'Confirmați adresa de e-mail pentru a finaliza configurarea contului.',
        'action' => 'Confirmă adresa de e-mail',
        'expires' => 'Un cont neconfirmat în :days zile de la înregistrare este șters.',
        'ignore' => 'Dacă nu ați creat un cont, nu trebuie să faceți nimic.',
    ],

    'reset' => [
        'subject' => 'Resetarea parolei',
        'line' => 'Am primit o cerere de resetare a parolei contului dumneavoastră.',
        'action' => 'Resetează parola',
        'expire' => 'Acest link de resetare a parolei va expira în :count de minute.',
        'ignore' => 'Dacă nu ați fost dumneavoastră, nu trebuie să faceți nimic.',
    ],

    'contact' => [
        'subject' => 'Mesaj nou de contact: :subject',
        'heading' => 'Mesaj nou de contact',
        'name' => 'Nume',
        'email' => 'E-mail',
        'message_subject' => 'Subiect',
        'body' => 'Mesaj',
    ],

    'challenge_prize' => [
        'subject' => 'Premiul dumneavoastră de la :site este gata',
        'line' => 'Bravo: ați îndeplinit :challenge. Iată premiul:',
        'action' => 'Vezi premiul',
    ],
    'email_changed' => [
        'subject' => 'Adresa dumneavoastră de e-mail pe :site a fost schimbată',
        'line' => 'Adresa de e-mail a contului dumneavoastră :site a fost schimbată în :email.',
        'not_you' => 'Dacă nu ați fost dumneavoastră, autentificați-vă și schimbați-o înapoi imediat. Dacă nu vă puteți autentifica, scrieți-ne: :contact',
        'action' => 'Deschide profilul',
    ],

    'social' => [
        'account' => 'Cont :provider: :email',
        'action' => 'Verifică conturile conectate',
        'connected' => [
            'subject' => ':provider a fost conectat la contul dumneavoastră',
            'line' => 'Un cont :provider a fost conectat la contul dumneavoastră :site. Acum poate fi folosit pentru autentificare.',
            'not_you' => 'Dacă nu ați fost dumneavoastră, deschideți profilul și deconectați-l imediat.',
        ],
        'disconnected' => [
            'subject' => ':provider a fost deconectat de la contul dumneavoastră',
            'line' => 'Un cont :provider a fost deconectat de la contul dumneavoastră :site. Nu mai poate fi folosit pentru autentificare.',
            'not_you' => 'Dacă nu ați fost dumneavoastră, autentificați-vă și verificați conturile conectate și parola.',
        ],
    ],
    'set_password' => [
        'subject' => 'Setarea parolei',
        'line' => 'Ați cerut să setați o parolă pentru contul dumneavoastră. După ce o setați, vă veți putea autentifica și cu adresa de e-mail și parola.',
        'action' => 'Setează o parolă',
        'expire' => 'Acest link va expira în :count min.',
    ],
];
