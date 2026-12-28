<?php

use Symfony\Component\Process\Process;

/**
 * The host's Nginx from nginx.org: the release a preparation resolves
 * (nginx-org-release), the installer that switches a host to it and holds it
 * there (install-host-nginx), and what builds and checks around them.
 *
 * The installer runs for real against a simulated host: apt, dpkg-query,
 * nginx, systemctl, ufw and curl are stand-ins that read and write a state
 * directory, and every file it writes lands under a scratch root. That the
 * real switch keeps every site answering, and rolls back to Ubuntu's 1.18.0
 * when the new nginx refuses a site, is what the rehearsal in
 * infrastructure/runbooks/host-nginx.md showed in an Ubuntu 22.04 container.
 */
const HOST_NGINX_MINIMUM = '1.30.9';

function hostNginxRelease(): string
{
    return base_path('infrastructure/scripts/nginx-org-release');
}

function hostNginxInstaller(): string
{
    return base_path('infrastructure/scripts/install-host-nginx');
}

/** The resolver's choice from an index given on stdin. */
function hostNginxPick(string $index, string $minimum = HOST_NGINX_MINIMUM): array
{
    $process = new Process([hostNginxRelease(), '--pick', '--minimum', $minimum], null, ['PATH' => getenv('PATH')]);
    $process->setInput($index);
    $process->run();

    return ['exit' => $process->getExitCode(), 'out' => trim($process->getOutput()), 'err' => $process->getErrorOutput()];
}

/** An apt Packages index naming each package and version given. */
function hostNginxIndex(array $entries): string
{
    return implode('', array_map(fn (array $entry): string => "Package: {$entry[0]}\nVersion: {$entry[1]}\nArchitecture: amd64\n\n", $entries));
}

it('keeps the branch, its minimum and the repository in one configuration, and a signing key that holds exactly the pinned keys', function () {
    $config = json_decode((string) file_get_contents(base_path('infrastructure/config/host-nginx.json')), true);

    expect($config['schema_version'])->toBe(1)
        ->and($config['branch'])->toBe('stable')
        ->and($config['minimum_version'])->toBe(HOST_NGINX_MINIMUM)
        // The stable branch is /packages/ubuntu; mainline is /packages/mainline/ubuntu.
        ->and($config['repository']['uri'])->toBe('https://nginx.org/packages/ubuntu')
        ->and($config['repository']['suite'])->toBe('jammy')
        ->and($config['repository']['architecture'])->toBe('amd64')
        ->and($config['repository']['key_fingerprints'])->toBe([
            '573BFD6B3D8FBC641079A6ABABF5BD827BD9BF62',
            '8540A6F18833A80E9C1653A42FD21310B49F6B46',
            '9E9BE90EACBCDE69FE9B204CBCDCD8A38D88A2B3',
        ]);

    // No release is pinned anywhere in the repository: the preparation resolves it.
    expect(json_decode((string) file_get_contents(base_path('infrastructure/config/nginx-brotli.json')), true))->not->toHaveKey('nginx')
        ->and((string) file_get_contents(base_path('infrastructure/config/host-nginx.json')))->not->toContain('~jammy');

    $home = sys_get_temp_dir().'/host-nginx-gpg-'.bin2hex(random_bytes(4));
    mkdir($home, 0o700);
    try {
        $process = new Process(['gpg', '--batch', '--quiet', '--with-colons', '--show-keys', base_path($config['repository']['key_file'])], null, ['GNUPGHOME' => $home, 'PATH' => getenv('PATH')]);
        $process->run();
        preg_match_all('/^pub:.*\nfpr:+([0-9A-F]{40}):/m', $process->getOutput(), $primary);
        $fingerprints = $primary[1];
        sort($fingerprints);

        expect($process->getExitCode())->toBe(0, $process->getErrorOutput())
            ->and($fingerprints)->toBe($config['repository']['key_fingerprints']);
    } finally {
        exec('rm -rf '.escapeshellarg($home));
    }
});

