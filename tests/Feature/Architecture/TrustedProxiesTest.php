<?php

use Illuminate\Support\Facades\File;
use Symfony\Component\Process\Process;

/*
 * The visitor's own address behind a proxy: install-trusted-proxies, which
 * writes the proxy's addresses into Nginx's http block for every site and
 * installs their daily refresh, and refresh-trusted-proxies, which takes a new
 * list only once it is whole and valid and nginx -t accepts it
 * (infrastructure/runbooks/public-site.md, "The visitor's address behind a
 * proxy").
 */

const TRUSTED_PROXIES_FILE = '/etc/nginx/conf.d/rateguru-trusted-proxies.conf';
const TRUSTED_PROXIES_STATE = '/var/lib/rateguru-trusted-proxies/state.json';
const TRUSTED_PROXIES_SETTINGS = '/var/lib/rateguru-trusted-proxies/settings.json';
const TRUSTED_PROXIES_REFRESHER = '/usr/local/sbin/rateguru-refresh-trusted-proxies';
const TRUSTED_PROXIES_TIMER = '/etc/systemd/system/rateguru-trusted-proxies.timer';
const TRUSTED_PROXIES_SERVICE = '/etc/systemd/system/rateguru-trusted-proxies.service';

/** A simulated host: Nginx's conf.d, systemd's unit directory, the operations lock directory, and stubs. */
function trustedProxiesHost(): array
{
    $root = makeScratchDir('trusted-proxies', [
        '', '/fs/etc/nginx/conf.d', '/fs/etc/systemd/system', '/fs/usr/local/sbin', '/fs/var/lib',
        '/fs/home/www/rateguru/run', '/bin', '/state', '/state/sources', '/log',
    ]);
    touch($root.'/state/nginx-active');

    $stubs = [
        'nginx' => <<<'SH'
            #!/bin/bash
            echo "nginx $*" >> "$LOG/nginx.log"
            [[ "$1" == -t ]] || exit 64
            # A run stopped dead while Nginx tests what it wrote, before any reload.
            [[ -f "$STATE/nginx-t-kill" ]] && { rm -f "$STATE/nginx-t-kill"; kill -KILL "$PPID"; exit 1; }
            [[ -f "$STATE/nginx-t-fail-always" ]] && { echo "nginx: [emerg] a site of someone else's is refused" >&2; exit 1; }
            # The list refused while it is there, as a real nginx refuses a directive it cannot take.
            [[ -f "$STATE/nginx-t-fail" && -f "$FS/etc/nginx/conf.d/rateguru-trusted-proxies.conf" ]] && { echo "nginx: [emerg] invalid parameter in /etc/nginx/conf.d/rateguru-trusted-proxies.conf:12" >&2; exit 1; }
            echo "nginx: configuration file /etc/nginx/nginx.conf test is successful" >&2
            SH,
        'systemctl' => <<<'SH'
            #!/bin/bash
            echo "systemctl $*" >> "$LOG/systemctl.log"
            unit="${*: -1}"
            case "$1" in
                is-active) [[ -f "$STATE/${unit}-active" ]] ;;
                is-enabled) [[ -f "$STATE/${unit}-enabled" ]] ;;
                enable) touch "$STATE/${unit}-enabled"; [[ "$*" == *--now* ]] && touch "$STATE/${unit}-active"; true ;;
                disable) rm -f "$STATE/${unit}-enabled"; [[ "$*" == *--now* ]] && rm -f "$STATE/${unit}-active"; true ;;
                start) touch "$STATE/${unit}-active" ;;
                stop) [[ -f "$STATE/stop-fail" ]] && exit 1; rm -f "$STATE/${unit}-active" ;;
                daemon-reload) true ;;
                reload) [[ -f "$STATE/reload-kill" ]] && { rm -f "$STATE/reload-kill"; kill -KILL "$PPID"; exit 1; }
                    [[ -f "$STATE/reload-fail" ]] && exit 1; echo "reload $unit" >> "$LOG/reloads.log" ;;
                *) exit 64 ;;
            esac
            SH,
        // The proxy's published lists, from the files a test lays out by their URL's last part.
        'curl' => <<<'SH'
            #!/bin/bash
            echo "curl $*" >> "$LOG/curl.log"
            url="${*: -1}"
            name="${url##*/}"
            # Whether the host was held while the list was fetched: free, unless the refresh itself held it.
            if (exec 9>>"$LOCK_FILE" && flock -n -x 9) 2>/dev/null; then echo free >> "$LOG/lock-while-fetching.log"; else echo held >> "$LOG/lock-while-fetching.log"; fi
            [[ -f "$STATE/sources/${name}.fail" ]] && { echo "curl: (22) The requested URL returned error: 503" >&2; exit 22; }
            [[ -f "$STATE/sources/${name}" ]] || { echo "curl: (6) Could not resolve host" >&2; exit 6; }
            # The first fetch of a run waits while the test holds it, so another run can overlap it.
            if [[ -f "$STATE/hold-first-fetch" ]] && mkdir "$STATE/hold-claimed" 2>/dev/null; then
                while [[ -f "$STATE/hold-first-fetch" ]]; do sleep 0.1; done
            fi
            # A transfer that succeeds with a word of curl's own on the side.
            [[ -f "$STATE/sources/${name}.warn" ]] && echo "Warning: 192.0.2.0/24 is not where this was meant to go" >&2
            cat "$STATE/sources/${name}"
            SH,
    ];

    foreach ($stubs as $name => $body) {
        file_put_contents($root.'/bin/'.$name, preg_replace('/^ {4}/m', '', $body)."\n");
        chmod($root.'/bin/'.$name, 0o755);
    }

    return ['root' => $root, 'fs' => $root.'/fs', 'state' => $root.'/state', 'log' => $root.'/log', 'bin' => $root.'/bin'];
}

/** The committed config's ranges, as committed. */
function trustedProxiesSeed(): array
{
    return json_decode(File::get(base_path('infrastructure/config/trusted-proxies.json')), true)['ranges'];
}

/** RANGES as the file holds them: sorted byte by byte, each once. */
function trustedProxiesSorted(array $ranges): array
{
    $ranges = array_values(array_unique($ranges));
    sort($ranges, SORT_STRING);

    return $ranges;
}

