<?php

return [
    'greeting' => 'Tere, :name!',
    'salutation' => 'Parimate soovidega, :app',
    'fallback_greeting' => 'Tere!',
    'error_greeting' => 'Midagi läks valesti.',
    'rights_reserved' => 'Kõik õigused kaitstud.',
    'action_fallback' => 'Kui nupp „:action“ ei tööta, kopeerige see link oma brauserisse:',

    'verify' => [
        'subject' => 'Kinnitage oma e-posti aadress',
        'line' => 'Konto seadistamise lõpetamiseks kinnitage oma e-posti aadress.',
        'action' => 'Kinnita e-posti aadress',
        'expires' => 'Konto, mida ei kinnitata :days päeva jooksul pärast registreerumist, kustutatakse.',
        'ignore' => 'Kui te kontot ei loonud, ei pea te midagi tegema.',
    ],

    'reset' => [
        'subject' => 'Lähtestage oma parool',
        'line' => 'Saime taotluse teie konto parooli lähtestamiseks.',
        'action' => 'Lähtesta parool',
        'expire' => 'See parooli lähtestamise link aegub :count minuti pärast.',
        'ignore' => 'Kui see polnud teie, ei pea te midagi tegema.',
    ],

    'contact' => [
        'subject' => 'Uus sõnum saidilt: :subject',
        'heading' => 'Uus sõnum kontaktivormilt',
        'name' => 'Nimi',
        'email' => 'E-post',
        'message_subject' => 'Teema',
        'body' => 'Sõnum',
    ],

    'challenge_prize' => [
        'subject' => 'Teie preemia saidilt :site on valmis',
        'line' => 'Suurepärane! Läbisite väljakutse „:challenge“. Siin on teie preemia:',
        'action' => 'Vaata preemiat',
    ],
    'email_changed' => [
        'subject' => 'Teie e-posti aadress saidil :site muudeti',
        'line' => 'Teie :site konto e-posti aadress muudeti aadressiks :email.',
        'not_you' => 'Kui see polnud teie, logige sisse ja muutke see kohe tagasi. Kui te ei saa sisse logida, kirjutage meile: :contact',
        'action' => 'Ava profiil',
    ],

    'social' => [
        'account' => ':provider konto: :email',
        'action' => 'Vaata ühendatud kontosid',
        'connected' => [
            'subject' => ':provider ühendati teie kontoga',
            'line' => 'Teie :site kontoga ühendati :provider konto. Nüüd saab sellega sisse logida.',
            'not_you' => 'Kui see polnud teie, avage kohe oma profiil ja katkestage ühendus selle kontoga.',
        ],
        'disconnected' => [
            'subject' => ':provider ühendus teie kontoga katkestati',
            'line' => 'Teie :site konto ja :provider konto ühendus katkestati. Sellega ei saa enam sisse logida.',
            'not_you' => 'Kui see polnud teie, logige sisse ning kontrollige oma ühendatud kontosid ja parooli.',
        ],
    ],
    'set_password' => [
        'subject' => 'Määrake oma parool',
        'line' => 'Soovisite määrata oma kontole parooli. Pärast seda saate sisse logida ka oma e-posti aadressi ja parooliga.',
        'action' => 'Määra parool',
        'expire' => 'See link aegub :count minuti pärast.',
    ],
];
