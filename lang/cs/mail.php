<?php

return [
    'greeting' => 'Dobrý den, :name!',
    'salutation' => 'S pozdravem :app',
    'fallback_greeting' => 'Dobrý den!',
    'error_greeting' => 'Jejda!',
    'rights_reserved' => 'Všechna práva vyhrazena.',
    'action_fallback' => 'Pokud tlačítko „:action“ nefunguje, zkopírujte tento odkaz do prohlížeče:',

    'verify' => [
        'subject' => 'Potvrďte svou e-mailovou adresu',
        'line' => 'Potvrďte prosím svou e-mailovou adresu a dokončete nastavení účtu.',
        'action' => 'Potvrdit e-mailovou adresu',
        'expires' => 'Účet, který nebude potvrzen do :days dnů od registrace, bude smazán.',
        'ignore' => 'Pokud jste si účet nevytvořili, nemusíte nic dělat.',
    ],

    'reset' => [
        'subject' => 'Obnovení hesla',
        'line' => 'Obdrželi jsme žádost o obnovení hesla k vašemu účtu.',
        'action' => 'Obnovit heslo',
        'expire' => 'Platnost odkazu pro obnovení hesla vyprší za :count minut.',
        'ignore' => 'Pokud jste to nebyli vy, nemusíte nic dělat.',
    ],

    'contact' => [
        'subject' => 'Nová zpráva z kontaktního formuláře: :subject',
        'heading' => 'Nová zpráva z kontaktního formuláře',
        'name' => 'Jméno',
        'email' => 'E-mail',
        'message_subject' => 'Předmět',
        'body' => 'Zpráva',
    ],

    'challenge_prize' => [
        'subject' => 'Vaše výhra z :site je připravena',
        'line' => 'Výborně: splnili jste :challenge. Tady je vaše výhra:',
        'action' => 'Zobrazit výhru',
    ],
    'email_changed' => [
        'subject' => 'Vaše e-mailová adresa na :site byla změněna',
        'line' => 'E-mailová adresa vašeho účtu na :site byla změněna na :email.',
        'not_you' => 'Pokud jste to nebyli vy, přihlaste se a hned ji změňte zpět. Pokud se nemůžete přihlásit, napište nám: :contact',
        'action' => 'Otevřít profil',
    ],

    'social' => [
        'account' => 'Účet :provider: :email',
        'action' => 'Zkontrolovat propojené účty',
        'connected' => [
            'subject' => 'Účet :provider byl propojen s vaším účtem',
            'line' => 'S vaším účtem na :site byl propojen účet :provider. Nyní ho lze použít k přihlášení.',
            'not_you' => 'Pokud jste to nebyli vy, otevřete svůj profil a hned ho odpojte.',
        ],
        'disconnected' => [
            'subject' => 'Účet :provider byl odpojen od vašeho účtu',
            'line' => 'Od vašeho účtu na :site byl odpojen účet :provider. Už ho nelze použít k přihlášení.',
            'not_you' => 'Pokud jste to nebyli vy, přihlaste se a zkontrolujte své propojené účty a heslo.',
        ],
    ],
    'set_password' => [
        'subject' => 'Nastavení hesla',
        'line' => 'Obdrželi jsme vaši žádost o nastavení hesla k účtu. Po jeho nastavení se budete moct přihlašovat i e-mailem a heslem.',
        'action' => 'Nastavit heslo',
        'expire' => 'Platnost tohoto odkazu vyprší za :count min.',
    ],
];
