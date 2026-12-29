<?php

return [
    'failed' => 'Email atau kata sandi salah.',
    'password' => 'Kata sandi salah.',
    'throttle' => 'Terlalu banyak percobaan. Coba lagi dalam :seconds detik.',
    'username_unavailable' => 'Tidak dapat membuat nama pengguna yang unik. Coba nama lain.',
    'session_ended' => 'Sesi Anda berakhir karena informasi masuk akun ini berubah. Masuk lagi.',

    'prompts' => [
        'no_account' => 'Belum punya akun?',
        'have_account' => 'Sudah punya akun?',
        'remembered_password' => 'Sudah ingat kata sandi Anda?',
    ],

    'fields' => [
        'name' => 'Nama',
        'username' => 'Nama pengguna',
        'email' => 'Email',
        'password' => 'Kata sandi',
        'password_confirmation' => 'Konfirmasi kata sandi',
    ],

    'login' => [
        'title' => 'Masuk',
        'action' => 'Masuk',
        'remember' => 'Ingat saya',
        'forgot_password' => 'Lupa kata sandi?',
    ],

    'register' => [
        'title' => 'Daftar',
        'action' => 'Daftar',
        'refused' => 'Kami tidak bisa menyelesaikan pendaftaran Anda. Coba lagi nanti.',
        'javascript_required' => 'Pemeriksaan keamanan tidak termuat. Aktifkan JavaScript atau muat ulang halaman untuk menyelesaikan pendaftaran.',
        'age_terms' => 'Saya berusia 18 tahun atau lebih, dan saya menerima :terms dan :privacy.',
        'age_terms_required' => 'Konfirmasi bahwa Anda berusia 18 tahun atau lebih dan menerima Ketentuan Penggunaan dan Kebijakan Privasi.',
        'terms_link' => 'Ketentuan Penggunaan',
        'privacy_link' => 'Kebijakan Privasi',
    ],

    'divider' => 'atau',

    'email_first' => [

        'continue' => 'Lanjutkan',

        'change' => 'Ubah',

        'signs_in_with' => 'Email ini digunakan untuk masuk lewat :provider.',

        'failed' => 'Kami tidak bisa memeriksa email ini. Coba lagi.',

        'too_many' => 'Terlalu banyak percobaan. Tunggu satu menit lalu coba lagi.',

    ],

    'forgot_password' => [
        'title' => 'Atur ulang kata sandi',
        'intro' => 'Masukkan alamat email Anda dan kami akan mengirimkan tautan untuk memilih kata sandi baru.',
        'action' => 'Kirimkan tautan ke email saya',
        'not_arrived' => 'Jika email belum masuk dalam beberapa menit, periksa folder spam Anda.',
        'sent_again' => 'Kami telah mengirim ulang emailnya.',
    ],

    'reset_password' => [
        'action' => 'Atur ulang kata sandi',
    ],

    'confirm_password' => [
        'intro' => 'Konfirmasi kata sandi Anda untuk melanjutkan.',
        'action' => 'Konfirmasi',
    ],

    'confirm_identity' => [
        'intro' => 'Demi keamanan, konfirmasi bahwa ini memang Anda: masuk lagi dengan akun yang terhubung ke profil Anda.',
        'continue_with' => 'Lanjutkan dengan :provider',
        'mismatch' => 'Akun :provider itu bukan akun yang terhubung ke profil Anda.',
        'no_method' => 'Akun Anda tidak punya kata sandi dan tidak ada cara masuk lain yang berfungsi saat ini. Buat kata sandi terlebih dahulu — kami akan mengirimkan tautan lewat email.',
        'confirmed' => 'Terkonfirmasi. Sekarang Anda bisa melanjutkan.',
    ],

    'verify_email' => [
        'intro' => 'Terima kasih sudah mendaftar! Buka tautan yang kami kirim ke alamat email Anda untuk mengonfirmasinya. Jika emailnya belum sampai, kami bisa mengirim yang baru.',
        'link_sent' => 'Tautan konfirmasi baru telah dikirim ke alamat email Anda saat ini.',
        'resend' => 'Kirim ulang email',
        'confirmed' => 'Alamat email Anda sudah dikonfirmasi.',
        'link_expired' => 'Tautan konfirmasi ini sudah kedaluwarsa. Minta tautan baru di bawah.',
        'throttled' => 'Anda bisa meminta tautan baru dalam :minutes menit.',
        'notice_changed_address' => 'Konfirmasi alamat email baru Anda, :email, untuk memposting, berkomentar, memberi suara, dan mengikuti orang lain. Jika emailnya belum sampai, minta tautan baru.',
    ],

    'social' => [
        'continue_with' => 'Lanjutkan dengan :provider',
        'age_terms' => 'Dengan melanjutkan, Anda mengonfirmasi bahwa Anda berusia 18 tahun atau lebih dan menerima :terms dan :privacy.',
        'unavailable' => 'Masuk dengan :provider sedang tidak tersedia.',
        'unavailable_notice' => 'Masuk dengan :provider dinonaktifkan. Jika dulu Anda masuk dengan :provider, buat kata sandi untuk akun Anda — kami akan mengirimkan tautannya lewat email.',
        'unavailable_set_password' => 'Buat kata sandi',
        'cancelled' => 'Masuk dengan :provider dibatalkan. Coba lagi.',
        'failed' => 'Gagal masuk dengan :provider. Coba lagi.',
        'expired' => 'Proses masuk dengan :provider terlalu lama. Mulai lagi dari awal.',
        'email_missing' => 'Akun :provider Anda tidak membagikan alamat email, jadi tidak bisa dipakai untuk masuk.',
        'email_taken' => 'Alamat email akun :provider ini milik akun :site lain. Masuk ke akun tersebut untuk menghubungkan :provider di sana.',
        'link_expired' => 'Sesi untuk menghubungkan akun sudah kedaluwarsa atau berubah. Hubungkan akun lagi dari awal.',
        'already_signed_in' => 'Anda sudah masuk. Agar juga bisa masuk dengan :provider, hubungkan di bagian “Akun terhubung”.',
        'already_linked' => 'Akun :provider ini sudah terhubung ke akun lain.',
        'provider_already_linked' => 'Akun Anda sudah terhubung ke akun :provider lain.',
        'pending_link' => 'Alamat email ini sudah memiliki akun. Masuk seperti sebelumnya — dengan kata sandi atau akun media sosial lain — dan akun :provider Anda akan terhubung secara otomatis.',
        'password_removed' => 'Email Anda sudah dikonfirmasi melalui :provider. Kata sandi yang sebelumnya dibuat untuk alamat email ini telah dihapus — Anda bisa membuat yang baru di profil.',
        'address_unconfirmed' => 'Konfirmasi alamat email Anda terlebih dahulu, lalu hubungkan :provider.',
    ],
];
