<?php

use Illuminate\Support\Facades\File;
use Symfony\Component\Yaml\Yaml;

const LIVE_UPDATES_NGINX_CONF = "user www-data;\nworker_processes auto;\npid /run/nginx.pid;\ninclude /etc/nginx/modules-enabled/*.conf;\n\nevents {\n\tworker_connections 768;\n\t# multi_accept on;\n}\n\nhttp {\n\tsendfile on;\n}\n";

/**
 * The host's one live-updates service: Laravel Reverb in an application of its
 * own (infrastructure/live-updates), installed by install-live-updates.
 *
 * The real installer runs as a subprocess against a scratch host. PHP renders
 * the sites for real; systemctl is a stand-in that keeps what the "process"
 * read when it was started, so a service that still runs on yesterday's keys
 * is told from one that took today's.
 */
function liveUpdatesHost(): array
{
    $scratch = sys_get_temp_dir().'/live-updates-'.uniqid('', true).'-'.getmypid();
    $root = $scratch.'/root';

    foreach (['/bin', '/bundle', '/root/run', '/root/etc/systemd/system', '/root/etc/nginx', '/root/home/www/rateguru/staging/shared', '/root/home/www/rateguru/production/tits-guru/shared'] as $directory) {
        mkdir($scratch.$directory, 0o755, true);
    }

    file_put_contents($root.'/home/www/rateguru/staging/shared/.env', "APP_NAME=RateGuru\nAPP_KEY=base64:c3RhZ2luZw==\n");
    file_put_contents($root.'/home/www/rateguru/production/tits-guru/shared/.env', "APP_KEY=\"base64:cHJvZHVjdGlvbg==\"\n");

    // As Ubuntu ships it: 768 connections for each worker.
    file_put_contents($root.'/etc/nginx/nginx.conf', LIVE_UPDATES_NGINX_CONF);

    // Its master and two workers, one more of which is on its way out.
    foreach ([100 => 'master process', 101 => 'worker process', 102 => 'worker process', 103 => 'worker process is shutting down', 201 => 'worker process', 202 => 'worker process', 203 => 'worker process', 204 => 'worker process'] as $pid => $title) {
        mkdir($root.'/proc/'.$pid, 0o755, true);
        file_put_contents($root.'/proc/'.$pid.'/cmdline', "nginx: {$title}\0\0");
        file_put_contents($root.'/proc/'.$pid.'/limits', "Max processes             31195                31195                processes\nMax open files            ".($pid > 200 ? 65536 : 1024)."                 524288               files\n");
    }
    mkdir($root.'/proc/100/task/100', 0o755, true);
    file_put_contents($root.'/proc/100/task/100/children', '101 102 103 ');

    $write = static function (string $name, string $script) use ($scratch): void {
        file_put_contents($scratch.'/bin/'.$name, "#!/usr/bin/env bash\n".$script);
        chmod($scratch.'/bin/'.$name, 0o755);
    };

    $write('systemctl', <<<'BASH'
        state="${STUB_ROOT}/service"
        case "$*" in
            "show --property MainPID --value nginx") [[ ! -e "${STUB_ROOT}/nginx-stopped" ]] && echo "${STUB_NGINX_MASTER-100}" || echo 0 ;;
            "is-active --quiet nginx") [[ ! -e "${STUB_ROOT}/nginx-stopped" ]] ;;
            "reload nginx")
                echo reload >> "${STUB_ROOT}/nginx.log"
                [[ ! -e "${STUB_ROOT}/nginx-reload-fails" ]] || { echo 'Job for nginx.service failed.' >&2; exit 1; }
                # The master is told, and may refuse what it reads.
                [[ -e "${STUB_ROOT}/nginx-keeps-its-workers" ]] || printf '103 %s ' $(( 200 + $(wc -l < "${STUB_ROOT}/nginx.log") )) > "${STUB_ROOT}/root/proc/100/task/100/children" ;;
            "stop "*) echo stop >> "${state}.log"; rm -f "${state}.running" ;;
            "is-enabled "*) [[ -e "${state}.enabled" ]] ;;
            "is-active "*)
                [[ "$2" == --quiet || ! -e "${STUB_ROOT}/starts-again" ]] || { echo activating; exit 3; }
                [[ -e "${state}.running" ]] || exit 3
                [[ "$2" == --quiet ]] || echo active ;;
            "enable "*) echo enable >> "${state}.log"; touch "${state}.enabled" ;;
            "disable "*) echo disable >> "${state}.log"; rm -f "${state}.enabled" "${state}.running" ;;
            restart*)
                echo restart >> "${state}.log"
                # The installer is killed at the moment it restarts the service.
                [[ ! -e "${STUB_ROOT}/cut-off" ]] || { rm "${STUB_ROOT}/cut-off"; kill -KILL "${PPID}"; exit 0; }
                [[ ! -e "${STUB_ROOT}/broken-host" ]] || { echo broken > "${state}.running"; exit 0; }
                # A broken build runs on and answers nobody.
                [[ ! -e "${STUB_ROOT}/broken-build" || "$(readlink "${STUB_ROOT}/root/opt/rateguru-live-updates/current")" == builds/aaaaaaaaaaaa ]] || { echo broken > "${state}.running"; exit 0; }
                cp "${STUB_ROOT}/root/etc/rateguru-live-updates/sites.json" "${state}.running" ;;
        esac
        BASH);

    $write('nginx', <<<'BASH'
        [[ "$*" == "-t -q -c ${STUB_ROOT}/root/etc/nginx/nginx.conf.new" ]] || exit 2
        [[ ! -e "${STUB_ROOT}/nginx-t-fails" ]] || { echo 'nginx: [emerg] host not found in upstream' >&2; exit 1; }
        BASH);

    // Another --apply holds the lock when told so, and the disk has no room for the unit.
    $write('flock', '[[ ! -e "${STUB_ROOT}/lock-is-held" ]]');
    $write('install', <<<'BASH'
        [[ ! -e "${STUB_ROOT}/disk-full" || "${*: -1}" != *.service.new ]] || { echo 'install: No space left on device' >&2; exit 1; }
        exec "${REAL_INSTALL}" "$@"
        BASH);

    // ask-sites.php is answered from what the "process" was started with.
    $write('php', <<<'BASH'
        if [[ "$1" == */ask-sites.php ]]; then
            cmp -s "$2" "${STUB_ROOT}/service.running" || { echo 'site 1 (example.test): HTTP/1.1 401 Unauthorized' >&2; exit 1; }
            echo '3 412'
            exit 0
        fi
        exec "${REAL_PHP}" "$@"
        BASH);

    return ['scratch' => $scratch, 'root' => $root, 'env' => [
        'PATH' => $scratch.'/bin:'.getenv('PATH'),
        'HOME' => $scratch,
        'TMPDIR' => $scratch,
        'STUB_ROOT' => $scratch,
        'REAL_PHP' => PHP_BINARY,
        'REAL_INSTALL' => '/usr/bin/install',
        'RATEGURU_ALLOW_TEST_OVERRIDES' => 'true',
        'RATEGURU_LIVEUPDATES_EUID' => '0',
        'RATEGURU_LIVEUPDATES_FS_ROOT' => $root,
        'RATEGURU_LIVEUPDATES_BUNDLE_DIR' => $scratch.'/bundle',
        'RATEGURU_LIVEUPDATES_PHP_BIN' => $scratch.'/bin/php',
        'RATEGURU_LIVEUPDATES_SYSTEMCTL_BIN' => $scratch.'/bin/systemctl',
        'RATEGURU_LIVEUPDATES_FLOCK_BIN' => $scratch.'/bin/flock',
        'RATEGURU_LIVEUPDATES_NGINX_BIN' => $scratch.'/bin/nginx',
        'RATEGURU_LIVEUPDATES_ANSWER_WAIT' => '1',
        'RATEGURU_LIVEUPDATES_RELOAD_WAIT' => '1',
    ]];
}

