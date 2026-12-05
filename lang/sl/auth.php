<?php

return [
    'failed' => 'Ti podatki za prijavo se ne ujemajo z našimi zapisi.',
    'password' => 'Vneseno geslo je napačno.',
    'throttle' => 'Preveč poskusov prijave. Poskusi znova čez :seconds s.',
    'username_unavailable' => 'Edinstvenega uporabniškega imena ni bilo mogoče ustvariti. Poskusi z drugim imenom.',
    'session_ended' => 'Tvoja seja se je končala, ker so se podatki za prijavo v ta račun spremenili. Prijavi se znova.',

    'prompts' => [
        'no_account' => 'Še nimaš računa?',
        'have_account' => 'Že imaš račun?',
        'remembered_password' => 'Se spomniš gesla?',
    ],

    'fields' => [
        'name' => 'Ime',
        'username' => 'Uporabniško ime',
        'email' => 'E-pošta',
        'password' => 'Geslo',
        'password_confirmation' => 'Potrdi geslo',
    ],

    'login' => [
        'title' => 'Prijava',
        'action' => 'Prijavi se',
        'remember' => 'Zapomni si me',
        'forgot_password' => 'Pozabljeno geslo?',
    ],

    'register' => [
        'title' => 'Registracija',
        'action' => 'Registriraj se',
        'refused' => 'Registracije ni bilo mogoče dokončati. Poskusi znova pozneje.',
        'javascript_required' => 'Varnostno preverjanje se ni naložilo. Vklopi JavaScript ali znova naloži stran, da dokončaš registracijo.',
        'age_terms' => 'Star/-a sem 18 let ali več in sprejemam :terms in :privacy.',
        'age_terms_required' => 'Potrdite, da ste stari 18 let ali več in da sprejemate Pogoje uporabe in Pravilnik o zasebnosti.',
        'terms_link' => 'Pogoje uporabe',
        'privacy_link' => 'Pravilnik o zasebnosti',
    ],

    'divider' => 'ali',

    'email_first' => [

        'continue' => 'Nadaljuj',

        'change' => 'Spremeni',

        'signs_in_with' => 'Ta e-poštni naslov se prijavlja prek :provider.',

        'failed' => 'Tega e-poštnega naslova nismo mogli preveriti. Poskusi znova.',

        'too_many' => 'Preveč poskusov. Počakaj minuto in poskusi znova.',

    ],

    'forgot_password' => [
        'title' => 'Ponastavitev gesla',
        'intro' => 'Pozabljeno geslo? Ni težav. Vpiši svoj e-poštni naslov in poslali ti bomo povezavo za ponastavitev, s katero lahko nastaviš novo geslo.',
        'action' => 'Pošlji povezavo za ponastavitev gesla',
    ],

    'reset_password' => [
        'action' => 'Ponastavi geslo',
    ],

    'confirm_password' => [
        'intro' => 'To je zaščiteno območje aplikacije. Pred nadaljevanjem potrdi svoje geslo.',
        'action' => 'Potrdi',
    ],

    'confirm_identity' => [
        'intro' => 'Zaradi tvoje varnosti potrdi, da si to ti: znova se prijavi z računom, povezanim s tvojim profilom.',
        'continue_with' => 'Nadaljuj s storitvijo :provider',
        'mismatch' => 'Ta račun :provider ni tisti, ki je povezan s tvojim profilom.',
        'no_method' => 'Tvoj račun nima gesla niti načina prijave, ki bi zdaj deloval. Najprej nastavi geslo — povezavo ti pošljemo po e-pošti.',
        'confirmed' => 'Potrjeno. Zdaj lahko nadaljuješ.',
    ],

    'verify_email' => [
        'intro' => 'Hvala za registracijo! Preden začneš, potrdi svoj e-poštni naslov s klikom na povezavo, ki smo ti jo pravkar poslali. Če e-pošta ni prispela, ti bomo z veseljem poslali novo.',
        'link_sent' => 'Nova povezava za potrditev je bila poslana na tvoj trenutni e-poštni naslov.',
        'resend' => 'Znova pošlji potrditveno e-pošto',
        'confirmed' => 'Tvoj e-poštni naslov je potrjen.',
        'link_expired' => 'Ta povezava za potrditev je potekla. Spodaj zahtevaj novo.',
        'throttled' => 'Novo povezavo lahko zahtevaš čez :minutes min.',
        'notice_changed_address' => 'Potrdi svoj novi e-poštni naslov :email, da boš lahko objavljal, komentiral, glasoval in sledil drugim. Če nimaš povezave, zahtevaj novo.',
    ],

    'social' => [
        'continue_with' => 'Nadaljuj s storitvijo :provider',
        'age_terms' => 'Z nadaljevanjem potrjujete, da ste stari 18 let ali več in da sprejemate :terms in :privacy.',
        'unavailable' => 'Prijava s storitvijo :provider trenutno ni na voljo.',
        'unavailable_notice' => 'Prijava s storitvijo :provider je izklopljena. Če se prijavljaš s storitvijo :provider, nastavi geslo za svoj račun — povezavo ti bomo poslali po e-pošti.',
        'unavailable_set_password' => 'Nastavi geslo',
        'cancelled' => 'Prijava s storitvijo :provider je bila preklicana. Poskusi znova.',
        'failed' => 'Prijava s storitvijo :provider ni uspela. Poskusi znova.',
        'expired' => 'Prijava s storitvijo :provider je potekla, preden se je zaključila. Začni znova.',
        'email_missing' => 'Tvoj račun :provider ni delil e-poštnega naslova, zato ga ni mogoče uporabiti za prijavo.',
        'email_taken' => 'E-poštni naslov tega računa :provider pripada drugemu računu :site. Prijavi se v tisti račun in tam poveži storitev :provider.',
        'link_expired' => 'Seja za povezovanje računa je potekla ali se je spremenila. Znova začni povezovati račun.',
        'already_signed_in' => 'Prijava je že aktivna. Če se želiš prijavljati tudi s storitvijo :provider, jo poveži v razdelku Povezani računi.',
        'already_linked' => 'Ta račun :provider je že povezan z drugim računom.',
        'provider_already_linked' => 'Tvoj račun je že povezan z drugim računom :provider.',
        'pending_link' => 'Za ta e-poštni naslov račun že obstaja. Prijavi se tako kot prej — z geslom ali z drugim družbenim računom — in tvoj račun :provider bo samodejno povezan.',
        'password_removed' => 'Tvoj e-poštni naslov je potrjen prek storitve :provider. Geslo, ki je bilo nastavljeno za ta e-poštni naslov, je bilo odstranjeno — novega lahko nastaviš v svojem profilu.',
        'address_unconfirmed' => 'Najprej potrdi svoj e-poštni naslov, nato poveži :provider.',
    ],
];
