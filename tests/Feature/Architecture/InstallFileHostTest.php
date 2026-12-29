<?php

use Symfony\Component\Process\Process;

/**
 * install-file-host: the host names a target's files are served from, answered
 * by this host's Nginx — its pictures and video, and its built scripts, styles
 * and fonts.
 *
 * Every test runs the REAL installer against a simulated host. Nginx,
 * systemctl, Certbot and curl are stand-ins: the nginx one fails its -t where
 * the real one would, at a site naming a certificate that is not there; the
 * curl one gives back what the name would, a file of the webroot while the
 * name leads here, and a site's refusal of a hidden file once Nginx has been
 * reloaded with that site; hostname and getent say whether the name resolves
 * to an address of the host. The certificates are real, made by the openssl
 * the installer reads them with.
 *
 * What the two hosts share — the certificate, the waiting, the putting back —
 * is tried with the media host.
 */
const MEDIA_HOST_NAME = 'media.rateguru.staging.myprojects.pp.ua';

const MEDIA_HOST_SITE = '/etc/nginx/sites-available/rateguru-staging-media';

const MEDIA_HOST_LINK = '/etc/nginx/sites-enabled/rateguru-staging-media';

const STATIC_HOST_NAME = 'static.rateguru.staging.myprojects.pp.ua';

const STATIC_HOST_SITE = '/etc/nginx/sites-available/rateguru-staging-static';

/**
 * A host Nginx runs on, the name leading to it and Certbot having an account,
 * unless the options say otherwise.
 *
 * @param  array{dns?: bool, account?: bool, nginx?: bool, registry?: string}  $options
 * @return array{fs: string, state: string, log: string, env: array<string, string>}
 */