/** @return array{0: int, 1: string} */
function liveUpdatesRun(array $host, string $mode): array
{
    $process = proc_open(
        ['bash', base_path('infrastructure/scripts/install-live-updates'), '--'.$mode],
        [1 => ['pipe', 'w'], 2 => ['redirect', 1]],
        $pipes,
        null,
        $host['env'],
    );
    $output = stream_get_contents($pipes[1]);

    return [proc_close($process), $output];
}

function liveUpdatesBuildId(array $host): string
{
    return trim(liveUpdatesRun($host, 'build-id')[1]);
}

/** The bundle as the prepare action leaves it, for this checkout's code unless another build is named. */
function liveUpdatesBundle(array $host, ?string $build = null): void
{
    $service = $host['scratch'].'/service';
    @mkdir($service.'/vendor', 0o755, true);
    touch($service.'/artisan');
    file_put_contents($service.'/vendor/autoload.php', "<?php\n");

    $archive = $host['scratch'].'/bundle/live-updates.tar.gz';
    exec('tar -czf '.escapeshellarg($archive).' -C '.escapeshellarg($service).' .');
    file_put_contents($host['scratch'].'/bundle/manifest.json', json_encode([
        'build' => $build ?? liveUpdatesBuildId($host),
        'sha256' => hash_file('sha256', $archive),
    ]));
}

/** A build another checkout installed, its service running. */
function liveUpdatesEarlierBuild(array $host): void
{
    $code = $host['root'].'/opt/rateguru-live-updates';
    mkdir($code.'/builds/aaaaaaaaaaaa', 0o755, true);
    touch($code.'/builds/aaaaaaaaaaaa/artisan');
    symlink('builds/aaaaaaaaaaaa', $code.'/current');
}

/** @return list<string> */
function liveUpdatesServiceLog(array $host): array
{
    return is_file($host['scratch'].'/service.log') ? file($host['scratch'].'/service.log', FILE_IGNORE_NEW_LINES) : [];
}

beforeEach(function () {
    $this->host = liveUpdatesHost();
});

afterEach(function () {
    File::deleteDirectory($this->host['scratch']);
});

it('installs the service, starts it with the host, and changes nothing the second time', function () {
    liveUpdatesBundle($this->host);
    $build = liveUpdatesBuildId($this->host);

    expect($build)->toMatch('/^[0-9a-f]{12}$/');

    // Before: a verification fails, since this bundle could install it.
    [$exit, $output] = liveUpdatesRun($this->host, 'verify');
    expect($exit)->toBe(1, $output)->and($output)->toContain('LIVE-UPDATES off');

    [$exit, $output] = liveUpdatesRun($this->host, 'apply');
    expect($exit)->toBe(0, $output)
        ->and($output)->toContain("LIVE-UPDATES on — build {$build}, sites staging-main tits-guru, 127.0.0.1:18090")
        ->toContain('3 of 50 connections open')
        ->toContain('412 of 850 connections open')
        ->and(liveUpdatesServiceLog($this->host))->toBe(['restart', 'enable'])
        ->and(readlink($this->host['root'].'/opt/rateguru-live-updates/current'))->toBe('builds/'.$build)
        ->and(file_get_contents($this->host['root'].'/etc/systemd/system/rateguru-live-updates.service'))
        ->toBe(File::get(base_path('infrastructure/config/systemd/rateguru-live-updates.service')));

    // The secrets are root's alone, and never in the output.
    $file = $this->host['root'].'/etc/rateguru-live-updates/sites.json';
    $sites = json_decode(file_get_contents($file), true)['sites'];
    expect(substr(sprintf('%o', fileperms($file)), -4))->toBe('0600')
        ->and(substr(sprintf('%o', fileperms(dirname($file))), -4))->toBe('0700')
        ->and($output)->not->toContain($sites[0]['secret'])->not->toContain($sites[1]['secret']);

    [$exit, $output] = liveUpdatesRun($this->host, 'verify');
    expect($exit)->toBe(0, $output);

    [$exit, $output] = liveUpdatesRun($this->host, 'apply');
    expect($exit)->toBe(0, $output)
        ->and($output)->not->toContain('[apply]')
        ->and(liveUpdatesServiceLog($this->host))->toBe(['restart', 'enable']);
});

