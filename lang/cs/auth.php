<?php

return [
    'failed' => 'Nesprávný e-mail nebo heslo.',
    'password' => 'Nesprávné heslo.',
    'throttle' => 'Příliš mnoho pokusů. Zkuste to prosím znovu za :seconds s.',
    'username_unavailable' => 'Nepodařilo se vytvořit jedinečné uživatelské jméno. Zkuste prosím jiné jméno.',
    'session_ended' => 'Byli jste odhlášeni, protože se změnily přihlašovací údaje tohoto účtu. Přihlaste se prosím znovu.',

    'prompts' => [
        'no_account' => 'Nemáte účet?',
        'have_account' => 'Už máte účet?',
        'remembered_password' => 'Vzpomněli jste si na heslo?',
    ],

    'fields' => [
        'name' => 'Jméno',
        'username' => 'Uživatelské jméno',
        'email' => 'E-mail',
        'password' => 'Heslo',
        'password_confirmation' => 'Potvrzení hesla',
    ],

    'login' => [
        'title' => 'Přihlášení',
        'action' => 'Přihlásit se',
        'remember' => 'Zapamatovat si mě',
        'forgot_password' => 'Zapomenuté heslo?',
    ],

    'register' => [
        'title' => 'Registrace',
        'action' => 'Zaregistrovat se',
        'refused' => 'Registraci se nepodařilo dokončit. Zkuste to prosím později.',
        'javascript_required' => 'Bezpečnostní kontrola se nenačetla. Zapněte JavaScript nebo znovu načtěte stránku a dokončete registraci.',
        'age_terms' => 'Je mi 18 nebo více let a přijímám :terms a :privacy.',
        'age_terms_required' => 'Potvrďte, že je vám 18 nebo více let a že přijímáte Podmínky používání a Zásady ochrany osobních údajů.',
        'terms_link' => 'Podmínky používání',
        'privacy_link' => 'Zásady ochrany osobních údajů',
    ],

    'divider' => 'nebo',

    'email_first' => [

        'continue' => 'Pokračovat',

        'change' => 'Změnit',

        'signs_in_with' => 'S tímto e-mailem se přihlašujete přes :provider.',

        'failed' => 'Tento e-mail se nepodařilo ověřit. Zkuste to znovu.',

        'too_many' => 'Příliš mnoho pokusů. Počkejte minutu a zkuste to znovu.',

    ],

    'forgot_password' => [
        'title' => 'Obnovení hesla',
        'intro' => 'Zadejte svou e-mailovou adresu a pošleme vám odkaz pro nastavení nového hesla.',
        'action' => 'Poslat mi odkaz e-mailem',
        'not_arrived' => 'Pokud e-mail nepřijde do několika minut, podívejte se do složky Spam.',
        'sent_again' => 'E-mail jsme poslali znovu.',
    ],

    'reset_password' => [
        'action' => 'Obnovit heslo',
    ],

    'confirm_password' => [
        'intro' => 'Pro pokračování potvrďte své heslo.',
        'action' => 'Potvrdit',
    ],

    'confirm_identity' => [
        'intro' => 'Kvůli vaší bezpečnosti potvrďte, že jste to vy: přihlaste se znovu účtem propojeným s vaším profilem.',
        'continue_with' => 'Pokračovat přes :provider',
        'mismatch' => 'Tento účet :provider není ten, který je propojený s vaším profilem.',
        'no_method' => 'Váš účet nemá heslo ani jiný způsob přihlášení, který by teď fungoval. Nejdřív si nastavte heslo – pošleme vám odkaz e-mailem.',
        'confirmed' => 'Potvrzeno. Teď můžete pokračovat.',
    ],

    'verify_email' => [
        'intro' => 'Děkujeme za registraci! Otevřete odkaz, který jsme vám poslali e-mailem, a potvrďte tím svou adresu. Pokud e-mail nedorazil, můžeme poslat další.',
        'link_sent' => 'Na vaši aktuální e-mailovou adresu jsme poslali nový potvrzovací odkaz.',
        'resend' => 'Poslat e-mail znovu',
        'confirmed' => 'Vaše e-mailová adresa je potvrzená.',
        'link_expired' => 'Platnost tohoto potvrzovacího odkazu vypršela. Níže si vyžádejte nový.',
        'throttled' => 'Nový odkaz si můžete vyžádat za :minutes min.',
        'notice_changed_address' => 'Potvrďte svou novou e-mailovou adresu :email, abyste mohli přidávat příspěvky, komentovat, hlasovat a sledovat ostatní. Pokud odkaz nemáte, vyžádejte si nový.',
    ],

    'social' => [
        'continue_with' => 'Pokračovat přes :provider',
        'age_terms' => 'Pokračováním potvrzujete, že je vám 18 nebo více let a že přijímáte :terms a :privacy.',
        'unavailable' => 'Přihlášení přes :provider je momentálně nedostupné.',
        'unavailable_notice' => 'Přihlášení přes :provider je vypnuté. Pokud jste se přihlašovali přes :provider, nastavte si pro svůj účet heslo – pošleme vám odkaz e-mailem.',
        'unavailable_set_password' => 'Nastavit heslo',
        'cancelled' => 'Přihlášení přes :provider bylo zrušeno. Zkuste to prosím znovu.',
        'failed' => 'Přihlášení přes :provider se nezdařilo. Zkuste to prosím znovu.',
        'expired' => 'Přihlášení přes :provider trvalo příliš dlouho. Začněte prosím znovu.',
        'email_missing' => 'Váš účet :provider nesdílí e-mailovou adresu, takže ho nelze použít k přihlášení.',
        'email_taken' => 'E-mailová adresa tohoto účtu :provider patří jinému účtu na :site. Přihlaste se k němu a propojte :provider tam.',
        'link_expired' => 'Propojování účtu vypršelo nebo se změnilo. Začněte prosím znovu.',
        'already_signed_in' => 'Už jste přihlášeni. Pokud se chcete přihlašovat také přes :provider, propojte ho v sekci Propojené účty.',
        'already_linked' => 'Tento účet :provider je už propojený s jiným účtem.',
        'provider_already_linked' => 'Váš účet je už propojený s jiným účtem :provider.',
        'pending_link' => 'K této e-mailové adrese už existuje účet. Přihlaste se stejně jako dříve – heslem nebo jiným účtem sociální sítě – a váš účet :provider se propojí automaticky.',
        'password_removed' => 'Váš e-mail je potvrzený přes :provider. Heslo, které bylo pro tuto e-mailovou adresu nastavené, bylo odstraněno – nové si můžete nastavit ve svém profilu.',
        'address_unconfirmed' => 'Nejdřív potvrďte svou e-mailovou adresu a pak propojte :provider.',
    ],
];