function fileHost(array $options = []): array
{
    $root = makeScratchDir('file-host', [
        '', '/fs/etc/nginx/sites-available', '/fs/etc/nginx/sites-enabled', '/fs/var/www/html', '/fs/etc/letsencrypt', '/bin', '/state', '/log',
    ]);

    if ($options['dns'] ?? true) {
        touch($root.'/state/leads-here');
    }
    if ($options['account'] ?? true) {
        mkdir($root.'/fs/etc/letsencrypt/accounts/acme-v02.api.letsencrypt.org/directory/abc', 0o755, true);
        touch($root.'/fs/etc/letsencrypt/accounts/acme-v02.api.letsencrypt.org/directory/abc/regr.json');
    }
    if ($options['nginx'] ?? true) {
        touch($root.'/state/nginx-active');
    }

    $stubs = [
        'nginx' => <<<'SH'
            #!/bin/bash
            echo "nginx $*" >> "$LOG/commands.log"
            [[ -f "$STATE/nginx-refuses" ]] && { echo 'nginx: [emerg] unexpected "}"' >&2; exit 1; }
            for link in "$FS"/etc/nginx/sites-enabled/*; do
                [[ -L "$link" ]] || continue
                while read -r file; do
                    [[ -s "$FS$file" ]] || { echo "nginx: [emerg] cannot load certificate \"$file\"" >&2; exit 1; }
                done < <(sed -nE 's/^ *ssl_certificate(_key)? (.*);$/\2/p' "$FS$(readlink "$link")")
            done
            SH,
        // What the reloaded Nginx runs is what was enabled when it was reloaded.
        'systemctl' => <<<'SH'
            #!/bin/bash
            echo "systemctl $*" >> "$LOG/commands.log"
            case "$1" in
                is-active) [[ -f "$STATE/nginx-active" ]] ;;
                reload) [[ -f "$STATE/reload-fails" ]] && exit 1
                    for host in media static; do
                        rm -f "$STATE/serving-$host"
                        [[ -L "$FS/etc/nginx/sites-enabled/rateguru-staging-$host" && ! -f "$STATE/never-answers" ]] && touch "$STATE/serving-$host"
                    done
                    exit 0 ;;
            esac
            SH,
        'certbot' => <<<'SH'
            #!/bin/bash
            echo "certbot $*" >> "$LOG/commands.log"
            [[ -f "$STATE/certbot-refused" ]] && { echo 'Certbot failed to authenticate some domains' >&2; exit 1; }
            while [[ $# -gt 0 ]]; do [[ "$1" == --cert-name ]] && name="$2"; shift; done
            "$STATE/make-certificate" "$name" 90
            SH,
        'hostname' => <<<'SH'
            #!/bin/bash
            echo '203.0.113.7 2001:db8::7 '
            SH,
        // The host's one QUIC listener: in place, unless a test takes it away.
        'quic-listener' => <<<'SH'
            #!/bin/bash
            echo "quic-listener $*" >> "$LOG/commands.log"
            [[ "$*" == --verify && ! -f "$STATE/no-quic-listener" ]]
            SH,
        'getent' => <<<'SH'
            #!/bin/bash
            [[ -f "$STATE/leads-here" ]] && echo '203.0.113.7     STREAM' || echo '198.51.100.1    STREAM'
            SH,
        'curl' => <<<'SH'
            #!/bin/bash
            url="${@: -1}"
            if [[ "$url" == https://* && -f "$STATE/certificate-unfit" && " $* " != *" --insecure "* ]]; then echo -n 000; exit 60; fi
            case "$url" in
                http://*/.well-known/acme-challenge/*) [[ -f "$STATE/leads-here" ]] || exit 6
                    cat "$FS/var/www/html/.well-known/acme-challenge/${url##*/}" ;;
                https://media.*/media/.answers) [[ -f "$STATE/serving-media" ]] && echo -n 403 || echo -n 404 ;;
                https://static.*/build/assets/.answers) [[ -f "$STATE/serving-static" ]] && echo -n 403 || echo -n 404 ;;
                *) exit 64 ;;
            esac
            SH,
    ];

    foreach ($stubs as $name => $body) {
        file_put_contents($root.'/bin/'.$name, preg_replace('/^ {12}/m', '', $body)."\n");
        chmod($root.'/bin/'.$name, 0o755);
    }

    // A certificate as Certbot leaves one, valid for the given number of days; for none, one that has ended.
    file_put_contents($root.'/state/make-certificate', <<<'SH'
        #!/bin/bash
        set -e
        live="$FS/etc/letsencrypt/live/$3"
        [[ -n "$3" ]] || live="$FS/etc/letsencrypt/live/$1"
        mkdir -p "$live"
        openssl req -newkey ec -pkeyopt ec_paramgen_curve:prime256v1 -nodes -subj "/CN=$1" -keyout "$live/privkey.pem" -out "$live/request.pem" 2>/dev/null
        printf '[ca]\ndefault_ca=d\n[d]\ndatabase=%s\nserial=%s\nnew_certs_dir=%s\ndefault_md=sha256\npolicy=p\nunique_subject=no\n[p]\ncommonName=supplied\n[x]\nsubjectAltName=DNS:%s\n' \
            "$live/index" "$live/serial" "$live" "$1" > "$live/ca.conf"
        : > "$live/index"; echo 01 > "$live/serial"
        if [[ "$2" == 0 ]]; then dates=(-startdate 20260101000000Z -enddate 20260201000000Z); else dates=(-days "$2"); fi
        openssl ca -batch -selfsign -config "$live/ca.conf" -extensions x -keyfile "$live/privkey.pem" -in "$live/request.pem" \
            "${dates[@]}" -notext -out "$live/fullchain.pem" 2>/dev/null
        SH);
    chmod($root.'/state/make-certificate', 0o755);

    return ['fs' => $root.'/fs', 'state' => $root.'/state', 'log' => $root.'/log', 'env' => [
        'PATH' => $root.'/bin:'.getenv('PATH'),
        'FS' => $root.'/fs',
        'STATE' => $root.'/state',
        'LOG' => $root.'/log',
        'RATEGURU_ALLOW_TEST_OVERRIDES' => 'true',
        'RATEGURU_FILEHOST_EUID' => '0',
        'RATEGURU_FILEHOST_FS_ROOT' => $root.'/fs',
        'RATEGURU_FILEHOST_SOURCE_REGISTRY' => $options['registry'] ?? base_path('infrastructure/config/deployment-targets.json'),
        'RATEGURU_FILEHOST_FILE_OWNER' => (string) posix_getuid(),
        'RATEGURU_FILEHOST_FILE_GROUP' => (string) posix_getgid(),
        'RATEGURU_FILEHOST_ANSWER_WAIT' => '1',
        'RATEGURU_FILEHOST_QUIC_LISTENER_BIN' => $root.'/bin/quic-listener',
    ]];
}