it('gives each site keys of its own, worked out from its APP_KEY and telling nothing of it', function () {
    liveUpdatesBundle($this->host);
    liveUpdatesRun($this->host, 'apply');

    $sites = json_decode(file_get_contents($this->host['root'].'/etc/rateguru-live-updates/sites.json'), true)['sites'];
    [$staging, $production] = $sites;

    expect($staging['hostnames'])->toBe(['rateguru.staging.myprojects.pp.ua'])
        ->and($staging['connections'])->toBe(50)
        ->and($staging['secret'])->toBe(bin2hex(hash_hkdf('sha256', 'base64:c3RhZ2luZw==', 32, 'live updates: secret')))
        ->and($staging['key'])->toBe(substr(bin2hex(hash_hkdf('sha256', 'base64:c3RhZ2luZw==', 32, 'live updates: key')), 0, 20))
        // The quotes around production's key are the file's, not the key's.
        ->and($production['secret'])->toBe(bin2hex(hash_hkdf('sha256', 'base64:cHJvZHVjdGlvbg==', 32, 'live updates: secret')))
        ->and($production['hostnames'])->toBe(['tits.guru'])
        ->and($production['key'])->not->toBe($staging['key']);
});

it('restarts the service when a site gets another APP_KEY, and says so before', function () {
    liveUpdatesBundle($this->host);
    liveUpdatesRun($this->host, 'apply');
    file_put_contents($this->host['root'].'/home/www/rateguru/staging/shared/.env', "APP_KEY=base64:YW5vdGhlcg==\n");

    [$exit, $output] = liveUpdatesRun($this->host, 'verify');
    expect($exit)->toBe(1, $output)
        ->and($output)->toMatch('/FAIL +sites/')
        ->toContain('runs, but does not answer a site on 127.0.0.1:18090: site 1 (example.test): HTTP/1.1 401 Unauthorized');

    [$exit, $output] = liveUpdatesRun($this->host, 'apply');
    expect($exit)->toBe(0, $output)->and(liveUpdatesServiceLog($this->host))->toBe(['restart', 'enable', 'restart']);
});

it('answers the sites that have an environment file, and leaves the others out until they do', function () {
    liveUpdatesBundle($this->host);
    unlink($this->host['root'].'/home/www/rateguru/production/tits-guru/shared/.env');

    [$exit, $output] = liveUpdatesRun($this->host, 'apply');
    expect($exit)->toBe(0, $output)
        ->and($output)->toContain('left out — tits-guru: no APP_KEY in /home/www/rateguru/production/tits-guru/shared/.env yet')
        ->toContain('sites staging-main, 127.0.0.1');

    // A host with no site at all yet: nothing is started, and nothing fails.
    $empty = liveUpdatesHost();
    liveUpdatesBundle($empty);
    File::delete([$empty['root'].'/home/www/rateguru/staging/shared/.env', $empty['root'].'/home/www/rateguru/production/tits-guru/shared/.env']);

    foreach (['apply', 'verify'] as $mode) {
        [$exit, $output] = liveUpdatesRun($empty, $mode);
        expect($exit)->toBe(0, $output)->and($output)->toContain('LIVE-UPDATES off — no site to answer');
    }
    expect(liveUpdatesServiceLog($empty))->toBe([]);
    File::deleteDirectory($empty['scratch']);
});

it('takes the service out, with its secrets, once no site is left to answer', function () {
    liveUpdatesBundle($this->host);
    liveUpdatesRun($this->host, 'apply');
    File::delete([$this->host['root'].'/home/www/rateguru/staging/shared/.env', $this->host['root'].'/home/www/rateguru/production/tits-guru/shared/.env']);

    // The verification asks for the run that does it: Prepare Host skips what verifies.
    [$exit, $output] = liveUpdatesRun($this->host, 'verify');
    expect($exit)->toBe(1, $output)->and($output)->toContain('installed, with no site to answer');

    [$exit, $output] = liveUpdatesRun($this->host, 'apply');
    expect($exit)->toBe(0, $output)
        ->and(is_file($this->host['scratch'].'/service.running'))->toBeFalse()
        ->and(is_file($this->host['root'].'/etc/rateguru-live-updates/sites.json'))->toBeFalse()
        ->and(is_file($this->host['root'].'/etc/systemd/system/rateguru-live-updates.service'))->toBeFalse();

    [$exit, $output] = liveUpdatesRun($this->host, 'verify');
    expect($exit)->toBe(0, $output);
});

it('refuses two sites with one APP_KEY, which would hear each other, and names no key', function () {
    liveUpdatesBundle($this->host);
    file_put_contents($this->host['root'].'/home/www/rateguru/production/tits-guru/shared/.env', "APP_KEY=base64:c3RhZ2luZw==\n");

    [$exit, $output] = liveUpdatesRun($this->host, 'apply');
    expect($exit)->toBe(1, $output)
        ->and($output)->toContain('staging-main and tits-guru have the same APP_KEY')
        ->not->toContain('c3RhZ2luZw')
        ->and(liveUpdatesServiceLog($this->host))->toBe([]);
});

it('never fails a run for want of a build: the host keeps the one it has, or none', function (?string $bundled, string $why) {
    $bundled === null || liveUpdatesBundle($this->host, $bundled);
    if ($bundled === 'damaged') {
        liveUpdatesBundle($this->host);
        file_put_contents($this->host['scratch'].'/bundle/live-updates.tar.gz', 'x', FILE_APPEND);
    }

    foreach (['apply', 'verify'] as $mode) {
        [$exit, $output] = liveUpdatesRun($this->host, $mode);
        expect($exit)->toBe(0, $output)->and($output)->toContain("LIVE-UPDATES off — not installed: {$why}");
    }
    expect(liveUpdatesServiceLog($this->host))->toBe([]);

    // With an earlier build on the host, that one is run and kept.
    liveUpdatesEarlierBuild($this->host);
    [$exit, $output] = liveUpdatesRun($this->host, 'apply');
    expect($exit)->toBe(0, $output)
        ->and($output)->toMatch('/WARN +build +aaaaaaaaaaaa, not this checkout\'s/')
        ->toContain('LIVE-UPDATES on — build aaaaaaaaaaaa');
})->with([
    'no build' => [null, 'this checkout carries no build of it'],
    'a build of other code' => ['bbbbbbbbbbbb', 'the build this checkout carries is not of its own code'],
    'a damaged build' => ['damaged', 'the build this checkout carries does not match its manifest'],
]);

