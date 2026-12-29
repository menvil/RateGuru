<?php

return [
    'failed' => 'Pogrešan e-mail ili lozinka.',
    'password' => 'Pogrešna lozinka.',
    'throttle' => 'Previše pokušaja. Pokušajte ponovo za :seconds s.',
    'username_unavailable' => 'Nije moguće kreirati jedinstveno korisničko ime. Pokušajte s drugim imenom.',
    'session_ended' => 'Odjavljeni ste jer su se podaci za prijavu na ovaj račun promijenili. Prijavite se ponovo.',

    'prompts' => [
        'no_account' => 'Nemate račun?',
        'have_account' => 'Već imate račun?',
        'remembered_password' => 'Sjetili ste se lozinke?',
    ],

    'fields' => [
        'name' => 'Ime',
        'username' => 'Korisničko ime',
        'email' => 'E-mail',
        'password' => 'Lozinka',
        'password_confirmation' => 'Potvrdite lozinku',
    ],

    'login' => [
        'title' => 'Prijava',
        'action' => 'Prijavi se',
        'remember' => 'Zapamti me',
        'forgot_password' => 'Zaboravili ste lozinku?',
    ],

    'register' => [
        'title' => 'Registracija',
        'action' => 'Registruj se',
        'refused' => 'Registraciju nije bilo moguće završiti. Pokušajte ponovo kasnije.',
        'javascript_required' => 'Sigurnosna provjera se nije učitala. Uključite JavaScript ili ponovo učitajte stranicu da završite registraciju.',
        'age_terms' => 'Imam 18 ili više godina i prihvatam :terms i :privacy.',
        'age_terms_required' => 'Potvrdite da imate 18 ili više godina i da prihvatate Uslove korištenja i Politiku privatnosti.',
        'terms_link' => 'Uslove korištenja',
        'privacy_link' => 'Politiku privatnosti',
    ],

    'divider' => 'ili',

    'email_first' => [

        'continue' => 'Nastavi',

        'change' => 'Promijeni',

        'signs_in_with' => 'S ovim e-mailom prijavljujete se putem :provider računa.',

        'failed' => 'Nismo mogli provjeriti ovaj e-mail. Pokušajte ponovo.',

        'too_many' => 'Previše pokušaja. Sačekajte minutu pa pokušajte ponovo.',

    ],

    'forgot_password' => [
        'title' => 'Resetovanje lozinke',
        'intro' => 'Upišite svoju e-mail adresu i poslat ćemo vam link za odabir nove lozinke.',
        'action' => 'Pošalji mi link e-mailom',
        'not_arrived' => 'Ako e-mail ne stigne za nekoliko minuta, provjerite folder za spam.',
        'sent_again' => 'Ponovo smo poslali e-mail.',
    ],

    'reset_password' => [
        'action' => 'Resetuj lozinku',
    ],

    'confirm_password' => [
        'intro' => 'Za nastavak potvrdite lozinku.',
        'action' => 'Potvrdi',
    ],

    'confirm_identity' => [
        'intro' => 'Radi vaše sigurnosti potvrdite da ste to vi: ponovo se prijavite računom povezanim s vašim profilom.',
        'continue_with' => 'Nastavi putem :provider računa',
        'mismatch' => 'Taj :provider račun nije onaj koji je povezan s vašim profilom.',
        'no_method' => 'Vaš račun nema lozinku ni drugi način prijave koji trenutno radi. Prvo postavite lozinku pomoću linka koji ćemo vam poslati e-mailom.',
        'confirmed' => 'Potvrđeno. Sada možete nastaviti.',
    ],

    'verify_email' => [
        'intro' => 'Hvala na registraciji! Otvorite link koji smo poslali na vašu e-mail adresu da je potvrdite. Ako e-mail nije stigao, možemo poslati novi.',
        'link_sent' => 'Novi link za potvrdu poslan je na vašu trenutnu e-mail adresu.',
        'resend' => 'Ponovo pošalji e-mail',
        'confirmed' => 'Vaša e-mail adresa je potvrđena.',
        'link_expired' => 'Ovaj link za potvrdu je istekao. Zatražite novi ispod.',
        'throttled' => 'Novi link možete zatražiti za :minutes min.',
        'notice_changed_address' => 'Potvrdite svoju novu e-mail adresu, :email, da biste mogli objavljivati, komentarisati, glasati i pratiti druge. Ako e-mail nije stigao, zatražite novi link.',
    ],

    'social' => [
        'continue_with' => 'Nastavi putem :provider računa',
        'age_terms' => 'Nastavkom potvrđujete da imate 18 ili više godina i da prihvatate :terms i :privacy.',
        'unavailable' => 'Prijava putem :provider računa trenutno nije dostupna.',
        'unavailable_notice' => 'Prijava putem :provider računa je isključena. Ako ste se dosad tako prijavljivali, postavite lozinku za svoj račun — poslat ćemo vam link e-mailom.',
        'unavailable_set_password' => 'Postavi lozinku',
        'cancelled' => 'Prijava putem :provider računa je otkazana. Pokušajte ponovo.',
        'failed' => 'Prijava putem :provider računa nije uspjela. Pokušajte ponovo.',
        'expired' => 'Prijava putem :provider računa trajala je predugo. Počnite ispočetka.',
        'email_missing' => 'Vaš :provider račun nije podijelio e-mail adresu, pa se ne može koristiti za prijavu.',
        'email_taken' => 'E-mail adresa ovog :provider računa pripada drugom :site računu. Prijavite se na taj račun i tamo povežite :provider.',
        'link_expired' => 'Sesija povezivanja računa je istekla ili se promijenila. Ponovo pokrenite povezivanje računa.',
        'already_signed_in' => 'Već ste prijavljeni. Ako se želite prijavljivati i putem :provider računa, povežite ga u odjeljku „Povezani računi“.',
        'already_linked' => 'Ovaj :provider račun je već povezan s drugim računom.',
        'provider_already_linked' => 'Vaš račun je već povezan s drugim :provider računom.',
        'pending_link' => 'Za ovu e-mail adresu već postoji račun. Prijavite se kao i ranije — lozinkom ili putem druge društvene mreže — i vaš :provider račun bit će automatski povezan.',
        'password_removed' => 'Vaš e-mail je potvrđen putem :provider računa. Lozinka koja je bila postavljena za ovu e-mail adresu je uklonjena — novu možete postaviti u svom profilu.',
        'address_unconfirmed' => 'Prvo potvrdite svoju e-mail adresu, a zatim povežite :provider.',
    ],
];