/** @return array{0: int, 1: string} the exit code and everything it printed */
function runFileHost(array $host, string $mode, string $target = 'staging-main', string $which = 'media'): array
{
    $process = new Process([base_path('infrastructure/scripts/install-file-host'), "--{$mode}", '--host', $which, '--target', $target], env: $host['env']);
    $process->run();

    return [$process->getExitCode(), $process->getOutput().$process->getErrorOutput()];
}

function fileHostLog(array $host): string
{
    return is_file($host['log'].'/commands.log') ? (string) file_get_contents($host['log'].'/commands.log') : '';
}

it('gets a certificate for the name, installs its site, and changes nothing the second time', function () {
    $host = fileHost();

    [$exit, $output] = runFileHost($host, 'apply');

    expect($exit)->toBe(0, $output)
        ->and($output)->toContain('FILE-HOST media enabled — https://'.MEDIA_HOST_NAME.', certificate until ')
        ->and(fileHostLog($host))->toContain('certbot certonly --non-interactive --webroot --webroot-path /var/www/html --cert-name '.MEDIA_HOST_NAME.' --domain '.MEDIA_HOST_NAME)
        ->and(readlink($host['fs'].MEDIA_HOST_LINK))->toBe(MEDIA_HOST_SITE)
        ->and(substr(sprintf('%o', fileperms($host['fs'].MEDIA_HOST_SITE)), -3))->toBe('644')
        // The proof that the name leads here is taken away again.
        ->and(glob($host['fs'].'/var/www/html/.well-known/acme-challenge/*'))->toBe([]);

    [$verifyExit, $verifyOutput] = runFileHost($host, 'verify');
    expect($verifyExit)->toBe(0, $verifyOutput)->and($verifyOutput)->toContain('FILE-HOST media enabled');

    file_put_contents($host['log'].'/commands.log', '');
    [$againExit, $againOutput] = runFileHost($host, 'apply');
    expect($againExit)->toBe(0, $againOutput)
        ->and($againOutput)->toContain('FILE-HOST media enabled')->not->toContain('[apply]')
        ->and(fileHostLog($host))->not->toContain('reload')->not->toContain('certbot');
});

it('serves the public media alone, open to every page and to no search engine on staging', function () {
    $host = fileHost();
    runFileHost($host, 'apply');
    $site = (string) file_get_contents($host['fs'].MEDIA_HOST_SITE);

    expect($site)
        ->toContain('server_name '.MEDIA_HOST_NAME.';')
        ->toContain('root /home/www/rateguru/staging/current/public/storage;')
        ->toContain("    location / {\n        return 404;\n    }")
        ->toContain('location ^~ /media/ {')
        ->toContain('add_header Cache-Control "public, max-age=604800";')
        ->toContain('add_header Access-Control-Allow-Origin "*";')
        // The site's pages may see how long a picture took to come.
        ->toContain('add_header Timing-Allow-Origin "https://rateguru.staging.myprojects.pp.ua";')
        ->toContain('add_header X-Robots-Tag "noindex";')
        ->toContain('default_type image/avif;')
        // Nginx gives a location with an add_header of its own none of the ones
        // above; most pictures are AVIF.
        ->and(preg_match('/location ~ \\\\\.avif\$ \{(.*?)\n        \}/s', $site, $avif))->toBe(1)
        ->and($avif[1])->not->toContain('add_header')
        ->and($site)
        ->not->toContain('auth_basic')
        ->not->toContain('fastcgi')
        ->not->toContain('default_server');
});

