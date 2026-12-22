<?php

use Symfony\Component\Process\Process;

/**
 * install-media-host: the host name a target's pictures and video are served
 * from, answered by this host's Nginx.
 *
 * Every test runs the REAL installer against a simulated host. Nginx,
 * systemctl, Certbot and curl are stand-ins: the nginx one fails its -t where
 * the real one would, at a site naming a certificate that is not there; the
 * curl one gives back what the name would, a file of the webroot while the
 * name leads here, and the media site's refusal of a hidden file once Nginx
 * has been reloaded with that site; hostname and getent say whether the name
 * resolves to an address of the host. The certificates are real, made by the
 * openssl the installer reads them with.
 */
const MEDIA_HOST_NAME = 'media.rateguru.staging.myprojects.pp.ua';

const MEDIA_HOST_SITE = '/etc/nginx/sites-available/rateguru-staging-media';

const MEDIA_HOST_LINK = '/etc/nginx/sites-enabled/rateguru-staging-media';

/**
 * A host Nginx runs on, the name leading to it and Certbot having an account,
 * unless the options say otherwise.
 *
 * @param  array{dns?: bool, account?: bool, nginx?: bool, registry?: string}  $options
 * @return array{fs: string, state: string, log: string, env: array<string, string>}
 */
function mediaHost(array $options = []): array
{
    $root = makeScratchDir('media-host', [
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
                    rm -f "$STATE/serving"
                    [[ -L "$FS/etc/nginx/sites-enabled/rateguru-staging-media" && ! -f "$STATE/never-answers" ]] && touch "$STATE/serving"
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
        'getent' => <<<'SH'
            #!/bin/bash
            [[ -f "$STATE/leads-here" ]] && echo '203.0.113.7     STREAM' || echo '198.51.100.1    STREAM'
            SH,
        'curl' => <<<'SH'
            #!/bin/bash
            url="${@: -1}"
            case "$url" in
                http://*/.well-known/acme-challenge/*) [[ -f "$STATE/leads-here" ]] || exit 6
                    cat "$FS/var/www/html/.well-known/acme-challenge/${url##*/}" ;;
                https://*/media/.answers) [[ -f "$STATE/serving" ]] && echo -n 403 || echo -n 404 ;;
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
        'RATEGURU_MEDIAHOST_EUID' => '0',
        'RATEGURU_MEDIAHOST_FS_ROOT' => $root.'/fs',
        'RATEGURU_MEDIAHOST_SOURCE_REGISTRY' => $options['registry'] ?? base_path('infrastructure/config/deployment-targets.json'),
        'RATEGURU_MEDIAHOST_FILE_OWNER' => (string) posix_getuid(),
        'RATEGURU_MEDIAHOST_FILE_GROUP' => (string) posix_getgid(),
        'RATEGURU_MEDIAHOST_ANSWER_WAIT' => '1',
    ]];
}

/** @return array{0: int, 1: string} the exit code and everything it printed */
function runMediaHost(array $host, string $mode, string $target = 'staging-main'): array
{
    $process = new Process([base_path('infrastructure/scripts/install-media-host'), "--{$mode}", '--target', $target], env: $host['env']);
    $process->run();

    return [$process->getExitCode(), $process->getOutput().$process->getErrorOutput()];
}

function mediaHostLog(array $host): string
{
    return is_file($host['log'].'/commands.log') ? (string) file_get_contents($host['log'].'/commands.log') : '';
}

it('gets a certificate for the name, installs its site, and changes nothing the second time', function () {
    $host = mediaHost();

    [$exit, $output] = runMediaHost($host, 'apply');

    expect($exit)->toBe(0, $output)
        ->and($output)->toContain('MEDIA-HOST enabled — https://'.MEDIA_HOST_NAME.', certificate until ')
        ->and(mediaHostLog($host))->toContain('certbot certonly --non-interactive --webroot --webroot-path /var/www/html --cert-name '.MEDIA_HOST_NAME.' --domain '.MEDIA_HOST_NAME)
        ->and(readlink($host['fs'].MEDIA_HOST_LINK))->toBe(MEDIA_HOST_SITE)
        ->and(substr(sprintf('%o', fileperms($host['fs'].MEDIA_HOST_SITE)), -3))->toBe('644')
        // The proof that the name leads here is taken away again.
        ->and(glob($host['fs'].'/var/www/html/.well-known/acme-challenge/*'))->toBe([]);

    [$verifyExit, $verifyOutput] = runMediaHost($host, 'verify');
    expect($verifyExit)->toBe(0, $verifyOutput)->and($verifyOutput)->toContain('MEDIA-HOST enabled');

    file_put_contents($host['log'].'/commands.log', '');
    [$againExit, $againOutput] = runMediaHost($host, 'apply');
    expect($againExit)->toBe(0, $againOutput)
        ->and($againOutput)->toContain('MEDIA-HOST enabled')->not->toContain('[apply]')
        ->and(mediaHostLog($host))->not->toContain('reload')->not->toContain('certbot');
});

