<?php

use Symfony\Component\Process\Process;
use Symfony\Component\Yaml\Yaml;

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
 * @param  array{installed?: string, offered?: list<string>, archive?: string, release?: string|false, ufw?: bool, leftovers?: bool}  $options
 */
function hostNginxHost(array $options = []): array
{
    $root = makeScratchDir('host-nginx', [
        '', '/fs/etc/nginx/sites-available', '/fs/etc/nginx/sites-enabled', '/fs/etc/nginx/modules-available',
        '/fs/etc/nginx/modules-enabled', '/fs/etc/nginx/conf.d', '/fs/etc/nginx/snippets', '/fs/etc/logrotate.d',
        '/fs/etc/apt/keyrings', '/fs/etc/apt/sources.list.d', '/fs/etc/apt/preferences.d', '/fs/run', '/fs/usr/sbin',
        '/fs/usr/lib/nginx/modules', '/bin', '/state', '/log', '/bundle',
    ]);
    $layout = base_path('infrastructure/config/nginx-org/host-layout');
    copy($layout.'/nginx.conf', $root.'/fs/etc/nginx/nginx.conf');
    copy($layout.'/fastcgi.conf', $root.'/fs/etc/nginx/fastcgi.conf');
    copy($layout.'/fastcgi-php.conf', $root.'/fs/etc/nginx/snippets/fastcgi-php.conf');
    file_put_contents($root.'/fs/etc/nginx/sites-available/site', "server { listen 80; server_name site.test; }\n");
    // Every link resolves inside the scratch root, never against this machine's own /etc or /usr.
    symlink('../sites-available/site', $root.'/fs/etc/nginx/sites-enabled/site');
    file_put_contents($root.'/fs/etc/logrotate.d/nginx', "/var/log/nginx/*.log { postrotate invoke-rc.d nginx rotate; endscript }\n");
    // What nginx.org's package puts in its place: the logs reopened through the pid file.
    file_put_contents($root.'/state/package-logrotate', "/var/log/nginx/*.log { postrotate kill -USR1 `cat /run/nginx.pid`; endscript }\n");
    // nginx.org's own nginx.conf and default site, as the package ships them.
    file_put_contents($root.'/state/package-nginx.conf', "user  nginx;\nworker_processes  auto;\nevents {\n}\nhttp {\n    include /etc/nginx/conf.d/*.conf;\n}\n");
    file_put_contents($root.'/state/package-default.conf', "server {\n    listen       80;\n    server_name  localhost;\n}\n");
    // Ubuntu's stream module, loaded through its link as the host has it.
    mkdir($root.'/fs/usr/share/nginx/modules-available', 0o755, true);
    touch($root.'/fs/usr/share/nginx/modules-available/mod-stream.conf');
    symlink('../../../usr/share/nginx/modules-available/mod-stream.conf', $root.'/fs/etc/nginx/modules-enabled/50-mod-stream.conf');

    $installed = $options['installed'] ?? '1.18.0-6ubuntu14.25';
    $dpkg = str_contains($installed, 'ubuntu')
        ? "nginx {$installed}\nnginx-common {$installed}\nnginx-core {$installed}\nlibnginx-mod-stream {$installed}\n"
        : "nginx {$installed}\n";
    if ($options['leftovers'] ?? false) {
        $dpkg .= "libnginx-mod-stream 1.18.0-6ubuntu14.25\n";
    }
    file_put_contents($root.'/state/dpkg', $dpkg);
    // The revision of Ubuntu's nginx its archive offers now.
    file_put_contents($root.'/state/archive', ($options['archive'] ?? '1.18.0-6ubuntu14.25')."\n");
    file_put_contents($root.'/state/offered', implode("\n", $options['offered'] ?? ['1.28.3-1~jammy', '1.30.9-1~jammy'])."\n");
    touch($root.'/state/active');
    file_put_contents($root.'/fs/run/nginx.pid', "4242\n");
    if ($options['ufw'] ?? true) {
        touch($root.'/state/ufw-active');
        file_put_contents($root.'/state/ufw-rules', "Nginx Full\n");
    }

    $release = $options['release'] ?? '1.30.9-1~jammy';
    if ($release !== false) {
        hostNginxResolve(['root' => $root, 'state' => $root.'/state'], $release);
    }

    $stubs = [
        // Installed packages, as "name version" lines of the state.
        'dpkg-query' => <<<'SH'
            #!/bin/bash
            format=""; patterns=()
            while [[ $# -gt 0 ]]; do case "$1" in -W) shift ;; -f=*) format="${1#-f=}"; shift ;; --) shift; patterns+=("$@"); break ;; *) patterns+=("$1"); shift ;; esac; done
            # dpkg's record of nginx.org's conffiles, by MD5, while its nginx is installed.
            if [[ "${format}" == *Conffiles* ]]; then cat "$STATE/conffiles" 2>/dev/null; exit 0; fi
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
                madison) shift; [[ "$1" == -- ]] && shift; name="$1"
                    if [[ "${name}" == nginx ]]; then
                        while read -r v; do [[ -n "$v" ]] && printf ' nginx | %s | https://nginx.org/packages/ubuntu jammy/nginx amd64 Packages\n' "$v"; done < "$STATE/offered"
                    fi
                    while read -r v; do [[ -n "$v" ]] && printf ' %s | %s | http://archive.ubuntu.com/ubuntu jammy-updates/main amd64 Packages\n' "${name}" "$v"; done < "$STATE/archive" ;;
            esac
            SH,
        // install switches the state to nginx.org's package, or back to the saved debs.
        'apt-get' => <<<'SH'
            #!/bin/bash
            echo "apt-get $*" >> "$LOG/apt.log"
            # What held the services while this ran: the policy-rc.d in place, or none.
            printf '%s | %s\n' "$*" "$({ tr '\n' ' ' < "$FS/usr/sbin/policy-rc.d"; } 2>/dev/null || echo none)" >> "$LOG/policy-rc.log"
            # nginx.org's repository must never be there without a pin that holds apt back.
            if [[ -e "$FS/etc/apt/sources.list.d/rateguru-nginx-org.sources" ]] && ! grep -q '^Pin-Priority: -1$' "$FS/etc/apt/preferences.d/rateguru-nginx-org" 2>/dev/null; then
                echo "apt-get $* ran with nginx.org's repository and no pin" >> "$LOG/unpinned.log"
            fi
            case " $* " in
                *" update "*) [[ -e "$STATE/update-fail" ]] && exit 100; exit 0 ;;
                *" download "*) [[ -e "$STATE/download-fail" ]] && exit 100
                    for a in "$@"; do [[ "$a" == *=* ]] && echo "deb ${a}" > "${a%%=*}_${a#*=}_amd64.deb"; done; exit 0 ;;
                *" remove "*)
                    if grep -q ' nginx ' <<<" $* "; then : > "$STATE/dpkg"; exit 0; fi
                    for a in "$@"; do
                        [[ "$a" == -* || "$a" == remove ]] && continue
                        sed -i.bak "/^${a} /d" "$STATE/dpkg"
                        # A module package takes its configuration with it.
                        [[ "$a" == libnginx-mod-stream ]] && rm -f "$FS/usr/share/nginx/modules-available/mod-stream.conf"
                    done; exit 0 ;;
                *" install "*)
                    [[ -e "$STATE/install-fail" ]] && exit 100
                    debs=(); target=""
                    for a in "$@"; do case "$a" in *.deb) debs+=("$a") ;; nginx=*) target="${a#nginx=}" ;; esac; done
                    if (( ${#debs[@]} > 0 )); then
                        [[ -e "$STATE/debs-install-fail" ]] && exit 100
                        : > "$STATE/dpkg"
                        for d in "${debs[@]}"; do b="$(basename "$d" _amd64.deb)"; echo "${b%%_*} ${b#*_}" >> "$STATE/dpkg"; done
                        if grep -q ubuntu "$STATE/dpkg"; then
                            mkdir -p "$FS/usr/share/nginx/modules-available" && touch "$FS/usr/share/nginx/modules-available/mod-stream.conf"
                            rm -f "$STATE/conffiles"
                        fi
                        # Putting back disarms what a test planted, unless it means the way back to fail too.
                        [[ -e "$STATE/fail-always" ]] || rm -f "$STATE/armed"
                    else
                        touch "$STATE/armed"
                        echo "nginx ${target}" > "$STATE/dpkg"
                        # Ubuntu's module packages go, and their configuration with them.
                        rm -f "$FS/usr/share/nginx/modules-available/mod-stream.conf"
                        # The package takes over what nginx-common held, as nginx.org's does.
                        cp "$STATE/package-nginx.conf" "$FS/etc/nginx/nginx.conf"
                        # A default.conf already there is kept, as dpkg keeps a conffile it did not ship.
                        [[ -e "$FS/etc/nginx/conf.d/default.conf" ]] || cp "$STATE/package-default.conf" "$FS/etc/nginx/conf.d/default.conf"
                        { printf ' /etc/nginx/nginx.conf %s\n' "$(md5sum < "$STATE/package-nginx.conf" | cut -d' ' -f1)"
                          printf ' /etc/nginx/conf.d/default.conf %s\n' "$(md5sum < "$STATE/package-default.conf" | cut -d' ' -f1)"; } > "$STATE/conffiles"
                        ln -sfn ../../usr/lib/nginx/modules "$FS/etc/nginx/modules"
                        # Its own log rotation in place of Ubuntu's unchanged one, or, on a
                        # test's word, Ubuntu's changed one kept, or none at all.
                        if [[ -e "$STATE/package-drops-logrotate" ]]; then rm -f "$FS/etc/logrotate.d/nginx"
                        elif [[ ! -e "$STATE/package-keeps-logrotate" ]]; then cp "$STATE/package-logrotate" "$FS/etc/logrotate.d/nginx"; fi
                    fi ;;
            esac
            SH,
        'nginx' => <<<'SH'
            #!/bin/bash
            echo "nginx $*" >> "$LOG/nginx.log"
            version="$(awk '$1 == "nginx" { print $2 }' "$STATE/dpkg")"
            # A module loads only into the release it was built for ("built-for X" in it).
            loaders_load() {
                local file path
                for file in "$@"; do
                    [[ -e "$file" ]] || continue
                    while read -r path; do
                        grep -qx "built-for ${version%%-*}" "$FS$path" 2>/dev/null && continue
                        echo "nginx: [emerg] module \"$path\" is not binary compatible in ${file#"$FS"}:1" >&2
                        return 1
                    done < <(sed -n 's/^load_module \(.*\);$/\1/p' "$file")
                done
            }
            config=""; previous=""
            for a in "$@"; do [[ "$previous" == -c ]] && config="$a"; previous="$a"; done
            case "$1" in
                -v) echo "nginx version: nginx/${version%%-*}" >&2 ;;
                -V) echo "nginx version: nginx/${version%%-*}" >&2
                    if [[ "${version}" == *~jammy ]]; then echo "configure arguments: --with-compat --with-http_realip_module --with-http_v2_module --with-http_v3_module" >&2
                    else echo "configure arguments: --with-compat --with-http_realip_module --with-http_v2_module" >&2; fi ;;
                -t) if [[ -n "$config" ]]; then
                        while read -r included; do loaders_load "$included" || exit 1; done < <(sed -n 's/^include \(.*\);$/\1/p' "$config")
                        exit 0
                    fi
                    # A site the new release refuses: any of nginx.org's, or the one named.
                    if [[ -e "$STATE/new-nginx-refuses" ]]; then
                        refuses="$(cat "$STATE/new-nginx-refuses")"
                        if [[ -z "$refuses" && "${version}" == *~jammy ]] || [[ "${version}" == "$refuses" ]]; then echo 'nginx: [emerg] unknown directive "ssl" in /etc/nginx/sites-enabled/old:3' >&2; exit 1; fi
                    fi
                    for link in "$FS"/etc/nginx/modules-enabled/*.conf; do [[ -L "$link" && ! -e "$link" ]] && { echo "nginx: [emerg] open() \"$(readlink "$link")\" failed" >&2; exit 1; }; done
                    loaders_load "$FS"/etc/nginx/modules-enabled/*.conf || exit 1
                    echo "nginx: configuration file /etc/nginx/nginx.conf test is successful" >&2 ;;
                # What a test gives it, or the one site.
                -T) if [[ -f "$STATE/nginx-T" ]]; then cat "$STATE/nginx-T"
                    else printf '# configuration file /etc/nginx/nginx.conf:\nhttp {\n}\n# configuration file /etc/nginx/sites-enabled/site:\nserver {\n    listen 80;\n    server_name site.test;\n}\n'; fi ;;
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
                reload) [[ -e "$STATE/reload-fail" ]] && exit 1 ;;
            esac
            exit 0
            SH,
        // Every site answers what answer-<installed version> says, 200 when there is none.
        'curl' => <<<'SH'
            #!/bin/bash
            echo "$*" >> "$LOG/curl.log"
            version="$(awk '$1 == "nginx" { print $2 }' "$STATE/dpkg")"
            # A backend that answers 502 a few times once nginx.org's package is in, then again as before.
            if [[ "${version}" == *~jammy && -s "$STATE/transient-502" ]]; then
                n="$(cat "$STATE/transient-502")"; echo $((n - 1)) > "$STATE/transient-502"
                if (( n > 0 )); then printf 502; exit 0; fi
            fi
            if [[ -f "$STATE/answer-${version}" ]]; then cat "$STATE/answer-${version}"; exit 0; fi
            printf 200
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
        // --disable-unfit as the real one does it: brotli built for another
        // release out, with its record saying so.
        'install-nginx-brotli' => <<<'SH'
            #!/bin/bash
            echo "install-nginx-brotli $*" >> "$LOG/brotli.log"
            [[ "$1" == --disable-unfit ]] || exit 0
            # A TERM to the installer while it waits on this step, after the package changed.
            if [[ -e "$STATE/term-in-brotli" ]]; then rm -f "$STATE/term-in-brotli"; kill -TERM "$PPID"; fi
            version="$(awk '$1 == "nginx" { print $2 }' "$STATE/dpkg")"
            conf="$FS/etc/nginx/modules-available/rateguru-brotli.conf"
            [[ -f "$conf" ]] || { echo "[apply] no brotli file is installed — nothing to take out"; exit 0; }
            while read -r path; do
                grep -qx "built-for ${version%%-*}" "$FS$path" 2>/dev/null && continue
                rm -f "$FS/etc/nginx/conf.d/rateguru-brotli.conf" "$FS/etc/nginx/modules-enabled/50-rateguru-brotli.conf" "$conf" "$FS"/usr/lib/nginx/modules/ngx_http_brotli_*.so
                echo '{"state": "disabled"}' > "$FS/var/lib/rateguru-nginx-brotli/state.json"
                echo "BROTLI disabled (module built for another nginx, host now runs nginx ${version%%-*}) — nginx serves gzip"
                exit 0
            done < <(sed -n 's/^load_module \(.*\);$/\1/p' "$conf")
            echo "[apply] the installed brotli modules fit nginx ${version%%-*} — nothing taken out"
            SH,
        'dpkg' => <<<'SH'
            #!/bin/bash
            echo "dpkg $*" >> "$LOG/dpkg.log"
            SH,
    ];

    foreach ($stubs as $name => $body) {
        file_put_contents($root.'/bin/'.$name, $body."\n");
        chmod($root.'/bin/'.$name, 0o755);
    }

    // The tools the steps after the package change use, each failing on a
    // test's word once the package has changed ("armed") — for the arguments
    // that hold what fail-<tool> names, or any — and the real one otherwise.
    mkdir($root.'/wrap');
    foreach (['rsync', 'install', 'jq'] as $tool) {
        $real = trim((string) shell_exec('command -v '.escapeshellarg($tool)));
        file_put_contents($root.'/wrap/'.$tool, "#!/bin/bash\n"
            ."if [[ -e \"\$STATE/armed\" && -e \"\$STATE/fail-{$tool}\" ]]; then\n"
            ."    match=\"\$(cat \"\$STATE/fail-{$tool}\")\"\n"
            ."    if [[ -z \"\$match\" || \"\$*\" == *\"\$match\"* ]]; then echo \"{$tool}: planted failure\" >&2; exit 1; fi\n"
            ."fi\n"
            .'exec '.escapeshellarg($real)." \"\$@\"\n");
        chmod($root.'/wrap/'.$tool, 0o755);
    }

    return ['root' => $root, 'fs' => $root.'/fs', 'state' => $root.'/state', 'log' => $root.'/log', 'bin' => $root.'/bin', 'release' => $root.'/bundle/release.json'];
}

/** @param  array<string, string>  $env  what the run is given besides, or instead (the uid it runs as) */
function runHostNginx(array $host, string $mode, array $env = []): array
{
    $process = new Process([hostNginxInstaller(), '--'.$mode], null, $env + [
        'RATEGURU_ALLOW_TEST_OVERRIDES' => 'true',
        'RATEGURU_HOSTNGINX_EUID' => '0',
        'RATEGURU_HOSTNGINX_FS_ROOT' => $host['fs'],
        'RATEGURU_HOSTNGINX_RELEASE' => $host['release'],
        'RATEGURU_HOSTNGINX_APT_GET_BIN' => $host['bin'].'/apt-get',
        'RATEGURU_HOSTNGINX_APT_CACHE_BIN' => $host['bin'].'/apt-cache',
        'RATEGURU_HOSTNGINX_DPKG_QUERY_BIN' => $host['bin'].'/dpkg-query',
        'RATEGURU_HOSTNGINX_DPKG_BIN' => $host['bin'].'/dpkg',
        'RATEGURU_HOSTNGINX_NGINX_BIN' => $host['bin'].'/nginx',
        'RATEGURU_HOSTNGINX_SYSTEMCTL_BIN' => $host['bin'].'/systemctl',
        'RATEGURU_HOSTNGINX_UFW_BIN' => $host['bin'].'/ufw',
        'RATEGURU_HOSTNGINX_CURL_BIN' => $host['bin'].'/curl',
        'RATEGURU_HOSTNGINX_BROTLI_INSTALLER_BIN' => $host['bin'].'/install-nginx-brotli',
        'RATEGURU_HOSTNGINX_START_WAIT' => '2',
        'RATEGURU_HOSTNGINX_PROBE_WAIT' => '0',
        'STATE' => $host['state'],
        'LOG' => $host['log'],
        'FS' => $host['fs'],
        'PATH' => $host['root'].'/wrap:'.getenv('PATH'),
    ], null, 120);
    $process->run();

    return ['exit' => $process->getExitCode(), 'output' => $process->getOutput().$process->getErrorOutput()];
}

