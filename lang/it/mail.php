<?php

return [
    'greeting' => 'Salve, :name!',
    'salutation' => 'Cordiali saluti, :app',
    'fallback_greeting' => 'Salve!',
    'error_greeting' => 'Qualcosa è andato storto.',
    'rights_reserved' => 'Tutti i diritti riservati.',
    'action_fallback' => 'Se il pulsante «:action» non funziona, copi questo link e lo incolli nel browser:',

    'verify' => [
        'subject' => 'Confermi il suo indirizzo e-mail',
        'line' => 'Confermi il suo indirizzo e-mail per completare la configurazione dell’account.',
        'action' => 'Conferma indirizzo e-mail',
        'expires' => 'Un account non confermato entro :days giorni dalla registrazione viene eliminato.',
        'ignore' => 'Se non ha creato un account, non deve fare nulla.',
    ],

    'reset' => [
        'subject' => 'Reimpostazione della password',
        'line' => 'Abbiamo ricevuto una richiesta di reimpostare la password del suo account.',
        'action' => 'Reimposta password',
        'expire' => 'Questo link per reimpostare la password scadrà tra :count min.',
        'ignore' => 'Se la richiesta non è sua, non deve fare nulla.',
    ],

    'contact' => [
        'subject' => 'Nuovo messaggio dal sito: :subject',
        'heading' => 'Nuovo messaggio dal modulo di contatto',
        'name' => 'Nome',
        'email' => 'E-mail',
        'message_subject' => 'Oggetto',
        'body' => 'Messaggio',
    ],

    'challenge_prize' => [
        'subject' => 'Il suo premio da :site è pronto',
        'line' => 'Ben fatto! Ha completato la sfida «:challenge». Ecco il suo premio:',
        'action' => 'Vedi il premio',
    ],
    'email_changed' => [
        'subject' => 'L’indirizzo e-mail del suo account :site è stato modificato',
        'line' => 'L’indirizzo e-mail del suo account :site è stato modificato in :email.',
        'not_you' => 'Se non ha richiesto questa modifica, acceda e ripristini subito l’indirizzo. Se non riesce ad accedere, ci scriva: :contact',
        'action' => 'Apri il profilo',
    ],

    'social' => [
        'account' => 'Account :provider: :email',
        'action' => 'Controlla gli account collegati',
        'connected' => [
            'subject' => ':provider è stato collegato al suo account',
            'line' => 'Un account :provider è stato collegato al suo account :site. Ora può essere usato per accedere.',
            'not_you' => 'Se non ha richiesto questo collegamento, apra il suo profilo e scolleghi subito quell’account.',
        ],
        'disconnected' => [
            'subject' => ':provider è stato scollegato dal suo account',
            'line' => 'Un account :provider è stato scollegato dal suo account :site. Non può più essere usato per accedere.',
            'not_you' => 'Se non ha richiesto questa modifica, acceda e controlli gli account collegati e la password.',
        ],
    ],
    'set_password' => [
        'subject' => 'Impostazione della password',
        'line' => 'Ha chiesto di impostare una password per il suo account. Una volta impostata, potrà accedere anche con il suo indirizzo e-mail e la password.',
        'action' => 'Imposta una password',
        'expire' => 'Questo link scadrà tra :count min.',
    ],
];
