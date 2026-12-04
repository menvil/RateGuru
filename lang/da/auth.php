<?php

return [
    'failed' => 'Disse loginoplysninger matcher ikke vores registreringer.',
    'password' => 'Den angivne adgangskode er forkert.',
    'throttle' => 'For mange loginforsøg. Prøv igen om :seconds sekunder.',
    'username_unavailable' => 'Der kunne ikke oprettes et unikt brugernavn. Prøv et andet navn.',
    'session_ended' => 'Din session er afsluttet, fordi loginoplysningerne for denne konto er blevet ændret. Log ind igen.',

    'prompts' => [
        'no_account' => 'Har du ikke en konto?',
        'have_account' => 'Har du allerede en konto?',
        'remembered_password' => 'Kan du huske din adgangskode?',
    ],

    'fields' => [
        'name' => 'Navn',
        'username' => 'Brugernavn',
        'email' => 'E-mail',
        'password' => 'Adgangskode',
        'password_confirmation' => 'Bekræft adgangskode',
    ],

    'login' => [
        'title' => 'Log ind',
        'action' => 'Log ind',
        'remember' => 'Husk mig',
        'forgot_password' => 'Har du glemt din adgangskode?',
    ],

    'register' => [
        'title' => 'Opret konto',
        'action' => 'Opret konto',
        'refused' => 'Vi kunne ikke gennemføre din tilmelding. Prøv igen senere.',
        'javascript_required' => 'Sikkerhedstjekket blev ikke indlæst. Slå JavaScript til, eller genindlæs siden for at gennemføre tilmeldingen.',
        'age_terms' => 'Jeg er 18 år eller ældre og accepterer :terms og :privacy.',
        'age_terms_required' => 'Bekræft, at du er 18 år eller ældre og accepterer Brugsvilkårene og Privatlivspolitikken.',
        'terms_link' => 'Brugsvilkårene',
        'privacy_link' => 'Privatlivspolitikken',
    ],

    'divider' => 'eller',

    'email_first' => [

        'continue' => 'Fortsæt',

        'change' => 'Skift',

        'signs_in_with' => 'Denne e-mail logger ind med :provider.',

        'failed' => 'Vi kunne ikke tjekke denne e-mail. Prøv igen.',

        'too_many' => 'For mange forsøg. Vent et minut, og prøv igen.',

    ],

    'forgot_password' => [
        'title' => 'Nulstil adgangskode',
        'intro' => 'Har du glemt din adgangskode? Intet problem. Oplys blot din e-mailadresse, så sender vi dig et link til nulstilling af adgangskoden, hvor du kan vælge en ny.',
        'action' => 'Send link til nulstilling af adgangskode',
    ],

    'reset_password' => [
        'action' => 'Nulstil adgangskode',
    ],

    'confirm_password' => [
        'intro' => 'Dette er et sikret område af applikationen. Bekræft din adgangskode, før du fortsætter.',
        'action' => 'Bekræft',
    ],

    'confirm_identity' => [
        'intro' => 'Af hensyn til din sikkerhed skal du bekræfte, at det er dig: log ind igen med en konto, der er forbundet med din profil.',
        'continue_with' => 'Fortsæt med :provider',
        'mismatch' => 'Den :provider-konto er ikke den, der er forbundet med din profil.',
        'no_method' => 'Din konto har ingen adgangskode og intet login, der virker lige nu. Opret først en adgangskode — vi sender dig et link på e-mail.',
        'confirmed' => 'Bekræftet. Du kan fortsætte nu.',
    ],

    'verify_email' => [
        'intro' => 'Tak, fordi du har oprettet en konto! Før du går i gang, vil du så bekræfte din e-mailadresse ved at klikke på linket, vi lige har sendt til dig? Hvis du ikke har modtaget e-mailen, sender vi gerne en ny.',
        'link_sent' => 'Et nyt bekræftelseslink er blevet sendt til din nuværende e-mailadresse.',
        'resend' => 'Send bekræftelsesmail igen',
        'confirmed' => 'Din e-mailadresse er bekræftet.',
        'link_expired' => 'Dette bekræftelseslink er udløbet. Bed om et nyt herunder.',
        'throttled' => 'Du kan bede om et nyt link om :minutes min.',
        'notice_changed_address' => 'Bekræft din nye e-mailadresse, :email, for at kunne lave opslag, kommentere, stemme og følge andre. Har du ikke et link, så bed om et nyt.',
    ],

    'social' => [
        'continue_with' => 'Fortsæt med :provider',
        'age_terms' => 'Ved at fortsætte bekræfter du, at du er 18 år eller ældre og accepterer :terms og :privacy.',
        'unavailable' => 'Login med :provider er ikke tilgængeligt i øjeblikket.',
        'unavailable_notice' => 'Login med :provider er slået fra. Hvis du tidligere loggede ind med :provider, så opret en adgangskode til din konto — vi sender dig et link på e-mail.',
        'unavailable_set_password' => 'Opret en adgangskode',
        'cancelled' => 'Login med :provider blev annulleret. Prøv igen.',
        'failed' => 'Vi kunne ikke logge dig ind med :provider. Prøv igen.',
        'expired' => 'Dit login med :provider udløb, før det blev gennemført. Start forfra.',
        'email_missing' => 'Din :provider-konto delte ikke en e-mailadresse, så den kan ikke bruges til at logge ind.',
        'email_taken' => 'E-mailadressen for denne :provider-konto tilhører en anden :site-konto. Log ind på den konto for at forbinde :provider der.',
        'link_expired' => 'Sessionen for forbindelse af din konto er udløbet eller er blevet ændret. Start forbindelsen af kontoen forfra.',
        'already_signed_in' => 'Du er allerede logget ind. Hvis du også vil logge ind med :provider, så forbind det under Forbundne konti.',
        'already_linked' => 'Denne :provider-konto er allerede forbundet med en anden konto.',
        'provider_already_linked' => 'Din konto er allerede forbundet med en anden :provider-konto.',
        'pending_link' => 'Der findes allerede en konto med denne e-mailadresse. Log ind, som du plejer — med din adgangskode eller med en anden social konto — så bliver din :provider-konto forbundet automatisk.',
        'password_removed' => 'Din e-mail er bekræftet via :provider. En adgangskode, der var oprettet for denne e-mailadresse, er blevet fjernet — du kan oprette en ny på din profil.',
        'address_unconfirmed' => 'Bekræft først din e-mailadresse, og forbind derefter :provider.',
    ],
];
