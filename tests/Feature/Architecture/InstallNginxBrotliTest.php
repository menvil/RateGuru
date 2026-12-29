<?php

use Symfony\Component\Process\Process;

/**
 * Brotli for the host's Nginx: install-nginx-brotli, which enables the modules
 * the prepare action built only where they fit the nginx the host runs, and
 * the recipe that builds them, build-nginx-brotli beside that action.
 *
 * Every installer test runs the REAL installer against a simulated host: nginx
 * and systemctl are stand-ins. The nginx stand-in reports the version the test
 * gives it, and its -t reads the load configuration the way the real one does
 * and fails where the real one would — a module file missing or built for
 * another version, a `brotli` directive with no module loaded, or a refusal
 * the test asks for. That the real Ubuntu 22.04 nginx loads the built modules,
 * answers brotli, and maps a new build's file after a reload is what the build
 * proves before a module leaves its container, and what the rehearsal in
 * infrastructure/runbooks/bootstrap-host.md ("Nginx brotli") showed.
 */
const NGINX_BROTLI_CONFIG = [
    '/etc/nginx/modules-available/rateguru-brotli.conf',
    '/etc/nginx/conf.d/rateguru-brotli.conf',
];

const NGINX_BROTLI_LOAD_CONF = '/etc/nginx/modules-available/rateguru-brotli.conf';

const NGINX_BROTLI_HTTP_CONF = '/etc/nginx/conf.d/rateguru-brotli.conf';

const NGINX_BROTLI_LINK = '/etc/nginx/modules-enabled/50-rateguru-brotli.conf';

const NGINX_BROTLI_STATE = '/var/lib/rateguru-nginx-brotli/state.json';

const NGINX_BROTLI_MODULES = ['ngx_http_brotli_filter_module', 'ngx_http_brotli_static_module'];

/**
 * A simulated host: the release's nginx directories, a running nginx of the
 * given version, and a bundle carrying modules built for `bundle` (false: no
 * modules in the bundle at all).
 *
 * @param  array{nginx?: string, bundle?: string|false, compat?: bool, active?: bool}  $options
 */
function nginxBrotliHost(array $options = []): array
{
    $root = makeScratchDir('nginx-brotli', [
        '', '/fs/usr/lib/nginx/modules', '/fs/etc/nginx/modules-available', '/fs/etc/nginx/modules-enabled',
        '/fs/etc/nginx/conf.d', '/bin', '/state', '/log', '/bundle',
    ]);

    file_put_contents($root.'/state/nginx-version', ($options['nginx'] ?? '1.18.0')."\n");
    file_put_contents($root.'/state/nginx-package', '1.18.0-6ubuntu14.25');
    if (! ($options['compat'] ?? true)) {
        touch($root.'/state/no-compat');
    }
    if ($options['active'] ?? true) {
        touch($root.'/state/nginx-active');
        mkdir($root.'/fs/run', 0o755, true);
        mkdir($root.'/fs/proc/4242', 0o755, true);
        file_put_contents($root.'/fs/run/nginx.pid', "4242\n");
        file_put_contents($root.'/fs/proc/4242/cmdline', "nginx: master process /usr/sbin/nginx\0");
        file_put_contents($root.'/fs/proc/4242/maps', "55d0c0000000-55d0c0100000 r-xp 00000000 08:01 1 /usr/sbin/nginx\n");
    }

    $host = ['root' => $root, 'fs' => $root.'/fs', 'state' => $root.'/state', 'log' => $root.'/log', 'bin' => $root.'/bin', 'bundle' => $root.'/bundle/nginx-brotli'];

    if (($options['bundle'] ?? '1.18.0') !== false) {
        nginxBrotliBundle($host, $options['bundle'] ?? '1.18.0');
    }

    $stubs = [
        // The release's nginx: its version, its configure flags, and a -t that
        // loads what the load configuration names, and refuses what the real
        // one refuses.
        'nginx' => <<<'SH'
            #!/bin/bash
            echo "nginx $*" >> "$LOG/nginx.log"
            version="$(cat "$STATE/nginx-version")"
            case "$1" in
                -v) echo "nginx version: nginx/${version} (Ubuntu)" >&2 ;;
                -V) echo "nginx version: nginx/${version} (Ubuntu)" >&2
                    if [[ -f "$STATE/no-compat" ]]; then
                        echo "configure arguments: --with-cc-opt='-O2' --prefix=/usr/share/nginx --with-pcre-jit" >&2
                    else
                        echo "configure arguments: --with-cc-opt='-O2' --prefix=/usr/share/nginx --with-compat --with-pcre-jit" >&2
                    fi ;;
                -t) link="$FS/etc/nginx/modules-enabled/50-rateguru-brotli.conf"
                    [[ -f "$STATE/nginx-t-slow" && -L "$link" ]] && sleep 2
                    if [[ -L "$link" ]]; then
                        conf="$FS$(readlink "$link")"
                        [[ -f "$conf" ]] || { echo "nginx: [emerg] open() \"$(readlink "$link")\" failed (2: No such file or directory)" >&2; exit 1; }
                        # A module that crashes nginx -t while it loads — after
                        # nginx has said something about another file — or one
                        # that fails it without an error line.
                        [[ -f "$STATE/nginx-t-crash-brotli" ]] && { echo "nginx: [alert] could not open error log file: open() \"/var/log/nginx/error.log\" failed (13: Permission denied)" >&2; kill -SEGV $$; }
                        [[ -f "$STATE/nginx-t-silent-brotli" ]] && exit 1
                        [[ -f "$STATE/nginx-t-refuse-brotli" ]] && { echo "nginx: [emerg] module \"/usr/lib/nginx/modules/ngx_http_brotli_filter_module.so\" is not binary compatible in /etc/nginx/modules-enabled/50-rateguru-brotli.conf:5" >&2; echo "nginx: configuration file /etc/nginx/nginx.conf test failed" >&2; exit 1; }
                        while read -r module; do
                            grep -q "built for nginx ${version}\$" "$FS$module" 2>/dev/null \
                                || { echo "nginx: [emerg] dlopen() \"$module\" failed, or it is not built for nginx ${version}" >&2; exit 1; }
                        done < <(sed -n 's/^load_module \(.*\);$/\1/p' "$conf")
                        grep -q '^brotli invalid;' "$FS/etc/nginx/conf.d/rateguru-brotli.conf" 2>/dev/null \
                            && { echo "nginx: [emerg] invalid value \"invalid\" in /etc/nginx/conf.d/rateguru-brotli.conf:7" >&2; exit 1; }
                    elif [[ -f "$FS/etc/nginx/conf.d/rateguru-brotli.conf" ]]; then
                        echo "nginx: [emerg] unknown directive \"brotli\" in /etc/nginx/conf.d/rateguru-brotli.conf:7" >&2; exit 1
                    fi
                    # A failure that is nobody's but a site's own.
                    [[ -f "$STATE/nginx-t-fail" ]] && { echo "nginx: [emerg] unexpected \"}\" in /etc/nginx/sites-enabled/someone-else:9" >&2; exit 1; }
                    echo "nginx: configuration file /etc/nginx/nginx.conf test is successful" >&2 ;;
                *)  exit 64 ;;
            esac
            SH,
        // The package the nginx binary comes from, and its version.
        'dpkg-query' => <<<'SH'
            #!/bin/bash
            case "$1" in
                -S) echo "nginx-core: $2" ;;
                -W) [[ "${@: -1}" == nginx-core ]] && cat "$STATE/nginx-package" ;;
                *) exit 64 ;;
            esac
            SH,
        // A reload records which module files were on the host when nginx took it.
        'systemctl' => <<<'SH'
            #!/bin/bash
            echo "systemctl $*" >> "$LOG/systemctl.log"
            case "$1" in
                is-active) [[ -f "$STATE/systemctl-unreachable" ]] && { echo "Failed to connect to bus: No such file or directory" >&2; exit 1; }
                    if [[ -f "$STATE/nginx-active" ]]; then echo active; else echo inactive; exit 3; fi ;;
                reload) [[ -f "$STATE/reload-fail" ]] && exit 1
                    { echo "reload:"; ls "$FS/usr/lib/nginx/modules"; } >> "$LOG/at-reload.log"
                    # A master that refuses the new cycle keeps the old one.
                    [[ -f "$STATE/reload-ignored" ]] && exit 0
                    link="$FS/etc/nginx/modules-enabled/50-rateguru-brotli.conf"
                    { echo "55d0c0000000-55d0c0100000 r-xp 00000000 08:01 1 /usr/sbin/nginx"
                      if [[ -L "$link" ]]; then sed -n 's/^load_module \(.*\);$/7f0000000000-7f0000100000 r-xp 00000000 08:01 2 \1/p' "$FS$(readlink "$link")"; fi
                    } > "$FS/proc/4242/maps" ;;
                *) exit 64 ;;
            esac
            SH,
    ];

    foreach ($stubs as $name => $body) {
        file_put_contents($root.'/bin/'.$name, preg_replace('/^ {4}/m', '', $body)."\n");
        chmod($root.'/bin/'.$name, 0o755);
    }

    return $host;
}

/** The bundle a preparation's build would have produced: two modules for VERSION and their manifest. */
function nginxBrotliBundle(array $host, string $version, string $build = 'one'): void
{
    removeScratchDir($host['bundle']);
    mkdir($host['bundle'], 0o755, true);

    $modules = [];
    foreach (NGINX_BROTLI_MODULES as $name) {
        file_put_contents($host['bundle']."/{$name}.so", "ELF {$name}, build {$build}, built for nginx {$version}\n");
        $modules["{$name}.so"] = hash_file('sha256', $host['bundle']."/{$name}.so");
    }

    file_put_contents($host['bundle'].'/manifest.json', json_encode([
        'schema_version' => 1,
        'nginx_version' => $version,
        'nginx_package' => $version.'-6ubuntu14.25',
        'ngx_brotli_commit' => str_repeat('a', 40),
        'brotli_commit' => str_repeat('b', 40),
        'modules' => $modules,
    ], JSON_PRETTY_PRINT)."\n");
}

