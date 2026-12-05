<?php

return [
    'failed' => 'Tieto prihlasovacie údaje sa nezhodujú s našimi záznamami.',
    'password' => 'Zadané heslo je nesprávne.',
    'throttle' => 'Príliš veľa pokusov o prihlásenie. Skús to znova o :seconds s.',
    'username_unavailable' => 'Nepodarilo sa vytvoriť jedinečné používateľské meno. Skús iné meno.',
    'session_ended' => 'Tvoja relácia sa skončila, pretože sa zmenili prihlasovacie údaje tohto účtu. Prihlás sa znova.',

    'prompts' => [
        'no_account' => 'Nemáš účet?',
        'have_account' => 'Už máš účet?',
        'remembered_password' => 'Už si heslo pamätáš?',
    ],

    'fields' => [
        'name' => 'Meno',
        'username' => 'Používateľské meno',
        'email' => 'E-mail',
        'password' => 'Heslo',
        'password_confirmation' => 'Potvrdenie hesla',
    ],

    'login' => [
        'title' => 'Prihlásenie',
        'action' => 'Prihlásiť sa',
        'remember' => 'Zapamätať si ma',
        'forgot_password' => 'Zabudnuté heslo?',
    ],

    'register' => [
        'title' => 'Registrácia',
        'action' => 'Zaregistrovať sa',
        'refused' => 'Registráciu sa nepodarilo dokončiť. Skús to znova neskôr.',
        'javascript_required' => 'Bezpečnostná kontrola sa nenačítala. Zapni JavaScript alebo znova načítaj stránku a dokonči registráciu.',
        'age_terms' => 'Mám 18 alebo viac rokov a prijímam :terms a :privacy.',
        'age_terms_required' => 'Potvrďte, že máte 18 alebo viac rokov a prijímate Podmienky používania a Zásady ochrany súkromia.',
        'terms_link' => 'Podmienky používania',
        'privacy_link' => 'Zásady ochrany súkromia',
    ],

    'divider' => 'alebo',

    'email_first' => [

        'continue' => 'Pokračovať',

        'change' => 'Zmeniť',

        'signs_in_with' => 'Tento e-mail sa prihlasuje cez :provider.',

        'failed' => 'Tento e-mail sa nepodarilo overiť. Skús to znova.',

        'too_many' => 'Príliš veľa pokusov. Počkaj minútu a skús to znova.',

    ],

    'forgot_password' => [
        'title' => 'Obnovenie hesla',
        'intro' => 'Zabudnuté heslo? Žiadny problém. Zadaj svoju e-mailovú adresu a pošleme ti odkaz na obnovenie hesla, pomocou ktorého si nastavíš nové.',
        'action' => 'Poslať odkaz na obnovenie hesla',
    ],

    'reset_password' => [
        'action' => 'Obnoviť heslo',
    ],

    'confirm_password' => [
        'intro' => 'Toto je zabezpečená časť aplikácie. Pred pokračovaním potvrď svoje heslo.',
        'action' => 'Potvrdiť',
    ],

    'confirm_identity' => [
        'intro' => 'Kvôli tvojej bezpečnosti potvrď, že si to ty: prihlás sa znova účtom prepojeným s tvojím profilom.',
        'continue_with' => 'Pokračovať cez :provider',
        'mismatch' => 'Tento účet :provider nie je ten, ktorý je prepojený s tvojím profilom.',
        'no_method' => 'Tvoj účet nemá heslo ani prihlásenie, ktoré by teraz fungovalo. Najprv si nastav heslo — pošleme ti odkaz e-mailom.',
        'confirmed' => 'Potvrdené. Teraz môžeš pokračovať.',
    ],

    'verify_email' => [
        'intro' => 'Vďaka za registráciu! Skôr než začneš, over svoju e-mailovú adresu kliknutím na odkaz, ktorý sme ti práve poslali. Ak ti e-mail neprišiel, radi ti pošleme ďalší.',
        'link_sent' => 'Na tvoju aktuálnu e-mailovú adresu sme poslali nový potvrdzovací odkaz.',
        'resend' => 'Znova poslať overovací e-mail',
        'confirmed' => 'Tvoja e-mailová adresa je potvrdená.',
        'link_expired' => 'Platnosť tohto potvrdzovacieho odkazu vypršala. Nižšie si vyžiadaj nový.',
        'throttled' => 'Nový odkaz si môžeš vyžiadať o :minutes min.',
        'notice_changed_address' => 'Potvrď svoju novú e-mailovú adresu :email, aby si mohol pridávať príspevky, komentovať, hlasovať a sledovať ostatných. Ak odkaz nemáš, vyžiadaj si nový.',
    ],

    'social' => [
        'continue_with' => 'Pokračovať cez :provider',
        'age_terms' => 'Pokračovaním potvrdzujete, že máte 18 alebo viac rokov a prijímate :terms a :privacy.',
        'unavailable' => 'Prihlásenie cez :provider je momentálne nedostupné.',
        'unavailable_notice' => 'Prihlásenie cez :provider je vypnuté. Ak sa prihlasuješ cez :provider, nastav si pre svoj účet heslo — pošleme ti odkaz e-mailom.',
        'unavailable_set_password' => 'Nastaviť heslo',
        'cancelled' => 'Prihlásenie cez :provider bolo zrušené. Skús to znova.',
        'failed' => 'Nepodarilo sa ťa prihlásiť cez :provider. Skús to znova.',
        'expired' => 'Platnosť prihlásenia cez :provider vypršala skôr, než sa dokončilo. Začni znova.',
        'email_missing' => 'Tvoj účet :provider nesprístupnil e-mailovú adresu, preto ho nemožno použiť na prihlásenie.',
        'email_taken' => 'E-mailová adresa tohto účtu :provider patrí inému účtu :site. Prihlás sa do toho účtu a prepoj :provider tam.',
        'link_expired' => 'Relácia prepojenia účtu vypršala alebo sa zmenila. Začni prepájať účet znova.',
        'already_signed_in' => 'Už si prihlásený. Ak sa chceš prihlasovať aj cez :provider, prepoj ho v sekcii Prepojené účty.',
        'already_linked' => 'Tento účet :provider je už prepojený s iným účtom.',
        'provider_already_linked' => 'Tvoj účet je už prepojený s iným účtom :provider.',
        'pending_link' => 'K tejto e-mailovej adrese už existuje účet. Prihlás sa tak ako predtým — heslom alebo iným sociálnym účtom — a tvoj účet :provider sa prepojí automaticky.',
        'password_removed' => 'Tvoj e-mail je potvrdený cez :provider. Heslo, ktoré bolo nastavené pre túto e-mailovú adresu, bolo odstránené — nové si môžeš nastaviť vo svojom profile.',
        'address_unconfirmed' => 'Najprv over svoju e-mailovú adresu a potom prepoj :provider.',
    ],
];