/** The policy-rc.d each apt run that changed packages ran under, by its run. */
function hostNginxHeldRuns(array $host): array
{
    $runs = [];
    foreach (explode("\n", trim((string) @file_get_contents($host['log'].'/policy-rc.log'))) as $line) {
        [$run, $policy] = array_pad(explode(' | ', $line, 2), 2, '');
        if (str_contains(" {$run} ", ' install ') || str_contains(" {$run} ", ' remove ')) {
            $runs[$run] = $policy;
        }
    }

    return $runs;
}

function hostNginxInstalled(array $host): string
{
    return trim((string) file_get_contents($host['state'].'/dpkg'));
}

/** The release this bundle resolved, and nginx.org's index offering it. */
function hostNginxResolve(array $host, string $release): void
{
    preg_match('/^([0-9.]+)-/', $release, $upstream);
    file_put_contents($host['root'].'/bundle/release.json', json_encode([
        'schema_version' => 1, 'branch' => 'stable', 'minimum_version' => HOST_NGINX_MINIMUM, 'suite' => 'jammy',
        'architecture' => 'amd64', 'package_version' => $release, 'upstream_version' => $upstream[1], 'index_date' => 'Thu, 10 Dec 2026 20:56:27 UTC',
    ]));
    $offered = file_exists($host['state'].'/offered') ? array_filter(explode("\n", (string) file_get_contents($host['state'].'/offered'))) : [];
    if (! in_array($release, $offered, true)) {
        file_put_contents($host['state'].'/offered', $release."\n", FILE_APPEND);
    }
}

