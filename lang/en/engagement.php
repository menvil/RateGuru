<?php

// Engagement on the site (docs/architecture/engagement.md, "On the site"): a member's level by their name, their
// journey, and the moment they reach a new level.
return [
    'level_short' => 'Lv :level',
    'level_named' => 'Level :level · :name',
    'level_reached' => 'You reached level :level',
    'medal_earned' => 'You earned a new medal',
    'medals_earned' => 'Medals for what you had already done: :count',
    'journey' => [
        'title' => 'My Guru Journey',
        'description' => 'Your level and XP, and what you have done on the site.',
        'xp' => ':xp XP',
        'to_next' => ':xp XP to level :level · :name',
        'top' => 'You have reached the top level.',
        'active_days' => 'Active days',
        'games_played' => 'Games played',
    ],
    'medals' => [
        'title' => 'Medals',
        'earned_of' => ':earned of :total',
        'hidden' => 'Hidden medal',
        'hidden_hint' => 'Earn it to see it.',
        'rarity' => ':share% of members have it',
        'rarity_short' => ':share%',
        'earned' => 'Earned',
        'not_yet' => 'Not earned yet',
        'earned_on' => 'You earned it on :date',
        'how' => 'How to earn it',
        'tiers' => 'Tiers',
        'recent' => 'Earned recently',
        'none_yet' => 'Nobody has earned it yet.',
        'next' => 'Your next achievements',
        'next_none' => 'No medal is in reach right now.',
        'progress' => ':counted of :needed',
        'tier' => [
            1 => 'Bronze',
            2 => 'Silver',
            3 => 'Gold',
            4 => 'Platinum',
            5 => 'Diamond',
        ],
    ],
    'moment' => [
        'title' => 'New level!',
        'body' => 'You are now level :level · :name.',
        'see_journey' => 'See your journey',
        'close' => 'Close',
        'medal_title' => 'New medal!',
        'medals_title' => 'New medals!',
        'see_medals' => 'See your medals',
    ],
    'settings' => [
        'show_level' => 'Show my level',
        'show_level_description' => 'Your level appears by your name for everyone. Off, nobody sees it but you.',
    ],
];
