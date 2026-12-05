<?php

return [
    'failed' => 'Aceste date de autentificare nu se potrivesc cu înregistrările noastre.',
    'password' => 'Parola introdusă este incorectă.',
    'throttle' => 'Prea multe încercări de autentificare. Încearcă din nou peste :seconds secunde.',
    'username_unavailable' => 'Nu s-a putut crea un nume de utilizator unic. Încearcă un alt nume.',
    'session_ended' => 'Sesiunea ta s-a încheiat deoarece datele de autentificare ale acestui cont s-au schimbat. Autentifică-te din nou.',

    'prompts' => [
        'no_account' => 'Nu ai cont?',
        'have_account' => 'Ai deja cont?',
        'remembered_password' => 'Ți-ai amintit parola?',
    ],

    'fields' => [
        'name' => 'Nume',
        'username' => 'Nume de utilizator',
        'email' => 'E-mail',
        'password' => 'Parolă',
        'password_confirmation' => 'Confirmă parola',
    ],

    'login' => [
        'title' => 'Autentificare',
        'action' => 'Autentifică-te',
        'remember' => 'Ține-mă minte',
        'forgot_password' => 'Ai uitat parola?',
    ],

    'register' => [
        'title' => 'Înregistrare',
        'action' => 'Înregistrează-te',
        'refused' => 'Nu am putut finaliza înregistrarea ta. Încearcă din nou mai târziu.',
        'javascript_required' => 'Verificarea de securitate nu s-a încărcat. Activează JavaScript sau reîncarcă pagina pentru a finaliza înregistrarea.',
        'age_terms' => 'Am 18 ani sau mai mult și accept :terms și :privacy.',
        'age_terms_required' => 'Confirmă că ai 18 ani sau mai mult și accepți Termenii de utilizare și Politica de confidențialitate.',
        'terms_link' => 'Termenii de utilizare',
        'privacy_link' => 'Politica de confidențialitate',
    ],

    'divider' => 'sau',

    'email_first' => [

        'continue' => 'Continuă',

        'change' => 'Schimbă',

        'signs_in_with' => 'Acest e-mail se conectează cu :provider.',

        'failed' => 'Nu am putut verifica acest e-mail. Încearcă din nou.',

        'too_many' => 'Prea multe încercări. Așteaptă un minut și încearcă din nou.',

    ],

    'forgot_password' => [
        'title' => 'Resetare parolă',
        'intro' => 'Ai uitat parola? Nicio problemă. Spune-ne adresa ta de e-mail și îți vom trimite un link de resetare a parolei, cu care îți poți alege una nouă.',
        'action' => 'Trimite linkul de resetare a parolei',
    ],

    'reset_password' => [
        'action' => 'Resetează parola',
    ],

    'confirm_password' => [
        'intro' => 'Aceasta este o zonă securizată a aplicației. Confirmă-ți parola înainte de a continua.',
        'action' => 'Confirmă',
    ],

    'confirm_identity' => [
        'intro' => 'Pentru siguranța ta, confirmă că ești tu: autentifică-te din nou cu un cont conectat la profilul tău.',
        'continue_with' => 'Continuă cu :provider',
        'mismatch' => 'Acel cont :provider nu este cel conectat la profilul tău.',
        'no_method' => 'Contul tău nu are parolă și nici o metodă de autentificare care să funcționeze acum. Setează mai întâi o parolă — îți trimitem un link pe e-mail.',
        'confirmed' => 'Confirmat. Acum poți continua.',
    ],

    'verify_email' => [
        'intro' => 'Mulțumim că te-ai înregistrat! Înainte de a începe, te rugăm să îți confirmi adresa de e-mail accesând linkul pe care tocmai ți l-am trimis. Dacă nu ai primit e-mailul, îți vom trimite cu plăcere altul.',
        'link_sent' => 'Un nou link de confirmare a fost trimis la adresa ta de e-mail actuală.',
        'resend' => 'Retrimite e-mailul de confirmare',
        'confirmed' => 'Adresa ta de e-mail este confirmată.',
        'link_expired' => 'Acest link de confirmare a expirat. Solicită unul nou mai jos.',
        'throttled' => 'Poți solicita un link nou peste :minutes min.',
        'notice_changed_address' => 'Confirmă-ți noua adresă de e-mail, :email, ca să poți publica, comenta, vota și urmări alți utilizatori. Dacă nu ai un link, solicită unul nou.',
    ],

    'social' => [
        'continue_with' => 'Continuă cu :provider',
        'age_terms' => 'Continuând, confirmi că ai 18 ani sau mai mult și accepți :terms și :privacy.',
        'unavailable' => 'Autentificarea cu :provider nu este disponibilă momentan.',
        'unavailable_notice' => 'Autentificarea cu :provider este dezactivată. Dacă te autentificai cu :provider, setează o parolă pentru contul tău – îți vom trimite un link pe e-mail.',
        'unavailable_set_password' => 'Setează o parolă',
        'cancelled' => 'Autentificarea cu :provider a fost anulată. Încearcă din nou.',
        'failed' => 'Nu te-am putut autentifica cu :provider. Încearcă din nou.',
        'expired' => 'Autentificarea cu :provider a expirat înainte de a se finaliza. Începe din nou.',
        'email_missing' => 'Contul tău :provider nu a partajat o adresă de e-mail, așa că nu poate fi folosit pentru autentificare.',
        'email_taken' => 'Adresa de e-mail a acestui cont :provider aparține altui cont :site. Autentifică-te în acel cont pentru a conecta :provider acolo.',
        'link_expired' => 'Sesiunea de conectare a contului a expirat sau s-a schimbat. Începe din nou conectarea contului.',
        'already_signed_in' => 'Ești deja autentificat. Pentru a te autentifica și cu :provider, conectează-l din „Conturi conectate”.',
        'already_linked' => 'Acest cont :provider este deja conectat la un alt cont.',
        'provider_already_linked' => 'Contul tău este deja conectat la un alt cont :provider.',
        'pending_link' => 'Există deja un cont pentru această adresă de e-mail. Autentifică-te ca înainte – cu parola sau cu un alt cont social – și contul tău :provider va fi conectat automat.',
        'password_removed' => 'Adresa ta de e-mail este confirmată prin :provider. O parolă care fusese setată pentru această adresă de e-mail a fost eliminată – poți seta una nouă în profilul tău.',
        'address_unconfirmed' => 'Confirmă mai întâi adresa de e-mail, apoi conectează :provider.',
    ],
];
