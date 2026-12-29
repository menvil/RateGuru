<?php

return [
    'greeting' => 'Bonjour, :name !',
    'salutation' => 'Cordialement, :app',
    'fallback_greeting' => 'Bonjour !',
    'error_greeting' => 'Un problème est survenu.',
    'rights_reserved' => 'Tous droits réservés.',
    'action_fallback' => 'Si le bouton « :action » ne fonctionne pas, copiez ce lien dans votre navigateur :',

    'verify' => [
        'subject' => 'Confirmez votre adresse e-mail',
        'line' => 'Veuillez confirmer votre adresse e-mail pour terminer la configuration de votre compte.',
        'action' => 'Confirmer l’adresse e-mail',
        'expires' => 'Un compte non confirmé dans les :days jours suivant l’inscription est supprimé.',
        'ignore' => 'Si vous n’avez pas créé de compte, vous n’avez rien à faire.',
    ],

    'reset' => [
        'subject' => 'Réinitialisez votre mot de passe',
        'line' => 'Nous avons reçu une demande de réinitialisation du mot de passe de votre compte.',
        'action' => 'Réinitialiser le mot de passe',
        'expire' => 'Ce lien de réinitialisation du mot de passe expirera dans :count minutes.',
        'ignore' => 'Si ce n’était pas vous, vous n’avez rien à faire.',
    ],

    'contact' => [
        'subject' => 'Nouveau message du site : :subject',
        'heading' => 'Nouveau message du formulaire de contact',
        'name' => 'Nom',
        'email' => 'E-mail',
        'message_subject' => 'Objet',
        'body' => 'Message',
    ],

    'challenge_prize' => [
        'subject' => 'Votre prix de :site est prêt',
        'line' => 'Bravo ! Vous avez réussi le défi « :challenge ». Voici votre prix :',
        'action' => 'Voir votre prix',
    ],
    'email_changed' => [
        'subject' => 'L’adresse e-mail de votre compte :site a été modifiée',
        'line' => 'L’adresse e-mail de votre compte :site a été remplacée par :email.',
        'not_you' => 'Si ce n’était pas vous, connectez-vous et rétablissez immédiatement l’ancienne adresse. Si vous ne pouvez pas vous connecter, écrivez-nous : :contact',
        'action' => 'Ouvrir votre profil',
    ],

    'social' => [
        'account' => 'Compte :provider : :email',
        'action' => 'Vérifier les comptes associés',
        'connected' => [
            'subject' => ':provider a été associé à votre compte',
            'line' => 'Un compte :provider a été associé à votre compte :site. Il peut désormais être utilisé pour vous connecter.',
            'not_you' => 'Si ce n’était pas vous, ouvrez votre profil et dissociez immédiatement ce compte.',
        ],
        'disconnected' => [
            'subject' => ':provider a été dissocié de votre compte',
            'line' => 'Un compte :provider a été dissocié de votre compte :site. Il ne peut plus être utilisé pour vous connecter.',
            'not_you' => 'Si ce n’était pas vous, connectez-vous et vérifiez vos comptes associés ainsi que votre mot de passe.',
        ],
    ],
    'set_password' => [
        'subject' => 'Définissez votre mot de passe',
        'line' => 'Vous avez demandé à définir un mot de passe pour votre compte. Vous pourrez ensuite vous connecter aussi avec votre adresse e-mail et votre mot de passe.',
        'action' => 'Définir un mot de passe',
        'expire' => 'Ce lien expirera dans :count minutes.',
    ],
];