/** Where a module of the bundle as it stands now is installed: named after its SHA-256. */
function nginxBrotliModulePath(array $host, string $name): string
{
    return '/usr/lib/nginx/modules/'.$name.'-'.substr(hash_file('sha256', $host['bundle']."/{$name}.so"), 0, 12).'.so';
}

/** @return list<string> every brotli module file on the simulated host, of any build */
function nginxBrotliModuleFiles(array $host): array
{
    return array_map(
        static fn (string $path): string => substr($path, strlen($host['fs'])),
        glob($host['fs'].'/usr/lib/nginx/modules/ngx_http_brotli_*_module-*.so') ?: [],
    );
}

/** @return array{int, string} */
function nginxBrotliProcess(array $host, string $mode, array $env = []): Process
{
    return new Process([base_path('infrastructure/scripts/install-nginx-brotli'), '--'.$mode], null, [
        'RATEGURU_ALLOW_TEST_OVERRIDES' => 'true',
        'RATEGURU_NGINXBROTLI_EUID' => '0',
        'RATEGURU_NGINXBROTLI_FS_ROOT' => $host['fs'],
        'RATEGURU_NGINXBROTLI_BUNDLE_DIR' => $host['bundle'],
        'RATEGURU_NGINXBROTLI_NGINX_BIN' => $host['bin'].'/nginx',
        'RATEGURU_NGINXBROTLI_SYSTEMCTL_BIN' => $host['bin'].'/systemctl',
        'RATEGURU_NGINXBROTLI_DPKG_QUERY_BIN' => $host['bin'].'/dpkg-query',
        'RATEGURU_NGINXBROTLI_FILE_OWNER' => posix_getpwuid(posix_geteuid())['name'],
        'RATEGURU_NGINXBROTLI_FILE_GROUP' => posix_getgrgid(posix_getegid())['name'],
        'RATEGURU_NGINXBROTLI_ACTIVATION_WAIT' => '1',
        'STATE' => $host['state'],
        'LOG' => $host['log'],
        'FS' => $host['fs'],
        'PATH' => getenv('PATH'),
        ...$env,
    ], null, 60);
}

/** @return array{int, string} */
function nginxBrotliRun(array $host, string $mode, array $env = []): array
{
    $process = nginxBrotliProcess($host, $mode, $env);
    $process->run();

    return [$process->getExitCode(), $process->getOutput().$process->getErrorOutput()];
}

function nginxBrotliLog(array $host, string $name): string
{
    return is_file($host['log'].'/'.$name) ? (string) file_get_contents($host['log'].'/'.$name) : '';
}

/** @return array<string, mixed>|null */
function nginxBrotliState(array $host): ?array
{
    $path = $host['fs'].NGINX_BROTLI_STATE;

    return is_file($path) ? json_decode((string) file_get_contents($path), true) : null;
}

/** Every brotli path present on the simulated host. */
function nginxBrotliInstalled(array $host): array
{
    return [
        ...array_values(array_filter(
            [...NGINX_BROTLI_CONFIG, NGINX_BROTLI_LINK],
            static fn (string $path): bool => file_exists($host['fs'].$path) || is_link($host['fs'].$path),
        )),
        ...nginxBrotliModuleFiles($host),
    ];
}

/**
 * Every file and link under the simulated host's root: its path, and its
 * content, link target and mode — what an apply that failed must leave exactly
 * as it found.
 *
 * @return array<string, string>
 */
function nginxBrotliSnapshot(array $host): array
{
    $snapshot = [];
    $tree = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($host['fs'], FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::SELF_FIRST);

    foreach ($tree as $entry) {
        $path = substr($entry->getPathname(), strlen($host['fs']));
        $snapshot[$path] = match (true) {
            $entry->isLink() => 'link '.readlink($entry->getPathname()),
            $entry->isDir() => 'dir',
            default => 'file '.decoct(fileperms($entry->getPathname()) & 0o777).' '.hash_file('sha256', $entry->getPathname()),
        };
    }

    ksort($snapshot);

    return $snapshot;
}

afterEach(function () {
    foreach ($this->nginxBrotliHosts ?? [] as $host) {
        @chmod($host['fs'].'/var/lib/rateguru-nginx-brotli', 0o755);
        @chmod($host['fs'].'/etc/nginx/modules-available', 0o755);
        removeScratchDir($host['root']);
    }
});

// =============================================================================
// ENABLED
// =============================================================================

it('installs each module under its build\'s name, loads them through modules-enabled, turns brotli on for every site and reloads nginx once', function () {
    $host = $this->nginxBrotliHosts[] = nginxBrotliHost();

    [$status, $output] = nginxBrotliRun($host, 'apply');

    expect($status)->toBe(0, $output)
        ->and($output)->toContain('BROTLI enabled — nginx 1.18.0 answers brotli');

    // The modules, byte for byte what the bundle carries, each named after
    // the first twelve hex digits of its SHA-256, beside the release's own.
    $load = (string) file_get_contents($host['fs'].NGINX_BROTLI_LOAD_CONF);
    foreach (NGINX_BROTLI_MODULES as $name) {
        $path = nginxBrotliModulePath($host, $name);
        expect($path)->toMatch('#^/usr/lib/nginx/modules/'.$name.'-[0-9a-f]{12}\.so$#')
            ->and(file_get_contents($host['fs'].$path))->toBe(file_get_contents($host['bundle']."/{$name}.so"))
            ->and(decoct(fileperms($host['fs'].$path) & 0o777))->toBe('644')
            ->and($load)->toContain("load_module {$path};\n");
    }
    expect(nginxBrotliModuleFiles($host))->toHaveCount(2);

    // Loaded the way the release loads its own modules: a configuration in
    // modules-available, linked from modules-enabled.
    expect(is_link($host['fs'].NGINX_BROTLI_LINK))->toBeTrue()
        ->and(readlink($host['fs'].NGINX_BROTLI_LINK))->toBe(NGINX_BROTLI_LOAD_CONF);

    // gzip's level, threshold and types; brotli_static off.
    $http = (string) file_get_contents($host['fs'].NGINX_BROTLI_HTTP_CONF);
    expect($http)->toContain("\nbrotli on;\n")
        ->toContain("\nbrotli_comp_level 5;\n")
        ->toContain("\nbrotli_min_length 1024;\n")
        ->toContain("\nbrotli_types text/css text/plain text/xml text/javascript application/javascript application/json application/xml image/svg+xml;\n")
        ->toContain("\nbrotli_static off;\n");

    foreach ([...NGINX_BROTLI_CONFIG, NGINX_BROTLI_STATE] as $path) {
        expect(decoct(fileperms($host['fs'].$path) & 0o777))->toBe('644', $path);
    }

    $manifest = json_decode((string) file_get_contents($host['bundle'].'/manifest.json'), true);
    expect(nginxBrotliState($host))->toBe(['state' => 'enabled', 'nginx_version' => '1.18.0', 'modules' => $manifest['modules']]);

    // nginx -t before the reload, and exactly one reload — never a start or a restart.
    $systemctl = nginxBrotliLog($host, 'systemctl.log');
    expect(nginxBrotliLog($host, 'nginx.log'))->toContain('nginx -t')
        ->and(substr_count($systemctl, 'systemctl reload nginx'))->toBe(1)
        ->and($systemctl)->not->toContain('start')->not->toContain('restart');

    [$status, $output] = nginxBrotliRun($host, 'verify');
    expect($status)->toBe(0, $output)
        ->and($output)->toContain('BROTLI enabled')
        ->and($output)->toContain('drift=0');
});

it('changes nothing and reloads nothing on a second --apply of the same build', function () {
    $host = $this->nginxBrotliHosts[] = nginxBrotliHost();
    [$status] = nginxBrotliRun($host, 'apply');
    expect($status)->toBe(0);
    $before = nginxBrotliSnapshot($host);

    // The same pins build the same bytes, whose manifest may still differ in
    // what it says about the build: the host is judged by the modules.
    $manifest = json_decode((string) file_get_contents($host['bundle'].'/manifest.json'), true);
    file_put_contents($host['bundle'].'/manifest.json', json_encode([...$manifest, 'nginx_package' => '1.18.0-6ubuntu14.26']));

    [$status, $output] = nginxBrotliRun($host, 'apply');

    expect($status)->toBe(0, $output)
        ->and($output)->toContain('brotli is already as this bundle leaves it — nothing changed, nothing reloaded')
        ->and(substr_count(nginxBrotliLog($host, 'systemctl.log'), 'systemctl reload nginx'))->toBe(1)
        ->and(nginxBrotliSnapshot($host))->toBe($before);
});

it('installs a new build under its own names, reloads nginx onto it, and only then removes the build nginx ran before', function () {
    $host = $this->nginxBrotliHosts[] = nginxBrotliHost();
    [$status] = nginxBrotliRun($host, 'apply');
    expect($status)->toBe(0);
    $one = array_map(static fn (string $name): string => nginxBrotliModulePath($host, $name), NGINX_BROTLI_MODULES);

    nginxBrotliBundle($host, '1.18.0', 'two');
    $two = array_map(static fn (string $name): string => nginxBrotliModulePath($host, $name), NGINX_BROTLI_MODULES);
    expect(array_intersect($one, $two))->toBe([]);

    [$status, $output] = nginxBrotliRun($host, 'verify');
    expect($status)->not->toBe(0)
        ->and($output)->toContain('MISSING  '.$two[0])
        ->and($output)->toContain('DRIFT    '.$one[0]);

    [$status, $output] = nginxBrotliRun($host, 'apply');

    expect($status)->toBe(0, $output)
        ->and(substr_count(nginxBrotliLog($host, 'systemctl.log'), 'systemctl reload nginx'))->toBe(2);

    // The load configuration names the new files — a reload loads them, which
    // it would never do for a new build under an old name.
    $load = (string) file_get_contents($host['fs'].NGINX_BROTLI_LOAD_CONF);
    foreach ($two as $path) {
        expect($load)->toContain("load_module {$path};")
            ->and((string) file_get_contents($host['fs'].$path))->toContain('build two');
    }

    // Both builds were on the host when nginx reloaded; only the new one after.
    $atReload = explode('reload:', nginxBrotliLog($host, 'at-reload.log'));
    foreach ([...$one, ...$two] as $path) {
        expect(end($atReload))->toContain(basename($path));
    }
    expect(nginxBrotliModuleFiles($host))->toEqualCanonicalizing($two);

    [$status, $output] = nginxBrotliRun($host, 'verify');
    expect($status)->toBe(0, $output);
});

