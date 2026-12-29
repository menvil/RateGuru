<?php

use Illuminate\Support\Facades\File;
use Symfony\Component\Process\Process;

/**
 * install-quic-listener: the host's one QUIC listener — the server that gives
 * UDP port 443 its socket options (reuseport) for every site of the host that
 * speaks HTTP/3, each of which says a plain `listen 443 quic;`.
 *
 * Every test runs the REAL installer against a simulated host, whose sites are
 * files in its conf.d and sites-enabled. Nginx, systemctl and ss are
 * stand-ins: nginx -t refuses the listener a test tells it to; a reload makes
 * the stand-in Nginx hold UDP port 443 on both addresses while the listener is
 * in place, and ss lists the sockets it holds.
 */
const QUIC_LISTENER_FILE = '/etc/nginx/conf.d/rateguru-quic.conf';

/**
 * A host Nginx runs on, without the listener and holding no UDP socket on 443.
 *
 * @return array{fs: string, state: string, log: string, env: array<string, string>}
 */
function quicListenerHost(): array
{
    $root = makeScratchDir('quic-listener', ['', '/fs/etc/nginx/conf.d', '/fs/etc/nginx/sites-enabled', '/bin', '/state', '/log']);
    file_put_contents($root.'/fs/etc/nginx/nginx.conf', "user www-data;\nevents {\n}\nhttp {\n    include /etc/nginx/conf.d/*.conf;\n    include /etc/nginx/sites-enabled/*;\n}\n");
    touch($root.'/state/nginx-active');

    $stubs = [
        'nginx' => <<<'SH'
            #!/bin/bash
            case "$1" in
                -V) if [[ -f "$STATE/no-http3" ]]; then echo 'configure arguments: --with-http_ssl_module --with-http_v2_module' >&2
                    else echo 'configure arguments: --with-http_ssl_module --with-http_v2_module --with-http_v3_module' >&2; fi ;;
                # It refuses the listener the toggle holds, and nothing else.
                -t) echo "nginx -t" >> "$LOG/commands.log"
                    if [[ -f "$STATE/nginx-refuses" ]] && cmp -s "$STATE/nginx-refuses" "$FS/etc/nginx/conf.d/rateguru-quic.conf"; then
                        echo 'nginx: [emerg] duplicate listen options for 0.0.0.0:443' >&2
                        exit 1
                    fi
                    exit 0 ;;
                *) echo "nginx $*" >> "$LOG/commands.log"; exit 1 ;;
            esac
            SH,
        // A reload: the new workers hold UDP 443 on both addresses while the listener is there.
        'systemctl' => <<<'SH'
            #!/bin/bash
            case "$1" in
                is-active) [[ -f "$STATE/nginx-active" ]] ;;
                reload) echo "systemctl $*" >> "$LOG/commands.log"
                    [[ -f "$STATE/reload-fails" ]] && exit 1
                    [[ -f "$STATE/reload-ignored" ]] && exit 0
                    if [[ -f "$FS/etc/nginx/conf.d/rateguru-quic.conf" ]]; then touch "$STATE/listening"; else rm -f "$STATE/listening"; fi ;;
                *) echo "systemctl $*" >> "$LOG/commands.log"; exit 1 ;;
            esac
            SH,
        'ss' => <<<'SH'
            #!/bin/bash
            [[ "$*" == '-H -l -u -n' ]] || exit 1
            echo 'UNCONN 0      0      127.0.0.53%lo:53        0.0.0.0:*'
            if [[ -f "$STATE/listening" ]]; then
                echo 'UNCONN 0      0            0.0.0.0:443       0.0.0.0:*'
                echo 'UNCONN 0      0               [::]:443          [::]:*'
            fi
            SH,
    ];

    foreach ($stubs as $name => $body) {
        file_put_contents($root.'/bin/'.$name, preg_replace('/^ {12}/m', '', $body)."\n");
        chmod($root.'/bin/'.$name, 0o755);
    }

    return ['fs' => $root.'/fs', 'state' => $root.'/state', 'log' => $root.'/log', 'env' => [
        'PATH' => (string) getenv('PATH'),
        'FS' => $root.'/fs',
        'STATE' => $root.'/state',
        'LOG' => $root.'/log',
        'RATEGURU_ALLOW_TEST_OVERRIDES' => 'true',
        'RATEGURU_QUICLISTENER_EUID' => '0',
        'RATEGURU_QUICLISTENER_FS_ROOT' => $root.'/fs',
        'RATEGURU_QUICLISTENER_NGINX_BIN' => $root.'/bin/nginx',
        'RATEGURU_QUICLISTENER_SYSTEMCTL_BIN' => $root.'/bin/systemctl',
        'RATEGURU_QUICLISTENER_SS_BIN' => $root.'/bin/ss',
        'RATEGURU_QUICLISTENER_FILE_OWNER' => (string) (posix_getpwuid(posix_getuid())['name'] ?? ''),
        'RATEGURU_QUICLISTENER_FILE_GROUP' => (string) (posix_getgrgid(posix_getgid())['name'] ?? ''),
        'RATEGURU_QUICLISTENER_LISTEN_WAIT' => '1',
    ]];
}

