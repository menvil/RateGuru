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
                    stat -c %i "$FS/etc/nginx/conf.d/rateguru-quic.conf" >> "$STATE/inodes" 2>/dev/null
                    if [[ -f "$STATE/nginx-refuses" ]] && cmp -s "$STATE/nginx-refuses" "$FS/etc/nginx/conf.d/rateguru-quic.conf"; then
                        echo 'nginx: [emerg] duplicate listen options for 0.0.0.0:443' >&2
                        exit 1
                    fi
                    exit 0 ;;
                *) echo "nginx $*" >> "$LOG/commands.log"; exit 1 ;;
            esac
            SH,
        // A reload: the new workers hold a UDP 443 socket each, on both addresses, while the listener is there.
        'systemctl' => <<<'SH'
            #!/bin/bash
            case "$1" in
                is-active) [[ -f "$STATE/nginx-active" ]] ;;
                reload) echo "systemctl $*" >> "$LOG/commands.log"
                    [[ -f "$STATE/reload-fails" ]] && exit 1
                    [[ -f "$STATE/reload-ignored" ]] && exit 0
                    rm -f "$STATE/shared-socket"
                    if [[ -f "$FS/etc/nginx/conf.d/rateguru-quic.conf" ]]; then touch "$STATE/listening"; else rm -f "$STATE/listening"; fi ;;
                *) echo "systemctl $*" >> "$LOG/commands.log"; exit 1 ;;
            esac
            SH,
        // Nginx's three workers, as their titles name them.
        'pgrep' => <<<'SH'
            #!/bin/bash
            [[ "$*" == "-f ^nginx: worker process *\$" && -f "$STATE/nginx-active" ]] || exit 1
            printf '4101\n4102\n4103\n'
            SH,
        // The UDP sockets and who holds them. With reuseport, a socket each worker holds beside the master;
        // without it, one that every worker shares. Another program's socket on 443 is no worker's.
        'ss' => <<<'SH'
            #!/bin/bash
            [[ "$*" == '-H -l -u -n -p' ]] || exit 1
            echo 'UNCONN 0      0      127.0.0.53%lo:53        0.0.0.0:*    users:(("systemd-resolve",pid=500,fd=13))'
            for address in 0.0.0.0:443 '[::]:443'; do
                [[ -f "$STATE/other-program" ]] && echo "UNCONN 0      0      ${address}       *:*    users:((\"other\",pid=999,fd=3))"
                if [[ -f "$STATE/shared-socket" ]]; then
                    echo "UNCONN 0      0      ${address}       *:*    users:((\"nginx\",pid=4103,fd=7),(\"nginx\",pid=4102,fd=7),(\"nginx\",pid=4101,fd=7),(\"nginx\",pid=4100,fd=7))"
                elif [[ -f "$STATE/listening" ]]; then
                    for worker in 4101 4102 4103; do
                        echo "UNCONN 0      0      ${address}       *:*    users:((\"nginx\",pid=${worker},fd=7),(\"nginx\",pid=4100,fd=7))"
                    done
                fi
            done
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
        'RATEGURU_QUICLISTENER_PGREP_BIN' => $root.'/bin/pgrep',
        'RATEGURU_QUICLISTENER_FILE_OWNER' => (string) (posix_getpwuid(posix_getuid())['name'] ?? ''),
        'RATEGURU_QUICLISTENER_FILE_GROUP' => (string) (posix_getgrgid(posix_getgid())['name'] ?? ''),
        'RATEGURU_QUICLISTENER_LISTEN_WAIT' => '1',
    ]];
}

/**
 * install-quic-listener with MODE — its words, each given as --WORD: "apply no-reload".
 *
 * @return array{0: int, 1: string} the exit code and everything it printed
 */
function runQuicListener(array $host, string $mode, array $env = []): array
{
    $arguments = array_map(static fn (string $word): string => "--{$word}", explode(' ', $mode));
    $process = new Process([base_path('infrastructure/scripts/install-quic-listener'), ...$arguments], env: [...$host['env'], ...$env]);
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
    expect($exit)->toBe(0, $output)->and($output)->toContain('PASS     nginx:listening')
        ->toContain('Nginx holds a UDP socket on port 443 for each of its 3 worker(s), on 0.0.0.0:443 [::]:443');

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
    // The sites' QUIC listeners loaded, the listener not: one socket every worker shares, which only a count
    // of the workers' sockets tells from reuseport. Another program's socket on the port is no worker's.
    'one socket every worker shares' => [function (array $host): void {
        unlink($host['state'].'/listening');
        touch($host['state'].'/shared-socket');
        touch($host['state'].'/other-program');
    }, 'DRIFT    nginx:listening                          for its 3 worker(s) Nginx holds 1 UDP socket(s) on 0.0.0.0:443, not one each — reuseport has not taken effect', "systemctl reload nginx\n"],
]);

