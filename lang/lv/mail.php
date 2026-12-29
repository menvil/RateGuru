<?php

return [
    'greeting' => 'Sveiki, :name!',
    'salutation' => 'Ar cieņu, :app',
    'fallback_greeting' => 'Sveiki!',
    'error_greeting' => 'Kaut kas nogāja greizi.',
    'rights_reserved' => 'Visas tiesības aizsargātas.',
    'action_fallback' => 'Ja poga „:action” nedarbojas, nokopējiet saiti un ielīmējiet to pārlūkprogrammas adreses joslā:',

    'verify' => [
        'subject' => 'Apstipriniet savu e-pasta adresi',
        'line' => 'Lūdzu, apstipriniet savu e-pasta adresi, lai pabeigtu konta iestatīšanu.',
        'action' => 'Apstiprināt e-pasta adresi',
        'expires' => 'Konts, kas netiek apstiprināts :days dienu laikā pēc reģistrācijas, tiek dzēsts.',
        'ignore' => 'Ja kontu neizveidojāt jūs, nekas nav jādara.',
    ],

    'reset' => [
        'subject' => 'Paroles atiestatīšana',
        'line' => 'Mēs saņēmām pieprasījumu atiestatīt jūsu konta paroli.',
        'action' => 'Atiestatīt paroli',
        'expire' => 'Šī paroles atiestatīšanas saite zaudēs derīgumu pēc :count min.',
        'ignore' => 'Ja tas nebijāt jūs, nekas nav jādara.',
    ],

    'contact' => [
        'subject' => 'Jauna ziņa no vietnes: :subject',
        'heading' => 'Jauna ziņa no saziņas formas',
        'name' => 'Vārds',
        'email' => 'E-pasts',
        'message_subject' => 'Temats',
        'body' => 'Ziņa',
    ],

    'challenge_prize' => [
        'subject' => 'Jūsu laimests no :site ir gatavs',
        'line' => 'Lieliski! Jūs izpildījāt izaicinājumu „:challenge”. Lūk, jūsu laimests:',
        'action' => 'Skatīt laimestu',
    ],
    'email_changed' => [
        'subject' => 'Jūsu e-pasta adrese vietnē :site tika mainīta',
        'line' => 'Jūsu :site konta e-pasta adrese tika mainīta uz :email.',
        'not_you' => 'Ja tas nebijāt jūs, piesakieties un nekavējoties nomainiet to atpakaļ. Ja nevarat pieteikties, rakstiet mums: :contact',
        'action' => 'Atvērt profilu',
    ],

    'social' => [
        'account' => ':provider konts: :email',
        'action' => 'Pārskatīt savienotos kontus',
        'connected' => [
            'subject' => ':provider konts ir savienots ar jūsu kontu',
            'line' => 'Ar jūsu :site kontu tika savienots :provider konts. Tagad to var izmantot, lai pieteiktos.',
            'not_you' => 'Ja tas nebijāt jūs, atveriet savu profilu un nekavējoties atvienojiet šo kontu.',
        ],
        'disconnected' => [
            'subject' => ':provider konts ir atvienots no jūsu konta',
            'line' => 'No jūsu :site konta tika atvienots :provider konts. To vairs nevar izmantot, lai pieteiktos.',
            'not_you' => 'Ja tas nebijāt jūs, piesakieties un pārbaudiet savus savienotos kontus un paroli.',
        ],
    ],
    'set_password' => [
        'subject' => 'Paroles iestatīšana',
        'line' => 'Jūs pieprasījāt paroles iestatīšanu savam kontam. Kad parole būs iestatīta, varēsiet pieteikties arī ar e-pastu un paroli.',
        'action' => 'Iestatīt paroli',
        'expire' => 'Šī saite zaudēs derīgumu pēc :count min.',
    ],
];
