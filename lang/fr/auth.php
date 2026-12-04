<?php

return [
    'failed' => 'Ces identifiants ne correspondent à aucun compte.',
    'password' => 'Le mot de passe fourni est incorrect.',
    'throttle' => 'Trop de tentatives de connexion. Veuillez réessayer dans :seconds secondes.',
    'username_unavailable' => 'Impossible de créer un nom d\'utilisateur unique. Veuillez essayer avec un autre nom.',
    'session_ended' => 'Votre session a pris fin, car les identifiants de connexion de ce compte ont changé. Veuillez vous reconnecter.',

    'prompts' => [
        'no_account' => 'Vous n\'avez pas de compte ?',
        'have_account' => 'Vous avez déjà un compte ?',
        'remembered_password' => 'Vous vous souvenez de votre mot de passe ?',
    ],

    'fields' => [
        'name' => 'Nom',
        'username' => 'Nom d\'utilisateur',
        'email' => 'E-mail',
        'password' => 'Mot de passe',
        'password_confirmation' => 'Confirmer le mot de passe',
    ],

    'login' => [
        'title' => 'Connexion',
        'action' => 'Se connecter',
        'remember' => 'Se souvenir de moi',
        'forgot_password' => 'Mot de passe oublié ?',
    ],

    'register' => [
        'title' => 'Inscription',
        'action' => 'S\'inscrire',
        'refused' => 'Nous n\'avons pas pu finaliser votre inscription. Réessayez plus tard.',
        'javascript_required' => 'La vérification de sécurité ne s\'est pas chargée. Activez JavaScript ou rechargez la page pour finaliser votre inscription.',
        'age_terms' => 'J’ai 18 ans ou plus et j’accepte les :terms et la :privacy.',
        'age_terms_required' => 'Confirmez que vous avez 18 ans ou plus et que vous acceptez les Conditions d’utilisation et la Politique de confidentialité.',
        'terms_link' => 'Conditions d’utilisation',
        'privacy_link' => 'Politique de confidentialité',
    ],

    'divider' => 'ou',

    'email_first' => [

        'continue' => 'Continuer',

        'change' => 'Modifier',

        'signs_in_with' => 'Cette adresse e-mail se connecte avec :provider.',

        'failed' => 'Nous n’avons pas pu vérifier cette adresse e-mail. Réessayez.',

        'too_many' => 'Trop de tentatives. Attendez une minute et réessayez.',

    ],

    'forgot_password' => [
        'title' => 'Réinitialiser le mot de passe',
        'intro' => 'Mot de passe oublié ? Aucun problème. Indiquez-nous simplement votre adresse e-mail et nous vous enverrons un lien de réinitialisation qui vous permettra d\'en choisir un nouveau.',
        'action' => 'Envoyer le lien de réinitialisation',
    ],

    'reset_password' => [
        'action' => 'Réinitialiser le mot de passe',
    ],

    'confirm_password' => [
        'intro' => 'Cette zone de l\'application est sécurisée. Veuillez confirmer votre mot de passe avant de continuer.',
        'action' => 'Confirmer',
    ],

    'confirm_identity' => [
        'intro' => 'Pour votre sécurité, confirmez qu’il s’agit bien de vous : reconnectez-vous avec un compte associé à votre profil.',
        'continue_with' => 'Continuer avec :provider',
        'mismatch' => 'Ce compte :provider n’est pas celui qui est associé à votre profil.',
        'no_method' => 'Votre compte n’a ni mot de passe ni moyen de connexion utilisable pour le moment. Définissez d’abord un mot de passe — nous vous enverrons un lien par e-mail.',
        'confirmed' => 'C’est confirmé. Vous pouvez continuer.',
    ],

    'verify_email' => [
        'intro' => 'Merci pour votre inscription ! Avant de commencer, pourriez-vous confirmer votre adresse e-mail en cliquant sur le lien que nous venons de vous envoyer ? Si vous n\'avez pas reçu l\'e-mail, nous vous en enverrons volontiers un autre.',
        'link_sent' => 'Un nouveau lien de confirmation a été envoyé à votre adresse e-mail actuelle.',
        'resend' => 'Renvoyer l\'e-mail de vérification',
        'confirmed' => 'Votre adresse e-mail est confirmée.',
        'link_expired' => 'Ce lien de confirmation a expiré. Demandez-en un nouveau ci-dessous.',
        'throttled' => 'Vous pourrez demander un nouveau lien dans :minutes min.',
        'notice_changed_address' => 'Confirmez votre nouvelle adresse e-mail, :email, pour publier, commenter, voter et suivre d\'autres membres. Si vous n\'avez pas de lien, demandez-en un nouveau.',
    ],

    'social' => [
        'continue_with' => 'Continuer avec :provider',
        'age_terms' => 'En continuant, vous confirmez avoir 18 ans ou plus et accepter les :terms et la :privacy.',
        'unavailable' => 'La connexion avec :provider est actuellement indisponible.',
        'unavailable_notice' => 'La connexion avec :provider est désactivée. Si vous vous connectiez avec :provider, définissez un mot de passe pour votre compte — nous vous enverrons un lien par e-mail.',
        'unavailable_set_password' => 'Définir un mot de passe',
        'cancelled' => 'La connexion avec :provider a été annulée. Veuillez réessayer.',
        'failed' => 'Nous n\'avons pas pu vous connecter avec :provider. Veuillez réessayer.',
        'expired' => 'Votre connexion avec :provider a expiré avant d\'aboutir. Veuillez recommencer.',
        'email_missing' => 'Votre compte :provider n\'a pas partagé d\'adresse e-mail ; il ne peut donc pas être utilisé pour vous connecter.',
        'email_taken' => 'L\'adresse e-mail de ce compte :provider appartient à un autre compte :site. Connectez-vous à ce compte pour y associer :provider.',
        'link_expired' => 'Votre session d\'association de compte a expiré ou a changé. Veuillez recommencer l\'association du compte.',
        'already_signed_in' => 'Vous êtes déjà connecté. Pour vous connecter également avec :provider, associez-le dans « Comptes associés ».',
        'already_linked' => 'Ce compte :provider est déjà associé à un autre compte.',
        'provider_already_linked' => 'Votre compte est déjà associé à un autre compte :provider.',
        'pending_link' => 'Un compte existe déjà pour cette adresse e-mail. Connectez-vous comme d\'habitude — avec votre mot de passe ou un autre compte de réseau social — et votre compte :provider sera associé automatiquement.',
        'password_removed' => 'Votre adresse e-mail est confirmée via :provider. Le mot de passe qui avait été défini pour cette adresse e-mail a été supprimé — vous pouvez en définir un nouveau dans votre profil.',
        'address_unconfirmed' => 'Vérifiez d’abord votre adresse e-mail, puis associez :provider.',
    ],
];
