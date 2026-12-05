<?php

return [
    'failed' => 'Diese Zugangsdaten stimmen nicht mit unseren Daten überein.',
    'password' => 'Das angegebene Passwort ist falsch.',
    'throttle' => 'Zu viele Anmeldeversuche. Bitte versuche es in :seconds Sekunden erneut.',
    'username_unavailable' => 'Es konnte kein eindeutiger Benutzername erstellt werden. Bitte versuche es mit einem anderen Namen.',
    'session_ended' => 'Deine Sitzung wurde beendet, weil sich die Anmeldedaten dieses Kontos geändert haben. Bitte melde dich erneut an.',

    'prompts' => [
        'no_account' => 'Noch kein Konto?',
        'have_account' => 'Du hast bereits ein Konto?',
        'remembered_password' => 'Passwort wieder eingefallen?',
    ],

    'fields' => [
        'name' => 'Name',
        'username' => 'Benutzername',
        'email' => 'E-Mail',
        'password' => 'Passwort',
        'password_confirmation' => 'Passwort bestätigen',
    ],

    'login' => [
        'title' => 'Anmelden',
        'action' => 'Anmelden',
        'remember' => 'Angemeldet bleiben',
        'forgot_password' => 'Passwort vergessen?',
    ],

    'register' => [
        'title' => 'Registrieren',
        'action' => 'Registrieren',
        'refused' => 'Wir konnten deine Registrierung nicht abschließen. Versuche es später noch einmal.',
        'javascript_required' => 'Die Sicherheitsprüfung wurde nicht geladen. Aktiviere JavaScript oder lade die Seite neu, um die Registrierung abzuschließen.',
        'age_terms' => 'Ich bin mindestens 18 Jahre alt und akzeptiere die :terms und die :privacy.',
        'age_terms_required' => 'Bestätige, dass du mindestens 18 Jahre alt bist und die Nutzungsbedingungen und die Datenschutzerklärung akzeptierst.',
        'terms_link' => 'Nutzungsbedingungen',
        'privacy_link' => 'Datenschutzerklärung',
    ],

    'divider' => 'oder',

    'email_first' => [

        'continue' => 'Weiter',

        'change' => 'Ändern',

        'signs_in_with' => 'Diese E-Mail-Adresse meldet sich mit :provider an.',

        'failed' => 'Wir konnten diese E-Mail-Adresse nicht prüfen. Versuch es noch einmal.',

        'too_many' => 'Zu viele Versuche. Warte eine Minute und versuch es dann noch einmal.',

    ],

    'forgot_password' => [
        'title' => 'Passwort zurücksetzen',
        'intro' => 'Passwort vergessen? Kein Problem. Gib einfach deine E-Mail-Adresse an, und wir schicken dir einen Link, mit dem du ein neues Passwort festlegen kannst.',
        'action' => 'Link zum Zurücksetzen senden',
    ],

    'reset_password' => [
        'action' => 'Passwort zurücksetzen',
    ],

    'confirm_password' => [
        'intro' => 'Dies ist ein geschützter Bereich. Bitte bestätige dein Passwort, bevor du fortfährst.',
        'action' => 'Bestätigen',
    ],

    'confirm_identity' => [
        'intro' => 'Zu deiner Sicherheit bestätige bitte, dass du es bist: Melde dich erneut mit einem Konto an, das mit deinem Profil verbunden ist.',
        'continue_with' => 'Weiter mit :provider',
        'mismatch' => 'Dieses :provider-Konto ist nicht das, das mit deinem Profil verbunden ist.',
        'no_method' => 'Dein Konto hat kein Passwort und gerade keine Anmeldung, die funktioniert. Lege zuerst ein Passwort fest – wir schicken dir einen Link per E-Mail.',
        'confirmed' => 'Bestätigt. Du kannst jetzt fortfahren.',
    ],

    'verify_email' => [
        'intro' => 'Danke für deine Registrierung! Bevor es losgeht: Bitte bestätige deine E-Mail-Adresse über den Link, den wir dir gerade geschickt haben. Falls keine E-Mail angekommen ist, senden wir dir gern eine neue.',
        'link_sent' => 'Ein neuer Bestätigungslink wurde an deine aktuelle E-Mail-Adresse gesendet.',
        'resend' => 'Bestätigungs-E-Mail erneut senden',
        'confirmed' => 'Deine E-Mail-Adresse ist bestätigt.',
        'link_expired' => 'Dieser Bestätigungslink ist abgelaufen. Fordere unten einen neuen an.',
        'throttled' => 'Du kannst in :minutes Min. einen neuen Link anfordern.',
        'notice_changed_address' => 'Bestätige deine neue E-Mail-Adresse :email, um Beiträge zu posten, zu kommentieren, abzustimmen und anderen zu folgen. Wenn du keinen Link hast, fordere einen neuen an.',
    ],

    'social' => [
        'continue_with' => 'Weiter mit :provider',
        'age_terms' => 'Wenn du fortfährst, bestätigst du, dass du mindestens 18 Jahre alt bist und die :terms und die :privacy akzeptierst.',
        'unavailable' => 'Die Anmeldung mit :provider ist derzeit nicht verfügbar.',
        'unavailable_notice' => 'Die Anmeldung mit :provider ist deaktiviert. Wenn du dich bisher mit :provider angemeldet hast, lege ein Passwort für dein Konto fest – wir schicken dir dafür einen Link per E-Mail.',
        'unavailable_set_password' => 'Passwort festlegen',
        'cancelled' => 'Die Anmeldung mit :provider wurde abgebrochen. Bitte versuche es erneut.',
        'failed' => 'Wir konnten dich nicht mit :provider anmelden. Bitte versuche es erneut.',
        'expired' => 'Deine Anmeldung mit :provider ist abgelaufen, bevor sie abgeschlossen war. Bitte beginne von vorn.',
        'email_missing' => 'Dein :provider-Konto hat keine E-Mail-Adresse freigegeben und kann daher nicht zur Anmeldung verwendet werden.',
        'email_taken' => 'Die E-Mail-Adresse dieses :provider-Kontos gehört zu einem anderen :site-Konto. Melde dich bei diesem Konto an, um :provider dort zu verbinden.',
        'link_expired' => 'Deine Sitzung zum Verbinden des Kontos ist abgelaufen oder hat sich geändert. Bitte starte die Verbindung erneut.',
        'already_signed_in' => 'Du bist bereits angemeldet. Um dich auch mit :provider anzumelden, verbinde es unter „Verbundene Konten“.',
        'already_linked' => 'Dieses :provider-Konto ist bereits mit einem anderen Konto verbunden.',
        'provider_already_linked' => 'Dein Konto ist bereits mit einem anderen :provider-Konto verbunden.',
        'pending_link' => 'Für diese E-Mail-Adresse gibt es bereits ein Konto. Melde dich so an wie bisher – mit deinem Passwort oder einem anderen Social-Login –, dann wird dein :provider-Konto automatisch verbunden.',
        'password_removed' => 'Deine E-Mail-Adresse ist über :provider bestätigt. Ein zuvor für diese E-Mail-Adresse festgelegtes Passwort wurde entfernt – du kannst in deinem Profil ein neues festlegen.',
        'address_unconfirmed' => 'Bestätige zuerst deine E-Mail-Adresse und verbinde dann :provider.',
    ],
];