it('serves the public media alone, open to every page and to no search engine on staging', function () {
    $host = mediaHost();
    runMediaHost($host, 'apply');
    $site = (string) file_get_contents($host['fs'].MEDIA_HOST_SITE);

    expect($site)
        ->toContain('server_name '.MEDIA_HOST_NAME.';')
        ->toContain('root /home/www/rateguru/staging/current/public/storage;')
        ->toContain("    location / {\n        return 404;\n    }")
        ->toContain('location ^~ /media/ {')
        ->toContain('add_header Cache-Control "public, max-age=604800";')
        ->toContain('add_header Access-Control-Allow-Origin "*";')
        ->toContain('add_header X-Robots-Tag "noindex";')
        ->toContain('default_type image/avif;')
        ->not->toContain('auth_basic')
        ->not->toContain('fastcgi')
        ->not->toContain('default_server');
});

it('lets search engines list a production target’s pictures', function () {
    $registry = buildMutatedRegistry('.targets["tits-guru"].media_hostname = "media.tits.guru"');
    $host = mediaHost(['registry' => $registry]);

    try {
        // The stand-in for a reloaded Nginx answers for staging's site alone.
        @unlink($host['state'].'/nginx-active');
        [$exit, $output] = runMediaHost($host, 'apply', 'tits-guru');

        expect($exit)->toBe(0, $output)
            ->and((string) file_get_contents($host['fs'].'/etc/nginx/sites-available/rateguru-tits-guru-media'))
            ->toContain('server_name media.tits.guru;')
            ->toContain('root /home/www/rateguru/production/tits-guru/current/public/storage;')
            ->not->toContain('X-Robots-Tag');
    } finally {
        @unlink($registry);
    }
});

it('waits, for the reason it names, and installs nothing until it can have a certificate', function (array $options, ?string $toggle, string $reason) {
    $host = mediaHost($options);
    if ($toggle !== null) {
        touch($host['state'].'/'.$toggle);
    }

    [$exit, $output] = runMediaHost($host, 'apply');
    [$verifyExit, $verifyOutput] = runMediaHost($host, 'verify');

    expect($exit)->toBe(0, $output)
        ->and($output)->toContain('MEDIA-HOST waiting — '.$reason)
        ->and($verifyExit)->toBe(0, $verifyOutput)
        ->and($verifyOutput)->toContain('MEDIA-HOST waiting — '.$reason)->toContain('  WARN     certificate')
        ->and(file_exists($host['fs'].MEDIA_HOST_SITE))->toBeFalse()
        ->and(mediaHostLog($host))->not->toMatch('/^systemctl reload/m');
    $toggle === null && expect(mediaHostLog($host))->not->toContain('certbot');
})->with([
    'the name leads elsewhere' => [['dns' => false], null, MEDIA_HOST_NAME.' does not lead to this host over port 80'],
    'no account' => [['account' => false], null, 'Certbot has no account on this host'],
    'refused' => [[], 'certbot-refused', 'Certbot was refused a certificate'],
]);