it('keeps the build nginx still runs when the reload onto a new one fails, and finishes on the next --apply', function () {
    $host = $this->nginxBrotliHosts[] = nginxBrotliHost();
    [$status] = nginxBrotliRun($host, 'apply');
    expect($status)->toBe(0);
    $one = array_map(static fn (string $name): string => nginxBrotliModulePath($host, $name), NGINX_BROTLI_MODULES);

    nginxBrotliBundle($host, '1.18.0', 'two');
    touch($host['state'].'/reload-fail');
    [$status, $output] = nginxBrotliRun($host, 'apply');

    expect($status)->not->toBe(0)
        ->and($output)->toContain('nginx did not take the reload')
        ->and($output)->toContain('the previous build\'s modules are kept');
    foreach ($one as $path) {
        expect(file_exists($host['fs'].$path))->toBeTrue($path);
    }

    // Nothing nginx reads changes on the next run, and it reloads all the same,
    // with the build before still there: nginx may still run it.
    unlink($host['state'].'/reload-fail');
    unlink($host['log'].'/at-reload.log');
    [$status, $output] = nginxBrotliRun($host, 'apply');

    expect($status)->toBe(0, $output)
        ->and(nginxBrotliLog($host, 'at-reload.log'))->toContain(basename($one[0]))
        ->and(nginxBrotliModuleFiles($host))->toHaveCount(2)
        ->and(array_intersect($one, nginxBrotliModuleFiles($host)))->toBe([]);
});

it('puts things back only from the process that changed them, never from a command substitution', function () {
    // set -E carries the error trap into every $(...). A failure inside one
    // must end that subshell, not roll the host back behind the main run.
    $process = new Process(['bash', '-c', <<<'SH'
        source "$1"
        MAIN_BASHPID="${BASHPID}"
        BACKUP="$(mktemp -d)"
        TOUCHED=()
        inner="$(false || on_apply_error 2>&1)" || true
        printf 'main still running; the subshell said: [%s]\n' "${inner}"
        SH, 'brotli', base_path('infrastructure/scripts/install-nginx-brotli')], null, [
        'PATH' => getenv('PATH'),
    ]);
    $process->run();

    expect($process->getExitCode())->toBe(0, $process->getErrorOutput())
        ->and($process->getOutput())->toBe("main still running; the subshell said: []\n");
});

it('takes brotli out in the reverse of the order nginx reads it: what turns it on first, the modules last', function () {
    $host = $this->nginxBrotliHosts[] = nginxBrotliHost();
    [$status] = nginxBrotliRun($host, 'apply');
    expect($status)->toBe(0);

    // The order remove_brotli walks, from the script itself.
    $process = new Process(['bash', '-c', 'source "$1" && brotli_paths', 'brotli', base_path('infrastructure/scripts/install-nginx-brotli')], null, [
        'RATEGURU_ALLOW_TEST_OVERRIDES' => 'true',
        'RATEGURU_NGINXBROTLI_FS_ROOT' => $host['fs'],
        'PATH' => getenv('PATH'),
    ]);
    $process->run();

    $paths = array_values(array_filter(explode("\n", $process->getOutput())));
    expect($process->getExitCode())->toBe(0, $process->getErrorOutput())
        ->and(array_slice($paths, 0, 3))->toBe([NGINX_BROTLI_HTTP_CONF, NGINX_BROTLI_LINK, NGINX_BROTLI_LOAD_CONF])
        ->and(array_slice($paths, 3))->toEqualCanonicalizing(nginxBrotliModuleFiles($host));
});

it('records nothing until nginx has reloaded onto it, and reloads on the next --apply even when no file changes', function (Closure $setup, Closure $break, Closure $mend, string $finding) {
    $host = $this->nginxBrotliHosts[] = nginxBrotliHost();
    $setup($host);
    $record = is_file($host['fs'].NGINX_BROTLI_STATE) ? (string) file_get_contents($host['fs'].NGINX_BROTLI_STATE) : null;

    $break($host);
    [$status, $output] = nginxBrotliRun($host, 'apply');

    // The files are in place, nginx may still run what came before: the
    // record still says what came before, and the host does not verify.
    expect($status)->not->toBe(0)
        ->and($output)->toContain($finding)
        ->and(is_file($host['fs'].NGINX_BROTLI_STATE) ? (string) file_get_contents($host['fs'].NGINX_BROTLI_STATE) : null)->toBe($record);
    [$status, $output] = nginxBrotliRun($host, 'verify');
    expect($status)->not->toBe(0, $output);

    $mend($host);
    @unlink($host['log'].'/at-reload.log');
    [$status, $output] = nginxBrotliRun($host, 'apply');

    expect($status)->toBe(0, $output)
        ->and(nginxBrotliLog($host, 'at-reload.log'))->toContain('reload:');
    [$status, $output] = nginxBrotliRun($host, 'verify');
    expect($status)->toBe(0, $output);
})->with([
    'the first enable, its reload failing' => [
        fn (array $host) => null,
        fn (array $host) => touch($host['state'].'/reload-fail'),
        fn (array $host) => unlink($host['state'].'/reload-fail'),
        'nginx did not take the reload',
    ],
    'a disable, its reload failing' => [
        fn (array $host) => nginxBrotliRun($host, 'apply'),
        function (array $host): void {
            nginxBrotliBundle($host, '1.20.0');
            touch($host['state'].'/reload-fail');
        },
        fn (array $host) => unlink($host['state'].'/reload-fail'),
        'nginx did not take the reload',
    ],
    'the first enable, systemctl unable to say whether nginx runs' => [
        fn (array $host) => null,
        fn (array $host) => touch($host['state'].'/systemctl-unreachable'),
        fn (array $host) => unlink($host['state'].'/systemctl-unreachable'),
        'systemctl could not say whether nginx runs',
    ],
    // The reload signalled, the master kept its old cycle: a port it could
    // not bind, say, which nginx -t does not see.
    'a new build, the master refusing its reload' => [
        fn (array $host) => nginxBrotliRun($host, 'apply'),
        function (array $host): void {
            nginxBrotliBundle($host, '1.18.0', 'two');
            touch($host['state'].'/reload-ignored');
        },
        fn (array $host) => unlink($host['state'].'/reload-ignored'),
        'its master still does not run this after 1 seconds',
    ],
]);

it('holds the running master to the record: brotli still loaded after a disable is drift, and --apply reloads it', function () {
    $host = $this->nginxBrotliHosts[] = nginxBrotliHost();
    [$status] = nginxBrotliRun($host, 'apply');
    expect($status)->toBe(0);
    $maps = (string) file_get_contents($host['fs'].'/proc/4242/maps');

    nginxBrotliBundle($host, '1.20.0');
    [$status, $output] = nginxBrotliRun($host, 'apply');
    expect($status)->toBe(0, $output)
        ->and((string) file_get_contents($host['fs'].'/proc/4242/maps'))->not->toContain('ngx_http_brotli_');

    // Files and record say disabled; the master still runs brotli, as after
    // a reload that never took.
    file_put_contents($host['fs'].'/proc/4242/maps', $maps);
    [$status, $output] = nginxBrotliRun($host, 'verify');
    expect($status)->not->toBe(0)
        ->and($output)->toContain('DRIFT    nginx')
        ->and($output)->toContain('the running master still has brotli loaded');

    [$status, $output] = nginxBrotliRun($host, 'apply');
    expect($status)->toBe(0, $output)
        ->and((string) file_get_contents($host['fs'].'/proc/4242/maps'))->not->toContain('ngx_http_brotli_');
    [$status, $output] = nginxBrotliRun($host, 'verify');
    expect($status)->toBe(0, $output);
});

it('puts back what it installed when it is stopped before nginx -t has passed', function () {
    $host = $this->nginxBrotliHosts[] = nginxBrotliHost();
    touch($host['state'].'/nginx-t-slow');

    $process = nginxBrotliProcess($host, 'apply');
    $process->start();
    $deadline = microtime(true) + 20;
    while (! str_contains(nginxBrotliLog($host, 'nginx.log'), 'nginx -t') && microtime(true) < $deadline) {
        usleep(50_000);
    }
    $process->signal(15); // SIGTERM, as a cancelled job or a dropped SSH session sends it
    $process->wait();
    $output = $process->getOutput().$process->getErrorOutput();

    // Nothing untested is left for the next nginx -t — the runtime step's
    // own among them.
    expect($process->getExitCode())->not->toBe(0)
        ->and($output)->toContain('--apply was interrupted — what this run changed was restored')
        ->and(nginxBrotliInstalled($host))->toBe([])
        ->and(nginxBrotliState($host))->toBeNull();
});

it('installs without reloading an nginx that is not running, and never starts it', function () {
    $host = $this->nginxBrotliHosts[] = nginxBrotliHost(['active' => false]);

    [$status, $output] = nginxBrotliRun($host, 'apply');

    expect($status)->toBe(0, $output)
        ->and($output)->toContain('nginx is not running — nothing to reload')
        ->and(nginxBrotliLog($host, 'systemctl.log'))->not->toContain('reload')->not->toContain('start');
});

// =============================================================================
// DISABLED, FOR A STATED REASON — AND NGINX KEEPS SERVING
// =============================================================================

it('changes nothing when the bundle carries no modules, and verifies that as disabled', function () {
    $host = $this->nginxBrotliHosts[] = nginxBrotliHost(['bundle' => false]);

    [$status, $output] = nginxBrotliRun($host, 'apply');

    expect($status)->toBe(0, $output)
        ->and($output)->toContain('BROTLI disabled (not bundled: no preparation has brought brotli modules to this host) — nginx serves gzip')
        ->and(nginxBrotliInstalled($host))->toBe([])
        ->and(nginxBrotliState($host))->toBeNull()
        ->and(nginxBrotliLog($host, 'systemctl.log'))->toBe('')
        ->and(nginxBrotliLog($host, 'nginx.log'))->not->toContain('nginx -t');

    [$status, $output] = nginxBrotliRun($host, 'verify');
    expect($status)->toBe(0, $output)->and($output)->toContain('BROTLI disabled (not bundled');
});