it('puts back what was running when the new build does not come up', function () {
    liveUpdatesEarlierBuild($this->host);
    liveUpdatesRun($this->host, 'apply');
    expect(liveUpdatesServiceLog($this->host))->toBe(['restart', 'enable']);
    $sites = file_get_contents($this->host['root'].'/etc/rateguru-live-updates/sites.json');

    liveUpdatesBundle($this->host);
    touch($this->host['scratch'].'/broken-build');
    file_put_contents($this->host['root'].'/home/www/rateguru/staging/shared/.env', "APP_KEY=base64:YW5vdGhlcg==\n");

    [$exit, $output] = liveUpdatesRun($this->host, 'apply');
    expect($exit)->toBe(1, $output)
        ->and($output)->toContain('What was here before goes back')->toContain('did not come up as this checkout makes it')
        ->toContain('The earlier service answers its sites again.')
        ->and(readlink($this->host['root'].'/opt/rateguru-live-updates/current'))->toBe('builds/aaaaaaaaaaaa')
        ->and(file_get_contents($this->host['root'].'/etc/rateguru-live-updates/sites.json'))->toBe($sites)
        ->and(is_file($this->host['scratch'].'/service.running'))->toBeTrue();

    // One that was stopped goes back stopped: the rejected build does not run on in its place.
    unlink($this->host['scratch'].'/service.running');
    [$exit] = liveUpdatesRun($this->host, 'apply');
    expect($exit)->toBe(1)->and(is_file($this->host['scratch'].'/service.running'))->toBeFalse();

    // On a host that never had it, nothing of it is left running or starting with the host.
    $new = liveUpdatesHost();
    liveUpdatesBundle($new);
    touch($new['scratch'].'/broken-build');
    [$exit, $output] = liveUpdatesRun($new, 'apply');
    expect($exit)->toBe(1, $output)
        ->and(is_link($new['root'].'/opt/rateguru-live-updates/current'))->toBeFalse()
        ->and(is_file($new['root'].'/etc/systemd/system/rateguru-live-updates.service'))->toBeFalse()
        ->and(is_file($new['root'].'/etc/rateguru-live-updates/sites.json'))->toBeFalse()
        ->and(is_file($new['scratch'].'/service.running'))->toBeFalse();
    File::deleteDirectory($new['scratch']);
});

it('says so when the earlier service does not answer either, and stays in need of another run', function () {
    liveUpdatesEarlierBuild($this->host);
    liveUpdatesRun($this->host, 'apply');
    liveUpdatesBundle($this->host);
    touch($this->host['scratch'].'/broken-host');

    [$exit, $output] = liveUpdatesRun($this->host, 'apply');
    expect($exit)->toBe(1, $output)
        ->and($output)->toContain('The earlier service does not answer either (site 1 (example.test): HTTP/1.1 401 Unauthorized)')
        ->toContain('/opt/rateguru-live-updates/unfinished stays until one succeeds')
        ->and(readlink($this->host['root'].'/opt/rateguru-live-updates/current'))->toBe('builds/aaaaaaaaaaaa');

    unlink($this->host['scratch'].'/broken-host');
    [$exit, $output] = liveUpdatesRun($this->host, 'apply');
    expect($exit)->toBe(0, $output)
        ->and(is_file($this->host['root'].'/opt/rateguru-live-updates/unfinished'))->toBeFalse();
});

it('goes back when a file cannot be written, and leaves the running service alone', function () {
    liveUpdatesEarlierBuild($this->host);
    liveUpdatesRun($this->host, 'apply');
    $etc = $this->host['root'].'/etc';
    $before = [file_get_contents($etc.'/rateguru-live-updates/sites.json'), $unit = "[Unit]\nDescription=The one before\n"];
    file_put_contents($etc.'/systemd/system/rateguru-live-updates.service', $unit);

    liveUpdatesBundle($this->host);
    touch($this->host['scratch'].'/disk-full');
    file_put_contents($this->host['root'].'/home/www/rateguru/staging/shared/.env', "APP_KEY=base64:YW5vdGhlcg==\n");

    [$exit, $output] = liveUpdatesRun($this->host, 'apply');
    expect($exit)->toBe(1, $output)
        ->and($output)->toContain('No space left on device')->toContain('The earlier service answers its sites again.')
        ->and(readlink($this->host['root'].'/opt/rateguru-live-updates/current'))->toBe('builds/aaaaaaaaaaaa')
        ->and([
            file_get_contents($etc.'/rateguru-live-updates/sites.json'),
            file_get_contents($etc.'/systemd/system/rateguru-live-updates.service'),
        ])->toBe($before)
        ->and(glob($etc.'/{rateguru-live-updates,systemd/system}/*.{new,before}', GLOB_BRACE))->toBe([])
        ->and(is_file($this->host['root'].'/opt/rateguru-live-updates/unfinished'))->toBeFalse()
        // No connection was dropped for a run that came to nothing.
        ->and(liveUpdatesServiceLog($this->host))->toBe(['restart', 'enable']);
});

it('does not take the earlier process for the new build after a run that was cut off', function () {
    liveUpdatesEarlierBuild($this->host);
    liveUpdatesRun($this->host, 'apply');
    liveUpdatesBundle($this->host);
    touch($this->host['scratch'].'/cut-off');

    [$exit] = liveUpdatesRun($this->host, 'apply');
    expect($exit)->not->toBe(0)
        ->and(readlink($this->host['root'].'/opt/rateguru-live-updates/current'))->toBe('builds/'.liveUpdatesBuildId($this->host));

    // Its files are the new build's, and the earlier process answers with the same keys.
    [$exit, $output] = liveUpdatesRun($this->host, 'verify');
    expect($exit)->toBe(1, $output)->and($output)->toMatch('/FAIL +run +an --apply was cut off/');

    $restarts = count(liveUpdatesServiceLog($this->host));
    [$exit, $output] = liveUpdatesRun($this->host, 'apply');
    expect($exit)->toBe(0, $output)->and(liveUpdatesServiceLog($this->host))->toHaveCount($restarts + 1);

    [$exit, $output] = liveUpdatesRun($this->host, 'verify');
    expect($exit)->toBe(0, $output);
});