it('fails --verify once the name leads here and the last try is not a recent one, so that its callers run --apply', function () {
    $host = mediaHost(['dns' => false]);

    // Never tried, and nothing to try yet.
    expect(runMediaHost($host, 'verify')[0])->toBe(0);

    runMediaHost($host, 'apply');
    touch($host['state'].'/leads-here');
    expect(runMediaHost($host, 'verify')[0])->toBe(0);

    touch($host['fs'].'/var/lib/rateguru-media-host/staging-main.waiting', time() - 16 * 60);
    [$verifyExit, $verifyOutput] = runMediaHost($host, 'verify');
    expect($verifyExit)->toBe(1)->and($verifyOutput)->toContain('the name leads to this host: --apply asks for one');

    [$exit, $output] = runMediaHost($host, 'apply');
    expect($exit)->toBe(0, $output)
        ->and($output)->toContain('MEDIA-HOST enabled')
        ->and(glob($host['fs'].'/var/lib/rateguru-media-host/*'))->toBe([]);
});

it('takes out a site whose certificate is gone before anyone tests the sites, and touches no other', function () {
    $host = mediaHost();
    runMediaHost($host, 'apply');
    file_put_contents($host['log'].'/commands.log', '');

    [$exit, $output] = runMediaHost($host, 'disable-unfit');
    expect($exit)->toBe(0, $output)
        ->and($output)->toBe('')
        ->and(mediaHostLog($host))->toBe('')
        ->and(is_link($host['fs'].MEDIA_HOST_LINK))->toBeTrue();

    unlink($host['fs'].'/etc/letsencrypt/live/'.MEDIA_HOST_NAME.'/privkey.pem');
    [$verifyExit, $verifyOutput] = runMediaHost($host, 'verify');
    expect($verifyExit)->toBe(1)->and($verifyOutput)->toContain('Nginx refuses its next reload');

    // Another site is broken too: its owner repairs it next, and could not with this one in the way.
    touch($host['state'].'/nginx-refuses');
    [$exit, $output] = runMediaHost($host, 'disable-unfit');
    expect($exit)->toBe(0, $output)
        ->and($output)->toContain('privkey.pem is gone')
        ->and(file_exists($host['fs'].MEDIA_HOST_SITE))->toBeFalse()
        ->and(is_link($host['fs'].MEDIA_HOST_LINK))->toBeFalse();
});

it('reloads Nginx when it does not serve the site as it is installed', function () {
    $host = mediaHost();
    runMediaHost($host, 'apply');
    unlink($host['state'].'/serving');

    [$exit, $output] = runMediaHost($host, 'apply');
    expect($exit)->toBe(0, $output)
        ->and($output)->toContain('reloading Nginx')->toContain('MEDIA-HOST enabled')
        ->and(runMediaHost($host, 'verify')[0])->toBe(0);

    unlink($host['state'].'/serving');
    touch($host['state'].'/never-answers');
    [$exit, $output] = runMediaHost($host, 'apply');
    expect($exit)->toBe(1)->and($output)->toContain('does not answer from this host, with its site installed');
});

it('leaves a file it could not put back where it is', function (string $path, string $refusal) {
    $host = mediaHost();
    str_contains($path, 'available') ? symlink('/etc/hosts', $host['fs'].$path) : file_put_contents($host['fs'].$path, 'somebody’s');

    [$exit, $output] = runMediaHost($host, 'apply');
    expect($exit)->toBe(1)
        ->and($output)->toContain($refusal)
        ->and(str_contains($path, 'available') ? readlink($host['fs'].$path) : file_get_contents($host['fs'].$path))
        ->toBe(str_contains($path, 'available') ? '/etc/hosts' : 'somebody’s');
})->with([
    [MEDIA_HOST_SITE, 'is not a regular file'],
    [MEDIA_HOST_LINK, 'is not a link'],
]);