it('puts the owner and mode of a listener whose content is the render right in place, and reloads nothing', function () {
    $host = quicListenerHost();
    runQuicListener($host, 'apply');
    chmod($host['fs'].QUIC_LISTENER_FILE, 0o600);
    $inode = fileinode($host['fs'].QUIC_LISTENER_FILE);
    file_put_contents($host['log'].'/commands.log', '');

    [$exit, $output] = runQuicListener($host, 'verify');
    expect($exit)->toBe(1, $output)->and($output)->toContain('DRIFT    file:'.QUIC_LISTENER_FILE)->toContain(' 600, not ');

    [$exit, $output] = runQuicListener($host, 'apply');
    clearstatcache();
    expect($exit)->toBe(0, $output)
        ->and($output)->toContain('putting '.QUIC_LISTENER_FILE.'\'s owner and mode right')->not->toContain('writing')
        ->and(quicListenerLog($host))->toBe('')
        ->and(fileinode($host['fs'].QUIC_LISTENER_FILE))->toBe($inode)
        ->and(substr(sprintf('%o', fileperms($host['fs'].QUIC_LISTENER_FILE)), -3))->toBe('644')
        ->and(runQuicListener($host, 'verify')[0])->toBe(0);
});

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
        // Written and put back beside its place: nothing half-written is left there.
        ->and(glob($host['fs'].'/etc/nginx/conf.d/*') ?: [])->toBe([$host['fs'].QUIC_LISTENER_FILE]);
})->with([
    'nginx -t refuses it' => ['nginx-refuses', 'nginx -t refuses '.QUIC_LISTENER_FILE, "nginx -t\nnginx -t\n"],
    'the reload fails' => ['reload-fails', 'systemctl reload nginx failed', "nginx -t\nsystemctl reload nginx\nnginx -t\n"],
    'Nginx never takes it' => ['reload-ignored', 'after the reload for its 3 worker(s) Nginx holds 0 UDP socket(s) on 0.0.0.0:443, not one each', "nginx -t\nsystemctl reload nginx\nnginx -t\nsystemctl reload nginx\n"],
]);

