<?php

return [
    'failed' => 'Bu bilgiler kayıtlarımızla eşleşmiyor.',
    'password' => 'Girdiğiniz şifre yanlış.',
    'throttle' => 'Çok fazla giriş denemesi yapıldı. Lütfen :seconds saniye sonra tekrar deneyin.',
    'username_unavailable' => 'Benzersiz bir kullanıcı adı oluşturulamadı. Lütfen farklı bir ad deneyin.',
    'session_ended' => 'Bu hesabın giriş bilgileri değiştiği için oturumunuz sonlandırıldı. Lütfen tekrar giriş yapın.',

    'prompts' => [
        'no_account' => 'Hesabınız yok mu?',
        'have_account' => 'Zaten hesabınız var mı?',
        'remembered_password' => 'Şifrenizi hatırladınız mı?',
    ],

    'fields' => [
        'name' => 'Ad',
        'username' => 'Kullanıcı adı',
        'email' => 'E-posta',
        'password' => 'Şifre',
        'password_confirmation' => 'Şifreyi onayla',
    ],

    'login' => [
        'title' => 'Giriş yap',
        'action' => 'Giriş yap',
        'remember' => 'Beni hatırla',
        'forgot_password' => 'Şifrenizi mi unuttunuz?',
    ],

    'register' => [
        'title' => 'Kaydol',
        'action' => 'Kaydol',
        'refused' => 'Kaydınızı tamamlayamadık. Daha sonra yeniden deneyin.',
        'javascript_required' => 'Güvenlik kontrolü yüklenemedi. Kaydı tamamlamak için JavaScript\'i açın veya sayfayı yeniden yükleyin.',
        'age_terms' => '18 yaşında veya daha büyüğüm; :terms ve :privacy kabul ediyorum.',
        'age_terms_required' => '18 yaşında veya daha büyük olduğunuzu ve Kullanım Koşulları ile Gizlilik Politikası’nı kabul ettiğinizi onaylayın.',
        'terms_link' => 'Kullanım Koşulları’nı',
        'privacy_link' => 'Gizlilik Politikası’nı',
    ],

    'divider' => 'veya',

    'email_first' => [

        'continue' => 'Devam et',

        'change' => 'Değiştir',

        'signs_in_with' => 'Bu e-posta :provider ile giriş yapıyor.',

        'failed' => 'Bu e-postayı kontrol edemedik. Tekrar deneyin.',

        'too_many' => 'Çok fazla deneme. Bir dakika bekleyip tekrar deneyin.',

    ],

    'forgot_password' => [
        'title' => 'Şifre sıfırlama',
        'intro' => 'Şifrenizi mi unuttunuz? Sorun değil. E-posta adresinizi bize bildirin, size yeni bir şifre seçmenizi sağlayacak bir şifre sıfırlama bağlantısı gönderelim.',
        'action' => 'Şifre sıfırlama bağlantısı gönder',
    ],

    'reset_password' => [
        'action' => 'Şifreyi sıfırla',
    ],

    'confirm_password' => [
        'intro' => 'Burası uygulamanın güvenli bir alanıdır. Devam etmeden önce lütfen şifrenizi onaylayın.',
        'action' => 'Onayla',
    ],

    'confirm_identity' => [
        'intro' => 'Güvenliğiniz için siz olduğunuzu doğrulayın: profilinize bağlı bir hesapla yeniden giriş yapın.',
        'continue_with' => ':provider ile devam et',
        'mismatch' => 'Bu :provider hesabı, profilinize bağlı olan hesap değil.',
        'no_method' => 'Hesabınızın şifresi yok ve şu anda çalışan bir giriş yöntemi de yok. Önce bir şifre belirleyin — size e-postayla bir bağlantı göndereceğiz.',
        'confirmed' => 'Doğrulandı. Artık devam edebilirsiniz.',
    ],

    'verify_email' => [
        'intro' => 'Kaydolduğunuz için teşekkürler! Başlamadan önce, size az önce e-postayla gönderdiğimiz bağlantıya tıklayarak e-posta adresinizi doğrular mısınız? E-postayı almadıysanız size memnuniyetle yenisini göndeririz.',
        'link_sent' => 'Mevcut e-posta adresinize yeni bir doğrulama bağlantısı gönderildi.',
        'resend' => 'Doğrulama e-postasını yeniden gönder',
        'confirmed' => 'E-posta adresiniz doğrulandı.',
        'link_expired' => 'Bu doğrulama bağlantısının süresi doldu. Aşağıdan yenisini isteyin.',
        'throttled' => ':minutes dk sonra yeni bir bağlantı isteyebilirsiniz.',
        'notice_changed_address' => 'Gönderi paylaşmak, yorum yapmak, oy vermek ve başkalarını takip etmek için yeni e-posta adresinizi (:email) doğrulayın. Bağlantınız yoksa yenisini isteyin.',
    ],

    'social' => [
        'continue_with' => ':provider ile devam et',
        'age_terms' => 'Devam ederek 18 yaşında veya daha büyük olduğunuzu ve :terms ve :privacy kabul ettiğinizi onaylarsınız.',
        'unavailable' => ':provider ile giriş şu anda kullanılamıyor.',
        'unavailable_notice' => ':provider ile giriş kapatıldı. Daha önce :provider ile giriş yapıyorduysanız hesabınız için bir şifre belirleyin — size e-postayla bir bağlantı göndereceğiz.',
        'unavailable_set_password' => 'Şifre belirle',
        'cancelled' => ':provider ile giriş iptal edildi. Lütfen tekrar deneyin.',
        'failed' => ':provider ile giriş yapmanızı sağlayamadık. Lütfen tekrar deneyin.',
        'expired' => ':provider ile giriş işleminin süresi, işlem tamamlanmadan doldu. Lütfen baştan başlayın.',
        'email_missing' => ':provider hesabınız bir e-posta adresi paylaşmadı, bu nedenle giriş için kullanılamaz.',
        'email_taken' => 'Bu :provider hesabının e-posta adresi başka bir :site hesabına ait. :provider bağlantısını orada kurmak için o hesaba giriş yapın.',
        'link_expired' => 'Hesap bağlama oturumunuzun süresi doldu veya oturum değişti. Lütfen hesabı bağlamaya yeniden başlayın.',
        'already_signed_in' => 'Zaten giriş yaptınız. :provider ile de giriş yapabilmek için “Bağlı hesaplar” bölümünden bağlantı kurun.',
        'already_linked' => 'Bu :provider hesabı zaten başka bir hesaba bağlı.',
        'provider_already_linked' => 'Hesabınız zaten başka bir :provider hesabına bağlı.',
        'pending_link' => 'Bu e-posta adresine ait bir hesap zaten var. Daha önce nasıl giriş yaptıysanız öyle giriş yapın — şifrenizle veya başka bir sosyal hesapla — :provider hesabınız otomatik olarak bağlanacak.',
        'password_removed' => 'E-posta adresiniz :provider üzerinden doğrulandı. Bu e-posta adresi için daha önce belirlenmiş bir şifre kaldırıldı — profilinizden yeni bir şifre belirleyebilirsiniz.',
        'address_unconfirmed' => 'Önce e-posta adresinizi doğrulayın, ardından :provider hesabını bağlayın.',
    ],
];
