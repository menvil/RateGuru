<?php

return [
    'failed' => 'E-mail ou senha incorretos.',
    'password' => 'Senha incorreta.',
    'throttle' => 'Muitas tentativas. Tente novamente em :seconds segundos.',
    'username_unavailable' => 'Não foi possível criar um nome de usuário exclusivo. Tente um nome diferente.',
    'session_ended' => 'Sua sessão foi encerrada porque os dados de acesso desta conta foram alterados. Entre novamente.',

    'prompts' => [
        'no_account' => 'Não tem uma conta?',
        'have_account' => 'Já tem uma conta?',
        'remembered_password' => 'Lembrou sua senha?',
    ],

    'fields' => [
        'name' => 'Nome',
        'username' => 'Nome de usuário',
        'email' => 'E-mail',
        'password' => 'Senha',
        'password_confirmation' => 'Confirmar senha',
    ],

    'login' => [
        'title' => 'Entrar',
        'action' => 'Entrar',
        'remember' => 'Lembrar de mim',
        'forgot_password' => 'Esqueceu a senha?',
    ],

    'register' => [
        'title' => 'Cadastrar-se',
        'action' => 'Cadastrar-se',
        'refused' => 'Não foi possível concluir seu cadastro. Tente novamente mais tarde.',
        'javascript_required' => 'A verificação de segurança não carregou. Ative o JavaScript ou recarregue a página para concluir o cadastro.',
        'age_terms' => 'Tenho 18 anos ou mais e aceito os :terms e a :privacy.',
        'age_terms_required' => 'Confirme que você tem 18 anos ou mais e aceita os Termos de uso e a Política de privacidade.',
        'terms_link' => 'Termos de uso',
        'privacy_link' => 'Política de privacidade',
    ],

    'divider' => 'ou',

    'email_first' => [

        'continue' => 'Continuar',

        'change' => 'Alterar',

        'signs_in_with' => 'Com este e-mail, entre pelo :provider.',

        'failed' => 'Não foi possível verificar este e-mail. Tente novamente.',

        'too_many' => 'Muitas tentativas. Aguarde um minuto e tente novamente.',

    ],

    'forgot_password' => [
        'title' => 'Redefinir senha',
        'intro' => 'Informe seu endereço de e-mail e enviaremos um link para você escolher uma nova senha.',
        'action' => 'Enviar link por e-mail',
        'not_arrived' => 'Se o e-mail não chegar em alguns minutos, verifique a pasta de spam.',
        'sent_again' => 'Reenviamos o e-mail.',
    ],

    'reset_password' => [
        'action' => 'Redefinir senha',
    ],

    'confirm_password' => [
        'intro' => 'Confirme sua senha para continuar.',
        'action' => 'Confirmar',
    ],

    'confirm_identity' => [
        'intro' => 'Para sua segurança, confirme que é você: entre novamente com uma conta conectada ao seu perfil.',
        'continue_with' => 'Continuar com :provider',
        'mismatch' => 'Essa conta do :provider não é a que está conectada ao seu perfil.',
        'no_method' => 'Sua conta não tem senha nem outra forma de entrar que funcione agora. Defina uma senha primeiro — enviaremos um link por e-mail.',
        'confirmed' => 'Confirmado. Você já pode continuar.',
    ],

    'verify_email' => [
        'intro' => 'Obrigado por se cadastrar! Abra o link que enviamos para o seu endereço de e-mail para confirmá-lo. Se o e-mail não chegou, podemos enviar outro.',
        'link_sent' => 'Um novo link de confirmação foi enviado para o seu endereço de e-mail atual.',
        'resend' => 'Reenviar o e-mail',
        'confirmed' => 'Seu endereço de e-mail foi confirmado.',
        'link_expired' => 'Este link de confirmação expirou. Solicite um novo abaixo.',
        'throttled' => 'Você poderá solicitar um novo link em :minutes min.',
        'notice_changed_address' => 'Confirme seu novo endereço de e-mail, :email, para publicar, comentar, votar e seguir outras pessoas. Se você não tiver um link, solicite um novo.',
    ],

    'social' => [
        'continue_with' => 'Continuar com :provider',
        'age_terms' => 'Ao continuar, você confirma que tem 18 anos ou mais e aceita os :terms e a :privacy.',
        'unavailable' => 'O login com :provider está indisponível no momento.',
        'unavailable_notice' => 'O login com :provider está desativado. Se você costumava entrar com :provider, defina uma senha para sua conta — enviaremos um link por e-mail.',
        'unavailable_set_password' => 'Definir uma senha',
        'cancelled' => 'O login com :provider foi cancelado. Tente novamente.',
        'failed' => 'Não foi possível entrar com :provider. Tente novamente.',
        'expired' => 'O login com :provider demorou demais. Comece novamente.',
        'email_missing' => 'Sua conta do :provider não compartilhou um endereço de e-mail, por isso não pode ser usada para entrar.',
        'email_taken' => 'O endereço de e-mail desta conta do :provider pertence a outra conta do :site. Entre nessa conta para conectar o :provider a ela.',
        'link_expired' => 'Sua sessão de conexão de conta expirou ou foi alterada. Comece a conectar a conta novamente.',
        'already_signed_in' => 'Você já entrou na sua conta. Para entrar também com :provider, conecte-o em “Contas conectadas”.',
        'already_linked' => 'Esta conta do :provider já está conectada a outra conta.',
        'provider_already_linked' => 'Sua conta já está conectada a outra conta do :provider.',
        'pending_link' => 'Este endereço de e-mail já tem uma conta. Entre da mesma forma que antes — com sua senha ou com outra conta social — e sua conta do :provider será conectada automaticamente.',
        'password_removed' => 'Seu e-mail foi confirmado pelo :provider. Uma senha que havia sido definida para este endereço de e-mail foi removida — você pode definir uma nova no seu perfil.',
        'address_unconfirmed' => 'Verifique primeiro seu endereço de e-mail e depois conecte :provider.',
    ],
];