it('serves the built scripts, styles and fonts alone, for good and to every page', function () {
    $host = fileHost();
    runFileHost($host, 'apply');

    [$exit, $output] = runFileHost($host, 'apply', which: 'static');
    $site = (string) file_get_contents($host['fs'].STATIC_HOST_SITE);

    expect($exit)->toBe(0, $output)
        ->and($output)->toContain('FILE-HOST static enabled — https://'.STATIC_HOST_NAME.', certificate until ')
        ->and($site)
        ->toContain('server_name '.STATIC_HOST_NAME.';')
        ->toContain('root /home/www/rateguru/staging/current/public;')
        ->toContain("    location / {\n        return 404;\n    }")
        ->toContain('location ^~ /build/assets/ {')
        ->toContain('add_header Cache-Control "public, max-age=31536000, immutable";')
        ->toContain('add_header Access-Control-Allow-Origin "*";')
        ->toContain('add_header Timing-Allow-Origin "https://rateguru.staging.myprojects.pp.ua";')
        ->toContain('add_header X-Robots-Tag "noindex";')
        ->toContain('gzip_types text/css text/javascript application/javascript')
        ->not->toContain('/media/')
        ->not->toContain('auth_basic')
        ->not->toContain('fastcgi')
        ->not->toContain('default_server');

    // Each of the two is converged, waits and comes out by itself.
    unlink($host['fs'].'/etc/letsencrypt/live/'.STATIC_HOST_NAME.'/privkey.pem');
    runFileHost($host, 'disable-unfit');
    expect(file_exists($host['fs'].STATIC_HOST_SITE))->toBeTrue();
    runFileHost($host, 'disable-unfit', which: 'static');
    expect(file_exists($host['fs'].STATIC_HOST_SITE))->toBeFalse()
        ->and(runFileHost($host, 'verify')[0])->toBe(0);

    unlink($host['state'].'/leads-here');
    [, $output] = runFileHost($host, 'apply', which: 'static');
    expect($output)->toContain('FILE-HOST static waiting — '.STATIC_HOST_NAME.' does not lead to this host')
        ->and(array_map(basename(...), glob($host['fs'].'/var/lib/*/*')))->toBe(['staging-main.waiting'])
        ->and(is_dir($host['fs'].'/var/lib/rateguru-static-host'))->toBeTrue();
});

it('answers over HTTP/3 with a plain QUIC listener, and says so with every file it serves', function (string $which, string $site) {
    $host = fileHost();
    [$exit, $output] = runFileHost($host, 'apply', which: $which);
    expect($exit)->toBe(0, $output);

    // The socket's options are the host's one QUIC listener's; the folder it serves sets headers of its
    // own and says Alt-Svc again. Port 80 only sends a browser on, and says nothing of it.
    expect(preg_match_all('/^server \{\n.*?^\}/ms', (string) file_get_contents($host['fs'].$site), $servers))->toBe(2);
    expect(nginxHttp3Problems($servers[0][1]))->toBe([])
        ->and($servers[0][0])->not->toContain('quic')->not->toContain('Alt-Svc');
})->with(['media' => ['media', MEDIA_HOST_SITE], 'static' => ['static', STATIC_HOST_SITE]]);

it('takes a site of the render before HTTP/3 for drift, and writes the current one over it', function () {
    $host = fileHost();
    runFileHost($host, 'apply');
    $current = (string) file_get_contents($host['fs'].MEDIA_HOST_SITE);

    // The site as the render before HTTP/3 wrote it: no QUIC listener, and no Alt-Svc.
    $earlier = nginxWithoutHttp3($current);
    expect($earlier)->not->toContain('quic')->not->toContain('Alt-Svc')->toContain("    listen [::]:443 ssl http2;\n\n    server_name");
    file_put_contents($host['fs'].MEDIA_HOST_SITE, $earlier);

    [$exit, $output] = runFileHost($host, 'verify');
    expect($exit)->not->toBe(0)
        ->and($output)->toContain('DRIFT    site')->toContain('rateguru-staging-media is different — --apply installs it');

    file_put_contents($host['log'].'/commands.log', '');
    [$exit, $output] = runFileHost($host, 'apply');
    expect($exit)->toBe(0, $output)
        ->and($output)->toContain('installing the media host\'s site rateguru-staging-media')
        ->and(file_get_contents($host['fs'].MEDIA_HOST_SITE))->toBe($current)
        ->and(fileHostLog($host))->toContain('nginx -t')->toContain('systemctl reload nginx');
});