/** The published lists as the stub serves them: RANGES split by family into ips-v4 and ips-v6. */
function trustedProxiesPublish(array $host, array $ranges): void
{
    $v4 = array_values(array_filter($ranges, fn (string $range): bool => ! str_contains($range, ':')));
    $v6 = array_values(array_filter($ranges, fn (string $range): bool => str_contains($range, ':')));
    file_put_contents($host['state'].'/sources/ips-v4', implode("\n", $v4)."\n");
    file_put_contents($host['state'].'/sources/ips-v6', implode("\n", $v6));
}

function trustedProxiesEnv(array $host, array $extra = []): array
{
    return [
        'RATEGURU_ALLOW_TEST_OVERRIDES' => 'true',
        'RATEGURU_TRUSTEDPROXIES_EUID' => '0',
        'RATEGURU_TRUSTEDPROXIES_FS_ROOT' => $host['fs'],
        'RATEGURU_TRUSTEDPROXIES_NGINX_BIN' => $host['bin'].'/nginx',
        'RATEGURU_TRUSTEDPROXIES_SYSTEMCTL_BIN' => $host['bin'].'/systemctl',
        'RATEGURU_TRUSTEDPROXIES_CURL_BIN' => $host['bin'].'/curl',
        'RATEGURU_TRUSTEDPROXIES_FILE_OWNER' => posix_getpwuid(posix_geteuid())['name'],
        'RATEGURU_TRUSTEDPROXIES_FILE_GROUP' => posix_getgrgid(posix_getegid())['name'],
        'RATEGURU_HOST_LOCK_ROOT' => $host['fs'].'/home/www/rateguru/run',
        'FS' => $host['fs'],
        'LOCK_FILE' => $host['fs'].'/home/www/rateguru/run/host-infrastructure.lock',
        'STATE' => $host['state'],
        'LOG' => $host['log'],
        ...$extra,
    ];
}

/** @return array{int, string} */
function trustedProxiesInstall(array $host, string $mode, array $extra = []): array
{
    $process = new Process([base_path('infrastructure/scripts/install-trusted-proxies'), '--'.$mode], null, trustedProxiesEnv($host, $extra));
    $process->run();

    return [$process->getExitCode(), $process->getOutput().$process->getErrorOutput()];
}

/** @return array{int, string} the installed refresh, as the timer runs it */
function trustedProxiesRefresh(array $host): array
{
    $process = new Process([$host['fs'].TRUSTED_PROXIES_REFRESHER], null, trustedProxiesEnv($host));
    $process->run();

    return [$process->getExitCode(), $process->getOutput().$process->getErrorOutput()];
}

function trustedProxiesLog(array $host, string $name): string
{
    return is_file($host['log'].'/'.$name) ? (string) file_get_contents($host['log'].'/'.$name) : '';
}

function trustedProxiesResetLogs(array $host): void
{
    foreach (glob($host['log'].'/*') ?: [] as $log) {
        unlink($log);
    }
}

/** @return list<string> the ranges the host's file holds, in its order */
function trustedProxiesRanges(array $host): array
{
    preg_match_all('/^set_real_ip_from ([^;]+);$/m', (string) @file_get_contents($host['fs'].TRUSTED_PROXIES_FILE), $ranges);

    return $ranges[1];
}

function trustedProxiesState(array $host): array
{
    return json_decode((string) file_get_contents($host['fs'].TRUSTED_PROXIES_STATE), true);
}

beforeEach(function () {
    $this->host = trustedProxiesHost();
});

afterEach(function () {
    removeScratchDir($this->host['root']);
});

it('installs the proxy\'s addresses for every site from the seed, their refresh and its timer, then changes nothing', function () {
    [$exit, $output] = trustedProxiesInstall($this->host, 'apply');
    expect($exit)->toBe(0, $output);

    $file = file_get_contents($this->host['fs'].TRUSTED_PROXIES_FILE);
    expect($file)
        ->toStartWith("# RateGuru trusted proxies — written by install-trusted-proxies and kept current by\n")
        ->toContain("# provider: cloudflare\n")
        ->toContain("\nreal_ip_header CF-Connecting-IP;\n")
        // Nothing that would hand a visitor's own header the power to name an address.
        ->not->toContain('real_ip_recursive')
        ->not->toContain('0.0.0.0/0');
    expect(trustedProxiesRanges($this->host))->toBe(trustedProxiesSorted(trustedProxiesSeed()));
    expect(substr(sprintf('%o', fileperms($this->host['fs'].TRUSTED_PROXIES_FILE)), -3))->toBe('644');

    // The refresh is the bundle's own script; the timer runs it once a day, catching up a day the host was down.
    expect(file_get_contents($this->host['fs'].TRUSTED_PROXIES_REFRESHER))->toBe(File::get(base_path('infrastructure/scripts/refresh-trusted-proxies')))
        ->and(substr(sprintf('%o', fileperms($this->host['fs'].TRUSTED_PROXIES_REFRESHER)), -3))->toBe('755');
    expect(file_get_contents($this->host['fs'].TRUSTED_PROXIES_TIMER))
        ->toContain("OnCalendar=*-*-* 06:00:00\n")->toContain("RandomizedDelaySec=3h\n")->toContain("Persistent=true\n")->toContain("WantedBy=timers.target\n");
    expect(file_get_contents($this->host['fs'].TRUSTED_PROXIES_SERVICE))
        ->toContain("Type=oneshot\n")->toContain('ExecStart='.TRUSTED_PROXIES_REFRESHER."\n");
    $settings = json_decode(file_get_contents($this->host['fs'].TRUSTED_PROXIES_SETTINGS), true);
    expect($settings)->toMatchArray([
        'provider' => 'cloudflare',
        'header' => 'CF-Connecting-IP',
        'min_prefix' => ['v4' => 12, 'v6' => 24],
        'sources' => ['https://www.cloudflare.com/ips-v4', 'https://www.cloudflare.com/ips-v6'],
    ])->and($settings['installed_at'])->toMatch('/^\d{4}-\d\d-\d\dT\d\d:\d\d:\d\dZ$/');
    // Nginx took the file it reloaded onto: the first refresh has nothing to make up for.
    expect(json_decode(file_get_contents($this->host['fs'].TRUSTED_PROXIES_STATE), true))
        ->toBe(['applied_sha' => hash_file('sha256', $this->host['fs'].TRUSTED_PROXIES_FILE)]);

    expect(trustedProxiesLog($this->host, 'nginx.log'))->toBe("nginx -t\n");
    expect(trustedProxiesLog($this->host, 'systemctl.log'))
        ->toContain("systemctl daemon-reload\n")
        ->toContain("systemctl enable --now rateguru-trusted-proxies.timer\n");
    expect(trustedProxiesLog($this->host, 'reloads.log'))->toBe("reload nginx\n");
    expect($output)->toContain('SUMMARY  pass=7 fail=0 drift=0 warn=0');

    // Run again: nothing written, nothing tested, nothing reloaded; Verify passes.
    trustedProxiesResetLogs($this->host);
    [$exit, $output] = trustedProxiesInstall($this->host, 'apply');
    expect($exit)->toBe(0, $output)->and($output)->not->toContain('[apply] installing')->not->toContain('[apply] writing');
    expect(trustedProxiesLog($this->host, 'nginx.log'))->toBe('')->and(trustedProxiesLog($this->host, 'reloads.log'))->toBe('');

    [$exit, $output] = trustedProxiesInstall($this->host, 'verify');
    expect($exit)->toBe(0, $output)->and($output)->toContain("PASS     file:/etc/nginx/conf.d/rateguru-trusted-proxies.conf cloudflare's 22 ranges, the visitor's address from CF-Connecting-IP")
        ->and($output)->toContain('no refresh has run yet since it was installed ('.$settings['installed_at'].')');
    // When it was installed is kept as it was.
    expect(json_decode(file_get_contents($this->host['fs'].TRUSTED_PROXIES_SETTINGS), true)['installed_at'])->toBe($settings['installed_at']);
});

