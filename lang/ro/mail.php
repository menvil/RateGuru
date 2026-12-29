<?php

return [
    'greeting' => 'Bună ziua, :name!',
    'salutation' => 'Cu stimă, :app',
    'fallback_greeting' => 'Bună ziua!',
    'error_greeting' => 'Ceva nu a mers bine.',
    'rights_reserved' => 'Toate drepturile rezervate.',
    'action_fallback' => 'Dacă butonul „:action” nu funcționează, copiați acest link în browser:',

    'verify' => [
        'subject' => 'Confirmați adresa de e-mail',
        'line' => 'Confirmați adresa de e-mail pentru a finaliza configurarea contului.',
        'action' => 'Confirmați adresa de e-mail',
        'expires' => 'Zile pentru confirmarea contului după înregistrare: :days. Un cont neconfirmat în acest termen este șters.',
        'ignore' => 'Dacă nu ați creat un cont, nu trebuie să faceți nimic.',
    ],

    'reset' => [
        'subject' => 'Resetarea parolei',
        'line' => 'Am primit o cerere de resetare a parolei contului dumneavoastră.',
        'action' => 'Resetați parola',
        'expire' => 'Acest link de resetare a parolei este valabil :count min.',
        'ignore' => 'Dacă nu ați fost dumneavoastră, nu trebuie să faceți nimic.',
    ],

    'contact' => [
        'subject' => 'Mesaj nou de pe site: :subject',
        'heading' => 'Mesaj nou din formularul de contact',
        'name' => 'Nume',
        'email' => 'E-mail',
        'message_subject' => 'Subiect',
        'body' => 'Mesaj',
    ],

    'challenge_prize' => [
        'subject' => 'Premiul dumneavoastră de la :site este gata',
        'line' => 'Bravo! Ați îndeplinit provocarea „:challenge”. Iată premiul dumneavoastră:',
        'action' => 'Vedeți premiul',
    ],
    'email_changed' => [
        'subject' => 'Adresa dumneavoastră de e-mail pe :site a fost schimbată',
        'line' => 'Adresa de e-mail a contului dumneavoastră :site a fost schimbată în :email.',
        'not_you' => 'Dacă nu ați fost dumneavoastră, autentificați-vă și restabiliți imediat adresa anterioară. Dacă nu vă puteți autentifica, scrieți-ne: :contact',
        'action' => 'Deschideți profilul',
    ],

    'social' => [
        'account' => 'Cont :provider: :email',
        'action' => 'Verificați conturile conectate',
        'connected' => [
            'subject' => ':provider a fost conectat la contul dumneavoastră',
            'line' => 'Un cont :provider a fost conectat la contul dumneavoastră :site. Acum poate fi folosit pentru autentificare.',
            'not_you' => 'Dacă nu ați fost dumneavoastră, deschideți profilul și deconectați imediat acel cont.',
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
        'action' => 'Setați o parolă',
        'expire' => 'Acest link este valabil :count min.',
    ],
];