it('writes a site that speaks HTTP/3 only beside the host\'s one QUIC listener, as run on its own or in a target-scoped repair', function () {
    $host = fileHost();
    touch($host['state'].'/no-quic-listener');

    // A new site: refused, and nothing of it in place.
    [$exit, $output] = runFileHost($host, 'apply');
    expect($exit)->toBe(1, $output)
        ->and($output)->toContain('the host\'s one QUIC listener is not in place (install-quic-listener --verify fails), and rateguru-staging-media speaks HTTP/3 beside it alone — Prepare Host installs the listener first; nothing was changed')
        ->and(file_exists($host['fs'].MEDIA_HOST_SITE))->toBeFalse()
        ->and(is_link($host['fs'].MEDIA_HOST_LINK))->toBeFalse()
        // No nginx -t and no reload: nothing was put to Nginx.
        ->and(fileHostLog($host))->not->toMatch('/^(nginx |systemctl reload)/m');

    // A site of the render before HTTP/3 stays as it is until the listener is there.
    unlink($host['state'].'/no-quic-listener');
    expect(runFileHost($host, 'apply')[0])->toBe(0);
    $current = (string) file_get_contents($host['fs'].MEDIA_HOST_SITE);
    file_put_contents($host['fs'].MEDIA_HOST_SITE, nginxWithoutHttp3($current));
    touch($host['state'].'/no-quic-listener');
    file_put_contents($host['log'].'/commands.log', '');

    [$exit, $output] = runFileHost($host, 'apply');
    expect($exit)->toBe(1, $output)
        ->and($output)->toContain('nothing was changed')
        ->and(file_get_contents($host['fs'].MEDIA_HOST_SITE))->toBe(nginxWithoutHttp3($current))
        ->and(fileHostLog($host))->toContain('quic-listener --verify')->not->toMatch('/^(nginx |systemctl reload)/m');

    unlink($host['state'].'/no-quic-listener');
    expect(runFileHost($host, 'apply')[0])->toBe(0)
        ->and(file_get_contents($host['fs'].MEDIA_HOST_SITE))->toBe($current);
});

it('lets search engines list a production target’s pictures, and lets every site of it time them', function () {
    $registry = buildMutatedRegistry('.targets["tits-guru"].media_hostname = "media.tits.guru" | .targets["tits-guru"].public_hostnames += ["www.tits.guru"]');
    $host = fileHost(['registry' => $registry]);

    try {
        // The stand-in for a reloaded Nginx answers for staging's site alone.
        @unlink($host['state'].'/nginx-active');
        [$exit, $output] = runFileHost($host, 'apply', 'tits-guru');

        expect($exit)->toBe(0, $output)
            ->and((string) file_get_contents($host['fs'].'/etc/nginx/sites-available/rateguru-tits-guru-media'))
            ->toContain('server_name media.tits.guru;')
            ->toContain('root /home/www/rateguru/production/tits-guru/current/public/storage;')
            ->toContain('add_header Timing-Allow-Origin "https://tits.guru, https://www.tits.guru";')
            ->not->toContain('X-Robots-Tag');
    } finally {
        @unlink($registry);
    }
});

it('waits, for the reason it names, and installs nothing until it can have a certificate', function (array $options, ?string $toggle, string $reason) {
    $host = fileHost($options);
    if ($toggle !== null) {
        touch($host['state'].'/'.$toggle);
    }

    [$exit, $output] = runFileHost($host, 'apply');
    [$verifyExit, $verifyOutput] = runFileHost($host, 'verify');

    expect($exit)->toBe(0, $output)
        ->and($output)->toContain('FILE-HOST media waiting — '.$reason)
        ->and($verifyExit)->toBe(0, $verifyOutput)
        ->and($verifyOutput)->toContain('FILE-HOST media waiting — '.$reason)->toContain('  WARN     certificate')
        ->and(file_exists($host['fs'].MEDIA_HOST_SITE))->toBeFalse()
        ->and(fileHostLog($host))->not->toMatch('/^systemctl reload/m');
    $toggle === null && expect(fileHostLog($host))->not->toContain('certbot');
})->with([
    'the name leads elsewhere' => [['dns' => false], null, MEDIA_HOST_NAME.' does not lead to this host over port 80'],
    'no account' => [['account' => false], null, 'Certbot has no account on this host'],
    'refused' => [[], 'certbot-refused', 'Certbot was refused a certificate'],
]);