it('keeps an installed brotli that still fits when the bundle carries no modules, and verifies it enabled', function () {
    // The host as Verify infrastructure sees it: the bundle that verification
    // uploads never carries the modules, so the host is held to what --apply
    // recorded.
    $host = $this->nginxBrotliHosts[] = nginxBrotliHost();
    [$status] = nginxBrotliRun($host, 'apply');
    expect($status)->toBe(0);
    removeScratchDir($host['bundle']);

    [$status, $output] = nginxBrotliRun($host, 'verify');
    expect($status)->toBe(0, $output)
        ->and($output)->toContain('carries no brotli modules')
        ->and($output)->toContain('BROTLI enabled');

    [$status, $output] = nginxBrotliRun($host, 'apply');
    expect($status)->toBe(0, $output)
        ->and($output)->toContain('nothing changed, nothing reloaded')
        ->and(nginxBrotliInstalled($host))->toHaveCount(5);
});

it('disables brotli, removing every file of it and reloading, when the modules were built for another nginx', function (Closure $mismatch, string $reason) {
    $host = $this->nginxBrotliHosts[] = nginxBrotliHost();
    [$status] = nginxBrotliRun($host, 'apply');
    expect($status)->toBe(0);

    $mismatch($host);

    // The host as it now stands is not what --apply leaves.
    [$status, $output] = nginxBrotliRun($host, 'verify');
    expect($status)->not->toBe(0, $output);

    [$status, $output] = nginxBrotliRun($host, 'apply');

    expect($status)->toBe(0, $output)
        ->and($output)->toContain("BROTLI disabled ({$reason}) — nginx serves gzip")
        ->and(nginxBrotliInstalled($host))->toBe([])
        ->and(nginxBrotliState($host))->toMatchArray(['state' => 'disabled', 'reason' => $reason])
        ->and(substr_count(nginxBrotliLog($host, 'systemctl.log'), 'systemctl reload nginx'))->toBe(2);

    // A stated reason is not a failure.
    [$status, $output] = nginxBrotliRun($host, 'verify');
    expect($status)->toBe(0, $output)->and($output)->toContain("BROTLI disabled ({$reason})");
})->with([
    'a bundle built for another nginx' => [fn (array $host) => nginxBrotliBundle($host, '1.20.0'), 'module built for nginx 1.20.0, host runs nginx 1.18.0'],
    'an update to another nginx' => [fn (array $host) => file_put_contents($host['state'].'/nginx-version', "1.20.1\n"), 'module built for nginx 1.18.0, host runs nginx 1.20.1'],
    'an nginx update, with no modules bundled' => [function (array $host): void {
        file_put_contents($host['state'].'/nginx-version', "1.20.1\n");
        removeScratchDir($host['bundle']);
    }, 'module built for nginx 1.18.0, host now runs nginx 1.20.1'],
]);

it('installs nothing for an nginx that is not configured --with-compat', function () {
    $host = $this->nginxBrotliHosts[] = nginxBrotliHost(['compat' => false]);

    [$status, $output] = nginxBrotliRun($host, 'apply');

    expect($status)->toBe(0, $output)
        ->and($output)->toContain('BROTLI disabled (the host\'s nginx 1.18.0 is not configured --with-compat')
        ->and(nginxBrotliInstalled($host))->toBe([])
        ->and(nginxBrotliLog($host, 'systemctl.log'))->not->toContain('reload');
});

it('takes brotli\'s files out again when nginx -t refuses them, and leaves nginx passing its test', function () {
    $host = $this->nginxBrotliHosts[] = nginxBrotliHost();
    touch($host['state'].'/nginx-t-refuse-brotli');

    [$status, $output] = nginxBrotliRun($host, 'apply');

    expect($status)->toBe(0, $output)
        ->and($output)->toContain('nginx -t refused the brotli configuration')
        ->and($output)->toContain('BROTLI disabled (nginx -t refused it: [emerg] module "/usr/lib/nginx/modules/ngx_http_brotli_filter_module.so" is not binary compatible')
        ->and(nginxBrotliInstalled($host))->toBe([])
        ->and(nginxBrotliState($host))->toMatchArray(['state' => 'disabled', 'nginx_version' => '1.18.0', 'nginx_package' => '1.18.0-6ubuntu14.25']);

    // Tested with brotli in, and again with it out — and nothing reloaded,
    // because nothing nginx reads is different from before the run.
    expect(substr_count(nginxBrotliLog($host, 'nginx.log'), 'nginx -t'))->toBe(2)
        ->and(nginxBrotliLog($host, 'systemctl.log'))->not->toContain('reload');

    [$status, $output] = nginxBrotliRun($host, 'verify');
    expect($status)->toBe(0, $output)->and($output)->toContain('BROTLI disabled (nginx -t refused it');

    // And it is not tried again with the same modules on the same nginx.
    [$status, $output] = nginxBrotliRun($host, 'apply');
    expect($status)->toBe(0, $output)->and($output)->toContain('nothing changed, nothing reloaded');
});

it('takes brotli out and records the refusal when nginx -t dies or fails without a word while the modules load', function (string $toggle, string $reason) {
    $host = $this->nginxBrotliHosts[] = nginxBrotliHost();
    touch($host['state'].'/'.$toggle);

    // Not a failure that blocks the preparation: brotli is what is new, so
    // it comes out, and the rest of the host run goes on.
    [$status, $output] = nginxBrotliRun($host, 'apply');

    expect($status)->toBe(0, $output)
        ->and($output)->toContain("nginx -t refused the brotli configuration ({$reason}")
        ->and($output)->toContain("BROTLI disabled (nginx -t refused it: {$reason}")
        ->and(nginxBrotliInstalled($host))->toBe([])
        ->and(nginxBrotliState($host))->toMatchArray(['state' => 'disabled', 'nginx_package' => '1.18.0-6ubuntu14.25'])
        ->and(nginxBrotliState($host)['reason'] ?? '')->toStartWith("nginx -t refused it: {$reason}")
        ->and(substr_count(nginxBrotliLog($host, 'nginx.log'), 'nginx -t'))->toBe(2)
        ->and(nginxBrotliLog($host, 'systemctl.log'))->not->toContain('reload');

    // And the next preparation, with the same build on the same package,
    // neither tries again nor fails.
    [$status, $output] = nginxBrotliRun($host, 'apply');
    expect($status)->toBe(0, $output)->and($output)->toContain('nothing changed, nothing reloaded');
})->with([
    // Its last words name another file; that it died is what decides.
    'a crash while loading' => ['nginx-t-crash-brotli', 'nginx -t died by signal 11: [alert] could not open error log file'],
    'no error line at all' => ['nginx-t-silent-brotli', 'nginx -t exited 1 without saying why'],
]);

it('tries a refused build again once the nginx package changes, and not before', function () {
    $host = $this->nginxBrotliHosts[] = nginxBrotliHost();
    touch($host['state'].'/nginx-t-refuse-brotli');
    [$status] = nginxBrotliRun($host, 'apply');
    expect($status)->toBe(0)
        ->and(substr_count(nginxBrotliLog($host, 'nginx.log'), 'nginx -t'))->toBe(2);

    // An Ubuntu update to the same nginx 1.18.0: the refusal was made on
    // another package, so the host is not what --apply leaves now.
    file_put_contents($host['state'].'/nginx-package', '1.18.0-6ubuntu14.26');
    [$status, $output] = nginxBrotliRun($host, 'verify');
    expect($status)->not->toBe(0)
        ->and($output)->toContain('MISSING  '.nginxBrotliModulePath($host, 'ngx_http_brotli_filter_module'));

    // Tried again — and refused again, now on this package.
    [$status, $output] = nginxBrotliRun($host, 'apply');
    expect($status)->toBe(0, $output)
        ->and(substr_count(nginxBrotliLog($host, 'nginx.log'), 'nginx -t'))->toBe(4)
        ->and(nginxBrotliState($host))->toMatchArray(['state' => 'disabled', 'nginx_package' => '1.18.0-6ubuntu14.26']);

    // The next package that accepts it has brotli on.
    unlink($host['state'].'/nginx-t-refuse-brotli');
    file_put_contents($host['state'].'/nginx-package', '1.18.0-6ubuntu14.27');
    [$status, $output] = nginxBrotliRun($host, 'apply');
    expect($status)->toBe(0, $output)
        ->and($output)->toContain('BROTLI enabled')
        ->and(nginxBrotliState($host))->toMatchArray(['state' => 'enabled']);
});

it('removes a working older brotli and reloads when nginx -t refuses the new build', function () {
    $host = $this->nginxBrotliHosts[] = nginxBrotliHost();
    [$status] = nginxBrotliRun($host, 'apply');
    expect($status)->toBe(0);

    nginxBrotliBundle($host, '1.18.0', 'two');
    touch($host['state'].'/nginx-t-refuse-brotli');
    [$status, $output] = nginxBrotliRun($host, 'apply');

    expect($status)->toBe(0, $output)
        ->and(nginxBrotliInstalled($host))->toBe([])
        ->and(substr_count(nginxBrotliLog($host, 'systemctl.log'), 'systemctl reload nginx'))->toBe(2);
});

it('puts everything back, and records no refusal, when nginx -t fails for a reason that is not brotli\'s', function (bool $earlier) {
    $host = $this->nginxBrotliHosts[] = nginxBrotliHost();
    if ($earlier) {
        [$status] = nginxBrotliRun($host, 'apply');
        expect($status)->toBe(0);
        nginxBrotliBundle($host, '1.18.0', 'two');
    }
    $before = nginxBrotliSnapshot($host);
    $reloads = substr_count(nginxBrotliLog($host, 'systemctl.log'), 'systemctl reload nginx');

    // A site's own mistake, or a certificate missing for a moment: nothing
    // in nginx's refusal names brotli.
    touch($host['state'].'/nginx-t-fail');
    [$status, $output] = nginxBrotliRun($host, 'apply');

    expect($status)->not->toBe(0)
        ->and($output)->toContain('nginx -t fails, and not because of brotli ([emerg] unexpected "}" in /etc/nginx/sites-enabled/someone-else:9)')
        ->and($output)->toContain('no refusal of brotli is recorded')
        ->and($output)->toContain('what this run changed was restored; nothing was reloaded')
        ->and(nginxBrotliSnapshot($host))->toBe($before)
        ->and(substr_count(nginxBrotliLog($host, 'systemctl.log'), 'systemctl reload nginx'))->toBe($reloads);

    // Once nginx passes its test again, the same bundle goes in.
    unlink($host['state'].'/nginx-t-fail');
    [$status, $output] = nginxBrotliRun($host, 'apply');
    expect($status)->toBe(0, $output)->and($output)->toContain('BROTLI enabled');
})->with(['a host without brotli' => [false], 'a host running an earlier build' => [true]]);

