<?php

return [
    'failed' => 'Ezek az adatok nem egyeznek a nyilvántartásunkkal.',
    'password' => 'A megadott jelszó helytelen.',
    'throttle' => 'Túl sok bejelentkezési kísérlet. Próbáld újra :seconds másodperc múlva.',
    'username_unavailable' => 'Nem sikerült egyedi felhasználónevet létrehozni. Próbálkozz egy másik névvel.',
    'session_ended' => 'A munkameneted véget ért, mert megváltoztak a fiók bejelentkezési adatai. Jelentkezz be újra.',

    'prompts' => [
        'no_account' => 'Még nincs fiókod?',
        'have_account' => 'Már van fiókod?',
        'remembered_password' => 'Eszedbe jutott a jelszavad?',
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
        'remember' => 'Emlékezz rám',
        'forgot_password' => 'Elfelejtetted a jelszavad?',
    ],

    'register' => [
        'title' => 'Regisztráció',
        'action' => 'Regisztráció',
        'refused' => 'Nem sikerült befejezni a regisztrációdat. Próbáld újra később.',
        'javascript_required' => 'A biztonsági ellenőrzés nem töltődött be. Kapcsold be a JavaScriptet, vagy töltsd újra az oldalt a regisztráció befejezéséhez.',
        'age_terms' => 'Elmúltam 18 éves, és elfogadom a :terms és az :privacy.',
        'age_terms_required' => 'Erősítsd meg, hogy elmúltál 18 éves, és elfogadod a Felhasználási feltételeket és az Adatvédelmi irányelveket.',
        'terms_link' => 'Felhasználási feltételeket',
        'privacy_link' => 'Adatvédelmi irányelveket',
    ],

    'divider' => 'vagy',

    'email_first' => [

        'continue' => 'Tovább',

        'change' => 'Módosítás',

        'signs_in_with' => 'Ez az e-mail-cím :provider fiókkal jelentkezik be.',

        'failed' => 'Nem sikerült ellenőrizni ezt az e-mail-címet. Próbáld újra.',

        'too_many' => 'Túl sok próbálkozás. Várj egy percet, és próbáld újra.',

    ],

    'forgot_password' => [
        'title' => 'Jelszó visszaállítása',
        'intro' => 'Elfelejtetted a jelszavad? Semmi gond. Add meg az e-mail-címed, és küldünk egy jelszó-visszaállító linket, amellyel új jelszót választhatsz.',
        'action' => 'Jelszó-visszaállító link küldése',
    ],

    'reset_password' => [
        'action' => 'Jelszó visszaállítása',
    ],

    'confirm_password' => [
        'intro' => 'Ez az alkalmazás védett területe. A folytatás előtt erősítsd meg a jelszavad.',
        'action' => 'Megerősítés',
    ],

    'confirm_identity' => [
        'intro' => 'A biztonságod érdekében erősítsd meg, hogy te vagy az: jelentkezz be újra egy, a profilodhoz kapcsolt fiókkal.',
        'continue_with' => 'Folytatás ezzel: :provider',
        'mismatch' => 'Ez a(z) :provider fiók nem az, amelyik a profilodhoz van kapcsolva.',
        'no_method' => 'A fiókodnak nincs jelszava, és most nincs működő bejelentkezési módja sem. Először állíts be jelszót – küldünk egy linket e-mailben.',
        'confirmed' => 'Megerősítve. Most már folytathatod.',
    ],

    'verify_email' => [
        'intro' => 'Köszönjük, hogy regisztráltál! Mielőtt belekezdenél, megerősítenéd az e-mail-címed az imént elküldött levélben található linkre kattintva? Ha nem kaptad meg a levelet, szívesen küldünk egy újat.',
        'link_sent' => 'Új megerősítő linket küldtünk a jelenlegi e-mail-címedre.',
        'resend' => 'Megerősítő e-mail újraküldése',
        'confirmed' => 'Az e-mail-címed megerősítve.',
        'link_expired' => 'Ez a megerősítő link lejárt. Alább kérhetsz újat.',
        'throttled' => 'Új linket :minutes perc múlva kérhetsz.',
        'notice_changed_address' => 'Erősítsd meg az új e-mail-címed (:email), hogy posztolhass, hozzászólhass, szavazhass és követhess másokat. Ha nincs linked, kérj újat.',
    ],

    'social' => [
        'continue_with' => 'Folytatás ezzel: :provider',
        'age_terms' => 'A folytatással megerősíted, hogy elmúltál 18 éves, és elfogadod a :terms és az :privacy.',
        'unavailable' => 'A bejelentkezés :provider-fiókkal jelenleg nem érhető el.',
        'unavailable_notice' => 'A bejelentkezés :provider-fiókkal ki van kapcsolva. Ha eddig :provider-fiókkal jelentkeztél be, állíts be jelszót a fiókodhoz – e-mailben küldünk hozzá egy linket.',
        'unavailable_set_password' => 'Jelszó beállítása',
        'cancelled' => 'A bejelentkezés :provider-fiókkal megszakadt. Próbáld újra.',
        'failed' => 'Nem sikerült bejelentkeztetnünk :provider-fiókkal. Próbáld újra.',
        'expired' => 'A bejelentkezés :provider-fiókkal lejárt, mielőtt befejeződött volna. Kezdd újra.',
        'email_missing' => 'A :provider-fiókod nem osztott meg e-mail-címet, ezért nem használható bejelentkezéshez.',
        'email_taken' => 'Ennek a :provider-fióknak az e-mail-címe egy másik :site-fiókhoz tartozik. Jelentkezz be abba a fiókba, és ott kapcsold össze a :provider-fiókot.',
        'link_expired' => 'A fiók-összekapcsolási munkamenet lejárt vagy megváltozott. Kezdd újra a fiók összekapcsolását.',
        'already_signed_in' => 'Már be vagy jelentkezve. Ha :provider-fiókkal is be szeretnél jelentkezni, kapcsold össze a „Kapcsolt fiókok” részben.',
        'already_linked' => 'Ez a :provider-fiók már egy másik fiókhoz van kapcsolva.',
        'provider_already_linked' => 'A fiókod már egy másik :provider-fiókhoz van kapcsolva.',
        'pending_link' => 'Ehhez az e-mail-címhez már tartozik fiók. Jelentkezz be úgy, mint korábban – a jelszavaddal vagy egy másik közösségi fiókkal –, és a :provider-fiókod automatikusan összekapcsolódik vele.',
        'password_removed' => 'Az e-mail-címed a :provider-fiókodon keresztül meg van erősítve. Az ehhez az e-mail-címhez korábban beállított jelszót eltávolítottuk – a profilodban újat állíthatsz be.',
        'address_unconfirmed' => 'Először erősítsd meg az e-mail-címedet, utána kapcsolhatod össze a(z) :provider fiókot.',
    ],
];
