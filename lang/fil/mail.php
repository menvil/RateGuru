<?php

return [
    'greeting' => 'Kumusta, :name!',
    'salutation' => 'Lubos na gumagalang, :app',
    'fallback_greeting' => 'Kumusta!',
    'error_greeting' => 'Nagkaproblema.',
    'rights_reserved' => 'Nakalaan ang lahat ng karapatan.',
    'action_fallback' => 'Kung hindi gumagana ang button na “:action”, kopyahin ang link na ito at i-paste sa address bar ng iyong browser:',

    'verify' => [
        'subject' => 'Kumpirmahin ang iyong email address',
        'line' => 'Kumpirmahin ang iyong email address para matapos ang pag-set up ng iyong account.',
        'action' => 'Kumpirmahin ang email address',
        'expires' => 'Made-delete ang account na hindi nakumpirma sa loob ng :days araw mula nang mag-sign up.',
        'ignore' => 'Kung hindi ka gumawa ng account, wala ka nang kailangang gawin.',
    ],

    'reset' => [
        'subject' => 'I-reset ang iyong password',
        'line' => 'Nakatanggap kami ng request na i-reset ang password ng iyong account.',
        'action' => 'I-reset ang password',
        'expire' => 'Mag-e-expire ang link na ito para i-reset ang password sa loob ng :count minuto.',
        'ignore' => 'Kung hindi ikaw ito, wala ka nang kailangang gawin.',
    ],

    'contact' => [
        'subject' => 'Bagong mensahe mula sa site: :subject',
        'heading' => 'Bagong mensahe mula sa contact form',
        'name' => 'Pangalan',
        'email' => 'Email',
        'message_subject' => 'Paksa',
        'body' => 'Mensahe',
    ],

    'challenge_prize' => [
        'subject' => 'Handa na ang premyo mo mula sa :site',
        'line' => 'Magaling! Natapos mo ang hamong “:challenge”. Narito ang premyo mo:',
        'action' => 'Tingnan ang premyo mo',
    ],
    'email_changed' => [
        'subject' => 'Binago ang iyong email address sa :site',
        'line' => 'Binago ang email address ng iyong :site account. Bagong address: :email.',
        'not_you' => 'Kung hindi ikaw ito, mag-log in at ibalik ito agad. Kung hindi ka makapag-log in, sumulat sa amin: :contact',
        'action' => 'Buksan ang iyong profile',
    ],

    'social' => [
        'account' => 'Account sa :provider: :email',
        'action' => 'Suriin ang mga nakakonektang account',
        'connected' => [
            'subject' => 'Naikonekta ang :provider sa iyong account',
            'line' => 'Isang :provider account ang naikonekta sa iyong :site account. Magagamit na ito ngayon para mag-log in.',
            'not_you' => 'Kung hindi ikaw ito, buksan ang iyong profile at idiskonekta agad ang account na iyon.',
        ],
        'disconnected' => [
            'subject' => 'Nadiskonekta ang :provider sa iyong account',
            'line' => 'Isang :provider account ang nadiskonekta sa iyong :site account. Hindi na ito magagamit para mag-log in.',
            'not_you' => 'Kung hindi ikaw ito, mag-log in at suriin ang iyong mga nakakonektang account at ang iyong password.',
        ],
    ],
    'set_password' => [
        'subject' => 'Itakda ang iyong password',
        'line' => 'Humiling kang magtakda ng password para sa iyong account. Kapag naitakda na ito, makakapag-log in ka rin gamit ang iyong email at password.',
        'action' => 'Magtakda ng password',
        'expire' => 'Mag-e-expire ang link na ito sa loob ng :count minuto.',
    ],
];