it('keeps a list the refresh made current, and puts back only an owner or mode that is wrong', function () {
    trustedProxiesInstall($this->host, 'apply');
    $refreshed = ['173.245.48.0/20', '2400:cb00::/32', '198.51.100.0/24'];
    trustedProxiesPublish($this->host, $refreshed);
    // A list that lost more than half at once is a refresh's to refuse; the installer's own check is only of form.
    $process = new Process(['bash', '-c', 'source "$1"; render_trusted cloudflare CF-Connecting-IP <<<"$2" > "$3"', 'x',
        base_path('infrastructure/scripts/refresh-trusted-proxies'), implode("\n", $refreshed), $this->host['fs'].TRUSTED_PROXIES_FILE], null, trustedProxiesEnv($this->host));
    $process->mustRun();
    // As the refresh leaves it: written, and taken by Nginx.
    file_put_contents($this->host['fs'].TRUSTED_PROXIES_STATE, json_encode(['applied_sha' => hash_file('sha256', $this->host['fs'].TRUSTED_PROXIES_FILE)]));
    chmod($this->host['fs'].TRUSTED_PROXIES_FILE, 0o600);
    trustedProxiesResetLogs($this->host);

    [$exit, $output] = trustedProxiesInstall($this->host, 'verify');
    expect($exit)->toBe(1, $output)->and($output)->toContain('--apply keeps its ranges and puts that right');

    [$exit, $output] = trustedProxiesInstall($this->host, 'apply');
    expect($exit)->toBe(0, $output);
    expect(trustedProxiesRanges($this->host))->toBe(trustedProxiesSorted($refreshed))
        ->and(substr(sprintf('%o', fileperms($this->host['fs'].TRUSTED_PROXIES_FILE)), -3))->toBe('644');
    expect(trustedProxiesLog($this->host, 'reloads.log'))->toBe('');
});

it('writes another proxy\'s seed when the bundle names another provider, without a site\'s file changing', function () {
    trustedProxiesInstall($this->host, 'apply');
    $config = $this->host['root'].'/bunny.json';
    file_put_contents($config, json_encode([
        'provider' => 'bunny',
        'header' => 'X-Real-IP',
        'min_prefix' => ['v4' => 16, 'v6' => 24],
        'sources' => ['https://bunnycdn.com/api/system/edgeserverlist/plain'],
        'ranges' => ['89.187.188.0/24', '2a02:6ea0::/32'],
    ]));
    trustedProxiesResetLogs($this->host);

    [$exit, $output] = trustedProxiesInstall($this->host, 'verify', ['RATEGURU_TRUSTEDPROXIES_SOURCE_CONFIG' => $config]);
    expect($exit)->toBe(1, $output)->and($output)->toContain('it names the provider cloudflare, not bunny');

    [$exit, $output] = trustedProxiesInstall($this->host, 'apply', ['RATEGURU_TRUSTEDPROXIES_SOURCE_CONFIG' => $config]);
    expect($exit)->toBe(0, $output);
    expect(file_get_contents($this->host['fs'].TRUSTED_PROXIES_FILE))->toContain("# provider: bunny\n")->toContain("\nreal_ip_header X-Real-IP;\n");
    expect(trustedProxiesRanges($this->host))->toBe(['2a02:6ea0::/32', '89.187.188.0/24']);
    expect(trustedProxiesLog($this->host, 'nginx.log'))->toBe("nginx -t\n")->and(trustedProxiesLog($this->host, 'reloads.log'))->toBe("reload nginx\n");
});

it('never takes over a file of that name RateGuru did not write', function () {
    file_put_contents($this->host['fs'].TRUSTED_PROXIES_FILE, "set_real_ip_from 0.0.0.0/0;\nreal_ip_header X-Forwarded-For;\n");

    [$exit, $output] = trustedProxiesInstall($this->host, 'check');
    expect($exit)->toBe(1, $output)->and($output)->toContain('FAIL     file:/etc/nginx/conf.d/rateguru-trusted-proxies.conf not written by RateGuru');

    [$exit, $output] = trustedProxiesInstall($this->host, 'apply');
    expect($exit)->toBe(1, $output)->and($output)->toContain('is never taken over. Nothing was changed');
    expect(file_get_contents($this->host['fs'].TRUSTED_PROXIES_FILE))->toBe("set_real_ip_from 0.0.0.0/0;\nreal_ip_header X-Forwarded-For;\n");
    expect(is_file($this->host['fs'].TRUSTED_PROXIES_REFRESHER))->toBeFalse();
});

