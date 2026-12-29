<?php

return [
    'greeting' => 'Olá, :name!',
    'salutation' => 'Atenciosamente, :app',
    'fallback_greeting' => 'Olá!',
    'error_greeting' => 'Algo deu errado.',
    'rights_reserved' => 'Todos os direitos reservados.',
    'action_fallback' => 'Se o botão “:action” não funcionar, copie este link e cole-o no seu navegador:',

    'verify' => [
        'subject' => 'Confirme seu endereço de e-mail',
        'line' => 'Confirme seu endereço de e-mail para concluir a configuração da sua conta.',
        'action' => 'Confirmar endereço de e-mail',
        'expires' => 'Uma conta que não for confirmada em até :days dias após o cadastro será excluída.',
        'ignore' => 'Se você não criou uma conta, não precisa fazer nada.',
    ],

    'reset' => [
        'subject' => 'Redefina sua senha',
        'line' => 'Recebemos um pedido para redefinir a senha da sua conta.',
        'action' => 'Redefinir senha',
        'expire' => 'Este link de redefinição de senha expirará em :count minutos.',
        'ignore' => 'Se não foi você, não precisa fazer nada.',
    ],

    'contact' => [
        'subject' => 'Nova mensagem do site: :subject',
        'heading' => 'Nova mensagem do formulário de contato',
        'name' => 'Nome',
        'email' => 'E-mail',
        'message_subject' => 'Assunto',
        'body' => 'Mensagem',
    ],

    'challenge_prize' => [
        'subject' => 'Seu prêmio do :site está pronto',
        'line' => 'Muito bem! Você concluiu o desafio “:challenge”. Aqui está seu prêmio:',
        'action' => 'Ver seu prêmio',
    ],
    'email_changed' => [
        'subject' => 'Seu endereço de e-mail no :site foi alterado',
        'line' => 'O endereço de e-mail da sua conta no :site foi alterado para :email.',
        'not_you' => 'Se não foi você, entre e restaure imediatamente o endereço anterior. Se não conseguir entrar, escreva para nós: :contact',
        'action' => 'Abrir seu perfil',
    ],

    'social' => [
        'account' => 'Conta do :provider: :email',
        'action' => 'Revisar contas conectadas',
        'connected' => [
            'subject' => 'O :provider foi conectado à sua conta',
            'line' => 'Uma conta do :provider foi conectada à sua conta do :site. Agora ela pode ser usada para entrar.',
            'not_you' => 'Se não foi você, abra seu perfil e desconecte essa conta imediatamente.',
        ],
        'disconnected' => [
            'subject' => 'O :provider foi desconectado da sua conta',
            'line' => 'Uma conta do :provider foi desconectada da sua conta do :site. Ela não pode mais ser usada para entrar.',
            'not_you' => 'Se não foi você, entre e verifique suas contas conectadas e sua senha.',
        ],
    ],
    'set_password' => [
        'subject' => 'Defina sua senha',
        'line' => 'Você pediu para definir uma senha para sua conta. Depois de defini-la, você também poderá entrar com seu e-mail e senha.',
        'action' => 'Definir uma senha',
        'expire' => 'Este link expirará em :count minutos.',
    ],
];