it('goes back to the build of before a run that was cut off, when the new one does not work', function (bool $bundled) {
    liveUpdatesEarlierBuild($this->host);
    liveUpdatesRun($this->host, 'apply');
    $sites = file_get_contents($file = $this->host['root'].'/etc/rateguru-live-updates/sites.json');
    $current = $this->host['root'].'/opt/rateguru-live-updates/current';

    // Cut off with the new build and another key in place, and the new build answers nobody.
    liveUpdatesBundle($this->host);
    file_put_contents($this->host['root'].'/home/www/rateguru/staging/shared/.env', "APP_KEY=base64:YW5vdGhlcg==\n");
    touch($this->host['scratch'].'/cut-off');
    liveUpdatesRun($this->host, 'apply');
    expect(readlink($current))->toBe('builds/'.liveUpdatesBuildId($this->host))->and(file_get_contents($file))->not->toBe($sites);

    // Nor does a run that fails before it has changed anything lose what there is to go back to.
    $manifest = $this->host['scratch'].'/bundle/manifest.json';
    file_put_contents($archive = $this->host['scratch'].'/bundle/live-updates.tar.gz', 'no archive');
    file_put_contents($manifest, json_encode(['build' => liveUpdatesBuildId($this->host), 'sha256' => hash_file('sha256', $archive)]));
    [$exit, $output] = liveUpdatesRun($this->host, 'apply');
    expect($exit)->toBe(1)->and($output)->toContain('the bundled build cannot be unpacked');
    liveUpdatesBundle($this->host);

    touch($this->host['scratch'].'/broken-build');
    $bundled || File::deleteDirectory($this->host['scratch'].'/bundle');
    [$exit, $output] = liveUpdatesRun($this->host, 'apply');

    expect($exit)->toBe($bundled ? 1 : 0, $output)
        ->and(readlink($current))->toBe('builds/aaaaaaaaaaaa')
        ->and(is_file($this->host['root'].'/opt/rateguru-live-updates/unfinished'))->toBeFalse()
        ->and(file_get_contents($this->host['scratch'].'/service.running'))->toBe(file_get_contents($file))
        ->and(file_get_contents($file) === $sites)->toBe($bundled);
})->with(['its build is bundled again' => true, 'no build is bundled' => false]);

it('puts the build it has in place again when its files are damaged', function () {
    liveUpdatesBundle($this->host);
    liveUpdatesRun($this->host, 'apply');
    $artisan = $this->host['root'].'/opt/rateguru-live-updates/current/vendor/autoload.php';
    $whole = file_get_contents($artisan);
    file_put_contents($artisan, '');
    unlink($this->host['scratch'].'/service.running');

    [$exit, $output] = liveUpdatesRun($this->host, 'apply');
    expect($exit)->toBe(0, $output)->and(file_get_contents($artisan))->toBe($whole)->not->toBe('');

    // One that answers the sites it was given is left as it is, though a site has another key now.
    file_put_contents($artisan, '');
    file_put_contents($this->host['root'].'/home/www/rateguru/staging/shared/.env', "APP_KEY=base64:YW5vdGhlcg==\n");
    [$exit, $output] = liveUpdatesRun($this->host, 'apply');
    expect($exit)->toBe(0, $output)->and(file_get_contents($artisan))->toBe('');
});

it('leaves a build to run when it is cut off while it deletes the one it replaced', function () {
    liveUpdatesBundle($this->host);
    liveUpdatesRun($this->host, 'apply');
    unlink($this->host['scratch'].'/service.running');

    $rm = $this->host['scratch'].'/bin/rm';
    file_put_contents($rm, "#!/usr/bin/env bash\n/usr/bin/rm \"\$@\"\n[[ \"\$*\" != *'/opt/rateguru-live-updates/builds/'* ]] || kill -KILL \"\${PPID}\"\n");
    chmod($rm, 0o755);
    expect(liveUpdatesRun($this->host, 'apply')[0])->not->toBe(0);
    unlink($rm);

    File::deleteDirectory($this->host['scratch'].'/bundle');
    [$exit, $output] = liveUpdatesRun($this->host, 'apply');
    expect($exit)->toBe(0, $output)->and($output)->toContain('LIVE-UPDATES on — build '.liveUpdatesBuildId($this->host));
});

it('runs the build of before again when that one is asked for after an upgrade that was cut off', function () {
    liveUpdatesBundle($this->host);
    liveUpdatesRun($this->host, 'apply');
    $before = liveUpdatesBuildId($this->host);
    $current = $this->host['root'].'/opt/rateguru-live-updates/current';

    // The code of another checkout, which is another build.
    $upgrade = $this->host;
    $upgrade['env']['RATEGURU_LIVEUPDATES_SOURCE_DIR'] = $other = $this->host['scratch'].'/other-checkout';
    mkdir($other);
    foreach (['host', 'config', 'bootstrap'] as $directory) {
        File::copyDirectory(base_path('infrastructure/live-updates/'.$directory), $other.'/'.$directory);
    }
    file_put_contents($other.'/composer.lock', '{}');
    liveUpdatesBundle($upgrade);
    touch($this->host['scratch'].'/cut-off');
    liveUpdatesRun($upgrade, 'apply');
    expect(readlink($current))->toBe('builds/'.liveUpdatesBuildId($upgrade))->not->toBe('builds/'.$before);

    liveUpdatesBundle($this->host);
    [$exit, $output] = liveUpdatesRun($this->host, 'apply');
    expect($exit)->toBe(0, $output)
        ->and($output)->toContain("LIVE-UPDATES on — build {$before}")
        ->and(readlink($current))->toBe('builds/'.$before);
});

it('starts the earlier service again though it was between two starts of its own', function () {
    liveUpdatesEarlierBuild($this->host);
    liveUpdatesRun($this->host, 'apply');
    liveUpdatesBundle($this->host);
    touch($this->host['scratch'].'/broken-build');
    touch($this->host['scratch'].'/starts-again');
    unlink($this->host['scratch'].'/service.running');

    [$exit, $output] = liveUpdatesRun($this->host, 'apply');
    expect($exit)->toBe(1, $output)->and($output)->toContain('The earlier service answers its sites again.');
});

