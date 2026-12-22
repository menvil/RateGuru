<?php

/*
 * ask-sites.php FILE — asks the running service, as each site of FILE would,
 * how many connections the site has open, and prints the numbers on one line.
 *
 * An answer proves more than a listening port: the process holds this site's
 * key and secret, not those of a file that has changed since it started.
 * Anything else ends with exit status 1 and the reason, never with a key.
 */

$file = json_decode((string) file_get_contents($argv[1]), true, flags: JSON_THROW_ON_ERROR);
$open = [];

foreach ($file['sites'] as $number => $site) {
    $path = '/apps/'.$site['id'].'/connections';
    $query = http_build_query([
        'auth_key' => $site['key'],
        'auth_timestamp' => time(),
        'auth_version' => '1.0',
    ]);
    $signature = hash_hmac('sha256', "GET\n{$path}\n{$query}", $site['secret']);

    $answer = @file_get_contents(
        'http://127.0.0.1:'.$file['port'].$path.'?'.$query.'&auth_signature='.$signature,
        context: stream_context_create(['http' => ['timeout' => 3, 'ignore_errors' => true]]),
    );
    $connections = json_decode((string) $answer, true)['connections'] ?? null;

    if (! is_int($connections)) {
        $status = $answer === false ? 'no answer' : (http_get_last_response_headers()[0] ?? 'an unexpected answer');
        fwrite(STDERR, 'site '.($number + 1).' ('.$site['hostnames'][0].'): '.$status."\n");

        exit(1);
    }

    $open[] = $connections;
}

echo implode(' ', $open), "\n";
