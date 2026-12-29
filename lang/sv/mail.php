<?php

return [
    'greeting' => 'Hej :name!',
    'salutation' => 'Vänliga hälsningar, :app',
    'fallback_greeting' => 'Hej!',
    'error_greeting' => 'Något gick fel.',
    'rights_reserved' => 'Alla rättigheter förbehållna.',
    'action_fallback' => 'Om knappen ”:action” inte fungerar kan du kopiera den här länken till din webbläsare:',

    'verify' => [
        'subject' => 'Bekräfta din e-postadress',
        'line' => 'Bekräfta din e-postadress för att slutföra registreringen.',
        'action' => 'Bekräfta e-postadress',
        'expires' => 'Ett konto som inte bekräftas inom :days dagar efter registreringen raderas.',
        'ignore' => 'Om du inte har skapat något konto behöver du inte göra något.',
    ],

    'reset' => [
        'subject' => 'Återställ ditt lösenord',
        'line' => 'Vi har tagit emot en begäran om att återställa lösenordet för ditt konto.',
        'action' => 'Återställ lösenord',
        'expire' => 'Länken för att återställa lösenordet slutar gälla om :count minuter.',
        'ignore' => 'Om det inte var du behöver du inte göra något.',
    ],

    'contact' => [
        'subject' => 'Nytt meddelande från webbplatsen: :subject',
        'heading' => 'Nytt meddelande via kontaktformuläret',
        'name' => 'Namn',
        'email' => 'E-post',
        'message_subject' => 'Ämne',
        'body' => 'Meddelande',
    ],

    'challenge_prize' => [
        'subject' => 'Ditt pris från :site är klart',
        'line' => 'Bra jobbat! Du klarade utmaningen ”:challenge”. Här är ditt pris:',
        'action' => 'Se ditt pris',
    ],
    'email_changed' => [
        'subject' => 'Din e-postadress på :site har ändrats',
        'line' => 'E-postadressen för ditt :site-konto har ändrats till :email.',
        'not_you' => 'Om det inte var du, logga in och ändra tillbaka den direkt. Om du inte kan logga in, skriv till oss: :contact',
        'action' => 'Öppna din profil',
    ],

    'social' => [
        'account' => ':provider-konto: :email',
        'action' => 'Granska kopplade konton',
        'connected' => [
            'subject' => ':provider har kopplats till ditt konto',
            'line' => 'Ett :provider-konto har kopplats till ditt :site-konto. Det kan nu användas för att logga in.',
            'not_you' => 'Om det inte var du, öppna din profil och koppla bort det kontot direkt.',
        ],
        'disconnected' => [
            'subject' => ':provider har kopplats bort från ditt konto',
            'line' => 'Ett :provider-konto har kopplats bort från ditt :site-konto. Det kan inte längre användas för att logga in.',
            'not_you' => 'Om det inte var du, logga in och kontrollera dina kopplade konton och ditt lösenord.',
        ],
    ],
    'set_password' => [
        'subject' => 'Ange ett lösenord för ditt konto',
        'line' => 'Du har bett om att få ange ett lösenord för ditt konto. Därefter kan du även logga in med din e-postadress och ditt lösenord.',
        'action' => 'Ange ett lösenord',
        'expire' => 'Länken slutar gälla om :count minuter.',
    ],
];