it('puts back everything it changed when Nginx refuses the list', function () {
    touch($this->host['state'].'/nginx-t-fail');

    [$exit, $output] = trustedProxiesInstall($this->host, 'apply');
    expect($exit)->toBe(1, $output)
        ->and($output)->toContain('nginx -t refuses /etc/nginx/conf.d/rateguru-trusted-proxies.conf: nginx: [emerg] invalid parameter')
        ->and($output)->toContain('what it replaced was restored');
    foreach ([TRUSTED_PROXIES_FILE, TRUSTED_PROXIES_REFRESHER, TRUSTED_PROXIES_SETTINGS, TRUSTED_PROXIES_TIMER] as $path) {
        expect(file_exists($this->host['fs'].$path))->toBeFalse("{$path} stayed");
    }
    expect(trustedProxiesLog($this->host, 'reloads.log'))->toBe('');
    // A complete restore leaves nothing of its backup.
    expect(glob($this->host['fs'].'/var/lib/rateguru-trusted-proxies/apply-backup-*'))->toBe([]);
});

it('keeps what it replaced, and says where, when the restore itself cannot be completed', function () {
    trustedProxiesInstall($this->host, 'apply');
    $before = file_get_contents($this->host['fs'].TRUSTED_PROXIES_FILE);
    $config = $this->host['root'].'/bunny.json';
    file_put_contents($config, json_encode(['provider' => 'bunny', 'header' => 'X-Real-IP', 'min_prefix' => ['v4' => 16, 'v6' => 24],
        'sources' => ['https://bunnycdn.com/api/system/edgeserverlist/plain'], 'ranges' => ['89.187.188.0/24']]));
    // Nginx refuses the new list, and the old one put back as well.
    touch($this->host['state'].'/nginx-t-fail-always');

    [$exit, $output] = trustedProxiesInstall($this->host, 'apply', ['RATEGURU_TRUSTEDPROXIES_SOURCE_CONFIG' => $config]);
    expect($exit)->toBe(1, $output)->and($output)->toContain('ROLLBACK INCOMPLETE')->toContain('the rollback was INCOMPLETE');
    preg_match('#what this run replaced is kept in (\S+)#', $output, $kept);
    expect($kept[1] ?? null)->not->toBeNull()
        ->and(file_get_contents($kept[1].TRUSTED_PROXIES_FILE))->toBe($before)
        ->and(file_get_contents($this->host['fs'].TRUSTED_PROXIES_FILE))->toBe($before);
});

it('puts the timer back as it found it, stopped if this run started it', function () {
    trustedProxiesInstall($this->host, 'apply');
    // Enabled, but not running; and the list to write again, which Nginx then will not reload.
    unlink($this->host['state'].'/rateguru-trusted-proxies.timer-active');
    unlink($this->host['fs'].TRUSTED_PROXIES_FILE);
    touch($this->host['state'].'/reload-fail');

    [$exit, $output] = trustedProxiesInstall($this->host, 'apply');
    expect($exit)->toBe(1, $output)->and($output)->toContain('systemctl reload nginx failed')->toContain('what it replaced was restored');
    expect(trustedProxiesLog($this->host, 'systemctl.log'))->toContain("systemctl enable --now rateguru-trusted-proxies.timer\n")->toContain("systemctl stop rateguru-trusted-proxies.timer\n");
    expect(file_exists($this->host['state'].'/rateguru-trusted-proxies.timer-active'))->toBeFalse()
        ->and(file_exists($this->host['state'].'/rateguru-trusted-proxies.timer-enabled'))->toBeTrue()
        ->and(file_exists($this->host['fs'].TRUSTED_PROXIES_FILE))->toBeFalse();
});

it('refuses, before anything changes, a destination that is not a file where one belongs', function (callable $arrange, string $said) {
    $arrange($this->host);

    [$exit, $output] = trustedProxiesInstall($this->host, 'check');
    expect($exit)->toBe(1, $output)->and($output)->toContain($said);

    [$exit, $output] = trustedProxiesInstall($this->host, 'apply');
    expect($exit)->toBe(1, $output)->and($output)->toContain('Nothing was changed');
    expect(file_exists($this->host['fs'].TRUSTED_PROXIES_FILE))->toBeFalse()
        ->and(trustedProxiesLog($this->host, 'nginx.log'))->toBe('')
        ->and(trustedProxiesLog($this->host, 'systemctl.log'))->not->toContain('systemctl enable');
})->with([
    'a directory where the timer belongs' => [fn (array $host) => mkdir($host['fs'].TRUSTED_PROXIES_TIMER), 'FAIL     path:/etc/systemd/system/rateguru-trusted-proxies.timer'],
    'a file where the refresh\'s directory belongs' => [function (array $host): void {
        rmdir($host['fs'].'/usr/local/sbin');
        file_put_contents($host['fs'].'/usr/local/sbin', '');
    }, 'FAIL     path:/usr/local/sbin'],
]);

it('says what the refresh last found as a WARN, never a failure', function (array $state, string $said) {
    trustedProxiesInstall($this->host, 'apply');
    $state += ['applied_sha' => hash_file('sha256', $this->host['fs'].TRUSTED_PROXIES_FILE)];
    file_put_contents($this->host['fs'].TRUSTED_PROXIES_STATE, json_encode($state));
    if (array_keys($state) === ['applied_sha']) {
        // Installed eight days ago, and no run since: the date set as jq writes the file.
        $settings = $this->host['fs'].TRUSTED_PROXIES_SETTINGS;
        (new Process(['bash', '-c', 'jq --arg at "$2" \'.installed_at = $at\' "$1" > "$1.new" && mv "$1.new" "$1"', 'x', $settings, gmdate('Y-m-d\TH:i:s\Z', time() - 8 * 86400)]))->mustRun();
    }

    [$exit, $output] = trustedProxiesInstall($this->host, 'verify');
    expect($exit)->toBe(0, $output)->and($output)->toContain($said);
})->with([
    'a list it could not take' => [['checked_at' => gmdate('Y-m-d\TH:i:s\Z'), 'last_error' => 'https://www.cloudflare.com/ips-v4 did not answer'], 'WARN     refresh:last'],
    'no refresh for days' => [['checked_at' => '2020-01-01T00:00:00Z', 'last_error' => null], 'days without a refresh'],
    'a current list' => [['checked_at' => gmdate('Y-m-d\TH:i:s\Z'), 'last_error' => null], 'the list was current'],
    'no refresh in the days since it was installed' => [[], 'no refresh has run in the'],
]);

