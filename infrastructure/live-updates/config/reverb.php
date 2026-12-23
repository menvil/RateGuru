<?php

/*
 * Every site of the host is an application of its own here, from the file its
 * installer writes: its id, key, secret and limit. One site's key opens
 * nothing of another's, and neither can take the other's connections.
 *
 * One process holds about a thousand connections: PHP's stream_select() takes
 * no more, and going past it stops the process for everyone. The limits of all
 * the sites together stay below that, and nginx holds them to it too.
 */

$sites = json_decode((string) file_get_contents($_SERVER['LIVE_UPDATES_SITES'] ?? '/etc/rateguru-live-updates/sites.json'), true, flags: JSON_THROW_ON_ERROR);

return [
    'default' => 'reverb',

    'servers' => [
        'reverb' => [
            // The host's own address only: nginx brings the browsers, and the sites publish from the host.
            'host' => '127.0.0.1',
            'port' => $sites['port'],
            'path' => '',
            'hostname' => null,
            'options' => ['tls' => []],
            'max_request_size' => 10_000,
            'scaling' => ['enabled' => false],
            'pulse_ingest_interval' => 15,
            'telescope_ingest_interval' => 15,
        ],
    ],

    'apps' => [
        'provider' => 'config',

        'apps' => array_map(fn (array $site): array => [
            'app_id' => $site['id'],
            'key' => $site['key'],
            'secret' => $site['secret'],
            'options' => [],
            'allowed_origins' => $site['hostnames'],
            'ping_interval' => 60,
            'activity_timeout' => 30,
            'max_connections' => $site['connections'],
            'max_message_size' => 10_000,
            'max_channels_per_connection' => 20,
            'accept_client_events_from' => 'members',
            'rate_limiting' => ['enabled' => true, 'max_attempts' => 60, 'decay_seconds' => 60, 'terminate_on_limit' => false],
        ], $sites['sites']),
    ],
];
