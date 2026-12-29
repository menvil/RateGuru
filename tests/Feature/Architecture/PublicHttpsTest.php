<?php

use Illuminate\Support\Facades\File;

/**
 * infrastructure/scripts/prepare-public-https: the public site of tits-guru
 * from http-acme-ready to tls-ready — HTTPS with Certbot's certificate and 503
 * to everyone, ACME kept on port 80 — and, at GO LIVE only, to public-active
 * and back; with the renewal hook that keeps the certificate served.
 *
 * Run against the simulated host of PublicHttpTest (tests/Pest.php); the same
 * against a real Nginx with real certificates is
 * tests/Support/real-nginx/scenario.sh.
 */
beforeEach(function () {
    $this->host = publicHttpHost();
});

afterEach(function () {
    publicHttpCleanup($this->host);
});

it('renders tls-ready: ACME and a redirect on port 80, Certbot\'s certificate and a 503 on 443 — and nothing of the application', function () {
    $render = publicHttpsRender('tls-ready');

    expect($render)
        ->toStartWith("# RateGuru target tits-guru — public HTTP endpoint.\n#\n# State tls-ready:")
        ->toContain("    location ~ ^/\\.well-known/acme-challenge/[A-Za-z0-9_-]+\$ {\n        root /var/www/html;\n        disable_symlinks on from=\$document_root;")
        ->toContain("    location / {\n        return 301 https://\$host\$request_uri;\n    }")
        ->toContain("    listen 443 ssl;\n    listen [::]:443 ssl;\n")
        ->toContain("    ssl_certificate /etc/letsencrypt/live/tits.guru/fullchain.pem;\n    ssl_certificate_key /etc/letsencrypt/live/tits.guru/privkey.pem;\n")
        ->toContain("        add_header Retry-After 3600 always;\n        add_header Cache-Control \"no-store\" always;\n        default_type text/plain;\n        return 503 \"Service Unavailable\\n\";");

    $directives = implode("\n", array_filter(explode("\n", $render), static fn (string $line): bool => ! str_starts_with(ltrim($line), '#')));
    // Closed to everyone, it stays on TCP: no QUIC listener, and nothing that sends a browser to one.
    foreach (['default_server', 'fastcgi', 'php', 'proxy_pass', 'auth_basic', 'Strict-Transport-Security', '/home/www/rateguru', 'index ', 'archive', 'quic', 'http3', 'Alt-Svc'] as $forbidden) {
        expect(str_contains($directives, $forbidden))->toBeFalse("tls-ready renders {$forbidden}");
    }
    expect(substr_count($directives, 'root '))->toBe(1);
    expect(substr_count($directives, 'server {'))->toBe(2);
});

it('renders public-active through the target\'s own release and PHP-FPM pool, never staging\'s', function () {
    $render = publicHttpsRender('public-active');
    $target = json_decode(File::get(base_path('infrastructure/config/deployment-targets.json')), true)['targets'];

    $directives = implode("\n", array_filter(explode("\n", $render), static fn (string $line): bool => ! str_starts_with(ltrim($line), '#')));
    expect($directives)
        ->toContain("    root {$target['tits-guru']['application_root']}/current/public;")
        ->toContain("        fastcgi_pass unix:{$target['tits-guru']['php_fpm']['socket']};")
        ->toContain('        fastcgi_param HTTPS on;')
        ->toContain("    location / {\n        return 301 https://\$host\$request_uri;\n    }")
        // The largest video upload fits, and post media is cached for a week and
        // served as files only, never handed to PHP.
        ->toContain("    client_max_body_size 64m;\n")
        // Text answers go out compressed, and a browser keeps every fingerprinted build file for good.
        ->toContain("    gzip on;\n    gzip_vary on;\n    gzip_comp_level 5;\n    gzip_min_length 1024;\n")
        ->toContain("    location /build/assets/ {\n        add_header Cache-Control \"public, max-age=31536000, immutable\";\n        ".NGINX_ALT_SVC."\n\n        try_files \$uri =404;\n    }\n")
        ->toContain("    location ^~ /storage/media/ {\n        add_header Cache-Control \"public, max-age=604800\";\n")
        ->toContain("        location ~ /\\. {\n            deny all;\n        }\n\n")
        ->toContain("        location ~ \\.avif\$ {\n            types { }\n            default_type image/avif;\n            try_files \$uri =404;\n        }\n\n        try_files \$uri =404;\n    }\n")
        // The upload endpoint takes a 95 MB video and its envelope: under the 100 MB Cloudflare's proxy lets one request carry.
        ->toContain("    location ~ ^/livewire(-[0-9a-f]+)?/upload-file\$ {\n        client_max_body_size 96m;\n")
        ->toContain("        fastcgi_param SCRIPT_FILENAME \$realpath_root/index.php;\n")
        // The render's own word, which --refresh reads to prove the change was taken.
        ->toContain("    location = /.well-known/rateguru-render {\n        add_header Cache-Control \"no-store\" always;\n        ".NGINX_ALT_SVC."\n        default_type text/plain;\n        return 200 \"http3\\n\";\n    }\n")
        ->not->toContain($target['staging-main']['application_root'])
        ->not->toContain($target['staging-main']['php_fpm']['socket'])
        ->not->toContain('default_server')
        ->not->toContain('auth_basic')
        ->not->toContain('Strict-Transport-Security');

    // The upload endpoint holds a browser's largest video (which itself fits one request through Cloudflare's
    // proxy) and its envelope, with a megabyte to spare and no more.
    preg_match('/upload-file\$ \{\n        client_max_body_size (\d+)m;/', $render, $limit);
    expect((int) ($limit[1] ?? 0) * 1024 * 1024)
        ->toBeGreaterThan((int) config('uploads.videos.max_upload_kilobytes') * 1024 + 64 * 1024)
        ->toBeLessThanOrEqual(((int) config('uploads.videos.max_upload_kilobytes') + 1024) * 1024);
});

it('speaks HTTP/3 on the live site with a plain QUIC listener, and says so on every answer, as staging does', function () {
    $render = publicHttpsRender('public-active');
    expect(preg_match_all('/^server \{\n.*?^\}\n?/ms', $render, $servers))->toBe(2);
    [$http, $https] = $servers[0];

    // The 443 server listens for QUIC beside TCP, and gives the socket no option: those are the host's
    // one QUIC listener's. Every level that sets a header of its own says Alt-Svc again.
    expect(nginxHttp3Problems($https))->toBe([])
        ->and(nginxHttp3Problems(stagingPublicServerBlock()))->toBe([])
        ->and($https)->toContain("    listen 443 ssl;\n    listen [::]:443 ssl;\n")
        ->toContain('/etc/nginx/conf.d/rateguru-quic.conf')
        ->and(substr_count($render, NGINX_ALT_SVC))->toBe(4);

    // Port 80 only sends a browser on to HTTPS, and says nothing of HTTP/3.
    expect($http)->not->toContain('quic')->not->toContain('Alt-Svc');

    // The live site and staging listen for QUIC the same way.
    $http3 = static fn (string $block): array => array_values(array_filter(
        array_map('trim', explode("\n", executableSourceLines($block))),
        static fn (string $line): bool => str_contains($line, ' quic') || $line === 'http3 on;',
    ));
    expect($http3($https))->toBe($http3(stagingPublicServerBlock()))->toBe(['listen 443 quic;', 'listen [::]:443 quic;', 'http3 on;']);
});

it('types AVIF post media as staging does, behind the dotfile rule and with the week\'s cache', function () {
    // The two sites serve the same media: the location is the same on both.
    $media = nginxLocationBody(publicHttpsRender('public-active'), '^~ /storage/media/');
    expect($media)->toBe(nginxLocationBody(stagingPublicServerBlock(), '^~ /storage/media/'));

    // Nested locations are tried in order and the first that matches wins: a
    // hidden .avif reaches the dotfile rule only while it comes first.
    $dotfiles = strpos($media, "        location ~ /\\. {\n");
    $avif = strpos($media, "        location ~ \\.avif\$ {\n");
    expect($dotfiles)->not->toBeFalse();
    expect($avif)->toBeGreaterThan($dotfiles);

    // A level with an add_header of its own inherits none from the one
    // above: the AVIF location has none, so the week's cache reaches it.
    preg_match('/^        location ~ \\\\\.avif\$ \{\n(.*?)^        \}/ms', $media, $nested);
    expect($nested[1] ?? null)->not->toBeNull()
        ->not->toContain('add_header')
        ->toContain("            types { }\n            default_type image/avif;\n")
        ->toContain('try_files $uri =404;');
});

it('passes a page\'s live updates on as staging does, but for each site\'s own count', function () {
    $location = static fn (string $block): string => (string) preg_replace('/limit_conn \w+ \d+;/', 'limit_conn ZONE COUNT;', nginxLocationBody($block, '^~ /live/app/'));
    $render = publicHttpsRender('public-active');

    expect($location($render))->toContain('limit_conn ZONE COUNT;')->toBe($location(stagingPublicServerBlock()));

    // The count is the site's own: Nginx refuses a zone two files define.
    preg_match_all('/^limit_conn_zone \$server_name zone=(\w+):64k;$/m', $render.stagingVhost(), $zones);
    expect($zones[1])->toHaveCount(2)->and(array_unique($zones[1]))->toHaveCount(2);
    expect($render)->toContain("        limit_conn {$zones[1][0]} ");

    // A closed site passes nothing on.
    expect(publicHttpsRender('tls-ready'))->not->toContain('limit_conn')->not->toContain('/live/app/');
});

it('compresses and caches the live site\'s text and build files as staging does', function () {
    // The two sites serve the same build: a type compressed or a build file kept on one is on the other.
    $render = publicHttpsRender('public-active');
    $directives = static fn (string $block): array => preg_match_all('/^    gzip\w* .*;$/m', $block, $found) ? $found[0] : [];

    expect($directives($render))->not->toBeEmpty()->toBe($directives(stagingPublicServerBlock()));
    expect(nginxLocationBody($render, '/build/assets/'))->toBe(nginxLocationBody(stagingPublicServerBlock(), '/build/assets/'));
});