it('picks the newest nginx at or above the minimum, release by release and then by packaging revision', function () {
    $pick = hostNginxPick(hostNginxIndex([
        ['nginx', '1.28.3-1~jammy'],
        ['nginx', '1.30.9-1~jammy'],
        // 1.30.10 is above 1.30.9 number by number, not as text.
        ['nginx', '1.30.10-1~jammy'],
        ['nginx', '1.30.10-2~jammy'],
        // Another package of the repository is never the answer.
        ['nginx-module-njs', '1.31.0-1~jammy'],
    ]));

    expect($pick['exit'])->toBe(0, $pick['err'])
        ->and($pick['out'])->toBe('1.30.10-2~jammy');
});

it('takes the minimum itself when nothing newer is offered', function () {
    expect(hostNginxPick(hostNginxIndex([['nginx', '1.28.3-1~jammy'], ['nginx', '1.30.9-1~jammy']]))['out'])->toBe('1.30.9-1~jammy');
});

it('refuses when the branch offers nothing at or above the minimum, or the minimum is no version', function (string $index, string $minimum, string $finding) {
    $pick = hostNginxPick($index, $minimum);

    expect($pick['exit'])->not->toBe(0)
        ->and($pick['out'])->toBe('')
        ->and($pick['err'])->toContain($finding);
})->with([
    'only older releases' => [hostNginxIndex([['nginx', '1.28.3-1~jammy'], ['nginx', '1.30.8-1~jammy']]), HOST_NGINX_MINIMUM, 'nothing at or above nginx 1.30.9 is offered'],
    'no nginx at all' => [hostNginxIndex([['nginx-module-njs', '1.31.0-1~jammy']]), HOST_NGINX_MINIMUM, 'nothing at or above nginx 1.30.9 is offered'],
    'an empty index' => ['', HOST_NGINX_MINIMUM, 'nothing at or above nginx 1.30.9 is offered'],
    'a minimum that is no version' => [hostNginxIndex([['nginx', '1.30.9-1~jammy']]), 'latest', 'not a version: latest'],
]);

/**
 * A simulated host for install-host-nginx: the Debian layout of /etc/nginx
 * under a scratch root, and stand-ins answering from a state directory.
 *
 * @param  array{installed?: string, offered?: list<string>, release?: string|false, ufw?: bool}  $options
 */
