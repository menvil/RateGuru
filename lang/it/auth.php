<?php

return [
    'failed' => 'Queste credenziali non corrispondono ai nostri dati.',
    'password' => 'La password inserita non è corretta.',
    'throttle' => 'Troppi tentativi di accesso. Riprova tra :seconds secondi.',
    'username_unavailable' => 'Impossibile creare un nome utente univoco. Prova con un nome diverso.',
    'session_ended' => 'La tua sessione è terminata perché i dati di accesso di questo account sono cambiati. Accedi di nuovo.',

    'prompts' => [
        'no_account' => 'Non hai un account?',
        'have_account' => 'Hai già un account?',
        'remembered_password' => 'Ricordi la password?',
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
        'forgot_password' => 'Hai dimenticato la password?',
    ],

    'register' => [
        'title' => 'Registrati',
        'action' => 'Registrati',
        'refused' => 'Non siamo riusciti a completare la registrazione. Riprova più tardi.',
        'javascript_required' => 'Il controllo di sicurezza non è stato caricato. Attiva JavaScript o ricarica la pagina per completare la registrazione.',
        'age_terms' => 'Ho almeno 18 anni e accetto i :terms e l’:privacy.',
        'age_terms_required' => 'Conferma di avere almeno 18 anni e di accettare i Termini di utilizzo e l’Informativa sulla privacy.',
        'terms_link' => 'Termini di utilizzo',
        'privacy_link' => 'Informativa sulla privacy',
    ],

    'divider' => 'oppure',

    'email_first' => [

        'continue' => 'Continua',

        'change' => 'Cambia',

        'signs_in_with' => 'Questa e-mail accede con :provider.',

        'failed' => 'Non siamo riusciti a controllare questa e-mail. Riprova.',

        'too_many' => 'Troppi tentativi. Attendi un minuto e riprova.',

    ],

    'forgot_password' => [
        'title' => 'Reimposta la password',
        'intro' => 'Hai dimenticato la password? Nessun problema. Indicaci il tuo indirizzo e-mail e ti invieremo un link per reimpostare la password e sceglierne una nuova.',
        'action' => 'Invia link per reimpostare la password',
    ],

    'reset_password' => [
        'action' => 'Reimposta password',
    ],

    'confirm_password' => [
        'intro' => 'Questa è un\'area protetta dell\'applicazione. Conferma la tua password prima di continuare.',
        'action' => 'Conferma',
    ],

    'confirm_identity' => [
        'intro' => 'Per la tua sicurezza, conferma che sei tu: accedi di nuovo con un account collegato al tuo profilo.',
        'continue_with' => 'Continua con :provider',
        'mismatch' => 'Questo account :provider non è quello collegato al tuo profilo.',
        'no_method' => 'Il tuo account non ha una password né un metodo di accesso che funzioni in questo momento. Imposta prima una password: ti invieremo un link via e-mail.',
        'confirmed' => 'Confermato. Ora puoi continuare.',
    ],

    'verify_email' => [
        'intro' => 'Grazie per esserti registrato! Prima di iniziare, puoi verificare il tuo indirizzo e-mail facendo clic sul link che ti abbiamo appena inviato? Se non hai ricevuto l\'e-mail, te ne invieremo volentieri un\'altra.',
        'link_sent' => 'Un nuovo link di conferma è stato inviato al tuo indirizzo e-mail attuale.',
        'resend' => 'Invia di nuovo l\'e-mail di verifica',
        'confirmed' => 'Il tuo indirizzo e-mail è confermato.',
        'link_expired' => 'Questo link di conferma è scaduto. Richiedine uno nuovo qui sotto.',
        'throttled' => 'Potrai richiedere un nuovo link tra :minutes min.',
        'notice_changed_address' => 'Conferma il tuo nuovo indirizzo e-mail, :email, per pubblicare, commentare, votare e seguire altre persone. Se non hai un link, richiedine uno nuovo.',
    ],

    'social' => [
        'continue_with' => 'Continua con :provider',
        'age_terms' => 'Continuando, confermi di avere almeno 18 anni e di accettare i :terms e l’:privacy.',
        'unavailable' => 'L\'accesso con :provider non è al momento disponibile.',
        'unavailable_notice' => 'L\'accesso con :provider è disattivato. Se finora accedevi con :provider, imposta una password per il tuo account: ti invieremo un link via e-mail.',
        'unavailable_set_password' => 'Imposta una password',
        'cancelled' => 'L\'accesso con :provider è stato annullato. Riprova.',
        'failed' => 'Non siamo riusciti a farti accedere con :provider. Riprova.',
        'expired' => 'Il tuo accesso con :provider è scaduto prima di essere completato. Ricomincia da capo.',
        'email_missing' => 'Il tuo account :provider non ha condiviso un indirizzo e-mail, quindi non può essere usato per accedere.',
        'email_taken' => 'L\'indirizzo e-mail di questo account :provider appartiene a un altro account :site. Accedi a quell\'account per collegare :provider lì.',
        'link_expired' => 'La sessione di collegamento dell\'account è scaduta o è cambiata. Ricomincia a collegare l\'account.',
        'already_signed_in' => 'Hai già effettuato l\'accesso. Per accedere anche con :provider, collegalo in «Account collegati».',
        'already_linked' => 'Questo account :provider è già collegato a un altro account.',
        'provider_already_linked' => 'Il tuo account è già collegato a un altro account :provider.',
        'pending_link' => 'Esiste già un account con questo indirizzo e-mail. Accedi come hai fatto finora, con la tua password o con un altro account social, e il tuo account :provider verrà collegato automaticamente.',
        'password_removed' => 'Il tuo indirizzo e-mail è confermato tramite :provider. La password impostata in precedenza per questo indirizzo e-mail è stata rimossa: puoi impostarne una nuova nel tuo profilo.',
        'address_unconfirmed' => 'Verifica prima il tuo indirizzo e-mail, poi collega :provider.',
    ],
];
