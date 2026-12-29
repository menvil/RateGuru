<?php

return [
    'failed' => 'Mali ang email o password.',
    'password' => 'Mali ang password.',
    'throttle' => 'Masyadong maraming pagtatangka. Subukan ulit pagkalipas ng :seconds segundo.',
    'username_unavailable' => 'Hindi makagawa ng natatanging username. Sumubok ng ibang pangalan.',
    'session_ended' => 'Na-log out ka dahil nagbago ang mga detalye sa pag-log in ng account na ito. Mag-log in ulit.',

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
        'password_confirmation' => 'Kumpirmahin ang password',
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
        'refused' => 'Hindi namin natapos ang iyong pagpaparehistro. Subukan ulit mamaya.',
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

        'signs_in_with' => 'Sa email na ito, :provider ang ginagamit sa pag-log in.',

        'failed' => 'Hindi namin ma-check ang email na ito. Subukan ulit.',

        'too_many' => 'Masyadong maraming pagtatangka. Maghintay ng isang minuto at subukan ulit.',

    ],

    'forgot_password' => [
        'title' => 'I-reset ang password',
        'intro' => 'Ilagay ang iyong email address at padadalhan ka namin ng link para pumili ng bagong password.',
        'action' => 'I-email sa akin ang link',
        'not_arrived' => 'Kung hindi dumating ang email sa loob ng ilang minuto, tingnan ang iyong spam folder.',
        'sent_again' => 'Ipinadala namin ulit ang email.',
    ],

    'reset_password' => [
        'action' => 'I-reset ang password',
    ],

    'confirm_password' => [
        'intro' => 'Kumpirmahin ang iyong password para magpatuloy.',
        'action' => 'Kumpirmahin',
    ],

    'confirm_identity' => [
        'intro' => 'Para sa iyong seguridad, kumpirmahin na ikaw ito: mag-log in ulit gamit ang account na nakakonekta sa iyong profile.',
        'continue_with' => 'Magpatuloy gamit ang :provider',
        'mismatch' => 'Hindi ang :provider account na iyan ang nakakonekta sa iyong profile.',
        'no_method' => 'Walang password ang iyong account at walang ibang paraan ng pag-log in na gumagana ngayon. Magtakda muna ng password — padadalhan ka namin ng link sa email.',
        'confirmed' => 'Nakumpirma na. Puwede ka nang magpatuloy.',
    ],

    'verify_email' => [
        'intro' => 'Salamat sa pag-sign up! Buksan ang link na ipinadala namin sa iyong email address para kumpirmahin ito. Kung hindi dumating ang email, maaari kaming magpadala ng isa pa.',
        'link_sent' => 'Isang bagong confirmation link ang naipadala sa kasalukuyan mong email address.',
        'resend' => 'Ipadala ulit ang email',
        'confirmed' => 'Nakumpirma na ang iyong email address.',
        'link_expired' => 'Nag-expire na ang confirmation link na ito. Humiling ng bago sa ibaba.',
        'throttled' => 'Maaari kang humiling ng bagong link pagkalipas ng :minutes minuto.',
        'notice_changed_address' => 'Kumpirmahin ang bago mong email address, :email, para makapag-post, makapagkomento, makaboto, at masundan ang iba. Kung hindi dumating ang email, humiling ng bagong link.',
    ],

    'social' => [
        'continue_with' => 'Magpatuloy gamit ang :provider',
        'age_terms' => 'Sa pagpapatuloy, kinukumpirma mong ikaw ay 18 taong gulang o higit pa at tinatanggap mo ang :terms at ang :privacy.',
        'unavailable' => 'Kasalukuyang hindi available ang pag-log in gamit ang :provider.',
        'unavailable_notice' => 'Naka-off ang pag-log in gamit ang :provider. Kung dati kang naglo-log in gamit ang :provider, magtakda ng password para sa iyong account — padadalhan ka namin ng link sa email.',
        'unavailable_set_password' => 'Magtakda ng password',
        'cancelled' => 'Kinansela ang pag-log in gamit ang :provider. Subukan ulit.',
        'failed' => 'Hindi ka namin ma-log in gamit ang :provider. Subukan ulit.',
        'expired' => 'Masyadong nagtagal ang pag-log in gamit ang :provider. Magsimula ulit.',
        'email_missing' => 'Hindi nagbahagi ng email address ang iyong :provider account, kaya hindi ito magagamit para mag-log in.',
        'email_taken' => 'Ang email address ng :provider account na ito ay pag-aari ng ibang :site account. Mag-log in sa account na iyon para doon ikonekta ang :provider.',
        'link_expired' => 'Nag-expire o nagbago ang session ng pagkonekta ng iyong account. Simulan muli ang pagkonekta ng account.',
        'already_signed_in' => 'Naka-log in ka na. Para makapag-log in din gamit ang :provider, ikonekta ito sa ilalim ng Mga nakakonektang account.',
        'already_linked' => 'Nakakonekta na ang :provider account na ito sa ibang account.',
        'provider_already_linked' => 'Nakakonekta na ang iyong account sa ibang :provider account.',
        'pending_link' => 'May account na ang email address na ito. Mag-log in gaya ng dati — gamit ang iyong password o ibang social account — at awtomatikong makokonekta ang iyong :provider account.',
        'password_removed' => 'Nakumpirma ang iyong email sa pamamagitan ng :provider. Inalis ang password na naitakda para sa email address na ito — maaari kang magtakda ng bago sa iyong profile.',
        'address_unconfirmed' => 'Kumpirmahin muna ang iyong email address, saka ikonekta ang :provider.',
    ],
];
