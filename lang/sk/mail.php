<?php

return [
    'greeting' => 'Dobrý deň, :name!',
    'salutation' => 'S pozdravom :app',
    'fallback_greeting' => 'Dobrý deň!',
    'error_greeting' => 'Niečo sa pokazilo.',
    'rights_reserved' => 'Všetky práva vyhradené.',
    'action_fallback' => 'Ak tlačidlo „:action“ nefunguje, skopírujte tento odkaz do prehliadača:',

    'verify' => [
        'subject' => 'Potvrďte svoju e-mailovú adresu',
        'line' => 'Potvrďte svoju e-mailovú adresu a dokončite nastavenie účtu.',
        'action' => 'Potvrdiť e-mailovú adresu',
        'expires' => 'Účet, ktorý nebude potvrdený do :days dní od registrácie, bude odstránený.',
        'ignore' => 'Ak ste si účet nevytvorili, nemusíte nič robiť.',
    ],

    'reset' => [
        'subject' => 'Obnovenie hesla',
        'line' => 'Dostali sme žiadosť o obnovenie hesla k vášmu účtu.',
        'action' => 'Obnoviť heslo',
        'expire' => 'Platnosť tohto odkazu na obnovenie hesla vyprší o :count min.',
        'ignore' => 'Ak ste to neboli vy, nemusíte nič robiť.',
    ],

    'contact' => [
        'subject' => 'Nová správa z webu: :subject',
        'heading' => 'Nová správa z kontaktného formulára',
        'name' => 'Meno',
        'email' => 'E-mail',
        'message_subject' => 'Predmet',
        'body' => 'Správa',
    ],

    'challenge_prize' => [
        'subject' => 'Vaša výhra z :site je pripravená',
        'line' => 'Výborne! Splnili ste výzvu „:challenge“. Tu je vaša výhra:',
        'action' => 'Zobraziť výhru',
    ],
    'email_changed' => [
        'subject' => 'Vaša e-mailová adresa na :site bola zmenená',
        'line' => 'E-mailová adresa vášho účtu na :site bola zmenená na :email.',
        'not_you' => 'Ak ste to neboli vy, prihláste sa a hneď ju zmeňte späť. Ak sa nemôžete prihlásiť, napíšte nám: :contact',
        'action' => 'Otvoriť profil',
    ],

    'social' => [
        'account' => 'Účet :provider: :email',
        'action' => 'Skontrolovať prepojené účty',
        'connected' => [
            'subject' => 'Účet :provider bol prepojený s vaším účtom',
            'line' => 'Účet :provider bol prepojený s vaším účtom na :site. Odteraz ho môžete použiť na prihlásenie.',
            'not_you' => 'Ak ste to neboli vy, otvorte svoj profil a hneď tento účet odpojte.',
        ],
        'disconnected' => [
            'subject' => 'Účet :provider bol odpojený od vášho účtu',
            'line' => 'Účet :provider bol odpojený od vášho účtu na :site. Odteraz ho už nemožno použiť na prihlásenie.',
            'not_you' => 'Ak ste to neboli vy, prihláste sa a skontrolujte svoje prepojené účty a heslo.',
        ],
    ],
    'set_password' => [
        'subject' => 'Nastavenie hesla',
        'line' => 'Požiadali ste o nastavenie hesla k svojmu účtu. Po jeho nastavení sa budete môcť prihlasovať aj e-mailom a heslom.',
        'action' => 'Nastaviť heslo',
        'expire' => 'Platnosť tohto odkazu vyprší o :count min.',
    ],
];
