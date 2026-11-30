<?php

/*
 * Staging is behind a password, for everyone: no client is let past it by
 * what it calls itself. A User-Agent is the client's to choose, so an
 * exception by User-Agent — once made for the bots that build link previews
 * — opened all of staging, its sign-in page and administration included, to
 * anyone who sent one. These tests read the committed vhost.
 */

it('asks every request on staging for the password', function () {
    preg_match_all('/^\s*(auth_basic\w*)\s+(.+);$/m', stagingVhost(), $directives, PREG_SET_ORDER);

    expect(array_map(fn (array $directive): string => $directive[1].' '.$directive[2], $directives))->toBe([
        'auth_basic "RateGuru staging"',
        'auth_basic_user_file /etc/nginx/rateguru-staging.htpasswd',
    ]);
});

it('lets no client past the password by what it calls itself', function () {
    expect(stagingVhost())
        ->not->toContain('$http_user_agent')
        ->not->toMatch('/auth_basic\s+off/')
        ->not->toMatch('/auth_basic\s+\$/');
});