it('refreshes the list only when it changed, and records what changed', function () {
    trustedProxiesInstall($this->host, 'apply');
    $seed = trustedProxiesSeed();

    // The same list, in another order and with a word of curl's own on the side: nothing written, nothing reloaded.
    trustedProxiesPublish($this->host, array_reverse($seed));
    touch($this->host['state'].'/sources/ips-v4.warn');
    $before = file_get_contents($this->host['fs'].TRUSTED_PROXIES_FILE);
    trustedProxiesResetLogs($this->host);
    [$exit, $output] = trustedProxiesRefresh($this->host);
    expect($exit)->toBe(0, $output)->and($output)->toContain('TRUSTED-PROXIES current — 22 ranges, unchanged');
    expect(file_get_contents($this->host['fs'].TRUSTED_PROXIES_FILE))->toBe($before);
    expect(trustedProxiesLog($this->host, 'reloads.log'))->toBe('')->and(trustedProxiesLog($this->host, 'nginx.log'))->toBe('');
    // The lists are fetched holding nothing: a deployment never finds the host held through them.
    expect(trustedProxiesLog($this->host, 'lock-while-fetching.log'))->toBe("free\nfree\n");
    expect(trustedProxiesState($this->host))->toMatchArray([
        'provider' => 'cloudflare', 'changed_at' => null, 'source_ok' => true, 'last_error' => null, 'skipped' => false,
        'ranges_v4' => 15, 'ranges_v6' => 7, 'added' => [], 'removed' => [], 'applied' => false,
    ]);

    // One range added, one gone, the published file with Windows line ends and no final one.
    $fresh = [...array_slice($seed, 1), '198.51.100.0/24'];
    trustedProxiesPublish($this->host, $fresh);
    file_put_contents($this->host['state'].'/sources/ips-v4', str_replace("\n", "\r\n", file_get_contents($this->host['state'].'/sources/ips-v4')));
    [$exit, $output] = trustedProxiesRefresh($this->host);
    expect($exit)->toBe(0, $output)->and($output)->toContain('TRUSTED-PROXIES changed — 1 added, 1 removed; Nginx reloaded');
    expect(trustedProxiesRanges($this->host))->toEqualCanonicalizing($fresh);
    expect(trustedProxiesLog($this->host, 'nginx.log'))->toBe("nginx -t\n")->and(trustedProxiesLog($this->host, 'reloads.log'))->toBe("reload nginx\n");
    $state = trustedProxiesState($this->host);
    expect($state)->toMatchArray(['source_ok' => true, 'last_error' => null, 'applied' => true, 'added' => ['198.51.100.0/24'], 'removed' => [$seed[0]], 'ranges_v4' => 15, 'ranges_v6' => 7])
        ->and($state['changed_at'])->toBe($state['checked_at']);
    expect(substr(sprintf('%o', fileperms($this->host['fs'].TRUSTED_PROXIES_STATE)), -3))->toBe('644');

    // The next run keeps when and what last changed.
    [$exit] = trustedProxiesRefresh($this->host);
    expect($exit)->toBe(0)->and(trustedProxiesState($this->host))->toMatchArray(['applied' => false, 'added' => ['198.51.100.0/24'], 'changed_at' => $state['changed_at']]);

    // Verify holds the installed file as its own, whatever ranges the refresh gave it.
    expect(trustedProxiesInstall($this->host, 'verify')[0])->toBe(0);
});

it('refuses a list that is not whole and valid, and keeps the one it had', function (callable $arrange, string $said) {
    trustedProxiesInstall($this->host, 'apply');
    $arrange($this->host);
    $before = file_get_contents($this->host['fs'].TRUSTED_PROXIES_FILE);
    trustedProxiesResetLogs($this->host);

    [$exit, $output] = trustedProxiesRefresh($this->host);
    expect($exit)->toBe(1, $output)->and($output)->toContain($said);
    expect(file_get_contents($this->host['fs'].TRUSTED_PROXIES_FILE))->toBe($before);
    expect(trustedProxiesLog($this->host, 'reloads.log'))->toBe('');
    expect(trustedProxiesState($this->host))->toMatchArray(['source_ok' => false, 'applied' => false])
        ->and(trustedProxiesState($this->host)['last_error'])->toContain($said);
})->with([
    'a source that does not answer' => [function (array $host): void {
        trustedProxiesPublish($host, trustedProxiesSeed());
        touch($host['state'].'/sources/ips-v6.fail');
    }, 'https://www.cloudflare.com/ips-v6 did not answer: curl: (22)'],
    'a line that is not a range' => [function (array $host): void {
        trustedProxiesPublish($host, [...trustedProxiesSeed(), '<html>Service Unavailable</html>']);
    }, '"<html>ServiceUnavailable</html>" is not a range'],
    'an address with no prefix' => [function (array $host): void {
        trustedProxiesPublish($host, [...trustedProxiesSeed(), '203.0.113.7']);
    }, '"203.0.113.7" is not a range'],
    'nothing at all' => [function (array $host): void {
        trustedProxiesPublish($host, []);
    }, 'https://www.cloudflare.com/ips-v4 answered no range'],
    // A family's list that answers 200 with nothing in it is no list: the other's must not pass for the whole.
    'one source answering an empty body' => [function (array $host): void {
        trustedProxiesPublish($host, trustedProxiesSeed());
        file_put_contents($host['state'].'/sources/ips-v6', '');
    }, 'https://www.cloudflare.com/ips-v6 answered no range'],
    'more than half of IPv4 gone at once' => [function (array $host): void {
        $seed = trustedProxiesSeed();
        trustedProxiesPublish($host, [...array_slice($seed, 0, 7), ...array_slice($seed, 15)]);
    }, 'the new list lost 8 of the 15 IPv4 ranges the file holds'],
    'more than half of IPv6 gone, with the total down by a fifth' => [function (array $host): void {
        $seed = trustedProxiesSeed();
        trustedProxiesPublish($host, [...array_slice($seed, 0, 15), ...array_slice($seed, 15, 3)]);
    }, 'the new list lost 4 of the 7 IPv6 ranges the file holds'],
    'every IPv4 address' => [function (array $host): void {
        trustedProxiesPublish($host, [...trustedProxiesSeed(), '0.0.0.0/0']);
    }, '0.0.0.0/0 is wider than /12'],
    'every IPv6 address' => [function (array $host): void {
        trustedProxiesPublish($host, [...trustedProxiesSeed(), '::/0']);
    }, '::/0 is wider than /24'],
    'half of IPv4' => [function (array $host): void {
        trustedProxiesPublish($host, [...trustedProxiesSeed(), '128.0.0.0/1']);
    }, '128.0.0.0/1 is wider than /12'],
    'half of IPv6' => [function (array $host): void {
        trustedProxiesPublish($host, [...trustedProxiesSeed(), '8000::/1']);
    }, '8000::/1 is wider than /24'],
]);

