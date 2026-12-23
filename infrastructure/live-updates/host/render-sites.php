<?php

/*
 * render-sites.php PORT — the sites the live-updates service answers, as its
 * config/reverb.php reads them.
 *
 * Standard input names one site a line, tab-separated: its connection limit,
 * its public host names (space-separated) and its APP_KEY. The keys never
 * travel as arguments, which every account of the host can read.
 *
 * A site's key and secret are derived from its APP_KEY, so the site works out
 * the same pair by itself and nothing has to be copied into its environment
 * file. Neither tells anything about the APP_KEY, or about another site's.
 */

$sites = [];

while (($line = fgets(STDIN)) !== false) {
    [$connections, $hostnames, $appKey] = explode("\t", rtrim($line, "\n"));

    $key = substr(bin2hex(hash_hkdf('sha256', $appKey, 32, 'live updates: key')), 0, 20);

    $sites[] = [
        'id' => $key,
        'key' => $key,
        'secret' => bin2hex(hash_hkdf('sha256', $appKey, 32, 'live updates: secret')),
        'hostnames' => explode(' ', $hostnames),
        'connections' => (int) $connections,
    ];
}

echo json_encode(['port' => (int) $argv[1], 'sites' => $sites], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR), "\n";