it('puts the file it replaced back by a rename, never by writing over it', function () {
    $host = quicListenerHost();
    runQuicListener($host, 'apply');
    $earlier = publicHttpQuicListener()."# an earlier render\n";
    file_put_contents($host['fs'].QUIC_LISTENER_FILE, $earlier);
    file_put_contents($host['state'].'/nginx-refuses', publicHttpQuicListener());
    @unlink($host['state'].'/inodes');

    [$exit, $output] = runQuicListener($host, 'apply');
    clearstatcache();

    // nginx -t saw the render this run wrote; the file it replaced came back as another file moved over it,
    // so a reader never meets one half written back.
    $seen = array_values(array_filter(explode("\n", (string) file_get_contents($host['state'].'/inodes'))));
    expect($exit)->toBe(1, $output)
        ->and(file_get_contents($host['fs'].QUIC_LISTENER_FILE))->toBe($earlier)
        ->and($seen)->toHaveCount(2)
        ->and((int) $seen[0])->not->toBe(fileinode($host['fs'].QUIC_LISTENER_FILE))
        ->and((int) $seen[1])->toBe(fileinode($host['fs'].QUIC_LISTENER_FILE))
        ->and(glob($host['fs'].'/etc/nginx/conf.d/*rateguru-restore*') ?: [])->toBe([]);
});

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
    }, '/etc/nginx/sites-enabled/n8n: listen 443 quic reuseport — only the host\'s one QUIC listener gives UDP *:443 and [::]:443 the socket\'s options'],
    'another site the default for QUIC on [::]:443' => [function (array $host): void {
        quicListenerSite($host, 'n8n', "server {\n    listen [::]:443 quic default_server;\n    server_name n8n.example;\n}\n");
    }, '/etc/nginx/sites-enabled/n8n: listen [::]:443 quic default_server'],
    'another site giving the socket a buffer of its own' => [function (array $host): void {
        quicListenerSite($host, 'n8n', "server {\n    listen 443 quic rcvbuf=1m;\n    server_name n8n.example;\n}\n");
    }, '/etc/nginx/sites-enabled/n8n: listen 443 quic rcvbuf=1m'],
    'another file of conf.d binding 0.0.0.0:443 by name' => [function (array $host): void {
        file_put_contents($host['fs'].'/etc/nginx/conf.d/other.conf', "server {\n    listen 0.0.0.0:443 quic bind;\n}\n");
    }, '/etc/nginx/conf.d/other.conf: listen 0.0.0.0:443 quic bind'],
    'another site giving *:443 a backlog' => [function (array $host): void {
        quicListenerSite($host, 'n8n', "server { listen *:443 quic backlog=1024; }\n");
    }, '/etc/nginx/sites-enabled/n8n: listen *:443 quic backlog=1024'],
    // A directive is every token up to its ;, however many lines it takes.
    'another site giving reuseport on a line of its own' => [function (array $host): void {
        quicListenerSite($host, 'n8n', "server {\n    listen 443\n        quic reuseport;\n    server_name n8n.example;\n}\n");
    }, '/etc/nginx/sites-enabled/n8n: listen 443 quic reuseport'],
    'another site whose listen spans three lines' => [function (array $host): void {
        quicListenerSite($host, 'n8n', "server {\n    listen\n        [::]:443\n        quic rcvbuf=1m;\n}\n");
    }, '/etc/nginx/sites-enabled/n8n: listen [::]:443 quic rcvbuf=1m'],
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
    // Another port is another socket, with options of its own; so is one address of its own on 443, and a
    // TCP listener's options are TCP's.
    quicListenerSite($host, 'other', "server {\n    listen 8443 quic reuseport;\n    listen 127.0.0.1:443 quic reuseport;\n    listen [::1]:443 quic rcvbuf=1m;\n}\n");
    quicListenerSite($host, 'tcp', "server {\n    listen 443 ssl backlog=1024;\n}\n");

    [$exit, $output] = runQuicListener($host, 'apply');
    expect($exit)->toBe(0, $output)->and(runQuicListener($host, 'verify')[0])->toBe(0);
});

