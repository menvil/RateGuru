<?php

// Engagement on the site (docs/architecture/engagement.md, "On the site"): a member's level by their name, their
// journey, and the moment they reach a new level.
return [
    'level_short' => 'Lv :level',
    'level_named' => 'Level :level · :name',
    'level_reached' => 'You reached level :level',
    'journey' => [
        'title' => 'My Guru Journey',
        'description' => 'Your level and XP, and what you have done on the site.',
        'level' => 'Level',
        'xp' => ':xp XP',
        'to_next' => ':xp XP to level :level · :name',
        'top' => 'You have reached the top level.',
        'active_days' => 'Active days',
        'games_played' => 'Games played',
    ],
    'moment' => [
        'title' => 'New level!',
        'body' => 'You are now level :level · :name.',
        'see_journey' => 'See your journey',
        'close' => 'Close',
    ],
    'settings' => [
        'show_level' => 'Show my level',
        'show_level_description' => 'Your level appears by your name for everyone. Off, nobody sees it but you.',
    ],
];
