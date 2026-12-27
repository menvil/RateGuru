<?php

// In memory: the service keeps nothing between runs. Its process manager
// restarts it, never a signal left in a cache (reverb:restart).
return [
    'default' => 'array',
    'stores' => ['array' => ['driver' => 'array', 'serialize' => false]],
    'prefix' => 'live-updates',
];