it('takes http-acme-ready to tls-ready with one validated reload, installing the renewal hook and changing nothing else', function () {
    publicHttpsReady($this->host);
    $tree = publicHttpTree($this->host);
    $mailHook = publicHttpsIdentity($this->host, PUBLIC_HTTPS_MAIL_HOOK);

    [$exit, $output] = publicHttpsRun($this->host, 'check');
    expect($exit)->toBe(0, $output);
    expect(publicHttpsResult($output))->toMatchArray(['mode' => 'check', 'status' => 'pass', 'state' => 'http-acme-ready', 'certificate' => 'valid', 'hook' => 'absent', 'changed' => false]);
    expect(publicHttpLog($this->host, 'mutations.log'))->toBe('');

    [$exit, $output] = publicHttpsRun($this->host, 'apply');

    expect($exit)->toBe(0, $output);
    expect(publicHttpsResult($output))->toMatchArray([
        'mode' => 'apply', 'status' => 'pass', 'state' => 'tls-ready', 'lifecycle' => 'planned', 'certificate' => 'valid',
        'hook' => 'installed', 'changed' => true, 'reloaded' => true, 'rolled_back' => false, 'ipv6_loopback' => 'available',
    ]);
    expect(file_get_contents($this->host['fs'].PUBLIC_HTTP_FILE))->toBe(publicHttpsRender('tls-ready'));
    expect(readlink($this->host['fs'].PUBLIC_HTTP_LINK))->toBe(PUBLIC_HTTP_FILE);
    expect(substr(sprintf('%o', fileperms($this->host['fs'].PUBLIC_HTTPS_HOOK)), -4))->toBe('0755');
    expect(publicHttpLog($this->host, 'mutations.log'))->toBe("systemctl reload nginx\n");

    expect($output)
        ->toContain('PASS     certificate:tits.guru')
        ->toContain('PASS     certificate:renewal')
        ->toContain('PASS     nginx:default:*:443                          the default server for HTTPS names nobody lists is /etc/nginx/sites-enabled/mailpit-staging#1, not the public site')
        ->toContain('PASS     route:mailpit.staging.myprojects.pp.ua:*:443')
        ->toContain('[apply] the candidate keeps every MX host, every other HTTPS name and every default server where it was')
        ->toContain('[apply] every MX host, every other HTTPS site and every unlisted name answers exactly as before')
        ->toContain('PASS     https:tits.guru@127.0.0.1                    a verified certificate, and / is 503 with Retry-After 3600 and Cache-Control: no-store')
        ->toContain('PASS     https:tits.guru@[::1]:php                    /index.php is the same 503 — no PHP is executed')
        ->toContain('PASS     http:tits.guru@127.0.0.1                     everything but the challenge is a 301 to https://tits.guru')
        ->toContain('PASS     http:tits.guru@127.0.0.1:acme                an absent challenge is 404 from /var/www/html — HTTP-01 stays')
        ->toContain('PASS     answer:mx1.tits.guru@127.0.0.1');
    expect(strpos($output, 'CANDIDATE'))->toBeLessThan(strpos($output, '[apply] Nginx reloaded'));

    // Nothing else: every other site, the webroot, Certbot's certificates and the mail listener's hook.
    expect(publicHttpTree($this->host))->toBe($tree);
    expect(publicHttpsIdentity($this->host, PUBLIC_HTTPS_MAIL_HOOK))->toBe($mailHook);
});

it('is a no-op the second time: nothing written, nothing reloaded', function () {
    publicHttpsTlsReady($this->host);
    $site = publicHttpsIdentity($this->host, PUBLIC_HTTP_FILE);
    $hook = publicHttpsIdentity($this->host, PUBLIC_HTTPS_HOOK);

    [$exit, $output] = publicHttpsRun($this->host, 'apply');

    expect($exit)->toBe(0, $output);
    expect(publicHttpsResult($output))->toMatchArray(['status' => 'pass', 'state' => 'tls-ready', 'changed' => false, 'reloaded' => false]);
    expect($output)->toContain('no-op: the public site is tls-ready and answering');
    expect(publicHttpLog($this->host, 'mutations.log'))->toBe('');
    expect(publicHttpsIdentity($this->host, PUBLIC_HTTP_FILE))->toBe($site);
    expect(publicHttpsIdentity($this->host, PUBLIC_HTTPS_HOOK))->toBe($hook);
});

it('works the same on a host that disables IPv6, asking 127.0.0.1 alone', function () {
    publicHttpIpv6($this->host, 'disabled');
    publicHttpsReady($this->host);

    foreach (['apply' => 'tls-ready', 'verify' => 'tls-ready', 'rollback' => 'http-acme-ready'] as $mode => $state) {
        publicHttpResetLogs($this->host);
        [$exit, $output] = publicHttpsRun($this->host, $mode);
        expect($exit)->toBe(0, $output);
        expect(publicHttpsResult($output))->toMatchArray(['status' => 'pass', 'state' => $state, 'ipv6_loopback' => 'disabled']);
        expect($output)->toContain('SKIP     probes:[::1]');
        expect(publicHttpLog($this->host, 'reads.log'))->not->toContain('[::1]');
    }
});

it('keeps prepare-public-http off the site once it is tls-ready: its apply and rollback refuse', function () {
    publicHttpsTlsReady($this->host);
    $site = publicHttpsIdentity($this->host, PUBLIC_HTTP_FILE);

    foreach (['apply' => 'APPLY: REFUSED', 'rollback' => 'ROLLBACK: REFUSED'] as $mode => $verdict) {
        [$exit, $output] = publicHttpRun($this->host, $mode);
        expect($exit)->toBe(1, $output);
        expect($output)
            ->toContain('it holds an HTTPS configuration (a 443 listener or a certificate) — the public site has passed to the HTTPS installer')
            ->toContain($verdict);
    }

    expect(publicHttpsIdentity($this->host, PUBLIC_HTTP_FILE))->toBe($site);
    expect(publicHttpLog($this->host, 'mutations.log'))->toBe('');
});

it('rolls tls-ready back to the exact http-acme-ready, removing its hook and keeping every certificate', function () {
    publicHttpsReady($this->host);
    $tree = publicHttpTree($this->host);
    [$exit, $output] = publicHttpsRun($this->host, 'apply');
    expect($exit)->toBe(0, $output);
    $certbot = publicHttpsCertbotTree($this->host);
    publicHttpResetLogs($this->host);

    [$exit, $output] = publicHttpsRun($this->host, 'rollback');

    expect($exit)->toBe(0, $output);
    expect(publicHttpsResult($output))->toMatchArray(['mode' => 'rollback', 'status' => 'pass', 'state' => 'http-acme-ready', 'hook' => 'absent', 'changed' => true, 'reloaded' => true]);
    expect(file_get_contents($this->host['fs'].PUBLIC_HTTP_FILE))->toBe(publicHttpRender());
    expect(file_exists($this->host['fs'].PUBLIC_HTTPS_HOOK))->toBeFalse();
    expect(publicHttpsCertbotTree($this->host))->toBe($certbot);
    expect(publicHttpTree($this->host))->toBe($tree);
    expect(publicHttpLog($this->host, 'mutations.log'))->toBe("systemctl reload nginx\n");

    // prepare-public-http owns it again, and verifies it.
    [$exit, $output] = publicHttpRun($this->host, 'verify');
    expect($exit)->toBe(0, $output);
    expect(publicHttpResult($output))->toMatchArray(['state' => 'http-acme-ready']);

    // And a second rollback is a no-op.
    publicHttpResetLogs($this->host);
    [$exit, $output] = publicHttpsRun($this->host, 'rollback');
    expect($exit)->toBe(0, $output);
    expect(publicHttpsResult($output))->toMatchArray(['status' => 'pass', 'state' => 'http-acme-ready', 'changed' => false, 'reloaded' => false]);
    expect(publicHttpLog($this->host, 'mutations.log'))->toBe('');
});