it('fails, without reloading, when nginx -t refuses brotli and still fails with it taken out', function () {
    $host = $this->nginxBrotliHosts[] = nginxBrotliHost();
    touch($host['state'].'/nginx-t-refuse-brotli');
    touch($host['state'].'/nginx-t-fail');

    [$status, $output] = nginxBrotliRun($host, 'apply');

    expect($status)->not->toBe(0)
        ->and($output)->toContain('nginx -t refused the brotli configuration')
        ->and($output)->toContain('nginx -t still fails with brotli removed')
        ->and($output)->toContain('that is not brotli\'s doing')
        ->and(nginxBrotliInstalled($host))->toBe([])
        ->and(nginxBrotliLog($host, 'systemctl.log'))->not->toContain('reload');
});

it('tests nginx again after disabling brotli, and never reloads onto a configuration that fails', function () {
    $host = $this->nginxBrotliHosts[] = nginxBrotliHost();
    [$status] = nginxBrotliRun($host, 'apply');
    expect($status)->toBe(0);

    $before = nginxBrotliSnapshot($host);

    nginxBrotliBundle($host, '1.20.0');
    touch($host['state'].'/nginx-t-fail');
    [$status, $output] = nginxBrotliRun($host, 'apply');

    // A fallback it cannot validate is no fallback: the host goes back to
    // exactly what it was, and the record still names files that are there.
    expect($status)->not->toBe(0)
        ->and($output)->toContain('nginx -t fails with brotli removed')
        ->and($output)->toContain('what this run changed was restored')
        ->and(substr_count(nginxBrotliLog($host, 'nginx.log'), 'nginx -t'))->toBe(2)
        ->and(substr_count(nginxBrotliLog($host, 'systemctl.log'), 'systemctl reload nginx'))->toBe(1)
        ->and(nginxBrotliSnapshot($host))->toBe($before);
});

it('puts the working build back when a new one is refused and nginx -t still fails without it', function () {
    $host = $this->nginxBrotliHosts[] = nginxBrotliHost();
    [$status] = nginxBrotliRun($host, 'apply');
    expect($status)->toBe(0);
    $before = nginxBrotliSnapshot($host);

    nginxBrotliBundle($host, '1.18.0', 'two');
    touch($host['state'].'/nginx-t-refuse-brotli');
    touch($host['state'].'/nginx-t-fail');
    [$status, $output] = nginxBrotliRun($host, 'apply');

    expect($status)->not->toBe(0)
        ->and($output)->toContain('nginx -t still fails with brotli removed')
        ->and($output)->toContain('what this run changed was restored; nothing was reloaded')
        ->and(nginxBrotliSnapshot($host))->toBe($before);
});

it('disables brotli when the bundle\'s modules do not match their manifest', function () {
    $host = $this->nginxBrotliHosts[] = nginxBrotliHost();
    file_put_contents($host['bundle'].'/ngx_http_brotli_static_module.so', "tampered\n");

    [$status, $output] = nginxBrotliRun($host, 'apply');

    expect($status)->toBe(0, $output)
        ->and($output)->toContain('BROTLI disabled (the bundle\'s brotli modules are unusable: ngx_http_brotli_static_module.so is missing from it or does not match its manifest)')
        ->and(nginxBrotliInstalled($host))->toBe([]);
});

// =============================================================================
// A FAILED APPLY PUTS BACK WHAT IT CHANGED
// =============================================================================

it('puts back the build, the configuration, the link and the record exactly as they were when a new build cannot be installed', function (Closure $break, string $finding) {
    if (testProcessIsRoot()) {
        test()->markTestSkipped('root writes through the permissions this test takes away');
    }

    $host = $this->nginxBrotliHosts[] = nginxBrotliHost();
    [$status] = nginxBrotliRun($host, 'apply');
    expect($status)->toBe(0);
    $before = nginxBrotliSnapshot($host);

    nginxBrotliBundle($host, '1.18.0', 'two');
    [$status, $output] = nginxBrotliRun($host, 'apply', $break($host));

    expect($status)->not->toBe(0)
        ->and($output)->toContain($finding)
        ->and($output)->toContain('[rollback] restoring what this run changed')
        ->and($output)->toContain('what this run changed was restored; nothing was reloaded')
        ->and(substr_count(nginxBrotliLog($host, 'systemctl.log'), 'systemctl reload nginx'))->toBe(1);

    @chmod($host['fs'].'/etc/nginx/modules-available', 0o755);
    expect(nginxBrotliSnapshot($host))->toBe($before);
})->with([
    // The first file it writes.
    'an owner it cannot give the first module' => [fn (array $host): array => ['RATEGURU_NGINXBROTLI_FILE_OWNER' => 'rateguru-no-such-owner'], 'chown'],
    // A later one: the new modules are in, and the load configuration that
    // would name them cannot be written.
    'a load configuration it cannot write' => [function (array $host): array {
        chmod($host['fs'].'/etc/nginx/modules-available', 0o555);

        return [];
    }, 'Permission denied'],
]);

it('leaves the previous record whole when writing the new one fails partway, as on a full disk', function () {
    $host = $this->nginxBrotliHosts[] = nginxBrotliHost();
    [$status] = nginxBrotliRun($host, 'apply');
    expect($status)->toBe(0);
    $record = (string) file_get_contents($host['fs'].NGINX_BROTLI_STATE);

    // A cp that creates its copy of the record and then fails writing it, as
    // cp does when the disk fills; every other copy is the real cp.
    file_put_contents($host['bin'].'/cp', <<<'SH'
        #!/bin/bash
        for last; do :; done
        if [[ "${last}" == *state.json.rateguru-tmp.* ]]; then
            : > "${last}"
            echo "cp: error writing '${last}': No space left on device" >&2
            exit 1
        fi
        PATH="${REAL_PATH}" exec cp "$@"
        SH."\n");
    chmod($host['bin'].'/cp', 0o755);

    nginxBrotliBundle($host, '1.18.0', 'two');
    [$status, $output] = nginxBrotliRun($host, 'apply', ['PATH' => $host['bin'].':'.getenv('PATH'), 'REAL_PATH' => getenv('PATH')]);

    expect($status)->not->toBe(0)
        ->and($output)->toContain('No space left on device')
        ->and($output)->toContain('its record could not be written')
        ->and((string) file_get_contents($host['fs'].NGINX_BROTLI_STATE))->toBe($record)
        ->and(glob($host['fs'].'/var/lib/rateguru-nginx-brotli/*.rateguru-tmp.*'))->toBe([]);

    // With room again, the next run records what nginx runs.
    unlink($host['bin'].'/cp');
    [$status, $output] = nginxBrotliRun($host, 'apply');
    expect($status)->toBe(0, $output)
        ->and(nginxBrotliState($host)['modules']['ngx_http_brotli_filter_module.so'] ?? null)->toBe(hash_file('sha256', $host['bundle'].'/ngx_http_brotli_filter_module.so'));
});

it('leaves a file whose replacement failed exactly where it was, never deleted and copied back', function () {
    $host = $this->nginxBrotliHosts[] = nginxBrotliHost();
    [$status] = nginxBrotliRun($host, 'apply');
    expect($status)->toBe(0);
    $module = $host['fs'].nginxBrotliModulePath($host, 'ngx_http_brotli_filter_module');
    $inode = fileinode($module);

    // Every file is drift to an owner that cannot be given: the first
    // replacement fails before its rename.
    [$status, $output] = nginxBrotliRun($host, 'apply', ['RATEGURU_NGINXBROTLI_FILE_OWNER' => 'rateguru-no-such-owner']);

    clearstatcache();
    expect($status)->not->toBe(0)
        ->and($output)->toContain('what this run changed was restored')
        ->and(fileinode($module))->toBe($inode);
});

it('never takes out a file it could not first copy aside', function () {
    if (testProcessIsRoot()) {
        test()->markTestSkipped('root reads through the permissions this test takes away');
    }

    $host = $this->nginxBrotliHosts[] = nginxBrotliHost();
    [$status] = nginxBrotliRun($host, 'apply');
    expect($status)->toBe(0);

    // A file the run must replace but cannot read, so cannot keep a copy of:
    // the rollback must leave it where it is, not remove it as though this
    // run had made it.
    chmod($host['fs'].NGINX_BROTLI_HTTP_CONF, 0o000);
    [$status, $output] = nginxBrotliRun($host, 'apply');

    clearstatcache();
    expect($status)->not->toBe(0)
        ->and($output)->toContain('[rollback] restoring what this run changed')
        ->and(file_exists($host['fs'].NGINX_BROTLI_HTTP_CONF))->toBeTrue()
        ->and(decoct(fileperms($host['fs'].NGINX_BROTLI_HTTP_CONF) & 0o777))->toBe('0');
    chmod($host['fs'].NGINX_BROTLI_HTTP_CONF, 0o644);
});

it('replaces a link at a file\'s path, never writing through it into what it names', function () {
    $host = $this->nginxBrotliHosts[] = nginxBrotliHost();
    mkdir($host['root'].'/elsewhere');
    symlink($host['root'].'/elsewhere', $host['fs'].NGINX_BROTLI_LOAD_CONF);

    [$status, $output] = nginxBrotliRun($host, 'apply');

    expect($status)->toBe(0, $output)
        ->and(is_link($host['fs'].NGINX_BROTLI_LOAD_CONF))->toBeFalse()
        ->and((string) file_get_contents($host['fs'].NGINX_BROTLI_LOAD_CONF))->toContain('load_module ')
        ->and(glob($host['root'].'/elsewhere/*'))->toBe([]);
});

