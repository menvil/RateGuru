<?php

/*
 * Live updates: what a page is told the moment it happens (docs/architecture/live-updates.md). Literals only: nothing
 * here comes from the environment. The switch is the project's `live_updates` flag, and the keys are derived from this
 * site's APP_KEY (LiveUpdateKeys).
 */

return [

    // Where the site publishes: the host's own Reverb (infrastructure/config/live-updates.json), never a public address.
    'host' => '127.0.0.1',
    'port' => 18090,

    // How long one message may take, in seconds: it goes to this very host, so anything longer is a service in trouble.
    'client_options' => [
        'connect_timeout' => 0.5,
        'timeout' => 1,
        // Each address it was sent on to would have a second of its own.
        'allow_redirects' => false,
    ],

    // Seconds nothing is published for after a message that did not go: a notice to a thousand followers must not wait
    // out a thousand timeouts.
    'pause_after_failure' => 30,

    // Where a page connects: this path of the site's own address, which nginx passes on. A machine with no nginx in
    // front names Reverb itself in `address`, as in http://127.0.0.1:18090.
    'path' => '/live',
    'address' => null,

    // What a page goes by (resources/js/live-updates.js), in seconds.
    'page' => [
        // No connection for this long, and it asks the site by itself, this often.
        'late_after' => 10,
        'check_every' => 30,
        // Connected, it makes sure this seldom: a message may be lost, and what takes a notice away tells nobody.
        'look_every' => 300,
        // An answer of the site later than this is none.
        'answer_within' => 10,
        // Let go once nobody has looked at it for this long: the service holds a limited number of connections.
        'leave_after' => 300,
        // When the service restarts, every open page comes back at the same moment: each asks the site for its channel
        // up to this much later, so the site does not meet them all at once.
        'spread' => 15,
        // Turned away — the service is full, or does not know the site — it tries again after this long, and up to as
        // long again.
        'again_after' => 300,
    ],

];
