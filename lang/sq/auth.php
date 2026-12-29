<?php

return [
    'failed' => 'Email-i ose fjalëkalimi është i gabuar.',
    'password' => 'Fjalëkalimi është i gabuar.',
    'throttle' => 'Shumë përpjekje. Provoni sërish pas :seconds sek.',
    'username_unavailable' => 'Nuk u krijua dot një emër përdoruesi unik. Provoni një emër tjetër.',
    'session_ended' => 'Sesioni juaj përfundoi sepse të dhënat e hyrjes së kësaj llogarie ndryshuan. Hyni sërish.',

    'prompts' => [
        'no_account' => 'Nuk keni llogari?',
        'have_account' => 'Keni tashmë llogari?',
        'remembered_password' => 'E kujtuat fjalëkalimin?',
    ],

    'fields' => [
        'name' => 'Emri',
        'username' => 'Emri i përdoruesit',
        'email' => 'Email-i',
        'password' => 'Fjalëkalimi',
        'password_confirmation' => 'Konfirmo fjalëkalimin',
    ],

    'login' => [
        'title' => 'Hyrje',
        'action' => 'Hyr',
        'remember' => 'Më mbaj mend',
        'forgot_password' => 'Harruat fjalëkalimin?',
    ],

    'register' => [
        'title' => 'Regjistrim',
        'action' => 'Regjistrohu',
        'refused' => 'Nuk arritëm ta përfundojmë regjistrimin. Provoni sërish më vonë.',
        'javascript_required' => 'Kontrolli i sigurisë nuk u ngarkua. Aktivizoni JavaScript ose ringarkoni faqen për të përfunduar regjistrimin.',
        'age_terms' => 'Kam mbushur 18 vjeç dhe pranoj :terms dhe :privacy.',
        'age_terms_required' => 'Konfirmoni që keni mbushur 18 vjeç dhe që pranoni Kushtet e përdorimit dhe Politikën e privatësisë.',
        'terms_link' => 'Kushtet e përdorimit',
        'privacy_link' => 'Politikën e privatësisë',
    ],

    'divider' => 'ose',

    'email_first' => [

        'continue' => 'Vazhdo',

        'change' => 'Ndrysho',

        'signs_in_with' => 'Për këtë email, hyni me :provider.',

        'failed' => 'Nuk mundëm ta kontrollonim këtë email. Provoni sërish.',

        'too_many' => 'Shumë përpjekje. Prisni një minutë dhe provoni sërish.',

    ],

    'forgot_password' => [
        'title' => 'Rivendosja e fjalëkalimit',
        'intro' => 'Shkruani adresën tuaj të email-it dhe do t’ju dërgojmë një lidhje për të zgjedhur një fjalëkalim të ri.',
        'action' => 'Më dërgo një lidhje me email',
        'not_arrived' => 'Nëse email-i nuk mbërrin brenda pak minutash, kontrolloni dosjen e postës së padëshiruar.',
        'sent_again' => 'E dërguam sërish email-in.',
    ],

    'reset_password' => [
        'action' => 'Rivendos fjalëkalimin',
    ],

    'confirm_password' => [
        'intro' => 'Konfirmoni fjalëkalimin për të vazhduar.',
        'action' => 'Konfirmo',
    ],

    'confirm_identity' => [
        'intro' => 'Për sigurinë tuaj, konfirmoni që jeni ju: hyni sërish me një llogari të lidhur me profilin tuaj.',
        'continue_with' => 'Vazhdo me :provider',
        'mismatch' => 'Kjo llogari :provider nuk është ajo që është lidhur me profilin tuaj.',
        'no_method' => 'Llogaria juaj nuk ka fjalëkalim dhe as ndonjë mënyrë tjetër hyrjeje që funksionon tani. Fillimisht vendosni një fjalëkalim — do t’ju dërgojmë një lidhje me email.',
        'confirmed' => 'U konfirmua. Tani mund të vazhdoni.',
    ],

    'verify_email' => [
        'intro' => 'Faleminderit për regjistrimin! Hapni lidhjen që dërguam në adresën tuaj të email-it për ta konfirmuar. Nëse email-i nuk ka ardhur, mund të dërgojmë një tjetër.',
        'link_sent' => 'Një lidhje e re konfirmimi u dërgua në adresën tuaj aktuale të email-it.',
        'resend' => 'Dërgo sërish email-in',
        'confirmed' => 'Adresa juaj e email-it u konfirmua.',
        'link_expired' => 'Kjo lidhje konfirmimi ka skaduar. Kërkoni një të re më poshtë.',
        'throttled' => 'Mund të kërkoni një lidhje të re pas :minutes min.',
        'notice_changed_address' => 'Konfirmoni adresën tuaj të re të email-it, :email, që të mund të postoni, komentoni, votoni dhe ndiqni të tjerët. Nëse email-i nuk ka ardhur, kërkoni një lidhje të re.',
    ],

    'social' => [
        'continue_with' => 'Vazhdo me :provider',
        'age_terms' => 'Duke vazhduar, konfirmoni që keni mbushur 18 vjeç dhe pranoni :terms dhe :privacy.',
        'unavailable' => 'Hyrja me :provider nuk është e disponueshme për momentin.',
        'unavailable_notice' => 'Hyrja me :provider është çaktivizuar. Nëse hynit më parë me :provider, vendosni një fjalëkalim për llogarinë tuaj – do t’ju dërgojmë një lidhje me email.',
        'unavailable_set_password' => 'Vendos një fjalëkalim',
        'cancelled' => 'Hyrja me :provider u anulua. Provoni sërish.',
        'failed' => 'Hyrja me :provider nuk u krye. Provoni sërish.',
        'expired' => 'Hyrja me :provider zgjati shumë. Filloni nga e para.',
        'email_missing' => 'Llogaria juaj :provider nuk ndau ndonjë adresë email-i, ndaj nuk mund të përdoret për hyrje.',
        'email_taken' => 'Adresa e email-it e kësaj llogarie :provider i përket një llogarie tjetër :site. Hyni në atë llogari për të lidhur :provider atje.',
        'link_expired' => 'Sesioni i lidhjes së llogarisë skadoi ose ndryshoi. Filloni sërish lidhjen e llogarisë.',
        'already_signed_in' => 'Keni hyrë tashmë. Për të hyrë edhe me :provider, lidheni te „Llogaritë e lidhura“.',
        'already_linked' => 'Kjo llogari :provider është lidhur tashmë me një llogari tjetër.',
        'provider_already_linked' => 'Llogaria juaj është lidhur tashmë me një llogari tjetër :provider.',
        'pending_link' => 'Për këtë adresë email-i ekziston tashmë një llogari. Hyni si më parë – me fjalëkalimin ose me një llogari tjetër sociale – dhe llogaria juaj :provider do të lidhet automatikisht.',
        'password_removed' => 'Email-i juaj është konfirmuar përmes :provider. Fjalëkalimi që ishte vendosur për këtë adresë email-i u hoq – mund të vendosni një të ri te profili juaj.',
        'address_unconfirmed' => 'Fillimisht konfirmoni adresën tuaj të email-it, pastaj lidhni :provider.',
    ],
];