it('takes a state file it cannot read as no previous state, and writes a whole one', function (string $state) {
    trustedProxiesInstall($this->host, 'apply');
    trustedProxiesPublish($this->host, [...trustedProxiesSeed(), '198.51.100.0/24']);
    file_put_contents($this->host['fs'].TRUSTED_PROXIES_STATE, $state);

    [$exit, $output] = trustedProxiesRefresh($this->host);
    expect($exit)->toBe(0, $output)->and($output)->toContain('TRUSTED-PROXIES changed — 1 added, 0 removed');
    expect(trustedProxiesState($this->host))->toMatchArray(['source_ok' => true, 'applied' => true, 'added' => ['198.51.100.0/24'], 'removed' => []]);

    // And the next run, with nothing to change, keeps what it wrote.
    [$exit, $output] = trustedProxiesRefresh($this->host);
    expect($exit)->toBe(0, $output)->and(trustedProxiesState($this->host))->toMatchArray(['applied' => false, 'added' => ['198.51.100.0/24']]);
})->with([
    'empty' => [''],
    'cut off mid-way' => ['{"checked_at": "2026-12-28T06:00:00Z", "added": ['],
    'a list, not an object' => ['[1, 2, 3]'],
    'a word' => ['"current"'],
    'two objects' => ['{} {}'],
    'an object of the wrong shapes' => ['{"changed_at": 7, "added": "198.51.100.0/24", "removed": {"a": 1}}'],
]);

it('puts the previous list back when Nginx refuses the new one', function () {
    trustedProxiesInstall($this->host, 'apply');
    $before = file_get_contents($this->host['fs'].TRUSTED_PROXIES_FILE);
    trustedProxiesPublish($this->host, [...trustedProxiesSeed(), '198.51.100.0/24']);
    touch($this->host['state'].'/nginx-t-fail');
    trustedProxiesResetLogs($this->host);

    [$exit, $output] = trustedProxiesRefresh($this->host);
    expect($exit)->toBe(1, $output)->and($output)->toContain('nginx -t refused the new list: nginx: [emerg] invalid parameter')->toContain('the previous list is back');
    expect(file_get_contents($this->host['fs'].TRUSTED_PROXIES_FILE))->toBe($before);
    expect(trustedProxiesLog($this->host, 'reloads.log'))->toBe('');
});

it('looks at nothing while another operation holds the host, and says so', function () {
    trustedProxiesInstall($this->host, 'apply');
    trustedProxiesPublish($this->host, [...trustedProxiesSeed(), '198.51.100.0/24']);
    $before = file_get_contents($this->host['fs'].TRUSTED_PROXIES_FILE);
    trustedProxiesResetLogs($this->host);

    // The host's infrastructure lock, held as a Prepare holds it.
    $lock = fopen($this->host['fs'].'/home/www/rateguru/run/host-infrastructure.lock', 'c');
    expect(flock($lock, LOCK_EX))->toBeTrue();

    try {
        [$exit, $output] = trustedProxiesRefresh($this->host);
    } finally {
        flock($lock, LOCK_UN);
        fclose($lock);
    }

    expect($exit)->toBe(0, $output)->and($output)->toContain('TRUSTED-PROXIES skipped — another operation holds this host');
    expect(file_get_contents($this->host['fs'].TRUSTED_PROXIES_FILE))->toBe($before);
    expect(trustedProxiesLog($this->host, 'nginx.log'))->toBe('')->and(trustedProxiesLog($this->host, 'reloads.log'))->toBe('');
    expect(trustedProxiesState($this->host))->toMatchArray(['skipped' => true, 'applied' => false])
        ->and(trustedProxiesState($this->host)['last_error'])->toContain('another operation holds this host');
});

it('takes IPv4 and IPv6 ranges in CIDR form, and nothing else', function () {
    $ranges = [
        '173.245.48.0/20' => true, '0.0.0.0/0' => true, '10.0.0.1/32' => true, '2400:cb00::/32' => true,
        '2a06:98c0::/29' => true, '::/0' => true, '2001:db8:0:0:0:0:0:1/128' => true, 'fe80::1/64' => true,
        '256.1.1.1/8' => false, '1.2.3/24' => false, '1.2.3.4/33' => false, '1.2.3.4' => false, '2400:cb00::/129' => false,
        '2400:::1/32' => false, '1::2::3/64' => false, '12345::/32' => false, ':1:2/32' => false, '1:2:/32' => false,
        '1:2:3:4:5:6:7:8:9/64' => false, '1:2:3:4:5:6:7/64' => false, 'example.com/24' => false, '' => false,
    ];

    foreach ($ranges as $range => $taken) {
        $process = new Process(['bash', '-c', 'source "$1"; is_range "$2"', 'x', base_path('infrastructure/scripts/refresh-trusted-proxies'), $range]);
        $process->run();
        expect($process->getExitCode() === 0)->toBe($taken, "{$range} should ".($taken ? '' : 'not ').'be taken');
    }
});