it('refuses a certificate it cannot serve, changing nothing', function (callable $arrange, string $reported) {
    publicHttpsReady($this->host);
    $arrange($this->host);
    $tree = publicHttpTree($this->host);

    [$exit, $output] = publicHttpsRun($this->host, 'apply');

    expect($exit)->toBe(1, $output);
    expect($output)->toContain($reported)->toContain('APPLY: REFUSED');
    expect(publicHttpsResult($output))->toMatchArray(['status' => 'fail', 'state' => 'http-acme-ready', 'changed' => false, 'reloaded' => false]);
    expect(file_get_contents($this->host['fs'].PUBLIC_HTTP_FILE))->toBe(publicHttpRender());
    expect(file_exists($this->host['fs'].PUBLIC_HTTPS_HOOK))->toBeFalse();
    expect(publicHttpTree($this->host))->toBe($tree);
    expect(publicHttpLog($this->host, 'mutations.log'))->toBe('');
    expect($output)->not->toContain(MAIL_TLS_KEY_SECRET);
})->with([
    'no lineage' => [function (array $host): void {
        exec('rm -rf '.escapeshellarg($host['fs'].'/etc/letsencrypt/live/tits.guru'));
    }, 'FAIL     certificate:tits.guru'],
    'expired' => [function (array $host): void {
        publicHttpsLineage($host, ['days' => 0], null, 2);
    }, 'the certificate has expired, or expires within 14 days'],
    'expiring within 14 days' => [function (array $host): void {
        publicHttpsLineage($host, ['days' => 10], null, 2);
    }, 'the certificate has expired, or expires within 14 days'],
    'another name' => [function (array $host): void {
        publicHttpsLineage($host, ['names' => 'www.tits.guru'], null, 2);
    }, 'the certificate does not cover tits.guru'],
    'untrusted' => [function (array $host): void {
        publicHttpsLineage($host, ['trusted' => 'no'], null, 2);
    }, 'the certificate does not chain to a trusted certificate authority'],
    'another key' => [function (array $host): void {
        publicHttpsLineage($host, [], 'k9', 2);
    }, 'the private key does not belong to the certificate'],
    'no certificate in the file' => [function (array $host): void {
        file_put_contents($host['fs'].'/etc/letsencrypt/archive/tits.guru/fullchain1.pem', "not a certificate\n");
    }, 'holds no certificate'],
    'a live file, not a link' => [function (array $host): void {
        $live = $host['fs'].'/etc/letsencrypt/live/tits.guru/fullchain.pem';
        $content = file_get_contents($live);
        unlink($live);
        file_put_contents($live, $content);
    }, '/etc/letsencrypt/live/tits.guru/fullchain.pem is not a link to a regular file'],
    'a link out of the archive' => [function (array $host): void {
        $live = $host['fs'].'/etc/letsencrypt/live/tits.guru/privkey.pem';
        file_put_contents($host['scratch'].'/elsewhere.pem', mailInboundTestKey());
        unlink($live);
        symlink($host['scratch'].'/elsewhere.pem', $live);
    }, '/etc/letsencrypt/live/tits.guru/privkey.pem is not a link to a regular file'],
    'a key everyone can read' => [function (array $host): void {
        chmod($host['fs'].'/etc/letsencrypt/archive/tits.guru/privkey1.pem', 0o644);
    }, 'is readable by its group or by everyone — it is not trusted'],
    'a key its group can read' => [function (array $host): void {
        chmod($host['fs'].'/etc/letsencrypt/archive/tits.guru/privkey1.pem', 0o640);
    }, 'is readable by its group or by everyone — it is not trusted'],
    'an archive others may write' => [function (array $host): void {
        chmod($host['fs'].'/etc/letsencrypt/archive/tits.guru', 0o777);
    }, 'is not a real directory of'],
    'no renewal configuration' => [function (array $host): void {
        unlink($host['fs'].'/etc/letsencrypt/renewal/tits.guru.conf');
    }, 'FAIL     certificate:renewal'],
    'a renewal that edits Nginx' => [function (array $host): void {
        $conf = $host['fs'].'/etc/letsencrypt/renewal/tits.guru.conf';
        file_put_contents($conf, str_replace('authenticator = webroot', 'authenticator = nginx', file_get_contents($conf)));
    }, 'does not renew through the webroot /var/www/html'],
    'no deploy hook directory' => [function (array $host): void {
        exec('rm -rf '.escapeshellarg($host['fs'].'/etc/letsencrypt/renewal-hooks'));
    }, 'FAIL     certificate:hooks'],
]);

it('serves the key as Certbot writes it, 0600, and refuses a renewed key its group can read — in the installer and the renewal hook alike', function () {
    publicHttpsTlsReady($this->host);
    expect(fileperms($this->host['fs'].'/etc/letsencrypt/archive/tits.guru/privkey1.pem') & 0o777)->toBe(0o600);

    [$exit, $output] = publicHttpsRun($this->host, 'verify');
    expect($exit)->toBe(0, $output);
    expect(publicHttpsResult($output))->toMatchArray(['status' => 'pass', 'certificate' => 'valid']);

    // Certbot renews, and the renewed key is left readable by its group.
    publicHttpsLineage($this->host, [], null, 2);
    chmod($this->host['fs'].'/etc/letsencrypt/archive/tits.guru/privkey2.pem', 0o640);
    publicHttpResetLogs($this->host);

    [$exit, $output] = publicHttpsHook($this->host, $this->host['fs'].'/etc/letsencrypt/live/tits.guru');
    expect($exit)->toBe(1, $output);
    expect($output)->toContain('is refused, and Nginx is not reloaded')->toContain('is readable by its group or by everyone — it is not trusted');
    expect(publicHttpLog($this->host, 'mutations.log'))->toBe('');

    [$exit, $output] = publicHttpsRun($this->host, 'verify');
    expect($exit)->toBe(1, $output);
    expect(publicHttpsResult($output))->toMatchArray(['status' => 'fail', 'certificate' => 'invalid']);
});

it('starts only from http-acme-ready: not before Prepare tits.guru public HTTP, and never from a site it does not know', function (callable $arrange, string $reported) {
    publicHttpsLineage($this->host);
    $arrange($this->host);

    [$exit, $output] = publicHttpsRun($this->host, 'apply');

    expect($exit)->toBe(1, $output);
    expect($output)->toContain($reported)->toContain('APPLY: REFUSED');
    expect(file_exists($this->host['fs'].PUBLIC_HTTPS_HOOK))->toBeFalse();
    expect(publicHttpLog($this->host, 'mutations.log'))->toBe('');
})->with([
    'not prepared' => [fn (array $host) => null, 'FAIL     state                                        not-prepared — the public site does not exist yet'],
    'a hand-edited site' => [function (array $host): void {
        publicHttpInstalled($host);
        file_put_contents($host['fs'].PUBLIC_HTTP_FILE, publicHttpRender()."# edited\n");
    }, 'it is none of the known renders'],
]);

it('refuses where the public site would become the default server for HTTPS', function () {
    publicHttpCleanup($this->host);
    $this->host = publicHttpHost(['sites' => ['default' => PUBLIC_HTTP_DEFAULT_SITE]]);
    publicHttpsReady($this->host);

    [$exit, $output] = publicHttpsRun($this->host, 'apply');

    expect($exit)->toBe(1, $output);
    expect($output)
        ->toContain('FAIL     nginx:default:*:443                          no other site listens on *:443: the public site would become the default server for every HTTPS name')
        ->toContain('APPLY: REFUSED');
    expect(file_get_contents($this->host['fs'].PUBLIC_HTTP_FILE))->toBe(publicHttpRender());
});

it('puts http-acme-ready back, hook and all, when the change fails', function (string $toggle, string $reported, string $mutations) {
    publicHttpsReady($this->host);
    $tree = publicHttpTree($this->host);
    $certbot = publicHttpsCertbotTree($this->host);
    publicHttpToggle($this->host, $toggle);

    [$exit, $output] = publicHttpsRun($this->host, 'apply');

    expect($exit)->toBe(1, $output);
    expect(publicHttpsResult($output))->toMatchArray(['status' => 'fail', 'state' => 'http-acme-ready', 'rolled_back' => true, 'changed' => false]);
    expect($output)->toContain($reported)->toContain('RESTORED: the public site is http-acme-ready again');
    expect(file_get_contents($this->host['fs'].PUBLIC_HTTP_FILE))->toBe(publicHttpRender());
    expect(file_exists($this->host['fs'].PUBLIC_HTTPS_HOOK))->toBeFalse();
    expect(publicHttpTree($this->host))->toBe($tree);
    expect(publicHttpsCertbotTree($this->host))->toBe($certbot);
    expect(publicHttpLog($this->host, 'mutations.log'))->toBe($mutations);
})->with([
    'nginx -t refuses the candidate' => ['nginx-t-fail-with-https', 'nginx -t fails with tls-ready in place', ''],
    'the reload fails' => ['reload-fail-once', 'systemctl reload nginx failed', "systemctl reload nginx\nsystemctl reload nginx\n"],
    'HTTPS does not verify after the reload' => ['https-untrusted', 'does not answer as tls-ready', "systemctl reload nginx\nsystemctl reload nginx\n"],
    'the site takes other HTTPS names after the reload' => ['https-takes-every-name', 'answers differently', "systemctl reload nginx\nsystemctl reload nginx\n"],
]);

it('puts tls-ready back after a failed rollback, and proves it by its 503 whatever the certificate', function (array $card) {
    publicHttpsTlsReady($this->host);
    // The certificate no browser accepts may be why the site is being rolled back.
    publicHttpsLineage($this->host, $card, null, 2);
    publicHttpToggle($this->host, 'reload-fail-once');

    [$exit, $output] = publicHttpsRun($this->host, 'rollback');

    expect($exit)->toBe(1, $output);
    expect(publicHttpsResult($output))->toMatchArray(['status' => 'fail', 'state' => 'tls-ready', 'rolled_back' => true, 'changed' => false]);
    expect($output)->toContain('RESTORED: the public site is tls-ready again')->not->toContain('CRITICAL');
    expect(file_get_contents($this->host['fs'].PUBLIC_HTTP_FILE))->toBe(publicHttpsRender('tls-ready'));
    expect(file_exists($this->host['fs'].PUBLIC_HTTPS_HOOK))->toBeTrue();

    // Run again, the rollback itself never needed the certificate.
    [$exit, $output] = publicHttpsRun($this->host, 'rollback');
    expect($exit)->toBe(0, $output);
    expect(publicHttpsResult($output))->toMatchArray(['status' => 'pass', 'state' => 'http-acme-ready']);
})->with([
    'expired' => [['days' => 0]],
    'untrusted' => [['trusted' => 'no']],
]);

it('says CRITICAL, and exits 2, when http-acme-ready cannot be proved back', function () {
    publicHttpsReady($this->host);
    publicHttpToggle($this->host, 'reload-fail');

    [$exit, $output] = publicHttpsRun($this->host, 'apply');

    expect($exit)->toBe(2, $output);
    expect(publicHttpsResult($output))->toMatchArray(['status' => 'critical', 'state' => 'unknown']);
    expect($output)->toContain('CRITICAL: the apply of the public site failed AND the return to http-acme-ready could not be proved');
    expect(file_get_contents($this->host['fs'].PUBLIC_HTTP_FILE))->toBe(publicHttpRender());
});

