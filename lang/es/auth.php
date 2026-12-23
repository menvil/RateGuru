<?php

return [
    'failed' => 'Correo electrónico o contraseña incorrectos.',
    'password' => 'Contraseña incorrecta.',
    'throttle' => 'Demasiados intentos. Inténtelo de nuevo en :seconds segundos.',
    'username_unavailable' => 'No se pudo crear un nombre de usuario único. Pruebe con otro nombre.',
    'session_ended' => 'Su sesión se cerró porque cambiaron los datos de acceso de esta cuenta. Inicie sesión de nuevo.',

    'prompts' => [
        'no_account' => '¿No tiene una cuenta?',
        'have_account' => '¿Ya tiene una cuenta?',
        'remembered_password' => '¿Recordó su contraseña?',
    ],

    'fields' => [
        'name' => 'Nombre',
        'username' => 'Nombre de usuario',
        'email' => 'Correo electrónico',
        'password' => 'Contraseña',
        'password_confirmation' => 'Confirmar contraseña',
    ],

    'login' => [
        'title' => 'Iniciar sesión',
        'action' => 'Iniciar sesión',
        'remember' => 'Recordarme',
        'forgot_password' => '¿Olvidó su contraseña?',
    ],

    'register' => [
        'title' => 'Registrarse',
        'action' => 'Registrarse',
        'refused' => 'No hemos podido completar el registro. Inténtelo de nuevo más tarde.',
        'javascript_required' => 'La comprobación de seguridad no se ha cargado. Active JavaScript o recargue la página para completar el registro.',
        'age_terms' => 'Tengo 18 años o más y acepto los :terms y la :privacy.',
        'age_terms_required' => 'Confirme que tiene 18 años o más y que acepta los Términos de uso y la Política de privacidad.',
        'terms_link' => 'Términos de uso',
        'privacy_link' => 'Política de privacidad',
    ],

    'divider' => 'o',

    'email_first' => [

        'continue' => 'Continuar',

        'change' => 'Cambiar',

        'signs_in_with' => 'Con este correo se entra a través de :provider.',

        'failed' => 'No pudimos comprobar este correo. Inténtelo de nuevo.',

        'too_many' => 'Demasiados intentos. Espere un minuto e inténtelo de nuevo.',

    ],

    'forgot_password' => [
        'title' => 'Restablecer contraseña',
        'intro' => 'Escriba su correo electrónico y le enviaremos un enlace para elegir una contraseña nueva.',
        'action' => 'Enviarme un enlace por correo',
        'not_arrived' => 'Si el correo no llega en unos minutos, revise la carpeta de spam.',
        'sent_again' => 'Hemos enviado el correo de nuevo.',
    ],

    'reset_password' => [
        'action' => 'Restablecer contraseña',
    ],

    'confirm_password' => [
        'intro' => 'Confirme su contraseña para continuar.',
        'action' => 'Confirmar',
    ],

    'confirm_identity' => [
        'intro' => 'Por seguridad, confirme que es usted: inicie sesión de nuevo con una cuenta conectada a su perfil.',
        'continue_with' => 'Continuar con :provider',
        'mismatch' => 'Esa cuenta de :provider no es la que está conectada a su perfil.',
        'no_method' => 'Su cuenta no tiene contraseña ni otra forma de iniciar sesión que funcione ahora mismo. Primero cree una contraseña: le enviaremos un enlace por correo.',
        'confirmed' => 'Confirmado. Ya puede continuar.',
    ],

    'verify_email' => [
        'intro' => '¡Gracias por registrarse! Abra el enlace que le enviamos por correo para confirmar su dirección. Si no le ha llegado, podemos enviarle otro.',
        'link_sent' => 'Hemos enviado un nuevo enlace de confirmación a su dirección de correo electrónico actual.',
        'resend' => 'Enviar el correo de nuevo',
        'confirmed' => 'Su dirección de correo electrónico está confirmada.',
        'link_expired' => 'Este enlace de confirmación ha caducado. Solicite uno nuevo a continuación.',
        'throttled' => 'Podrá solicitar un nuevo enlace en :minutes min.',
        'notice_changed_address' => 'Confirme su nueva dirección de correo electrónico, :email, para publicar, comentar, votar y seguir a otras personas. Si no tiene un enlace, solicite uno nuevo.',
    ],

    'social' => [
        'continue_with' => 'Continuar con :provider',
        'age_terms' => 'Al continuar, confirma que tiene 18 años o más y que acepta los :terms y la :privacy.',
        'unavailable' => 'El inicio de sesión con :provider no está disponible en este momento.',
        'unavailable_notice' => 'El inicio de sesión con :provider está desactivado. Si antes iniciaba sesión con :provider, cree una contraseña para su cuenta: le enviaremos un enlace por correo.',
        'unavailable_set_password' => 'Crear una contraseña',
        'cancelled' => 'Se canceló el inicio de sesión con :provider. Inténtelo de nuevo.',
        'failed' => 'No pudimos iniciar su sesión con :provider. Inténtelo de nuevo.',
        'expired' => 'El inicio de sesión con :provider tardó demasiado. Empiece de nuevo.',
        'email_missing' => 'Su cuenta de :provider no compartió ninguna dirección de correo electrónico, así que no se puede usar para iniciar sesión.',
        'email_taken' => 'La dirección de correo electrónico de esta cuenta de :provider pertenece a otra cuenta de :site. Inicie sesión en esa cuenta para conectar :provider allí.',
        'link_expired' => 'La sesión para conectar la cuenta caducó o cambió. Empiece de nuevo a conectarla.',
        'already_signed_in' => 'Ya ha iniciado sesión. Para iniciar sesión también con :provider, conéctelo en «Cuentas conectadas».',
        'already_linked' => 'Esta cuenta de :provider ya está conectada a otra cuenta.',
        'provider_already_linked' => 'Su cuenta ya está conectada a otra cuenta de :provider.',
        'pending_link' => 'Ya existe una cuenta con esta dirección de correo electrónico. Inicie sesión como lo hacía antes —con su contraseña o con otra cuenta social— y su cuenta de :provider se conectará automáticamente.',
        'password_removed' => 'Su correo electrónico está confirmado a través de :provider. Se eliminó la contraseña que tenía esta dirección; puede crear una nueva en su perfil.',
        'address_unconfirmed' => 'Primero confirme su dirección de correo electrónico y luego conecte :provider.',
    ],
];