it('fails --verify once the name leads here and the last try is not a recent one, so that its callers run --apply', function () {
    $host = fileHost(['dns' => false]);

    // Never tried, and nothing to try yet.
    expect(runFileHost($host, 'verify')[0])->toBe(0);

    runFileHost($host, 'apply');
    touch($host['state'].'/leads-here');
    expect(runFileHost($host, 'verify')[0])->toBe(0);

    touch($host['fs'].'/var/lib/rateguru-media-host/staging-main.waiting', time() - 16 * 60);
    [$verifyExit, $verifyOutput] = runFileHost($host, 'verify');
    expect($verifyExit)->toBe(1)->and($verifyOutput)->toContain('the name leads to this host: --apply asks for one');

    [$exit, $output] = runFileHost($host, 'apply');
    expect($exit)->toBe(0, $output)
        ->and($output)->toContain('FILE-HOST media enabled')
        ->and(glob($host['fs'].'/var/lib/rateguru-media-host/*'))->toBe([]);
});

it('takes out a site whose certificate is gone before anyone tests the sites, and touches no other', function () {
    $host = fileHost();
    runFileHost($host, 'apply');
    file_put_contents($host['log'].'/commands.log', '');

    [$exit, $output] = runFileHost($host, 'disable-unfit');
    expect($exit)->toBe(0, $output)
        ->and($output)->toBe('')
        ->and(fileHostLog($host))->toBe('')
        ->and(is_link($host['fs'].MEDIA_HOST_LINK))->toBeTrue();

    unlink($host['fs'].'/etc/letsencrypt/live/'.MEDIA_HOST_NAME.'/privkey.pem');
    [$verifyExit, $verifyOutput] = runFileHost($host, 'verify');
    expect($verifyExit)->toBe(1)->and($verifyOutput)->toContain('Nginx refuses its next reload');

    // Another site is broken too: its owner repairs it next, and could not with this one in the way.
    touch($host['state'].'/nginx-refuses');
    [$exit, $output] = runFileHost($host, 'disable-unfit');
    expect($exit)->toBe(0, $output)
        ->and($output)->toContain('privkey.pem is gone')
        ->and(file_exists($host['fs'].MEDIA_HOST_SITE))->toBeFalse()
        ->and(is_link($host['fs'].MEDIA_HOST_LINK))->toBeFalse();
});

it('reloads Nginx when it does not serve the site as it is installed', function () {
    $host = fileHost();
    runFileHost($host, 'apply');
    unlink($host['state'].'/serving-media');

    [$exit, $output] = runFileHost($host, 'apply');
    expect($exit)->toBe(0, $output)
        ->and($output)->toContain('reloading Nginx')->toContain('FILE-HOST media enabled')
        ->and(runFileHost($host, 'verify')[0])->toBe(0);

    unlink($host['state'].'/serving-media');
    touch($host['state'].'/never-answers');
    [$exit, $output] = runFileHost($host, 'apply');
    expect($exit)->toBe(1)->and($output)->toContain('does not answer from this host, with its site installed');
});

it('leaves a file it could not put back where it is', function (string $path, string $refusal) {
    $host = fileHost();
    str_contains($path, 'available') ? symlink('/etc/hosts', $host['fs'].$path) : file_put_contents($host['fs'].$path, 'somebody’s');

    [$exit, $output] = runFileHost($host, 'apply');
    expect($exit)->toBe(1)
        ->and($output)->toContain($refusal)
        ->and(str_contains($path, 'available') ? readlink($host['fs'].$path) : file_get_contents($host['fs'].$path))
        ->toBe(str_contains($path, 'available') ? '/etc/hosts' : 'somebody’s');
})->with([
    [MEDIA_HOST_SITE, 'is not a regular file'],
    [MEDIA_HOST_LINK, 'is not a link'],
]);