it('ends its wait only past the reload\'s overlap: the connection after it reaches the new configuration, not an old worker', function (callable $arrange, string $state) {
    $arrange($this->host);
    file_put_contents($this->host['fs'].PUBLIC_HTTP_FILE, $state === 'http-acme-ready' ? publicHttpRender() : publicHttpsRender($state));
    // For a second after the reload, every connection but the first still
    // reaches an old worker.
    file_put_contents($this->host['toggles'].'/reload-overlap', '1000');

    $next = publicHttpBash(<<<'BASH'
        set -Eeuo pipefail
        source infrastructure/scripts/prepare-public-https
        TARGET_ID=tits-guru
        MODE=verify
        begin_https_run >/dev/null
        "${SYSTEMCTL_BIN}" reload nginx
        wait_for_state "${STATE}"
        case "${STATE}" in
            http-acme-ready) is_ours "$(probe 127.0.0.1 tits.guru /)" && echo new || echo old ;;
            tls-ready) is_https_closed "$(https_probe 127.0.0.1 tits.guru / verified)" && echo new || echo old ;;
            public-active) is_https_closed "$(https_probe 127.0.0.1 tits.guru / verified)" && echo old || echo new ;;
        esac
        rm -rf -- "${WORK}"
        BASH, [...$this->host['env'], 'STATE' => $state, 'RATEGURU_PUBLICHTTP_RELOAD_OVERLAP' => '1.2']);

    expect($next)->toBe("new\n");
})->with([
    'to tls-ready' => [fn (array $host) => publicHttpsReady($host), 'tls-ready'],
    'back to http-acme-ready' => [fn (array $host) => publicHttpsTlsReady($host), 'http-acme-ready'],
    'to public-active' => [fn (array $host) => publicHttpsTlsReady($host), 'public-active'],
]);

it('passes every change through a reload\'s overlap', function (callable $arrange, string $mode, string $state) {
    $env = $arrange($this->host);
    // For a second after the reload, every connection but the first still
    // reaches an old worker, as Nginx's own overlap of the two does briefly.
    file_put_contents($this->host['toggles'].'/reload-overlap', '1000');

    [$exit, $output] = publicHttpsRun($this->host, $mode, [...$env, 'RATEGURU_PUBLICHTTP_RELOAD_OVERLAP' => '1.2']);

    expect($exit)->toBe(0, $output);
    expect(publicHttpsResult($output))->toMatchArray(['status' => 'pass', 'state' => $state, 'changed' => true, 'reloaded' => true, 'rolled_back' => false]);
})->with([
    'apply' => [function (array $host): array {
        publicHttpsReady($host);

        return [];
    }, 'apply', 'tls-ready'],
    'rollback' => [function (array $host): array {
        publicHttpsTlsReady($host);

        return [];
    }, 'rollback', 'http-acme-ready'],
    'deactivate' => [function (array $host): array {
        publicHttpsTlsReady($host);
        $env = publicHttpsActiveTarget($host);
        publicHttpsDeployed($host);
        [$exit, $output] = publicHttpsRun($host, 'activate', $env, 'tits-guru', ['--confirm-public']);
        expect($exit)->toBe(0, $output);

        return $env;
    }, 'deactivate', 'tls-ready'],
]);

it('verifies each state read-only, and a drifted hook or site as a failure', function () {
    publicHttpsReady($this->host);

    [$exit, $output] = publicHttpsRun($this->host, 'verify');
    expect($exit)->toBe(0, $output);
    expect(publicHttpsResult($output))->toMatchArray(['mode' => 'verify', 'status' => 'pass', 'state' => 'http-acme-ready', 'changed' => false]);

    [$exit] = publicHttpsRun($this->host, 'apply');
    expect($exit)->toBe(0);
    publicHttpResetLogs($this->host);

    [$exit, $output] = publicHttpsRun($this->host, 'verify');
    expect($exit)->toBe(0, $output);
    expect(publicHttpsResult($output))->toMatchArray(['status' => 'pass', 'state' => 'tls-ready', 'certificate' => 'valid', 'hook' => 'installed']);

    file_put_contents($this->host['fs'].PUBLIC_HTTPS_HOOK, "#!/bin/bash\nexit 0\n");
    [$exit, $output] = publicHttpsRun($this->host, 'verify');
    expect($exit)->toBe(1, $output);
    expect($output)->toContain('CONFLICT hook:'.PUBLIC_HTTPS_HOOK.' it is not the hook this bundle renders');

    expect(publicHttpLog($this->host, 'mutations.log'))->toBe('');
});

it('keeps the site closed when tits-guru is activated: Verify passes in tls-ready, and only GO LIVE could open it', function () {
    // The site was taken to tls-ready while tits-guru was planned. Then the
    // reviewed activation reaches both registries — the bundle's, and the
    // host's own through Prepare tits.guru host — and nothing else changes.
    publicHttpsTlsReady($this->host);
    $site = file_get_contents($this->host['fs'].PUBLIC_HTTP_FILE);
    publicHttpResetLogs($this->host);

    $env = publicHttpsActiveTarget($this->host);

    [$exit, $output] = publicHttpsRun($this->host, 'verify', $env);
    expect($exit)->toBe(0, $output);
    expect(publicHttpsResult($output))->toMatchArray(['mode' => 'verify', 'status' => 'pass', 'state' => 'tls-ready', 'changed' => false, 'certificate' => 'valid']);
    expect($output)->toContain("lifecycle=active in the trusted bundle's registry and in the host's own");

    // Still the closed site: every request on 443 is answered 503.
    expect(file_get_contents($this->host['fs'].PUBLIC_HTTP_FILE))->toBe($site)->toBe(publicHttpsRender('tls-ready'));
    expect($site)->toContain('return 503');

    // The planned-only operations refuse an active target, changing nothing.
    foreach (['apply', 'rollback'] as $mode) {
        [$exit, $output] = publicHttpsRun($this->host, $mode, $env);
        expect($exit)->toBe(1, $output);
        expect($output)->toContain('--'.$mode.' needs planned');
    }

    // GO LIVE still needs a deployed release behind its typed confirmation:
    // with none, it refuses and the site stays closed.
    [$exit, $output] = publicHttpsRun($this->host, 'activate', $env, 'tits-guru', ['--confirm-public']);
    expect($exit)->toBe(1, $output);
    expect($output)->toContain('ACTIVATE: REFUSED');

    expect(file_get_contents($this->host['fs'].PUBLIC_HTTP_FILE))->toBe($site);
    expect(publicHttpLog($this->host, 'mutations.log'))->toBe('');
});

it('renews: the hook judges the renewed tits.guru pair, runs nginx -t and only then reloads, and leaves every other lineage alone', function () {
    publicHttpsTlsReady($this->host);
    $lineage = $this->host['fs'].'/etc/letsencrypt/live/tits.guru';

    // Certbot renews tits.guru: version 2, judged, nginx -t, one reload.
    publicHttpsLineage($this->host, [], null, 2);
    publicHttpResetLogs($this->host);
    [$exit, $output] = publicHttpsHook($this->host, $lineage);
    expect($exit)->toBe(0, $output);
    expect($output)->toContain('the renewed certificate of '.$lineage.' holds, nginx -t passed, Nginx reloaded');
    expect(publicHttpLog($this->host, 'mutations.log'))->toBe("systemctl reload nginx\n");
    expect(publicHttpLog($this->host, 'reads.log'))->toContain("nginx -t\n");

    // Certbot renews mx1.tits.guru: this hook does nothing at all.
    mailInboundCertbotLineage($this->host);
    publicHttpResetLogs($this->host);
    [$exit, $output] = publicHttpsHook($this->host, $this->host['fs'].'/etc/letsencrypt/live/mx1.tits.guru');
    expect($exit)->toBe(0, $output);
    expect($output)->toBe('');
    expect(publicHttpLog($this->host, 'mutations.log').publicHttpLog($this->host, 'reads.log'))->toBe('');

    // A renewal it cannot serve: refused, nothing reloaded, the key never printed.
    publicHttpsLineage($this->host, ['days' => 3], null, 3);
    publicHttpResetLogs($this->host);
    [$exit, $output] = publicHttpsHook($this->host, $lineage);
    expect($exit)->toBe(1, $output);
    expect($output)->toContain('is refused, and Nginx is not reloaded')->toContain('expires within 14 days')->not->toContain(MAIL_TLS_KEY_SECRET);
    expect(publicHttpLog($this->host, 'mutations.log'))->toBe('');
});

it('reloads nothing on a renewal while nginx -t fails, or while Nginx is not running', function (string $toggle, int $status, string $reported) {
    publicHttpsTlsReady($this->host);
    publicHttpToggle($this->host, $toggle);

    [$exit, $output] = publicHttpsHook($this->host, $this->host['fs'].'/etc/letsencrypt/live/tits.guru');

    expect($exit)->toBe($status, $output);
    expect($output)->toContain($reported);
    expect(publicHttpLog($this->host, 'mutations.log'))->toBe('');
})->with([
    'nginx -t fails' => ['nginx-t-fail', 1, 'nginx -t fails: Nginx is not reloaded'],
    'Nginx stopped' => ['nginx-inactive', 0, 'Nginx is not running, so nothing is reloaded'],
]);

it('renders a hook that reloads Nginx only, never restarts it, and touches nothing of the mail gateway', function () {
    publicHttpsTlsReady($this->host);
    $hook = executableSourceLines(file_get_contents($this->host['fs'].PUBLIC_HTTPS_HOOK));

    expect($hook)
        ->toContain('[[ "${RENEWED_LINEAGE:-}" == "${CERT_LINEAGE}" ]] || exit 0')
        ->toContain('"${HOOK_SYSTEMCTL}" reload nginx')
        ->not->toMatch('/\b(restart|stop|start)\b\s+nginx/')
        ->not->toMatch('/postfix|postconf|opendkim/i')
        ->not->toContain('/infrastructure/scripts/');
    expect(strpos($hook, '"${HOOK_NGINX}" -t'))->toBeLessThan(strpos($hook, '"${HOOK_SYSTEMCTL}" reload nginx'));
});

it('refuses GO LIVE for a planned target, whatever else holds', function () {
    publicHttpsTlsReady($this->host);
    publicHttpsDeployed($this->host);

    [$exit, $output] = publicHttpsRun($this->host, 'activate', [], 'tits-guru', ['--confirm-public']);

    expect($exit)->toBe(1, $output);
    expect($output)
        ->toContain('FAIL     target:lifecycle                             lifecycle=planned in the trusted bundle\'s registry — --activate needs active')
        ->toContain('ACTIVATE: REFUSED');
    expect(file_get_contents($this->host['fs'].PUBLIC_HTTP_FILE))->toBe(publicHttpsRender('tls-ready'));
    expect(publicHttpLog($this->host, 'mutations.log'))->toBe('');
});

