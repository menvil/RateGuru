<?php

return [
    'failed' => 'Nieprawidłowy e-mail lub hasło.',
    'password' => 'Nieprawidłowe hasło.',
    'throttle' => 'Zbyt wiele prób. Spróbuj ponownie za :seconds s.',
    'username_unavailable' => 'Nie udało się utworzyć unikalnej nazwy użytkownika. Spróbuj użyć innej nazwy.',
    'session_ended' => 'Wylogowano Cię, ponieważ zmieniły się dane logowania do tego konta. Zaloguj się ponownie.',

    'prompts' => [
        'no_account' => 'Nie masz konta?',
        'have_account' => 'Masz już konto?',
        'remembered_password' => 'Pamiętasz hasło?',
    ],

    'fields' => [
        'name' => 'Imię',
        'username' => 'Nazwa użytkownika',
        'email' => 'E-mail',
        'password' => 'Hasło',
        'password_confirmation' => 'Potwierdź hasło',
    ],

    'login' => [
        'title' => 'Zaloguj się',
        'action' => 'Zaloguj się',
        'remember' => 'Zapamiętaj mnie',
        'forgot_password' => 'Nie pamiętasz hasła?',
    ],

    'register' => [
        'title' => 'Zarejestruj się',
        'action' => 'Zarejestruj się',
        'refused' => 'Nie udało się dokończyć rejestracji. Spróbuj ponownie później.',
        'javascript_required' => 'Nie udało się wczytać kontroli bezpieczeństwa. Włącz JavaScript lub odśwież stronę, aby dokończyć rejestrację.',
        'age_terms' => 'Mam co najmniej 18 lat i akceptuję :terms oraz :privacy.',
        'age_terms_required' => 'Potwierdź, że masz co najmniej 18 lat i akceptujesz Warunki korzystania oraz Politykę prywatności.',
        'terms_link' => 'Warunki korzystania',
        'privacy_link' => 'Politykę prywatności',
    ],

    'divider' => 'lub',

    'email_first' => [

        'continue' => 'Kontynuuj',

        'change' => 'Zmień',

        'signs_in_with' => 'Z tym adresem e-mail logujesz się przez :provider.',

        'failed' => 'Nie udało się sprawdzić tego e-maila. Spróbuj ponownie.',

        'too_many' => 'Zbyt wiele prób. Odczekaj minutę i spróbuj ponownie.',

    ],

    'forgot_password' => [
        'title' => 'Resetowanie hasła',
        'intro' => 'Podaj swój adres e-mail, a wyślemy Ci link do ustawienia nowego hasła.',
        'action' => 'Wyślij mi link',
        'not_arrived' => 'Jeśli e-mail nie dotrze w ciągu kilku minut, sprawdź folder ze spamem.',
        'sent_again' => 'Wysłaliśmy e-mail ponownie.',
    ],

    'reset_password' => [
        'action' => 'Zresetuj hasło',
    ],

    'confirm_password' => [
        'intro' => 'Potwierdź swoje hasło, aby kontynuować.',
        'action' => 'Potwierdź',
    ],

    'confirm_identity' => [
        'intro' => 'Dla Twojego bezpieczeństwa potwierdź, że to Ty: zaloguj się ponownie kontem połączonym z Twoim profilem.',
        'continue_with' => 'Kontynuuj przez :provider',
        'mismatch' => 'To konto :provider nie jest kontem połączonym z Twoim profilem.',
        'no_method' => 'Twoje konto nie ma hasła ani innego działającego teraz sposobu logowania. Najpierw ustaw hasło — wyślemy Ci link e-mailem.',
        'confirmed' => 'Potwierdzono. Możesz teraz kontynuować.',
    ],

    'verify_email' => [
        'intro' => 'Dziękujemy za rejestrację! Otwórz link, który wysłaliśmy na Twój adres e-mail, aby go potwierdzić. Jeśli wiadomość nie dotarła, możemy wysłać kolejną.',
        'link_sent' => 'Nowy link potwierdzający został wysłany na Twój aktualny adres e-mail.',
        'resend' => 'Wyślij e-mail ponownie',
        'confirmed' => 'Twój adres e-mail został potwierdzony.',
        'link_expired' => 'Ten link potwierdzający wygasł. Poproś poniżej o nowy.',
        'throttled' => 'O nowy link możesz poprosić za :minutes min.',
        'notice_changed_address' => 'Potwierdź swój nowy adres e-mail, :email, aby publikować, komentować, głosować i obserwować innych. Jeśli wiadomość nie dotarła, poproś o nowy link.',
    ],

    'social' => [
        'continue_with' => 'Kontynuuj przez :provider',
        'age_terms' => 'Kontynuując, potwierdzasz, że masz co najmniej 18 lat i akceptujesz :terms oraz :privacy.',
        'unavailable' => 'Logowanie przez :provider jest obecnie niedostępne.',
        'unavailable_notice' => 'Logowanie przez :provider jest wyłączone. Jeśli Twoje konto korzystało z logowania przez :provider, ustaw do niego hasło — wyślemy Ci link e-mailem.',
        'unavailable_set_password' => 'Ustaw hasło',
        'cancelled' => 'Logowanie przez :provider zostało anulowane. Spróbuj ponownie.',
        'failed' => 'Nie udało się zalogować przez :provider. Spróbuj ponownie.',
        'expired' => 'Logowanie przez :provider trwało zbyt długo. Zacznij od nowa.',
        'email_missing' => 'Twoje konto :provider nie udostępniło adresu e-mail, więc nie można go użyć do logowania.',
        'email_taken' => 'Adres e-mail tego konta :provider należy do innego konta :site. Zaloguj się na tamto konto, aby połączyć z nim :provider.',
        'link_expired' => 'Sesja łączenia konta wygasła lub uległa zmianie. Rozpocznij łączenie konta od nowa.',
        'already_signed_in' => 'Masz już aktywną sesję. Aby logować się także przez :provider, połącz to konto w sekcji „Połączone konta”.',
        'already_linked' => 'To konto :provider jest już połączone z innym kontem.',
        'provider_already_linked' => 'Twoje konto jest już połączone z innym kontem :provider.',
        'pending_link' => 'Do tego adresu e-mail jest już przypisane konto. Zaloguj się tak jak wcześniej — hasłem lub innym kontem społecznościowym — a Twoje konto :provider zostanie połączone automatycznie.',
        'password_removed' => 'Twój adres e-mail został potwierdzony przez :provider. Hasło ustawione wcześniej dla tego adresu e-mail zostało usunięte — możesz ustawić nowe w swoim profilu.',
        'address_unconfirmed' => 'Najpierw potwierdź swój adres e-mail, a potem połącz :provider.',
    ],
];
