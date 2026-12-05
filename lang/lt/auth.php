<?php

return [
    'failed' => 'Šie prisijungimo duomenys neatitinka mūsų turimų duomenų.',
    'password' => 'Nurodytas slaptažodis neteisingas.',
    'throttle' => 'Per daug bandymų prisijungti. Bandykite dar kartą po :seconds sek.',
    'username_unavailable' => 'Nepavyko sukurti unikalaus naudotojo vardo. Pabandykite kitą vardą.',
    'session_ended' => 'Jūsų sesija baigėsi, nes pasikeitė šios paskyros prisijungimo duomenys. Prisijunkite iš naujo.',

    'prompts' => [
        'no_account' => 'Neturite paskyros?',
        'have_account' => 'Jau turite paskyrą?',
        'remembered_password' => 'Prisiminėte slaptažodį?',
    ],

    'fields' => [
        'name' => 'Vardas',
        'username' => 'Naudotojo vardas',
        'email' => 'El. paštas',
        'password' => 'Slaptažodis',
        'password_confirmation' => 'Pakartokite slaptažodį',
    ],

    'login' => [
        'title' => 'Prisijungimas',
        'action' => 'Prisijungti',
        'remember' => 'Prisiminti mane',
        'forgot_password' => 'Pamiršote slaptažodį?',
    ],

    'register' => [
        'title' => 'Registracija',
        'action' => 'Registruotis',
        'refused' => 'Nepavyko užbaigti registracijos. Bandykite dar kartą vėliau.',
        'javascript_required' => 'Saugumo patikra neįsikėlė. Įjunkite „JavaScript“ arba iš naujo įkelkite puslapį, kad užbaigtumėte registraciją.',
        'age_terms' => 'Man yra 18 metų arba daugiau, ir aš sutinku su :terms ir :privacy.',
        'age_terms_required' => 'Patvirtinkite, kad jums yra 18 metų arba daugiau ir sutinkate su naudojimo sąlygomis ir privatumo politika.',
        'terms_link' => 'naudojimo sąlygomis',
        'privacy_link' => 'privatumo politika',
    ],

    'divider' => 'arba',

    'email_first' => [

        'continue' => 'Tęsti',

        'change' => 'Keisti',

        'signs_in_with' => 'Šis el. paštas jungiasi per :provider.',

        'failed' => 'Nepavyko patikrinti šio el. pašto. Bandykite dar kartą.',

        'too_many' => 'Per daug bandymų. Palaukite minutę ir bandykite dar kartą.',

    ],

    'forgot_password' => [
        'title' => 'Slaptažodžio atkūrimas',
        'intro' => 'Pamiršote slaptažodį? Nieko tokio. Nurodykite savo el. pašto adresą ir atsiųsime slaptažodžio atkūrimo nuorodą, kuria galėsite pasirinkti naują slaptažodį.',
        'action' => 'Siųsti slaptažodžio atkūrimo nuorodą',
    ],

    'reset_password' => [
        'action' => 'Atkurti slaptažodį',
    ],

    'confirm_password' => [
        'intro' => 'Tai saugi programos sritis. Prieš tęsdami patvirtinkite savo slaptažodį.',
        'action' => 'Patvirtinti',
    ],

    'confirm_identity' => [
        'intro' => 'Jūsų saugumui patvirtinkite, kad tai jūs: dar kartą prisijunkite paskyra, susieta su jūsų profiliu.',
        'continue_with' => 'Tęsti su :provider',
        'mismatch' => 'Ši :provider paskyra nėra ta, kuri susieta su jūsų profiliu.',
        'no_method' => 'Jūsų paskyra neturi slaptažodžio ir šiuo metu veikiančio prisijungimo būdo. Pirmiausia nustatykite slaptažodį — atsiųsime jums nuorodą el. paštu.',
        'confirmed' => 'Patvirtinta. Dabar galite tęsti.',
    ],

    'verify_email' => [
        'intro' => 'Ačiū, kad užsiregistravote! Prieš pradėdami patvirtinkite savo el. pašto adresą paspausdami nuorodą, kurią ką tik išsiuntėme jums el. paštu. Jei laiško negavote, mielai atsiųsime kitą.',
        'link_sent' => 'Nauja patvirtinimo nuoroda išsiųsta jūsų dabartiniu el. pašto adresu.',
        'resend' => 'Siųsti patvirtinimo laišką dar kartą',
        'confirmed' => 'Jūsų el. pašto adresas patvirtintas.',
        'link_expired' => 'Šios patvirtinimo nuorodos galiojimas baigėsi. Žemiau paprašykite naujos.',
        'throttled' => 'Naujos nuorodos galėsite paprašyti po :minutes min.',
        'notice_changed_address' => 'Patvirtinkite naują el. pašto adresą :email, kad galėtumėte skelbti įrašus, komentuoti, balsuoti ir sekti kitus. Jei neturite nuorodos, paprašykite naujos.',
    ],

    'social' => [
        'continue_with' => 'Tęsti su :provider',
        'age_terms' => 'Tęsdami patvirtinate, kad jums yra 18 metų arba daugiau ir sutinkate su :terms ir :privacy.',
        'unavailable' => 'Prisijungimas per :provider šiuo metu negalimas.',
        'unavailable_notice' => 'Prisijungimas per :provider išjungtas. Jei anksčiau jungdavotės per :provider, nustatykite savo paskyros slaptažodį — atsiųsime jums nuorodą el. paštu.',
        'unavailable_set_password' => 'Nustatyti slaptažodį',
        'cancelled' => 'Prisijungimas per :provider atšauktas. Bandykite dar kartą.',
        'failed' => 'Nepavyko jūsų prijungti per :provider. Bandykite dar kartą.',
        'expired' => 'Prisijungimo per :provider laikas baigėsi anksčiau, nei jis buvo užbaigtas. Pradėkite iš naujo.',
        'email_missing' => 'Jūsų :provider paskyra nepateikė el. pašto adreso, todėl jos negalima naudoti prisijungimui.',
        'email_taken' => 'Šios :provider paskyros el. pašto adresas priklauso kitai :site paskyrai. Prisijunkite prie tos paskyros ir susiekite :provider joje.',
        'link_expired' => 'Paskyros susiejimo sesija baigėsi arba pasikeitė. Pradėkite susieti paskyrą iš naujo.',
        'already_signed_in' => 'Jūs jau esate prisijungę. Kad galėtumėte prisijungti ir per :provider, susiekite jį skiltyje „Susietos paskyros“.',
        'already_linked' => 'Ši :provider paskyra jau susieta su kita paskyra.',
        'provider_already_linked' => 'Jūsų paskyra jau susieta su kita :provider paskyra.',
        'pending_link' => 'Šiuo el. pašto adresu jau užregistruota paskyra. Prisijunkite taip, kaip anksčiau — slaptažodžiu arba kita socialinio tinklo paskyra, — ir jūsų :provider paskyra bus susieta automatiškai.',
        'password_removed' => 'Jūsų el. paštas patvirtintas per :provider. Šiam el. pašto adresui anksčiau nustatytas slaptažodis pašalintas — naują galite nustatyti savo profilyje.',
        'address_unconfirmed' => 'Pirmiausia patvirtinkite savo el. pašto adresą, tada susiekite :provider.',
    ],
];