it('refuses GO LIVE until everything it needs holds', function (callable $arrange, array $arguments, string $reported) {
    publicHttpsTlsReady($this->host);
    $env = publicHttpsActiveTarget($this->host);
    publicHttpsDeployed($this->host);
    $arrange($this->host);

    [$exit, $output] = publicHttpsRun($this->host, 'activate', $env, 'tits-guru', $arguments);

    expect($exit)->toBe(1, $output);
    expect($output)->toContain($reported)->toContain('ACTIVATE: REFUSED');
    expect(file_get_contents($this->host['fs'].PUBLIC_HTTP_FILE))->toBe(publicHttpsRender('tls-ready'));
    expect(publicHttpLog($this->host, 'mutations.log'))->toBe('');
})->with([
    'no confirmation' => [fn (array $host) => null, [], '--activate opens the application to the public, and needs --confirm-public'],
    'no release' => [function (array $host): void {
        unlink($host['fs'].'/home/www/rateguru/production/tits-guru/current');
    }, ['--confirm-public'], 'no release is deployed at /home/www/rateguru/production/tits-guru/current'],
    'no PHP-FPM pool' => [function (array $host): void {
        unlink($host['fs'].'/run/php/rateguru-tits-guru.sock');
    }, ['--confirm-public'], '/run/php/rateguru-tits-guru.sock is not a socket'],
    'an unhealthy application' => [function (array $host): void {
        publicHttpToggle($host, 'app-down');
    }, ['--confirm-public'], 'answered HTTP 502 — the application is not healthy'],
    'a certificate that no longer holds' => [function (array $host): void {
        publicHttpsLineage($host, ['days' => 5], null, 2);
    }, ['--confirm-public'], 'the certificate has expired, or expires within 14 days'],
    'the host still planned' => [function (array $host): void {
        file_put_contents($host['scratch'].'/installed-registry.json', File::get(preActivationRegistryPath()));
    }, ['--confirm-public'], 'the host\'s own registry says lifecycle=planned — --activate needs active in both'],
]);

it('goes live, and closes again: public-active through PHP-FPM, then back to tls-ready with HTTPS and ACME kept', function () {
    publicHttpsTlsReady($this->host);
    $env = publicHttpsActiveTarget($this->host);
    publicHttpsDeployed($this->host);

    [$exit, $output] = publicHttpsRun($this->host, 'activate', $env, 'tits-guru', ['--confirm-public']);
    expect($exit)->toBe(0, $output);
    expect(publicHttpsResult($output))->toMatchArray(['mode' => 'activate', 'status' => 'pass', 'state' => 'public-active', 'lifecycle' => 'active', 'changed' => true, 'reloaded' => true]);
    expect(file_get_contents($this->host['fs'].PUBLIC_HTTP_FILE))->toBe(publicHttpsRender('public-active'));
    expect($output)
        ->toContain('PASS     https:tits.guru@127.0.0.1                    a verified certificate, and / is HTTP 200 from the application')
        ->toContain('PASS     http:tits.guru@127.0.0.1:acme');

    // Once live, there is no rollback to HTTP, and no apply over it.
    foreach (['rollback', 'apply'] as $mode) {
        [$exit, $output] = publicHttpsRun($this->host, $mode, $env);
        expect($exit)->toBe(1, $output);
        expect($output)->toContain('public-active — the site is open to the public; --'.$mode.' never takes HTTPS from a live site');
    }
    expect(file_get_contents($this->host['fs'].PUBLIC_HTTP_FILE))->toBe(publicHttpsRender('public-active'));

    // Closing it again: HTTPS and ACME stay, everyone gets the 503.
    publicHttpResetLogs($this->host);
    [$exit, $output] = publicHttpsRun($this->host, 'deactivate', $env);
    expect($exit)->toBe(0, $output);
    expect(publicHttpsResult($output))->toMatchArray(['mode' => 'deactivate', 'status' => 'pass', 'state' => 'tls-ready', 'hook' => 'installed', 'changed' => true, 'reloaded' => true]);
    expect(file_get_contents($this->host['fs'].PUBLIC_HTTP_FILE))->toBe(publicHttpsRender('tls-ready'));
    expect(file_exists($this->host['fs'].PUBLIC_HTTPS_HOOK))->toBeTrue();
    expect($output)->toContain('PASS     https:tits.guru@127.0.0.1                    Host and SNI tits.guru, the certificate not judged, and / is 503');
    expect(publicHttpLog($this->host, 'mutations.log'))->toBe("systemctl reload nginx\n");
});

it('closes a live site even when what it needed to go live no longer holds', function () {
    publicHttpsTlsReady($this->host);
    $env = publicHttpsActiveTarget($this->host);
    publicHttpsDeployed($this->host);
    [$exit, $output] = publicHttpsRun($this->host, 'activate', $env, 'tits-guru', ['--confirm-public']);
    expect($exit)->toBe(0, $output);

    // The application is down: closing it must not wait on it.
    publicHttpToggle($this->host, 'app-down');
    [$exit, $output] = publicHttpsRun($this->host, 'deactivate', $env);
    expect($exit)->toBe(0, $output);
    expect(publicHttpsResult($output))->toMatchArray(['state' => 'tls-ready']);
});

it('closes a live site while a target operation holds the machine, never while a host-level operation or another site change does', function () {
    // Closing takes the machine SHARED and the site exclusively: a deployment,
    // restore or backup in flight — possibly what went wrong — does not hold
    // the close back, while a host-level operation and a second change to the
    // same site still do. Every other public-site mode takes the machine
    // exclusively, like every other host-level operation.
    publicHttpsTlsReady($this->host);
    $env = publicHttpsActiveTarget($this->host);
    publicHttpsDeployed($this->host);
    [$exit, $output] = publicHttpsRun($this->host, 'activate', $env, 'tits-guru', ['--confirm-public']);
    expect($exit)->toBe(0, $output);
    publicHttpResetLogs($this->host);

    $machine = fopen($this->host['run'].'/host-infrastructure.lock', 'c');
    $site = fopen($this->host['run'].'/public-site.lock', 'c');

    try {
        // A host-level operation holds the machine.
        expect(flock($machine, LOCK_EX | LOCK_NB))->toBeTrue();
        [$exit, $output] = publicHttpsRun($this->host, 'deactivate', $env);
        expect($exit)->toBe(1, $output);
        expect($output)->toContain("a host-level operation is changing this host's shared infrastructure");
        flock($machine, LOCK_UN);

        // Another change to the public site is running.
        expect(flock($site, LOCK_EX | LOCK_NB))->toBeTrue();
        [$exit, $output] = publicHttpsRun($this->host, 'deactivate', $env);
        expect($exit)->toBe(1, $output);
        expect($output)->toContain('another change to the public site is already running');
        flock($site, LOCK_UN);

        expect(file_get_contents($this->host['fs'].PUBLIC_HTTP_FILE))->toBe(publicHttpsRender('public-active'));
        expect(publicHttpLog($this->host, 'mutations.log'))->toBe('');

        // A target operation holds it shared: every other mode is refused,
        // naming it, and closing goes through.
        expect(flock($machine, LOCK_SH | LOCK_NB))->toBeTrue();
        [$exit, $output] = publicHttpsRun($this->host, 'rollback', $env);
        expect($exit)->toBe(1, $output);
        expect($output)->toContain('a target operation is running on this host');

        [$exit, $output] = publicHttpsRun($this->host, 'deactivate', $env);
        expect($exit)->toBe(0, $output);
        expect(publicHttpsResult($output))->toMatchArray(['mode' => 'deactivate', 'status' => 'pass', 'state' => 'tls-ready']);
        expect(file_get_contents($this->host['fs'].PUBLIC_HTTP_FILE))->toBe(publicHttpsRender('tls-ready'));
    } finally {
        flock($machine, LOCK_UN);
        flock($site, LOCK_UN);
        fclose($machine);
        fclose($site);
    }
});

it('closes a live site whose certificate no longer verifies — and --verify still reports the certificate', function (array $card, string $reported) {
    publicHttpsTlsReady($this->host);
    $env = publicHttpsActiveTarget($this->host);
    publicHttpsDeployed($this->host);
    [$exit, $output] = publicHttpsRun($this->host, 'activate', $env, 'tits-guru', ['--confirm-public']);
    expect($exit)->toBe(0, $output);

    // Certbot's lineage now holds a certificate no browser accepts, and Nginx serves it.
    publicHttpsLineage($this->host, $card, null, 2);
    publicHttpResetLogs($this->host);

    [$exit, $output] = publicHttpsRun($this->host, 'deactivate', $env);
    expect($exit)->toBe(0, $output);
    expect(publicHttpsResult($output))->toMatchArray(['mode' => 'deactivate', 'status' => 'pass', 'state' => 'tls-ready', 'changed' => true, 'reloaded' => true, 'rolled_back' => false]);
    expect(file_get_contents($this->host['fs'].PUBLIC_HTTP_FILE))->toBe(publicHttpsRender('tls-ready'));
    expect($output)
        ->toContain('PASS     https:tits.guru@127.0.0.1                    Host and SNI tits.guru, the certificate not judged, and / is 503 with Retry-After 3600 and Cache-Control: no-store')
        ->toContain('PASS     https:tits.guru@127.0.0.1:php')
        ->not->toContain('RESTORED');
    expect(publicHttpLog($this->host, 'mutations.log'))->toBe("systemctl reload nginx\n");

    // Closed again, and the certificate is still reported.
    [$exit, $output] = publicHttpsRun($this->host, 'verify', $env);
    expect($exit)->toBe(1, $output);
    expect(publicHttpsResult($output))->toMatchArray(['status' => 'fail', 'state' => 'tls-ready', 'certificate' => 'invalid']);
    expect($output)->toContain($reported)->toContain('no verified HTTPS answer (curl exit 60)');
})->with([
    'expired' => [['days' => 0], 'the certificate has expired, or expires within 14 days'],
    'untrusted' => [['trusted' => 'no'], 'the certificate does not chain to a trusted certificate authority'],
]);

