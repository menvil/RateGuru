<?php

return [
    'greeting' => 'Cześć, :name!',
    'salutation' => 'Pozdrawiamy, :app',
    'fallback_greeting' => 'Cześć!',
    'error_greeting' => 'Coś poszło nie tak.',
    'rights_reserved' => 'Wszelkie prawa zastrzeżone.',
    'action_fallback' => 'Jeśli przycisk „:action” nie działa, skopiuj ten link do przeglądarki:',

    'verify' => [
        'subject' => 'Potwierdź swój adres e-mail',
        'line' => 'Potwierdź swój adres e-mail, aby dokończyć konfigurację konta.',
        'action' => 'Potwierdź adres e-mail',
        'expires' => 'Konto niepotwierdzone w ciągu :days dni od rejestracji zostaje usunięte.',
        'ignore' => 'Jeśli to nie Ty zakładasz konto, nie musisz nic robić.',
    ],

    'reset' => [
        'subject' => 'Zresetuj hasło',
        'line' => 'Otrzymaliśmy prośbę o zresetowanie hasła do Twojego konta.',
        'action' => 'Zresetuj hasło',
        'expire' => 'Ten link do resetowania hasła wygaśnie za :count min.',
        'ignore' => 'Jeśli to nie Ty, nie musisz nic robić.',
    ],

    'contact' => [
        'subject' => 'Nowa wiadomość ze strony: :subject',
        'heading' => 'Nowa wiadomość z formularza kontaktowego',
        'name' => 'Imię',
        'email' => 'E-mail',
        'message_subject' => 'Temat',
        'body' => 'Wiadomość',
    ],

    'challenge_prize' => [
        'subject' => 'Twoja wygrana z :site jest gotowa',
        'line' => 'Brawo! Wyzwanie ukończone: :challenge. Oto Twoja wygrana:',
        'action' => 'Zobacz wygraną',
    ],
    'email_changed' => [
        'subject' => 'Twój adres e-mail w :site został zmieniony',
        'line' => 'Adres e-mail Twojego konta w :site został zmieniony na :email.',
        'not_you' => 'Jeśli to nie Ty, zaloguj się i od razu go przywróć. Jeśli nie możesz się zalogować, napisz do nas: :contact',
        'action' => 'Otwórz swój profil',
    ],

    'social' => [
        'account' => 'Konto :provider: :email',
        'action' => 'Sprawdź połączone konta',
        'connected' => [
            'subject' => 'Z Twoim kontem połączono :provider',
            'line' => 'Z Twoim kontem :site połączono konto :provider. Można go teraz używać do logowania.',
            'not_you' => 'Jeśli to nie Ty, otwórz swój profil i od razu odłącz to konto.',
        ],
        'disconnected' => [
            'subject' => 'Od Twojego konta odłączono :provider',
            'line' => 'Od Twojego konta :site odłączono konto :provider. Nie można go już używać do logowania.',
            'not_you' => 'Jeśli to nie Ty, zaloguj się i sprawdź połączone konta oraz swoje hasło.',
        ],
    ],
    'set_password' => [
        'subject' => 'Ustaw hasło',
        'line' => 'Otrzymaliśmy Twoją prośbę o ustawienie hasła do konta. Po jego ustawieniu możesz logować się także za pomocą adresu e-mail i hasła.',
        'action' => 'Ustaw hasło',
        'expire' => 'Ten link wygaśnie za :count min.',
    ],
];