function hostNginxHost(array $options = []): array
{
    $root = makeScratchDir('host-nginx', [
        '', '/fs/etc/nginx/sites-available', '/fs/etc/nginx/sites-enabled', '/fs/etc/nginx/modules-available',
        '/fs/etc/nginx/modules-enabled', '/fs/etc/nginx/conf.d', '/fs/etc/nginx/snippets', '/fs/etc/logrotate.d',
        '/fs/etc/apt/keyrings', '/fs/etc/apt/sources.list.d', '/fs/etc/apt/preferences.d', '/fs/run', '/fs/usr/sbin',
        '/bin', '/state', '/log', '/bundle',
    ]);
    $layout = base_path('infrastructure/config/nginx-org/host-layout');
    copy($layout.'/nginx.conf', $root.'/fs/etc/nginx/nginx.conf');
    copy($layout.'/fastcgi.conf', $root.'/fs/etc/nginx/fastcgi.conf');
    copy($layout.'/fastcgi-php.conf', $root.'/fs/etc/nginx/snippets/fastcgi-php.conf');
    file_put_contents($root.'/fs/etc/nginx/sites-available/site', "server { listen 80; server_name site.test; }\n");
    symlink('/etc/nginx/sites-available/site', $root.'/fs/etc/nginx/sites-enabled/site');
    file_put_contents($root.'/fs/etc/logrotate.d/nginx', "/var/log/nginx/*.log { postrotate invoke-rc.d nginx rotate; endscript }\n");
    // Ubuntu's stream module, loaded through its link as the host has it.
    mkdir($root.'/fs/usr/share/nginx/modules-available', 0o755, true);
    touch($root.'/fs/usr/share/nginx/modules-available/mod-stream.conf');
    symlink('/usr/share/nginx/modules-available/mod-stream.conf', $root.'/fs/etc/nginx/modules-enabled/50-mod-stream.conf');

    $installed = $options['installed'] ?? '1.18.0-6ubuntu14.25';
    $dpkg = str_contains($installed, 'ubuntu')
        ? "nginx {$installed}\nnginx-common {$installed}\nnginx-core {$installed}\nlibnginx-mod-stream {$installed}\n"
        : "nginx {$installed}\n";
    file_put_contents($root.'/state/dpkg', $dpkg);
    file_put_contents($root.'/state/offered', implode("\n", $options['offered'] ?? ['1.28.3-1~jammy', '1.30.9-1~jammy'])."\n");
    touch($root.'/state/active');
    file_put_contents($root.'/fs/run/nginx.pid', "4242\n");
    if ($options['ufw'] ?? true) {
        touch($root.'/state/ufw-active');
        file_put_contents($root.'/state/ufw-rules', "Nginx Full\n");
    }

    $release = $options['release'] ?? '1.30.9-1~jammy';
    if ($release !== false) {
        preg_match('/^([0-9.]+)-/', $release, $upstream);
        file_put_contents($root.'/bundle/release.json', json_encode([
            'schema_version' => 1, 'branch' => 'stable', 'minimum_version' => HOST_NGINX_MINIMUM, 'suite' => 'jammy',
            'architecture' => 'amd64', 'package_version' => $release, 'upstream_version' => $upstream[1], 'index_date' => 'Thu, 10 Dec 2026 20:56:27 UTC',
        ]));
    }

    $stubs = [
        // Installed packages, as "name version" lines of the state.
        'dpkg-query' => <<<'SH'
            #!/bin/bash
            format=""; patterns=()
            while [[ $# -gt 0 ]]; do case "$1" in -W) shift ;; -f=*) format="${1#-f=}"; shift ;; --) shift; patterns+=("$@"); break ;; *) patterns+=("$1"); shift ;; esac; done
            found=1
            while read -r name version; do
                for pattern in "${patterns[@]}"; do
                    [[ "${name}" == ${pattern} ]] || continue
                    found=0
                    if [[ "${format}" == *Package* ]]; then printf 'ii |%s|%s\n' "${name}" "${version}"; else printf 'ii |%s' "${version}"; fi
                done
            done < "$STATE/dpkg"
            exit "${found}"
            SH,
        'apt-cache' => <<<'SH'
            #!/bin/bash
            echo "apt-cache $*" >> "$LOG/apt.log"
            case "$1" in
                show) shift; [[ "$1" == -- ]] && shift; want="${1#*=}"; grep -qx -- "${want}" "$STATE/offered" || grep -q " ${want}\$" "$STATE/dpkg" ;;
                madison) while read -r v; do [[ -n "$v" ]] && printf ' nginx | %s | https://nginx.org/packages/ubuntu jammy/nginx amd64 Packages\n' "$v"; done < "$STATE/offered"
                    printf ' nginx | 1.18.0-6ubuntu14.25 | http://archive.ubuntu.com/ubuntu jammy-updates/main amd64 Packages\n' ;;
            esac
            SH,
        // install switches the state to nginx.org's package, or back to the saved debs.
        'apt-get' => <<<'SH'
            #!/bin/bash
            echo "apt-get $*" >> "$LOG/apt.log"
            [[ -e "$FS/usr/sbin/policy-rc.d" ]] && echo "held" >> "$LOG/policy-rc.log"
            case " $* " in
                *" update "*) exit 0 ;;
                *" download "*) for a in "$@"; do [[ "$a" == *=* ]] && touch "${a%%=*}_${a#*=}_amd64.deb"; done; exit 0 ;;
                *" remove "*) : > "$STATE/dpkg"; exit 0 ;;
                *" install "*)
                    [[ -e "$STATE/install-fail" ]] && exit 100
                    debs=(); target=""
                    for a in "$@"; do case "$a" in *.deb) debs+=("$a") ;; nginx=*) target="${a#nginx=}" ;; esac; done
                    if (( ${#debs[@]} > 0 )); then
                        : > "$STATE/dpkg"
                        for d in "${debs[@]}"; do b="$(basename "$d" _amd64.deb)"; echo "${b%%_*} ${b#*_}" >> "$STATE/dpkg"; done
                        mkdir -p "$FS/usr/share/nginx/modules-available" && touch "$FS/usr/share/nginx/modules-available/mod-stream.conf"
                    else
                        echo "nginx ${target}" > "$STATE/dpkg"
                        # Ubuntu's module packages go, and their configuration with them.
                        rm -f "$FS/usr/share/nginx/modules-available/mod-stream.conf"
                        # The package takes over what nginx-common held, as nginx.org's does.
                        printf 'user  nginx;\n' > "$FS/etc/nginx/nginx.conf"
                        printf 'server { listen 80; server_name localhost; }\n' > "$FS/etc/nginx/conf.d/default.conf"
                        ln -sfn /usr/lib/nginx/modules "$FS/etc/nginx/modules"
                    fi ;;
            esac
            SH,
        'nginx' => <<<'SH'
            #!/bin/bash
            echo "nginx $*" >> "$LOG/nginx.log"
            version="$(awk '$1 == "nginx" { print $2 }' "$STATE/dpkg")"
            case "$1" in
                -v) echo "nginx version: nginx/${version%%-*}" >&2 ;;
                -V) echo "nginx version: nginx/${version%%-*}" >&2
                    if [[ "${version}" == *~jammy ]]; then echo "configure arguments: --with-compat --with-http_realip_module --with-http_v2_module --with-http_v3_module" >&2
                    else echo "configure arguments: --with-compat --with-http_realip_module --with-http_v2_module" >&2; fi ;;
                -t) if [[ "${version}" == *~jammy && -e "$STATE/new-nginx-refuses" ]]; then echo 'nginx: [emerg] unknown directive "ssl" in /etc/nginx/sites-enabled/old:3' >&2; exit 1; fi
                    grep -q '^user  nginx;' "$FS/etc/nginx/nginx.conf" && { echo "nginx: [emerg] the package's own nginx.conf" >&2; exit 1; }
                    for link in "$FS"/etc/nginx/modules-enabled/*.conf; do [[ -L "$link" && ! -e "$FS$(readlink "$link")" ]] && { echo "nginx: [emerg] open() \"$(readlink "$link")\" failed" >&2; exit 1; }; done
                    echo "nginx: configuration file /etc/nginx/nginx.conf test is successful" >&2 ;;
                -T) printf '# configuration file /etc/nginx/nginx.conf:\nhttp {\n}\n# configuration file /etc/nginx/sites-enabled/site:\nserver {\n    listen 80;\n    server_name site.test;\n}\n' ;;
            esac
            SH,
        'systemctl' => <<<'SH'
            #!/bin/bash
            echo "systemctl $*" >> "$LOG/systemctl.log"
            cmd=""; for a in "$@"; do [[ "$a" == -* ]] || { cmd="$a"; break; }; done
            case "$cmd" in
                is-active) if [[ -e "$STATE/active" ]]; then echo active; else echo inactive; exit 3; fi ;;
                stop) rm -f "$STATE/active" ;;
                restart|start) touch "$STATE/active"; echo 4242 > "$FS/run/nginx.pid" ;;
            esac
            exit 0
            SH,
        // A site answers 200, or 500 on nginx.org's package when the test says so.
        'curl' => <<<'SH'
            #!/bin/bash
            version="$(awk '$1 == "nginx" { print $2 }' "$STATE/dpkg")"
            if [[ "${version}" == *~jammy && -e "$STATE/new-nginx-answers-500" ]]; then printf 500; else printf 200; fi
            SH,
        'ufw' => <<<'SH'
            #!/bin/bash
            echo "ufw $*" >> "$LOG/ufw.log"
            case "$1" in
                status) [[ -e "$STATE/ufw-active" ]] || { echo "Status: inactive"; exit 0; }
                    echo "Status: active"; echo; echo "To                         Action      From"
                    while read -r rule; do printf '%-26s ALLOW       Anywhere\n' "$rule"; done < "$STATE/ufw-rules" ;;
                allow) echo "$2" >> "$STATE/ufw-rules" ;;
            esac
            SH,
        'install-nginx-brotli' => <<<'SH'
            #!/bin/bash
            echo "install-nginx-brotli $*" >> "$LOG/brotli.log"
            SH,
    ];

    foreach ($stubs as $name => $body) {
        file_put_contents($root.'/bin/'.$name, $body."\n");
        chmod($root.'/bin/'.$name, 0o755);
    }

    return ['root' => $root, 'fs' => $root.'/fs', 'state' => $root.'/state', 'log' => $root.'/log', 'bin' => $root.'/bin', 'release' => $root.'/bundle/release.json'];
}

function runHostNginx(array $host, string $mode): array
{
    $process = new Process([hostNginxInstaller(), '--'.$mode], null, [
        'RATEGURU_ALLOW_TEST_OVERRIDES' => 'true',
        'RATEGURU_HOSTNGINX_EUID' => '0',
        'RATEGURU_HOSTNGINX_FS_ROOT' => $host['fs'],
        'RATEGURU_HOSTNGINX_RELEASE' => $host['release'],
        'RATEGURU_HOSTNGINX_APT_GET_BIN' => $host['bin'].'/apt-get',
        'RATEGURU_HOSTNGINX_APT_CACHE_BIN' => $host['bin'].'/apt-cache',
        'RATEGURU_HOSTNGINX_DPKG_QUERY_BIN' => $host['bin'].'/dpkg-query',
        'RATEGURU_HOSTNGINX_NGINX_BIN' => $host['bin'].'/nginx',
        'RATEGURU_HOSTNGINX_SYSTEMCTL_BIN' => $host['bin'].'/systemctl',
        'RATEGURU_HOSTNGINX_UFW_BIN' => $host['bin'].'/ufw',
        'RATEGURU_HOSTNGINX_CURL_BIN' => $host['bin'].'/curl',
        'RATEGURU_HOSTNGINX_BROTLI_INSTALLER_BIN' => $host['bin'].'/install-nginx-brotli',
        'RATEGURU_HOSTNGINX_START_WAIT' => '2',
        'STATE' => $host['state'],
        'LOG' => $host['log'],
        'FS' => $host['fs'],
        'PATH' => getenv('PATH'),
    ], null, 120);
    $process->run();

    return ['exit' => $process->getExitCode(), 'output' => $process->getOutput().$process->getErrorOutput()];
}

function hostNginxInstalled(array $host): string
{
    return trim((string) file_get_contents($host['state'].'/dpkg'));
}

it('switches a host from Ubuntu\'s nginx to the release this bundle resolved, keeps /etc/nginx as it was, and pins it there', function () {
    $host = hostNginxHost();
    $before = (string) file_get_contents($host['fs'].'/etc/nginx/nginx.conf');

    try {
        $run = runHostNginx($host, 'apply');

        expect($run['exit'])->toBe(0, $run['output'])
            ->and(hostNginxInstalled($host))->toBe('nginx 1.30.9-1~jammy')
            // The host's own nginx.conf, not the package's, and nothing of its default site.
            ->and((string) file_get_contents($host['fs'].'/etc/nginx/nginx.conf'))->toBe($before)
            ->and(file_exists($host['fs'].'/etc/nginx/conf.d/default.conf'))->toBeFalse()
            ->and(is_link($host['fs'].'/etc/nginx/modules'))->toBeTrue()
            // The link a removed Ubuntu module left: nginx would refuse it.
            ->and(is_link($host['fs'].'/etc/nginx/modules-enabled/50-mod-stream.conf'))->toBeFalse()
            ->and((string) file_get_contents($host['fs'].'/etc/apt/preferences.d/rateguru-nginx-org'))
            ->toContain("Package: nginx\nPin: version 1.30.9-1~jammy\nPin-Priority: 1001\n")
            ->toContain("Package: *\nPin: release o=nginx\nPin-Priority: -1\n")
            ->and((string) file_get_contents($host['fs'].'/etc/logrotate.d/nginx'))->toBe((string) file_get_contents(base_path('infrastructure/config/nginx-org/host-layout/logrotate')))
            // 80 and 443 opened by rules of their own before the package that
            // defines "Nginx Full" goes, and 443/udp for HTTP/3.
            ->and(array_slice(explode("\n", trim((string) file_get_contents($host['state'].'/ufw-rules'))), 1))->toBe(['80/tcp', '443/tcp', '443/udp'])
            ->and($run['output'])->toContain('HOST_NGINX nginx.org 1.30.9-1~jammy');

        // No package script ran a service while the packages changed; brotli
        // that the new binary would refuse was handed to its own installer.
        $apt = (string) file_get_contents($host['log'].'/apt.log');
        expect($apt)->toContain('install -y -q --no-install-recommends --allow-downgrades nginx=1.30.9-1~jammy')
            ->toContain('-o Dpkg::Options::=--force-confold')
            ->toContain('download -q nginx=1.18.0-6ubuntu14.25')
            ->and((string) @file_get_contents($host['log'].'/policy-rc.log'))->toContain('held')
            ->and(file_exists($host['fs'].'/usr/sbin/policy-rc.d'))->toBeFalse()
            ->and((string) file_get_contents($host['log'].'/brotli.log'))->toContain('--disable-unfit')
            ->and((string) file_get_contents($host['log'].'/systemctl.log'))->toContain('restart nginx');

        // Again, with nothing to change: no package, no restart.
        file_put_contents($host['log'].'/apt.log', '');
        file_put_contents($host['log'].'/systemctl.log', '');
        $again = runHostNginx($host, 'apply');
        expect($again['exit'])->toBe(0, $again['output'])
            ->and((string) file_get_contents($host['log'].'/apt.log'))->not->toContain(' install ')
            ->and((string) file_get_contents($host['log'].'/systemctl.log'))->not->toContain('restart');
    } finally {
        removeScratchDir($host['root']);
    }
});

it('puts Ubuntu\'s packages, /etc/nginx and the apt files back when the new nginx refuses a site, or a site answers otherwise', function (string $toggle, string $finding) {
    $host = hostNginxHost();
    touch($host['state'].'/'.$toggle);
    $before = (string) file_get_contents($host['fs'].'/etc/nginx/nginx.conf');

    try {
        $run = runHostNginx($host, 'apply');

        expect($run['exit'])->toBe(1, $run['output'])
            ->and($run['output'])->toContain($finding)
            ->and($run['output'])->toContain('the host runs 1.18.0-6ubuntu14.25 again, and every site answers as it did')
            ->and(hostNginxInstalled($host))->toContain('nginx 1.18.0-6ubuntu14.25')
            ->and(hostNginxInstalled($host))->toContain('nginx-common 1.18.0-6ubuntu14.25')
            ->and((string) file_get_contents($host['fs'].'/etc/nginx/nginx.conf'))->toBe($before)
            ->and(file_exists($host['fs'].'/etc/nginx/conf.d/default.conf'))->toBeFalse()
            // apt would otherwise take nginx.org's nginx on the next upgrade.
            ->and(file_exists($host['fs'].'/etc/apt/preferences.d/rateguru-nginx-org'))->toBeFalse()
            ->and(file_exists($host['fs'].'/etc/apt/sources.list.d/rateguru-nginx-org.sources'))->toBeFalse()
            ->and(file_exists($host['fs'].'/etc/apt/keyrings/rateguru-nginx-org.gpg'))->toBeFalse()
            ->and(file_exists($host['fs'].'/usr/sbin/policy-rc.d'))->toBeFalse()
            // The module link is back with the module it loads.
            ->and(is_link($host['fs'].'/etc/nginx/modules-enabled/50-mod-stream.conf'))->toBeTrue();
    } finally {
        removeScratchDir($host['root']);
    }
})->with([
    'nginx -t refuses a site' => ['new-nginx-refuses', 'nginx -t fails on nginx 1.30.9-1~jammy'],
    'a site answers otherwise' => ['new-nginx-answers-500', 'the sites do not answer on nginx 1.30.9-1~jammy as they did'],
]);

it('refuses a release below the minimum, and changes nothing', function () {
    $host = hostNginxHost(['release' => '1.28.3-1~jammy']);

    try {
        $run = runHostNginx($host, 'apply');

        expect($run['exit'])->not->toBe(0)
            ->and($run['output'])->toContain('names nginx 1.28.3, below the minimum 1.30.9')
            ->and(hostNginxInstalled($host))->toContain('nginx 1.18.0-6ubuntu14.25')
            ->and(file_exists($host['log'].'/apt.log'))->toBeFalse()
            ->and(glob($host['fs'].'/etc/apt/sources.list.d/*'))->toBe([]);
    } finally {
        removeScratchDir($host['root']);
    }
});

it('refuses to switch a host on Ubuntu\'s nginx when this bundle resolved no release', function () {
    $host = hostNginxHost(['release' => false]);

    try {
        $run = runHostNginx($host, 'apply');

        expect($run['exit'])->not->toBe(0)
            ->and($run['output'])->toContain('this bundle resolved no release')
            ->and(hostNginxInstalled($host))->toContain('nginx 1.18.0-6ubuntu14.25')
            ->and(file_exists($host['log'].'/apt.log'))->toBeFalse();
    } finally {
        removeScratchDir($host['root']);
    }
});

it('verifies an nginx.org release at or above the minimum, fails one below it, and says when a newer one is out', function (string $installed, array $offered, int $exit, string $status, string $finding) {
    $host = hostNginxHost(['installed' => $installed, 'offered' => $offered, 'release' => false]);

    try {
        // An apply with no release keeps the installed one and converges the rest.
        runHostNginx($host, 'apply');
        $run = runHostNginx($host, 'verify');

        expect($run['exit'])->toBe($exit, $run['output'])
            ->and($run['output'])->toMatch('/^  '.$status.' +(nginx|newer-release) +.*'.preg_quote($finding, '/').'/m');
    } finally {
        removeScratchDir($host['root']);
    }
})->with([
    'the minimum, the newest offered' => ['1.30.9-1~jammy', ['1.28.3-1~jammy', '1.30.9-1~jammy'], 0, 'PASS', '1.30.9-1~jammy is the newest release apt knows nginx.org offers'],
    'a newer release out' => ['1.30.9-1~jammy', ['1.30.9-1~jammy', '1.30.10-1~jammy'], 0, 'WARN', 'nginx.org offers 1.30.10-1~jammy, newer than the installed 1.30.9-1~jammy — the next preparation takes it'],
    'below the minimum' => ['1.28.3-1~jammy', ['1.28.3-1~jammy'], 1, 'FAIL', "nginx.org's 1.28.3-1~jammy, below the minimum 1.30.9"],
]);

it('fails verification while the host still runs Ubuntu\'s nginx', function () {
    $host = hostNginxHost(['release' => false]);

    try {
        $run = runHostNginx($host, 'verify');

        expect($run['exit'])->toBe(1)
            ->and($run['output'])->toMatch("/^  FAIL +nginx +Ubuntu's nginx 1\\.18\\.0-6ubuntu14\\.25, not nginx\\.org's stable branch at or above 1\\.30\\.9/m")
            ->and($run['output'])->toContain('HOST_NGINX not converged');
    } finally {
        removeScratchDir($host['root']);
    }
});

it('is a slice of Prepare Host, after the base runtime and before anything writes a site', function () {
    $prepare = (string) file_get_contents(base_path('infrastructure/scripts/prepare-host'));

    expect($prepare)->toContain('SLICE_IDS=(runtime host-nginx host-prerequisites bootstrap target-prerequisites database live-updates)')
        ->and($prepare)->toContain('HOST_NGINX_INSTALLER_BIN="$(gated_default RATEGURU_PREPAREHOST_HOST_NGINX_INSTALLER_BIN "${SCRIPT_DIR}/install-host-nginx")"');

    // The release is resolved on the runner before the brotli build, which builds for it.
    $steps = array_column(Symfony\Component\Yaml\Yaml::parseFile(base_path('.github/actions/prepare-rateguru-host/action.yml'))['runs']['steps'], 'name');
    $resolve = array_search("Resolve the host's Nginx release", $steps, true);
    expect($resolve)->not->toBeFalse()
        ->and(array_search('Build the Nginx brotli modules', $steps, true))->toBeGreaterThan($resolve);
});
