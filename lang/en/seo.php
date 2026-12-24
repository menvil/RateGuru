<?php

// The words search results and browser tabs show for a page (docs/architecture/seo.md, "Titles and descriptions").
return [
    'feed' => [
        'page_title' => 'Page :page',
    ],
    'sfw_feed' => [
        'title' => 'SFW posts',
        'description' => 'SFW posts on :site: no explicit photos or videos.',
    ],
    'post' => [
        'description' => ':title — see and rate this post on :site.',
    ],
    'profile' => [
        'title' => ':name (@:username)',
        'description' => 'Posts by :name (@:username) on :site.',
    ],
    'pages' => [
        'about' => 'What :site is and how it works.',
        'contact' => 'How to reach the :site team.',
        'cookies' => 'The cookies and browser storage :site uses.',
        'copyright' => 'How to report content on :site that infringes your copyright.',
        'guidelines' => 'The rules for posting, voting and commenting on :site.',
        'privacy' => 'What :site keeps about you, why, and for how long.',
        'terms' => 'The terms for using :site.',
    ],
];
