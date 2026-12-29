<?php

return [
    'greeting' => 'Halo, :name!',
    'salutation' => 'Salam hangat, :app',
    'fallback_greeting' => 'Halo!',
    'error_greeting' => 'Terjadi kesalahan.',
    'rights_reserved' => 'Hak cipta dilindungi undang-undang.',
    'action_fallback' => 'Jika tombol “:action” tidak berfungsi, salin tautan ini dan tempel di bilah alamat browser Anda:',

    'verify' => [
        'subject' => 'Konfirmasi alamat email Anda',
        'line' => 'Konfirmasi alamat email Anda untuk menyelesaikan penyiapan akun.',
        'action' => 'Konfirmasi alamat email',
        'expires' => 'Akun yang tidak dikonfirmasi dalam :days hari setelah mendaftar akan dihapus.',
        'ignore' => 'Jika Anda tidak membuat akun, Anda tidak perlu melakukan apa pun.',
    ],

    'reset' => [
        'subject' => 'Atur ulang kata sandi Anda',
        'line' => 'Kami menerima permintaan untuk mengatur ulang kata sandi akun Anda.',
        'action' => 'Atur ulang kata sandi',
        'expire' => 'Tautan atur ulang kata sandi ini akan kedaluwarsa dalam :count menit.',
        'ignore' => 'Jika ini bukan Anda, Anda tidak perlu melakukan apa pun.',
    ],

    'contact' => [
        'subject' => 'Pesan baru dari situs: :subject',
        'heading' => 'Pesan baru dari formulir kontak',
        'name' => 'Nama',
        'email' => 'Email',
        'message_subject' => 'Subjek',
        'body' => 'Pesan',
    ],

    'challenge_prize' => [
        'subject' => 'Hadiah utama Anda dari :site sudah siap',
        'line' => 'Hebat! Anda telah menyelesaikan tantangan “:challenge”. Ini hadiah Anda:',
        'action' => 'Lihat hadiah Anda',
    ],
    'email_changed' => [
        'subject' => 'Alamat email Anda di :site telah diubah',
        'line' => 'Alamat email akun :site Anda telah diubah menjadi :email.',
        'not_you' => 'Jika ini bukan Anda, masuk dan segera ubah kembali. Jika Anda tidak bisa masuk, hubungi kami: :contact',
        'action' => 'Buka profil Anda',
    ],

    'social' => [
        'account' => 'Akun :provider: :email',
        'action' => 'Tinjau akun terhubung',
        'connected' => [
            'subject' => ':provider telah terhubung ke akun Anda',
            'line' => 'Akun :provider telah terhubung ke akun :site Anda. Sekarang Anda bisa masuk dengan akun :provider.',
            'not_you' => 'Jika ini bukan Anda, buka profil Anda dan segera putuskan sambungan akun tersebut.',
        ],
        'disconnected' => [
            'subject' => 'Sambungan :provider ke akun Anda telah diputuskan',
            'line' => 'Sambungan akun :provider ke akun :site Anda telah diputuskan. Anda tidak bisa lagi masuk dengan akun :provider.',
            'not_you' => 'Jika ini bukan Anda, masuk lalu periksa akun terhubung dan kata sandi Anda.',
        ],
    ],
    'set_password' => [
        'subject' => 'Buat kata sandi Anda',
        'line' => 'Anda meminta untuk membuat kata sandi bagi akun Anda. Setelah itu Anda juga bisa masuk dengan email dan kata sandi.',
        'action' => 'Buat kata sandi',
        'expire' => 'Tautan ini akan kedaluwarsa dalam :count menit.',
    ],
];
