<?php

return [
    'failed' => 'Feil e-postadresse eller passord.',
    'password' => 'Feil passord.',
    'throttle' => 'For mange forsøk. Prøv igjen om :seconds sek.',
    'username_unavailable' => 'Kunne ikke opprette et unikt brukernavn. Prøv et annet navn.',
    'session_ended' => 'Du ble logget ut fordi innloggingsopplysningene for denne kontoen er endret. Logg inn på nytt.',

    'prompts' => [
        'no_account' => 'Har du ikke en konto?',
        'have_account' => 'Har du allerede en konto?',
        'remembered_password' => 'Husker du passordet?',
    ],

    'fields' => [
        'name' => 'Navn',
        'username' => 'Brukernavn',
        'email' => 'E-post',
        'password' => 'Passord',
        'password_confirmation' => 'Bekreft passord',
    ],

    'login' => [
        'title' => 'Logg inn',
        'action' => 'Logg inn',
        'remember' => 'Husk meg',
        'forgot_password' => 'Glemt passordet?',
    ],

    'register' => [
        'title' => 'Registrer deg',
        'action' => 'Registrer deg',
        'refused' => 'Vi kunne ikke fullføre registreringen din. Prøv igjen senere.',
        'javascript_required' => 'Sikkerhetskontrollen ble ikke lastet inn. Slå på JavaScript eller last inn siden på nytt for å fullføre registreringen.',
        'age_terms' => 'Jeg er 18 år eller eldre og godtar :terms og :privacy.',
        'age_terms_required' => 'Bekreft at du er 18 år eller eldre og godtar bruksvilkårene og personvernerklæringen.',
        'terms_link' => 'bruksvilkårene',
        'privacy_link' => 'personvernerklæringen',
    ],

    'divider' => 'eller',

    'email_first' => [

        'continue' => 'Fortsett',

        'change' => 'Endre',

        'signs_in_with' => 'Med denne e-postadressen logger du inn via :provider.',

        'failed' => 'Vi kunne ikke sjekke denne e-postadressen. Prøv igjen.',

        'too_many' => 'For mange forsøk. Vent ett minutt og prøv igjen.',

    ],

    'forgot_password' => [
        'title' => 'Tilbakestill passord',
        'intro' => 'Skriv inn e-postadressen din, så sender vi deg en lenke der du kan velge et nytt passord.',
        'action' => 'Send meg en lenke på e-post',
        'not_arrived' => 'Hvis e-posten ikke kommer i løpet av noen minutter, kan du sjekke søppelposten.',
        'sent_again' => 'Vi har sendt e-posten på nytt.',
    ],

    'reset_password' => [
        'action' => 'Tilbakestill passord',
    ],

    'confirm_password' => [
        'intro' => 'Bekreft passordet ditt for å fortsette.',
        'action' => 'Bekreft',
    ],

    'confirm_identity' => [
        'intro' => 'Av hensyn til sikkerheten din må du bekrefte at det er deg: logg inn på nytt med en konto som er koblet til profilen din.',
        'continue_with' => 'Fortsett med :provider',
        'mismatch' => 'Den :provider-kontoen er ikke den som er koblet til profilen din.',
        'no_method' => 'Kontoen din har verken passord eller en annen innloggingsmåte som virker akkurat nå. Angi et passord først – vi sender deg en lenke på e-post.',
        'confirmed' => 'Bekreftet. Du kan fortsette nå.',
    ],

    'verify_email' => [
        'intro' => 'Takk for at du registrerte deg! Åpne lenken vi sendte til e-postadressen din, for å bekrefte den. Hvis e-posten ikke har kommet, kan vi sende en ny.',
        'link_sent' => 'En ny bekreftelseslenke er sendt til den nåværende e-postadressen din.',
        'resend' => 'Send e-posten på nytt',
        'confirmed' => 'E-postadressen din er bekreftet.',
        'link_expired' => 'Denne bekreftelseslenken er utløpt. Be om en ny nedenfor.',
        'throttled' => 'Du kan be om en ny lenke om :minutes min.',
        'notice_changed_address' => 'Bekreft den nye e-postadressen din, :email, for å kunne publisere, kommentere, stemme og følge andre. Hvis e-posten ikke har kommet, kan du be om en ny lenke.',
    ],

    'social' => [
        'continue_with' => 'Fortsett med :provider',
        'age_terms' => 'Ved å fortsette bekrefter du at du er 18 år eller eldre og godtar :terms og :privacy.',
        'unavailable' => 'Innlogging med :provider er ikke tilgjengelig for øyeblikket.',
        'unavailable_notice' => 'Innlogging med :provider er slått av. Hvis du tidligere logget inn med :provider, kan du angi et passord for kontoen din – vi sender deg en lenke på e-post.',
        'unavailable_set_password' => 'Angi et passord',
        'cancelled' => 'Innloggingen med :provider ble avbrutt. Prøv igjen.',
        'failed' => 'Vi kunne ikke logge deg inn med :provider. Prøv igjen.',
        'expired' => 'Innloggingen med :provider tok for lang tid. Start på nytt.',
        'email_missing' => ':provider-kontoen din delte ingen e-postadresse, så den kan ikke brukes til å logge inn.',
        'email_taken' => 'E-postadressen til denne :provider-kontoen tilhører en annen :site-konto. Logg inn på den kontoen for å koble til :provider der.',
        'link_expired' => 'Økten for kobling av kontoen utløp eller ble endret. Start koblingen av kontoen på nytt.',
        'already_signed_in' => 'Du er allerede logget inn. For også å kunne logge inn med :provider, koble den til under «Tilkoblede kontoer».',
        'already_linked' => 'Denne :provider-kontoen er allerede koblet til en annen konto.',
        'provider_already_linked' => 'Kontoen din er allerede koblet til en annen :provider-konto.',
        'pending_link' => 'Det finnes allerede en konto med denne e-postadressen. Logg inn slik du gjorde før – med passordet ditt eller med en annen sosial konto – så kobles :provider-kontoen din til automatisk.',
        'password_removed' => 'E-postadressen din er bekreftet via :provider. Et passord som var angitt for denne e-postadressen, er fjernet – du kan angi et nytt i profilen din.',
        'address_unconfirmed' => 'Bekreft e-postadressen din først, og koble deretter til :provider.',
    ],
];