it('holds the record to root:root 0644, and puts it back so without rewriting what it says', function (bool $refused) {
    $host = $this->nginxBrotliHosts[] = nginxBrotliHost();
    if ($refused) {
        touch($host['state'].'/nginx-t-refuse-brotli');
    }
    [$status] = nginxBrotliRun($host, 'apply');
    expect($status)->toBe(0);
    $record = (string) file_get_contents($host['fs'].NGINX_BROTLI_STATE);
    $reloads = substr_count(nginxBrotliLog($host, 'systemctl.log'), 'systemctl reload nginx');

    chmod($host['fs'].NGINX_BROTLI_STATE, 0o666);
    [$status, $output] = nginxBrotliRun($host, 'verify');
    expect($status)->not->toBe(0)
        ->and($output)->toContain('DRIFT    '.NGINX_BROTLI_STATE);

    [$status, $output] = nginxBrotliRun($host, 'apply');
    expect($status)->toBe(0, $output)
        ->and(decoct(fileperms($host['fs'].NGINX_BROTLI_STATE) & 0o777))->toBe('644')
        ->and((string) file_get_contents($host['fs'].NGINX_BROTLI_STATE))->toBe($record)
        ->and(substr_count(nginxBrotliLog($host, 'systemctl.log'), 'systemctl reload nginx'))->toBe($reloads);
})->with(['an enabled brotli' => [false], 'a refusal kept as it is' => [true]]);

it('refuses, changing nothing, an earlier build\'s module path held by a directory', function () {
    $host = $this->nginxBrotliHosts[] = nginxBrotliHost();
    [$status] = nginxBrotliRun($host, 'apply');
    expect($status)->toBe(0);
    $stale = '/usr/lib/nginx/modules/ngx_http_brotli_filter_module-0123456789ab.so';
    mkdir($host['fs'].$stale);
    nginxBrotliBundle($host, '1.18.0', 'two');

    [$status, $output] = nginxBrotliRun($host, 'check');
    expect($status)->not->toBe(0)->and($output)->toContain('FAIL     '.$stale);

    [$status, $output] = nginxBrotliRun($host, 'apply');
    expect($status)->not->toBe(0)
        ->and($output)->toContain('nothing was changed')
        ->and(substr_count(nginxBrotliLog($host, 'systemctl.log'), 'systemctl reload nginx'))->toBe(1);
});

it('replaces every file whole, never writing into the one nginx reads', function () {
    $host = $this->nginxBrotliHosts[] = nginxBrotliHost();
    [$status] = nginxBrotliRun($host, 'apply');
    expect($status)->toBe(0);

    // A second name for what is there now: written in place, it would change
    // with the file; replaced whole, it keeps the old content.
    $held = [];
    foreach ([NGINX_BROTLI_LOAD_CONF, NGINX_BROTLI_STATE] as $path) {
        $held[$path] = $host['root'].'/held-'.basename($path);
        link($host['fs'].$path, $held[$path]);
    }
    $oldLoad = (string) file_get_contents($host['fs'].NGINX_BROTLI_LOAD_CONF);
    $oldState = (string) file_get_contents($host['fs'].NGINX_BROTLI_STATE);

    nginxBrotliBundle($host, '1.18.0', 'two');
    [$status, $output] = nginxBrotliRun($host, 'apply');

    expect($status)->toBe(0, $output)
        ->and((string) file_get_contents($held[NGINX_BROTLI_LOAD_CONF]))->toBe($oldLoad)
        ->and((string) file_get_contents($held[NGINX_BROTLI_STATE]))->toBe($oldState)
        ->and((string) file_get_contents($host['fs'].NGINX_BROTLI_LOAD_CONF))->not->toBe($oldLoad)
        ->and((string) file_get_contents($host['fs'].NGINX_BROTLI_STATE))->not->toBe($oldState);
});

// =============================================================================
// BEFORE NGINX IS TESTED: --disable-unfit
// =============================================================================

it('takes out, before anything tests nginx, a brotli the installed nginx would refuse — and nothing that fits', function () {
    $host = $this->nginxBrotliHosts[] = nginxBrotliHost();
    [$status] = nginxBrotliRun($host, 'apply');
    expect($status)->toBe(0);
    $before = nginxBrotliSnapshot($host);

    // Fits, and nginx -t passes with it: nothing changes, nothing reloaded —
    // whatever the bundle carries, which is --apply's to install.
    nginxBrotliBundle($host, '1.18.0', 'two');
    [$status, $output] = nginxBrotliRun($host, 'disable-unfit');
    expect($status)->toBe(0, $output)
        ->and($output)->toContain('fit nginx 1.18.0, and nginx -t passes with them — nothing taken out')
        ->and(nginxBrotliSnapshot($host))->toBe($before)
        ->and(substr_count(nginxBrotliLog($host, 'nginx.log'), 'nginx -t'))->toBe(2);

    // nginx moved on: brotli comes out, nginx passes its test, and reloads.
    file_put_contents($host['state'].'/nginx-version', "1.20.1\n");
    [$status, $output] = nginxBrotliRun($host, 'disable-unfit');

    expect($status)->toBe(0, $output)
        ->and($output)->toContain('BROTLI disabled (module built for nginx 1.18.0, host now runs nginx 1.20.1) — nginx serves gzip')
        ->and(nginxBrotliInstalled($host))->toBe([])
        ->and(nginxBrotliState($host))->toMatchArray(['state' => 'disabled'])
        ->and(substr_count(nginxBrotliLog($host, 'nginx.log'), 'nginx -t'))->toBe(3)
        ->and(substr_count(nginxBrotliLog($host, 'systemctl.log'), 'systemctl reload nginx'))->toBe(2);

    // And --apply with a build for that nginx enables it again.
    nginxBrotliBundle($host, '1.20.1', 'three');
    [$status, $output] = nginxBrotliRun($host, 'apply');
    expect($status)->toBe(0, $output)->and($output)->toContain('BROTLI enabled — nginx 1.20.1');
});

it('takes out, before the sites, an intact brotli that nginx -t refuses — and leaves it for a failure that names something else', function (Closure $break, bool $refused, string $finding) {
    $host = $this->nginxBrotliHosts[] = nginxBrotliHost();
    [$status] = nginxBrotliRun($host, 'apply');
    expect($status)->toBe(0);
    $before = nginxBrotliSnapshot($host);

    $break($host);
    [$status, $output] = nginxBrotliRun($host, 'disable-unfit');

    expect($status)->toBe(0, $output)->and($output)->toContain($finding);

    if (! $refused) {
        expect(nginxBrotliSnapshot($host))->toBe($before);

        return;
    }

    // Out, and recorded as refused on this nginx package, so the --apply after
    // the sites does not put the same modules straight back.
    expect(nginxBrotliInstalled($host))->toBe([])
        ->and(nginxBrotliState($host))->toMatchArray(['state' => 'disabled', 'nginx_package' => '1.18.0-6ubuntu14.25']);
    [$status, $output] = nginxBrotliRun($host, 'apply');
    expect($status)->toBe(0, $output)->and($output)->toContain('nothing changed, nothing reloaded');
})->with([
    'a package nginx will not load the modules into' => [fn (array $host) => touch($host['state'].'/nginx-t-refuse-brotli'), true, 'BROTLI disabled (nginx -t refused it: [emerg] module'],
    'a site\'s own mistake' => [fn (array $host) => touch($host['state'].'/nginx-t-fail'), false, 'nginx -t fails, and not because of brotli ([emerg] unexpected "}" in /etc/nginx/sites-enabled/someone-else:9) — brotli stays'],
]);

it('takes out, before the sites, a brotli file someone changed — recording no refusal, so the --apply after them writes it again and enables brotli', function () {
    $host = $this->nginxBrotliHosts[] = nginxBrotliHost();
    [$status] = nginxBrotliRun($host, 'apply');
    expect($status)->toBe(0);
    $http = (string) file_get_contents($host['fs'].NGINX_BROTLI_HTTP_CONF);

    // An http configuration edited by hand, which nginx -t refuses by name.
    file_put_contents($host['fs'].NGINX_BROTLI_HTTP_CONF, "brotli invalid;\n");
    [$status, $output] = nginxBrotliRun($host, 'disable-unfit');

    expect($status)->toBe(0, $output)
        ->and($output)->toContain('BROTLI disabled (the installed brotli files are not what --apply installs')
        ->and(nginxBrotliInstalled($host))->toBe([])
        ->and(nginxBrotliState($host))->toMatchArray(['state' => 'disabled'])
        ->and(nginxBrotliState($host))->not->toHaveKey('nginx_package')
        ->and(nginxBrotliState($host)['reason'] ?? '')->not->toStartWith('nginx -t refused it');

    // The same build, the same package: written again from the bundle, tested,
    // and on.
    [$status, $output] = nginxBrotliRun($host, 'apply');
    expect($status)->toBe(0, $output)
        ->and($output)->toContain('BROTLI enabled')
        ->and((string) file_get_contents($host['fs'].NGINX_BROTLI_HTTP_CONF))->toBe($http);
});

it('keeps an unfit brotli out before the sites converge even when nginx -t still fails, and reloads nothing onto it', function () {
    $host = $this->nginxBrotliHosts[] = nginxBrotliHost();
    [$status] = nginxBrotliRun($host, 'apply');
    expect($status)->toBe(0);

    // What fails the test may be a site the convergence after this repairs:
    // the sites' own nginx -t decides, and nothing is reloaded onto it here.
    file_put_contents($host['state'].'/nginx-version', "1.20.1\n");
    touch($host['state'].'/nginx-t-fail');
    [$status, $output] = nginxBrotliRun($host, 'disable-unfit');

    // Out, and nothing recorded or reloaded until a run gets nginx onto it:
    // the --apply after the sites does, and records it then.
    expect($status)->toBe(0, $output)
        ->and($output)->toContain('nginx -t still fails with brotli removed')
        ->and($output)->toContain('no reload: nginx -t does not pass')
        ->and(nginxBrotliInstalled($host))->toBe([])
        ->and(nginxBrotliState($host))->toMatchArray(['state' => 'enabled'])
        ->and(substr_count(nginxBrotliLog($host, 'systemctl.log'), 'systemctl reload nginx'))->toBe(1);

    unlink($host['state'].'/nginx-t-fail');
    [$status, $output] = nginxBrotliRun($host, 'apply');
    expect($status)->toBe(0, $output)
        ->and(nginxBrotliState($host))->toMatchArray(['state' => 'disabled'])
        ->and(substr_count(nginxBrotliLog($host, 'systemctl.log'), 'systemctl reload nginx'))->toBe(2);
});

