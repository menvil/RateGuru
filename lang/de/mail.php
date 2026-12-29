<?php

return [
    'greeting' => 'Hallo :name!',
    'salutation' => 'Viele Grüße, :app',
    'fallback_greeting' => 'Hallo!',
    'error_greeting' => 'Etwas ist schiefgelaufen.',
    'rights_reserved' => 'Alle Rechte vorbehalten.',
    'action_fallback' => 'Falls der Button „:action“ nicht funktioniert, kopieren Sie den folgenden Link und fügen Sie ihn in die Adresszeile Ihres Browsers ein:',

    'verify' => [
        'subject' => 'Bestätigen Sie Ihre E-Mail-Adresse',
        'line' => 'Bitte bestätigen Sie Ihre E-Mail-Adresse, um die Einrichtung Ihres Kontos abzuschließen.',
        'action' => 'E-Mail-Adresse bestätigen',
        'expires' => 'Ein Konto, das nicht innerhalb von :days Tagen nach der Registrierung bestätigt wird, wird gelöscht.',
        'ignore' => 'Falls Sie kein Konto erstellt haben, müssen Sie nichts tun.',
    ],

    'reset' => [
        'subject' => 'Setzen Sie Ihr Passwort zurück',
        'line' => 'Wir haben eine Anfrage erhalten, das Passwort Ihres Kontos zurückzusetzen.',
        'action' => 'Passwort zurücksetzen',
        'expire' => 'Der Link zum Zurücksetzen des Passworts ist :count Min. gültig.',
        'ignore' => 'Falls Sie das nicht waren, müssen Sie nichts tun.',
    ],

    'contact' => [
        'subject' => 'Neue Nachricht über das Kontaktformular: :subject',
        'heading' => 'Neue Nachricht über das Kontaktformular',
        'name' => 'Name',
        'email' => 'E-Mail',
        'message_subject' => 'Betreff',
        'body' => 'Nachricht',
    ],

    'challenge_prize' => [
        'subject' => 'Ihr Preis von :site steht bereit',
        'line' => 'Gut gemacht! Sie haben die Challenge „:challenge“ geschafft. Hier ist Ihr Preis:',
        'action' => 'Preis ansehen',
    ],
    'email_changed' => [
        'subject' => 'Ihre E-Mail-Adresse bei :site wurde geändert',
        'line' => 'Die E-Mail-Adresse Ihres :site-Kontos wurde in :email geändert.',
        'not_you' => 'Falls Sie das nicht waren, melden Sie sich an und ändern Sie die Adresse sofort zurück. Falls Sie sich nicht anmelden können, schreiben Sie uns: :contact',
        'action' => 'Profil öffnen',
    ],

    'social' => [
        'account' => ':provider-Konto: :email',
        'action' => 'Verbundene Konten ansehen',
        'connected' => [
            'subject' => ':provider wurde mit Ihrem Konto verbunden',
            'line' => 'Ein :provider-Konto wurde mit Ihrem :site-Konto verbunden. Es kann jetzt zur Anmeldung verwendet werden.',
            'not_you' => 'Falls Sie das nicht waren, öffnen Sie Ihr Profil und trennen Sie die Verbindung sofort.',
        ],
        'disconnected' => [
            'subject' => ':provider wurde von Ihrem Konto getrennt',
            'line' => 'Ein :provider-Konto wurde von Ihrem :site-Konto getrennt. Es kann nicht mehr zur Anmeldung verwendet werden.',
            'not_you' => 'Falls Sie das nicht waren, melden Sie sich an und prüfen Sie Ihre verbundenen Konten und Ihr Passwort.',
        ],
    ],
    'set_password' => [
        'subject' => 'Legen Sie Ihr Passwort fest',
        'line' => 'Sie haben darum gebeten, ein Passwort für Ihr Konto festzulegen. Sobald es festgelegt ist, können Sie sich auch mit Ihrer E-Mail-Adresse und Ihrem Passwort anmelden.',
        'action' => 'Passwort festlegen',
        'expire' => 'Dieser Link ist :count Min. gültig.',
    ],
];
