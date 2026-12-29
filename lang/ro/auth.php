<?php

return [
    'failed' => 'E-mail sau parolă greșită.',
    'password' => 'Parolă greșită.',
    'throttle' => 'Prea multe încercări. Încercați din nou peste :seconds s.',
    'username_unavailable' => 'Nu s-a putut crea un nume de utilizator unic. Încercați alt nume.',
    'session_ended' => 'Sesiunea s-a încheiat deoarece datele de autentificare ale acestui cont s-au schimbat. Autentificați-vă din nou.',

    'prompts' => [
        'no_account' => 'Nu aveți cont?',
        'have_account' => 'Aveți deja cont?',
        'remembered_password' => 'V-ați amintit parola?',
    ],

    'fields' => [
        'name' => 'Nume',
        'username' => 'Nume de utilizator',
        'email' => 'E-mail',
        'password' => 'Parolă',
        'password_confirmation' => 'Confirmați parola',
    ],

    'login' => [
        'title' => 'Autentificare',
        'action' => 'Autentificați-vă',
        'remember' => 'Țineți-mă minte',
        'forgot_password' => 'Ați uitat parola?',
    ],

    'register' => [
        'title' => 'Înregistrare',
        'action' => 'Înregistrați-vă',
        'refused' => 'Nu am putut finaliza înregistrarea. Încercați din nou mai târziu.',
        'javascript_required' => 'Verificarea de securitate nu s-a încărcat. Activați JavaScript sau reîncărcați pagina pentru a finaliza înregistrarea.',
        'age_terms' => 'Am 18 ani sau mai mult și accept :terms și :privacy.',
        'age_terms_required' => 'Confirmați că aveți 18 ani sau mai mult și că acceptați Termenii de utilizare și Politica de confidențialitate.',
        'terms_link' => 'Termenii de utilizare',
        'privacy_link' => 'Politica de confidențialitate',
    ],

    'divider' => 'sau',

    'email_first' => [

        'continue' => 'Continuați',

        'change' => 'Schimbați',

        'signs_in_with' => 'Cu acest e-mail autentificarea se face prin :provider.',

        'failed' => 'Nu am putut verifica acest e-mail. Încercați din nou.',

        'too_many' => 'Prea multe încercări. Așteptați un minut și încercați din nou.',

    ],

    'forgot_password' => [
        'title' => 'Resetarea parolei',
        'intro' => 'Introduceți adresa de e-mail și vă vom trimite un link pentru a alege o parolă nouă.',
        'action' => 'Trimiteți-mi un link',
        'not_arrived' => 'Dacă e-mailul nu ajunge în câteva minute, verificați dosarul Spam.',
        'sent_again' => 'Am trimis din nou e-mailul.',
    ],

    'reset_password' => [
        'action' => 'Resetați parola',
    ],

    'confirm_password' => [
        'intro' => 'Confirmați parola pentru a continua.',
        'action' => 'Confirmați',
    ],

    'confirm_identity' => [
        'intro' => 'Pentru siguranță, confirmați-vă identitatea: autentificați-vă din nou cu un cont conectat la profil.',
        'continue_with' => 'Continuați cu :provider',
        'mismatch' => 'Acel cont :provider nu este cel conectat la profilul dumneavoastră.',
        'no_method' => 'Contul nu are parolă și nici altă metodă de autentificare care să funcționeze acum. Setați mai întâi o parolă — vă trimitem un link pe e-mail.',
        'confirmed' => 'Confirmat. Acum puteți continua.',
    ],

    'verify_email' => [
        'intro' => 'Mulțumim pentru înregistrare! Deschideți linkul trimis pe e-mail pentru a confirma adresa. Dacă e-mailul nu a ajuns, putem trimite altul.',
        'link_sent' => 'Am trimis un nou link de confirmare la adresa de e-mail actuală.',
        'resend' => 'Trimiteți din nou e-mailul',
        'confirmed' => 'Adresa de e-mail este confirmată.',
        'link_expired' => 'Acest link de confirmare a expirat. Solicitați unul nou mai jos.',
        'throttled' => 'Puteți solicita un link nou peste :minutes min.',
        'notice_changed_address' => 'Confirmați noua adresă de e-mail, :email, ca să puteți publica, comenta, vota și urmări alți utilizatori. Dacă e-mailul nu a ajuns, solicitați un link nou.',
    ],

    'social' => [
        'continue_with' => 'Continuați cu :provider',
        'age_terms' => 'Continuând, confirmați că aveți 18 ani sau mai mult și că acceptați :terms și :privacy.',
        'unavailable' => 'Autentificarea cu :provider nu este disponibilă momentan.',
        'unavailable_notice' => 'Autentificarea cu :provider este dezactivată. Dacă până acum vă autentificați cu :provider, setați o parolă pentru cont – vă vom trimite un link pe e-mail.',
        'unavailable_set_password' => 'Setați o parolă',
        'cancelled' => 'Autentificarea cu :provider a fost anulată. Încercați din nou.',
        'failed' => 'Nu v-am putut autentifica cu :provider. Încercați din nou.',
        'expired' => 'Autentificarea cu :provider a durat prea mult. Începeți din nou.',
        'email_missing' => 'Contul :provider nu a partajat o adresă de e-mail, așa că nu poate fi folosit pentru autentificare.',
        'email_taken' => 'Adresa de e-mail a acestui cont :provider aparține altui cont :site. Autentificați-vă în acel cont pentru a conecta :provider acolo.',
        'link_expired' => 'Sesiunea de conectare a contului a expirat sau s-a schimbat. Începeți din nou conectarea contului.',
        'already_signed_in' => 'V-ați autentificat deja. Pentru a vă autentifica și cu :provider, conectați-l din „Conturi conectate”.',
        'already_linked' => 'Acest cont :provider este deja conectat la un alt cont.',
        'provider_already_linked' => 'Contul dumneavoastră este deja conectat la un alt cont :provider.',
        'pending_link' => 'Există deja un cont pentru această adresă de e-mail. Autentificați-vă ca înainte – cu parola sau cu un alt cont social – și contul :provider va fi conectat automat.',
        'password_removed' => 'Adresa de e-mail este confirmată prin :provider. Parola setată anterior pentru această adresă a fost eliminată – puteți seta una nouă în profil.',
        'address_unconfirmed' => 'Confirmați mai întâi adresa de e-mail, apoi conectați :provider.',
    ],
];
