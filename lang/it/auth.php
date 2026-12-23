<?php

return [
    'failed' => 'E-mail o password errata.',
    'password' => 'Password errata.',
    'throttle' => 'Troppi tentativi. Riprovi tra :seconds secondi.',
    'username_unavailable' => 'Impossibile creare un nome utente univoco. Provi con un nome diverso.',
    'session_ended' => 'La sessione è stata chiusa perché i dati di accesso di questo account sono cambiati. Acceda di nuovo.',

    'prompts' => [
        'no_account' => 'Non ha un account?',
        'have_account' => 'Ha già un account?',
        'remembered_password' => 'Ricorda la password?',
    ],

    'fields' => [
        'name' => 'Nome',
        'username' => 'Nome utente',
        'email' => 'E-mail',
        'password' => 'Password',
        'password_confirmation' => 'Conferma password',
    ],

    'login' => [
        'title' => 'Accedi',
        'action' => 'Accedi',
        'remember' => 'Ricordami',
        'forgot_password' => 'Password dimenticata?',
    ],

    'register' => [
        'title' => 'Registrati',
        'action' => 'Registrati',
        'refused' => 'Non siamo riusciti a completare la registrazione. Riprovi più tardi.',
        'javascript_required' => 'Il controllo di sicurezza non è stato caricato. Attivi JavaScript o ricarichi la pagina per completare la registrazione.',
        'age_terms' => 'Ho almeno 18 anni e accetto i :terms e l’:privacy.',
        'age_terms_required' => 'Confermi di avere almeno 18 anni e di accettare i Termini di utilizzo e l’Informativa sulla privacy.',
        'terms_link' => 'Termini di utilizzo',
        'privacy_link' => 'Informativa sulla privacy',
    ],

    'divider' => 'oppure',

    'email_first' => [

        'continue' => 'Continua',

        'change' => 'Cambia',

        'signs_in_with' => 'Con questa e-mail si accede tramite :provider.',

        'failed' => 'Non siamo riusciti a controllare questa e-mail. Riprovi.',

        'too_many' => 'Troppi tentativi. Attenda un minuto e riprovi.',

    ],

    'forgot_password' => [
        'title' => 'Reimposta password',
        'intro' => 'Inserisca il suo indirizzo e-mail e le invieremo un link per scegliere una nuova password.',
        'action' => 'Inviami un link via e-mail',
        'not_arrived' => 'Se l’e-mail non arriva entro qualche minuto, controlli la cartella dello spam.',
        'sent_again' => 'Abbiamo inviato di nuovo l’e-mail.',
    ],

    'reset_password' => [
        'action' => 'Reimposta password',
    ],

    'confirm_password' => [
        'intro' => 'Confermi la sua password per continuare.',
        'action' => 'Conferma',
    ],

    'confirm_identity' => [
        'intro' => 'Per sicurezza, confermi la sua identità: acceda di nuovo con un account collegato al suo profilo.',
        'continue_with' => 'Continua con :provider',
        'mismatch' => 'Questo account :provider non è quello collegato al suo profilo.',
        'no_method' => 'Il suo account non ha una password né un altro modo di accedere che funzioni in questo momento. Imposti prima una password: le invieremo un link via e-mail.',
        'confirmed' => 'Confermato. Ora può continuare.',
    ],

    'verify_email' => [
        'intro' => 'Grazie per la registrazione! Apra il link che abbiamo inviato al suo indirizzo e-mail per confermarlo. Se l’e-mail non è arrivata, possiamo inviarne un’altra.',
        'link_sent' => 'Abbiamo inviato un nuovo link di conferma al suo indirizzo e-mail attuale.',
        'resend' => 'Invia di nuovo l’e-mail',
        'confirmed' => 'Il suo indirizzo e-mail è confermato.',
        'link_expired' => 'Questo link di conferma è scaduto. Ne richieda uno nuovo qui sotto.',
        'throttled' => 'Potrà richiedere un nuovo link tra :minutes min.',
        'notice_changed_address' => 'Confermi il suo nuovo indirizzo e-mail, :email, per pubblicare, commentare, votare e seguire altre persone. Se non ha un link, ne richieda uno nuovo.',
    ],

    'social' => [
        'continue_with' => 'Continua con :provider',
        'age_terms' => 'Continuando, conferma di avere almeno 18 anni e di accettare i :terms e l’:privacy.',
        'unavailable' => 'L\'accesso con :provider non è al momento disponibile.',
        'unavailable_notice' => 'L’accesso con :provider è disattivato. Se finora accedeva con :provider, imposti una password per il suo account: le invieremo un link via e-mail.',
        'unavailable_set_password' => 'Imposta una password',
        'cancelled' => 'L’accesso con :provider è stato annullato. Riprovi.',
        'failed' => 'Non siamo riusciti a completare l’accesso con :provider. Riprovi.',
        'expired' => 'L’accesso con :provider ha richiesto troppo tempo. Ricominci da capo.',
        'email_missing' => 'Il suo account :provider non ha condiviso un indirizzo e-mail, quindi non può essere usato per accedere.',
        'email_taken' => 'L’indirizzo e-mail di questo account :provider appartiene a un altro account :site. Acceda a quell’account per collegare :provider lì.',
        'link_expired' => 'La sessione di collegamento dell’account è scaduta o è cambiata. Ricominci a collegare l’account.',
        'already_signed_in' => 'Ha già effettuato l’accesso. Per accedere anche con :provider, lo colleghi in «Account collegati».',
        'already_linked' => 'Questo account :provider è già collegato a un altro account.',
        'provider_already_linked' => 'Il suo account è già collegato a un altro account :provider.',
        'pending_link' => 'Esiste già un account con questo indirizzo e-mail. Acceda come ha fatto finora, con la sua password o con un altro account social, e il suo account :provider verrà collegato automaticamente.',
        'password_removed' => 'Il suo indirizzo e-mail è confermato tramite :provider. La password impostata in precedenza per questo indirizzo è stata rimossa: può impostarne una nuova nel suo profilo.',
        'address_unconfirmed' => 'Confermi prima il suo indirizzo e-mail, poi colleghi :provider.',
    ],
];
