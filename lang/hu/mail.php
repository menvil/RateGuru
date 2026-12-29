<?php

return [
    'greeting' => 'Üdvözöljük, :name!',
    'salutation' => 'Üdvözlettel: :app',
    'fallback_greeting' => 'Üdvözöljük!',
    'error_greeting' => 'Valami hiba történt.',
    'rights_reserved' => 'Minden jog fenntartva.',
    'action_fallback' => 'Ha nem működik a gomb („:action”), másolja ezt a linket a böngészőjébe:',

    'verify' => [
        'subject' => 'Erősítse meg az e-mail-címét',
        'line' => 'Erősítse meg az e-mail-címét, hogy befejezze a fiókja beállítását.',
        'action' => 'E-mail-cím megerősítése',
        'expires' => 'Azt a fiókot, amelyet a regisztrációtól számított :days napon belül nem erősítenek meg, töröljük.',
        'ignore' => 'Ha nem Ön hozott létre fiókot, nincs teendője.',
    ],

    'reset' => [
        'subject' => 'Jelszó visszaállítása',
        'line' => 'Kérést kaptunk a fiókja jelszavának visszaállítására.',
        'action' => 'Jelszó visszaállítása',
        'expire' => 'Ez a jelszó-visszaállító link :count perc múlva lejár.',
        'ignore' => 'Ha nem Ön volt, nincs teendője.',
    ],

    'contact' => [
        'subject' => 'Új üzenet az oldalról: :subject',
        'heading' => 'Új üzenet a kapcsolatfelvételi űrlapról',
        'name' => 'Név',
        'email' => 'E-mail-cím',
        'message_subject' => 'Tárgy',
        'body' => 'Üzenet',
    ],

    'challenge_prize' => [
        'subject' => 'Elkészült az Ön nyereménye – :site',
        'line' => 'Szép munka! Teljesítette a kihívást: „:challenge”. Itt a nyereménye:',
        'action' => 'Nyeremény megtekintése',
    ],
    'email_changed' => [
        'subject' => 'Megváltozott az e-mail-címe itt: :site',
        'line' => 'A :site-fiókja e-mail-címe erre változott: :email.',
        'not_you' => 'Ha nem Ön volt, jelentkezzen be, és azonnal változtassa vissza. Ha nem tud bejelentkezni, írjon nekünk: :contact',
        'action' => 'Profil megnyitása',
    ],

    'social' => [
        'account' => ':provider-fiók: :email',
        'action' => 'Kapcsolt fiókok áttekintése',
        'connected' => [
            'subject' => ':provider-fiók kapcsolódott a fiókjához',
            'line' => 'Egy :provider-fiókot kapcsoltak a :site-fiókjához. Mostantól bejelentkezésre is használható.',
            'not_you' => 'Ha nem Ön volt, nyissa meg a profilját, és azonnal válassza le ezt a fiókot.',
        ],
        'disconnected' => [
            'subject' => ':provider-fiók leválasztva a fiókjáról',
            'line' => 'Egy :provider-fiókot leválasztottak a :site-fiókjáról. Bejelentkezésre már nem használható.',
            'not_you' => 'Ha nem Ön volt, jelentkezzen be, és ellenőrizze a kapcsolt fiókjait és a jelszavát.',
        ],
    ],
    'set_password' => [
        'subject' => 'Jelszó beállítása',
        'line' => 'Jelszó beállítását kérte a fiókjához. A beállítás után e-mail-címmel és jelszóval is bejelentkezhet.',
        'action' => 'Jelszó beállítása',
        'expire' => 'Ez a link :count perc múlva lejár.',
    ],
];
