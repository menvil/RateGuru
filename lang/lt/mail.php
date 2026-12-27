<?php

return [
    'greeting' => 'Sveiki, :name!',
    'salutation' => 'Pagarbiai, :app',
    'fallback_greeting' => 'Sveiki!',
    'error_greeting' => 'Oi!',
    'rights_reserved' => 'Visos teisės saugomos.',
    'action_fallback' => 'Jei mygtukas „:action“ neveikia, nukopijuokite šią nuorodą į naršyklę:',

    'verify' => [
        'subject' => 'Patvirtinkite savo el. pašto adresą',
        'line' => 'Patvirtinkite savo el. pašto adresą, kad užbaigtumėte paskyros kūrimą.',
        'action' => 'Patvirtinti el. pašto adresą',
        'expires' => 'Paskyra, nepatvirtinta per :days dienas nuo registracijos, ištrinama.',
        'ignore' => 'Jei paskyros nekūrėte, nieko daryti nereikia.',
    ],

    'reset' => [
        'subject' => 'Slaptažodžio atkūrimas',
        'line' => 'Gavome prašymą atkurti jūsų paskyros slaptažodį.',
        'action' => 'Atkurti slaptažodį',
        'expire' => 'Ši slaptažodžio atkūrimo nuoroda nustos galioti po :count min.',
        'ignore' => 'Jei tai buvote ne jūs, nieko daryti nereikia.',
    ],

    'contact' => [
        'subject' => 'Nauja žinutė per kontaktų formą: :subject',
        'heading' => 'Nauja žinutė per kontaktų formą',
        'name' => 'Vardas',
        'email' => 'El. paštas',
        'message_subject' => 'Tema',
        'body' => 'Žinutė',
    ],

    'challenge_prize' => [
        'subject' => 'Jūsų laimėjimas iš :site paruoštas',
        'line' => 'Puiku: įvykdėte :challenge. Štai jūsų laimėjimas:',
        'action' => 'Peržiūrėti laimėjimą',
    ],
    'email_changed' => [
        'subject' => 'Jūsų el. pašto adresas svetainėje :site pakeistas',
        'line' => 'Jūsų :site paskyros el. pašto adresas pakeistas į :email.',
        'not_you' => 'Jei tai buvote ne jūs, prisijunkite ir nedelsdami jį pakeiskite atgal. Jei negalite prisijungti, parašykite mums: :contact',
        'action' => 'Atidaryti profilį',
    ],

    'social' => [
        'account' => ':provider paskyra: :email',
        'action' => 'Peržiūrėti susietas paskyras',
        'connected' => [
            'subject' => ':provider paskyra susieta su jūsų paskyra',
            'line' => 'Prie jūsų :site paskyros susieta :provider paskyra. Dabar ją galima naudoti prisijungimui.',
            'not_you' => 'Jei tai buvote ne jūs, atidarykite savo profilį ir nedelsdami ją atsiekite.',
        ],
        'disconnected' => [
            'subject' => ':provider paskyra atsieta nuo jūsų paskyros',
            'line' => ':provider paskyra atsieta nuo jūsų :site paskyros. Jos nebegalima naudoti prisijungimui.',
            'not_you' => 'Jei tai buvote ne jūs, prisijunkite ir patikrinkite savo susietas paskyras bei slaptažodį.',
        ],
    ],
    'set_password' => [
        'subject' => 'Slaptažodžio nustatymas',
        'line' => 'Pateikėte prašymą nustatyti savo paskyros slaptažodį. Kai jį nustatysite, galėsite prisijungti ir el. pašto adresu bei slaptažodžiu.',
        'action' => 'Nustatyti slaptažodį',
        'expire' => 'Ši nuoroda nustos galioti po :count min.',
    ],
];