/**
 * Brotli as install-nginx-brotli --apply leaves it, for modules built for
 * $builtFor: each module under its <name>-<sha12>.so, the load configuration
 * and its link, the http configuration and the record.
 */
function hostNginxBrotli(array $host, string $builtFor): array
{
    $fs = $host['fs'];
    @mkdir($fs.'/var/lib/rateguru-nginx-brotli', 0o755, true);
    $load = "# RateGuru — rendered by install-nginx-brotli. Do not edit.\n";
    $files = [];
    $record = [];
    foreach (['ngx_http_brotli_filter_module', 'ngx_http_brotli_static_module'] as $name) {
        $content = "built-for {$builtFor}\n{$name}\n";
        $sha = hash('sha256', $content);
        $file = "/usr/lib/nginx/modules/{$name}-".substr($sha, 0, 12).'.so';
        file_put_contents($fs.$file, $content);
        $files[] = $file;
        $load .= "load_module {$file};\n";
        $record[$name.'.so'] = $sha;
    }
    file_put_contents($fs.'/etc/nginx/modules-available/rateguru-brotli.conf', $load);
    symlink('../modules-available/rateguru-brotli.conf', $fs.'/etc/nginx/modules-enabled/50-rateguru-brotli.conf');
    file_put_contents($fs.'/etc/nginx/conf.d/rateguru-brotli.conf', "brotli on;\n");
    file_put_contents($fs.'/var/lib/rateguru-nginx-brotli/state.json', json_encode(['state' => 'enabled', 'nginx_version' => $builtFor, 'modules' => $record])."\n");

    return $files;
}

/** Every path under $dir (a link to a directory is followed), by its type and SHA-256. */
function hostNginxTree(string $dir): array
{
    $tree = [];
    foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($dir, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::SELF_FIRST) as $path => $info) {
        $tree[substr($path, strlen($dir))] = is_dir($path) ? 'dir' : 'file '.hash_file('sha256', $path);
    }
    ksort($tree);

    return $tree;
}

/**
 * What a rollback must put back exactly: every path of /etc/nginx, the apt
 * files, the log rotation, the module directory, brotli's record and the
 * service policy — a link by its target, a file by its mode and SHA-256.
 */
