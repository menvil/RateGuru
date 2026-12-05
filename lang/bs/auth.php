<?php

return [
    'failed' => 'Ovi podaci za prijavu ne odgovaraju našim zapisima.',
    'password' => 'Unesena lozinka nije tačna.',
    'throttle' => 'Previše pokušaja prijave. Pokušaj ponovo za :seconds s.',
    'username_unavailable' => 'Nije moguće kreirati jedinstveno korisničko ime. Pokušaj s drugim imenom.',
    'session_ended' => 'Tvoja sesija je završena jer su se podaci za prijavu na ovaj račun promijenili. Prijavi se ponovo.',

    'prompts' => [
        'no_account' => 'Nemaš račun?',
        'have_account' => 'Već imaš račun?',
        'remembered_password' => 'Sjećaš se lozinke?',
    ],

    'fields' => [
        'name' => 'Ime',
        'username' => 'Korisničko ime',
        'email' => 'E-mail',
        'password' => 'Lozinka',
        'password_confirmation' => 'Potvrdi lozinku',
    ],

    'login' => [
        'title' => 'Prijava',
        'action' => 'Prijavi se',
        'remember' => 'Zapamti me',
        'forgot_password' => 'Zaboravljena lozinka?',
    ],

    'register' => [
        'title' => 'Registracija',
        'action' => 'Registruj se',
        'refused' => 'Nismo uspjeli završiti tvoju registraciju. Pokušaj ponovo kasnije.',
        'javascript_required' => 'Sigurnosna provjera se nije učitala. Uključi JavaScript ili ponovo učitaj stranicu da završiš registraciju.',
        'age_terms' => 'Imam 18 ili više godina i prihvatam :terms i :privacy.',
        'age_terms_required' => 'Potvrdite da imate 18 ili više godina i da prihvatate Uslove korištenja i Politiku privatnosti.',
        'terms_link' => 'Uslove korištenja',
        'privacy_link' => 'Politiku privatnosti',
    ],

    'divider' => 'ili',

    'email_first' => [

        'continue' => 'Nastavi',

        'change' => 'Promijeni',

        'signs_in_with' => 'Ovaj e-mail se prijavljuje putem :provider.',

        'failed' => 'Nismo mogli provjeriti ovaj e-mail. Pokušaj ponovo.',

        'too_many' => 'Previše pokušaja. Sačekaj minutu pa pokušaj ponovo.',

    ],

    'forgot_password' => [
        'title' => 'Obnova lozinke',
        'intro' => 'Zaboravljena lozinka? Nema problema. Upiši svoju e-mail adresu i poslat ćemo ti link za poništavanje lozinke pomoću kojeg možeš odabrati novu.',
        'action' => 'Pošalji link za poništavanje lozinke',
    ],

    'reset_password' => [
        'action' => 'Poništi lozinku',
    ],

    'confirm_password' => [
        'intro' => 'Ovo je zaštićeni dio aplikacije. Prije nastavka potvrdi svoju lozinku.',
        'action' => 'Potvrdi',
    ],

    'confirm_identity' => [
        'intro' => 'Radi tvoje sigurnosti potvrdi da si to ti: ponovo se prijavi računom povezanim s tvojim profilom.',
        'continue_with' => 'Nastavi putem usluge :provider',
        'mismatch' => 'Taj :provider račun nije onaj koji je povezan s tvojim profilom.',
        'no_method' => 'Tvoj račun nema lozinku ni prijavu koja trenutno radi. Prvo postavi lozinku — poslat ćemo ti link e-mailom.',
        'confirmed' => 'Potvrđeno. Sada možeš nastaviti.',
    ],

    'verify_email' => [
        'intro' => 'Hvala na registraciji! Prije nego što počneš, potvrdi svoju e-mail adresu klikom na link koji smo ti upravo poslali. Ako e-mail nije stigao, rado ćemo ti poslati novi.',
        'link_sent' => 'Novi link za potvrdu poslan je na tvoju trenutnu e-mail adresu.',
        'resend' => 'Ponovo pošalji e-mail za potvrdu',
        'confirmed' => 'Tvoja e-mail adresa je potvrđena.',
        'link_expired' => 'Ovaj link za potvrdu je istekao. Zatraži novi ispod.',
        'throttled' => 'Novi link možeš zatražiti za :minutes min.',
        'notice_changed_address' => 'Potvrdi svoju novu e-mail adresu, :email, da bi mogao objavljivati, komentarisati, glasati i pratiti druge. Ako nemaš link, zatraži novi.',
    ],

    'social' => [
        'continue_with' => 'Nastavi putem usluge :provider',
        'age_terms' => 'Nastavkom potvrđujete da imate 18 ili više godina i da prihvatate :terms i :privacy.',
        'unavailable' => 'Prijava putem :provider trenutno nije dostupna.',
        'unavailable_notice' => 'Prijava putem :provider je isključena. Ako ti je :provider ranije služio za prijavu, postavi lozinku za svoj račun — poslat ćemo ti link e-mailom.',
        'unavailable_set_password' => 'Postavi lozinku',
        'cancelled' => 'Prijava putem :provider je otkazana. Pokušaj ponovo.',
        'failed' => 'Nismo te uspjeli prijaviti putem :provider. Pokušaj ponovo.',
        'expired' => 'Tvoja prijava putem :provider je istekla prije završetka. Počni ispočetka.',
        'email_missing' => 'Tvoj :provider račun nije podijelio e-mail adresu, pa se ne može koristiti za prijavu.',
        'email_taken' => 'E-mail adresa ovog :provider računa pripada drugom :site računu. Prijavi se na taj račun i tamo poveži :provider.',
        'link_expired' => 'Sesija povezivanja računa je istekla ili se promijenila. Ponovo pokreni povezivanje računa.',
        'already_signed_in' => 'Već imaš aktivnu prijavu. Ako se želiš prijavljivati i putem :provider, poveži ga u odjeljku „Povezani računi“.',
        'already_linked' => 'Ovaj :provider račun je već povezan s drugim računom.',
        'provider_already_linked' => 'Tvoj račun je već povezan s drugim :provider računom.',
        'pending_link' => 'Za ovu e-mail adresu već postoji račun. Prijavi se kao i ranije — lozinkom ili drugim društvenim računom — i tvoj :provider račun bit će automatski povezan.',
        'password_removed' => 'Tvoj e-mail je potvrđen putem :provider. Lozinka koja je bila postavljena za ovu e-mail adresu je uklonjena — novu možeš postaviti u svom profilu.',
        'address_unconfirmed' => 'Prvo potvrdi svoju e-mail adresu, a zatim poveži :provider.',
    ],
];
