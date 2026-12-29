<?php

return [
    'greeting' => '¡Hola, :name!',
    'salutation' => 'Saludos, :app',
    'fallback_greeting' => '¡Hola!',
    'error_greeting' => 'Algo salió mal.',
    'rights_reserved' => 'Todos los derechos reservados.',
    'action_fallback' => 'Si el botón «:action» no funciona, copie este enlace en su navegador:',

    'verify' => [
        'subject' => 'Confirme su dirección de correo electrónico',
        'line' => 'Confirme su dirección de correo electrónico para terminar de configurar su cuenta.',
        'action' => 'Confirmar dirección de correo electrónico',
        'expires' => 'Si una cuenta no se confirma en los :days días siguientes al registro, se elimina.',
        'ignore' => 'Si no creó una cuenta, no tiene que hacer nada.',
    ],

    'reset' => [
        'subject' => 'Restablezca su contraseña',
        'line' => 'Hemos recibido una solicitud para restablecer la contraseña de su cuenta.',
        'action' => 'Restablecer contraseña',
        'expire' => 'Este enlace para restablecer la contraseña caducará en :count minutos.',
        'ignore' => 'Si no fue usted, no tiene que hacer nada.',
    ],

    'contact' => [
        'subject' => 'Nuevo mensaje del sitio: :subject',
        'heading' => 'Nuevo mensaje del formulario de contacto',
        'name' => 'Nombre',
        'email' => 'Correo electrónico',
        'message_subject' => 'Asunto',
        'body' => 'Mensaje',
    ],

    'challenge_prize' => [
        'subject' => 'Su premio de :site está listo',
        'line' => '¡Bien hecho! Ha completado el reto «:challenge». Aquí tiene su premio:',
        'action' => 'Ver el premio',
    ],
    'email_changed' => [
        'subject' => 'Se cambió su dirección de correo electrónico en :site',
        'line' => 'La dirección de correo electrónico de su cuenta de :site se cambió a :email.',
        'not_you' => 'Si no fue usted, inicie sesión y vuelva a cambiarla de inmediato. Si no puede iniciar sesión, escríbanos: :contact',
        'action' => 'Abrir el perfil',
    ],

    'social' => [
        'account' => 'Cuenta de :provider: :email',
        'action' => 'Revisar las cuentas conectadas',
        'connected' => [
            'subject' => ':provider se conectó a su cuenta',
            'line' => 'Se conectó una cuenta de :provider a su cuenta de :site. Ahora se puede usar para iniciar sesión.',
            'not_you' => 'Si no fue usted, abra su perfil y desconecte esa cuenta de inmediato.',
        ],
        'disconnected' => [
            'subject' => ':provider se desconectó de su cuenta',
            'line' => 'Se desconectó una cuenta de :provider de su cuenta de :site. Ya no se puede usar para iniciar sesión.',
            'not_you' => 'Si no fue usted, inicie sesión y revise sus cuentas conectadas y su contraseña.',
        ],
    ],
    'set_password' => [
        'subject' => 'Cree su contraseña',
        'line' => 'Ha solicitado crear una contraseña para su cuenta. Cuando la haya creado, también podrá iniciar sesión con su correo electrónico y su contraseña.',
        'action' => 'Crear una contraseña',
        'expire' => 'Este enlace caducará en :count minutos.',
    ],
];