it('puts back what was there when Nginx refuses the site, cannot be reloaded, or does not answer the name', function (string $toggle, string $refusal) {
    $host = fileHost();
    touch($host['state'].'/'.$toggle);

    [$exit, $output] = runFileHost($host, 'apply');
    expect($exit)->toBe(1)
        ->and($output)->toContain($refusal)
        ->and(file_exists($host['fs'].MEDIA_HOST_SITE))->toBeFalse()
        ->and(is_link($host['fs'].MEDIA_HOST_LINK))->toBeFalse();

    // And an installed site that is to be replaced comes back as it was.
    unlink($host['state'].'/'.$toggle);
    runFileHost($host, 'apply');
    file_put_contents($host['fs'].MEDIA_HOST_SITE, str_replace('604800', '60', (string) file_get_contents($host['fs'].MEDIA_HOST_SITE)));
    $edited = file_get_contents($host['fs'].MEDIA_HOST_SITE);
    touch($host['state'].'/'.$toggle);

    [$exit] = runFileHost($host, 'apply');
    expect($exit)->toBe(1)
        ->and(file_get_contents($host['fs'].MEDIA_HOST_SITE))->toBe($edited)
        ->and(readlink($host['fs'].MEDIA_HOST_LINK))->toBe(MEDIA_HOST_SITE)
        ->and(glob($host['fs'].'/etc/nginx/sites-available/*'))->toBe([$host['fs'].MEDIA_HOST_SITE]);
})->with([
    ['nginx-refuses', 'nginx -t refuses the change'],
    ['reload-fails', 'Nginx could not be reloaded'],
    ['never-answers', 'does not answer from this host after the reload'],
]);

it('writes an edited site again, and says so before', function () {
    $host = fileHost();
    runFileHost($host, 'apply');
    file_put_contents($host['fs'].MEDIA_HOST_SITE, "\n# edited on the host\n", FILE_APPEND);

    [$verifyExit, $verifyOutput] = runFileHost($host, 'verify');
    [$checkExit, $checkOutput] = runFileHost($host, 'check');
    expect($verifyExit)->toBe(1)->and($verifyOutput)->toContain('FILE-HOST media not as --apply leaves it')
        ->and($checkExit)->toBe(0, $checkOutput)->and($checkOutput)->toContain('is different — --apply installs it');

    [$exit, $output] = runFileHost($host, 'apply');
    expect($exit)->toBe(0, $output)
        ->and((string) file_get_contents($host['fs'].MEDIA_HOST_SITE))->not->toContain('edited on the host');
});

it('renews a certificate that has expired or names another host, and leaves the site for a CDN in front of it when it cannot', function (string $name, string $days, string $problem) {
    $host = fileHost();
    runFileHost($host, 'apply');
    (new Process([$host['state'].'/make-certificate', $name, $days, MEDIA_HOST_NAME], env: $host['env']))->mustRun();

    [$verifyExit, $verifyOutput] = runFileHost($host, 'verify');
    expect($verifyExit)->toBe(1)->and($verifyOutput)->toContain($problem);

    [$exit, $output] = runFileHost($host, 'apply');
    expect($exit)->toBe(0, $output)->and($output)->toContain('FILE-HOST media enabled');

    (new Process([$host['state'].'/make-certificate', $name, $days, MEDIA_HOST_NAME], env: $host['env']))->mustRun();
    unlink($host['state'].'/leads-here');

    [$exit, $output] = runFileHost($host, 'apply');
    expect($exit)->toBe(0, $output)
        ->and($output)->toContain('FILE-HOST media waiting')
        ->and(is_link($host['fs'].MEDIA_HOST_LINK))->toBeTrue();
    [$verifyExit, $verifyOutput] = runFileHost($host, 'verify');
    expect($verifyExit)->toBe(0, $verifyOutput)->and($verifyOutput)->toContain('FILE-HOST media waiting');

    // Only one whose files are gone comes out: nginx -t would fail over it for every site of the host.
    unlink($host['fs'].'/etc/letsencrypt/live/'.MEDIA_HOST_NAME.'/privkey.pem');
    [$exit, $output] = runFileHost($host, 'apply');
    expect($exit)->toBe(0, $output)->and(is_link($host['fs'].MEDIA_HOST_LINK))->toBeFalse();
})->with([
    'another host’s' => ['media.example.test', '90', 'does not name '.MEDIA_HOST_NAME],
    'expired' => [MEDIA_HOST_NAME, '0', 'has expired'],
]);

