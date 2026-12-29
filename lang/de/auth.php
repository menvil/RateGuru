<?php

return [
    'failed' => 'E-Mail-Adresse oder Passwort ist falsch.',
    'password' => 'Das Passwort ist falsch.',
    'throttle' => 'Zu viele Versuche. Bitte versuchen Sie es in :seconds Sek. erneut.',
    'username_unavailable' => 'Es konnte kein eindeutiger Benutzername erstellt werden. Bitte versuchen Sie es mit einem anderen Namen.',
    'session_ended' => 'Sie wurden abgemeldet, weil sich die Anmeldedaten dieses Kontos geändert haben. Bitte melden Sie sich erneut an.',

    'prompts' => [
        'no_account' => 'Noch kein Konto?',
        'have_account' => 'Bereits ein Konto?',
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
        'refused' => 'Wir konnten Ihre Registrierung nicht abschließen. Bitte versuchen Sie es später erneut.',
        'javascript_required' => 'Die Sicherheitsprüfung wurde nicht geladen. Aktivieren Sie JavaScript oder laden Sie die Seite neu, um die Registrierung abzuschließen.',
        'age_terms' => 'Ich bin mindestens 18 Jahre alt und akzeptiere die :terms und die :privacy.',
        'age_terms_required' => 'Bestätigen Sie, dass Sie mindestens 18 Jahre alt sind und die Nutzungsbedingungen und die Datenschutzerklärung akzeptieren.',
        'terms_link' => 'Nutzungsbedingungen',
        'privacy_link' => 'Datenschutzerklärung',
    ],

    'divider' => 'oder',

    'email_first' => [

        'continue' => 'Weiter',

        'change' => 'Ändern',

        'signs_in_with' => 'Mit dieser E-Mail-Adresse melden Sie sich über :provider an.',

        'failed' => 'Wir konnten diese E-Mail-Adresse nicht prüfen. Bitte versuchen Sie es erneut.',

        'too_many' => 'Zu viele Versuche. Warten Sie eine Minute und versuchen Sie es dann erneut.',

    ],

    'forgot_password' => [
        'title' => 'Passwort zurücksetzen',
        'intro' => 'Geben Sie Ihre E-Mail-Adresse ein. Wir schicken Ihnen einen Link, mit dem Sie ein neues Passwort festlegen können.',
        'action' => 'Link per E-Mail senden',
        'not_arrived' => 'Falls die E-Mail nicht innerhalb weniger Minuten ankommt, sehen Sie bitte im Spam-Ordner nach.',
        'sent_again' => 'Wir haben die E-Mail erneut gesendet.',
    ],

    'reset_password' => [
        'action' => 'Passwort zurücksetzen',
    ],

    'confirm_password' => [
        'intro' => 'Geben Sie Ihr Passwort ein, um fortzufahren.',
        'action' => 'Bestätigen',
    ],

    'confirm_identity' => [
        'intro' => 'Bestätigen Sie zu Ihrer Sicherheit, dass Sie es sind: Melden Sie sich erneut mit einem Konto an, das mit Ihrem Profil verbunden ist.',
        'continue_with' => 'Weiter mit :provider',
        'mismatch' => 'Dieses :provider-Konto ist nicht das mit Ihrem Profil verbundene.',
        'no_method' => 'Ihr Konto hat kein Passwort, und andere Anmeldemöglichkeiten gibt es zurzeit nicht. Legen Sie zuerst ein Passwort über den Link fest, den wir Ihnen per E-Mail schicken.',
        'confirmed' => 'Bestätigt. Sie können jetzt fortfahren.',
    ],

    'verify_email' => [
        'intro' => 'Danke für Ihre Registrierung! Öffnen Sie den Link in unserer E-Mail, um Ihre Adresse zu bestätigen. Falls die E-Mail nicht angekommen ist, können wir Ihnen eine neue schicken.',
        'link_sent' => 'Ein neuer Bestätigungslink wurde an Ihre aktuelle E-Mail-Adresse gesendet.',
        'resend' => 'E-Mail erneut senden',
        'confirmed' => 'Ihre E-Mail-Adresse ist bestätigt.',
        'link_expired' => 'Dieser Bestätigungslink ist abgelaufen. Fordern Sie unten einen neuen an.',
        'throttled' => 'Sie können in :minutes Min. einen neuen Link anfordern.',
        'notice_changed_address' => 'Bestätigen Sie Ihre neue E-Mail-Adresse :email, um Beiträge zu veröffentlichen, zu kommentieren, abzustimmen und anderen zu folgen. Falls die E-Mail nicht angekommen ist, fordern Sie einen neuen Link an.',
    ],

    'social' => [
        'continue_with' => 'Weiter mit :provider',
        'age_terms' => 'Wenn Sie fortfahren, bestätigen Sie, dass Sie mindestens 18 Jahre alt sind und die :terms und die :privacy akzeptieren.',
        'unavailable' => 'Die Anmeldung mit :provider ist derzeit nicht verfügbar.',
        'unavailable_notice' => 'Die Anmeldung mit :provider ist deaktiviert. Wenn Sie sich bisher mit :provider angemeldet haben, legen Sie ein Passwort für Ihr Konto fest – wir schicken Ihnen dafür einen Link per E-Mail.',
        'unavailable_set_password' => 'Passwort festlegen',
        'cancelled' => 'Die Anmeldung mit :provider wurde abgebrochen. Bitte versuchen Sie es erneut.',
        'failed' => 'Die Anmeldung mit :provider ist fehlgeschlagen. Bitte versuchen Sie es erneut.',
        'expired' => 'Die Anmeldung mit :provider hat zu lange gedauert. Bitte beginnen Sie von vorn.',
        'email_missing' => 'Ihr :provider-Konto hat keine E-Mail-Adresse freigegeben und kann daher nicht zur Anmeldung verwendet werden.',
        'email_taken' => 'Die E-Mail-Adresse dieses :provider-Kontos gehört zu einem anderen :site-Konto. Melden Sie sich bei diesem Konto an, um :provider dort zu verbinden.',
        'link_expired' => 'Ihre Sitzung zum Verbinden des Kontos ist abgelaufen oder hat sich geändert. Bitte verbinden Sie das Konto erneut.',
        'already_signed_in' => 'Sie sind bereits angemeldet. Um sich auch mit :provider anzumelden, verbinden Sie es unter „Verbundene Konten“.',
        'already_linked' => 'Dieses :provider-Konto ist bereits mit einem anderen Konto verbunden.',
        'provider_already_linked' => 'Ihr Konto ist bereits mit einem anderen :provider-Konto verbunden.',
        'pending_link' => 'Für diese E-Mail-Adresse gibt es bereits ein Konto. Melden Sie sich so an wie bisher – mit Ihrem Passwort oder einem anderen Social-Media-Konto –, dann wird Ihr :provider-Konto automatisch verbunden.',
        'password_removed' => 'Ihre E-Mail-Adresse ist über :provider bestätigt. Ein zuvor für diese Adresse festgelegtes Passwort wurde entfernt – Sie können in Ihrem Profil ein neues festlegen.',
        'address_unconfirmed' => 'Bestätigen Sie zuerst Ihre E-Mail-Adresse und verbinden Sie dann :provider.',
    ],
];