function hostNginxDigest(array $host): array
{
    $digest = [];
    foreach (['/etc/nginx', '/etc/apt', '/etc/logrotate.d', '/usr/lib/nginx/modules', '/var/lib/rateguru-nginx-brotli', '/usr/sbin'] as $top) {
        if (! file_exists($host['fs'].$top)) {
            continue;
        }
        $paths = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($host['fs'].$top, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::SELF_FIRST);
        foreach ($paths as $path => $info) {
            $digest[substr($path, strlen($host['fs']))] = match (true) {
                is_link($path) => 'link '.readlink($path),
                is_dir($path) => sprintf('dir %o', fileperms($path) & 0o777),
                default => sprintf('file %o %s', fileperms($path) & 0o777, hash_file('sha256', $path)),
            };
        }
    }
    ksort($digest);

    return $digest;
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
            // The log rotation the package change left — nginx.org's own, through the pid file — kept.
            ->and((string) file_get_contents($host['fs'].'/etc/logrotate.d/nginx'))->toBe((string) file_get_contents($host['state'].'/package-logrotate'))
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
            ->and(hostNginxHeldRuns($host))->not->toBeEmpty()
            ->and(array_filter(hostNginxHeldRuns($host), fn (string $policy): bool => ! str_contains($policy, 'install-host-nginx holds every service') || ! str_contains($policy, 'exit 101')))->toBe([])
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

it('puts Ubuntu\'s packages, /etc/nginx and the apt files back when the new nginx refuses a site, or a site answers otherwise', function (string $toggle, string $content, string $finding) {
    $host = hostNginxHost();
    file_put_contents($host['state'].'/'.$toggle, $content);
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
    'nginx -t refuses a site' => ['new-nginx-refuses', '', 'nginx -t fails on nginx 1.30.9-1~jammy'],
    'a site answers otherwise' => ['answer-1.30.9-1~jammy', '500', 'the sites do not answer on nginx 1.30.9-1~jammy as they did'],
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

it('rolls back when any step after the package change fails, not only the ones it checks', function (string $tool, string $match, string $step, array $toggles) {
    $host = hostNginxHost();
    file_put_contents($host['state'].'/fail-'.$tool, $match);
    foreach ($toggles as $toggle) {
        touch($host['state'].'/'.$toggle);
    }
    $before = (string) file_get_contents($host['fs'].'/etc/nginx/nginx.conf');

    try {
        $run = runHostNginx($host, 'apply');

        expect($run['exit'])->toBe(1, $run['output'])
            ->and($run['output'])->toContain('a step failed')
            ->and($run['output'])->toContain($step)
            ->and($run['output'])->toContain('the host runs 1.18.0-6ubuntu14.25 again, and every site answers as it did')
            ->and(hostNginxInstalled($host))->toContain('nginx-core 1.18.0-6ubuntu14.25')
            ->and((string) file_get_contents($host['fs'].'/etc/nginx/nginx.conf'))->toBe($before)
            ->and(glob($host['fs'].'/etc/apt/preferences.d/*'))->toBe([])
            ->and(glob($host['fs'].'/etc/apt/sources.list.d/*'))->toBe([]);
    } finally {
        removeScratchDir($host['root']);
    }
})->with([
    'putting /etc/nginx back' => ['rsync', '', 'a step failed: putting /etc/nginx back', []],
    // A package that leaves no log rotation: the layout writes Ubuntu's, and that fails.
    'the layout' => ['install', 'logrotate', 'a step failed: Ubuntu\'s layout of /etc/nginx', ['package-drops-logrotate']],
    'the state record' => ['jq', '', 'a step failed: the state record', []],
]);

it('says CRITICAL and exits 2 when the way back fails too', function () {
    $host = hostNginxHost();
    file_put_contents($host['state'].'/fail-rsync', '');
    touch($host['state'].'/fail-always');

    try {
        $run = runHostNginx($host, 'apply');

        expect($run['exit'])->toBe(2, $run['output'])
            ->and($run['output'])->toContain('CRITICAL: /etc/nginx could not be put back');
    } finally {
        removeScratchDir($host['root']);
    }
});

it('writes nginx.org\'s repository only inside the switch, never without a pin that holds apt back, and takes it out on a refusal', function () {
    $host = hostNginxHost();
    touch($host['state'].'/update-fail');

    try {
        $refused = runHostNginx($host, 'apply');

        // apt-get update could not run: nothing changed, and no apt file of nginx.org's stays.
        expect($refused['exit'])->not->toBe(0)
            ->and($refused['output'])->toContain('apt-get update failed — nothing was changed')
            ->and(hostNginxInstalled($host))->toContain('nginx-core 1.18.0-6ubuntu14.25')
            ->and(glob($host['fs'].'/etc/apt/sources.list.d/*'))->toBe([])
            ->and(glob($host['fs'].'/etc/apt/keyrings/*'))->toBe([])
            ->and(glob($host['fs'].'/etc/apt/preferences.d/*'))->toBe([]);

        // Through a whole switch, no apt run ever met the repository without the pin.
        unlink($host['state'].'/update-fail');
        $switched = runHostNginx($host, 'apply');
        expect($switched['exit'])->toBe(0, $switched['output'])
            ->and(file_exists($host['log'].'/unpinned.log'))->toBeFalse();
    } finally {
        removeScratchDir($host['root']);
    }
});

it('puts back the revision Ubuntu\'s archive still offers when the installed one is gone from it', function () {
    $host = hostNginxHost(['installed' => '1.18.0-6ubuntu14.24', 'archive' => '1.18.0-6ubuntu14.25']);

    try {
        $run = runHostNginx($host, 'apply');

        $apt = (string) file_get_contents($host['log'].'/apt.log');
        expect($run['exit'])->toBe(0, $run['output'])
            ->and($apt)->toContain('download -q nginx=1.18.0-6ubuntu14.25')
            ->and($apt)->toContain('download -q nginx-core=1.18.0-6ubuntu14.25')
            ->and($apt)->not->toContain('=1.18.0-6ubuntu14.24')
            ->and($run['output'])->toContain('nginx 1.18.0-6ubuntu14.24 is no longer in the archive: a failure puts back 1.18.0-6ubuntu14.25');
    } finally {
        removeScratchDir($host['root']);
    }
});

it('refuses to switch when the archive no longer offers the installed release at all', function () {
    $host = hostNginxHost(['installed' => '1.18.0-6ubuntu14.24', 'archive' => '1.20.2-1ubuntu1']);

    try {
        $run = runHostNginx($host, 'apply');

        expect($run['exit'])->not->toBe(0)
            ->and($run['output'])->toContain('cannot be had again from the archive')
            ->and(hostNginxInstalled($host))->toContain('nginx 1.18.0-6ubuntu14.24')
            ->and(glob($host['fs'].'/etc/apt/sources.list.d/*'))->toBe([]);
    } finally {
        removeScratchDir($host['root']);
    }
});

it('takes a backend\'s passing 502 for what it is, keeps every 4xx exactly, and rolls a real regression back', function (array $state, int $exit, string $finding) {
    $host = hostNginxHost();
    foreach ($state as $file => $content) {
        file_put_contents($host['state'].'/'.$file, $content);
    }

    try {
        $run = runHostNginx($host, 'apply');

        expect($run['exit'])->toBe($exit, $run['output']);
        if ($exit === 0) {
            expect(hostNginxInstalled($host))->toBe('nginx 1.30.9-1~jammy');
        } else {
            expect($run['output'])->toContain($finding)
                ->and(hostNginxInstalled($host))->toContain('nginx-core 1.18.0-6ubuntu14.25');
        }
    } finally {
        removeScratchDir($host['root']);
    }
})->with([
    'a 502 twice, then 200' => [['transient-502' => '2'], 0, ''],
    'a site that answered gone to 404' => [['answer-1.30.9-1~jammy' => '404'], 1, 'answered 200 before, 404 now'],
    // A password prompt gone is a lock gone.
    'a 401 that became a 200' => [['answer-1.18.0-6ubuntu14.25' => '401', 'answer-1.30.9-1~jammy' => '200'], 1, 'answered 401 before, 200 now'],
    'a 401 that stays a 401' => [['answer-1.18.0-6ubuntu14.25' => '401', 'answer-1.30.9-1~jammy' => '401'], 0, ''],
    'a 401 that became a 403' => [['answer-1.18.0-6ubuntu14.25' => '401', 'answer-1.30.9-1~jammy' => '403'], 1, 'answered 401 before, 403 now'],
    'a 404 that became a 200' => [['answer-1.18.0-6ubuntu14.25' => '404', 'answer-1.30.9-1~jammy' => '200'], 1, 'answered 404 before, 200 now'],
]);

it('takes out Ubuntu\'s nginx packages left beside nginx.org\'s, even when the release already matches', function () {
    $host = hostNginxHost(['installed' => '1.30.9-1~jammy', 'release' => '1.30.9-1~jammy', 'leftovers' => true]);

    try {
        expect(runHostNginx($host, 'verify')['output'])->toMatch('/^  DRIFT +ubuntu-packages +still installed beside nginx\.org\'s: libnginx-mod-stream/m');

        $run = runHostNginx($host, 'apply');

        expect($run['exit'])->toBe(0, $run['output'])
            ->and((string) file_get_contents($host['log'].'/apt.log'))->toContain('remove -y -q libnginx-mod-stream')
            ->and(hostNginxInstalled($host))->toBe('nginx 1.30.9-1~jammy')
            ->and($run['output'])->toContain('HOST_NGINX nginx.org 1.30.9-1~jammy');
    } finally {
        removeScratchDir($host['root']);
    }
});

it('says once that nginx is missing, and refuses to install it from nothing: the base runtime installs Ubuntu\'s first', function () {
    $host = hostNginxHost();
    file_put_contents($host['state'].'/dpkg', '');
    // No nginx binary at all, as on a host that never had one.
    $none = ['RATEGURU_HOSTNGINX_NGINX_BIN' => $host['root'].'/no-such-nginx'];

    try {
        $run = runHostNginx($host, 'verify', $none);

        expect($run['exit'])->toBe(1)
            ->and($run['output'])->toMatch('/^  MISSING +nginx +not installed/m')
            ->and($run['output'])->not->toContain('required tool not found')
            ->and($run['output'])->not->toContain('nginx -V did not answer')
            ->and(substr_count($run['output'], "\n  FAIL "))->toBe(0);

        @unlink($host['log'].'/apt.log');
        $apply = runHostNginx($host, 'apply', $none);
        expect($apply['exit'])->toBe(1, $apply['output'])
            ->and($apply['output'])->toContain("nginx is not installed — Prepare's base runtime slice installs Ubuntu's, and this slice switches it; nothing was changed")
            ->and(file_exists($host['log'].'/apt.log'))->toBeFalse()
            ->and(glob($host['fs'].'/etc/apt/preferences.d/*'))->toBe([]);
    } finally {
        removeScratchDir($host['root']);
    }
});

it('takes out brotli built for the release it replaces before nginx -t, and a rollback puts it back byte for byte', function () {
    $host = hostNginxHost();
    $modules = hostNginxBrotli($host, '1.18.0');
    $before = hostNginxDigest($host);

    try {
        // The new release refuses a site: everything comes back exactly, the
        // modules under their own <name>-<sha12>.so, their loader and record.
        touch($host['state'].'/new-nginx-refuses');
        $refused = runHostNginx($host, 'apply');

        expect($refused['exit'])->toBe(1, $refused['output'])
            ->and($refused['output'])->toContain('brotli: BROTLI disabled')
            ->and($refused['output'])->toContain('the host runs 1.18.0-6ubuntu14.25 again')
            ->and(hostNginxDigest($host))->toBe($before)
            ->and(array_keys($before))->toContain(...$modules)
            ->and($before['/etc/nginx/modules-enabled/50-rateguru-brotli.conf'])->toBe('link ../modules-available/rateguru-brotli.conf');

        // Nothing refused: the switch holds, and nginx -t on the new binary
        // never met a module built for 1.18.0 — it would have refused it.
        unlink($host['state'].'/new-nginx-refuses');
        $switched = runHostNginx($host, 'apply');

        expect($switched['exit'])->toBe(0, $switched['output'])
            ->and(hostNginxInstalled($host))->toBe('nginx 1.30.9-1~jammy')
            ->and(glob($host['fs'].'/usr/lib/nginx/modules/ngx_http_brotli_*'))->toBe([])
            ->and(is_link($host['fs'].'/etc/nginx/modules-enabled/50-rateguru-brotli.conf'))->toBeFalse()
            ->and((string) file_get_contents($host['log'].'/brotli.log'))->toContain('--disable-unfit');
    } finally {
        removeScratchDir($host['root']);
    }
});

it('takes out any other module loader the new release cannot load, and a rollback puts it back', function (bool $refuses) {
    $host = hostNginxHost();
    file_put_contents($host['fs'].'/usr/lib/nginx/modules/ngx_http_operator_module.so', "built-for 1.18.0\n");
    file_put_contents($host['fs'].'/etc/nginx/modules-available/operator-module.conf', "load_module /usr/lib/nginx/modules/ngx_http_operator_module.so;\n");
    symlink('../modules-available/operator-module.conf', $host['fs'].'/etc/nginx/modules-enabled/60-operator-module.conf');
    if ($refuses) {
        touch($host['state'].'/new-nginx-refuses');
    }
    $before = hostNginxDigest($host);

    try {
        $run = runHostNginx($host, 'apply');

        expect($run['output'])->toContain('took out /etc/nginx/modules-enabled/60-operator-module.conf: nginx 1.30.9-1~jammy cannot load it (nginx: [emerg] module "/usr/lib/nginx/modules/ngx_http_operator_module.so" is not binary compatible')
            // Tried on the new binary in a configuration of its own.
            ->and((string) file_get_contents($host['log'].'/nginx.log'))->toContain('-t -q -c ');
        if ($refuses) {
            expect($run['exit'])->toBe(1, $run['output'])
                ->and(hostNginxDigest($host))->toBe($before);
        } else {
            expect($run['exit'])->toBe(0, $run['output'])
                ->and(is_link($host['fs'].'/etc/nginx/modules-enabled/60-operator-module.conf'))->toBeFalse()
                ->and(file_exists($host['fs'].'/etc/nginx/modules-available/operator-module.conf'))->toBeTrue();
        }
    } finally {
        removeScratchDir($host['root']);
    }
})->with([
    'the switch holds' => false,
    'the switch rolls back' => true,
]);

it('moves a host on another nginx.org release to the one this bundle resolved: drift for --check, one transaction for --apply', function (bool $refuses) {
    $host = hostNginxHost();

    try {
        expect(runHostNginx($host, 'apply')['exit'])->toBe(0);
        // What the bootstrap's brotli --apply then leaves: modules built for 1.30.9.
        hostNginxBrotli($host, '1.30.9');
        hostNginxResolve($host, '1.30.10-1~jammy');

        $check = runHostNginx($host, 'check');
        expect($check['exit'])->toBe(1, $check['output'])
            ->and($check['output'])->toMatch('/^  DRIFT +release +this bundle resolved 1\.30\.10-1~jammy, the host runs 1\.30\.9-1~jammy — --apply installs 1\.30\.10-1~jammy/m');

        if ($refuses) {
            file_put_contents($host['state'].'/new-nginx-refuses', '1.30.10-1~jammy');
        }
        $before = hostNginxDigest($host);
        $run = runHostNginx($host, 'apply');

        expect((string) file_get_contents($host['log'].'/apt.log'))->toContain('download -q nginx=1.30.9-1~jammy')
            ->and($run['output'])->toContain('brotli: BROTLI disabled');
        if ($refuses) {
            // 1.30.9 back, with its pin, repository and keyring as they were,
            // and the brotli built for it byte for byte.
            expect($run['exit'])->toBe(1, $run['output'])
                ->and($run['output'])->toContain('the host runs 1.30.9-1~jammy again, and every site answers as it did')
                ->and(hostNginxInstalled($host))->toBe('nginx 1.30.9-1~jammy')
                ->and(hostNginxDigest($host))->toBe($before);
        } else {
            expect($run['exit'])->toBe(0, $run['output'])
                ->and(hostNginxInstalled($host))->toBe('nginx 1.30.10-1~jammy')
                ->and((string) file_get_contents($host['fs'].'/etc/apt/preferences.d/rateguru-nginx-org'))->toContain("Pin: version 1.30.10-1~jammy\n")
                ->and(glob($host['fs'].'/usr/lib/nginx/modules/ngx_http_brotli_*'))->toBe([])
                ->and($run['output'])->toContain('HOST_NGINX nginx.org 1.30.10-1~jammy');
        }
    } finally {
        removeScratchDir($host['root']);
    }
})->with([
    'the upgrade holds' => false,
    'the upgrade rolls back' => true,
]);

it('holds every service with a policy of its own while packages change, and puts the host\'s own policy-rc.d back', function () {
    $host = hostNginxHost();
    // A policy that lets every action through: no hold at all.
    $own = "#!/bin/sh\n# the host's own\nexit 0\n";
    file_put_contents($host['fs'].'/usr/sbin/policy-rc.d', $own);
    chmod($host['fs'].'/usr/sbin/policy-rc.d', 0o755);

    try {
        $run = runHostNginx($host, 'apply');

        expect($run['exit'])->toBe(0, $run['output'])
            ->and(hostNginxHeldRuns($host))->not->toBeEmpty()
            ->and(array_filter(hostNginxHeldRuns($host), fn (string $policy): bool => ! str_contains($policy, 'install-host-nginx holds every service') || ! str_contains($policy, 'exit 101')))->toBe([])
            ->and((string) file_get_contents($host['fs'].'/usr/sbin/policy-rc.d'))->toBe($own)
            ->and(fileperms($host['fs'].'/usr/sbin/policy-rc.d') & 0o777)->toBe(0o755)
            ->and(file_exists($host['fs'].'/var/lib/rateguru-host-nginx/policy-rc.d.original'))->toBeFalse();

        // A run killed under the hold left it, and the host's own aside: verify
        // says so, and the next --apply puts the host's own back first.
        file_put_contents($host['fs'].'/var/lib/rateguru-host-nginx/policy-rc.d.original', $own);
        file_put_contents($host['fs'].'/usr/sbin/policy-rc.d', "#!/bin/sh\n# RateGuru — install-host-nginx holds every service while the nginx packages change.\nexit 101\n");
        $verify = runHostNginx($host, 'verify');
        expect($verify['exit'])->toBe(1, $verify['output'])
            ->and($verify['output'])->toMatch('/^  DRIFT +service-hold +\/usr\/sbin\/policy-rc\.d is still this installer\'s hold/m');

        $again = runHostNginx($host, 'apply');
        expect($again['exit'])->toBe(0, $again['output'])
            ->and($again['output'])->toContain('put back /usr/sbin/policy-rc.d: a stopped run had left its hold on every service in place')
            ->and((string) file_get_contents($host['fs'].'/usr/sbin/policy-rc.d'))->toBe($own)
            ->and(file_exists($host['fs'].'/var/lib/rateguru-host-nginx/policy-rc.d.original'))->toBeFalse();
    } finally {
        removeScratchDir($host['root']);
    }
});

it('rolls back like a failed step when a TERM arrives after the package change, and says CRITICAL when the way back fails too', function (bool $wayBackFails, int $exit, string $finding) {
    $host = hostNginxHost();
    hostNginxBrotli($host, '1.18.0');
    touch($host['state'].'/term-in-brotli');
    if ($wayBackFails) {
        touch($host['state'].'/debs-install-fail');
    }
    $before = hostNginxDigest($host);

    try {
        $run = runHostNginx($host, 'apply');

        expect($run['exit'])->toBe($exit, $run['output'])
            ->and($run['output'])->toContain('interrupted by SIGTERM during brotli — putting back what was there')
            ->and($run['output'])->toContain($finding)
            // A package change a signal cut short is finished before the way back.
            ->and((string) file_get_contents($host['log'].'/dpkg.log'))->toContain('dpkg --configure -a')
            ->and(file_exists($host['fs'].'/usr/sbin/policy-rc.d'))->toBeFalse();
        if (! $wayBackFails) {
            expect(hostNginxInstalled($host))->toContain('nginx-core 1.18.0-6ubuntu14.25')
                ->and(hostNginxDigest($host))->toBe($before);
        }
    } finally {
        removeScratchDir($host['root']);
    }
})->with([
    'the way back holds' => [false, 1, 'the host runs 1.18.0-6ubuntu14.25 again, and every site answers as it did'],
    'the way back fails too' => [true, 2, 'CRITICAL: the saved packages in /var/lib/rateguru-host-nginx/rollback could not be installed again'],
]);

it('keeps the host\'s own FastCGI files and log rotation through a switch, and adds Ubuntu\'s only where one is missing', function () {
    $host = hostNginxHost();
    $fastcgi = (string) file_get_contents($host['fs'].'/etc/nginx/fastcgi.conf')."fastcgi_param HTTP_PROXY \"\";\n";
    file_put_contents($host['fs'].'/etc/nginx/fastcgi.conf', $fastcgi);
    $php = "# the host's own\nfastcgi_split_path_info ^(.+?\\.php)(/.*)$;\n";
    file_put_contents($host['fs'].'/etc/nginx/snippets/fastcgi-php.conf', $php);
    // Ubuntu's log rotation, changed on the host: the package change keeps it.
    touch($host['state'].'/package-keeps-logrotate');
    $rotation = (string) file_get_contents($host['fs'].'/etc/logrotate.d/nginx');

    try {
        $run = runHostNginx($host, 'apply');

        expect($run['exit'])->toBe(0, $run['output'])
            ->and((string) file_get_contents($host['fs'].'/etc/nginx/fastcgi.conf'))->toBe($fastcgi)
            ->and((string) file_get_contents($host['fs'].'/etc/nginx/snippets/fastcgi-php.conf'))->toBe($php)
            ->and((string) file_get_contents($host['fs'].'/etc/logrotate.d/nginx'))->toBe($rotation)
            ->and($run['output'])->toMatch('/^  PASS +fastcgi\.conf +\/etc\/nginx\/fastcgi\.conf \(the host\'s own, kept as it is\)/m')
            // Kept, but no longer able to reopen the logs: said, not overwritten.
            ->and($run['output'])->toMatch('/^  WARN +logrotate +\/etc\/logrotate\.d\/nginx reopens the logs through invoke-rc\.d nginx rotate/m');

        // Missing ones are drift, and only they are written.
        unlink($host['fs'].'/etc/nginx/snippets/fastcgi-php.conf');
        unlink($host['fs'].'/etc/logrotate.d/nginx');
        $verify = runHostNginx($host, 'verify');
        expect($verify['exit'])->toBe(1, $verify['output'])
            ->and($verify['output'])->toMatch('/^  DRIFT +fastcgi-php\.conf +\/etc\/nginx\/snippets\/fastcgi-php\.conf is missing/m')
            ->and($verify['output'])->toMatch('/^  DRIFT +logrotate +\/etc\/logrotate\.d\/nginx is missing/m');

        $again = runHostNginx($host, 'apply');
        expect($again['exit'])->toBe(0, $again['output'])
            ->and((string) file_get_contents($host['fs'].'/etc/nginx/snippets/fastcgi-php.conf'))->toBe((string) file_get_contents(base_path('infrastructure/config/nginx-org/host-layout/fastcgi-php.conf')))
            ->and((string) file_get_contents($host['fs'].'/etc/logrotate.d/nginx'))->toBe((string) file_get_contents(base_path('infrastructure/config/nginx-org/host-layout/logrotate')))
            ->and((string) file_get_contents($host['fs'].'/etc/nginx/fastcgi.conf'))->toBe($fastcgi);
    } finally {
        removeScratchDir($host['root']);
    }
});

it('keeps the last change\'s way back until the next one is prepared whole, and a refused preparation leaves it as it was', function () {
    $host = hostNginxHost();

    try {
        expect(runHostNginx($host, 'apply')['exit'])->toBe(0);
        $link = $host['fs'].'/var/lib/rateguru-host-nginx/rollback';
        $before = hostNginxTree($link);
        expect(is_link($link))->toBeTrue()
            ->and(array_keys($before))->toContain('/debs/nginx-core_1.18.0-6ubuntu14.25_amd64.deb', '/etc-nginx.tar');

        // The next change cannot download what its own way back needs.
        hostNginxResolve($host, '1.30.10-1~jammy');
        touch($host['state'].'/download-fail');
        $refused = runHostNginx($host, 'apply');

        expect($refused['exit'])->not->toBe(0)
            ->and($refused['output'])->toContain('the packages a failure would put back cannot be downloaded')
            ->and(hostNginxInstalled($host))->toBe('nginx 1.30.9-1~jammy')
            ->and(hostNginxTree($link))->toBe($before)
            // Nothing half-prepared stays beside it.
            ->and(glob($host['fs'].'/var/lib/rateguru-host-nginx/rollback.*'))->toBe([dirname($link).'/'.readlink($link)]);

        // Prepared whole, the next one takes its place, and the last one goes.
        unlink($host['state'].'/download-fail');
        expect(runHostNginx($host, 'apply')['exit'])->toBe(0)
            ->and(array_keys(hostNginxTree($link)))->toContain('/debs/nginx_1.30.9-1~jammy_amd64.deb')
            ->and(glob($host['fs'].'/var/lib/rateguru-host-nginx/rollback.*'))->toBe([dirname($link).'/'.readlink($link)]);
    } finally {
        removeScratchDir($host['root']);
    }
});

it('takes out the links to the removed module packages when the removal of leftovers rolls back, so nginx -t passes after it', function () {
    $host = hostNginxHost(['installed' => '1.30.9-1~jammy', 'release' => '1.30.9-1~jammy', 'leftovers' => true]);
    // The removal itself succeeds; the reload after it does not.
    touch($host['state'].'/reload-fail');

    try {
        $run = runHostNginx($host, 'apply');

        expect($run['exit'])->toBe(1, $run['output'])
            ->and($run['output'])->toContain('nginx did not reload — putting back what was there')
            ->and($run['output'])->toContain("but for the links to Ubuntu's leftover packages, which stay removed")
            ->and($run['output'])->not->toContain('CRITICAL')
            ->and(is_link($host['fs'].'/etc/nginx/modules-enabled/50-mod-stream.conf'))->toBeFalse()
            ->and(hostNginxInstalled($host))->toBe('nginx 1.30.9-1~jammy');
    } finally {
        removeScratchDir($host['root']);
    }
});

it('holds a release of the mainline branch to be no release of the stable one', function () {
    // 1.31.0 is above the minimum, but an odd minor number is mainline.
    $host = hostNginxHost(['installed' => '1.31.0-1~jammy', 'offered' => ['1.31.0-1~jammy'], 'release' => false]);

    try {
        $verify = runHostNginx($host, 'verify');
        expect($verify['exit'])->toBe(1, $verify['output'])
            ->and($verify['output'])->toMatch("/^  FAIL +nginx +nginx\\.org's 1\\.31\\.0-1~jammy, of the mainline branch \\(an odd minor number\\), not stable/m");

        // With no release in the bundle, it is not one the host may keep.
        @unlink($host['log'].'/apt.log');
        $apply = runHostNginx($host, 'apply');
        expect($apply['exit'])->not->toBe(0)
            ->and($apply['output'])->toContain('the host runs no nginx.org release of the stable branch at or above 1.30.9')
            ->and(file_exists($host['log'].'/apt.log'))->toBeFalse();

        // Nor one a bundle may name.
        hostNginxResolve($host, '1.31.0-1~jammy');
        expect(runHostNginx($host, 'apply')['output'])->toContain('names nginx 1.31.0, of the mainline branch (an odd minor number), not stable');
    } finally {
        removeScratchDir($host['root']);
    }

    expect(hostNginxPick(hostNginxIndex([['nginx', '1.30.10-1~jammy'], ['nginx', '1.31.0-1~jammy']]))['out'])->toBe('1.30.10-1~jammy');
});

it('passes with a WARN, keeping a stable release at or above the minimum, when the runner resolved no release', function () {
    $host = hostNginxHost();

    try {
        expect(runHostNginx($host, 'apply')['exit'])->toBe(0);
        unlink($host['release']);
        $verify = runHostNginx($host, 'verify');

        expect($verify['exit'])->toBe(0, $verify['output'])
            ->and($verify['output'])->toMatch("/^  WARN +release +this bundle resolved no release \\(the preparation's warning says why\\): the host keeps nginx\\.org's 1\\.30\\.9-1~jammy/m")
            ->and($verify['output'])->toContain('HOST_NGINX nginx.org 1.30.9-1~jammy');
    } finally {
        removeScratchDir($host['root']);
    }
});

it('puts a hold a stopped run left back before anything can refuse', function () {
    $own = "#!/bin/sh\n# the host's own\nexit 0\n";
    $host = hostNginxHost(['release' => false]);
    mkdir($host['fs'].'/var/lib/rateguru-host-nginx', 0o755, true);
    file_put_contents($host['fs'].'/var/lib/rateguru-host-nginx/policy-rc.d.original', $own);
    file_put_contents($host['fs'].'/usr/sbin/policy-rc.d', "#!/bin/sh\n# RateGuru — install-host-nginx holds every service while the nginx packages change.\nexit 101\n");

    try {
        // A host on Ubuntu's nginx and a bundle with no release: refused.
        $run = runHostNginx($host, 'apply');

        expect($run['exit'])->not->toBe(0)
            ->and($run['output'])->toContain('this bundle resolved no release')
            ->and((string) file_get_contents($host['fs'].'/usr/sbin/policy-rc.d'))->toBe($own)
            ->and(file_exists($host['fs'].'/var/lib/rateguru-host-nginx/policy-rc.d.original'))->toBeFalse();
    } finally {
        removeScratchDir($host['root']);
    }
});

it('refuses a run that is not root before any apt call or file change', function (string $mode) {
    $host = hostNginxHost();
    $before = hostNginxDigest($host);

    try {
        $run = runHostNginx($host, $mode, ['RATEGURU_HOSTNGINX_EUID' => '1000']);

        expect($run['exit'])->toBe(1, $run['output'])
            ->and($run['output'])->toContain("--{$mode} must run as root")
            ->and(file_exists($host['log'].'/apt.log'))->toBeFalse()
            ->and(file_exists($host['log'].'/nginx.log'))->toBeFalse()
            ->and(hostNginxDigest($host))->toBe($before)
            ->and(file_exists($host['fs'].'/var/lib/rateguru-host-nginx'))->toBeFalse();
    } finally {
        removeScratchDir($host['root']);
    }
})->with(['apply', 'check', 'verify']);

it('keeps a conf.d/default.conf of the host\'s own, and takes out nginx.org\'s unchanged one only inside a transaction', function () {
    $host = hostNginxHost();
    $own = "server {\n    listen 8090;\n    server_name operator.test;\n}\n";
    file_put_contents($host['fs'].'/etc/nginx/conf.d/default.conf', $own);

    try {
        $run = runHostNginx($host, 'apply');

        expect($run['exit'])->toBe(0, $run['output'])
            ->and((string) file_get_contents($host['fs'].'/etc/nginx/conf.d/default.conf'))->toBe($own)
            ->and($run['output'])->toMatch("/^  PASS +package-default-site +\\/etc\\/nginx\\/conf\\.d\\/default\\.conf is the host's own, kept as it is/m");

        // nginx.org's own, byte for byte as it shipped: drift, taken out in a transaction of its own.
        copy($host['state'].'/package-default.conf', $host['fs'].'/etc/nginx/conf.d/default.conf');
        $link = $host['fs'].'/var/lib/rateguru-host-nginx/rollback';
        $before = readlink($link);
        $verify = runHostNginx($host, 'verify');
        expect($verify['exit'])->toBe(1)
            ->and($verify['output'])->toMatch("/^  DRIFT +package-default-site +\\/etc\\/nginx\\/conf\\.d\\/default\\.conf is nginx\\.org's own default site, unchanged/m");

        $again = runHostNginx($host, 'apply');
        expect($again['exit'])->toBe(0, $again['output'])
            ->and($again['output'])->toContain('saved what a failure puts back in /var/lib/rateguru-host-nginx/rollback')
            ->and($again['output'])->toContain("removed /etc/nginx/conf.d/default.conf, nginx.org's own default site, unchanged")
            ->and(file_exists($host['fs'].'/etc/nginx/conf.d/default.conf'))->toBeFalse()
            ->and(readlink($link))->not->toBe($before)
            ->and(file_exists($host['fs'].'/var/lib/rateguru-host-nginx/rollback/etc-nginx.tar'))->toBeTrue();
    } finally {
        removeScratchDir($host['root']);
    }
});

it('never overwrites an nginx.conf of the host\'s own, even one that says user nginx, and replaces nginx.org\'s unchanged one only inside a transaction', function () {
    $host = hostNginxHost();

    try {
        expect(runHostNginx($host, 'apply')['exit'])->toBe(0);

        // Changed by a person, and still with nginx.org's user line.
        $own = "user nginx;\nworker_processes 2;\nevents {\n}\nhttp {\n    include /etc/nginx/sites-enabled/*;\n}\n";
        file_put_contents($host['fs'].'/etc/nginx/nginx.conf', $own);
        $kept = runHostNginx($host, 'apply');

        expect((string) file_get_contents($host['fs'].'/etc/nginx/nginx.conf'))->toBe($own)
            ->and($kept['output'])->toMatch("/^  DRIFT +nginx\\.conf +\\/etc\\/nginx\\/nginx\\.conf is the host's own and not of Ubuntu's shape .* --apply never replaces it: change it by hand/m")
            // Drift for a person: the slice does not pass.
            ->and($kept['exit'])->toBe(1);

        // nginx.org's own, unchanged: Ubuntu's in its place, in a transaction.
        copy($host['state'].'/package-nginx.conf', $host['fs'].'/etc/nginx/nginx.conf');
        $replaced = runHostNginx($host, 'apply');
        expect($replaced['exit'])->toBe(0, $replaced['output'])
            ->and($replaced['output'])->toContain('saved what a failure puts back')
            ->and((string) file_get_contents($host['fs'].'/etc/nginx/nginx.conf'))->toBe((string) file_get_contents(base_path('infrastructure/config/nginx-org/host-layout/nginx.conf')));
    } finally {
        removeScratchDir($host['root']);
    }
});

it('asks each server where nginx listens for it: names as nginx reads them, port 80 when no listen is given, and nothing over IPv4 for IPv6 or QUIC alone', function () {
    $host = hostNginxHost();
    file_put_contents($host['state'].'/nginx-T', implode("\n", [
        '# configuration file /etc/nginx/nginx.conf:',
        'http {',
        '    include /etc/nginx/sites-enabled/*;',
        '}',
        '# configuration file /etc/nginx/sites-enabled/site:',
        'server {',
        // nginx undoes a backslash before a quote or a backslash only; any other stays part of the name.
        '    server_name "quoted.test" \'single.test\' "esc\\"aped.test" kept\\.slash.test .dotted.test "" _;',
        '}',
        'server { listen [::]:8081; server_name v6only.test; }',
        'server { listen 443 quic reuseport; server_name quiconly.test; }',
        'server { listen [::]:8082 ipv6only=off; server_name dual.test; }',
        'server { listen localhost:8083; server_name local.test; }',
        'server { listen 8443 ssl; listen [::]:8443 ssl; server_name "~^www\\d+\\.x$" both.test; }',
        '# configuration file /etc/nginx/snippets/other.conf:',
        'server { listen 9000; server_name not-at-http-level.test; }',
        '',
    ]));

    try {
        $run = runHostNginx($host, 'apply');
        $asked = (string) file_get_contents($host['log'].'/curl.log');

        expect($run['exit'])->toBe(0, $run['output'])
            ->and($asked)->toContain('--resolve quoted.test:80:127.0.0.1 http://quoted.test:80/')
            ->toContain('--resolve single.test:80:127.0.0.1 http://single.test:80/')
            ->toContain('--resolve esc"aped.test:80:127.0.0.1 http://esc"aped.test:80/')
            ->toContain('--resolve kept\\.slash.test:80:127.0.0.1 http://kept\\.slash.test:80/')
            ->toContain('--resolve dotted.test:80:127.0.0.1 http://dotted.test:80/')
            ->toContain('--resolve rateguru-unlisted-name.invalid:80:127.0.0.1 http://rateguru-unlisted-name.invalid:80/')
            ->toContain('--resolve dual.test:8082:127.0.0.1 http://dual.test:8082/')
            ->toContain('--resolve local.test:8083:127.0.0.1 http://local.test:8083/')
            ->toContain('--resolve both.test:8443:127.0.0.1 https://both.test:8443/')
            ->not->toContain('"quoted.test"')
            ->not->toContain('v6only.test')
            ->not->toContain('quiconly.test')
            ->not->toContain('www\\d')
            ->not->toContain('not-at-http-level.test')
            ->and(file_get_contents($host['fs'].'/var/lib/rateguru-host-nginx/answers-before'))->toContain("127.0.0.1 80 http quoted.test 200\n");
    } finally {
        removeScratchDir($host['root']);
    }
});

it('is a slice of Prepare Host, after the base runtime and before anything writes a site', function () {
    $prepare = (string) file_get_contents(base_path('infrastructure/scripts/prepare-host'));

    expect($prepare)->toContain('SLICE_IDS=(runtime host-nginx host-prerequisites bootstrap target-prerequisites database live-updates)')
        // A recovered host meets the same minimum.
        ->and($prepare)->toContain('SLICE_IDS=(runtime host-nginx host-prerequisites bootstrap target-prerequisites database)')
        ->and($prepare)->toContain('HOST_NGINX_INSTALLER_BIN="$(gated_default RATEGURU_PREPAREHOST_HOST_NGINX_INSTALLER_BIN "${SCRIPT_DIR}/install-host-nginx")"');

    // The release is resolved on the runner before the brotli build, which builds for it.
    $steps = array_column(Yaml::parseFile(base_path('.github/actions/prepare-rateguru-host/action.yml'))['runs']['steps'], 'name');
    $resolve = array_search("Resolve the host's Nginx release", $steps, true);
    expect($resolve)->not->toBeFalse()
        ->and(array_search('Build the Nginx brotli modules', $steps, true))->toBeGreaterThan($resolve);

    // CI's real Nginx is switched by the installer itself, never by a copy of its steps.
    $ci = Yaml::parseFile(base_path('.github/workflows/ci.yml'));
    $install = collect($ci['jobs']['public-http-real-nginx']['steps'])->firstWhere('name', 'Install Nginx, its service stopped');
    expect($install['run'])->toContain('infrastructure/scripts/install-host-nginx --apply')
        ->toContain('infrastructure/scripts/nginx-org-release --resolve')
        ->not->toContain('rsync')
        ->not->toContain('policy-rc.d');
});