/** @return array{0: int, 1: string} the exit code and everything it printed */
function runQuicListener(array $host, string $mode, array $env = []): array
{
    $process = new Process([base_path('infrastructure/scripts/install-quic-listener'), "--{$mode}"], env: [...$host['env'], ...$env]);
    $process->run();

    return [$process->getExitCode(), $process->getOutput().$process->getErrorOutput()];
}

function quicListenerLog(array $host): string
{
    return is_file($host['log'].'/commands.log') ? (string) file_get_contents($host['log'].'/commands.log') : '';
}

/** A site of the host's, by its name in sites-enabled. */
function quicListenerSite(array $host, string $name, string $content): void
{
    file_put_contents($host['fs'].'/etc/nginx/sites-enabled/'.$name, $content);
}

it('installs the host\'s one QUIC listener, reloads Nginx onto it, and changes nothing the second time', function () {
    $host = quicListenerHost();

    [$exit, $output] = runQuicListener($host, 'check');
    expect($exit)->toBe(0, $output)->and($output)->toContain('MISSING  file:'.QUIC_LISTENER_FILE);

    [$exit, $output] = runQuicListener($host, 'apply');
    expect($exit)->toBe(0, $output)
        ->and($output)->toContain('apply complete')
        ->and(quicListenerLog($host))->toBe("nginx -t\nsystemctl reload nginx\n")
        ->and(file_get_contents($host['fs'].QUIC_LISTENER_FILE))->toBe(publicHttpQuicListener())
        ->and(substr(sprintf('%o', fileperms($host['fs'].QUIC_LISTENER_FILE)), -3))->toBe('644');

    // One server, the default for QUIC on both addresses, giving the socket reuseport, and answering no name:
    // a handshake for a name no site serves over HTTP/3 is refused, so it needs no certificate.
    $code = executableSourceLines(publicHttpQuicListener());
    expect($code)->toBe(implode("\n", [
        'server {',
        '    listen 443 quic reuseport default_server;',
        '    listen [::]:443 quic reuseport default_server;',
        '    ssl_reject_handshake on;',
        '}',
    ]));

    [$exit, $output] = runQuicListener($host, 'verify');
    expect($exit)->toBe(0, $output)->and($output)->toContain('PASS     nginx:listening')->toContain('Nginx holds UDP 0.0.0.0:443 [::]:443');

    file_put_contents($host['log'].'/commands.log', '');
    [$exit, $output] = runQuicListener($host, 'apply');
    expect($exit)->toBe(0, $output)->and($output)->not->toContain('writing')->not->toContain('reloading')
        ->and(quicListenerLog($host))->toBe('');
});

it('writes an edited listener again, and reloads Nginx onto one it has not taken', function (callable $arrange, string $drift, string $commands) {
    $host = quicListenerHost();
    runQuicListener($host, 'apply');
    $arrange($host);
    file_put_contents($host['log'].'/commands.log', '');

    [$exit, $output] = runQuicListener($host, 'verify');
    expect($exit)->toBe(1, $output)->and($output)->toContain($drift);

    [$exit, $output] = runQuicListener($host, 'apply');
    expect($exit)->toBe(0, $output)
        ->and(quicListenerLog($host))->toBe($commands)
        ->and(file_get_contents($host['fs'].QUIC_LISTENER_FILE))->toBe(publicHttpQuicListener())
        ->and(runQuicListener($host, 'verify')[0])->toBe(0);
})->with([
    'an edited file' => [function (array $host): void {
        file_put_contents($host['fs'].QUIC_LISTENER_FILE, str_replace('ssl_reject_handshake on;', 'ssl_reject_handshake off;', publicHttpQuicListener()));
    }, 'DRIFT    file:'.QUIC_LISTENER_FILE, "nginx -t\nsystemctl reload nginx\n"],
    'a reload a run cut short never made' => [function (array $host): void {
        unlink($host['state'].'/listening');
    }, 'DRIFT    nginx:listening', "systemctl reload nginx\n"],
]);

