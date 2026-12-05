<?php

return [
    'failed' => 'Ovi podaci za prijavu se ne poklapaju s našim podacima.',
    'password' => 'Unijeta lozinka nije tačna.',
    'throttle' => 'Previše pokušaja prijave. Pokušaj ponovo za :seconds sek.',
    'username_unavailable' => 'Nije moguće napraviti jedinstveno korisničko ime. Pokušaj s drugim imenom.',
    'session_ended' => 'Tvoja sesija je završena jer su promijenjeni podaci za prijavu na ovaj nalog. Prijavi se ponovo.',

    'prompts' => [
        'no_account' => 'Nemaš nalog?',
        'have_account' => 'Već imaš nalog?',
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
        'refused' => 'Nijesmo uspjeli da završimo tvoju registraciju. Pokušaj ponovo kasnije.',
        'javascript_required' => 'Bezbjednosna provjera se nije učitala. Uključi JavaScript ili ponovo učitaj stranicu da završiš registraciju.',
        'age_terms' => 'Imam 18 ili više godina i prihvatam :terms i :privacy.',
        'age_terms_required' => 'Potvrdite da imate 18 ili više godina i da prihvatate Uslove korišćenja i Politiku privatnosti.',
        'terms_link' => 'Uslove korišćenja',
        'privacy_link' => 'Politiku privatnosti',
    ],

    'divider' => 'ili',

    'email_first' => [

        'continue' => 'Nastavi',

        'change' => 'Promijeni',

        'signs_in_with' => 'Ovaj e-mail se prijavljuje preko :provider.',

        'failed' => 'Nijesmo mogli da provjerimo ovaj e-mail. Pokušaj ponovo.',

        'too_many' => 'Previše pokušaja. Sačekaj minut pa pokušaj ponovo.',

    ],

    'forgot_password' => [
        'title' => 'Obnova lozinke',
        'intro' => 'Zaboravljena lozinka? Nema problema. Unesi svoju e-mail adresu i poslaćemo ti link za resetovanje lozinke pomoću kojeg ćeš izabrati novu.',
        'action' => 'Pošalji link za resetovanje lozinke',
    ],

    'reset_password' => [
        'action' => 'Resetuj lozinku',
    ],

    'confirm_password' => [
        'intro' => 'Ovo je zaštićeni dio aplikacije. Prije nego što nastaviš, potvrdi svoju lozinku.',
        'action' => 'Potvrdi',
    ],

    'confirm_identity' => [
        'intro' => 'Radi tvoje bezbjednosti potvrdi da si to ti: ponovo se prijavi nalogom povezanim s tvojim profilom.',
        'continue_with' => 'Nastavi preko usluge :provider',
        'mismatch' => 'Taj :provider nalog nije onaj koji je povezan s tvojim profilom.',
        'no_method' => 'Tvoj nalog nema lozinku ni prijavu koja trenutno radi. Prvo postavi lozinku — poslaćemo ti link e-poštom.',
        'confirmed' => 'Potvrđeno. Sada možeš da nastaviš.',
    ],

    'verify_email' => [
        'intro' => 'Hvala na registraciji! Prije nego što počneš, potvrdi svoju e-mail adresu klikom na link koji smo ti upravo poslali. Ako e-mail nije stigao, rado ćemo ti poslati novi.',
        'link_sent' => 'Novi link za potvrdu je poslat na tvoju trenutnu e-mail adresu.',
        'resend' => 'Ponovo pošalji e-mail za potvrdu',
        'confirmed' => 'Tvoja e-mail adresa je potvrđena.',
        'link_expired' => 'Ovaj link za potvrdu je istekao. Zatraži novi ispod.',
        'throttled' => 'Novi link možeš zatražiti za :minutes min.',
        'notice_changed_address' => 'Potvrdi svoju novu e-mail adresu, :email, da bi mogao objavljivati, komentarisati, glasati i pratiti druge. Ako nemaš link, zatraži novi.',
    ],

    'social' => [
        'continue_with' => 'Nastavi preko usluge :provider',
        'age_terms' => 'Nastavkom potvrđujete da imate 18 ili više godina i da prihvatate :terms i :privacy.',
        'unavailable' => 'Prijava preko :provider trenutno nije dostupna.',
        'unavailable_notice' => 'Prijava preko :provider je isključena. Ako ti je :provider ranije služio za prijavu, postavi lozinku za svoj nalog — poslaćemo ti link e-mailom.',
        'unavailable_set_password' => 'Postavi lozinku',
        'cancelled' => 'Prijava preko :provider je otkazana. Pokušaj ponovo.',
        'failed' => 'Nijesmo uspjeli da te prijavimo preko :provider. Pokušaj ponovo.',
        'expired' => 'Prijava preko :provider je istekla prije nego što je završena. Počni ponovo.',
        'email_missing' => 'Tvoj :provider nalog nije podijelio e-mail adresu, pa se ne može koristiti za prijavu.',
        'email_taken' => 'E-mail adresa ovog :provider naloga pripada drugom :site nalogu. Prijavi se na taj nalog i tamo poveži :provider.',
        'link_expired' => 'Sesija povezivanja naloga je istekla ili je promijenjena. Počni povezivanje naloga ponovo.',
        'already_signed_in' => 'Već imaš aktivnu prijavu. Ako želiš da se prijavljuješ i preko :provider, poveži ga u odjeljku „Povezani nalozi“.',
        'already_linked' => 'Ovaj :provider nalog je već povezan s drugim nalogom.',
        'provider_already_linked' => 'Tvoj nalog je već povezan s drugim :provider nalogom.',
        'pending_link' => 'Za ovu e-mail adresu već postoji nalog. Prijavi se kao i ranije — lozinkom ili drugim društvenim nalogom — i tvoj :provider nalog biće automatski povezan.',
        'password_removed' => 'Tvoj e-mail je potvrđen preko :provider. Lozinka koja je bila postavljena za ovu e-mail adresu je uklonjena — novu možeš da postaviš u svom profilu.',
        'address_unconfirmed' => 'Prvo potvrdi svoju e-mail adresu, a zatim poveži :provider.',
    ],
];