it('takes out a half-installed brotli before anything tests nginx, and leaves a host without brotli as it is', function () {
    $host = $this->nginxBrotliHosts[] = nginxBrotliHost();

    [$status, $output] = nginxBrotliRun($host, 'disable-unfit');
    expect($status)->toBe(0, $output)
        ->and($output)->toContain('no brotli file is installed — nothing to take out')
        ->and(nginxBrotliLog($host, 'nginx.log'))->not->toContain('nginx -t');

    [$status] = nginxBrotliRun($host, 'apply');
    expect($status)->toBe(0);
    unlink($host['fs'].NGINX_BROTLI_LINK);

    [$status, $output] = nginxBrotliRun($host, 'disable-unfit');
    expect($status)->toBe(0, $output)
        ->and(nginxBrotliInstalled($host))->toBe([])
        ->and($output)->toContain('BROTLI disabled (the installed brotli files are not what --apply installs');
});

// =============================================================================
// VERIFY
// =============================================================================

it('fails verification for brotli that is half-installed or not what the bundle installs', function (Closure $tamper, string $finding) {
    $host = $this->nginxBrotliHosts[] = nginxBrotliHost();
    [$status] = nginxBrotliRun($host, 'apply');
    expect($status)->toBe(0);

    // A tamper that can only name its path once it has run returns it.
    $finding = $tamper($host) ?? $finding;
    [$status, $output] = nginxBrotliRun($host, 'verify');

    expect($status)->not->toBe(0)
        ->and($output)->toContain($finding)
        ->and($output)->toContain('BROTLI not as this bundle leaves it — --apply makes it enabled');

    // --apply puts it back, and the host verifies again.
    [$status, $output] = nginxBrotliRun($host, 'apply');
    expect($status)->toBe(0, $output);
    [$status, $output] = nginxBrotliRun($host, 'verify');
    expect($status)->toBe(0, $output);
})->with([
    'a module changed' => [function (array $host): string {
        $path = nginxBrotliModulePath($host, 'ngx_http_brotli_filter_module');
        file_put_contents($host['fs'].$path, "other\n");

        return 'DRIFT    '.$path;
    }, ''],
    'the http configuration gone' => [function (array $host): void {
        unlink($host['fs'].NGINX_BROTLI_HTTP_CONF);
    }, 'MISSING  '.NGINX_BROTLI_HTTP_CONF],
    'the link gone' => [function (array $host): void {
        unlink($host['fs'].NGINX_BROTLI_LINK);
    }, 'MISSING  '.NGINX_BROTLI_LINK],
    'the load configuration edited' => [function (array $host): void {
        file_put_contents($host['fs'].NGINX_BROTLI_LOAD_CONF, "load_module /elsewhere.so;\n");
    }, 'DRIFT    '.NGINX_BROTLI_LOAD_CONF],
    'a mode changed' => [function (array $host): void {
        chmod($host['fs'].NGINX_BROTLI_HTTP_CONF, 0o600);
    }, 'DRIFT    '.NGINX_BROTLI_HTTP_CONF],
    'the record gone' => [function (array $host): void {
        unlink($host['fs'].NGINX_BROTLI_STATE);
    }, 'MISSING  '.NGINX_BROTLI_STATE],
    'another build left behind' => [function (array $host): string {
        $path = '/usr/lib/nginx/modules/ngx_http_brotli_filter_module-0123456789ab.so';
        file_put_contents($host['fs'].$path, "an earlier build\n");

        return 'DRIFT    '.$path;
    }, ''],
]);

it('fails verification, with no modules bundled, for a brotli half-installed by hand — and --apply takes it out', function () {
    $host = $this->nginxBrotliHosts[] = nginxBrotliHost();
    [$status] = nginxBrotliRun($host, 'apply');
    expect($status)->toBe(0);
    $static = nginxBrotliModulePath($host, 'ngx_http_brotli_static_module');
    removeScratchDir($host['bundle']);
    unlink($host['fs'].$static);

    [$status, $output] = nginxBrotliRun($host, 'verify');
    expect($status)->not->toBe(0)
        ->and($output)->toContain('DRIFT    '.NGINX_BROTLI_HTTP_CONF)
        ->and($output)->toContain('present while brotli is disabled');

    [$status, $output] = nginxBrotliRun($host, 'apply');
    expect($status)->toBe(0, $output)
        ->and(nginxBrotliInstalled($host))->toBe([])
        ->and($output)->toContain('BROTLI disabled (not bundled: the installed brotli files are incomplete');
});

it('refuses, changing nothing, a brotli path held by something that is neither a file nor a link', function () {
    $host = $this->nginxBrotliHosts[] = nginxBrotliHost();
    mkdir($host['fs'].NGINX_BROTLI_HTTP_CONF);

    [$status, $output] = nginxBrotliRun($host, 'check');
    expect($status)->not->toBe(0)->and($output)->toContain('FAIL     '.NGINX_BROTLI_HTTP_CONF);

    [$status, $output] = nginxBrotliRun($host, 'apply');
    expect($status)->not->toBe(0)
        ->and($output)->toContain('nothing was changed')
        ->and(nginxBrotliModuleFiles($host))->toBe([]);
});

// =============================================================================
// CHECK, ROOT
// =============================================================================

it('checks a host it has not installed on, changing nothing and testing nothing', function () {
    $host = $this->nginxBrotliHosts[] = nginxBrotliHost();

    [$status, $output] = nginxBrotliRun($host, 'check');

    expect($status)->toBe(0, $output)
        ->and($output)->toContain('install-nginx-brotli --check (read-only)')
        ->and($output)->toContain('MISSING  '.nginxBrotliModulePath($host, 'ngx_http_brotli_filter_module'))
        ->and($output)->toContain('BROTLI not as this bundle leaves it — --apply makes it enabled')
        ->and(nginxBrotliInstalled($host))->toBe([])
        ->and(file_exists($host['fs'].'/var/lib/rateguru-nginx-brotli'))->toBeFalse()
        ->and(nginxBrotliLog($host, 'nginx.log'))->not->toContain('nginx -t')
        ->and(nginxBrotliLog($host, 'systemctl.log'))->toBe('');
});

it('refuses to run without root in every mode', function (string $mode) {
    $host = $this->nginxBrotliHosts[] = nginxBrotliHost();

    [$status, $output] = nginxBrotliRun($host, $mode, ['RATEGURU_NGINXBROTLI_EUID' => '1000']);

    expect($status)->not->toBe(0)
        ->and($output)->toContain("--{$mode} must run as root")
        ->and(nginxBrotliLog($host, 'nginx.log'))->toBe('');
})->with(['check', 'verify', 'apply', 'disable-unfit']);

it('compresses exactly the types every site already gzips', function () {
    preg_match('/^BROTLI_TYPES="([^"]+)"$/m', (string) file_get_contents(base_path('infrastructure/scripts/install-nginx-brotli')), $brotli);
    preg_match('/^\s*gzip_types ([^;]+);$/m', (string) file_get_contents(base_path('infrastructure/config/nginx/rateguru-staging')), $staging);
    preg_match('/"\s*gzip_types ([^;]+);"/', (string) file_get_contents(base_path('infrastructure/scripts/prepare-public-https')), $public);

    expect($brotli[1] ?? null)->not->toBeNull()
        ->and($brotli[1])->toBe($staging[1] ?? null)
        ->and($brotli[1])->toBe($public[1] ?? null);
});

// =============================================================================
// THE BUILD
// =============================================================================

function nginxBrotliBuildScript(): string
{
    return base_path('.github/actions/prepare-rateguru-host/build-nginx-brotli');
}

it('pins every input of the build but the nginx release, which the preparation resolves: the image by digest, both commits in full', function () {
    $config = json_decode((string) file_get_contents(base_path('infrastructure/config/nginx-brotli.json')), true);

    expect($config['schema_version'])->toBe(1)
        ->and($config['build_image'])->toMatch('/^ubuntu:22\.04@sha256:[0-9a-f]{64}$/')
        ->and($config['build_platform'])->toBe('linux/amd64')
        ->and($config)->not->toHaveKey('nginx')
        ->and($config['ngx_brotli']['commit'])->toMatch('/^[0-9a-f]{40}$/')
        ->and($config['brotli']['commit'])->toMatch('/^[0-9a-f]{40}$/');

    // The release's package and its source come from nginx.org through apt,
    // which verifies both against the committed signing key.
    $recipe = executableSourceLines((string) file_get_contents(nginxBrotliBuildScript()));
    expect($recipe)->toContain('apt_bounded install -y -qq --no-install-recommends "nginx=${NGINX_PACKAGE}" "${BUILD_PACKAGES[@]}" >/dev/null \\')
        ->toContain('apt_bounded source --download-only -qq "nginx=${NGINX_PACKAGE}" >/dev/null')
        ->toContain('nginx_org_key_matches_pins "${key}" || fail');

    // The recipe stays beside the action that runs it, outside the bundle a
    // host receives; what it writes is never committed.
    expect(is_executable(nginxBrotliBuildScript()))->toBeTrue()
        ->and(file_exists(base_path('infrastructure/scripts/build-nginx-brotli')))->toBeFalse()
        ->and((string) file_get_contents(base_path('.gitignore')))->toContain("\n/infrastructure/build/\n");

    // One build directory, and every compiled-in path mapped: the same pins
    // give the same bytes, so an unchanged build changes nothing on the host.
    $build = executableSourceLines((string) file_get_contents(nginxBrotliBuildScript()));
    expect($build)->toContain('WORK="$(gated_default RATEGURU_BROTLIBUILD_WORK_DIR /rateguru/build)"')
        ->toContain('PREFIX_MAP="-ffile-prefix-map=${WORK}=/rateguru-nginx-brotli"')
        ->toContain('--with-cc-opt="${PREFIX_MAP}"')
        ->toContain('-DCMAKE_C_FLAGS="${PREFIX_MAP}"')
        ->not->toContain('mktemp -d)"');

    // Each module bound to itself, and the brotli library kept to it: nginx
    // loads modules RTLD_GLOBAL, and a new build that bound to the names of
    // the one loaded before would go on running that one's code after a
    // reload. The build checks both before a module leaves the container.
    expect($build)->toContain('MODULE_LINK_FLAGS="-Wl,-Bsymbolic -Wl,--exclude-libs,ALL"')
        ->toContain('--with-ld-opt="${MODULE_LINK_FLAGS}"')
        ->toContain('[[ "${dynamic}" == *SYMBOLIC* ]]')
        ->toContain('$8 ~ /^Brotli/');
});