it('still puts public-active back when the closed site cannot be put in place, whatever the certificate', function (string $toggle, string $reported) {
    publicHttpsTlsReady($this->host);
    $env = publicHttpsActiveTarget($this->host);
    publicHttpsDeployed($this->host);
    [$exit, $output] = publicHttpsRun($this->host, 'activate', $env, 'tits-guru', ['--confirm-public']);
    expect($exit)->toBe(0, $output);

    publicHttpsLineage($this->host, ['days' => 0], null, 2);
    publicHttpToggle($this->host, $toggle);
    publicHttpResetLogs($this->host);

    [$exit, $output] = publicHttpsRun($this->host, 'deactivate', $env);
    expect($exit)->toBe(1, $output);
    expect(publicHttpsResult($output))->toMatchArray(['status' => 'fail', 'state' => 'public-active', 'rolled_back' => true, 'changed' => false]);
    expect($output)->toContain($reported)->toContain('RESTORED: the public site is public-active again');
    expect(file_get_contents($this->host['fs'].PUBLIC_HTTP_FILE))->toBe(publicHttpsRender('public-active'));
})->with([
    'the reload fails' => ['reload-fail-once', 'systemctl reload nginx failed'],
    'other HTTPS names answer differently after the reload' => ['https-takes-every-name', 'answers differently'],
]);

it('closes a live site whatever the two registries say of its lifecycle — and --verify reports the difference', function (callable $arrange, string $trusted, string $installed) {
    publicHttpsTlsReady($this->host);
    $env = publicHttpsActiveTarget($this->host);
    publicHttpsDeployed($this->host);
    [$exit, $output] = publicHttpsRun($this->host, 'activate', $env, 'tits-guru', ['--confirm-public']);
    expect($exit)->toBe(0, $output);

    $env = $arrange($this->host, $env);
    publicHttpResetLogs($this->host);

    [$exit, $output] = publicHttpsRun($this->host, 'deactivate', $env);
    expect($exit)->toBe(0, $output);
    expect(publicHttpsResult($output))->toMatchArray(['mode' => 'deactivate', 'status' => 'pass', 'state' => 'tls-ready', 'lifecycle' => $trusted, 'changed' => true, 'rolled_back' => false]);
    expect($output)->toContain("WARN     target:lifecycle                             the trusted bundle's registry says lifecycle={$trusted}, the host's own says {$installed} — --deactivate takes any");
    expect(file_get_contents($this->host['fs'].PUBLIC_HTTP_FILE))->toBe(publicHttpsRender('tls-ready'));
    expect(publicHttpLog($this->host, 'mutations.log'))->toBe("systemctl reload nginx\n");

    [$exit, $output] = publicHttpsRun($this->host, 'verify', $env);
    expect($exit)->toBe(1, $output);
    expect($output)->toContain("FAIL     target:lifecycle                             the trusted bundle's registry says lifecycle={$trusted}, the host's own says {$installed}");
})->with([
    'the host\'s own registry still planned' => [function (array $host, array $env): array {
        file_put_contents($host['scratch'].'/installed-registry.json', File::get(preActivationRegistryPath()));

        return $env;
    }, 'active', 'planned'],
    'the trusted bundle back to planned' => [fn (array $host, array $env): array => [], 'planned', 'active'],
    'the trusted bundle saying disabled' => [function (array $host, array $env): array {
        $registry = json_decode(File::get($env['RATEGURU_PUBLICHTTP_REGISTRY']), true);
        $registry['targets']['tits-guru']['lifecycle'] = 'disabled';
        file_put_contents($env['RATEGURU_PUBLICHTTP_REGISTRY'], json_encode($registry, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES)."\n");

        return $env;
    }, 'disabled', 'active'],
]);

it('still refuses to close what it cannot prove is this target\'s live site', function (callable $arrange, string $reported) {
    publicHttpsTlsReady($this->host);
    $env = publicHttpsActiveTarget($this->host);
    publicHttpsDeployed($this->host);
    [$exit, $output] = publicHttpsRun($this->host, 'activate', $env, 'tits-guru', ['--confirm-public']);
    expect($exit)->toBe(0, $output);

    $arrange($this->host);
    $tree = publicHttpTree($this->host);
    $site = file_get_contents($this->host['fs'].PUBLIC_HTTP_FILE);
    publicHttpResetLogs($this->host);

    [$exit, $output] = publicHttpsRun($this->host, 'deactivate', $env);
    expect($exit)->toBe(1, $output);
    expect($output)->toContain($reported)->toContain('DEACTIVATE: REFUSED');
    expect(file_get_contents($this->host['fs'].PUBLIC_HTTP_FILE))->toBe($site);
    expect(publicHttpTree($this->host))->toBe($tree);
    expect(publicHttpLog($this->host, 'mutations.log'))->toBe('');
})->with([
    'the host\'s own registry does not name the target' => [function (array $host): void {
        $path = $host['scratch'].'/installed-registry.json';
        $registry = json_decode(File::get($path), true);
        unset($registry['targets']['tits-guru']);
        file_put_contents($path, json_encode($registry, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES)."\n");
    }, "FAIL     target:installed-registry                    the host's own registry does not name tits-guru"],
    'a hand-edited live site' => [function (array $host): void {
        file_put_contents($host['fs'].PUBLIC_HTTP_FILE, publicHttpsRender('public-active')."# edited\n");
    }, 'it is none of the known renders'],
]);

it('keeps every earlier public-active render byte for byte, as a live site may still hold it', function () {
    // Each earlier render the script names is pinned by a fixture of its exact
    // bytes — what a live site opened with it still holds, and what --refresh
    // must recognise to replace — and is not the current render.
    preg_match('/^EARLIER_PUBLIC_ACTIVE_RENDERS=\(([^)]*)\)$/m', File::get(infraScript('prepare-public-https')), $list);
    $names = preg_split('/\s+/', trim($list[1]));
    expect($names)->toContain('no-media-locations')->toContain('no-avif-type')->toContain('no-live-updates')->toContain('no-proxy-upload-limit')->toContain('no-http3');
    foreach ($names as $name) {
        expect(publicHttpsRender('public-active', $name))
            ->toBe(File::get(base_path("tests/Fixtures/public-https/public-active-{$name}.conf")), "the earlier render {$name}")
            ->not->toBe(publicHttpsRender('public-active'));
    }

    // A name with no branch of its own is refused, never rendered as the current site.
    expect(fn () => publicHttpsRender('public-active', 'no-such-render'))->toThrow(Exception::class);

    // The render GO LIVE first wrote had no compression, and no build file, media or upload location.
    $current = publicHttpsRender('public-active');
    expect($current)->toContain('    location ^~ /storage/media/ {')->toContain('        client_max_body_size 96m;')->toContain('    gzip on;')->toContain('    location /build/assets/ {');
    expect(publicHttpsRender('public-active', 'no-media-locations'))
        ->not->toContain('/storage/media/')
        ->not->toContain('upload-file')
        ->not->toContain('gzip')
        ->not->toContain('/build/assets/')
        ->toContain("    client_max_body_size 64m;\n");

    // The render before HTTP/3 differs from the current one by its QUIC listeners and their comment, its
    // Alt-Svc lines and the one comment that says why, and the render's own word, alone.
    preg_match('/^    # HTTP\/3, over QUIC .*?^    http3 on;\n/ms', $current, $quic);
    preg_match('/^    # A browser that reads it asks over HTTP\/3 next.*?^    add_header Alt-Svc .*?;\n\n/ms', $current, $altSvc);
    expect([$quic[0] ?? null, $altSvc[0] ?? null])->not->toContain(null);
    $tcp = publicHttpsRender('public-active', 'no-http3');
    expect($tcp)->toBe(str_replace(
        [$quic[0], $altSvc[0], '        '.NGINX_ALT_SVC."\n", "        return 200 \"http3\\n\";\n"],
        ['', '', '', "        return 200 \"proxy-upload-limit\\n\";\n"],
        $current,
    ));

    // The render before an upload had to fit Cloudflare's proxy differs from that one by the upload
    // location's comment and limit, and the render's own word, alone.
    preg_match('/^    # Livewire\'s file upload endpoint .*?^        client_max_body_size 96m;\n/ms', $tcp, $upload);
    preg_match('/^    # Which render this is: .*?^    location = \/\.well-known\/rateguru-render \{\n.*?^    \}\n\n/ms', $tcp, $word);
    expect([$upload[0] ?? null, $word[0] ?? null])->not->toContain(null);
    $proxied = publicHttpsRender('public-active', 'no-proxy-upload-limit');
    expect($proxied)->toBe(str_replace([$upload[0], $word[0]], [implode("\n", [
        "    # Livewire's file upload endpoint alone takes a 100 MB video plus its",
        "    # multipart envelope; every other request keeps the server's limit. It is",
        '    # handed to the front controller here, since the limit that counts is the',
        '    # one of the location that finally reads the body.',
        '    location ~ ^/livewire(-[0-9a-f]+)?/upload-file$ {',
        '        client_max_body_size 128m;',
        '',
    ]), ''], $tcp));

    // The render before live updates differs from that one by their count and their location alone.
    preg_match('/^# Every live-updates connection .*?\n\n/ms', $proxied, $zone);
    preg_match('/^    # Live updates: .*?^    location \^~ \/live\/app\/ \{\n.*?^    \}\n\n/ms', $proxied, $live);
    expect([$zone[0] ?? null, $live[0] ?? null])->not->toContain(null);
    $before = publicHttpsRender('public-active', 'no-live-updates');
    expect($before)->toBe(str_replace([$zone[0], $live[0]], '', $proxied));

    // The render before AVIF pictures were typed differs from that one by their location and its comment alone.
    preg_match('/^        # AVIF copies of pictures\..*?^        location ~ \\\\\.avif\$ \{\n.*?^        \}\n\n/ms', $before, $avif);
    expect($avif[0] ?? null)->not->toBeNull();
    expect(publicHttpsRender('public-active', 'no-avif-type'))->toBe(str_replace($avif[0], '', $before));
});