it('fails Verify on a host without a program the refresh runs', function () {
    trustedProxiesInstall($this->host, 'apply');

    [$exit, $output] = trustedProxiesInstall($this->host, 'verify', ['RATEGURU_TRUSTEDPROXIES_CURL_BIN' => $this->host['bin'].'/no-curl-here']);
    expect($exit)->toBe(1, $output)->and($output)->toContain('required tool not found: '.$this->host['bin'].'/no-curl-here — the refresh of the proxy\'s addresses runs it');
});

it('keeps the committed seed a valid list of the provider\'s ranges, with its sources over HTTPS', function () {
    $config = json_decode(File::get(base_path('infrastructure/config/trusted-proxies.json')), true);

    expect($config)->toHaveKeys(['provider', 'header', 'min_prefix', 'sources', 'ranges'])
        ->and($config['provider'])->toBe('cloudflare')
        ->and($config['header'])->toBe('CF-Connecting-IP')
        ->and($config['min_prefix'])->toBe(['v4' => 12, 'v6' => 24])
        ->and($config['sources'])->each->toStartWith('https://')
        ->and(count($config['ranges']))->toBeGreaterThan(10)
        ->and($config['ranges'])->toBe(array_values(array_unique($config['ranges'])));

    // No range of the seed is wider than the widest the provider is taken to publish.
    foreach ($config['ranges'] as $range) {
        [, $prefix] = explode('/', $range);
        expect((int) $prefix)->toBeGreaterThanOrEqual(str_contains($range, ':') ? $config['min_prefix']['v6'] : $config['min_prefix']['v4'], $range);
    }
});

it('reloads Nginx onto a file it never took, when the run that wrote it stopped before its reload', function () {
    trustedProxiesInstall($this->host, 'apply');
    $fresh = [...trustedProxiesSeed(), '198.51.100.0/24'];
    trustedProxiesPublish($this->host, $fresh);
    touch($this->host['state'].'/nginx-t-kill');
    trustedProxiesResetLogs($this->host);

    // Stopped dead with the new list written and Nginx never reloaded onto it: run under a shell that
    // outlives it and says how it ended.
    $killed = new Process(['bash', '-c', '"$1"; echo "ended $?"', 'x', $this->host['fs'].TRUSTED_PROXIES_REFRESHER], null, trustedProxiesEnv($this->host));
    $killed->run();
    expect($killed->getOutput())->toContain('ended 137')
        ->and(trustedProxiesRanges($this->host))->toBe(trustedProxiesSorted($fresh))
        ->and(trustedProxiesLog($this->host, 'reloads.log'))->toBe('');

    // The next run finds the same list, and still brings Nginx onto it.
    [$exit, $output] = trustedProxiesRefresh($this->host);
    expect($exit)->toBe(0, $output)->and($output)->toContain('Nginx reloaded onto them, which it had not taken');
    expect(trustedProxiesLog($this->host, 'nginx.log'))->toBe("nginx -t\nnginx -t\n")->and(trustedProxiesLog($this->host, 'reloads.log'))->toBe("reload nginx\n");
    expect(trustedProxiesState($this->host))->toMatchArray(['applied' => true, 'applied_sha' => hash_file('sha256', $this->host['fs'].TRUSTED_PROXIES_FILE)]);

    // And the one after it has nothing to do.
    trustedProxiesResetLogs($this->host);
    [$exit, $output] = trustedProxiesRefresh($this->host);
    expect($exit)->toBe(0, $output)->and($output)->toContain('unchanged; nothing reloaded')
        ->and(trustedProxiesLog($this->host, 'reloads.log'))->toBe('');
});

it('never writes back an older change record when two runs overlap', function () {
    trustedProxiesInstall($this->host, 'apply');
    trustedProxiesPublish($this->host, [...trustedProxiesSeed(), '198.51.100.0/24']);
    touch($this->host['state'].'/hold-first-fetch');

    // The first run waits in its first fetch, as one held up by a slow answer.
    $first = new Process([$this->host['fs'].TRUSTED_PROXIES_REFRESHER], null, trustedProxiesEnv($this->host));
    $first->start();
    $deadline = microtime(true) + 20;
    while (! is_dir($this->host['state'].'/hold-claimed') && microtime(true) < $deadline) {
        usleep(50_000);
    }
    expect(is_dir($this->host['state'].'/hold-claimed'))->toBeTrue('the first run never reached its fetch');

    // A second one takes the change meanwhile and records it.
    [$exit, $output] = trustedProxiesRefresh($this->host);
    expect($exit)->toBe(0, $output)->and($output)->toContain('TRUSTED-PROXIES changed — 1 added, 0 removed');
    $recorded = trustedProxiesState($this->host);

    // The first finishes after it: the list is current by then, and the change it did not make is kept as recorded.
    unlink($this->host['state'].'/hold-first-fetch');
    $first->wait();
    expect($first->getExitCode())->toBe(0, $first->getOutput().$first->getErrorOutput())
        ->and($first->getOutput())->toContain('unchanged; nothing reloaded');
    expect(trustedProxiesState($this->host))->toMatchArray([
        'changed_at' => $recorded['changed_at'], 'added' => ['198.51.100.0/24'], 'removed' => [], 'applied_sha' => $recorded['applied_sha'], 'applied' => false,
    ]);
});

