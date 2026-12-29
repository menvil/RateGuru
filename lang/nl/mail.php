<?php

return [
    'greeting' => 'Hallo :name!',
    'salutation' => 'Met vriendelijke groet, :app',
    'fallback_greeting' => 'Hallo!',
    'error_greeting' => 'Er is iets misgegaan.',
    'rights_reserved' => 'Alle rechten voorbehouden.',
    'action_fallback' => 'Werkt de knop “:action” niet? Kopieer dan deze link naar uw browser:',

    'verify' => [
        'subject' => 'Bevestig uw e-mailadres',
        'line' => 'Bevestig uw e-mailadres om het instellen van uw account af te ronden.',
        'action' => 'E-mailadres bevestigen',
        'expires' => 'Een account dat niet binnen :days dagen na de registratie is bevestigd, wordt verwijderd.',
        'ignore' => 'Hebt u geen account aangemaakt? Dan hoeft u niets te doen.',
    ],

    'reset' => [
        'subject' => 'Stel uw wachtwoord opnieuw in',
        'line' => 'We hebben een verzoek ontvangen om het wachtwoord van uw account opnieuw in te stellen.',
        'action' => 'Wachtwoord opnieuw instellen',
        'expire' => 'Deze link om uw wachtwoord opnieuw in te stellen is :count min. geldig.',
        'ignore' => 'Was u dit niet? Dan hoeft u niets te doen.',
    ],

    'contact' => [
        'subject' => 'Nieuw bericht via de site: :subject',
        'heading' => 'Nieuw bericht via het contactformulier',
        'name' => 'Naam',
        'email' => 'E-mail',
        'message_subject' => 'Onderwerp',
        'body' => 'Bericht',
    ],

    'challenge_prize' => [
        'subject' => 'Uw prijs van :site staat klaar',
        'line' => 'Goed gedaan! U hebt de uitdaging “:challenge” voltooid. Hier is uw prijs:',
        'action' => 'Prijs bekijken',
    ],
    'email_changed' => [
        'subject' => 'Uw e-mailadres bij :site is gewijzigd',
        'line' => 'Het e-mailadres van uw :site-account is gewijzigd in :email.',
        'not_you' => 'Was u dit niet? Log dan in en zet het oude adres meteen terug. Kunt u niet inloggen, schrijf ons dan: :contact',
        'action' => 'Profiel openen',
    ],

    'social' => [
        'account' => ':provider-account: :email',
        'action' => 'Gekoppelde accounts bekijken',
        'connected' => [
            'subject' => ':provider is gekoppeld aan uw account',
            'line' => 'Er is een :provider-account gekoppeld aan uw :site-account. U kunt het nu gebruiken om in te loggen.',
            'not_you' => 'Was u dit niet? Open dan uw profiel en ontkoppel dat account meteen.',
        ],
        'disconnected' => [
            'subject' => ':provider is ontkoppeld van uw account',
            'line' => 'Er is een :provider-account ontkoppeld van uw :site-account. U kunt het niet meer gebruiken om in te loggen.',
            'not_you' => 'Was u dit niet? Log dan in en controleer uw gekoppelde accounts en uw wachtwoord.',
        ],
    ],
    'set_password' => [
        'subject' => 'Stel uw wachtwoord in',
        'line' => 'U hebt gevraagd om een wachtwoord voor uw account in te stellen. Daarna kunt u ook inloggen met uw e-mailadres en wachtwoord.',
        'action' => 'Wachtwoord instellen',
        'expire' => 'Deze link is :count min. geldig.',
    ],
];