it('refreshes a live site from an earlier render to the current one with one validated reload, then changes nothing', function (string $earlier) {
    $env = publicHttpsLiveWithEarlierRender($this->host, $earlier);

    // Verify says so, as a difference to fix.
    [$exit, $output] = publicHttpsRun($this->host, 'verify', $env);
    expect($exit)->toBe(1, $output);
    expect(publicHttpsResult($output))->toMatchArray(['mode' => 'verify', 'status' => 'fail', 'state' => 'public-active']);
    expect($output)->toContain("DRIFT    file:/etc/nginx/sites-available/rateguru-tits-guru-public the live site holds the earlier render {$earlier}, not the current one — --refresh takes it there");

    [$exit, $output] = publicHttpsRun($this->host, 'refresh', $env);
    expect($exit)->toBe(0, $output);
    expect(publicHttpsResult($output))->toMatchArray(['mode' => 'refresh', 'status' => 'pass', 'state' => 'public-active', 'lifecycle' => 'active', 'certificate' => 'valid', 'hook' => 'installed', 'changed' => true, 'reloaded' => true, 'rolled_back' => false]);
    expect(file_get_contents($this->host['fs'].PUBLIC_HTTP_FILE))->toBe(publicHttpsRender('public-active'));
    clearstatcache();
    expect(substr(sprintf('%o', fileperms($this->host['fs'].PUBLIC_HTTP_FILE)), -4))->toBe('0644');
    expect($output)
        ->toContain("WARN     file:/etc/nginx/sites-available/rateguru-tits-guru-public the earlier public-active render {$earlier}")
        ->toContain('PASS     application:health')
        ->toContain("/.well-known/rateguru-render is not the current render's word, as an earlier render serves it — the change, and any return from it, can be proved")
        ->toContain('PASS     https:tits.guru@127.0.0.1                    a verified certificate, and / is HTTP 200 from the application')
        ->toContain("PASS     https:tits.guru@127.0.0.1:render             /.well-known/rateguru-render is HTTP 200 with the current render's word (http3) — the current render is served")
        // What the current render needs beside it: the host's one QUIC listener.
        ->toContain('PASS     nginx:quic:*:443')
        ->toContain('PASS     nginx:quic:[::]:443')
        ->toContain('REFRESH: PASS');
    expect(publicHttpLog($this->host, 'mutations.log'))->toBe("systemctl reload nginx\n");

    // Run again: nothing written, nothing reloaded, and Verify passes.
    publicHttpResetLogs($this->host);
    [$exit, $output] = publicHttpsRun($this->host, 'refresh', $env);
    expect($exit)->toBe(0, $output);
    expect(publicHttpsResult($output))->toMatchArray(['mode' => 'refresh', 'status' => 'pass', 'state' => 'public-active', 'changed' => false, 'reloaded' => false]);
    expect($output)->toContain('no-op');
    expect(publicHttpLog($this->host, 'mutations.log'))->toBe('');

    [$exit, $output] = publicHttpsRun($this->host, 'verify', $env);
    expect($exit)->toBe(0, $output);
})->with(['no-media-locations', 'no-avif-type', 'no-live-updates', 'no-proxy-upload-limit', 'no-http3']);

it('tells a live site whose Nginx still serves the earlier render, and reloads it', function () {
    // The current render written and Nginx never told, as a refresh killed before its reload leaves it.
    $env = publicHttpsLiveWithEarlierRender($this->host);
    file_put_contents($this->host['fs'].PUBLIC_HTTP_FILE, publicHttpsRender('public-active'));

    [$exit, $output] = publicHttpsRun($this->host, 'verify', $env);
    expect($exit)->toBe(1, $output);
    expect($output)->toContain('Nginx does not serve the current render')->not->toContain('DRIFT    file:');

    // A reload that fails leaves the file it found: read again, it is the current render that answers.
    publicHttpToggle($this->host, 'reload-fail-once');
    [$exit, $output] = publicHttpsRun($this->host, 'refresh', $env);
    expect($exit)->toBe(1, $output);
    expect(publicHttpsResult($output))->toMatchArray(['mode' => 'refresh', 'status' => 'fail', 'state' => 'public-active', 'rolled_back' => true]);

    file_put_contents($this->host['state'].'/live-public', publicHttpsRender('public-active', 'no-http3'));
    publicHttpResetLogs($this->host);
    [$exit, $output] = publicHttpsRun($this->host, 'refresh', $env);
    expect($exit)->toBe(0, $output);
    expect(publicHttpsResult($output))->toMatchArray(['mode' => 'refresh', 'status' => 'pass', 'state' => 'public-active', 'reloaded' => true]);
    expect($output)->toContain('Nginx does not answer by it: it is reloaded and proved again')->toContain('the current render is served');
    expect(publicHttpLog($this->host, 'mutations.log'))->toBe("systemctl reload nginx\n");

    expect(publicHttpsRun($this->host, 'verify', $env)[0])->toBe(0);
});

it('takes no refresh for done where nothing says which render Nginx serves', function () {
    $env = publicHttpsLiveWithEarlierRender($this->host);
    expect(publicHttpsRun($this->host, 'refresh', $env)[0])->toBe(0);
    publicHttpToggle($this->host, 'render-proof-silent');

    [$exit, $output] = publicHttpsRun($this->host, 'refresh', $env);
    expect($exit)->not->toBe(0)->and($output)->not->toContain('no-op')->toContain('Nginx does not serve the current render');
});

it('puts a live site\'s earlier render back when its refresh fails', function (string $toggle, string $reported, string $mutations) {
    $env = publicHttpsLiveWithEarlierRender($this->host);
    publicHttpToggle($this->host, $toggle);

    [$exit, $output] = publicHttpsRun($this->host, 'refresh', $env);
    expect($exit)->toBe(1, $output);
    expect(publicHttpsResult($output))->toMatchArray(['mode' => 'refresh', 'status' => 'fail', 'state' => 'public-active', 'rolled_back' => true, 'changed' => false]);
    expect($output)->toContain($reported)->toContain('RESTORED: the public site is public-active again');
    expect(file_get_contents($this->host['fs'].PUBLIC_HTTP_FILE))->toBe(publicHttpsRender('public-active', 'no-http3'));
    expect(publicHttpLog($this->host, 'mutations.log'))->toBe($mutations);
})->with([
    'nginx -t refuses the current render' => ['nginx-t-fail-with-current-render', 'nginx -t fails with public-active in place', ''],
    'the reload fails' => ['reload-fail-once', 'systemctl reload nginx failed', "systemctl reload nginx\nsystemctl reload nginx\n"],
    'the reload never takes effect' => ['reload-ignored', 'Nginx does not serve the current render', "systemctl reload nginx\nsystemctl reload nginx\n"],
    'the current render does not answer as it says' => ['render-proof-refused', 'Nginx does not serve the current render', "systemctl reload nginx\nsystemctl reload nginx\n"],
]);

it('says CRITICAL, and exits 2, when a failed refresh cannot prove the earlier render is served again', function () {
    // The application stops answering under the current render, and the reload
    // that would put the earlier one back is not taken. Both answer as
    // public-active: only the render's own word tells them apart.
    $env = publicHttpsLiveWithEarlierRender($this->host);
    publicHttpToggle($this->host, 'app-down-with-current-render');
    publicHttpToggle($this->host, 'reload-ignored-after-one');

    [$exit, $output] = publicHttpsRun($this->host, 'refresh', $env);
    expect($exit)->toBe(2, $output);
    expect(publicHttpsResult($output))->toMatchArray(['mode' => 'refresh', 'status' => 'critical', 'state' => 'unknown']);
    expect($output)
        ->toContain('/ answered HTTP 502 — not the application')
        ->toContain('restore: /.well-known/rateguru-render does not answer as before this run — Nginx may still serve the render this run wrote')
        ->toContain('CRITICAL: the refresh of the public site failed AND the return to public-active could not be proved')
        ->not->toContain('RESTORED');
});

it('puts the earlier render back when the application stops answering under the current one', function () {
    $env = publicHttpsLiveWithEarlierRender($this->host);
    publicHttpToggle($this->host, 'app-down-with-current-render');

    [$exit, $output] = publicHttpsRun($this->host, 'refresh', $env);
    expect($exit)->toBe(1, $output);
    expect(publicHttpsResult($output))->toMatchArray(['mode' => 'refresh', 'status' => 'fail', 'state' => 'public-active', 'rolled_back' => true]);
    expect($output)->toContain('/ answered HTTP 502 — not the application')->toContain('RESTORED: the public site is public-active again');
    expect(file_get_contents($this->host['fs'].PUBLIC_HTTP_FILE))->toBe(publicHttpsRender('public-active', 'no-http3'));
});

it('holds a failed refresh\'s return to the answers its proof judged, not to a later look', function () {
    // The address answers once on each loopback address and never after: a
    // later look would find no answer before and none after, and call any
    // return proved.
    $env = publicHttpsLiveWithEarlierRender($this->host);
    publicHttpToggle($this->host, 'render-proof-silent-after-one');

    [$exit, $output] = publicHttpsRun($this->host, 'refresh', $env);
    expect($exit)->toBe(2, $output);
    expect(publicHttpsResult($output))->toMatchArray(['mode' => 'refresh', 'status' => 'critical', 'state' => 'unknown']);
    expect($output)
        ->toContain('the change, and any return from it, can be proved')
        ->toContain('Nginx does not serve the current render')
        ->toContain('restore: /.well-known/rateguru-render does not answer as before this run')
        ->not->toContain('RESTORED');
});