it('reads an APP_KEY as the site does, and leaves out a site whose key it cannot', function (string $line, bool $read) {
    liveUpdatesBundle($this->host);
    liveUpdatesRun($this->host, 'apply');
    $sites = file_get_contents($file = $this->host['root'].'/etc/rateguru-live-updates/sites.json');
    file_put_contents($this->host['root'].'/home/www/rateguru/staging/shared/.env', $line."\n");

    [$exit, $output] = liveUpdatesRun($this->host, 'apply');
    expect($exit)->toBe(0, $output)->and(file_get_contents($file) === $sites)->toBe($read)
        ->and(str_contains($output, 'left out — staging-main: the APP_KEY in /home/www/rateguru/staging/shared/.env is not written out plainly'))->toBe(! $read)
        ->and($output)->not->toContain('c3RhZ2luZw');

    // The site's own reader makes the same of the line.
    expect(Dotenv\Dotenv::parse($line)['APP_KEY'] === 'base64:c3RhZ2luZw==')->toBe($read);
})->with([
    'spaces after it' => ["APP_KEY=base64:c3RhZ2luZw== \t", true],
    'a comment after it' => ['APP_KEY=base64:c3RhZ2luZw== # of staging', true],
    'quotes, and a comment after them' => ['APP_KEY="base64:c3RhZ2luZw==" # of staging', true],
    'single quotes' => ["APP_KEY='base64:c3RhZ2luZw=='", true],
    'a reference to another' => ['APP_KEY="base64:${SECRET}"', false],
]);

it('changes nothing while another --apply is running, and can still be asked', function () {
    liveUpdatesBundle($this->host);
    liveUpdatesRun($this->host, 'apply');
    touch($this->host['scratch'].'/lock-is-held');
    file_put_contents($this->host['root'].'/home/www/rateguru/staging/shared/.env', "APP_KEY=base64:YW5vdGhlcg==\n");
    // A copy the running one keeps is not this run's to clear away.
    touch($kept = $this->host['root'].'/etc/rateguru-live-updates/sites.json.before');

    [$exit, $output] = liveUpdatesRun($this->host, 'apply');
    expect($exit)->toBe(1, $output)
        ->and($output)->toContain('another --apply of the live-updates service is running')
        ->and(liveUpdatesServiceLog($this->host))->toBe(['restart', 'enable']);

    [, $output] = liveUpdatesRun($this->host, 'verify');
    expect($output)->toContain('LIVE-UPDATES off — not as --apply leaves it')->and(is_file($kept))->toBeTrue();
});

it('refuses a configuration one process cannot serve before anything is touched', function (int $port, array $connections) {
    liveUpdatesBundle($this->host);
    $config = $this->host['scratch'].'/live-updates.json';
    file_put_contents($config, json_encode(['schema_version' => 1, 'port' => $port, 'connections' => $connections]));
    $this->host['env']['RATEGURU_LIVEUPDATES_SOURCE_CONFIG'] = $config;

    [$exit, $output] = liveUpdatesRun($this->host, 'apply');
    expect($exit)->toBe(1, $output)
        ->and($output)->toContain('is not the live-updates configuration: a port from 1024 to 32767')
        ->and(is_dir($this->host['root'].'/opt'))->toBeFalse()
        ->and(is_dir($this->host['root'].'/etc/rateguru-live-updates'))->toBeFalse()
        ->and(liveUpdatesServiceLog($this->host))->toBe([]);
})->with([
    'a port of the system' => [1023, ['staging-main' => 50]],
    'a port connections go out from' => [32768, ['staging-main' => 50]],
    'a site with no connection' => [18090, ['staging-main' => 0, 'tits-guru' => 850]],
    'more connections than one process watches' => [18090, ['staging-main' => 51, 'tits-guru' => 850]],
]);

it('keeps the build before the one in use, and no older one', function () {
    liveUpdatesEarlierBuild($this->host);
    $builds = $this->host['root'].'/opt/rateguru-live-updates/builds';
    mkdir($builds.'/cccccccccccc');
    mkdir($builds.'/.new-abandoned');
    liveUpdatesBundle($this->host);

    [$exit, $output] = liveUpdatesRun($this->host, 'apply');
    $kept = array_values(array_diff(scandir($builds), ['.', '..']));
    sort($kept);
    $expected = ['aaaaaaaaaaaa', liveUpdatesBuildId($this->host)];
    sort($expected);

    expect($exit)->toBe(0, $output)->and($kept)->toBe($expected);

    // Nor does the next run, which replaces nothing, take the one before it away.
    [$exit, $output] = liveUpdatesRun($this->host, 'apply');
    expect($exit)->toBe(0, $output)->and(is_dir($builds.'/aaaaaaaaaaaa'))->toBeTrue();
});

it('changes nothing in its read-only modes, and refuses anyone but root', function () {
    liveUpdatesBundle($this->host);

    [$exit, $output] = liveUpdatesRun($this->host, 'check');
    expect($exit)->toBe(1, $output)
        ->and($output)->toMatch('/DRIFT +build +none, not this checkout\'s/')
        ->and(is_dir($this->host['root'].'/opt'))->toBeFalse()
        ->and(is_dir($this->host['root'].'/etc/rateguru-live-updates'))->toBeFalse()
        ->and(liveUpdatesServiceLog($this->host))->toBe([]);

    $this->host['env']['RATEGURU_LIVEUPDATES_EUID'] = '1000';
    [$exit, $output] = liveUpdatesRun($this->host, 'apply');
    expect($exit)->toBe(1)->and($output)->toContain('--apply must run as root');
});

// --- The service itself -------------------------------------------------------

it('reads every site as an application of its own and listens on the host\'s own address alone', function () {
    $file = $this->host['scratch'].'/sites.json';
    file_put_contents($file, json_encode(['port' => 18090, 'sites' => [
        ['id' => 'one', 'key' => 'one', 'secret' => 'first', 'hostnames' => ['one.test'], 'connections' => 50],
        ['id' => 'two', 'key' => 'two', 'secret' => 'second', 'hostnames' => ['two.test', 'www.two.test'], 'connections' => 850],
    ]]));
    $_SERVER['LIVE_UPDATES_SITES'] = $file;

    try {
        $config = require base_path('infrastructure/live-updates/config/reverb.php');
    } finally {
        unset($_SERVER['LIVE_UPDATES_SITES']);
    }

    expect($config['servers']['reverb'])->toMatchArray(['host' => '127.0.0.1', 'port' => 18090])
        ->and(array_column($config['apps']['apps'], 'secret', 'key'))->toBe(['one' => 'first', 'two' => 'second'])
        ->and(array_column($config['apps']['apps'], 'max_connections', 'key'))->toBe(['one' => 50, 'two' => 850])
        ->and($config['apps']['apps'][1]['allowed_origins'])->toBe(['two.test', 'www.two.test']);
});

