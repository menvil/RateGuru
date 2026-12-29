<?php

return [
    'failed' => 'Het e-mailadres of wachtwoord is onjuist.',
    'password' => 'Het wachtwoord is onjuist.',
    'throttle' => 'Te veel pogingen. Probeer het over :seconds sec. opnieuw.',
    'username_unavailable' => 'Er kon geen unieke gebruikersnaam worden aangemaakt. Probeer een andere naam.',
    'session_ended' => 'U bent uitgelogd omdat de inloggegevens van dit account zijn gewijzigd. Log opnieuw in.',

    'prompts' => [
        'no_account' => 'Nog geen account?',
        'have_account' => 'Al een account?',
        'remembered_password' => 'Weet u uw wachtwoord weer?',
    ],

    'fields' => [
        'name' => 'Naam',
        'username' => 'Gebruikersnaam',
        'email' => 'E-mail',
        'password' => 'Wachtwoord',
        'password_confirmation' => 'Wachtwoord bevestigen',
    ],

    'login' => [
        'title' => 'Inloggen',
        'action' => 'Inloggen',
        'remember' => 'Onthoud mij',
        'forgot_password' => 'Wachtwoord vergeten?',
    ],

    'register' => [
        'title' => 'Registreren',
        'action' => 'Registreren',
        'refused' => 'We konden uw registratie niet afronden. Probeer het later opnieuw.',
        'javascript_required' => 'De beveiligingscontrole is niet geladen. Zet JavaScript aan of laad de pagina opnieuw om uw registratie af te ronden.',
        'age_terms' => 'Ik ben 18 jaar of ouder en ik ga akkoord met de :terms en het :privacy.',
        'age_terms_required' => 'Bevestig dat u 18 jaar of ouder bent en akkoord gaat met de Gebruiksvoorwaarden en het Privacybeleid.',
        'terms_link' => 'Gebruiksvoorwaarden',
        'privacy_link' => 'Privacybeleid',
    ],

    'divider' => 'of',

    'email_first' => [

        'continue' => 'Doorgaan',

        'change' => 'Wijzigen',

        'signs_in_with' => 'Met dit e-mailadres logt u in via :provider.',

        'failed' => 'We konden dit e-mailadres niet controleren. Probeer het opnieuw.',

        'too_many' => 'Te veel pogingen. Wacht een minuut en probeer het opnieuw.',

    ],

    'forgot_password' => [
        'title' => 'Wachtwoord opnieuw instellen',
        'intro' => 'Voer uw e-mailadres in. We sturen u een link waarmee u een nieuw wachtwoord kunt kiezen.',
        'action' => 'Link per e-mail sturen',
        'not_arrived' => 'Is de e-mail er na een paar minuten nog niet? Kijk dan in uw spammap.',
        'sent_again' => 'We hebben de e-mail opnieuw verstuurd.',
    ],

    'reset_password' => [
        'action' => 'Wachtwoord opnieuw instellen',
    ],

    'confirm_password' => [
        'intro' => 'Bevestig uw wachtwoord om door te gaan.',
        'action' => 'Bevestigen',
    ],

    'confirm_identity' => [
        'intro' => 'Bevestig voor uw veiligheid dat u het bent: log opnieuw in met een account dat aan uw profiel is gekoppeld.',
        'continue_with' => 'Doorgaan met :provider',
        'mismatch' => 'Aan uw profiel is een ander :provider-account gekoppeld.',
        'no_method' => 'Uw account heeft geen wachtwoord en op dit moment geen andere werkende manier om in te loggen. Stel eerst een wachtwoord in – we sturen u een link per e-mail.',
        'confirmed' => 'Bevestigd. U kunt nu verder.',
    ],

    'verify_email' => [
        'intro' => 'Bedankt voor uw registratie! Open de link in onze e-mail om uw adres te bevestigen. Is de e-mail niet aangekomen, dan kunnen we een nieuwe sturen.',
        'link_sent' => 'Er is een nieuwe bevestigingslink verzonden naar uw huidige e-mailadres.',
        'resend' => 'E-mail opnieuw versturen',
        'confirmed' => 'Uw e-mailadres is bevestigd.',
        'link_expired' => 'Deze bevestigingslink is verlopen. Vraag hieronder een nieuwe aan.',
        'throttled' => 'U kunt over :minutes min. een nieuwe link aanvragen.',
        'notice_changed_address' => 'Bevestig uw nieuwe e-mailadres, :email, om berichten te plaatsen, te reageren, te stemmen en anderen te volgen. Is de e-mail niet aangekomen? Vraag dan een nieuwe link aan.',
    ],

    'social' => [
        'continue_with' => 'Doorgaan met :provider',
        'age_terms' => 'Door verder te gaan bevestigt u dat u 18 jaar of ouder bent en akkoord gaat met de :terms en het :privacy.',
        'unavailable' => 'Inloggen met :provider is momenteel niet beschikbaar.',
        'unavailable_notice' => 'Inloggen met :provider is uitgeschakeld. Logde u eerder in met :provider? Stel dan een wachtwoord in voor uw account – we sturen u een link per e-mail.',
        'unavailable_set_password' => 'Wachtwoord instellen',
        'cancelled' => 'Inloggen met :provider is geannuleerd. Probeer het opnieuw.',
        'failed' => 'Inloggen met :provider is niet gelukt. Probeer het opnieuw.',
        'expired' => 'Inloggen met :provider duurde te lang. Begin opnieuw.',
        'email_missing' => 'Uw :provider-account heeft geen e-mailadres gedeeld en kan daarom niet worden gebruikt om in te loggen.',
        'email_taken' => 'Het e-mailadres van dit :provider-account hoort bij een ander :site-account. Log in op dat account om :provider daar te koppelen.',
        'link_expired' => 'Uw sessie voor het koppelen van het account is verlopen of gewijzigd. Koppel het account opnieuw.',
        'already_signed_in' => 'U bent al ingelogd. Wilt u ook met :provider inloggen? Koppel :provider dan onder “Gekoppelde accounts”.',
        'already_linked' => 'Dit :provider-account is al aan een ander account gekoppeld.',
        'provider_already_linked' => 'Uw account is al gekoppeld aan een ander :provider-account.',
        'pending_link' => 'Er bestaat al een account met dit e-mailadres. Log in zoals u dat eerder deed – met uw wachtwoord of met een ander socialemedia-account – en uw :provider-account wordt automatisch gekoppeld.',
        'password_removed' => 'Uw e-mailadres is bevestigd via :provider. Een wachtwoord dat voor dit e-mailadres was ingesteld, is verwijderd – u kunt in uw profiel een nieuw wachtwoord instellen.',
        'address_unconfirmed' => 'Bevestig eerst uw e-mailadres en koppel daarna :provider.',
    ],
];
