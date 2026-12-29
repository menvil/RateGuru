<?php

return [
    'failed' => 'Pogrešan e-mail ili lozinka.',
    'password' => 'Pogrešna lozinka.',
    'throttle' => 'Previše pokušaja. Pokušajte ponovo za :seconds sek.',
    'username_unavailable' => 'Nije moguće napraviti jedinstveno korisničko ime. Pokušajte s drugim imenom.',
    'session_ended' => 'Odjavljeni ste jer su promijenjeni podaci za prijavu na ovaj nalog. Prijavite se ponovo.',

    'prompts' => [
        'no_account' => 'Nemate nalog?',
        'have_account' => 'Već imate nalog?',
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
        'refused' => 'Registracija nije završena. Pokušajte ponovo kasnije.',
        'javascript_required' => 'Bezbjednosna provjera se nije učitala. Uključite JavaScript ili ponovo učitajte stranicu da završite registraciju.',
        'age_terms' => 'Imam 18 ili više godina i prihvatam :terms i :privacy.',
        'age_terms_required' => 'Potvrdite da imate 18 ili više godina i da prihvatate Uslove korišćenja i Politiku privatnosti.',
        'terms_link' => 'Uslove korišćenja',
        'privacy_link' => 'Politiku privatnosti',
    ],

    'divider' => 'ili',

    'email_first' => [

        'continue' => 'Nastavi',

        'change' => 'Promijeni',

        'signs_in_with' => 'S ovim e-mailom se prijavljujete preko :provider naloga.',

        'failed' => 'Nijesmo mogli da provjerimo ovaj e-mail. Pokušajte ponovo.',

        'too_many' => 'Previše pokušaja. Sačekajte minut pa pokušajte ponovo.',

    ],

    'forgot_password' => [
        'title' => 'Resetovanje lozinke',
        'intro' => 'Unesite svoju e-mail adresu i poslaćemo vam link za izbor nove lozinke.',
        'action' => 'Pošalji mi link e-mailom',
        'not_arrived' => 'Ako e-mail ne stigne za nekoliko minuta, provjerite folder za spam.',
        'sent_again' => 'Ponovo smo poslali e-mail.',
    ],

    'reset_password' => [
        'action' => 'Resetuj lozinku',
    ],

    'confirm_password' => [
        'intro' => 'Da nastavite, potvrdite lozinku.',
        'action' => 'Potvrdi',
    ],

    'confirm_identity' => [
        'intro' => 'Radi vaše bezbjednosti potvrdite da ste to vi: ponovo se prijavite nalogom povezanim s vašim profilom.',
        'continue_with' => 'Nastavi preko :provider naloga',
        'mismatch' => 'Taj :provider nalog nije onaj koji je povezan s vašim profilom.',
        'no_method' => 'Vaš nalog nema lozinku ni drugi način prijave koji trenutno radi. Prvo postavite lozinku pomoću linka koji ćemo vam poslati e-mailom.',
        'confirmed' => 'Potvrđeno. Sada možete da nastavite.',
    ],

    'verify_email' => [
        'intro' => 'Hvala na registraciji! Otvorite link koji smo poslali na vašu e-mail adresu da je potvrdite. Ako e-mail nije stigao, možemo da pošaljemo novi.',
        'link_sent' => 'Novi link za potvrdu je poslat na vašu trenutnu e-mail adresu.',
        'resend' => 'Ponovo pošalji e-mail',
        'confirmed' => 'Vaša e-mail adresa je potvrđena.',
        'link_expired' => 'Ovaj link za potvrdu je istekao. Zatražite novi ispod.',
        'throttled' => 'Novi link možete da zatražite za :minutes min.',
        'notice_changed_address' => 'Potvrdite svoju novu e-mail adresu, :email, da biste mogli da objavljujete, komentarišete, glasate i pratite druge. Ako e-mail nije stigao, zatražite novi link.',
    ],

    'social' => [
        'continue_with' => 'Nastavi preko :provider naloga',
        'age_terms' => 'Nastavkom potvrđujete da imate 18 ili više godina i da prihvatate :terms i :privacy.',
        'unavailable' => 'Prijava preko :provider naloga trenutno nije dostupna.',
        'unavailable_notice' => 'Prijava preko :provider naloga je isključena. Ako ste se do sada tako prijavljivali, postavite lozinku za svoj nalog — poslaćemo vam link e-mailom.',
        'unavailable_set_password' => 'Postavi lozinku',
        'cancelled' => 'Prijava preko :provider naloga je otkazana. Pokušajte ponovo.',
        'failed' => 'Prijava preko :provider naloga nije uspjela. Pokušajte ponovo.',
        'expired' => 'Prijava preko :provider naloga je trajala predugo. Počnite ponovo.',
        'email_missing' => 'Vaš :provider nalog nije podijelio e-mail adresu, pa se ne može koristiti za prijavu.',
        'email_taken' => 'E-mail adresa ovog :provider naloga pripada drugom :site nalogu. Prijavite se na taj nalog i tamo povežite :provider.',
        'link_expired' => 'Sesija povezivanja naloga je istekla ili je promijenjena. Počnite povezivanje naloga ponovo.',
        'already_signed_in' => 'Već ste prijavljeni. Ako želite da se prijavljujete i preko :provider naloga, povežite ga u odjeljku „Povezani nalozi“.',
        'already_linked' => 'Ovaj :provider nalog je već povezan s drugim nalogom.',
        'provider_already_linked' => 'Vaš nalog je već povezan s drugim :provider nalogom.',
        'pending_link' => 'Za ovu e-mail adresu već postoji nalog. Prijavite se kao i ranije — lozinkom ili preko druge društvene mreže — i vaš :provider nalog biće automatski povezan.',
        'password_removed' => 'Vaš e-mail je potvrđen preko :provider naloga. Lozinka koja je bila postavljena za ovu e-mail adresu je uklonjena — novu možete da postavite u svom profilu.',
        'address_unconfirmed' => 'Prvo potvrdite svoju e-mail adresu, a zatim povežite :provider.',
    ],
];