it('puts back what was there when Nginx refuses the listener, cannot be reloaded, or never takes it', function (string $toggle, string $refusal, string $commands) {
    $host = quicListenerHost();
    runQuicListener($host, 'apply');
    // The file as an earlier bundle wrote it, which this run replaces, and an Nginx that never took it.
    $earlier = publicHttpQuicListener()."# an earlier render\n";
    file_put_contents($host['fs'].QUIC_LISTENER_FILE, $earlier);
    unlink($host['state'].'/listening');
    file_put_contents($host['log'].'/commands.log', '');
    // What a refusing nginx -t refuses: the listener this run writes.
    file_put_contents($host['state'].'/'.$toggle, publicHttpQuicListener());

    [$exit, $output] = runQuicListener($host, 'apply');
    expect($exit)->toBe(1, $output)
        ->and($output)->toContain($refusal)->toContain('what it replaced was put back')
        ->and(file_get_contents($host['fs'].QUIC_LISTENER_FILE))->toBe($earlier)
        ->and(quicListenerLog($host))->toBe($commands)
        ->and(glob($host['fs'].'/etc/nginx/conf.d/.*incoming*') ?: [])->toBe([]);
})->with([
    'nginx -t refuses it' => ['nginx-refuses', 'nginx -t refuses '.QUIC_LISTENER_FILE, "nginx -t\nnginx -t\n"],
    'the reload fails' => ['reload-fails', 'systemctl reload nginx failed', "nginx -t\nsystemctl reload nginx\nnginx -t\n"],
    'Nginx never takes it' => ['reload-ignored', 'after the reload Nginx holds no UDP socket on port 443 of each address', "nginx -t\nsystemctl reload nginx\nnginx -t\nsystemctl reload nginx\n"],
]);

it('takes a listener it writes on a host with none back out when Nginx refuses it', function () {
    $host = quicListenerHost();
    file_put_contents($host['state'].'/nginx-refuses', publicHttpQuicListener());

    [$exit, $output] = runQuicListener($host, 'apply');
    expect($exit)->toBe(1, $output)->and($output)->toContain('what it replaced was put back')
        ->and(file_exists($host['fs'].QUIC_LISTENER_FILE))->toBeFalse();
});

it('refuses before anything changes what it could never install beside', function (callable $arrange, string $refusal) {
    $host = quicListenerHost();
    $arrange($host);
    $before = is_file($host['fs'].QUIC_LISTENER_FILE) ? file_get_contents($host['fs'].QUIC_LISTENER_FILE) : null;

    [$exit, $output] = runQuicListener($host, 'check');
    expect($exit)->toBe(1, $output)->and($output)->toContain('FAIL')->toContain($refusal);

    [$exit, $output] = runQuicListener($host, 'apply');
    expect($exit)->toBe(1, $output)
        ->and($output)->toContain($refusal)->toContain('nothing was changed')
        ->and(quicListenerLog($host))->toBe('')
        ->and(is_file($host['fs'].QUIC_LISTENER_FILE) ? file_get_contents($host['fs'].QUIC_LISTENER_FILE) : null)->toBe($before);
})->with([
    // Nginx gives a socket's options from one server only, and refuses every site over a second.
    'another site giving UDP 443 reuseport' => [function (array $host): void {
        quicListenerSite($host, 'n8n', "server {\n    listen 443 ssl;\n    listen 443 quic reuseport; # its own\n    server_name n8n.example;\n}\n");
    }, '/etc/nginx/sites-enabled/n8n: listen 443 quic reuseport — only the host\'s one QUIC listener gives UDP port 443 reuseport or default_server'],
    'another site the default for QUIC on [::]:443' => [function (array $host): void {
        quicListenerSite($host, 'n8n', "server {\n    listen [::]:443 quic default_server;\n    server_name n8n.example;\n}\n");
    }, '/etc/nginx/sites-enabled/n8n: listen [::]:443 quic default_server'],
    'an Nginx built without HTTP/3' => [function (array $host): void {
        touch($host['state'].'/no-http3');
    }, 'the host\'s Nginx is built without HTTP/3 (--with-http_v3_module)'],
    'a file of that name RateGuru did not write' => [function (array $host): void {
        file_put_contents($host['fs'].QUIC_LISTENER_FILE, "server {\n    listen 443 quic reuseport;\n}\n");
    }, 'not written by RateGuru'],
]);

