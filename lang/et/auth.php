<?php

return [
    'failed' => 'Vale e-posti aadress või parool.',
    'password' => 'Parool on vale.',
    'throttle' => 'Liiga palju katseid. Proovige uuesti :seconds sekundi pärast.',
    'username_unavailable' => 'Unikaalset kasutajanime ei õnnestunud luua. Proovige mõnda teist nime.',
    'session_ended' => 'Teid logiti välja, sest selle konto sisselogimisandmed muutusid. Logige uuesti sisse.',

    'prompts' => [
        'no_account' => 'Pole veel kontot?',
        'have_account' => 'Kas teil on juba konto?',
        'remembered_password' => 'Meenus parool?',
    ],

    'fields' => [
        'name' => 'Nimi',
        'username' => 'Kasutajanimi',
        'email' => 'E-post',
        'password' => 'Parool',
        'password_confirmation' => 'Kinnita parool',
    ],

    'login' => [
        'title' => 'Logi sisse',
        'action' => 'Logi sisse',
        'remember' => 'Jäta mind meelde',
        'forgot_password' => 'Unustasite parooli?',
    ],

    'register' => [
        'title' => 'Registreeru',
        'action' => 'Registreeru',
        'refused' => 'Registreerimist ei õnnestunud lõpetada. Proovige hiljem uuesti.',
        'javascript_required' => 'Turvakontrolli ei õnnestunud laadida. Registreerimise lõpetamiseks lülitage JavaScript sisse või laadige leht uuesti.',
        'age_terms' => 'Olen vähemalt 18-aastane ja nõustun :terms ja :privacy.',
        'age_terms_required' => 'Kinnitage, et olete vähemalt 18-aastane ja nõustute kasutustingimuste ja privaatsuspoliitikaga.',
        'terms_link' => 'kasutustingimustega',
        'privacy_link' => 'privaatsuspoliitikaga',
    ],

    'divider' => 'või',

    'email_first' => [

        'continue' => 'Jätka',

        'change' => 'Muuda',

        'signs_in_with' => 'Selle e-posti aadressiga logitakse sisse teenuse :provider kaudu.',

        'failed' => 'Seda e-posti aadressi ei õnnestunud kontrollida. Proovige uuesti.',

        'too_many' => 'Liiga palju katseid. Oodake minut ja proovige uuesti.',

    ],

    'forgot_password' => [
        'title' => 'Parooli lähtestamine',
        'intro' => 'Sisestage oma e-posti aadress ja me saadame teile lingi, mille kaudu saate valida uue parooli.',
        'action' => 'Saada mulle link',
        'not_arrived' => 'Kui e-kiri mõne minuti jooksul ei saabu, vaadake rämpsposti kausta.',
        'sent_again' => 'Saatsime e-kirja uuesti.',
    ],

    'reset_password' => [
        'action' => 'Lähtesta parool',
    ],

    'confirm_password' => [
        'intro' => 'Jätkamiseks kinnitage oma parool.',
        'action' => 'Kinnita',
    ],

    'confirm_identity' => [
        'intro' => 'Turvalisuse huvides kinnitage, et see olete teie: logige uuesti sisse kontoga, mis on teie profiiliga ühendatud.',
        'continue_with' => 'Jätka teenusega :provider',
        'mismatch' => 'Teie profiiliga on ühendatud teine :provider konto.',
        'no_method' => 'Teie kontol pole parooli ega muud sisselogimisviisi, mis praegu töötaks. Määrake esmalt parool – saadame teile lingi e-postiga.',
        'confirmed' => 'Kinnitatud. Võite nüüd jätkata.',
    ],

    'verify_email' => [
        'intro' => 'Täname registreerumast! Avage link, mille saatsime teie e-posti aadressile, et see kinnitada. Kui e-kiri pole kohale jõudnud, saame saata uue.',
        'link_sent' => 'Teie praegusele e-posti aadressile saadeti uus kinnituslink.',
        'resend' => 'Saada e-kiri uuesti',
        'confirmed' => 'Teie e-posti aadress on kinnitatud.',
        'link_expired' => 'See kinnituslink on aegunud. Küsige allpool uus.',
        'throttled' => 'Uue lingi saate küsida :minutes min pärast.',
        'notice_changed_address' => 'Kinnitage oma uus e-posti aadress :email, et saaksite postitada, kommenteerida, hääletada ja teisi jälgida. Kui e-kiri pole kohale jõudnud, küsige uus link.',
    ],

    'social' => [
        'continue_with' => 'Jätka teenusega :provider',
        'age_terms' => 'Jätkates kinnitate, et olete vähemalt 18-aastane ja nõustute :terms ja :privacy.',
        'unavailable' => 'Sisselogimine teenusega :provider pole praegu saadaval.',
        'unavailable_notice' => 'Sisselogimine teenusega :provider on välja lülitatud. Kui logisite varem sisse teenusega :provider, määrake oma kontole parool – saadame teile e-postiga lingi.',
        'unavailable_set_password' => 'Määra parool',
        'cancelled' => 'Sisselogimine teenusega :provider katkestati. Proovige uuesti.',
        'failed' => 'Sisselogimine teenusega :provider ebaõnnestus. Proovige uuesti.',
        'expired' => 'Sisselogimine teenusega :provider võttis liiga kaua aega. Alustage uuesti.',
        'email_missing' => 'Teie :provider konto ei jaganud e-posti aadressi, seega ei saa seda sisselogimiseks kasutada.',
        'email_taken' => 'Selle :provider konto e-posti aadress kuulub teisele :site kontole. Logige sellele kontole sisse ja ühendage :provider seal.',
        'link_expired' => 'Konto ühendamise seanss aegus või muutus. Alustage konto ühendamist uuesti.',
        'already_signed_in' => 'Olete juba sisse logitud. Et logida sisse ka teenusega :provider, ühendage see jaotises „Ühendatud kontod“.',
        'already_linked' => 'See :provider konto on juba ühendatud teise kontoga.',
        'provider_already_linked' => 'Teie konto on juba ühendatud teise :provider kontoga.',
        'pending_link' => 'Selle e-posti aadressiga konto on juba olemas. Logige sisse samamoodi nagu varem – parooliga või mõne teise sotsiaalmeedia kontoga – ja teie :provider konto ühendatakse automaatselt.',
        'password_removed' => 'Teie e-post on kinnitatud teenuse :provider kaudu. Sellele e-posti aadressile varem määratud parool eemaldati – uue saate määrata oma profiilis.',
        'address_unconfirmed' => 'Kinnitage esmalt oma e-posti aadress ja seejärel ühendage :provider.',
    ],
];