it('writes and tests the listener without reloading Nginx for a caller that reloads it once, with its sites', function () {
    $host = quicListenerHost();

    [$exit, $output] = runQuicListener($host, 'apply no-reload');
    expect($exit)->toBe(0, $output)
        ->and($output)->toContain('Nginx is not reloaded here (--no-reload)')
        ->toContain('PENDING  nginx:listening')
        ->and(quicListenerLog($host))->toBe("nginx -t\n")
        ->and(file_get_contents($host['fs'].QUIC_LISTENER_FILE))->toBe(publicHttpQuicListener());

    // Until the caller's reload, its --verify says Nginx has not taken it; after it, it passes.
    expect(runQuicListener($host, 'verify')[0])->toBe(1);
    touch($host['state'].'/listening');
    expect(runQuicListener($host, 'verify')[0])->toBe(0);

    // Refused beside nginx -t all the same, and put back.
    unlink($host['fs'].QUIC_LISTENER_FILE);
    file_put_contents($host['state'].'/nginx-refuses', publicHttpQuicListener());
    [$exit, $output] = runQuicListener($host, 'apply no-reload');
    expect($exit)->toBe(1, $output)->and(file_exists($host['fs'].QUIC_LISTENER_FILE))->toBeFalse();

    [$exit, $output] = runQuicListener($host, 'verify no-reload');
    expect($exit)->toBe(1, $output)->and($output)->toContain('--no-reload belongs to --apply alone');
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
        $reuseport = [];
        foreach ($renders as $name => $render) {
            preg_match_all('/^\s*listen '.preg_quote($address, '/').' quic\b([^;]*);/m', executableSourceLines($render), $listeners);
            expect($listeners[0])->toHaveCount(1, "{$name} listens for QUIC on {$address} once");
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

it('names the listener, the Alt-Svc and the options of the socket alike in every script that is installed on its own', function () {
    // Each script runs from the bundle by itself and keeps its own copy; held equal here.
    $value = static function (string $script, string $name): string {
        expect(preg_match('/^'.$name.'=(["\'])(.*)\1$/m', File::get(infraScript($script)), $found))->toBe(1, "{$script} sets {$name}");

        return $found[2];
    };

    expect($value('prepare-public-https', 'QUIC_LISTENER_FILE'))->toBe(QUIC_LISTENER_FILE)
        ->and($value('install-file-host', 'QUIC_LISTENER_FILE'))->toBe(QUIC_LISTENER_FILE)
        ->and($value('install-quic-listener', 'LISTENER_FILE'))->toBe(QUIC_LISTENER_FILE)
        ->and(stagingVhost())->toContain('one QUIC listener\'s ('.QUIC_LISTENER_FILE.')');

    $altSvc = "'".$value('prepare-public-https', 'ALT_SVC')."'";
    expect("add_header Alt-Svc {$altSvc} always;")->toBe(NGINX_ALT_SVC)
        ->and("'".$value('install-file-host', 'ALT_SVC')."'")->toBe($altSvc)
        ->and(stagingVhost())->toContain('    '.NGINX_ALT_SVC."\n");

    // How a directive is read, and which of its parameters are the socket's: one library, which both the
    // listener's --check and prepare-public-http's analysis of the loaded configuration source, and neither
    // reads Nginx's configuration any other way.
    $library = File::get(infraScript('nginx-config-analysis'));
    expect(substr_count($library, 'def tokens:'))->toBe(1)
        ->and(substr_count($library, 'def socket_option:'))->toBe(1)
        ->and(substr_count($library, 'def quic_listeners:'))->toBe(1);
    foreach (['install-quic-listener', 'prepare-public-http'] as $script) {
        $code = executableSourceLines(File::get(infraScript($script)));
        expect($code)->toContain('source "${SCRIPT_DIR}/nginx-config-analysis"')
            ->not->toContain('def tokens:')
            ->not->toContain('def socket_option:')
            ->not->toContain('def quic_listeners:')
            ->toContain('${NGINX_CONFIG_DEFS}');
    }
});

it('reads a listener of another site as Nginx does, however its directive is laid out', function () {
    // The same directives, as the listener's --check reads them from the files and as prepare-public-http's
    // analysis reads the loaded configuration: the same socket, the same options of it.
    $site = implode("\n", [
        'server {',
        '    listen 443',
        '        quic reuseport;',
        '    listen [::]:443 quic',
        '        rcvbuf=1m; listen 127.0.0.1:443 quic reuseport;',
        '    # listen 443 quic sndbuf=1m;',
        '    listen "443" quic \'bind\';',
        '}',
    ])."\n";
    $host = quicListenerHost();
    quicListenerSite($host, 'n8n', $site);

    [$exit, $output] = runQuicListener($host, 'check');
    preg_match_all('/^  FAIL     nginx:quic +(\S+: listen [^—]+?) —/m', $output, $refused);
    expect($exit)->toBe(1, $output)->and($refused[1])->toBe([
        '/etc/nginx/sites-enabled/n8n: listen 443 quic reuseport',
        '/etc/nginx/sites-enabled/n8n: listen [::]:443 quic rcvbuf=1m',
        '/etc/nginx/sites-enabled/n8n: listen 443 quic bind',
    ]);

    $analysis = json_decode(publicHttpBash(<<<'BASH'
        set -Eeuo pipefail
        source infrastructure/scripts/prepare-public-http
        printf '# configuration file /etc/nginx/sites-enabled/n8n:\n%s' "${SITE}" \
            | jq -Rs -c --arg own none --argjson names '[]' --argjson mx '[]' --argjson sockets '["*:443"]' "${NGINX_ANALYSIS}"
        BASH, ['SITE' => $site]), true);
    expect($analysis['quic_options'])->toBe([
        ['socket' => '*:443', 'file' => '/etc/nginx/sites-enabled/n8n', 'options' => ['reuseport']],
        ['socket' => '[::]:443', 'file' => '/etc/nginx/sites-enabled/n8n', 'options' => ['rcvbuf=1m']],
        ['socket' => '127.0.0.1:443', 'file' => '/etc/nginx/sites-enabled/n8n', 'options' => ['reuseport']],
        ['socket' => '*:443', 'file' => '/etc/nginx/sites-enabled/n8n', 'options' => ['bind']],
    ]);
});
