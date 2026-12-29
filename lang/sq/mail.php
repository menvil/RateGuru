<?php

return [
    'greeting' => 'Përshëndetje, :name!',
    'salutation' => 'Me respekt, :app',
    'fallback_greeting' => 'Përshëndetje!',
    'error_greeting' => 'Diçka shkoi keq.',
    'rights_reserved' => 'Të gjitha të drejtat e rezervuara.',
    'action_fallback' => 'Nëse butoni „:action“ nuk funksionon, kopjojeni këtë lidhje në shfletuesin tuaj:',

    'verify' => [
        'subject' => 'Konfirmoni adresën tuaj të email-it',
        'line' => 'Konfirmoni adresën tuaj të email-it për të përfunduar konfigurimin e llogarisë.',
        'action' => 'Konfirmo adresën e email-it',
        'expires' => 'Një llogari që nuk konfirmohet brenda :days ditëve nga regjistrimi fshihet.',
        'ignore' => 'Nëse nuk keni krijuar llogari, nuk keni nevojë të bëni asgjë.',
    ],

    'reset' => [
        'subject' => 'Rivendosja e fjalëkalimit',
        'line' => 'Morëm një kërkesë për rivendosjen e fjalëkalimit të llogarisë suaj.',
        'action' => 'Rivendos fjalëkalimin',
        'expire' => 'Kjo lidhje për rivendosjen e fjalëkalimit do të skadojë pas :count min.',
        'ignore' => 'Nëse nuk ishit ju, nuk keni nevojë të bëni asgjë.',
    ],

    'contact' => [
        'subject' => 'Mesazh i ri nga faqja: :subject',
        'heading' => 'Mesazh i ri nga formulari i kontaktit',
        'name' => 'Emri',
        'email' => 'Email-i',
        'message_subject' => 'Subjekti',
        'body' => 'Mesazhi',
    ],

    'challenge_prize' => [
        'subject' => 'Çmimi juaj nga :site është gati',
        'line' => 'Ju lumtë! E kryet sfidën „:challenge“. Ja çmimi juaj:',
        'action' => 'Shiko çmimin',
    ],
    'email_changed' => [
        'subject' => 'Adresa juaj e email-it në :site u ndryshua',
        'line' => 'Adresa e email-it e llogarisë suaj në :site u ndryshua në :email.',
        'not_you' => 'Nëse nuk ishit ju, hyni dhe rikthejeni menjëherë adresën e mëparshme. Nëse nuk mund të hyni, na shkruani: :contact',
        'action' => 'Hap profilin',
    ],

    'social' => [
        'account' => 'Llogaria :provider: :email',
        'action' => 'Shiko llogaritë e lidhura',
        'connected' => [
            'subject' => ':provider u lidh me llogarinë tuaj',
            'line' => 'Një llogari :provider u lidh me llogarinë tuaj :site. Tani mund të përdoret për hyrje.',
            'not_you' => 'Nëse nuk ishit ju, hapni profilin tuaj dhe shkëputeni menjëherë këtë llogari.',
        ],
        'disconnected' => [
            'subject' => ':provider u shkëput nga llogaria juaj',
            'line' => 'Një llogari :provider u shkëput nga llogaria juaj :site. Nuk mund të përdoret më për hyrje.',
            'not_you' => 'Nëse nuk ishit ju, hyni dhe kontrolloni llogaritë e lidhura dhe fjalëkalimin.',
        ],
    ],
    'set_password' => [
        'subject' => 'Vendosja e fjalëkalimit',
        'line' => 'Kërkuat të vendosni një fjalëkalim për llogarinë tuaj. Pas kësaj mund të hyni edhe me email-in dhe fjalëkalimin.',
        'action' => 'Vendos një fjalëkalim',
        'expire' => 'Kjo lidhje do të skadojë pas :count min.',
    ],
];
