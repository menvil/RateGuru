<?php

return [
    'failed' => 'Hindi tumutugma ang mga kredensyal na ito sa aming mga record.',
    'password' => 'Mali ang ibinigay na password.',
    'throttle' => 'Masyadong maraming pagtatangkang mag-log in. Pakisubukang muli pagkalipas ng :seconds segundo.',
    'username_unavailable' => 'Hindi makagawa ng natatanging username. Pakisubukan ang ibang pangalan.',
    'session_ended' => 'Natapos ang iyong session dahil nagbago ang mga detalye sa pag-sign in ng account na ito. Mag-sign in muli.',

    'prompts' => [
        'no_account' => 'Wala ka pang account?',
        'have_account' => 'May account ka na?',
        'remembered_password' => 'Naalala mo na ang iyong password?',
    ],

    'fields' => [
        'name' => 'Pangalan',
        'username' => 'Username',
        'email' => 'Email',
        'password' => 'Password',
        'password_confirmation' => 'Kumpirmahin ang Password',
    ],

    'login' => [
        'title' => 'Mag-log in',
        'action' => 'Mag-log in',
        'remember' => 'Tandaan ako',
        'forgot_password' => 'Nakalimutan ang iyong password?',
    ],

    'register' => [
        'title' => 'Mag-sign up',
        'action' => 'Mag-sign up',
        'refused' => 'Hindi namin natapos ang iyong pagpaparehistro. Subukang muli mamaya.',
        'javascript_required' => 'Hindi na-load ang security check. I-on ang JavaScript o i-reload ang page para matapos ang pagpaparehistro.',
        'age_terms' => 'Ako ay 18 taong gulang o higit pa, at tinatanggap ko ang :terms at ang :privacy.',
        'age_terms_required' => 'Kumpirmahin na ikaw ay 18 taong gulang o higit pa at tinatanggap mo ang Mga Tuntunin ng Paggamit at ang Patakaran sa Privacy.',
        'terms_link' => 'Mga Tuntunin ng Paggamit',
        'privacy_link' => 'Patakaran sa Privacy',
    ],

    'divider' => 'o',

    'email_first' => [

        'continue' => 'Magpatuloy',

        'change' => 'Palitan',

        'signs_in_with' => 'Nagsa-sign in ang email na ito gamit ang :provider.',

        'failed' => 'Hindi namin ma-check ang email na ito. Subukan ulit.',

        'too_many' => 'Masyadong maraming subok. Maghintay ng isang minuto at subukan ulit.',

    ],

    'forgot_password' => [
        'title' => 'I-reset ang password',
        'intro' => 'Nakalimutan ang iyong password? Walang problema. Ibigay lang sa amin ang iyong email address at padadalhan ka namin ng link para i-reset ang password, kung saan makakapili ka ng bago.',
        'action' => 'I-email ang Link para I-reset ang Password',
    ],

    'reset_password' => [
        'action' => 'I-reset ang Password',
    ],

    'confirm_password' => [
        'intro' => 'Ito ay isang secure na bahagi ng application. Pakikumpirma ang iyong password bago magpatuloy.',
        'action' => 'Kumpirmahin',
    ],

    'confirm_identity' => [
        'intro' => 'Para sa iyong seguridad, kumpirmahin na ikaw ito: mag-sign in muli gamit ang account na nakakonekta sa iyong profile.',
        'continue_with' => 'Magpatuloy gamit ang :provider',
        'mismatch' => 'Hindi ang :provider account na iyan ang nakakonekta sa iyong profile.',
        'no_method' => 'Walang password ang iyong account at walang paraan ng pag-sign in na gumagana ngayon. Magtakda muna ng password — padadalhan ka namin ng link sa email.',
        'confirmed' => 'Nakumpirma na. Puwede ka nang magpatuloy.',
    ],

    'verify_email' => [
        'intro' => 'Salamat sa pag-sign up! Bago magsimula, maaari mo bang i-verify ang iyong email address sa pamamagitan ng pag-click sa link na kaka-email lang namin sa iyo? Kung hindi mo natanggap ang email, malugod ka naming padadalhan ng isa pa.',
        'link_sent' => 'Isang bagong confirmation link ang naipadala sa kasalukuyan mong email address.',
        'resend' => 'Ipadalang Muli ang Verification Email',
        'confirmed' => 'Nakumpirma na ang iyong email address.',
        'link_expired' => 'Nag-expire na ang confirmation link na ito. Humiling ng bago sa ibaba.',
        'throttled' => 'Maaari kang humiling ng bagong link pagkalipas ng :minutes min.',
        'notice_changed_address' => 'Kumpirmahin ang bago mong email address, :email, para makapag-post, makapag-comment, makaboto, at makasunod sa iba. Kung wala kang link, humiling ng bago.',
    ],

    'social' => [
        'continue_with' => 'Magpatuloy gamit ang :provider',
        'age_terms' => 'Sa pagpapatuloy, kinukumpirma mong ikaw ay 18 taong gulang o higit pa at tinatanggap mo ang :terms at ang :privacy.',
        'unavailable' => 'Kasalukuyang hindi available ang pag-sign in gamit ang :provider.',
        'unavailable_notice' => 'Naka-off ang pag-sign in gamit ang :provider. Kung dati kang nagsa-sign in gamit ang :provider, magtakda ng password para sa iyong account — padadalhan ka namin ng link sa email.',
        'unavailable_set_password' => 'Magtakda ng password',
        'cancelled' => 'Kinansela ang pag-sign in gamit ang :provider. Pakisubukang muli.',
        'failed' => 'Hindi ka namin ma-sign in gamit ang :provider. Pakisubukang muli.',
        'expired' => 'Nag-expire ang iyong pag-sign in gamit ang :provider bago ito natapos. Magsimulang muli.',
        'email_missing' => 'Hindi nagbahagi ng email address ang iyong :provider account, kaya hindi ito magagamit para mag-sign in.',
        'email_taken' => 'Ang email address ng :provider account na ito ay pag-aari ng ibang :site account. Mag-sign in sa account na iyon para doon ikonekta ang :provider.',
        'link_expired' => 'Nag-expire o nagbago ang session ng pagkonekta ng iyong account. Simulan muli ang pagkonekta ng account.',
        'already_signed_in' => 'Naka-sign in ka na. Para makapag-sign in din gamit ang :provider, ikonekta ito sa ilalim ng Mga nakakonektang account.',
        'already_linked' => 'Nakakonekta na ang :provider account na ito sa ibang account.',
        'provider_already_linked' => 'Nakakonekta na ang iyong account sa ibang :provider account.',
        'pending_link' => 'May account na ang email address na ito. Mag-sign in gaya ng dati — gamit ang iyong password o ibang social account — at awtomatikong makokonekta ang iyong :provider account.',
        'password_removed' => 'Nakumpirma ang iyong email sa pamamagitan ng :provider. Inalis ang password na naitakda para sa email address na ito — maaari kang magtakda ng bago sa iyong profile.',
        'address_unconfirmed' => 'Kumpirmahin muna ang iyong email address, saka ikonekta ang :provider.',
    ],
];