it('reloads Nginx onto a list an apply wrote and was stopped before reloading, and says so until then', function () {
    touch($this->host['state'].'/reload-kill');

    // Stopped dead at its reload, with the list written.
    $killed = new Process(['bash', '-c', '"$1" --apply; echo "ended $?"', 'x', base_path('infrastructure/scripts/install-trusted-proxies')], null, trustedProxiesEnv($this->host));
    $killed->run();
    expect($killed->getOutput())->toContain('ended 137')
        ->and(trustedProxiesRanges($this->host))->toBe(trustedProxiesSorted(trustedProxiesSeed()))
        ->and(trustedProxiesLog($this->host, 'reloads.log'))->toBe('');

    [$exit, $output] = trustedProxiesInstall($this->host, 'verify');
    expect($exit)->toBe(1, $output)->and($output)->toContain('Nginx has not taken it as it stands');

    trustedProxiesResetLogs($this->host);
    [$exit, $output] = trustedProxiesInstall($this->host, 'apply');
    expect($exit)->toBe(0, $output)->and($output)->toContain('which Nginx has not taken as it stands');
    expect(trustedProxiesLog($this->host, 'nginx.log'))->toBe("nginx -t\n")->and(trustedProxiesLog($this->host, 'reloads.log'))->toBe("reload nginx\n");
    expect(trustedProxiesState($this->host)['applied_sha'])->toBe(hash_file('sha256', $this->host['fs'].TRUSTED_PROXIES_FILE));
    expect(trustedProxiesInstall($this->host, 'verify')[0])->toBe(0);
});

it('keeps its backup and says the restore is incomplete when the timer cannot be put back', function () {
    trustedProxiesInstall($this->host, 'apply');
    unlink($this->host['state'].'/rateguru-trusted-proxies.timer-active');
    unlink($this->host['fs'].TRUSTED_PROXIES_FILE);
    touch($this->host['state'].'/reload-fail');
    touch($this->host['state'].'/stop-fail');

    [$exit, $output] = trustedProxiesInstall($this->host, 'apply');
    expect($exit)->toBe(1, $output)->and($output)->toContain('the rollback was INCOMPLETE')->not->toContain('what it replaced was restored');
    preg_match('#what this run replaced is kept in (\S+)#', $output, $kept);
    expect(is_dir($kept[1] ?? ''))->toBeTrue($output);
});

it('keeps the last state, says so and ends non-zero, when the new state cannot be made whole', function (string $answer) {
    trustedProxiesInstall($this->host, 'apply');
    trustedProxiesPublish($this->host, [...trustedProxiesSeed(), '198.51.100.0/24']);
    $before = file_get_contents($this->host['fs'].TRUSTED_PROXIES_STATE);
    // jq, failing or answering something else for the state alone.
    $jq = $this->host['bin'].'/jq-for-state';
    file_put_contents($jq, "#!/bin/bash\nif [[ \"\$*\" == *'--argjson previous'* ]]; then {$answer}; fi\nexec ".trim((string) shell_exec('command -v jq'))." \"\$@\"\n");
    chmod($jq, 0o755);

    $process = new Process([$this->host['fs'].TRUSTED_PROXIES_REFRESHER], null, trustedProxiesEnv($this->host, ['RATEGURU_TRUSTEDPROXIES_JQ_BIN' => $jq]));
    $process->run();

    expect($process->getExitCode())->toBe(1, $process->getOutput().$process->getErrorOutput())
        ->and($process->getOutput())->toContain('TRUSTED-PROXIES changed')->toContain('could not be recorded; it stays as the last run left it');
    expect(file_get_contents($this->host['fs'].TRUSTED_PROXIES_STATE))->toBe($before);
    expect(glob($this->host['fs'].'/var/lib/rateguru-trusted-proxies/state.json.rateguru-tmp.*'))->toBe([]);
})->with([
    'jq fails' => ['exit 5'],
    'jq writes a list, not an object' => ['echo "[]"; exit 0'],
]);

it('judges a list by the settings as they are once the host is held', function (callable $change, int $exitCode, string $said) {
    trustedProxiesInstall($this->host, 'apply');
    trustedProxiesPublish($this->host, [...trustedProxiesSeed(), '198.51.100.0/24']);
    $before = file_get_contents($this->host['fs'].TRUSTED_PROXIES_FILE);
    touch($this->host['state'].'/hold-first-fetch');
    trustedProxiesResetLogs($this->host);

    $run = new Process([$this->host['fs'].TRUSTED_PROXIES_REFRESHER], null, trustedProxiesEnv($this->host));
    $run->start();
    $deadline = microtime(true) + 20;
    while (! is_dir($this->host['state'].'/hold-claimed') && microtime(true) < $deadline) {
        usleep(50_000);
    }
    expect(is_dir($this->host['state'].'/hold-claimed'))->toBeTrue('the run never reached its fetch');

    // The settings change while the lists are fetched, as a Prepare by hand would change them.
    $change($this->host['fs'].TRUSTED_PROXIES_SETTINGS);
    unlink($this->host['state'].'/hold-first-fetch');
    $run->wait();

    expect($run->getExitCode())->toBe($exitCode, $run->getOutput().$run->getErrorOutput())->and($run->getOutput())->toContain($said);
    expect(file_get_contents($this->host['fs'].TRUSTED_PROXIES_FILE))->toBe($before)
        ->and(trustedProxiesLog($this->host, 'reloads.log'))->toBe('');
})->with([
    'a narrower widest IPv4 range' => [function (string $settings): void {
        (new Process(['bash', '-c', 'jq \'.min_prefix.v4 = 21\' "$1" > "$1.new" && mv "$1.new" "$1"', 'x', $settings]))->mustRun();
    }, 1, 'by the settings as they are now, the list holds 104.16.0.0/13 is wider than /21'],
    'another provider' => [function (string $settings): void {
        (new Process(['bash', '-c', 'jq \'.provider = "bunny" | .header = "X-Real-IP"\' "$1" > "$1.new" && mv "$1.new" "$1"', 'x', $settings]))->mustRun();
    }, 0, 'skipped — the settings changed while the lists were fetched'],
]);

it('lets only the proxy config name its provider, and nothing else of what recovery never automates', function () {
    $config = base_path('infrastructure/config/trusted-proxies.json');

    expect(operationalFileForbiddenWords($config))->toBe(['route53', 'dns_record', 'certbot --force-renewal']);
    foreach (['install-trusted-proxies', 'refresh-trusted-proxies', 'recover-host', 'restore-target'] as $script) {
        expect(operationalFileForbiddenWords(base_path("infrastructure/scripts/{$script}")))->toContain('cloudflare');
    }
    // The scripts take the provider and its addresses from the config: they never name it themselves.
    foreach (['install-trusted-proxies', 'refresh-trusted-proxies'] as $script) {
        expect(File::get(base_path("infrastructure/scripts/{$script}")))->not->toContain('cloudflare');
    }
});