/** The Nginx configuration of HOST, and how often Nginx was told to read it again. @return array{0: string, 1: int} */
function liveUpdatesNginx(array $host): array
{
    $log = $host['scratch'].'/nginx.log';

    return [file_get_contents($host['root'].'/etc/nginx/nginx.conf'), is_file($log) ? substr_count(file_get_contents($log), "reload\n") : 0];
}

it('raises what one Nginx worker holds, so that open pages never turn the visitors away', function () {
    liveUpdatesBundle($this->host);
    $roomy = str_replace(["events {\n", 'worker_connections 768;'], ["worker_rlimit_nofile 8192;\nevents {\n", 'worker_connections 4096;'], LIVE_UPDATES_NGINX_CONF);

    [$exit, $output] = liveUpdatesRun($this->host, 'check');
    expect($exit)->toBe(1)->and($output)->toContain('a worker holds 768 connections: a few hundred open pages would fill one');

    [$exit, $output] = liveUpdatesRun($this->host, 'apply');
    expect($exit)->toBe(0, $output)
        ->and($output)->toContain('a worker holds 4096 connections')
        ->and(liveUpdatesNginx($this->host))->toBe([$roomy, 1])
        ->and(glob($this->host['root'].'/etc/nginx/*'))->toBe([$this->host['root'].'/etc/nginx/nginx.conf']);

    // Once is enough, and what somebody raised further stays.
    expect(liveUpdatesRun($this->host, 'apply')[0])->toBe(0);
    $further = str_replace(['8192', '4096'], ['65536', '10000'], $roomy);
    file_put_contents($this->host['root'].'/etc/nginx/nginx.conf', $further);
    expect(liveUpdatesRun($this->host, 'apply')[0])->toBe(0)
        ->and(liveUpdatesNginx($this->host))->toBe([$further, 1]);

    // Only the lower of the two is raised.
    file_put_contents($this->host['root'].'/etc/nginx/nginx.conf', str_replace('65536', '1024', $further));
    expect(liveUpdatesRun($this->host, 'check')[1])->toContain('a worker may open 1024 files')->not->toContain('a worker holds');
    expect(liveUpdatesRun($this->host, 'apply')[0])->toBe(0)
        ->and(liveUpdatesNginx($this->host))->toBe([str_replace('65536', '8192', $further), 2]);

    // Every page twice, and at least as much again for the visitors.
    preg_match_all('/^(MAX_CONNECTIONS|NGINX_WORKER_CONNECTIONS|NGINX_WORKER_FILES)=(\d+)$/m', File::get(base_path('infrastructure/scripts/install-live-updates')), $numbers);
    [$pages, $connections, $files] = array_map(intval(...), $numbers[2]);
    expect($connections)->toBeGreaterThanOrEqual(4 * $pages)->and($files)->toBeGreaterThanOrEqual(2 * $connections);
});

it('leaves Nginx as it was when it does not take more room', function (string $trouble, string $said, int $reloads) {
    liveUpdatesBundle($this->host);
    touch($this->host['scratch'].'/'.$trouble);

    [$exit, $output] = liveUpdatesRun($this->host, 'apply');

    expect($exit)->toBe(1)
        ->and($output)->toContain($said)
        ->and(liveUpdatesNginx($this->host))->toBe([LIVE_UPDATES_NGINX_CONF, $reloads])
        ->and(glob($this->host['root'].'/etc/nginx/*'))->toHaveCount(1);

    // The service itself is up, and the next run makes up for it.
    unlink($this->host['scratch'].'/'.$trouble);
    [$exit, $output] = liveUpdatesRun($this->host, 'apply');
    expect($exit)->toBe(0, $output)->and($output)->toContain('LIVE-UPDATES on')->not->toContain('restarting');
})->with([
    'nginx -t refuses the file' => ['nginx-t-fails', 'so it stays as it was: nginx: [emerg] host not found in upstream', 0],
    'the reload fails' => ['nginx-reload-fails', 'Nginx could not be reloaded, so /etc/nginx/nginx.conf is as it was', 1],
]);

it('owes Nginx a reload until its workers run on the room made for them', function () {
    liveUpdatesBundle($this->host);
    $nginx = $this->host['root'].'/etc/nginx/nginx.conf';
    touch($this->host['scratch'].'/nginx-keeps-its-workers');

    [$exit, $output] = liveUpdatesRun($this->host, 'apply');
    expect($exit)->toBe(1)->and($output)->toContain('were not seen to run on /etc/nginx/nginx.conf within 1 seconds');

    [$exit, $output] = liveUpdatesRun($this->host, 'verify');
    expect($exit)->toBe(1)->and($output)->toContain('Nginx was never seen to run on the room')->not->toContain('a worker holds 4096');

    // Edited since, and the reload that is owed fails: the edit stays, and so does what is owed.
    unlink($this->host['scratch'].'/nginx-keeps-its-workers');
    file_put_contents($nginx, $edited = str_replace('sendfile on;', 'sendfile off;', file_get_contents($nginx)));
    touch($this->host['scratch'].'/nginx-reload-fails');
    [$exit, $output] = liveUpdatesRun($this->host, 'apply');
    expect($exit)->toBe(1)->and($output)->toContain('the next --apply tries again')
        ->and(liveUpdatesNginx($this->host))->toBe([$edited, 2])
        ->and(liveUpdatesRun($this->host, 'verify')[0])->toBe(1);

    unlink($this->host['scratch'].'/nginx-reload-fails');
    expect(liveUpdatesRun($this->host, 'apply')[0])->toBe(0)
        ->and(liveUpdatesNginx($this->host))->toBe([$edited, 3])
        ->and(liveUpdatesRun($this->host, 'verify')[0])->toBe(0)
        ->and(glob($nginx.'*'))->toBe([$nginx]);
});

it('takes no other worker for one that runs on the room made for it', function (string $trouble) {
    liveUpdatesBundle($this->host);
    $proc = $this->host['root'].'/proc';
    if ($trouble === 'one ended by itself') {
        // The master refuses the file: one worker of before goes on, and another was started on what was there before.
        touch($this->host['scratch'].'/nginx-keeps-its-workers');
        file_put_contents($this->host['scratch'].'/bin/sleep', "#!/usr/bin/env bash\nprintf '101 201 ' > {$proc}/100/task/100/children\n/usr/bin/sleep \"\$1\"\n");
        chmod($this->host['scratch'].'/bin/sleep', 0o755);
    } elseif ($trouble === 'the new ones hold no more') {
        file_put_contents($proc.'/201/limits', "Max open files            1024                 524288               files\n");
    } else {
        $this->host['env']['STUB_NGINX_MASTER'] = '0';
    }

    [$exit, $output] = liveUpdatesRun($this->host, 'apply');
    expect($exit)->toBe(1, $output)->and($output)->toContain('were not seen to run on /etc/nginx/nginx.conf within 1 seconds');
    [$exit, $output] = liveUpdatesRun($this->host, 'verify');
    expect($exit)->toBe(1, $output)->and($output)->toContain('Nginx was never seen to run on the room');
})->with(['one ended by itself', 'the new ones hold no more', 'systemd knows no master']);

