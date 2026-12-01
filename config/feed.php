<?php

return [
    'default_per_page' => env('FEED_DEFAULT_PER_PAGE', 12),
    'max_per_page' => env('FEED_MAX_PER_PAGE', 50),

    // Which posts a feed and a profile show by their picture's rating, unless
    // the page asks otherwise with ?mode=all|sfw|nsfw (FeedContentMode):
    // 'nsfw' (the NSFW ones and those not rated yet — a doubtful case is
    // NSFW), 'sfw' (only those rated SFW) or 'all'.
    'content_mode' => 'nsfw',
];
