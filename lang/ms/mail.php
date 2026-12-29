<?php

return [
    'greeting' => 'Helo, :name!',
    'salutation' => 'Salam hormat, :app',
    'fallback_greeting' => 'Helo!',
    'error_greeting' => 'Ada sesuatu yang tidak beres.',
    'rights_reserved' => 'Hak cipta terpelihara.',
    'action_fallback' => 'Jika butang “:action” tidak berfungsi, salin pautan ini dan tampal pada bar alamat pelayar anda:',

    'verify' => [
        'subject' => 'Sahkan alamat e-mel anda',
        'line' => 'Sila sahkan alamat e-mel anda untuk melengkapkan persediaan akaun anda.',
        'action' => 'Sahkan alamat e-mel',
        'expires' => 'Akaun yang tidak disahkan dalam tempoh :days hari selepas pendaftaran akan dipadamkan.',
        'ignore' => 'Jika anda tidak mencipta akaun, anda tidak perlu berbuat apa-apa.',
    ],

    'reset' => [
        'subject' => 'Tetapkan semula kata laluan anda',
        'line' => 'Kami menerima permintaan untuk menetapkan semula kata laluan akaun anda.',
        'action' => 'Tetapkan semula kata laluan',
        'expire' => 'Pautan tetapan semula kata laluan ini akan tamat tempoh dalam :count minit.',
        'ignore' => 'Jika ini bukan anda, anda tidak perlu berbuat apa-apa.',
    ],

    'contact' => [
        'subject' => 'Mesej baharu daripada laman: :subject',
        'heading' => 'Mesej baharu daripada borang “Hubungi Kami”',
        'name' => 'Nama',
        'email' => 'E-mel',
        'message_subject' => 'Subjek',
        'body' => 'Mesej',
    ],

    'challenge_prize' => [
        'subject' => 'Hadiah anda daripada :site sudah sedia',
        'line' => 'Syabas! Anda telah menyelesaikan cabaran “:challenge”. Ini hadiah anda:',
        'action' => 'Lihat hadiah anda',
    ],
    'email_changed' => [
        'subject' => 'Alamat e-mel anda di :site telah ditukar',
        'line' => 'Alamat e-mel akaun :site anda telah ditukar kepada :email.',
        'not_you' => 'Jika ini bukan anda, log masuk dan tukar semula dengan segera. Jika anda tidak dapat log masuk, tulis kepada kami: :contact',
        'action' => 'Buka profil anda',
    ],

    'social' => [
        'account' => 'Akaun :provider: :email',
        'action' => 'Semak akaun yang disambungkan',
        'connected' => [
            'subject' => ':provider telah disambungkan ke akaun anda',
            'line' => 'Akaun :provider telah disambungkan ke akaun :site anda. Kini ia boleh digunakan untuk log masuk.',
            'not_you' => 'Jika ini bukan anda, buka profil anda dan putuskan sambungan akaun itu dengan segera.',
        ],
        'disconnected' => [
            'subject' => 'Sambungan :provider dengan akaun anda telah diputuskan',
            'line' => 'Sambungan akaun :provider dengan akaun :site anda telah diputuskan. Akaun :provider itu tidak lagi boleh digunakan untuk log masuk.',
            'not_you' => 'Jika ini bukan anda, log masuk dan semak akaun yang disambungkan serta kata laluan anda.',
        ],
    ],
    'set_password' => [
        'subject' => 'Tetapkan kata laluan anda',
        'line' => 'Anda meminta untuk menetapkan kata laluan bagi akaun anda. Selepas itu anda juga boleh log masuk dengan e-mel dan kata laluan anda.',
        'action' => 'Tetapkan kata laluan',
        'expire' => 'Pautan ini akan tamat tempoh dalam :count minit.',
    ],
];
