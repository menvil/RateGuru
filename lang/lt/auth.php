<?php

return [
    'failed' => 'Neteisingas el. paštas arba slaptažodis.',
    'password' => 'Neteisingas slaptažodis.',
    'throttle' => 'Per daug bandymų. Bandykite dar kartą po :seconds sek.',
    'username_unavailable' => 'Nepavyko sukurti unikalaus naudotojo vardo. Pabandykite kitą vardą.',
    'session_ended' => 'Šios paskyros prisijungimo duomenys pasikeitė, todėl reikia prisijungti iš naujo.',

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
        'javascript_required' => 'Nepavyko įkelti saugumo patikros. Įjunkite „JavaScript“ arba iš naujo įkelkite puslapį, kad užbaigtumėte registraciją.',
        'age_terms' => 'Man yra 18 metų arba daugiau ir aš sutinku su :terms ir :privacy.',
        'age_terms_required' => 'Patvirtinkite, kad jums yra 18 metų arba daugiau ir sutinkate su naudojimo sąlygomis ir privatumo politika.',
        'terms_link' => 'naudojimo sąlygomis',
        'privacy_link' => 'privatumo politika',
    ],

    'divider' => 'arba',

    'email_first' => [

        'continue' => 'Tęsti',

        'change' => 'Keisti',

        'signs_in_with' => 'Su šiuo el. paštu prisijungiama per :provider.',

        'failed' => 'Nepavyko patikrinti šio el. pašto. Bandykite dar kartą.',

        'too_many' => 'Per daug bandymų. Palaukite minutę ir bandykite dar kartą.',

    ],

    'forgot_password' => [
        'title' => 'Slaptažodžio atkūrimas',
        'intro' => 'Įveskite savo el. pašto adresą ir atsiųsime nuorodą naujam slaptažodžiui nustatyti.',
        'action' => 'Atsiųsti nuorodą',
        'not_arrived' => 'Jei laiškas neateina per kelias minutes, patikrinkite šlamšto aplanką.',
        'sent_again' => 'Išsiuntėme laišką dar kartą.',
    ],

    'reset_password' => [
        'action' => 'Atkurti slaptažodį',
    ],

    'confirm_password' => [
        'intro' => 'Įveskite slaptažodį, kad tęstumėte.',
        'action' => 'Patvirtinti',
    ],

    'confirm_identity' => [
        'intro' => 'Jūsų saugumo labui patvirtinkite, kad tai jūs: dar kartą prisijunkite per paskyrą, susietą su jūsų profiliu.',
        'continue_with' => 'Tęsti per :provider',
        'mismatch' => 'Ši :provider paskyra nėra ta, kuri susieta su jūsų profiliu.',
        'no_method' => 'Jūsų paskyra neturi slaptažodžio, o kito veikiančio prisijungimo būdo šiuo metu nėra. Pirmiausia nustatykite slaptažodį – atsiųsime jums nuorodą el. paštu.',
        'confirmed' => 'Patvirtinta. Dabar galite tęsti.',
    ],

    'verify_email' => [
        'intro' => 'Ačiū, kad užsiregistravote! Atidarykite nuorodą iš laiško, kurį jums išsiuntėme, kad patvirtintumėte savo el. pašto adresą. Jei laiško negavote, galime išsiųsti kitą.',
        'link_sent' => 'Nauja patvirtinimo nuoroda išsiųsta jūsų dabartiniu el. pašto adresu.',
        'resend' => 'Siųsti laišką dar kartą',
        'confirmed' => 'Jūsų el. pašto adresas patvirtintas.',
        'link_expired' => 'Šios patvirtinimo nuorodos galiojimas baigėsi. Žemiau paprašykite naujos.',
        'throttled' => 'Naujos nuorodos galėsite paprašyti po :minutes min.',
        'notice_changed_address' => 'Patvirtinkite naują el. pašto adresą :email, kad galėtumėte skelbti įrašus, komentuoti, balsuoti ir sekti kitus. Jei laiškas neatėjo, paprašykite naujos nuorodos.',
    ],

    'social' => [
        'continue_with' => 'Tęsti per :provider',
        'age_terms' => 'Jei tęsite, patvirtinsite, kad jums yra 18 metų arba daugiau ir kad sutinkate su :terms ir :privacy.',
        'unavailable' => 'Prisijungimas per :provider šiuo metu negalimas.',
        'unavailable_notice' => 'Prisijungimas per :provider išjungtas. Jei anksčiau prisijungdavote per :provider, nustatykite savo paskyros slaptažodį — atsiųsime jums nuorodą el. paštu.',
        'unavailable_set_password' => 'Nustatyti slaptažodį',
        'cancelled' => 'Prisijungimas per :provider atšauktas. Bandykite dar kartą.',
        'failed' => 'Nepavyko prisijungti per :provider. Bandykite dar kartą.',
        'expired' => 'Prisijungimas per :provider užtruko per ilgai. Pradėkite iš naujo.',
        'email_missing' => 'Jūsų :provider paskyra nepateikė el. pašto adreso, todėl per ją prisijungti negalima.',
        'email_taken' => 'Šios :provider paskyros el. pašto adresas priklauso kitai :site paskyrai. Prisijunkite prie tos paskyros ir susiekite :provider joje.',
        'link_expired' => 'Paskyros susiejimo sesija baigėsi arba pasikeitė. Pradėkite susieti paskyrą iš naujo.',
        'already_signed_in' => 'Jūs jau prisijungėte. Kad galėtumėte prisijungti ir per :provider, susiekite :provider paskyrą skiltyje „Susietos paskyros“.',
        'already_linked' => 'Ši :provider paskyra jau susieta su kita paskyra.',
        'provider_already_linked' => 'Jūsų paskyra jau susieta su kita :provider paskyra.',
        'pending_link' => 'Šiuo el. pašto adresu jau užregistruota paskyra. Prisijunkite taip, kaip anksčiau — slaptažodžiu arba kita socialinio tinklo paskyra, — ir jūsų :provider paskyra bus susieta automatiškai.',
        'password_removed' => 'Jūsų el. paštas patvirtintas per :provider. Šiam el. pašto adresui anksčiau nustatytas slaptažodis pašalintas — naują galite nustatyti savo profilyje.',
        'address_unconfirmed' => 'Pirmiausia patvirtinkite savo el. pašto adresą, tada susiekite :provider.',
    ],
];
