<?php

return [
    'failed' => 'Az e-mail-cím vagy a jelszó helytelen.',
    'password' => 'A jelszó helytelen.',
    'throttle' => 'Túl sok próbálkozás. Próbálja újra :seconds másodperc múlva.',
    'username_unavailable' => 'Nem sikerült egyedi felhasználónevet létrehozni. Próbálkozzon egy másik névvel.',
    'session_ended' => 'Kijelentkeztettük, mert megváltoztak a fiók bejelentkezési adatai. Jelentkezzen be újra.',

    'prompts' => [
        'no_account' => 'Még nincs fiókja?',
        'have_account' => 'Már van fiókja?',
        'remembered_password' => 'Eszébe jutott a jelszava?',
    ],

    'fields' => [
        'name' => 'Név',
        'username' => 'Felhasználónév',
        'email' => 'E-mail-cím',
        'password' => 'Jelszó',
        'password_confirmation' => 'Jelszó megerősítése',
    ],

    'login' => [
        'title' => 'Bejelentkezés',
        'action' => 'Bejelentkezés',
        'remember' => 'Maradjak bejelentkezve',
        'forgot_password' => 'Elfelejtette a jelszavát?',
    ],

    'register' => [
        'title' => 'Regisztráció',
        'action' => 'Regisztráció',
        'refused' => 'Nem sikerült befejezni a regisztrációt. Próbálja újra később.',
        'javascript_required' => 'A biztonsági ellenőrzés nem töltődött be. Kapcsolja be a JavaScriptet, vagy töltse újra az oldalt a regisztráció befejezéséhez.',
        'age_terms' => 'Elmúltam 18 éves, és elfogadom a :terms és az :privacy.',
        'age_terms_required' => 'Erősítse meg, hogy elmúlt 18 éves, és elfogadja a Felhasználási feltételeket és az Adatvédelmi irányelveket.',
        'terms_link' => 'Felhasználási feltételeket',
        'privacy_link' => 'Adatvédelmi irányelveket',
    ],

    'divider' => 'vagy',

    'email_first' => [

        'continue' => 'Folytatás',

        'change' => 'Módosítás',

        'signs_in_with' => 'Ezzel az e-mail-címmel :provider-fiókkal lehet bejelentkezni.',

        'failed' => 'Nem sikerült ellenőrizni ezt az e-mail-címet. Próbálja újra.',

        'too_many' => 'Túl sok próbálkozás. Várjon egy percet, és próbálja újra.',

    ],

    'forgot_password' => [
        'title' => 'Jelszó visszaállítása',
        'intro' => 'Adja meg az e-mail-címét, és küldünk egy linket, amellyel új jelszót választhat.',
        'action' => 'Link küldése e-mailben',
        'not_arrived' => 'Ha az e-mail néhány percen belül nem érkezik meg, nézze meg a levélszemét mappát.',
        'sent_again' => 'Újraküldtük az e-mailt.',
    ],

    'reset_password' => [
        'action' => 'Jelszó visszaállítása',
    ],

    'confirm_password' => [
        'intro' => 'A folytatáshoz erősítse meg a jelszavát.',
        'action' => 'Megerősítés',
    ],

    'confirm_identity' => [
        'intro' => 'A biztonsága érdekében erősítse meg, hogy Ön az: jelentkezzen be újra egy, a profiljához kapcsolt fiókkal.',
        'continue_with' => 'Folytatás :provider-fiókkal',
        'mismatch' => 'A profiljához egy másik :provider-fiók van kapcsolva.',
        'no_method' => 'A fiókjának nincs jelszava, és most más működő bejelentkezési módja sincs. Először állítson be jelszót – küldünk egy linket e-mailben.',
        'confirmed' => 'Megerősítve. Most már folytathatja.',
    ],

    'verify_email' => [
        'intro' => 'Köszönjük, hogy regisztrált! Az e-mail-címe megerősítéséhez nyissa meg a linket, amelyet erre a címre küldtünk. Ha az e-mail nem érkezett meg, küldhetünk egy másikat.',
        'link_sent' => 'Új megerősítő linket küldtünk a jelenlegi e-mail-címére.',
        'resend' => 'E-mail újraküldése',
        'confirmed' => 'Az e-mail-címe megerősítve.',
        'link_expired' => 'Ez a megerősítő link lejárt. Alább kérhet újat.',
        'throttled' => 'Új linket :minutes perc múlva kérhet.',
        'notice_changed_address' => 'Erősítse meg az új e-mail-címét (:email), hogy bejegyzéseket tehessen közzé, hozzászólhasson, szavazhasson és követhessen másokat. Ha nem érkezett meg az e-mail, kérjen új linket.',
    ],

    'social' => [
        'continue_with' => 'Folytatás :provider-fiókkal',
        'age_terms' => 'A folytatással megerősíti, hogy elmúlt 18 éves, és elfogadja a :terms és az :privacy.',
        'unavailable' => 'A bejelentkezés :provider-fiókkal jelenleg nem érhető el.',
        'unavailable_notice' => 'A bejelentkezés :provider-fiókkal ki van kapcsolva. Ha eddig :provider-fiókkal jelentkezett be, állítson be jelszót a fiókjához – e-mailben küldünk hozzá egy linket.',
        'unavailable_set_password' => 'Jelszó beállítása',
        'cancelled' => 'A bejelentkezés :provider-fiókkal megszakadt. Próbálja újra.',
        'failed' => 'Nem sikerült a bejelentkezés :provider-fiókkal. Próbálja újra.',
        'expired' => 'A bejelentkezés :provider-fiókkal túl sokáig tartott. Kezdje újra.',
        'email_missing' => 'A :provider-fiókja nem osztott meg e-mail-címet, ezért nem használható bejelentkezéshez.',
        'email_taken' => 'Ennek a :provider-fióknak az e-mail-címe egy másik :site-fiókhoz tartozik. Jelentkezzen be abba a fiókba, és ott kapcsolja össze a :provider-fiókot.',
        'link_expired' => 'A fiók-összekapcsolási munkamenet lejárt vagy megváltozott. Kezdje újra a fiók összekapcsolását.',
        'already_signed_in' => 'Már be van jelentkezve. Ha :provider-fiókkal is szeretne bejelentkezni, kapcsolja össze a „Kapcsolt fiókok” részben.',
        'already_linked' => 'Ez a :provider-fiók már egy másik fiókhoz van kapcsolva.',
        'provider_already_linked' => 'A fiókja már egy másik :provider-fiókhoz van kapcsolva.',
        'pending_link' => 'Ehhez az e-mail-címhez már tartozik fiók. Jelentkezzen be úgy, mint korábban – a jelszavával vagy egy másik közösségi fiókkal –, és a :provider-fiókja automatikusan összekapcsolódik vele.',
        'password_removed' => 'Az e-mail-címe a :provider-fiókján keresztül meg van erősítve. Az ehhez a címhez korábban beállított jelszót eltávolítottuk – a profiljában újat állíthat be.',
        'address_unconfirmed' => 'Először erősítse meg az e-mail-címét, utána kapcsolja össze a :provider-fiókot.',
    ],
];
