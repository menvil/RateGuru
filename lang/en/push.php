<?php

return [
    'menu' => 'Notifications',
    'refused' => 'Notifications couldn’t be turned on. Try again later.',
    'settings' => [
        'title' => 'Notifications',
        'lead' => 'At most one a day, in the evening of your own time. Just a line of text, never pictures.',
        'unavailable' => 'Notifications aren’t available yet.',
        'unsupported' => 'This browser can’t receive notifications.',
        'ios_home_screen' => 'On iPhone and iPad, notifications come from the site added to your Home Screen: add it, open it from there and turn them on.',
        'blocked' => 'Notifications are blocked in this browser. To allow them, open the site settings next to the address and set Notifications to Allow.',
        'off' => 'Notifications are off on this device.',
        'turn_on' => 'Turn on notifications',
        'on' => 'On in this browser.',
        'on_app' => 'On in this app.',
        'paused_until' => 'Paused until :date.',
        'kinds_heading' => 'What you get',
        'pause' => 'Pause for 7 days',
        'resume' => 'Resume',
        'turn_off' => 'Turn off on this device',
        'guest' => 'These choices belong to this device. Sign in to keep them on every device, along with your votes and results.',
        'saved' => 'Saved.',
        'turned_off' => 'Notifications are off on this device.',
        'failed' => 'Something went wrong. Try again.',
    ],
    'kinds' => [
        'new_duel' => ['title' => 'New duels', 'description' => 'When a new duel is out.'],
        'rematch' => ['title' => 'Rematches', 'description' => 'When a rival you lost to is ready for a rematch.'],
        'votes_waiting' => ['title' => 'Votes waiting', 'description' => 'When your votes as a guest are still waiting for an account.'],
        'come_back' => ['title' => 'What’s new', 'description' => 'When you haven’t been here for a few days.'],
        'top_of_day' => ['title' => 'Top of the day', 'description' => 'The posts people voted on most that day.'],
    ],
];
