<?php

return [
    'failed' => 'Estas credenciales no coinciden con nuestros registros.',
    'password' => 'La contraseña proporcionada es incorrecta.',
    'throttle' => 'Demasiados intentos de inicio de sesión. Vuelve a intentarlo en :seconds segundos.',
    'username_unavailable' => 'No se pudo crear un nombre de usuario único. Prueba con otro nombre.',
    'session_ended' => 'Tu sesión ha finalizado porque los datos de acceso de esta cuenta han cambiado. Vuelve a iniciar sesión.',

    'prompts' => [
        'no_account' => '¿No tienes una cuenta?',
        'have_account' => '¿Ya tienes una cuenta?',
        'remembered_password' => '¿Recordaste tu contraseña?',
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
        'forgot_password' => '¿Olvidaste tu contraseña?',
    ],

    'register' => [
        'title' => 'Registrarse',
        'action' => 'Registrarse',
        'refused' => 'No hemos podido completar tu registro. Inténtalo de nuevo más tarde.',
        'javascript_required' => 'La comprobación de seguridad no se ha cargado. Activa JavaScript o recarga la página para completar el registro.',
        'age_terms' => 'Tengo 18 años o más y acepto los :terms y la :privacy.',
        'age_terms_required' => 'Confirma que tienes 18 años o más y que aceptas los Términos de uso y la Política de privacidad.',
        'terms_link' => 'Términos de uso',
        'privacy_link' => 'Política de privacidad',
    ],

    'divider' => 'o',

    'email_first' => [

        'continue' => 'Continuar',

        'change' => 'Cambiar',

        'signs_in_with' => 'Este correo inicia sesión con :provider.',

        'failed' => 'No pudimos comprobar este correo. Inténtalo de nuevo.',

        'too_many' => 'Demasiados intentos. Espera un minuto y vuelve a intentarlo.',

    ],

    'forgot_password' => [
        'title' => 'Restablecer contraseña',
        'intro' => '¿Olvidaste tu contraseña? No hay problema. Indícanos tu dirección de correo electrónico y te enviaremos un enlace para restablecerla y elegir una nueva.',
        'action' => 'Enviar enlace para restablecer la contraseña',
    ],

    'reset_password' => [
        'action' => 'Restablecer contraseña',
    ],

    'confirm_password' => [
        'intro' => 'Esta es una zona segura de la aplicación. Confirma tu contraseña antes de continuar.',
        'action' => 'Confirmar',
    ],

    'confirm_identity' => [
        'intro' => 'Por tu seguridad, confirma que eres tú: vuelve a iniciar sesión con una cuenta conectada a tu perfil.',
        'continue_with' => 'Continuar con :provider',
        'mismatch' => 'Esa cuenta de :provider no es la que está conectada a tu perfil.',
        'no_method' => 'Tu cuenta no tiene contraseña ni un inicio de sesión que funcione ahora mismo. Primero establece una contraseña: te enviaremos un enlace por correo electrónico.',
        'confirmed' => 'Confirmado. Ya puedes continuar.',
    ],

    'verify_email' => [
        'intro' => '¡Gracias por registrarte! Antes de empezar, ¿podrías verificar tu dirección de correo electrónico haciendo clic en el enlace que te acabamos de enviar? Si no has recibido el correo, con gusto te enviaremos otro.',
        'link_sent' => 'Se ha enviado un nuevo enlace de confirmación a tu dirección de correo electrónico actual.',
        'resend' => 'Reenviar correo de verificación',
        'confirmed' => 'Tu dirección de correo electrónico está confirmada.',
        'link_expired' => 'Este enlace de confirmación ha caducado. Solicita uno nuevo a continuación.',
        'throttled' => 'Podrás solicitar un nuevo enlace en :minutes min.',
        'notice_changed_address' => 'Confirma tu nueva dirección de correo electrónico, :email, para publicar, comentar, votar y seguir a otras personas. Si no tienes un enlace, solicita uno nuevo.',
    ],

    'social' => [
        'continue_with' => 'Continuar con :provider',
        'age_terms' => 'Al continuar, confirmas que tienes 18 años o más y que aceptas los :terms y la :privacy.',
        'unavailable' => 'El inicio de sesión con :provider no está disponible en este momento.',
        'unavailable_notice' => 'El inicio de sesión con :provider está desactivado. Si antes iniciabas sesión con :provider, establece una contraseña para tu cuenta — te enviaremos un enlace por correo electrónico.',
        'unavailable_set_password' => 'Establecer una contraseña',
        'cancelled' => 'Se canceló el inicio de sesión con :provider. Vuelve a intentarlo.',
        'failed' => 'No pudimos iniciar tu sesión con :provider. Vuelve a intentarlo.',
        'expired' => 'Tu inicio de sesión con :provider caducó antes de completarse. Vuelve a empezar.',
        'email_missing' => 'Tu cuenta de :provider no compartió ninguna dirección de correo electrónico, así que no se puede usar para iniciar sesión.',
        'email_taken' => 'La dirección de correo electrónico de esta cuenta de :provider pertenece a otra cuenta de :site. Inicia sesión en esa cuenta para conectar :provider allí.',
        'link_expired' => 'La sesión para conectar tu cuenta caducó o cambió. Vuelve a iniciar la conexión de la cuenta.',
        'already_signed_in' => 'Ya has iniciado sesión. Para iniciar sesión también con :provider, conéctalo en «Cuentas conectadas».',
        'already_linked' => 'Esta cuenta de :provider ya está conectada a otra cuenta.',
        'provider_already_linked' => 'Tu cuenta ya está conectada a otra cuenta de :provider.',
        'pending_link' => 'Ya existe una cuenta con esta dirección de correo electrónico. Inicia sesión como lo hacías antes —con tu contraseña o con otra cuenta social— y tu cuenta de :provider se conectará automáticamente.',
        'password_removed' => 'Tu correo electrónico está confirmado a través de :provider. Se eliminó la contraseña que se había establecido para esta dirección de correo electrónico — puedes establecer una nueva en tu perfil.',
        'address_unconfirmed' => 'Primero verifica tu dirección de correo electrónico y luego conecta :provider.',
    ],
];