it('brings the site up to date while its certificate waits: the renewal may need what changed', function () {
    $host = fileHost();
    runFileHost($host, 'apply');
    $site = (string) file_get_contents($host['fs'].MEDIA_HOST_SITE);
    (new Process([$host['state'].'/make-certificate', MEDIA_HOST_NAME, '0', MEDIA_HOST_NAME], env: $host['env']))->mustRun();
    unlink($host['state'].'/leads-here');
    touch($host['state'].'/certificate-unfit');
    file_put_contents($host['fs'].MEDIA_HOST_SITE, "# as an earlier version rendered it\n".$site);

    [$verifyExit, $verifyOutput] = runFileHost($host, 'verify');
    expect($verifyExit)->toBe(1)->and($verifyOutput)->toContain('  DRIFT    site')->toContain('has expired');

    [$exit, $output] = runFileHost($host, 'apply');
    expect($exit)->toBe(0, $output)
        ->and($output)->toContain('up to date while its certificate waits')->toContain('FILE-HOST media waiting')
        ->and((string) file_get_contents($host['fs'].MEDIA_HOST_SITE))->toBe($site)
        ->and(runFileHost($host, 'verify')[0])->toBe(0);
});

it('takes no answer over a certificate that does not hold, except while one waits', function () {
    $host = fileHost();
    runFileHost($host, 'apply');
    expect(runFileHost($host, 'verify')[0])->toBe(0);

    // The certificate on the disk is good, and what Nginx answers with is not.
    touch($host['state'].'/certificate-unfit');
    [$verifyExit, $verifyOutput] = runFileHost($host, 'verify');
    expect($verifyExit)->toBe(1)->and($verifyOutput)->toContain('  DRIFT    answer')->toContain('does not answer from this host with the media site');
});

it('has nothing to do for a target without the name, and takes out the site of one that gave it up', function () {
    $registry = buildMutatedRegistry('del(.targets["staging-main"].media_hostname)');
    $host = fileHost();
    runFileHost($host, 'apply');
    $host['env']['RATEGURU_FILEHOST_SOURCE_REGISTRY'] = $registry;

    try {
        [$verifyExit, $verifyOutput] = runFileHost($host, 'verify');
        expect($verifyExit)->toBe(1)->and($verifyOutput)->toContain('--apply removes it');

        [$exit, $output] = runFileHost($host, 'apply');
        expect($exit)->toBe(0, $output)
            ->and($output)->toContain('FILE-HOST media off — staging-main has no media_hostname')
            ->and(file_exists($host['fs'].MEDIA_HOST_SITE))->toBeFalse();

        [$verifyExit, $verifyOutput] = runFileHost($host, 'verify');
        expect($verifyExit)->toBe(0, $verifyOutput)->and($verifyOutput)->toContain('FILE-HOST media off');
    } finally {
        @unlink($registry);
    }
});

it('refuses a run that is not root’s, an unknown target and a missing argument', function () {
    $host = fileHost();
    $script = base_path('infrastructure/scripts/install-file-host');

    expect(runFileHost($host, 'apply', 'nobody')[0])->toBe(1)
        ->and(runFileHost($host, 'apply', which: 'pictures')[0])->toBe(1);

    foreach (['--apply --host media', '--host media --target staging-main', '--apply --target staging-main'] as $arguments) {
        expect(Process::fromShellCommandline("{$script} {$arguments}", env: $host['env'])->run())->toBe(1, $arguments);
    }

    $host['env']['RATEGURU_FILEHOST_EUID'] = '1000';
    [$exit, $output] = runFileHost($host, 'verify');
    expect($exit)->toBe(1)->and($output)->toContain('must run as root');
});