/** A scratch directory with stand-ins for the build's tools, each logging how it was called, and the release a preparation resolved. */
function nginxBrotliBuildScratch(array $stubs): string
{
    $scratch = makeScratchDir('nginx-brotli-build', ['', '/bin', '/out']);
    file_put_contents($scratch.'/release.json', json_encode([
        'schema_version' => 1, 'branch' => 'stable', 'minimum_version' => '1.30.9', 'suite' => 'jammy', 'architecture' => 'amd64',
        'package_version' => '1.30.9-1~jammy', 'upstream_version' => '1.30.9', 'index_date' => 'Thu, 10 Dec 2026 20:56:27 UTC',
    ]));

    foreach ($stubs as $name => $body) {
        file_put_contents($scratch.'/bin/'.$name, "#!/bin/bash\necho \"{$name} \$*\" >> '{$scratch}/calls.log'\n".$body."\n");
        chmod($scratch.'/bin/'.$name, 0o755);
    }

    return $scratch;
}

it('refuses a build configuration that pins nothing, before any container runs', function (array $change, string $finding) {
    $scratch = nginxBrotliBuildScratch(['docker' => '']);

    try {
        $config = array_replace_recursive(json_decode((string) file_get_contents(base_path('infrastructure/config/nginx-brotli.json')), true), $change);
        file_put_contents($scratch.'/config.json', json_encode($config));

        $process = new Process([nginxBrotliBuildScript(), '--config', $scratch.'/config.json', '--output', $scratch.'/built'], null, [
            'RATEGURU_ALLOW_TEST_OVERRIDES' => 'true',
            'RATEGURU_BROTLIBUILD_DOCKER_BIN' => $scratch.'/bin/docker',
            'PATH' => getenv('PATH'),
        ]);
        $process->run();

        expect($process->getExitCode())->not->toBe(0)
            ->and($process->getErrorOutput())->toContain($finding)
            ->and(file_exists($scratch.'/calls.log'))->toBeFalse()
            ->and(file_exists($scratch.'/built'))->toBeFalse();
    } finally {
        removeScratchDir($scratch);
    }
})->with([
    'an image by tag' => [['build_image' => 'ubuntu:22.04'], 'build_image must be ubuntu:22.04 pinned by digest'],
    'another release' => [['build_image' => 'ubuntu:24.04@sha256:'.str_repeat('a', 64)], 'build_image must be ubuntu:22.04 pinned by digest'],
    'an nginx source of its own' => [['nginx' => ['version' => '1.30.9']], 'pins an nginx source: the release comes from the preparation\'s resolution'],
    'a branch for a commit' => [['ngx_brotli' => ['commit' => 'master']], 'ngx_brotli.commit must be a full commit hash'],
]);

it('stops a build that does not finish in time, removes its named container, and writes nothing', function () {
    // A docker that never finishes, and answers its removal.
    $scratch = nginxBrotliBuildScratch(['docker' => '[[ "$1" == run ]] && exec sleep 60; exit 0']);

    try {
        $process = new Process([nginxBrotliBuildScript(), '--nginx-release', $scratch.'/release.json', '--output', $scratch.'/built'], null, [
            'RATEGURU_ALLOW_TEST_OVERRIDES' => 'true',
            'RATEGURU_BROTLIBUILD_DOCKER_BIN' => $scratch.'/bin/docker',
            'RATEGURU_BROTLIBUILD_TIMEOUT_SECONDS' => '2',
            'PATH' => getenv('PATH'),
        ], null, 50);
        $process->run();

        $calls = (string) file_get_contents($scratch.'/calls.log');
        preg_match('/^docker run --rm --name (rateguru-nginx-brotli-build-\S+) /m', $calls, $name);

        expect($process->getExitCode())->not->toBe(0)
            ->and($process->getErrorOutput())->toContain('did not finish within 2 seconds — it was stopped and removed')
            ->and($name[1] ?? null)->not->toBeNull()
            ->and($calls)->toContain('docker rm -f '.($name[1] ?? '?'))
            ->and(file_exists($scratch.'/built'))->toBeFalse()
            ->and(glob($scratch.'/.nginx-brotli-build.*'))->toBe([]);
    } finally {
        removeScratchDir($scratch);
    }
});

it('removes its container and writes nothing when it is itself stopped', function () {
    $scratch = nginxBrotliBuildScratch(['docker' => '[[ "$1" == run ]] && exec sleep 60; exit 0']);

    try {
        $process = new Process([nginxBrotliBuildScript(), '--nginx-release', $scratch.'/release.json', '--output', $scratch.'/built'], null, [
            'RATEGURU_ALLOW_TEST_OVERRIDES' => 'true',
            'RATEGURU_BROTLIBUILD_DOCKER_BIN' => $scratch.'/bin/docker',
            'PATH' => getenv('PATH'),
        ], null, 50);
        $process->start();

        $deadline = microtime(true) + 20;
        while (! str_contains((string) @file_get_contents($scratch.'/calls.log'), 'docker run') && microtime(true) < $deadline) {
            usleep(100_000);
        }
        $process->signal(15); // SIGTERM; the pcntl constants are not always loaded
        $process->wait();

        $calls = (string) file_get_contents($scratch.'/calls.log');
        preg_match('/^docker run --rm --name (rateguru-nginx-brotli-build-\S+) /m', $calls, $name);

        expect($process->getExitCode())->not->toBe(0)
            ->and($calls)->toContain('docker rm -f '.($name[1] ?? '?'))
            ->and(file_exists($scratch.'/built'))->toBeFalse()
            ->and(glob($scratch.'/.nginx-brotli-build.*'))->toBe([]);
    } finally {
        removeScratchDir($scratch);
    }
});

it('refuses to build for a package that is not the release it claims, or one not configured --with-compat, before fetching any source', function (string $nginxV, string $nginxBigV, string $finding) {
    $scratch = nginxBrotliBuildScratch([
        'apt-get' => '',
        'curl' => 'exit 1',
        'git' => 'exit 1',
        'nginx' => "case \"\$1\" in -v) echo '{$nginxV}' >&2 ;; -V) printf '%s\\n' '{$nginxV}' '{$nginxBigV}' >&2 ;; esac",
    ]);

    try {
        $process = new Process([nginxBrotliBuildScript(), '--in-container', '--config', base_path('infrastructure/config/nginx-brotli.json'), '--output', $scratch.'/out', '--owner', '1000:1000', '--nginx-package', '1.30.9-1~jammy', '--nginx-repository', 'https://nginx.org/packages/ubuntu', '--nginx-suite', 'jammy'], null, [
            'RATEGURU_ALLOW_TEST_OVERRIDES' => 'true',
            'RATEGURU_BROTLIBUILD_EUID' => '0',
            'RATEGURU_BROTLIBUILD_CONTAINER_KEY' => base_path('infrastructure/config/nginx-org/signing-key.asc'),
            'RATEGURU_BROTLIBUILD_CONTAINER_KEYRING' => $scratch.'/keyrings/rateguru-nginx-org.gpg',
            'RATEGURU_BROTLIBUILD_CONTAINER_SOURCES' => $scratch.'/rateguru-nginx-org.sources',
            'GNUPGHOME' => $scratch,
            'RATEGURU_BROTLIBUILD_APT_GET_BIN' => $scratch.'/bin/apt-get',
            'RATEGURU_BROTLIBUILD_NGINX_BIN' => $scratch.'/bin/nginx',
            'RATEGURU_BROTLIBUILD_CURL_BIN' => $scratch.'/bin/curl',
            'RATEGURU_BROTLIBUILD_GIT_BIN' => $scratch.'/bin/git',
            'RATEGURU_BROTLIBUILD_WORK_DIR' => $scratch.'/work',
            'PATH' => getenv('PATH'),
        ]);
        $process->run();

        $calls = (string) @file_get_contents($scratch.'/calls.log');

        expect($process->getExitCode())->not->toBe(0)
            ->and($process->getErrorOutput())->toContain($finding)
            // The release's package was installed to be read, from nginx.org's
            // repository signed by the committed key, every download bounded
            // — and no source was fetched, nothing built.
            ->and($calls)->toContain('install -y -qq --no-install-recommends nginx=1.30.9-1~jammy ')
            ->and($calls)->toContain('-o Acquire::http::Timeout=30')
            ->and((string) file_get_contents($scratch.'/rateguru-nginx-org.sources'))->toContain("URIs: https://nginx.org/packages/ubuntu\nSuites: jammy\n")
            ->and($calls)->not->toContain(' source ')
            ->and($calls)->not->toMatch('/^(curl|git) /m')
            ->and(file_exists($scratch.'/work'))->toBeFalse()
            ->and(glob($scratch.'/out/*'))->toBe([]);
    } finally {
        removeScratchDir($scratch);
    }
})->with([
    'another version' => ['nginx version: nginx/1.30.10', 'configure arguments: --with-compat', 'nginx.org\'s package nginx 1.30.9-1~jammy runs nginx 1.30.10'],
    'no --with-compat' => ['nginx version: nginx/1.30.9', 'configure arguments: --prefix=/etc/nginx', 'is not configured --with-compat'],
]);
