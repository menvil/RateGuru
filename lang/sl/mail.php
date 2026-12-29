<?php

return [
    'greeting' => 'Pozdravljeni, :name!',
    'salutation' => 'Lep pozdrav, :app',
    'fallback_greeting' => 'Pozdravljeni!',
    'error_greeting' => 'Nekaj je šlo narobe.',
    'rights_reserved' => 'Vse pravice pridržane.',
    'action_fallback' => 'Če gumb „:action“ ne deluje, kopirajte to povezavo in jo prilepite v naslovno vrstico brskalnika:',

    'verify' => [
        'subject' => 'Potrdite svoj e-poštni naslov',
        'line' => 'Potrdite svoj e-poštni naslov, da dokončate nastavitev računa.',
        'action' => 'Potrdi e-poštni naslov',
        'expires' => 'Račun, ki ni potrjen v :days dneh po registraciji, se izbriše.',
        'ignore' => 'Če računa niste ustvarili, vam ni treba storiti ničesar.',
    ],

    'reset' => [
        'subject' => 'Ponastavitev gesla',
        'line' => 'Prejeli smo zahtevo za ponastavitev gesla vašega računa.',
        'action' => 'Ponastavi geslo',
        'expire' => 'Ta povezava za ponastavitev gesla poteče čez :count min.',
        'ignore' => 'Če to niste bili vi, vam ni treba storiti ničesar.',
    ],

    'contact' => [
        'subject' => 'Novo sporočilo s spletnega mesta: :subject',
        'heading' => 'Novo sporočilo s kontaktnega obrazca',
        'name' => 'Ime',
        'email' => 'E-pošta',
        'message_subject' => 'Zadeva',
        'body' => 'Sporočilo',
    ],

    'challenge_prize' => [
        'subject' => 'Vaš dobitek s :site je pripravljen',
        'line' => 'Odlično! Opravili ste izziv „:challenge“. Tukaj je vaš dobitek:',
        'action' => 'Prikaži dobitek',
    ],
    'email_changed' => [
        'subject' => 'Vaš e-poštni naslov na :site je bil spremenjen',
        'line' => 'E-poštni naslov vašega računa na :site je bil spremenjen v :email.',
        'not_you' => 'Če to niste bili vi, se prijavite in ga takoj spremenite nazaj. Če se ne morete prijaviti, nam pišite: :contact',
        'action' => 'Odpri profil',
    ],

    'social' => [
        'account' => 'Račun :provider: :email',
        'action' => 'Preglej povezane račune',
        'connected' => [
            'subject' => 'Storitev :provider je bila povezana z vašim računom',
            'line' => 'Račun :provider je bil povezan z vašim računom na :site. Zdaj ga lahko uporabljate za prijavo.',
            'not_you' => 'Če to niste bili vi, odprite svoj profil in povezavo takoj prekinite.',
        ],
        'disconnected' => [
            'subject' => 'Povezava vašega računa s storitvijo :provider je bila prekinjena',
            'line' => 'Račun :provider ni več povezan z vašim računom na :site in ga ni več mogoče uporabiti za prijavo.',
            'not_you' => 'Če to niste bili vi, se prijavite ter preverite povezane račune in svoje geslo.',
        ],
    ],
    'set_password' => [
        'subject' => 'Nastavitev gesla',
        'line' => 'Zahtevali ste nastavitev gesla za svoj račun. Ko ga nastavite, se lahko prijavljate tudi z e-poštnim naslovom in geslom.',
        'action' => 'Nastavi geslo',
        'expire' => 'Ta povezava poteče čez :count min.',
    ],
];