it('lets any other site of the host say a plain listen 443 quic of its own, before it and after it', function () {
    $host = quicListenerHost();
    quicListenerSite($host, 'n8n', "server {\n    listen 443 ssl;\n    listen [::]:443 ssl;\n    listen 443 quic;\n    listen [::]:443 quic;\n    server_name n8n.example;\n    # listen 443 quic reuseport; once, and no more\n}\n");
    // Another port is another socket, with options of its own.
    quicListenerSite($host, 'other', "server {\n    listen 8443 quic reuseport;\n}\n");

    [$exit, $output] = runQuicListener($host, 'apply');
    expect($exit)->toBe(0, $output)->and(runQuicListener($host, 'verify')[0])->toBe(0);
});

it('leaves an Nginx that is not running to open the listener when it starts', function () {
    $host = quicListenerHost();
    unlink($host['state'].'/nginx-active');

    [$exit, $output] = runQuicListener($host, 'apply');
    expect($exit)->toBe(0, $output)
        ->and($output)->toContain('Nginx is not running: it opens the listener when it starts')
        ->and(quicListenerLog($host))->toBe("nginx -t\n")
        ->and(runQuicListener($host, 'verify')[0])->toBe(0);
});

it('runs as root only', function () {
    $host = quicListenerHost();

    [$exit, $output] = runQuicListener($host, 'verify', ['RATEGURU_QUICLISTENER_EUID' => '1000']);
    expect($exit)->toBe(1, $output)->and($output)->toContain('--verify must run as root');
});

it('leaves reuseport for QUIC to the listener alone, in every site this repository renders', function () {
    $fileHost = static fn (string $which, string $served): string => publicHttpBash(<<<BASH
        set -Eeuo pipefail
        source infrastructure/scripts/install-file-host
        TARGET_ID=staging-main HOST={$which} NAME={$which}.rateguru.staging.myprojects.pp.ua SITE=rateguru-staging-{$which}
        SERVED={$served} APP_ROOT=/home/www/rateguru/staging ENVIRONMENT_CLASS=staging SITE_ORIGINS=https://rateguru.staging.myprojects.pp.ua
        render_site
        BASH);

    $renders = [
        'the host\'s one QUIC listener' => publicHttpQuicListener(),
        'the live public site' => publicHttpsRender('public-active'),
        'staging' => stagingVhost(),
        'the media host' => $fileHost('media', '/media/'),
        'the static host' => $fileHost('static', '/build/assets/'),
    ];

    // Each address of UDP 443: one listener in every render, and reuseport in one only.
    foreach (['443', '[::]:443'] as $address) {
        $quic = $reuseport = [];
        foreach ($renders as $name => $render) {
            preg_match_all('/^\s*listen '.preg_quote($address, '/').' quic\b([^;]*);/m', executableSourceLines($render), $listeners);
            expect($listeners[0])->toHaveCount(1, "{$name} listens for QUIC on {$address} once");
            $quic[] = $name;
            if (str_contains($listeners[1][0], 'reuseport')) {
                $reuseport[] = $name;
            }
        }
        expect($reuseport)->toBe(['the host\'s one QUIC listener'], "reuseport on {$address}");
    }

    // And no committed site gives it either: a second one makes nginx -t refuse every site of the host.
    foreach (glob(base_path('infrastructure/config/nginx/*')) ?: [] as $path) {
        expect(executableSourceLines(File::get($path)))->not->toMatch('/^\s*listen [^;]*\bquic\b[^;]*\b(reuseport|default_server)\b/m');
    }
});
