<?php

/*
 * Web push (docs/architecture/push.md). Literals only: nothing here comes
 * from the environment. The switch, the mode and the VAPID keys are the
 * push_settings row's, set in Growth → Notifications.
 */

return [

    /*
     * The push services a subscription's address may point at, by host: an
     * entry starting with a dot matches that suffix, any other the host
     * exactly. Chrome, Opera, Samsung Internet, Brave and Edge on Android
     * use Google's; Firefox Mozilla's; Safari on macOS and iOS Apple's; Edge
     * on Windows Microsoft's. An address elsewhere is refused at subscribe
     * time, and never sent to.
     */
    'services' => [
        'fcm.googleapis.com',
        'updates.push.services.mozilla.com',
        'web.push.apple.com',
        '.notify.windows.com',
    ],

    // How long a push service keeps a message for a device that is offline: past it, the message is dropped, so one
    // meant for the evening never arrives in the middle of the night.
    'ttl_seconds' => 4 * 3600,

    // Pushes sent to the services at a time.
    'concurrency' => 50,

    // Active subscriptions one account keeps: a new one past it retires the one seen longest ago.
    'subscriptions_per_account' => 10,

    // The hour the daily push goes at, in each person's own time.
    'send_at' => '19:00',

    // A person's run of pushes left unopened that stops their pushes, so the browser never takes the permission back.
    'stop_after_unopened' => 5,

    // A browser's time zone that cannot be read is taken as this.
    'default_timezone' => 'UTC',

];
