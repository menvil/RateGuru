<?php

return [
    'failed' => 'Påloggingsopplysningene stemmer ikke med våre registre.',
    'password' => 'Passordet du oppga er feil.',
    'throttle' => 'For mange påloggingsforsøk. Prøv igjen om :seconds sekunder.',
    'username_unavailable' => 'Kunne ikke opprette et unikt brukernavn. Prøv et annet navn.',
    'session_ended' => 'Økten din er avsluttet fordi påloggingsopplysningene for denne kontoen er endret. Logg inn på nytt.',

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

        'signs_in_with' => 'Denne e-postadressen logger inn med :provider.',

        'failed' => 'Vi kunne ikke sjekke denne e-postadressen. Prøv igjen.',

        'too_many' => 'For mange forsøk. Vent ett minutt og prøv igjen.',

    ],

    'forgot_password' => [
        'title' => 'Tilbakestill passord',
        'intro' => 'Glemt passordet? Ikke noe problem. Oppgi e-postadressen din, så sender vi deg en lenke der du kan velge et nytt passord.',
        'action' => 'Send lenke for tilbakestilling av passord',
    ],

    'reset_password' => [
        'action' => 'Tilbakestill passord',
    ],

    'confirm_password' => [
        'intro' => 'Dette er et sikret område av applikasjonen. Bekreft passordet ditt før du fortsetter.',
        'action' => 'Bekreft',
    ],

    'confirm_identity' => [
        'intro' => 'Av hensyn til sikkerheten din må du bekrefte at det er deg: logg inn på nytt med en konto som er koblet til profilen din.',
        'continue_with' => 'Fortsett med :provider',
        'mismatch' => 'Den :provider-kontoen er ikke den som er koblet til profilen din.',
        'no_method' => 'Kontoen din har verken passord eller en innlogging som virker akkurat nå. Opprett et passord først – vi sender deg en lenke på e-post.',
        'confirmed' => 'Bekreftet. Du kan fortsette nå.',
    ],

    'verify_email' => [
        'intro' => 'Takk for at du registrerte deg! Før du begynner, kan du bekrefte e-postadressen din ved å klikke på lenken vi nettopp sendte deg? Hvis du ikke har mottatt e-posten, sender vi deg gjerne en ny.',
        'link_sent' => 'En ny bekreftelseslenke er sendt til den nåværende e-postadressen din.',
        'resend' => 'Send bekreftelses-e-post på nytt',
        'confirmed' => 'E-postadressen din er bekreftet.',
        'link_expired' => 'Denne bekreftelseslenken er utløpt. Be om en ny nedenfor.',
        'throttled' => 'Du kan be om en ny lenke om :minutes min.',
        'notice_changed_address' => 'Bekreft den nye e-postadressen din, :email, for å kunne publisere, kommentere, stemme og følge andre. Har du ingen lenke, kan du be om en ny.',
    ],

    'social' => [
        'continue_with' => 'Fortsett med :provider',
        'age_terms' => 'Ved å fortsette bekrefter du at du er 18 år eller eldre og godtar :terms og :privacy.',
        'unavailable' => 'Innlogging med :provider er ikke tilgjengelig for øyeblikket.',
        'unavailable_notice' => 'Innlogging med :provider er slått av. Hvis du tidligere logget inn med :provider, kan du angi et passord for kontoen din – vi sender deg en lenke på e-post.',
        'unavailable_set_password' => 'Angi et passord',
        'cancelled' => 'Innloggingen med :provider ble avbrutt. Prøv igjen.',
        'failed' => 'Vi kunne ikke logge deg inn med :provider. Prøv igjen.',
        'expired' => 'Innloggingen med :provider utløp før den var fullført. Start på nytt.',
        'email_missing' => ':provider-kontoen din delte ingen e-postadresse, så den kan ikke brukes til å logge inn.',
        'email_taken' => 'E-postadressen til denne :provider-kontoen tilhører en annen :site-konto. Logg inn på den kontoen for å koble til :provider der.',
        'link_expired' => 'Økten for kobling av kontoen utløp eller ble endret. Start koblingen av kontoen på nytt.',
        'already_signed_in' => 'Du er allerede logget inn. For også å kunne logge inn med :provider, koble den til under Tilkoblede kontoer.',
        'already_linked' => 'Denne :provider-kontoen er allerede koblet til en annen konto.',
        'provider_already_linked' => 'Kontoen din er allerede koblet til en annen :provider-konto.',
        'pending_link' => 'Det finnes allerede en konto med denne e-postadressen. Logg inn slik du gjorde før – med passordet ditt eller med en annen sosial konto – så kobles :provider-kontoen din til automatisk.',
        'password_removed' => 'E-postadressen din er bekreftet via :provider. Et passord som var angitt for denne e-postadressen, er fjernet – du kan angi et nytt i profilen din.',
        'address_unconfirmed' => 'Bekreft e-postadressen din først, og koble deretter til :provider.',
    ],
];
