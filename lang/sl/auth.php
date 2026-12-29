<?php

return [
    'failed' => 'Napačen e-poštni naslov ali geslo.',
    'password' => 'Napačno geslo.',
    'throttle' => 'Preveč poskusov. Poskusite znova čez :seconds s.',
    'username_unavailable' => 'Edinstvenega uporabniškega imena ni bilo mogoče ustvariti. Poskusite z drugim imenom.',
    'session_ended' => 'Odjavili smo vas, ker so se podatki za prijavo v ta račun spremenili. Prijavite se znova.',

    'prompts' => [
        'no_account' => 'Še nimate računa?',
        'have_account' => 'Že imate račun?',
        'remembered_password' => 'Ste se spomnili gesla?',
    ],

    'fields' => [
        'name' => 'Ime',
        'username' => 'Uporabniško ime',
        'email' => 'E-pošta',
        'password' => 'Geslo',
        'password_confirmation' => 'Potrditev gesla',
    ],

    'login' => [
        'title' => 'Prijava',
        'action' => 'Prijava',
        'remember' => 'Zapomni si me',
        'forgot_password' => 'Pozabljeno geslo?',
    ],

    'register' => [
        'title' => 'Registracija',
        'action' => 'Registracija',
        'refused' => 'Registracije ni bilo mogoče dokončati. Poskusite znova pozneje.',
        'javascript_required' => 'Varnostno preverjanje se ni naložilo. Vklopite JavaScript ali znova naložite stran, da dokončate registracijo.',
        'age_terms' => 'Imam 18 let ali več in sprejemam :terms in :privacy.',
        'age_terms_required' => 'Potrdite, da imate 18 let ali več in da sprejemate Pogoje uporabe in Pravilnik o zasebnosti.',
        'terms_link' => 'Pogoje uporabe',
        'privacy_link' => 'Pravilnik o zasebnosti',
    ],

    'divider' => 'ali',

    'email_first' => [

        'continue' => 'Nadaljuj',

        'change' => 'Spremeni',

        'signs_in_with' => 'Za ta e-poštni naslov se prijavite s storitvijo :provider.',

        'failed' => 'Tega e-poštnega naslova nismo mogli preveriti. Poskusite znova.',

        'too_many' => 'Preveč poskusov. Počakajte minuto in poskusite znova.',

    ],

    'forgot_password' => [
        'title' => 'Ponastavitev gesla',
        'intro' => 'Vpišite svoj e-poštni naslov in poslali vam bomo povezavo za nastavitev novega gesla.',
        'action' => 'Pošlji mi povezavo',
        'not_arrived' => 'Če e-pošta ne prispe v nekaj minutah, preverite mapo z vsiljeno pošto.',
        'sent_again' => 'E-pošto smo poslali znova.',
    ],

    'reset_password' => [
        'action' => 'Ponastavi geslo',
    ],

    'confirm_password' => [
        'intro' => 'Za nadaljevanje potrdite svoje geslo.',
        'action' => 'Potrdi',
    ],

    'confirm_identity' => [
        'intro' => 'Zaradi vaše varnosti potrdite, da ste to vi: znova se prijavite z računom, povezanim z vašim profilom.',
        'continue_with' => 'Nadaljuj s storitvijo :provider',
        'mismatch' => 'Ta račun :provider ni tisti, ki je povezan z vašim profilom.',
        'no_method' => 'Vaš račun nima gesla niti drugega načina prijave, ki bi zdaj deloval. Najprej nastavite geslo prek povezave, ki vam jo bomo poslali po e-pošti.',
        'confirmed' => 'Potrjeno. Zdaj lahko nadaljujete.',
    ],

    'verify_email' => [
        'intro' => 'Hvala za registracijo! Odprite povezavo, ki smo jo poslali na vaš e-poštni naslov, da ga potrdite. Če e-pošta ni prispela, lahko pošljemo novo.',
        'link_sent' => 'Na vaš trenutni e-poštni naslov smo poslali novo povezavo za potrditev.',
        'resend' => 'Znova pošlji e-pošto',
        'confirmed' => 'Vaš e-poštni naslov je potrjen.',
        'link_expired' => 'Ta povezava za potrditev je potekla. Spodaj zahtevajte novo.',
        'throttled' => 'Novo povezavo lahko zahtevate čez :minutes min.',
        'notice_changed_address' => 'Potrdite svoj novi e-poštni naslov :email, da boste lahko objavljali, komentirali, glasovali in sledili drugim. Če e-pošta ni prispela, zahtevajte novo povezavo.',
    ],

    'social' => [
        'continue_with' => 'Nadaljuj s storitvijo :provider',
        'age_terms' => 'Z nadaljevanjem potrjujete, da imate 18 let ali več in da sprejemate :terms in :privacy.',
        'unavailable' => 'Prijava s storitvijo :provider trenutno ni na voljo.',
        'unavailable_notice' => 'Prijava s storitvijo :provider je izklopljena. Če ste se prijavljali s storitvijo :provider, nastavite geslo za svoj račun – povezavo vam pošljemo po e-pošti.',
        'unavailable_set_password' => 'Nastavi geslo',
        'cancelled' => 'Prijava s storitvijo :provider je bila preklicana. Poskusite znova.',
        'failed' => 'Prijava s storitvijo :provider ni uspela. Poskusite znova.',
        'expired' => 'Prijava s storitvijo :provider je trajala predolgo. Začnite znova.',
        'email_missing' => 'Vaš račun :provider ni delil e-poštnega naslova, zato ga ni mogoče uporabiti za prijavo.',
        'email_taken' => 'E-poštni naslov tega računa :provider pripada drugemu računu na :site. Prijavite se vanj in tam povežite storitev :provider.',
        'link_expired' => 'Seja za povezavo računa je potekla ali se je spremenila. Povezovanje začnite znova.',
        'already_signed_in' => 'Ste že prijavljeni. Če se želite prijavljati tudi s storitvijo :provider, jo povežite v razdelku Povezani računi.',
        'already_linked' => 'Ta račun :provider je že povezan z drugim računom.',
        'provider_already_linked' => 'Vaš račun je že povezan z drugim računom :provider.',
        'pending_link' => 'Za ta e-poštni naslov račun že obstaja. Prijavite se tako kot prej – z geslom ali prek drugega družbenega omrežja – in vaš račun :provider bo samodejno povezan.',
        'password_removed' => 'Vaš e-poštni naslov je potrjen prek storitve :provider. Geslo, ki je bilo nastavljeno za ta e-poštni naslov, je bilo odstranjeno – novo lahko nastavite v svojem profilu.',
        'address_unconfirmed' => 'Najprej potrdite svoj e-poštni naslov, nato povežite :provider.',
    ],
];
