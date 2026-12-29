<?php

return [
    'greeting' => 'Merhaba :name!',
    'salutation' => 'Saygılarımızla, :app',
    'fallback_greeting' => 'Merhaba!',
    'error_greeting' => 'Bir şeyler ters gitti.',
    'rights_reserved' => 'Tüm hakları saklıdır.',
    'action_fallback' => '“:action” düğmesi çalışmıyorsa bu bağlantıyı tarayıcınıza kopyalayın:',

    'verify' => [
        'subject' => 'E-posta adresinizi doğrulayın',
        'line' => 'Hesabınızın kurulumunu tamamlamak için lütfen e-posta adresinizi doğrulayın.',
        'action' => 'E-posta adresini doğrula',
        'expires' => 'Kaydolduktan sonra :days gün içinde doğrulanmayan hesaplar silinir.',
        'ignore' => 'Hesap oluşturmadıysanız bir şey yapmanıza gerek yok.',
    ],

    'reset' => [
        'subject' => 'Şifrenizi sıfırlayın',
        'line' => 'Hesabınızın şifresini sıfırlama isteği aldık.',
        'action' => 'Şifreyi sıfırla',
        'expire' => 'Bu şifre sıfırlama bağlantısının süresi :count dakika içinde dolacak.',
        'ignore' => 'Bunu siz yapmadıysanız bir şey yapmanıza gerek yok.',
    ],

    'contact' => [
        'subject' => 'Siteden yeni mesaj: :subject',
        'heading' => 'İletişim formundan yeni mesaj',
        'name' => 'Ad',
        'email' => 'E-posta',
        'message_subject' => 'Konu',
        'body' => 'Mesaj',
    ],

    'challenge_prize' => [
        'subject' => ':site hediyeniz hazır',
        'line' => 'Tebrikler! “:challenge” meydan okumasını tamamladınız. İşte hediyeniz:',
        'action' => 'Hediyeyi gör',
    ],
    'email_changed' => [
        'subject' => ':site e-posta adresiniz değiştirildi',
        'line' => ':site hesabınızın e-posta adresi :email olarak değiştirildi.',
        'not_you' => 'Bunu siz yapmadıysanız giriş yapın ve hemen geri değiştirin. Giriş yapamıyorsanız bize yazın: :contact',
        'action' => 'Profili aç',
    ],

    'social' => [
        'account' => ':provider hesabı: :email',
        'action' => 'Bağlı hesapları gözden geçir',
        'connected' => [
            'subject' => 'Hesabınıza bir :provider hesabı bağlandı',
            'line' => ':site hesabınıza bir :provider hesabı bağlandı. Artık giriş yapmak için kullanılabilir.',
            'not_you' => 'Bunu siz yapmadıysanız profilinizi açın ve bu hesabın bağlantısını hemen kesin.',
        ],
        'disconnected' => [
            'subject' => ':provider bağlantısı hesabınızdan kaldırıldı',
            'line' => 'Bir :provider hesabının :site hesabınızla bağlantısı kesildi. Artık giriş yapmak için kullanılamaz.',
            'not_you' => 'Bunu siz yapmadıysanız giriş yapın, bağlı hesaplarınızı ve şifrenizi kontrol edin.',
        ],
    ],
    'set_password' => [
        'subject' => 'Şifrenizi belirleyin',
        'line' => 'Hesabınız için şifre belirleme isteğinde bulundunuz. Şifrenizi belirledikten sonra e-posta adresiniz ve şifrenizle de giriş yapabilirsiniz.',
        'action' => 'Şifre belirle',
        'expire' => 'Bu bağlantının süresi :count dakika içinde dolacak.',
    ],
];