it('sees an Nginx that runs without the room its file makes, whoever wrote the file', function () {
    liveUpdatesBundle($this->host);
    liveUpdatesRun($this->host, 'apply');
    file_put_contents($this->host['root'].'/proc/100/task/100/children', '101 102 ');

    [$exit, $output] = liveUpdatesRun($this->host, 'verify');
    expect($exit)->toBe(1, $output)->and($output)->toContain('Nginx was never seen to run on the room');
    [$exit, $output] = liveUpdatesRun($this->host, 'apply');
    expect($exit)->toBe(0, $output)->and(liveUpdatesNginx($this->host)[1])->toBe(2);
});

it('leaves alone a copy of nginx.conf that somebody else put beside it', function () {
    liveUpdatesBundle($this->host);
    $copy = $this->host['root'].'/etc/nginx/nginx.conf.before';
    file_put_contents($copy, "# an administrator's own\n");
    touch($this->host['scratch'].'/nginx-reload-fails');

    expect(liveUpdatesRun($this->host, 'apply')[0])->toBe(1)
        ->and(liveUpdatesNginx($this->host)[0])->toBe(LIVE_UPDATES_NGINX_CONF);

    unlink($this->host['scratch'].'/nginx-reload-fails');
    expect(liveUpdatesRun($this->host, 'apply')[0])->toBe(0)
        ->and(file_get_contents($copy))->toBe("# an administrator's own\n");
});

it('says so where it cannot tell what an Nginx worker holds, and changes nothing', function (?string $conf, int $exit, string $said) {
    liveUpdatesBundle($this->host);
    $file = $this->host['root'].'/etc/nginx/nginx.conf';
    $conf === null ? unlink($file) : file_put_contents($file, $conf);

    [$status, $output] = liveUpdatesRun($this->host, 'apply');

    expect($status)->toBe($exit, $output)
        ->and($output)->toContain($said)
        ->and(is_file($file) ? file_get_contents($file) : null)->toBe($conf)
        ->and(is_file($this->host['scratch'].'/nginx.log'))->toBeFalse();
})->with([
    'the number in a file of its own' => [str_replace("\tworker_connections 768;\n", "\tinclude events.conf;\n", LIVE_UPDATES_NGINX_CONF), 1, 'hold both on lines of their own: worker_connections 4096; and worker_rlimit_nofile 8192;'],
    'the number twice' => [LIVE_UPDATES_NGINX_CONF."worker_connections 1024;\n", 1, 'is not laid out as Ubuntu lays it out'],
    'no Nginx' => [null, 0, 'no page reaches the service through this host'],
]);

it('makes the room while Nginx is stopped, for when it starts', function () {
    liveUpdatesBundle($this->host);
    touch($this->host['scratch'].'/nginx-stopped');

    expect(liveUpdatesRun($this->host, 'apply')[0])->toBe(0)
        ->and(liveUpdatesNginx($this->host)[0])->toContain('worker_connections 4096;')
        ->and(liveUpdatesNginx($this->host)[1])->toBe(0);
});

it('keeps every site together below what one process can watch, at Nginx too', function () {
    $config = json_decode(File::get(base_path('infrastructure/config/live-updates.json')), true);
    // Each site's own Nginx, as its host serves it.
    $sites = ['staging-main' => stagingVhost(), 'tits-guru' => publicHttpsRender('public-active')];

    // stream_select() stops the process at descriptor 1024.
    expect(array_sum($config['connections']))->toBeLessThanOrEqual(900)
        ->and(array_keys($sites))->toEqualCanonicalizing(array_keys($config['connections']));

    foreach ($sites as $name => $site) {
        preg_match('/limit_conn \w+ (\d+);/', $site, $limit);

        expect((int) $limit[1])->toBe($config['connections'][$name] + 10, $name)
            ->and($site)->toContain("proxy_pass http://127.0.0.1:{$config['port']}/app/;");

        // The password and the cookies a browser sends stop at Nginx.
        expect($site)->toContain('proxy_set_header Authorization "";')->toContain('proxy_set_header Cookie "";');

        // The address Reverb is published to through never leaves the host.
        expect($site)->not->toContain("{$config['port']}/apps")
            ->and(substr_count($site, (string) $config['port']))->toBe(1);
    }
});

it('is installed and spoken to for real in CI, whose result decides the run', function () {
    $ci = Yaml::parseFile(base_path('.github/workflows/ci.yml'));
    $job = $ci['jobs']['live-updates-real-reverb'];
    $run = implode("\n", array_column($job['steps'], 'run'));

    // It runs a script as root: no write permission, no token in the checkout, no secret.
    expect($job['permissions'])->toBe(['contents' => 'read'])
        ->and($job['steps'][0]['with'])->toBe(['persist-credentials' => false])
        ->and(json_encode($job))->not->toContain('secrets.');

    // The build Prepare Host makes, not one of the check's own.
    expect($run)->toContain('.github/actions/prepare-rateguru-host/build-live-updates --output infrastructure/build/live-updates')
        ->toContain('tests/Support/real-live-updates/scenario.sh "${GITHUB_WORKSPACE}"')
        ->toContain('sudo systemctl restart nginx');

    $summary = $ci['jobs']['ci-summary'];
    $verdict = collect($summary['steps'])->first(
        fn (array $step): bool => str_contains($step['run'] ?? '', 'At least one CI job did not succeed.'),
    );
    expect($summary['needs'])->toContain('live-updates-real-reverb')
        ->and($verdict['env']['LIVE_UPDATES_REAL_REVERB_RESULT'])->toBe("\${{ needs['live-updates-real-reverb'].result }}")
        ->and($verdict['run'])->toContain('"$LIVE_UPDATES_REAL_REVERB_RESULT"');
});