it('closes a live site that holds an earlier render, and keeps GO LIVE from opening it again', function () {
    $env = publicHttpsLiveWithEarlierRender($this->host);

    // Already open: GO LIVE is not the way to change its render.
    [$exit, $output] = publicHttpsRun($this->host, 'activate', $env, 'tits-guru', ['--confirm-public']);
    expect($exit)->toBe(1, $output);
    expect($output)->toContain('public-active with the earlier render no-http3 — the site is already open; --refresh takes it to the current render');
    expect(file_get_contents($this->host['fs'].PUBLIC_HTTP_FILE))->toBe(publicHttpsRender('public-active', 'no-http3'));
    expect(publicHttpLog($this->host, 'mutations.log'))->toBe('');

    // Closing it never waits on its render.
    [$exit, $output] = publicHttpsRun($this->host, 'deactivate', $env);
    expect($exit)->toBe(0, $output);
    expect(publicHttpsResult($output))->toMatchArray(['mode' => 'deactivate', 'status' => 'pass', 'state' => 'tls-ready', 'changed' => true, 'rolled_back' => false]);
    expect(file_get_contents($this->host['fs'].PUBLIC_HTTP_FILE))->toBe(publicHttpsRender('tls-ready'));
});

it('writes a render that speaks HTTP/3 only beside the host\'s one QUIC listener, and closes a live site without it all the same', function () {
    $env = publicHttpsLiveWithEarlierRender($this->host);
    $listener = $this->host['fs'].'/etc/nginx/conf.d/rateguru-quic.conf';
    unlink($listener);
    $site = file_get_contents($this->host['fs'].PUBLIC_HTTP_FILE);

    // Prepare lays the listener down first: a refresh on a host without it changes nothing.
    [$exit, $output] = publicHttpsRun($this->host, 'refresh', $env);
    expect($exit)->toBe(1, $output);
    expect($output)
        ->toContain('FAIL     nginx:quic:*:443                             no server gives UDP *:443 reuseport — the host\'s one QUIC listener (/etc/nginx/conf.d/rateguru-quic.conf, which Prepare installs) comes before a site that speaks HTTP/3')
        ->toContain('FAIL     nginx:quic:[::]:443')
        ->toContain('REFRESH: REFUSED');
    expect(file_get_contents($this->host['fs'].PUBLIC_HTTP_FILE))->toBe($site);
    expect(publicHttpLog($this->host, 'mutations.log'))->toBe('');

    // With it, the refresh goes through; without it again, Verify fails the live site that speaks HTTP/3.
    file_put_contents($listener, publicHttpQuicListener());
    expect(publicHttpsRun($this->host, 'refresh', $env)[0])->toBe(0);
    unlink($listener);
    [$exit, $output] = publicHttpsRun($this->host, 'verify', $env);
    expect($exit)->toBe(1, $output);
    expect($output)->toContain('FAIL     nginx:quic:*:443')->toContain('VERIFY: FAIL');

    // Closing it never waits on the listener; GO LIVE, which writes the render that speaks HTTP/3, does.
    [$exit, $output] = publicHttpsRun($this->host, 'deactivate', $env);
    expect($exit)->toBe(0, $output);
    expect(publicHttpsResult($output))->toMatchArray(['mode' => 'deactivate', 'status' => 'pass', 'state' => 'tls-ready']);
    expect($output)->not->toContain('nginx:quic');

    publicHttpResetLogs($this->host);
    [$exit, $output] = publicHttpsRun($this->host, 'activate', $env, 'tits-guru', ['--confirm-public']);
    expect($exit)->toBe(1, $output);
    expect($output)->toContain('FAIL     nginx:quic:*:443')->toContain('ACTIVATE: REFUSED');
    expect(file_get_contents($this->host['fs'].PUBLIC_HTTP_FILE))->toBe(publicHttpsRender('tls-ready'));
    expect(publicHttpLog($this->host, 'mutations.log'))->toBe('');
});

it('takes the QUIC socket\'s options from the host\'s one QUIC listener alone', function () {
    $env = publicHttpsLiveWithEarlierRender($this->host);

    // Another server holds reuseport where the listener would: a site of the host's that is not ours.
    unlink($this->host['fs'].'/etc/nginx/conf.d/rateguru-quic.conf');
    file_put_contents($this->host['fs'].'/etc/nginx/sites-available/other-quic', "server {\n    listen 443 quic reuseport;\n    listen [::]:443 quic reuseport;\n    ssl_reject_handshake on;\n}\n");
    symlink('/etc/nginx/sites-available/other-quic', $this->host['fs'].'/etc/nginx/sites-enabled/other-quic');

    [$exit, $output] = publicHttpsRun($this->host, 'refresh', $env);
    expect($exit)->toBe(1, $output);
    expect($output)
        ->toContain('the options of UDP *:443 come from /etc/nginx/sites-enabled/other-quic, not from the host\'s one QUIC listener /etc/nginx/conf.d/rateguru-quic.conf alone')
        ->toContain('REFRESH: REFUSED');
    expect(file_get_contents($this->host['fs'].PUBLIC_HTTP_FILE))->toBe(publicHttpsRender('public-active', 'no-http3'));

    // Beside the listener, any other option of the socket is a second server giving them.
    file_put_contents($this->host['fs'].'/etc/nginx/conf.d/rateguru-quic.conf', publicHttpQuicListener());
    file_put_contents($this->host['fs'].'/etc/nginx/sites-available/other-quic', "server {\n    listen [::]:443 quic rcvbuf=1m;\n    server_name n8n.example;\n}\n");
    [$exit, $output] = publicHttpsRun($this->host, 'refresh', $env);
    expect($exit)->toBe(1, $output);
    expect($output)
        ->toContain('PASS     nginx:quic:*:443')
        ->toContain('the options of UDP [::]:443 come from /etc/nginx/conf.d/rateguru-quic.conf, /etc/nginx/sites-enabled/other-quic');

    // A QUIC listener of another site's own that gives no option is no one's business, nor is one on an
    // address of its own, which is another socket: the refresh goes through.
    file_put_contents($this->host['fs'].'/etc/nginx/sites-available/other-quic', "server {\n    listen 443 quic;\n    listen [::]:443 quic;\n    listen 127.0.0.1:443 quic reuseport;\n    server_name n8n.example;\n}\n");
    [$exit, $output] = publicHttpsRun($this->host, 'refresh', $env);
    expect($exit)->toBe(0, $output);
    expect(file_get_contents($this->host['fs'].PUBLIC_HTTP_FILE))->toBe(publicHttpsRender('public-active'));
});

it('refreshes only a live site it knows, of an active, deployed and healthy target', function (callable $arrange, string $reported) {
    $env = publicHttpsLiveWithEarlierRender($this->host);
    $env = $arrange($this->host, $env);
    $tree = publicHttpTree($this->host);
    $site = file_get_contents($this->host['fs'].PUBLIC_HTTP_FILE);
    publicHttpResetLogs($this->host);

    [$exit, $output] = publicHttpsRun($this->host, 'refresh', $env);
    expect($exit)->toBe(1, $output);
    expect($output)->toContain($reported)->toContain('REFRESH: REFUSED');
    expect(file_get_contents($this->host['fs'].PUBLIC_HTTP_FILE))->toBe($site);
    expect(publicHttpTree($this->host))->toBe($tree);
    expect(publicHttpLog($this->host, 'mutations.log'))->toBe('');
})->with([
    'a closed site' => [function (array $host, array $env): array {
        file_put_contents($host['fs'].PUBLIC_HTTP_FILE, publicHttpsRender('tls-ready'));

        return $env;
    }, 'tls-ready — the site is closed: it holds no live render to refresh, and GO LIVE writes the current one'],
    'a hand-edited live site' => [function (array $host, array $env): array {
        file_put_contents($host['fs'].PUBLIC_HTTP_FILE, publicHttpsRender('public-active', 'no-media-locations')."# edited\n");

        return $env;
    }, 'it is none of the known renders'],
    'a planned target' => [fn (array $host, array $env): array => [], 'lifecycle=planned in the trusted bundle\'s registry — --refresh needs active'],
    'an application that is down' => [function (array $host, array $env): array {
        publicHttpToggle($host, 'app-down');

        return $env;
    }, 'the application is not healthy'],
    // Nothing would tell the renders apart, after the change or after a return from it.
    'Nginx serving the current render already' => [function (array $host, array $env): array {
        file_put_contents($host['state'].'/live-public', publicHttpsRender('public-active'));

        return $env;
    }, "/.well-known/rateguru-render is the current render's word already — Nginx serves the current render while the file holds an earlier one"],
    'an address that does not answer' => [function (array $host, array $env): array {
        publicHttpToggle($host, 'render-proof-silent');

        return $env;
    }, '/.well-known/rateguru-render is not answered — neither the change nor a return from it could be proved'],
]);

it('keeps --confirm-public for --activate alone, and runs as root only', function () {
    publicHttpsReady($this->host);

    [$exit, $output] = publicHttpsRun($this->host, 'apply', [], 'tits-guru', ['--confirm-public']);
    expect($exit)->toBe(1, $output);
    expect($output)->toContain('--confirm-public belongs to --activate alone');

    if (! testProcessIsRoot()) {
        [$exit, $output] = publicHttpsRun($this->host, 'check', ['RATEGURU_PUBLICHTTP_EUID' => null]);
        expect($exit)->toBe(1, $output);
        expect($output)->toContain('prepare-public-https --check must run as root');
    }
});

it('never issues, renews or removes a certificate, runs Certbot, or touches the mail gateway', function () {
    $code = executableSourceLines(File::get(infraScript('prepare-public-https')));

    expect($code)->not->toMatch('/(?:^|[;&|(]|\$\(|\bthen|\bdo)\s*(?:certbot|postfix|postconf|opendkim|ufw|iptables|nft|nsupdate|dig|supervisorctl|service)\s/m');
    preg_match_all('/"\$\{(?:SYSTEMCTL_BIN|HOOK_SYSTEMCTL)\}" ([a-z-]+)/', $code, $verbs);
    expect(array_values(array_unique($verbs[1])))->toEqualCanonicalizing(['is-active', 'reload']);

    // Every write or removal names the site's file, its hook, or the run's own work directory.
    preg_match_all('/^\s*(?:rm|ln|install|mv|cp)\b.*$/m', $code, $writes);
    foreach ($writes[0] as $write) {
        expect($write)->toMatch('/HOOK_FILE|\$\{hook\}|\$\{site\}|\$\{incoming\}|\$\{WORK\}|\$\{source\}/', "an unexpected write: {$write}");
    }
});
