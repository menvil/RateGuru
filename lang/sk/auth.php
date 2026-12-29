<?php

return [
    'failed' => 'Nesprávny e-mail alebo heslo.',
    'password' => 'Nesprávne heslo.',
    'throttle' => 'Príliš veľa pokusov. Skúste to znova o :seconds s.',
    'username_unavailable' => 'Nepodarilo sa vytvoriť jedinečné používateľské meno. Skúste iné meno.',
    'session_ended' => 'Odhlásili sme vás, pretože sa zmenili prihlasovacie údaje tohto účtu. Prihláste sa znova.',

    'prompts' => [
        'no_account' => 'Nemáte účet?',
        'have_account' => 'Už máte účet?',
        'remembered_password' => 'Spomenuli ste si na heslo?',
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
        'refused' => 'Registráciu sa nepodarilo dokončiť. Skúste to znova neskôr.',
        'javascript_required' => 'Bezpečnostná kontrola sa nenačítala. Zapnite JavaScript alebo znova načítajte stránku a dokončite registráciu.',
        'age_terms' => 'Mám 18 alebo viac rokov a prijímam :terms a :privacy.',
        'age_terms_required' => 'Potvrďte, že máte 18 alebo viac rokov a prijímate Podmienky používania a Zásady ochrany osobných údajov.',
        'terms_link' => 'Podmienky používania',
        'privacy_link' => 'Zásady ochrany osobných údajov',
    ],

    'divider' => 'alebo',

    'email_first' => [

        'continue' => 'Pokračovať',

        'change' => 'Zmeniť',

        'signs_in_with' => 'S týmto e-mailom sa prihlasujete cez :provider.',

        'failed' => 'Tento e-mail sa nepodarilo overiť. Skúste to znova.',

        'too_many' => 'Príliš veľa pokusov. Počkajte minútu a skúste to znova.',

    ],

    'forgot_password' => [
        'title' => 'Obnovenie hesla',
        'intro' => 'Zadajte svoju e-mailovú adresu a pošleme vám odkaz na nastavenie nového hesla.',
        'action' => 'Poslať mi odkaz e-mailom',
        'not_arrived' => 'Ak e-mail nepríde do niekoľkých minút, pozrite si priečinok Spam.',
        'sent_again' => 'E-mail sme poslali znova.',
    ],

    'reset_password' => [
        'action' => 'Obnoviť heslo',
    ],

    'confirm_password' => [
        'intro' => 'Ak chcete pokračovať, potvrďte svoje heslo.',
        'action' => 'Potvrdiť',
    ],

    'confirm_identity' => [
        'intro' => 'Kvôli vašej bezpečnosti potvrďte, že ste to vy: prihláste sa znova účtom prepojeným s vaším profilom.',
        'continue_with' => 'Pokračovať cez :provider',
        'mismatch' => 'Tento účet :provider nie je ten, ktorý je prepojený s vaším profilom.',
        'no_method' => 'Váš účet nemá heslo ani iný spôsob prihlásenia, ktorý by teraz fungoval. Najprv si nastavte heslo – pošleme vám odkaz e-mailom.',
        'confirmed' => 'Potvrdené. Teraz môžete pokračovať.',
    ],

    'verify_email' => [
        'intro' => 'Ďakujeme za registráciu! Otvorte odkaz, ktorý sme vám poslali e-mailom, a potvrďte tým svoju adresu. Ak e-mail neprišiel, môžeme poslať ďalší.',
        'link_sent' => 'Na vašu aktuálnu e-mailovú adresu sme poslali nový potvrdzovací odkaz.',
        'resend' => 'Poslať e-mail znova',
        'confirmed' => 'Vaša e-mailová adresa je potvrdená.',
        'link_expired' => 'Platnosť tohto potvrdzovacieho odkazu vypršala. Nižšie si vyžiadajte nový.',
        'throttled' => 'Nový odkaz si môžete vyžiadať o :minutes min.',
        'notice_changed_address' => 'Potvrďte svoju novú e-mailovú adresu :email, aby ste mohli pridávať príspevky, komentovať, hlasovať a sledovať ostatných. Ak e-mail neprišiel, vyžiadajte si nový odkaz.',
    ],

    'social' => [
        'continue_with' => 'Pokračovať cez :provider',
        'age_terms' => 'Pokračovaním potvrdzujete, že máte 18 alebo viac rokov a prijímate :terms a :privacy.',
        'unavailable' => 'Prihlásenie cez :provider je momentálne nedostupné.',
        'unavailable_notice' => 'Prihlásenie cez :provider je vypnuté. Ak ste sa prihlasovali cez :provider, nastavte si pre svoj účet heslo – pošleme vám odkaz e-mailom.',
        'unavailable_set_password' => 'Nastaviť heslo',
        'cancelled' => 'Prihlásenie cez :provider bolo zrušené. Skúste to znova.',
        'failed' => 'Nepodarilo sa vás prihlásiť cez :provider. Skúste to znova.',
        'expired' => 'Prihlásenie cez :provider trvalo príliš dlho. Začnite znova.',
        'email_missing' => 'Váš účet :provider nesprístupnil e-mailovú adresu, preto ho nemožno použiť na prihlásenie.',
        'email_taken' => 'E-mailová adresa tohto účtu :provider patrí inému účtu na :site. Prihláste sa doň a prepojte :provider tam.',
        'link_expired' => 'Relácia prepájania účtu vypršala alebo sa zmenila. Začnite prepájať účet znova.',
        'already_signed_in' => 'Už ste prihlásení. Ak sa chcete prihlasovať aj cez :provider, prepojte ho v sekcii Prepojené účty.',
        'already_linked' => 'Tento účet :provider je už prepojený s iným účtom.',
        'provider_already_linked' => 'Váš účet je už prepojený s iným účtom :provider.',
        'pending_link' => 'K tejto e-mailovej adrese už existuje účet. Prihláste sa tak ako predtým – heslom alebo iným sociálnym účtom – a váš účet :provider sa prepojí automaticky.',
        'password_removed' => 'Váš e-mail je potvrdený cez :provider. Heslo, ktoré bolo nastavené pre túto e-mailovú adresu, bolo odstránené – nové si môžete nastaviť vo svojom profile.',
        'address_unconfirmed' => 'Najprv potvrďte svoju e-mailovú adresu a potom prepojte :provider.',
    ],
];
