<?php

return [
    'menu' => 'Notifications',
    'refused' => 'Impossible d’activer les notifications. Réessaie plus tard.',
    'settings' => [
        'title' => 'Notifications',
        'lead' => 'Une par jour maximum, le soir selon ton heure locale. Juste une ligne de texte, jamais d’images.',
        'unavailable' => 'Les notifications ne sont pas encore disponibles.',
        'unsupported' => 'Ce navigateur ne peut pas recevoir de notifications.',
        'ios_home_screen' => 'Sur iPhone et iPad, les notifications viennent du site ajouté à ton écran d’accueil : ajoute-le, ouvre-le depuis cet écran et active les notifications.',
        'blocked' => 'Les notifications sont bloquées dans ce navigateur. Pour les autoriser, ouvre les paramètres du site à côté de l’adresse et choisis « Autoriser » pour les notifications.',
        'off' => 'Les notifications sont désactivées sur cet appareil.',
        'turn_on' => 'Activer les notifications',
        'on' => 'Activées dans ce navigateur.',
        'on_app' => 'Activées dans cette appli.',
        'paused_until' => 'En pause jusqu’au :date.',
        'kinds_heading' => 'Ce que tu reçois',
        'pause' => 'Mettre en pause 7 jours',
        'resume' => 'Reprendre',
        'turn_off' => 'Désactiver sur cet appareil',
        'guest' => 'Ces choix sont liés à cet appareil. Connecte-toi pour les retrouver sur tous tes appareils, avec tes votes et tes résultats.',
        'saved' => 'Enregistré.',
        'turned_off' => 'Les notifications sont désactivées sur cet appareil.',
        'failed' => 'Un problème est survenu. Réessaie.',
    ],
    'kinds' => [
        'new_duel' => ['title' => 'Nouveaux duels', 'description' => 'Quand un nouveau duel est disponible.'],
        'rematch' => ['title' => 'Revanche', 'description' => 'Quand un adversaire qui t’a battu est prêt pour une revanche.'],
        'votes_waiting' => ['title' => 'Votes en attente', 'description' => 'Quand tes votes en tant qu’invité attendent toujours d’être associés à un compte.'],
        'come_back' => ['title' => 'Quoi de neuf', 'description' => 'Quand tu n’es pas passé·e depuis quelques jours.'],
        'top_of_day' => ['title' => 'Le top du jour', 'description' => 'Les posts qui ont reçu le plus de votes ce jour-là.'],
    ],
];