it('puts back what was there when Nginx refuses the site, cannot be reloaded, or does not answer the name', function (string $toggle, string $refusal) {
    $host = mediaHost();
    touch($host['state'].'/'.$toggle);

    [$exit, $output] = runMediaHost($host, 'apply');
    expect($exit)->toBe(1)
        ->and($output)->toContain($refusal)
        ->and(file_exists($host['fs'].MEDIA_HOST_SITE))->toBeFalse()
        ->and(is_link($host['fs'].MEDIA_HOST_LINK))->toBeFalse();

    // And an installed site that is to be replaced comes back as it was.
    unlink($host['state'].'/'.$toggle);
    runMediaHost($host, 'apply');
    file_put_contents($host['fs'].MEDIA_HOST_SITE, str_replace('604800', '60', (string) file_get_contents($host['fs'].MEDIA_HOST_SITE)));
    $edited = file_get_contents($host['fs'].MEDIA_HOST_SITE);
    touch($host['state'].'/'.$toggle);

    [$exit] = runMediaHost($host, 'apply');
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
    $host = mediaHost();
    runMediaHost($host, 'apply');
    file_put_contents($host['fs'].MEDIA_HOST_SITE, "\n# edited on the host\n", FILE_APPEND);

    [$verifyExit, $verifyOutput] = runMediaHost($host, 'verify');
    [$checkExit, $checkOutput] = runMediaHost($host, 'check');
    expect($verifyExit)->toBe(1)->and($verifyOutput)->toContain('MEDIA-HOST not as --apply leaves it')
        ->and($checkExit)->toBe(0, $checkOutput)->and($checkOutput)->toContain('is different — --apply installs it');

    [$exit, $output] = runMediaHost($host, 'apply');
    expect($exit)->toBe(0, $output)
        ->and((string) file_get_contents($host['fs'].MEDIA_HOST_SITE))->not->toContain('edited on the host');
});

it('renews a certificate that has expired or names another host, and takes the site out when it cannot', function (string $name, string $days, string $problem) {
    $host = mediaHost();
    runMediaHost($host, 'apply');
    (new Process([$host['state'].'/make-certificate', $name, $days, MEDIA_HOST_NAME], env: $host['env']))->mustRun();

    [$verifyExit, $verifyOutput] = runMediaHost($host, 'verify');
    expect($verifyExit)->toBe(1)->and($verifyOutput)->toContain($problem);

    [$exit, $output] = runMediaHost($host, 'apply');
    expect($exit)->toBe(0, $output)->and($output)->toContain('MEDIA-HOST enabled');

    (new Process([$host['state'].'/make-certificate', $name, $days, MEDIA_HOST_NAME], env: $host['env']))->mustRun();
    unlink($host['state'].'/leads-here');

    [$exit, $output] = runMediaHost($host, 'apply');
    expect($exit)->toBe(0, $output)
        ->and($output)->toContain('MEDIA-HOST waiting')
        ->and(is_link($host['fs'].MEDIA_HOST_LINK))->toBeFalse();
})->with([
    'another host’s' => ['media.example.test', '90', 'does not name '.MEDIA_HOST_NAME],
    'expired' => [MEDIA_HOST_NAME, '0', 'has expired'],
]);

it('has nothing to do for a target without the name, and takes out the site of one that gave it up', function () {
    $registry = buildMutatedRegistry('del(.targets["staging-main"].media_hostname)');
    $host = mediaHost();
    runMediaHost($host, 'apply');
    $host['env']['RATEGURU_MEDIAHOST_SOURCE_REGISTRY'] = $registry;

    try {
        [$verifyExit, $verifyOutput] = runMediaHost($host, 'verify');
        expect($verifyExit)->toBe(1)->and($verifyOutput)->toContain('--apply removes it');

        [$exit, $output] = runMediaHost($host, 'apply');
        expect($exit)->toBe(0, $output)
            ->and($output)->toContain('MEDIA-HOST off — staging-main has no media_hostname')
            ->and(file_exists($host['fs'].MEDIA_HOST_SITE))->toBeFalse();

        [$verifyExit, $verifyOutput] = runMediaHost($host, 'verify');
        expect($verifyExit)->toBe(0, $verifyOutput)->and($verifyOutput)->toContain('MEDIA-HOST off');
    } finally {
        @unlink($registry);
    }
});

it('refuses a run that is not root’s, an unknown target and a missing argument', function () {
    $host = mediaHost();
    $script = base_path('infrastructure/scripts/install-media-host');

    expect(runMediaHost($host, 'apply', 'nobody')[0])->toBe(1)
        ->and(Process::fromShellCommandline($script.' --apply', env: $host['env'])->run())->toBe(1)
        ->and(Process::fromShellCommandline($script.' --target staging-main', env: $host['env'])->run())->toBe(1);

    $host['env']['RATEGURU_MEDIAHOST_EUID'] = '1000';
    [$exit, $output] = runMediaHost($host, 'verify');
    expect($exit)->toBe(1)->and($output)->toContain('must run as root');
});
