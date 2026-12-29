<?php

return [
    'failed' => 'Forkert e-mailadresse eller adgangskode.',
    'password' => 'Forkert adgangskode.',
    'throttle' => 'For mange forsøg. Prøv igen om :seconds sek.',
    'username_unavailable' => 'Der kunne ikke oprettes et unikt brugernavn. Prøv et andet navn.',
    'session_ended' => 'Du blev logget ud, fordi loginoplysningerne for denne konto er blevet ændret. Log ind igen.',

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
        'age_terms_required' => 'Bekræft, at du er 18 år eller ældre og accepterer brugsvilkårene og privatlivspolitikken.',
        'terms_link' => 'brugsvilkårene',
        'privacy_link' => 'privatlivspolitikken',
    ],

    'divider' => 'eller',

    'email_first' => [

        'continue' => 'Fortsæt',

        'change' => 'Skift',

        'signs_in_with' => 'Med denne e-mailadresse logger du ind via :provider.',

        'failed' => 'Vi kunne ikke tjekke denne e-mail. Prøv igen.',

        'too_many' => 'For mange forsøg. Vent et minut, og prøv igen.',

    ],

    'forgot_password' => [
        'title' => 'Nulstil adgangskode',
        'intro' => 'Indtast din e-mailadresse, så sender vi dig et link, hvor du kan vælge en ny adgangskode.',
        'action' => 'Send mig et link',
        'not_arrived' => 'Hvis e-mailen ikke kommer inden for et par minutter, så kig i din spammappe.',
        'sent_again' => 'Vi har sendt e-mailen igen.',
    ],

    'reset_password' => [
        'action' => 'Nulstil adgangskode',
    ],

    'confirm_password' => [
        'intro' => 'Bekræft din adgangskode for at fortsætte.',
        'action' => 'Bekræft',
    ],

    'confirm_identity' => [
        'intro' => 'Af hensyn til din sikkerhed skal du bekræfte, at det er dig: log ind igen med en konto, der er forbundet med din profil.',
        'continue_with' => 'Fortsæt med :provider',
        'mismatch' => 'Denne :provider-konto er ikke den, der er forbundet med din profil.',
        'no_method' => 'Din konto har hverken en adgangskode eller en anden loginmetode, der virker lige nu. Opret først en adgangskode – vi sender dig et link på e-mail.',
        'confirmed' => 'Bekræftet. Du kan fortsætte nu.',
    ],

    'verify_email' => [
        'intro' => 'Tak, fordi du har oprettet en konto! Åbn linket, vi har sendt til din e-mailadresse, for at bekræfte den. Hvis e-mailen ikke er kommet, kan vi sende en ny.',
        'link_sent' => 'Et nyt bekræftelseslink er blevet sendt til din nuværende e-mailadresse.',
        'resend' => 'Send e-mailen igen',
        'confirmed' => 'Din e-mailadresse er bekræftet.',
        'link_expired' => 'Dette bekræftelseslink er udløbet. Bed om et nyt herunder.',
        'throttled' => 'Du kan bede om et nyt link om :minutes min.',
        'notice_changed_address' => 'Bekræft din nye e-mailadresse, :email, for at kunne lave opslag, kommentere, stemme og følge andre. Hvis e-mailen ikke er kommet, så bed om et nyt link.',
    ],

    'social' => [
        'continue_with' => 'Fortsæt med :provider',
        'age_terms' => 'Ved at fortsætte bekræfter du, at du er 18 år eller ældre og accepterer :terms og :privacy.',
        'unavailable' => 'Login med :provider er ikke tilgængeligt i øjeblikket.',
        'unavailable_notice' => 'Login med :provider er slået fra. Hvis du tidligere loggede ind med :provider, så opret en adgangskode til din konto – vi sender dig et link på e-mail.',
        'unavailable_set_password' => 'Opret en adgangskode',
        'cancelled' => 'Login med :provider blev annulleret. Prøv igen.',
        'failed' => 'Vi kunne ikke logge dig ind med :provider. Prøv igen.',
        'expired' => 'Login med :provider tog for lang tid. Start forfra.',
        'email_missing' => 'Din :provider-konto delte ikke en e-mailadresse, så den kan ikke bruges til at logge ind.',
        'email_taken' => 'E-mailadressen for denne :provider-konto tilhører en anden :site-konto. Log ind på den konto for at forbinde :provider der.',
        'link_expired' => 'Sessionen til at forbinde din konto er udløbet eller er blevet ændret. Start forfra med at forbinde kontoen.',
        'already_signed_in' => 'Du er allerede logget ind. Hvis du også vil logge ind med :provider, så forbind din :provider-konto under „Forbundne konti“.',
        'already_linked' => 'Denne :provider-konto er allerede forbundet med en anden konto.',
        'provider_already_linked' => 'Din konto er allerede forbundet med en anden :provider-konto.',
        'pending_link' => 'Der findes allerede en konto med denne e-mailadresse. Log ind, som du plejer – med din adgangskode eller via et andet socialt medie – så bliver din :provider-konto forbundet automatisk.',
        'password_removed' => 'Din e-mail er bekræftet via :provider. En adgangskode, der var oprettet for denne e-mailadresse, er blevet fjernet – du kan oprette en ny på din profil.',
        'address_unconfirmed' => 'Bekræft først din e-mailadresse, og forbind derefter :provider.',
    ],
];
