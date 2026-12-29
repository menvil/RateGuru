<?php

return [
    'failed' => 'Pogrešna adresa e-pošte ili lozinka.',
    'password' => 'Pogrešna lozinka.',
    'throttle' => 'Previše pokušaja. Pokušajte ponovno za :seconds s.',
    'username_unavailable' => 'Nije moguće stvoriti jedinstveno korisničko ime. Pokušajte s drugim imenom.',
    'session_ended' => 'Odjavljeni ste jer su se podaci za prijavu u ovaj račun promijenili. Prijavite se ponovno.',

    'prompts' => [
        'no_account' => 'Nemate račun?',
        'have_account' => 'Već imate račun?',
        'remembered_password' => 'Sjetili ste se lozinke?',
    ],

    'fields' => [
        'name' => 'Ime',
        'username' => 'Korisničko ime',
        'email' => 'E-pošta',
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
        'action' => 'Registriraj se',
        'refused' => 'Registraciju nije bilo moguće dovršiti. Pokušajte ponovno kasnije.',
        'javascript_required' => 'Sigurnosna provjera se nije učitala. Uključite JavaScript ili ponovno učitajte stranicu kako biste dovršili registraciju.',
        'age_terms' => 'Imam 18 ili više godina i prihvaćam :terms i :privacy.',
        'age_terms_required' => 'Potvrdite da imate 18 ili više godina i da prihvaćate Uvjete korištenja i Pravila o privatnosti.',
        'terms_link' => 'Uvjete korištenja',
        'privacy_link' => 'Pravila o privatnosti',
    ],

    'divider' => 'ili',

    'email_first' => [

        'continue' => 'Nastavi',

        'change' => 'Promijeni',

        'signs_in_with' => 'S ovom se e-poštom prijavljujete putem usluge :provider.',

        'failed' => 'Nismo mogli provjeriti ovu adresu e-pošte. Pokušajte ponovno.',

        'too_many' => 'Previše pokušaja. Pričekajte minutu i pokušajte ponovno.',

    ],

    'forgot_password' => [
        'title' => 'Resetiranje lozinke',
        'intro' => 'Upišite svoju adresu e-pošte i poslat ćemo vam poveznicu za odabir nove lozinke.',
        'action' => 'Pošalji mi poveznicu',
        'not_arrived' => 'Ako e-poruka ne stigne za nekoliko minuta, provjerite mapu s neželjenom poštom.',
        'sent_again' => 'Ponovno smo poslali e-poruku.',
    ],

    'reset_password' => [
        'action' => 'Resetiraj lozinku',
    ],

    'confirm_password' => [
        'intro' => 'Za nastavak potvrdite lozinku.',
        'action' => 'Potvrdi',
    ],

    'confirm_identity' => [
        'intro' => 'Radi vaše sigurnosti potvrdite da ste to vi: ponovno se prijavite računom povezanim s vašim profilom.',
        'continue_with' => 'Nastavi putem usluge :provider',
        'mismatch' => 'Taj :provider račun nije onaj koji je povezan s vašim profilom.',
        'no_method' => 'Vaš račun nema lozinku ni drugi način prijave koji trenutačno radi. Najprije postavite lozinku pomoću poveznice koju ćemo vam poslati e-poštom.',
        'confirmed' => 'Potvrđeno. Sada možete nastaviti.',
    ],

    'verify_email' => [
        'intro' => 'Hvala na registraciji! Da biste potvrdili adresu e-pošte, otvorite poveznicu iz e-poruke koju smo vam poslali. Ako e-poruka nije stigla, možemo poslati novu.',
        'link_sent' => 'Nova poveznica za potvrdu poslana je na vašu trenutačnu adresu e-pošte.',
        'resend' => 'Ponovno pošalji e-poruku',
        'confirmed' => 'Vaša adresa e-pošte je potvrđena.',
        'link_expired' => 'Ova poveznica za potvrdu je istekla. Zatražite novu u nastavku.',
        'throttled' => 'Novu poveznicu možete zatražiti za :minutes min.',
        'notice_changed_address' => 'Potvrdite svoju novu adresu e-pošte, :email, da biste mogli objavljivati, komentirati, glasovati i pratiti druge. Ako e-poruka nije stigla, zatražite novu poveznicu.',
    ],

    'social' => [
        'continue_with' => 'Nastavi putem usluge :provider',
        'age_terms' => 'Nastavkom potvrđujete da imate 18 ili više godina i da prihvaćate :terms i :privacy.',
        'unavailable' => 'Prijava putem usluge :provider trenutačno nije dostupna.',
        'unavailable_notice' => 'Prijava putem usluge :provider je isključena. Ako ste se dosad tako prijavljivali, postavite lozinku za svoj račun — poslat ćemo vam poveznicu e-poštom.',
        'unavailable_set_password' => 'Postavi lozinku',
        'cancelled' => 'Prijava putem usluge :provider je otkazana. Pokušajte ponovno.',
        'failed' => 'Prijava putem usluge :provider nije uspjela. Pokušajte ponovno.',
        'expired' => 'Prijava putem usluge :provider trajala je predugo. Počnite ispočetka.',
        'email_missing' => 'Vaš račun na usluzi :provider nije podijelio adresu e-pošte pa se ne može koristiti za prijavu.',
        'email_taken' => 'Adresa e-pošte ovog računa na usluzi :provider pripada drugom :site računu. Prijavite se u taj račun i ondje povežite :provider.',
        'link_expired' => 'Sesija povezivanja računa istekla je ili se promijenila. Ponovno započnite povezivanje računa.',
        'already_signed_in' => 'Već ste prijavljeni. Ako se želite prijavljivati i putem usluge :provider, povežite je u odjeljku „Povezani računi“.',
        'already_linked' => 'Ovaj račun na usluzi :provider već je povezan s drugim računom.',
        'provider_already_linked' => 'Vaš je račun već povezan s drugim računom na usluzi :provider.',
        'pending_link' => 'Za ovu adresu e-pošte već postoji račun. Prijavite se kao i prije — lozinkom ili putem druge društvene mreže — i vaš račun na usluzi :provider bit će automatski povezan.',
        'password_removed' => 'Vaša je adresa e-pošte potvrđena putem usluge :provider. Lozinka koja je bila postavljena za ovu adresu uklonjena je — novu možete postaviti u svom profilu.',
        'address_unconfirmed' => 'Najprije potvrdite svoju adresu e-pošte, a zatim povežite :provider.',
    ],
];
