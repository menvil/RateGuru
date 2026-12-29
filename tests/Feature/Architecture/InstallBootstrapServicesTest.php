<?php

use App\Jobs\ProcessVideoAssetJob;
use Illuminate\Support\Facades\File;

/**
 * : infrastructure/scripts/install-bootstrap-services —
 * services and committed host configuration for a prepared RateGuru host.
 *
 * Every test executes the real, shipped script as a subprocess — never a
 * reimplementation — against a fully simulated host: a fixture filesystem
 * root the script maps every canonical path onto
 * (RATEGURU_BOOTSTRAPSVC_FS_ROOT), a layered stat stub (real types/modes,
 * fixture ownership), logging install/chown/chmod stubs that perform the
 * real filesystem work inside the scratch, a stateful systemctl stub
 * (enabled/active per unit as fixture files), toggle-driven
 * nginx/sshd/php-fpm/supervisorctl stubs, and one stub per child installer
 * that logs its invocation and answers its verify from a toggle file. All
 * injected through RATEGURU_BOOTSTRAPSVC_* overrides the script honors only
 * alongside RATEGURU_ALLOW_TEST_OVERRIDES=true. Nothing here needs root and
 * nothing touches the CI runner's real services or /etc.
 *
 * The profiles that matter mirror the real situations: a genuinely clean
 * PRE_DEPLOY host straight after install-bootstrap-host-layout (everything to install, queue
 * activation deferred), the current DEPLOYED staging host (mostly PASS,
 * second apply mutates nothing), and every broken/drifted/conflicting shape
 * in between. tits-guru stays lifecycle=planned and must receive zero
 * service configuration.
 *
 * The simulated host itself — the fixture, the stubs and the runner — lives in
 * tests/Pest.php, because InstallBootstrapServicesRollbackTest drives the same
 * host.
 */

// =============================================================================
// Harness
// =============================================================================

function bsvcSource(): string
{
    return File::get(bsvcScript());
}

/**
 * Content + structure snapshot for mutation-free proofs.
 *
 * @return array<string, string>
 */
function bsvcTreeSnapshot(string $dir): array
{
    $snapshot = [];
    $iterator = new RecursiveIteratorIterator(
        new RecursiveDirectoryIterator($dir, FilesystemIterator::SKIP_DOTS),
        RecursiveIteratorIterator::SELF_FIRST,
    );

    foreach ($iterator as $entry) {
        $path = $entry->getPathname();

        if (is_link($path)) {
            $snapshot[$path] = 'link:'.readlink($path);
        } elseif ($entry->isFile()) {
            $snapshot[$path] = md5_file($path).':'.substr(sprintf('%o', fileperms($path)), -4);
        } else {
            $snapshot[$path] = 'dir:'.substr(sprintf('%o', fileperms($path)), -4);
        }
    }

    ksort($snapshot);

    return $snapshot;
}

// =============================================================================
// Shipping and CLI contract
// =============================================================================

it('ships the installer executable, syntax-clean and listed in the required-CLI manifest', function () {
    expect(is_file(bsvcScript()))->toBeTrue();
    expect(is_executable(bsvcScript()))->toBeTrue();

    exec('bash -n '.escapeshellarg(bsvcScript()).' 2>&1', $output, $exit);
    expect($exit)->toBe(0, implode("\n", $output));

    expect(File::get(base_path('infrastructure/config/required-clis.txt')))
        ->toContain("install-bootstrap-services\n");
});

it('prints usage on --help and rejects unknown, missing or duplicated modes', function () {
    $env = ['PATH' => getenv('PATH') ?: '/usr/bin:/bin'];

    [$exit, $output] = bsvcRun(['--help'], $env);
    expect($exit)->toBe(0);
    expect($output)->toContain('--check')->toContain('--apply')->toContain('--verify')->toContain('root');

    [$exit, $output] = bsvcRun([], $env);
    expect($exit)->toBe(1);
    expect($output)->toContain('one of --check, --apply or --verify is required');

    [$exit, $output] = bsvcRun(['--check', '--verify'], $env);
    expect($exit)->toBe(1);
    expect($output)->toContain('mode given more than once');

    [$exit, $output] = bsvcRun(['--frobnicate'], $env);
    expect($exit)->toBe(1);
    expect($output)->toContain('unknown argument: --frobnicate');
});

it('requires root for every mode and mutates nothing without it', function () {
    $scratch = bsvcScratchDir();

    try {
        $env = bsvcFixture($scratch, ['euid' => '1000']);
        $before = bsvcTreeSnapshot($scratch);

        foreach (['--check', '--apply', '--verify'] as $mode) {
            [$exit, $output] = bsvcRun([$mode], $env);

            expect($exit)->toBe(1);
            expect($output)->toContain(substr($mode, 2).' must run as root');
        }

        expect(bsvcTreeSnapshot($scratch))->toBe($before, 'a non-root invocation mutated the fixture');
    } finally {
        bsvcCleanup($scratch);
    }
});

// =============================================================================
// Prerequisite gates (5.2/5.3 authoritative verifies)
// =============================================================================

it('stops --apply before any mutation when either prerequisite installer verify fails', function () {
    foreach ([
        'runtime-installer' => 'install-bootstrap-runtime',
        'hostlayout-installer' => 'install-bootstrap-host-layout',
    ] as $child => $prerequisite) {
        $scratch = bsvcScratchDir();

        try {
            $env = bsvcFixture($scratch);
            unlink($scratch.'/toggles/'.$child.'-compliant');

            $before = bsvcTreeSnapshot($scratch.'/fs');
            [$exit, $output] = bsvcRun(['--apply'], $env);

            expect($exit)->toBe(1, $output);
            expect($output)->toContain("converge {$prerequisite} first (no service/config mutation was performed)");
            expect(bsvcTreeSnapshot($scratch.'/fs'))->toBe($before, "a failing {$prerequisite} gate must not mutate anything");
            expect(bsvcSystemctlMutations($scratch))->toBe([]);
            expect(bsvcLog($scratch, 'children.log'))->not->toContain('--apply');
        } finally {
            bsvcCleanup($scratch);
        }
    }
});

it('fails closed on an invalid source registry before any mutation', function () {
    $scratch = bsvcScratchDir();

    try {
        $env = bsvcFixture($scratch);
        file_put_contents($scratch.'/fs/bad-registry.json', "{ not json\n");
        $env['RATEGURU_BOOTSTRAPSVC_SOURCE_REGISTRY'] = $scratch.'/fs/bad-registry.json';

        $before = bsvcTreeSnapshot($scratch.'/fs');
        [$exit, $output] = bsvcRun(['--apply'], $env);

        expect($exit)->toBe(1, $output);
        expect($output)->toContain('fails targets validate');
        expect(bsvcTreeSnapshot($scratch.'/fs'))->toBe($before);
    } finally {
        bsvcCleanup($scratch);
    }
});

// =============================================================================
// --check: clean PRE_DEPLOY host
// =============================================================================

it('--check on a clean PRE_DEPLOY host reports the full plan, defers the queue, and gives tits-guru zero service configuration', function () {
    $scratch = bsvcScratchDir();

    try {
        $env = bsvcFixture($scratch);
        $before = bsvcTreeSnapshot($scratch.'/fs');

        [$exit, $output] = bsvcRun(['--check'], $env);

        expect($exit)->toBe(1, $output);
        expect($output)->toContain('HOST SERVICES CONTRACT: NOT SATISFIED');
        expect($output)->toContain('PASS     state:staging-main — PRE_DEPLOY');
        expect($output)->toContain('PASS     target:tits-guru — lifecycle=planned — zero service configuration');
        expect($output)->toContain('MISSING  path:/home/www/rateguru/staging/shared/storage/logs');
        expect($output)->toContain('MISSING  file:/etc/nginx/sites-available/rateguru-staging');
        expect($output)->toContain('MISSING  link:/etc/nginx/sites-enabled/rateguru-staging');
        expect($output)->toContain('MISSING  file:/etc/php/8.5/fpm/pool.d/rateguru-staging.conf');
        expect($output)->toContain('MISSING  file:/etc/supervisor/conf.d/rateguru-staging-queue.conf');
        expect($output)->toContain('MISSING  file:/etc/cron.d/rateguru-staging-scheduler');
        expect($output)->toContain('MISSING  file:/etc/ssh/sshd_config.d/70-rateguru-deploy.conf');
        expect($output)->toContain('DEFERRED queue:rateguru-staging-queue — target queue activation DEFERRED until the first release exists');
        expect($output)->toContain('MISSING  service:nginx');
        expect($output)->toContain('-> apply:');

        // Every external prerequisite is present in this fixture.
        expect($output)->toContain('PASS     external-prerequisite:tls-certificate');
        expect($output)->toContain('PASS     external-prerequisite:basic-auth');

        // Planned tits-guru: no production or tits-guru service file is ever
        // planned, mentioned or demanded.
        expect($output)->not->toContain('rateguru-production');
        expect($output)->not->toContain('rateguru-tits-guru');

        // Strictly read-only: no mutation, no reload, no service change.
        expect(bsvcTreeSnapshot($scratch.'/fs'))->toBe($before, '--check mutated the fixture');
        expect(bsvcSystemctlMutations($scratch))->toBe([]);
        expect(bsvcLog($scratch, 'children.log'))->not->toContain('--apply');
    } finally {
        bsvcCleanup($scratch);
    }
});

// =============================================================================
// --apply: clean PRE_DEPLOY host end to end
// =============================================================================

it('converges a clean PRE_DEPLOY host end to end: files, link, log directory, children in order, services, deferred queue', function () {
    $scratch = bsvcScratchDir();

    try {
        $env = bsvcFixture($scratch);
        $fs = $scratch.'/fs';

        [$exit, $output] = bsvcRun(['--apply'], $env);

        expect($exit)->toBe(0, $output);
        expect($output)->toContain('HOST SERVICES CONTRACT: SATISFIED');

        // Directly-owned files: installed byte-identical, contract mode.
        foreach (bsvcManagedFiles() as $logical => $src) {
            expect(is_file($fs.$logical))->toBeTrue("{$logical} must be installed");
            expect(file_get_contents($fs.$logical))->toBe(file_get_contents($src));
            expect(substr(sprintf('%o', fileperms($fs.$logical)), -3))->toBe('644');
            expect(bsvcLog($scratch, 'chown.log'))->toContain("root:root {$fs}{$logical}");
        }

        // Enabled symlink points at the sites-available entry.
        expect(is_link($fs.'/etc/nginx/sites-enabled/rateguru-staging'))->toBeTrue();
        expect(readlink($fs.'/etc/nginx/sites-enabled/rateguru-staging'))
            ->toBe('/etc/nginx/sites-available/rateguru-staging');

        // The exact service-support log directory, setgid, runtime-owned.
        $logs = $fs.'/home/www/rateguru/staging/shared/storage/logs';
        expect(is_dir($logs))->toBeTrue();
        expect(fileperms($logs) & 0o7777)->toBe(0o2770);
        expect(bsvcLog($scratch, 'chown.log'))->toContain("rateguru-staging:rateguru-staging {$logs}");

        // Children invoked in dependency order, via their own applies.
        $children = bsvcLog($scratch, 'children.log');
        $order = [
            'runtime-installer --verify',
            'hostlayout-installer --verify',
            'operations-installer --verify',
            'operations-installer --apply',
            'perimeter-installer --verify',
            'perimeter-installer --apply',
            // yt-dlp's isolation: host-wide, after the perimeter.
            'media-fetch-installer --verify',
            'media-fetch-installer --apply',
            // Brotli: host-wide. What no longer fits the installed nginx
            // comes out before the sites are tested; the rest converges
            // once they have.
            'nginx-brotli-installer --disable-unfit',
            // The host's one QUIC listener: host-wide, tested beside the sites
            // and before their one reload, so staging's `listen 443 quic;`
            // never runs without the server that gives the socket its options.
            'quic-listener-installer --verify',
            'quic-listener-installer --apply',
            'nginx-brotli-installer --verify',
            'nginx-brotli-installer --apply',
            // The proxy's addresses: host-wide, once the sites have converged.
            'trusted-proxies-installer --verify',
            'trusted-proxies-installer --apply',
            'public-storage-installer --verify --target staging-main',
            'public-storage-installer --apply --target staging-main',
            'nightwatch-installer --verify-deployment-marker --target staging-main',
            'nightwatch-installer --apply-deployment-marker --target staging-main',
            // The file hosts: on an Nginx whose sites have converged.
            'file-host-installer --verify --host media --target staging-main',
            'file-host-installer --apply --host media --target staging-main',
            'file-host-installer --verify --host static --target staging-main',
            'file-host-installer --apply --host static --target staging-main',
            'verify-mail-capture',
            'mail-capture-installer --apply',
            // The signer after capture and before the gateway: the gateway
            // wires its signed listeners to it.
            'mail-signing-installer --verify',
            'mail-signing-installer --apply',
            // After capture and the signer, never before: capture is where it
            // delivers, and the signer is what its signed listeners name.
            'mail-gateway-installer --verify',
            'mail-gateway-installer --apply',
        ];
        $position = -1;
        foreach ($order as $entry) {
            $next = strpos($children, $entry, $position + 1);
            expect($next)->not->toBeFalse("children.log lost '{$entry}' or its ordering:\n{$children}");
            $position = $next;
        }

        // Configuration validated before service activation.
        expect(bsvcLog($scratch, 'nginx.log'))->toContain('nginx -t');
        expect(bsvcLog($scratch, 'sshd.log'))->toContain('sshd -t');
        expect(bsvcLog($scratch, 'php-fpm.log'))->toContain('php-fpm -t');
        expect(bsvcLog($scratch, 'supervisorctl.log'))->toContain('supervisorctl reread');

        // Base services enabled and started.
        $systemctl = bsvcLog($scratch, 'systemctl.log');
        foreach (['cron', 'nginx', 'php8.5-fpm', 'supervisor', 'postgresql', 'redis-server'] as $unit) {
            expect($systemctl)->toContain("systemctl enable {$unit}");
            expect($systemctl)->toContain("systemctl start {$unit}");
        }

        // PRE_DEPLOY: queue activation deferred — no update/start of the
        // program, and supervisor was started BEFORE the program config was
        // installed (no autostart crash loop on a clean host).
        expect($output)->toContain('activation DEFERRED until the first release exists');
        expect(bsvcLog($scratch, 'supervisorctl.log'))->not->toContain('update');
        expect(bsvcLog($scratch, 'supervisorctl.log'))->not->toContain('start');

        $supervisorStart = strpos($systemctl, 'systemctl start supervisor');
        $confInstall = strpos(bsvcLog($scratch, 'install.log'), 'rateguru-staging-queue.conf');
        expect($supervisorStart)->not->toBeFalse();
        expect($confInstall)->not->toBeFalse();

        // No fake release, current or production/tits-guru resource exists.
        expect(file_exists($fs.'/home/www/rateguru/staging/current'))->toBeFalse('apply must never fabricate current');
        expect(glob($fs.'/home/www/rateguru/staging/releases/*'))->toBe([]);
        expect(file_exists($fs.'/etc/nginx/sites-available/rateguru-production'))->toBeFalse();
        expect(file_exists($fs.'/etc/php/8.5/fpm/pool.d/rateguru-production.conf'))->toBeFalse();
        expect(glob($fs.'/etc/nginx/sites-available/*'))->toBe([$fs.'/etc/nginx/sites-available/rateguru-staging']);

        // Secrets were inspected by presence only: never rewritten, never
        // printed.
        foreach (bsvcExternalPrerequisitePaths() as $path) {
            expect(file_get_contents($fs.$path))->toBe('SECRET-SENTINEL-'.md5($path)."\n", "{$path} was rewritten");
            expect($output)->not->toContain('SECRET-SENTINEL-'.md5($path));
        }
    } finally {
        bsvcCleanup($scratch);
    }
});

it('a second --apply on the converged host performs zero meaningful mutation', function () {
    $scratch = bsvcScratchDir();

    try {
        $env = bsvcFixture($scratch);

        [$exit1, $out1] = bsvcRun(['--apply'], $env);
        expect($exit1)->toBe(0, $out1);

        // Reset every log, then re-apply.
        foreach (glob($scratch.'/log/*') ?: [] as $log) {
            file_put_contents($log, '');
        }

        [$exit2, $out2] = bsvcRun(['--apply'], $env);

        expect($exit2)->toBe(0, $out2);
        expect($out2)->toContain('HOST SERVICES CONTRACT: SATISFIED');

        // No managed file was rewritten (the only install calls are the
        // per-run backup directories).
        $installs = bsvcLog($scratch, 'install.log');
        expect($installs)->not->toContain('/etc/');
        expect($installs)->not->toContain('storage/logs');

        // No service was enabled, started, stopped, reloaded or restarted.
        expect(bsvcSystemctlMutations($scratch))->toBe([]);

        // No child installer re-applied.
        expect(bsvcLog($scratch, 'children.log'))->not->toContain('--apply');
        expect($out2)->toContain('already compliant');
    } finally {
        bsvcCleanup($scratch);
    }
});

// =============================================================================
// DEPLOYED host
// =============================================================================

it('recognizes the compliant DEPLOYED staging host: --check and --verify pass, --apply mutates nothing', function () {
    $scratch = bsvcScratchDir();

    try {
        $env = bsvcFixture($scratch, ['profile' => 'compliant']);

        [$exit, $output] = bsvcRun(['--check'], $env);
        expect($exit)->toBe(0, $output);
        expect($output)->toContain('HOST SERVICES CONTRACT: SATISFIED');
        expect($output)->toContain('PASS     state:staging-main — DEPLOYED');
        expect($output)->toContain('PASS     queue:rateguru-staging-queue — RUNNING under supervisor');
        expect($output)->toContain('PASS     socket:/run/php/rateguru-staging.sock');
        expect($output)->not->toContain('DEFERRED queue:');

        [$exit, $output] = bsvcRun(['--verify'], $env);
        expect($exit)->toBe(0, $output);

        foreach (glob($scratch.'/log/*') ?: [] as $log) {
            file_put_contents($log, '');
        }

        [$exit, $output] = bsvcRun(['--apply'], $env);
        expect($exit)->toBe(0, $output);
        expect(bsvcLog($scratch, 'install.log'))->not->toContain('/etc/');
        expect(bsvcSystemctlMutations($scratch))->toBe([]);
        expect(bsvcLog($scratch, 'children.log'))->not->toContain('--apply');
    } finally {
        bsvcCleanup($scratch);
    }
});

it('--verify fails read-only on a non-compliant host, mutating nothing', function () {
    // A clean PRE_DEPLOY host: nothing installed yet -> contract not
    // satisfied, and strictly read-only.
    $scratch = bsvcScratchDir();

    try {
        $env = bsvcFixture($scratch);
        $before = bsvcTreeSnapshot($scratch.'/fs');

        [$exit, $output] = bsvcRun(['--verify'], $env);

        expect($exit)->toBe(1, $output);
        expect($output)->toContain('HOST SERVICES CONTRACT: NOT SATISFIED');
        expect(bsvcTreeSnapshot($scratch.'/fs'))->toBe($before, 'a failing --verify mutated the clean fixture');
        expect(bsvcSystemctlMutations($scratch))->toBe([]);
        expect(bsvcLog($scratch, 'children.log'))->not->toContain('--apply');
    } finally {
        bsvcCleanup($scratch);
    }

    // A compliant DEPLOYED host with one drifted managed file: --verify
    // reports the drift, fails, and never converges it (that is --apply's
    // job).
    $scratch = bsvcScratchDir();

    try {
        $env = bsvcFixture($scratch, ['profile' => 'compliant']);
        file_put_contents($scratch.'/fs/etc/nginx/sites-available/rateguru-staging', "# drifted nginx config\n");

        $before = bsvcTreeSnapshot($scratch.'/fs');
        [$exit, $output] = bsvcRun(['--verify'], $env);

        expect($exit)->toBe(1, $output);
        expect($output)->toContain('DRIFT    file:/etc/nginx/sites-available/rateguru-staging');
        expect($output)->toContain('HOST SERVICES CONTRACT: NOT SATISFIED');
        expect(bsvcTreeSnapshot($scratch.'/fs'))->toBe($before, 'a failing --verify mutated the drifted fixture');
        expect(bsvcSystemctlMutations($scratch))->toBe([]);
    } finally {
        bsvcCleanup($scratch);
    }
});

it('starts a stopped queue program on a DEPLOYED host and verifies it is stably RUNNING', function () {
    $scratch = bsvcScratchDir();

    try {
        $env = bsvcFixture($scratch, ['profile' => 'compliant']);
        unlink($scratch.'/toggles/queue-running');

        [$exit, $output] = bsvcRun(['--apply'], $env);

        expect($exit)->toBe(0, $output);
        expect($output)->toContain('queue:rateguru-staging-queue RUNNING (stable)');
        expect(bsvcLog($scratch, 'supervisorctl.log'))->toContain('update rateguru-staging-queue');
    } finally {
        bsvcCleanup($scratch);
    }
});

// =============================================================================
// Broken release state
// =============================================================================

it('fails closed in every mode for broken current shapes: dangling, outside releases, wrong type', function () {
    foreach ([
        'dangling' => 'dangling symlink',
        'outside' => 'resolves outside the releases directory',
        'wrongtype' => 'exists but is not a symlink',
    ] as $shape => $message) {
        $scratch = bsvcScratchDir();

        try {
            $env = bsvcFixture($scratch, ['current' => $shape]);

            [$exit, $output] = bsvcRun(['--check'], $env);
            expect($exit)->toBe(1, "broken current ({$shape}) must fail --check");
            expect($output)->toContain('CONFLICT state:staging-main');
            expect($output)->toContain($message);

            $before = bsvcTreeSnapshot($scratch.'/fs');
            [$exit, $output] = bsvcRun(['--apply'], $env);

            expect($exit)->toBe(1, "broken current ({$shape}) must fail --apply:\n{$output}");
            expect($output)->toContain('broken release state is never treated as PRE_DEPLOY');
            expect(bsvcTreeSnapshot($scratch.'/fs'))->toBe($before, "broken current ({$shape}) apply must not mutate");
            expect(bsvcLog($scratch, 'children.log'))->not->toContain('--apply');
        } finally {
            bsvcCleanup($scratch);
        }
    }
});

// =============================================================================
// Drift, conflicts and symlinked destinations
// =============================================================================

it('reports drift distinctly from missing/conflict and converges only the drifted file on apply', function () {
    $scratch = bsvcScratchDir();

    try {
        $env = bsvcFixture($scratch, ['profile' => 'compliant']);
        $fs = $scratch.'/fs';

        // Drift exactly one file.
        file_put_contents($fs.'/etc/nginx/sites-available/rateguru-staging', "# drifted nginx config\n");

        [$exit, $output] = bsvcRun(['--check'], $env);
        expect($exit)->toBe(1, $output);
        expect($output)->toContain('DRIFT    file:/etc/nginx/sites-available/rateguru-staging — content differs from its source');
        expect($output)->toContain("DRIFT: 1\n");

        foreach (glob($scratch.'/log/*') ?: [] as $log) {
            file_put_contents($log, '');
        }

        [$exit, $output] = bsvcRun(['--apply'], $env);
        expect($exit)->toBe(0, $output);

        // Only the drifted file was reinstalled; only nginx was reloaded.
        $installs = array_values(array_filter(
            explode("\n", bsvcLog($scratch, 'install.log')),
            fn (string $line): bool => str_contains($line, '/etc/'),
        ));
        expect($installs)->toHaveCount(1);
        expect($installs[0])->toContain('sites-available/rateguru-staging');

        expect(bsvcSystemctlMutations($scratch))->toBe(['systemctl reload nginx']);

        expect(file_get_contents($fs.'/etc/nginx/sites-available/rateguru-staging'))
            ->toBe(file_get_contents(base_path('infrastructure/config/nginx/rateguru-staging')));
    } finally {
        bsvcCleanup($scratch);
    }
});

it('reports wrong owner or mode on an installed file as DRIFT and reinstalls it', function () {
    $scratch = bsvcScratchDir();

    try {
        $env = bsvcFixture($scratch, ['profile' => 'compliant']);
        $fs = $scratch.'/fs';

        // Wrong owner on the pool; wrong mode on the cron.
        bsvcOwnerTableAdd($scratch, $fs.'/etc/php/8.5/fpm/pool.d/rateguru-staging.conf', 'www-data', 'www-data');
        chmod($fs.'/etc/cron.d/rateguru-staging-scheduler', 0o600);

        [$exit, $output] = bsvcRun(['--check'], $env);
        expect($exit)->toBe(1, $output);
        expect($output)->toContain('DRIFT    file:/etc/php/8.5/fpm/pool.d/rateguru-staging.conf — owned www-data:www-data, required root:root');
        expect($output)->toContain('DRIFT    file:/etc/cron.d/rateguru-staging-scheduler — mode 600, required 0644');

        [$exit, $output] = bsvcRun(['--apply'], $env);
        expect($exit)->toBe(0, $output);
        expect(substr(sprintf('%o', fileperms($fs.'/etc/cron.d/rateguru-staging-scheduler')), -3))->toBe('644');
    } finally {
        bsvcCleanup($scratch);
    }
});

it('repoints a wrong enabled symlink and refuses a non-symlink at the enabled path', function () {
    // Wrong target: DRIFT, converged by apply.
    $scratch = bsvcScratchDir();

    try {
        $env = bsvcFixture($scratch, ['profile' => 'compliant']);
        $fs = $scratch.'/fs';

        unlink($fs.'/etc/nginx/sites-enabled/rateguru-staging');
        symlink('/etc/nginx/sites-available/default', $fs.'/etc/nginx/sites-enabled/rateguru-staging');

        [$exit, $output] = bsvcRun(['--check'], $env);
        expect($exit)->toBe(1, $output);
        expect($output)->toContain('DRIFT    link:/etc/nginx/sites-enabled/rateguru-staging — symlink points at /etc/nginx/sites-available/default');

        [$exit, $output] = bsvcRun(['--apply'], $env);
        expect($exit)->toBe(0, $output);
        expect(readlink($fs.'/etc/nginx/sites-enabled/rateguru-staging'))
            ->toBe('/etc/nginx/sites-available/rateguru-staging');
    } finally {
        bsvcCleanup($scratch);
    }

    // Non-symlink at the enabled path: CONFLICT, apply fails before mutation.
    $scratch = bsvcScratchDir();

    try {
        $env = bsvcFixture($scratch, ['profile' => 'compliant']);
        $fs = $scratch.'/fs';

        unlink($fs.'/etc/nginx/sites-enabled/rateguru-staging');
        file_put_contents($fs.'/etc/nginx/sites-enabled/rateguru-staging', "not a symlink\n");

        [$exit, $output] = bsvcRun(['--check'], $env);
        expect($exit)->toBe(1, $output);
        expect($output)->toContain('CONFLICT link:/etc/nginx/sites-enabled/rateguru-staging — exists but is not a symlink');

        [$exit, $output] = bsvcRun(['--apply'], $env);
        expect($exit)->toBe(1, $output);
        expect($output)->toContain('enabled site path exists but is not a symlink');
    } finally {
        bsvcCleanup($scratch);
    }
});

it('refuses wrong-type and symlinked destinations without touching them', function () {
    // A directory where the pool file belongs.
    $scratch = bsvcScratchDir();

    try {
        $env = bsvcFixture($scratch, ['profile' => 'compliant']);
        $fs = $scratch.'/fs';

        unlink($fs.'/etc/php/8.5/fpm/pool.d/rateguru-staging.conf');
        mkdir($fs.'/etc/php/8.5/fpm/pool.d/rateguru-staging.conf');

        [$exit, $output] = bsvcRun(['--check'], $env);
        expect($exit)->toBe(1, $output);
        expect($output)->toContain('CONFLICT file:/etc/php/8.5/fpm/pool.d/rateguru-staging.conf — is a directory');

        [$exit, $output] = bsvcRun(['--apply'], $env);
        expect($exit)->toBe(1, $output);
        expect($output)->toContain('destination exists but is not a regular file');
        expect(is_dir($fs.'/etc/php/8.5/fpm/pool.d/rateguru-staging.conf'))->toBeTrue('the conflicting directory must not be deleted or replaced');
    } finally {
        bsvcCleanup($scratch);
    }

    // A symlink planted at a managed destination (symlink attack): never
    // followed, never written through.
    $scratch = bsvcScratchDir();

    try {
        $env = bsvcFixture($scratch, ['profile' => 'compliant']);
        $fs = $scratch.'/fs';

        $victim = $scratch.'/victim.txt';
        file_put_contents($victim, "VICTIM CONTENT\n");
        unlink($fs.'/etc/ssh/sshd_config.d/70-rateguru-deploy.conf');
        symlink($victim, $fs.'/etc/ssh/sshd_config.d/70-rateguru-deploy.conf');

        [$exit, $output] = bsvcRun(['--apply'], $env);
        expect($exit)->toBe(1, $output);
        expect($output)->toContain('destination is a symlink');
        expect(file_get_contents($victim))->toBe("VICTIM CONTENT\n", 'the symlink target must never be written through');
        expect(is_link($fs.'/etc/ssh/sshd_config.d/70-rateguru-deploy.conf'))->toBeTrue();
    } finally {
        bsvcCleanup($scratch);
    }
});

// =============================================================================
// External prerequisites
// =============================================================================

it('fails --apply before any mutation when TLS, private key or Basic Auth material is missing — naming category and path only', function () {
    foreach ([
        '/etc/letsencrypt/live/rateguru.staging.myprojects.pp.ua/fullchain.pem' => 'tls-certificate',
        '/etc/letsencrypt/live/rateguru.staging.myprojects.pp.ua/privkey.pem' => 'tls-private-key',
        '/etc/nginx/rateguru-staging.htpasswd' => 'basic-auth',
    ] as $path => $category) {
        $scratch = bsvcScratchDir();

        try {
            $env = bsvcFixture($scratch, ['omitExternal' => [$path]]);

            [$exit, $output] = bsvcRun(['--check'], $env);
            expect($exit)->toBe(1);
            expect($output)->toContain("MISSING  external-prerequisite:{$category} — absent: {$path}");

            $before = bsvcTreeSnapshot($scratch.'/fs');
            [$exit, $output] = bsvcRun(['--apply'], $env);

            expect($exit)->toBe(1, $output);
            expect($output)->toContain("EXTERNAL PREREQUISITE MISSING: {$category} ({$path})");
            expect(bsvcTreeSnapshot($scratch.'/fs'))->toBe($before, "a missing {$category} must block every mutation");
            expect(bsvcSystemctlMutations($scratch))->toBe([]);
            expect(bsvcLog($scratch, 'children.log'))->not->toContain('--apply');

            // Never created, never faked.
            expect(file_exists($scratch.'/fs'.$path))->toBeFalse('the missing external prerequisite must never be fabricated');
        } finally {
            bsvcCleanup($scratch);
        }
    }
});

// =============================================================================
// Config validation failure -> rollback
// =============================================================================

it('rolls back the candidate and preserves the previous running state when a config test fails', function () {
    foreach ([
        'nginx-t-fail' => ['nginx -t failed', '/etc/nginx/sites-available/rateguru-staging'],
        'sshd-t-fail' => ['sshd configuration test failed', '/etc/ssh/sshd_config.d/70-rateguru-deploy.conf'],
        'php-fpm-t-fail' => ['PHP-FPM configuration test failed', '/etc/php/8.5/fpm/pool.d/rateguru-staging.conf'],
        'supervisor-reread-fail' => ['supervisorctl reread reported a configuration error', '/etc/supervisor/conf.d/rateguru-staging-queue.conf'],
    ] as $toggle => [$message, $logical]) {
        $scratch = bsvcScratchDir();

        try {
            $env = bsvcFixture($scratch, ['profile' => 'compliant']);
            $fs = $scratch.'/fs';

            // Drift the family's file so apply must install a candidate, and
            // make its validation fail.
            $previous = "# previous installed configuration\n";
            file_put_contents($fs.$logical, $previous);
            touch($scratch.'/toggles/'.$toggle);

            [$exit, $output] = bsvcRun(['--apply'], $env);

            expect($exit)->toBe(1, $output);
            expect($output)->toContain($message);
            expect($output)->toContain('rollback complete');

            // The previous file is back, byte-identical.
            expect(file_get_contents($fs.$logical))->toBe($previous, "{$logical} must be restored after a failed {$toggle}");

            // The service was never reloaded with the invalid candidate, and
            // nothing that was running was stopped.
            $mutations = bsvcSystemctlMutations($scratch);
            foreach ($mutations as $mutation) {
                expect($mutation)->not->toContain('reload nginx');
                expect($mutation)->not->toContain('reload php8.5-fpm');
            }

            foreach (['nginx', 'php8.5-fpm', 'supervisor', 'ssh'] as $unit) {
                expect(file_exists($scratch.'/svc/'.$unit.'.active'))->toBeTrue("{$unit} must still be running after the failed apply");
            }
        } finally {
            bsvcCleanup($scratch);
        }
    }
});

it('reverts service enable/start state changes when a later step fails', function () {
    $scratch = bsvcScratchDir();

    try {
        // Clean host, but mail capture apply fails — everything earlier
        // (files, service starts) must be rolled back.
        $env = bsvcFixture($scratch);
        touch($scratch.'/toggles/mail-capture-installer-apply-fail');

        [$exit, $output] = bsvcRun(['--apply'], $env);

        expect($exit)->toBe(1, $output);
        expect($output)->toContain('install-mail-capture --apply failed');
        expect($output)->toContain('rollback complete');

        // Every directly-owned file this run installed was removed again.
        foreach (array_keys(bsvcManagedFiles()) as $logical) {
            expect(file_exists($scratch.'/fs'.$logical))->toBeFalse("{$logical} must be removed by rollback");
        }
        expect(is_link($scratch.'/fs/etc/nginx/sites-enabled/rateguru-staging'))->toBeFalse('the enabled link must be removed by rollback');

        // Services this run started/enabled were stopped/disabled again.
        foreach (['nginx', 'php8.5-fpm', 'supervisor'] as $unit) {
            expect(file_exists($scratch.'/svc/'.$unit.'.active'))->toBeFalse("{$unit} started by this run must be stopped by rollback");
            expect(file_exists($scratch.'/svc/'.$unit.'.enabled'))->toBeFalse("{$unit} enabled by this run must be disabled by rollback");
        }

        // ssh was running before this run and stays running.
        expect(file_exists($scratch.'/svc/ssh.active'))->toBeTrue('ssh must never be stopped by rollback');
    } finally {
        bsvcCleanup($scratch);
    }
});

it('re-applies the restored supervisor program configuration when a later step fails after supervisorctl update ran', function () {
    $scratch = bsvcScratchDir();

    try {
        // DEPLOYED host with a drifted supervisor conf (so apply reinstalls
        // it and pushes it into the running supervisor via update), then a
        // later component (mail capture) fails.
        $env = bsvcFixture($scratch, ['profile' => 'compliant']);
        $conf = $scratch.'/fs/etc/supervisor/conf.d/rateguru-staging-queue.conf';
        $previous = "# previous installed supervisor configuration\n";
        file_put_contents($conf, $previous);

        unlink($scratch.'/toggles/verify-mail-capture-compliant');
        touch($scratch.'/toggles/mail-capture-installer-apply-fail');

        [$exit, $output] = bsvcRun(['--apply'], $env);

        expect($exit)->toBe(1, $output);
        expect($output)->toContain('install-mail-capture --apply failed');
        expect($output)->toContain('rollback complete');

        // The file is back to its exact previous content, and the running
        // supervisor was re-pointed at the restored configuration — never
        // left on the rolled-back candidate.
        expect(file_get_contents($conf))->toBe($previous);
        expect($output)->toContain('rollback: supervisor program rateguru-staging-queue re-applied from the restored configuration');

        // Validation preceded the re-apply: a reread ran before the final
        // update in the supervisorctl log.
        $supervisorctl = bsvcLog($scratch, 'supervisorctl.log');
        expect(strrpos($supervisorctl, 'supervisorctl reread'))
            ->toBeLessThan(strrpos($supervisorctl, 'supervisorctl update rateguru-staging-queue'));
    } finally {
        bsvcCleanup($scratch);
    }
});

it('aborts immediately when a child installer fails, without invoking later components', function () {
    $scratch = bsvcScratchDir();

    try {
        $env = bsvcFixture($scratch);
        touch($scratch.'/toggles/operations-installer-apply-fail');

        [$exit, $output] = bsvcRun(['--apply'], $env);

        expect($exit)->toBe(1, $output);
        expect($output)->toContain('install-target-operations --apply failed');

        $children = bsvcLog($scratch, 'children.log');
        expect($children)->not->toContain('perimeter-installer --apply');
        expect($children)->not->toContain('public-storage-installer');
        expect($children)->not->toContain('mail-capture-installer');

        // No later directly-owned file was installed either.
        expect(file_exists($scratch.'/fs/etc/ssh/sshd_config.d/70-rateguru-deploy.conf'))->toBeFalse();
        expect(file_exists($scratch.'/fs/etc/nginx/sites-available/rateguru-staging'))->toBeFalse();
    } finally {
        bsvcCleanup($scratch);
    }
});

// =============================================================================
// Services
// =============================================================================

it('enables and starts stopped base services, and leaves compliant ones untouched', function () {
    $scratch = bsvcScratchDir();

    try {
        // Compliant deployed host except redis is stopped and postgresql is
        // active but disabled.
        $env = bsvcFixture($scratch, ['profile' => 'compliant']);
        unlink($scratch.'/svc/redis-server.active');
        unlink($scratch.'/svc/postgresql.enabled');

        [$exit, $output] = bsvcRun(['--check'], $env);
        expect($exit)->toBe(1, $output);
        expect($output)->toContain('MISSING  service:redis-server — enabled but not active');
        expect($output)->toContain('MISSING  service:postgresql — active but not enabled');

        foreach (glob($scratch.'/log/*') ?: [] as $log) {
            file_put_contents($log, '');
        }

        [$exit, $output] = bsvcRun(['--apply'], $env);
        expect($exit)->toBe(0, $output);

        // Exactly the two needed mutations happened — nothing else was
        // enabled, started, stopped, reloaded or restarted.
        expect(bsvcSystemctlMutations($scratch))->toBe([
            'systemctl enable postgresql',
            'systemctl start redis-server',
        ]);
    } finally {
        bsvcCleanup($scratch);
    }
});

// =============================================================================
// Slice 5.5: mail-capture verification is genuinely read-only
// =============================================================================

it('only ever invokes verify-mail-capture in --read-only mode, in every mode including apply', function () {
    // verify-mail-capture's default (--e2e) sends SMTP, deletes messages and
    // stops/starts the mirror service. If this installer used it, its
    // --check/--verify would be mutating — and bootstrap-host, which delegates
    // to them, would inherit that. The full acceptance run stays an explicit
    // operator command.
    foreach (['clean', 'compliant'] as $profile) {
        foreach (['--check', '--verify', '--apply'] as $mode) {
            $scratch = bsvcScratchDir();

            try {
                $env = bsvcFixture($scratch, ['profile' => $profile]);
                bsvcRun([$mode], $env);

                $invocations = array_values(array_filter(
                    explode("\n", bsvcLog($scratch, 'children.log')),
                    fn (string $line): bool => str_starts_with($line, 'verify-mail-capture'),
                ));

                expect($invocations)->not->toBe(
                    [],
                    "{$profile} {$mode} never reached verify-mail-capture — the assertion would be vacuous",
                );

                foreach ($invocations as $invocation) {
                    // toContain() is variadic in Pest — a second argument
                    // would be another needle, not a failure message.
                    expect(str_contains($invocation, '--read-only'))
                        ->toBeTrue("{$profile} {$mode} invoked the mutating mail-capture verifier: {$invocation}");
                }
            } finally {
                bsvcCleanup($scratch);
            }
        }
    }
});

// =============================================================================
// Secrets never enter output
// =============================================================================

it('never prints secret content in any mode', function () {
    $scratch = bsvcScratchDir();

    try {
        $env = bsvcFixture($scratch, ['profile' => 'compliant']);
        $fs = $scratch.'/fs';

        // Also give the informational secret-readiness files sentinel
        // content.
        @mkdir($fs.'/home/www/rateguru/staging/shared', 0o755, true);
        @mkdir($fs.'/home/deploy-rateguru-staging/.ssh', 0o755, true);
        @mkdir($fs.'/root/.config/rclone', 0o755, true);
        file_put_contents($fs.'/home/www/rateguru/staging/shared/.env', "APP_KEY=base64:ENV-SECRET-SENTINEL\n");
        file_put_contents($fs.'/home/deploy-rateguru-staging/.ssh/authorized_keys', "ssh-ed25519 DEPLOY-KEY-SENTINEL\n");
        file_put_contents($fs.'/root/.config/rclone/rclone.conf', "b2_account_key = RCLONE-SECRET-SENTINEL\n");

        foreach (['--check', '--verify', '--apply'] as $mode) {
            [, $output] = bsvcRun([$mode], $env);

            foreach (['ENV-SECRET-SENTINEL', 'DEPLOY-KEY-SENTINEL', 'RCLONE-SECRET-SENTINEL', 'SECRET-SENTINEL-'] as $sentinel) {
                expect(str_contains($output, $sentinel))->toBeFalse("{$mode} output leaked secret content ({$sentinel})");
            }
        }

        // Present secret-readiness files are PASS by presence only, and were
        // never rewritten.
        [, $output] = bsvcRun(['--check'], $env);
        expect($output)->toContain('PASS     secret:laravel-env:staging-main');
        expect(file_get_contents($fs.'/home/www/rateguru/staging/shared/.env'))->toBe("APP_KEY=base64:ENV-SECRET-SENTINEL\n");
    } finally {
        bsvcCleanup($scratch);
    }
});

// =============================================================================
// Documentation and roadmap
// =============================================================================

it('documents the ownership boundaries and the PRE_DEPLOY/DEPLOYED distinction in the runbook', function () {
    $runbook = File::get(base_path('infrastructure/runbooks/bootstrap-services.md'));

    expect($runbook)
        ->toContain('install-bootstrap-services')
        ->toContain('install-target-operations')
        ->toContain('install-target-perimeter')
        ->toContain('install-public-storage-access')
        ->toContain('install-file-host')
        ->toContain('install-mail-capture')
        ->toContain('PRE_DEPLOY')
        ->toContain('DEPLOYED')
        ->toContain('EXTERNAL PREREQUISITE MISSING');

    // The clean-VPS architecture note: bootstrap readiness and application
    // runtime readiness are distinct; no release is ever fabricated.
    expect($runbook)->toContain('never fabricate');

    // The known first-deploy queue-activation gap is documented as a
    // 5.5/5.6 integration fix, not silently ignored.
    expect($runbook)->toContain('5.5/5.6');
});

// =============================================================================
// Nginx worker supplementary groups (the clean-VPS blocker #2).
//
// Adding www-data to a code group in /etc/group does not change the
// supplementary groups of Nginx workers that are already running. A host can
// therefore have a perfectly correct account database and still 404 every
// request, because the live workers predate the membership. Only a reload
// (never a restart) replaces them.
// =============================================================================

it('does not pass when the account is a code-group member but the running workers are stale', function () {
    foreach (['--check', '--verify'] as $mode) {
        $scratch = bsvcScratchDir();

        try {
            // Workers carry only www-data's own GID — exactly the clean-VPS
            // state after 5.3 appended the membership but before any reload.
            $env = bsvcFixture($scratch, [
                'profile' => 'compliant',
                'nginxWorkers' => ['4101' => ['33'], '4102' => ['33']],
            ]);

            $before = bsvcTreeSnapshot($scratch.'/fs');
            [$exit, $output] = bsvcRun([$mode], $env);

            expect($exit)->toBe(1, "{$mode} must not pass with stale workers:\n{$output}");
            expect($output)->toContain('DRIFT    nginx-workers:rateguru-staging-code');
            expect($output)->toContain('running workers predate the rateguru-staging-code membership');

            // Read-only means read-only: no reload, no restart, no mutation.
            expect(bsvcSystemctlMutations($scratch))->toBe([], "{$mode} must not touch any service");
            expect(bsvcTreeSnapshot($scratch.'/fs'))->toBe($before, "{$mode} mutated the fixture");
        } finally {
            bsvcCleanup($scratch);
        }
    }
});

it('--apply reloads nginx once for stale workers and then verifies the replacements carry the group', function () {
    $scratch = bsvcScratchDir();

    try {
        $env = bsvcFixture($scratch, [
            'profile' => 'compliant',
            'nginxWorkers' => ['4101' => ['33'], '4102' => ['33']],
        ]);

        [$exit, $output] = bsvcRun(['--apply'], $env);

        expect($exit)->toBe(0, $output);
        expect($output)->toContain('service:nginx workers are stale — reloading once');
        expect($output)->toContain('stale: rateguru-staging-code:');
        expect($output)->toContain('nginx-workers:rateguru-staging-code every running worker carries the code-group GID');
        expect($output)->toContain('HOST SERVICES CONTRACT: SATISFIED');

        // Reload, never restart — and exactly once.
        $mutations = bsvcSystemctlMutations($scratch);
        expect($mutations)->toBe(['systemctl reload nginx']);

        // The configuration was validated before the reload.
        expect(bsvcLog($scratch, 'nginx.log'))->toContain('nginx -t');
    } finally {
        bsvcCleanup($scratch);
    }
});

it('--apply performs no nginx reload when the running workers already carry the group', function () {
    $scratch = bsvcScratchDir();

    try {
        // The default compliant fixture already has current workers.
        $env = bsvcFixture($scratch, ['profile' => 'compliant']);

        [$exit, $output] = bsvcRun(['--apply'], $env);

        expect($exit)->toBe(0, $output);
        expect($output)->toContain('workers already carry every active code group — no reload needed');
        expect(bsvcSystemctlMutations($scratch))->toBe([], 'a converged host must not be reloaded');

        // And a second apply stays mutation-free too.
        foreach (glob($scratch.'/log/*') ?: [] as $log) {
            file_put_contents($log, '');
        }

        [$exit2, $out2] = bsvcRun(['--apply'], $env);
        expect($exit2)->toBe(0, $out2);
        expect(bsvcSystemctlMutations($scratch))->toBe([]);
    } finally {
        bsvcCleanup($scratch);
    }
});

it('fails closed when a reload does not produce workers carrying the required group', function () {
    $scratch = bsvcScratchDir();

    try {
        $env = bsvcFixture($scratch, [
            'profile' => 'compliant',
            'nginxWorkers' => ['4101' => ['33']],
        ]);
        // The reload happens but the replacements are still stale — the
        // installer must not declare the contract satisfied.
        touch($scratch.'/toggles/nginx-reload-keeps-stale-workers');

        [$exit, $output] = bsvcRun(['--apply'], $env);

        expect($exit)->toBe(1, $output);
        expect($output)->toContain('nginx workers still do not carry the rateguru-staging-code GID after activation');
        expect($output)->toContain('cannot read /home/www/rateguru/staging/current/public');
    } finally {
        bsvcCleanup($scratch);
    }
});

/**
 * A genuine multi-active-target repository: the real infrastructure/ tree
 * copied to a scratch root, its registry replaced by one declaring TWO
 * lifecycle=active targets with different code groups (plus the planned
 * tits-guru), the targets validator's active allowlist widened to match, and
 * a full set of committed service sources authored for the second target.
 *
 * The installer derives REPO_ROOT from its own location, so running the copy
 * exercises the real script against a real second target — no fabricated
 * GIDs and no new override surface.
 *
 * @return array{0: string, 1: array<string, string>} [scriptPath, env]
 */
function bsvcMultiTargetRepo(string $scratch, array $options = []): array
{
    $repo = $scratch.'/repo';
    exec('cp -R '.escapeshellarg(base_path('infrastructure')).' '.escapeshellarg($repo.'-infra-tmp').' 2>&1', $o, $c);
    expect($c)->toBe(0, 'could not copy the infrastructure tree');
    @mkdir($repo, 0o755, true);
    rename($repo.'-infra-tmp', $repo.'/infrastructure');

    // Two active targets, different code groups; tits-guru planned.
    $registry = committedRegistryWithLifecycles(['tits-guru' => 'planned']);
    $second = $registry['targets']['staging-main'];
    $second['id'] = 'staging-second';
    $second['application_root'] = '/home/www/rateguru/second';
    $second['runtime_user'] = 'rateguru-second';
    $second['runtime_group'] = 'rateguru-second';
    $second['deploy_user'] = 'deploy-rateguru-second';
    $second['code_group'] = 'rateguru-second-code';
    $second['incoming_artifacts'] = '/home/deploy-rateguru-second/incoming';
    $second['database'] = ['name' => 'rateguru_second', 'application_role' => 'rateguru_second_app'];
    $second['health'] = ['url' => 'http://127.0.0.1/', 'host_header' => 'rateguru-second.internal'];
    $second['public_hostnames'] = ['second.staging.myprojects.pp.ua'];
    unset($second['media_hostname'], $second['static_hostname']);
    $second['backup'] = ['namespace' => 'second', 'local_retention_days' => 5, 'offsite_retention_days' => 14, 'minimum_retained_backups' => 2];
    $second['php_fpm'] = ['pool' => 'rateguru-second', 'socket' => '/run/php/rateguru-second.sock'];
    $second['supervisor'] = ['program' => 'rateguru-second-queue', 'queue' => 'rateguru-second'];
    $second['scheduler'] = ['name' => 'rateguru-second-scheduler'];
    $second['nginx'] = ['site_name' => 'rateguru-second', 'internal_hostname' => 'rateguru-second.internal'];
    // Its own generated environment template: two targets sharing one would have
    // the renderer write the first target's identity and then overwrite it with
    // the second's, so the registry rejects it.
    $second['environment_template'] = 'infrastructure/templates/environment/second.env.example';
    $registry['targets']['staging-second'] = $second;

    file_put_contents(
        $repo.'/infrastructure/config/deployment-targets.json',
        json_encode($registry, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES)."\n",
    );

    // The validator allows only its reviewed targets to be active; widen it
    // to this fixture's two for this fixture only.
    $targets = $repo.'/infrastructure/scripts/targets';
    file_put_contents($targets, targetsSourceAllowingActive(File::get($targets), 'staging-main', 'staging-second'));

    // Committed service sources for the second target, derived from the
    // first so every registry/config consistency check still applies.
    foreach ([
        'config/nginx/rateguru-staging' => 'config/nginx/rateguru-second',
        'config/php-fpm/rateguru-staging.conf' => 'config/php-fpm/rateguru-second.conf',
        'config/supervisor/rateguru-staging-queue.conf' => 'config/supervisor/rateguru-second-queue.conf',
        'config/cron/rateguru-staging-scheduler' => 'config/cron/rateguru-second-scheduler',
    ] as $from => $to) {
        $body = File::get($repo.'/infrastructure/'.$from);
        $body = str_replace(
            ['/home/www/rateguru/staging', 'rateguru-staging-queue', 'rateguru-staging', 'rateguru.staging.myprojects.pp.ua'],
            ['/home/www/rateguru/second', 'rateguru-second-queue', 'rateguru-second', 'second.staging.myprojects.pp.ua'],
            $body,
        );
        file_put_contents($repo.'/infrastructure/'.$to, $body);
    }

    return [$repo.'/infrastructure/scripts/install-bootstrap-services', $options];
}

it('requires www-data in every active target code group, on a real two-active-target registry', function () {
    $scratch = bsvcScratchDir();

    try {
        // Workers carry only the FIRST target's code group (5010). The
        // second target's group (5020) is genuinely declared by the registry
        // now, not fabricated.
        $env = bsvcFixture($scratch, [
            'profile' => 'compliant',
            'nginxWorkers' => ['4101' => ['33', '5010']],
        ]);
        [$script] = bsvcMultiTargetRepo($scratch);
        // The scratch checkout's own registry, not the fixture default.
        unset($env['RATEGURU_BOOTSTRAPSVC_SOURCE_REGISTRY']);

        // The second target's group exists in the group database.
        file_put_contents($scratch.'/fs/etc-group', file_get_contents($scratch.'/fs/etc-group')
            ."rateguru-second:x:5002:\nrateguru-second-code:x:5020:rateguru-second,www-data\n");

        $descriptors = [1 => ['pipe', 'w'], 2 => ['redirect', 1]];
        $process = proc_open(array_merge(['bash', $script, '--check'], []), $descriptors, $pipes, null, $env);
        $output = stream_get_contents($pipes[1]);
        fclose($pipes[1]);
        $exit = proc_close($process);

        // Both targets are active and both code groups are asserted.
        expect($output)->toContain('2 active target(s): staging-main staging-second');
        expect($output)->toContain('PASS     nginx-workers:rateguru-staging-code');
        expect($output)->toContain('DRIFT    nginx-workers:rateguru-second-code');
        expect($output)->toContain('worker(s) without gid 5020');
        expect($exit)->toBe(1, "a worker missing one active code group must not pass:\n{$output}");

        // The planned target never appears in the worker contract.
        expect($output)->not->toContain('nginx-workers:tits-guru');
        expect($output)->toContain('target:tits-guru — lifecycle=planned');
    } finally {
        bsvcCleanup($scratch);
    }
});

it('passes on the two-active-target registry once workers carry both code groups', function () {
    $scratch = bsvcScratchDir();

    try {
        $env = bsvcFixture($scratch, [
            'profile' => 'compliant',
            'nginxWorkers' => ['4101' => ['33', '5010', '5020'], '4102' => ['33', '5010', '5020']],
        ]);
        [$script] = bsvcMultiTargetRepo($scratch);
        // The scratch checkout's own registry, not the fixture default.
        unset($env['RATEGURU_BOOTSTRAPSVC_SOURCE_REGISTRY']);

        file_put_contents($scratch.'/fs/etc-group', file_get_contents($scratch.'/fs/etc-group')
            ."rateguru-second:x:5002:\nrateguru-second-code:x:5020:rateguru-second,www-data\n");

        $descriptors = [1 => ['pipe', 'w'], 2 => ['redirect', 1]];
        $process = proc_open(['bash', $script, '--check'], $descriptors, $pipes, null, $env);
        $output = stream_get_contents($pipes[1]);
        fclose($pipes[1]);
        proc_close($process);

        expect($output)->toContain('PASS     nginx-workers:rateguru-staging-code');
        expect($output)->toContain('PASS     nginx-workers:rateguru-second-code');
        expect(bsvcSystemctlMutations($scratch))->toBe([], '--check must never touch a service');
    } finally {
        bsvcCleanup($scratch);
    }
});

/**
 * Extend a compliant fixture with everything the SECOND active target needs
 * for a full --apply: identities, filesystem roots and its PHP-FPM socket.
 */
function bsvcAddSecondTargetHostState(string $scratch): void
{
    $fs = $scratch.'/fs';

    file_put_contents($fs.'/etc-group', file_get_contents($fs.'/etc-group')
        ."rateguru-second:x:5002:\nrateguru-second-code:x:5020:rateguru-second,www-data\n");

    file_put_contents($fs.'/etc-passwd', file_get_contents($fs.'/etc-passwd')
        ."rateguru-second:x:5003:5002::/home/www/rateguru/second:/usr/sbin/nologin\n"
        ."deploy-rateguru-second:x:5004:5004::/home/deploy-rateguru-second:/bin/bash\n");

    foreach (['/home/www/rateguru/second/shared/storage', '/home/www/rateguru/second/releases'] as $dir) {
        @mkdir($fs.$dir, 0o755, true);
    }

    // External prerequisites the second target's committed vhost references.
    // The installer correctly refuses to apply without them, so the fixture
    // must supply them exactly as an operator would.
    foreach ([
        '/etc/nginx/rateguru-second.htpasswd',
        '/etc/letsencrypt/live/second.staging.myprojects.pp.ua/fullchain.pem',
        '/etc/letsencrypt/live/second.staging.myprojects.pp.ua/privkey.pem',
    ] as $path) {
        @mkdir(dirname($fs.$path), 0o755, true);
        file_put_contents($fs.$path, 'SECRET-SENTINEL-'.md5($path)."\n");
    }

    // The second pool's socket, presented as a socket via the type table.
    touch($fs.'/run/php/rateguru-second.sock');
    chmod($fs.'/run/php/rateguru-second.sock', 0o660);
    file_put_contents($fs.'/type-table.txt', $fs."/run/php/rateguru-second.sock|TYPE|socket\n", FILE_APPEND);
    bsvcOwnerTableAdd($scratch, $fs.'/run/php/rateguru-second.sock', 'www-data', 'www-data');
}

it('--apply on a real two-active-target host performs exactly one validated nginx reload', function () {
    $scratch = bsvcScratchDir();

    try {
        // Both targets stale: workers carry neither code group. A per-target
        // reload would produce two; the aggregated phase must produce one.
        $env = bsvcFixture($scratch, [
            'profile' => 'compliant',
            'nginxWorkers' => ['4101' => ['33']],
            'nginxFreshWorkerGids' => '33 5010 5020',
        ]);
        [$script] = bsvcMultiTargetRepo($scratch);
        // The scratch checkout's own registry, not the fixture default.
        unset($env['RATEGURU_BOOTSTRAPSVC_SOURCE_REGISTRY']);
        bsvcAddSecondTargetHostState($scratch);

        $descriptors = [1 => ['pipe', 'w'], 2 => ['redirect', 1]];
        $process = proc_open(['bash', $script, '--apply'], $descriptors, $pipes, null, $env);
        $output = stream_get_contents($pipes[1]);
        fclose($pipes[1]);
        $exit = proc_close($process);

        expect($exit)->toBe(0, $output);
        expect($output)->toContain('2 active target(s): staging-main staging-second');

        // Exactly one nginx reload for the whole apply, not one per target.
        $reloads = array_values(array_filter(
            bsvcSystemctlMutations($scratch),
            fn (string $line): bool => $line === 'systemctl reload nginx',
        ));
        expect($reloads)->toHaveCount(1, "expected exactly one nginx reload:\n".implode("\n", bsvcSystemctlMutations($scratch)));

        // Never a restart for this condition.
        expect(implode("\n", bsvcSystemctlMutations($scratch)))->not->toContain('restart nginx');

        // Both targets' code groups were verified after the single reload.
        expect($output)->toContain('nginx-workers:rateguru-staging-code every running worker carries');
        expect($output)->toContain('nginx-workers:rateguru-second-code every running worker carries');
        expect($output)->toContain('HOST SERVICES CONTRACT: SATISFIED');

        // The planned target got no service configuration at all.
        expect($output)->not->toContain('nginx-workers:tits-guru');
        expect(file_exists($scratch.'/fs/etc/nginx/sites-available/rateguru-production'))->toBeFalse();
    } finally {
        bsvcCleanup($scratch);
    }
});

it('--apply on a converged two-active-target host reloads nginx zero times', function () {
    $scratch = bsvcScratchDir();

    try {
        // Workers already carry both code groups and both sites are already
        // installed by the first apply.
        $env = bsvcFixture($scratch, [
            'profile' => 'compliant',
            'nginxWorkers' => ['4101' => ['33', '5010', '5020']],
            'nginxFreshWorkerGids' => '33 5010 5020',
        ]);
        [$script] = bsvcMultiTargetRepo($scratch);
        // The scratch checkout's own registry, not the fixture default.
        unset($env['RATEGURU_BOOTSTRAPSVC_SOURCE_REGISTRY']);
        bsvcAddSecondTargetHostState($scratch);

        $descriptors = [1 => ['pipe', 'w'], 2 => ['redirect', 1]];
        $first = proc_open(['bash', $script, '--apply'], $descriptors, $pipes, null, $env);
        $firstOutput = stream_get_contents($pipes[1]);
        fclose($pipes[1]);
        expect(proc_close($first))->toBe(0, $firstOutput);

        foreach (glob($scratch.'/log/*') ?: [] as $log) {
            file_put_contents($log, '');
        }

        $second = proc_open(['bash', $script, '--apply'], $descriptors, $pipes, null, $env);
        $secondOutput = stream_get_contents($pipes[1]);
        fclose($pipes[1]);
        expect(proc_close($second))->toBe(0, $secondOutput);

        expect($secondOutput)->toContain('workers already carry every active code group — no reload needed');
        expect(bsvcSystemctlMutations($scratch))->toBe([], 'a converged multi-target host must be mutation-free');
    } finally {
        bsvcCleanup($scratch);
    }
});

it('reports stale workers rather than crashing when nginx is stopped or workers are unreadable', function () {
    // nginx stopped: the runtime state genuinely cannot be inspected.
    $scratch = bsvcScratchDir();

    try {
        $env = bsvcFixture($scratch, ['profile' => 'compliant']);
        unlink($scratch.'/svc/nginx.active');

        [$exit, $output] = bsvcRun(['--check'], $env);

        expect($exit)->toBe(1);
        expect($output)->toContain('MISSING  nginx-workers:rateguru-staging-code — nginx is not running');
    } finally {
        bsvcCleanup($scratch);
    }

    // No workers at all.
    $scratch = bsvcScratchDir();

    try {
        $env = bsvcFixture($scratch, ['profile' => 'compliant', 'nginxWorkers' => []]);

        [$exit, $output] = bsvcRun(['--check'], $env);

        expect($exit)->toBe(1);
        expect($output)->toContain('no www-data nginx worker process found to inspect');
    } finally {
        bsvcCleanup($scratch);
    }
});

// =============================================================================
// Target-scoped mode: --target TARGET_ID
// =============================================================================
//
// The same contract, narrowed to one target. Everything host-wide — the SSH
// deploy restriction, the operations and perimeter families, mail capture, the
// base services themselves — stops being this run's to converge and becomes a
// prerequisite it only inspects. That is what keeps repairing one live target
// from quietly turning into re-bootstrapping the host underneath it.
//
// The first test is the one that matters most: WITHOUT --target nothing about
// this installer changed.

it('leaves host mode exactly as it was: no --target, no target vocabulary anywhere in the report', function () {
    $scratch = bsvcScratchDir();

    try {
        $env = bsvcFixture($scratch, ['profile' => 'compliant']);

        [$exit, $output] = bsvcRun(['--check'], $env);

        expect($exit)->toBe(0, "host mode must still verify the compliant fixture clean:\n{$output}");

        expect($output)->toContain('Bootstrap services installer (check):');

        // Every host-wide item is still this run's own.
        expect($output)->toContain('SSH deploy restriction');
        expect($output)->toContain('config-test:sshd');
        expect($output)->toContain('mail-capture:verify-mail-capture');
        expect($output)->toContain('mail-signing:plan');
        expect($output)->toContain('mail-signing:install-mail-signing');
        expect($output)->toContain('mail-gateway:plan');
        expect($output)->toContain('mail-gateway:install-mail-gateway');

        // In that order: capture, the signer, then the gateway.
        expect(strpos($output, 'mail-capture:verify-mail-capture'))->toBeLessThan(strpos($output, 'mail-signing:plan'));
        expect(strpos($output, 'mail-signing:install-mail-signing'))->toBeLessThan(strpos($output, 'mail-gateway:plan'));

        // The two things that only exist in target mode must not leak into it.
        expect($output)->not->toContain('HOST-REQ');
        expect($output)->not->toContain('Scope: target');
    } finally {
        bsvcCleanup($scratch);
    }
});

it('narrows to one target and leaves every host-wide family out of scope', function () {
    $scratch = bsvcScratchDir();

    try {
        $env = bsvcFixture($scratch, ['profile' => 'compliant']);

        [$exit, $output] = bsvcRun(['--check', '--target', 'staging-main'], $env);

        expect($exit)->toBe(0, "target mode must verify the compliant fixture clean:\n{$output}");

        expect($output)->toContain('Scope: target staging-main only');
        expect($output)->toContain('TARGET SERVICES CONTRACT (staging-main): SATISFIED');

        // Host-wide: never this run's to own.
        expect($output)->not->toContain('SSH deploy restriction');
        expect($output)->not->toContain('config-test:sshd');
        expect($output)->not->toContain('mail-capture:verify-mail-capture');
        expect($output)->not->toContain('mail-signing');
        expect($output)->not->toContain('mail-gateway');

        // The operations and perimeter families are not reported at all —
        // see the health-circularity test below for why verifying them from
        // inside a target repair is not merely out of scope but unsound.
        expect($output)->not->toContain('operations:install-target-operations');
        expect($output)->not->toContain('perimeter:install-target-perimeter');

        // The layout prerequisite IS asked, and at the same scope.
        expect($output)->toContain('prerequisite:install-bootstrap-host-layout');
        expect($output)->toContain('--verify --target staging-main');

        // Base services become prerequisites rather than things to enable.
        expect($output)->toContain('host-owned, never enabled or started by a target-scoped run');

        // The target's own service configuration is reported exactly as before.
        expect($output)->toContain('rateguru-staging-queue');
        expect($output)->toContain('public-storage-acl:staging-main');
    } finally {
        bsvcCleanup($scratch);
    }
});

it('gates a target apply on that target layout only, not on the whole host layout', function () {
    $scratch = bsvcScratchDir();

    try {
        $env = bsvcFixture($scratch, ['profile' => 'compliant']);

        [$exit, $output] = bsvcRun(['--apply', '--target', 'staging-main'], $env);

        expect($exit)->toBe(0, $output);

        $children = bsvcLog($scratch, 'children.log');

        // The layout gate is asked at the SAME scope. Demanding the whole host
        // layout would make repairing one target fail because a different
        // active target had drifted.
        expect($children)->toContain('hostlayout-installer --verify --target staging-main');

        // The host-wide families are only ever verified, never applied.
        foreach (['operations-installer', 'perimeter-installer', 'mail-capture-installer'] as $child) {
            expect($children)->not->toContain($child.' --apply');
        }

        // The host-global mail signer and gateway are not even asked: no
        // target owns either.
        expect($children)->not->toContain('mail-signing-installer');
        expect($children)->not->toContain('mail-gateway-installer');

        // The per-target ACL owner is still delegated to, at target scope.
        expect($children)->toContain('public-storage-installer');
        expect($children)->toContain('--target staging-main');
    } finally {
        bsvcCleanup($scratch);
    }
});

it('refuses a host apply before its first mutation when the mail gateway could never be converged', function () {
    $scratch = bsvcScratchDir();

    try {
        $env = bsvcFixture($scratch, ['profile' => 'compliant']);
        touch($scratch.'/toggles/mail-gateway-installer-check-fail');

        // --check names it as a conflict no apply resolves.
        [, $check] = bsvcRun(['--check'], $env);
        expect($check)->toContain('CONFLICT mail-gateway:plan');

        file_put_contents($scratch.'/log/children.log', '');
        [$exit, $output] = bsvcRun(['--apply'], $env);

        expect($exit)->not->toBe(0);
        expect($output)->toContain('install-mail-gateway --check refuses');

        // Asked before anything else was converged: no child applied anything.
        $children = bsvcLog($scratch, 'children.log');
        expect($children)->toContain('mail-gateway-installer --check');
        expect($children)->not->toContain('--apply');
    } finally {
        bsvcCleanup($scratch);
    }
});

it('refuses a host apply before its first mutation when the mail signer could never be converged', function () {
    $scratch = bsvcScratchDir();

    try {
        $env = bsvcFixture($scratch, ['profile' => 'compliant']);
        touch($scratch.'/toggles/mail-signing-installer-check-fail');

        // --check names it as a conflict no apply resolves.
        [, $check] = bsvcRun(['--check'], $env);
        expect($check)->toContain('CONFLICT mail-signing:plan');

        file_put_contents($scratch.'/log/children.log', '');
        [$exit, $output] = bsvcRun(['--apply'], $env);

        expect($exit)->not->toBe(0);
        expect($output)->toContain('install-mail-signing --check refuses');

        // Asked before anything else was converged: no child applied anything,
        // and the gateway was never reached.
        $children = bsvcLog($scratch, 'children.log');
        expect($children)->toContain('mail-signing-installer --check');
        expect($children)->not->toContain('--apply');
        expect($children)->not->toContain('mail-gateway-installer --check');
    } finally {
        bsvcCleanup($scratch);
    }
});

it('never converges the gateway when the signer\'s apply fails', function () {
    $scratch = bsvcScratchDir();

    try {
        $env = bsvcFixture($scratch, ['profile' => 'clean']);
        touch($scratch.'/toggles/mail-signing-installer-apply-fail');

        [$exit, $output] = bsvcRun(['--apply'], $env);

        expect($exit)->not->toBe(0);
        expect($output)->toContain('install-mail-signing --apply failed — aborting before any later component');

        $children = bsvcLog($scratch, 'children.log');
        expect($children)->toContain('mail-signing-installer --apply');
        expect($children)->not->toContain('mail-gateway-installer --apply');
        expect($children)->not->toContain('mail-gateway-installer --verify');
    } finally {
        bsvcCleanup($scratch);
    }
});

it('skips the signer when its own verify already passes, and never runs its mutating acceptance', function () {
    $scratch = bsvcScratchDir();

    try {
        $env = bsvcFixture($scratch, ['profile' => 'compliant']);

        foreach (['--check', '--verify', '--apply'] as $mode) {
            bsvcRun([$mode], $env);
        }

        $output = bsvcRun(['--apply'], $env)[1];
        expect($output)->toContain('child:mail-signing already compliant (install-mail-signing --verify passes) — skipped, no service restarted');

        $calls = array_filter(
            preg_split('/\R/', bsvcLog($scratch, 'children.log')),
            static fn (string $line): bool => str_starts_with($line, 'mail-signing-installer'),
        );

        expect($calls)->not->toBe([], 'the signing child was never reached — the assertion would be vacuous');

        foreach ($calls as $call) {
            expect($call)->toMatch('/^mail-signing-installer --(check|verify)$/');
        }
    } finally {
        bsvcCleanup($scratch);
    }
});

it('never runs the mutating gateway acceptance, in any mode', function () {
    $scratch = bsvcScratchDir();

    try {
        $env = bsvcFixture($scratch, ['profile' => 'clean']);

        foreach (['--check', '--verify', '--apply'] as $mode) {
            bsvcRun([$mode], $env);
        }

        $calls = array_filter(
            preg_split('/\R/', bsvcLog($scratch, 'children.log')),
            static fn (string $line): bool => str_starts_with($line, 'mail-gateway-installer'),
        );

        expect($calls)->not->toBe([], 'the gateway child was never reached — the assertion would be vacuous');

        foreach ($calls as $call) {
            expect($call)->toMatch('/^mail-gateway-installer --(check|verify|apply)$/');
        }
    } finally {
        bsvcCleanup($scratch);
    }
});

it('is not blocked by a host-wide family whose verify depends on the target being healthy', function () {
    $scratch = bsvcScratchDir();

    try {
        $env = bsvcFixture($scratch, ['profile' => 'compliant']);

        // install-target-operations --verify runs the application health check
        // on a DEPLOYED target. A broken vhost or pool is exactly what a target
        // repair fixes, so gating the repair on this verify would mean the site
        // has to be healthy before it can be made healthy.
        @unlink($scratch.'/toggles/operations-installer-compliant');
        @unlink($scratch.'/toggles/perimeter-installer-compliant');
        @unlink($scratch.'/toggles/media-fetch-installer-compliant');

        [$checkExit, $checkOutput] = bsvcRun(['--check', '--target', 'staging-main'], $env);

        expect($checkExit)->toBe(0, "a stale host-wide family must not fail a target-scoped check:\n{$checkOutput}");
        expect($checkOutput)->not->toContain('operations:install-target-operations');
        expect($checkOutput)->not->toContain('perimeter:install-target-perimeter');
        expect($checkOutput)->not->toContain('media-fetch:');

        [$applyExit, $applyOutput] = bsvcRun(['--apply', '--target', 'staging-main'], $env);

        expect($applyExit)->toBe(0, "a stale host-wide family must not refuse a target-scoped apply:\n{$applyOutput}");

        // And it is never converged either — it stays the host bootstrap's.
        expect(bsvcLog($scratch, 'children.log'))->not->toContain('operations-installer --apply');
        expect(bsvcLog($scratch, 'children.log'))->not->toContain('perimeter-installer --apply');
        // yt-dlp's isolation and brotli belong to every target at once: never
        // asked at all.
        expect(bsvcLog($scratch, 'children.log'))->not->toContain('media-fetch-installer');
        expect(bsvcLog($scratch, 'children.log'))->not->toContain('nginx-brotli-installer');

        // Host mode still owns and converges both.
        foreach (glob($scratch.'/log/*') ?: [] as $log) {
            file_put_contents($log, '');
        }

        [$hostExit, $hostOutput] = bsvcRun(['--apply'], $env);

        expect($hostExit)->toBe(0, $hostOutput);
        expect(bsvcLog($scratch, 'children.log'))->toContain('operations-installer --apply');
        expect(bsvcLog($scratch, 'children.log'))->toContain('perimeter-installer --apply');
        expect(bsvcLog($scratch, 'children.log'))->toContain('media-fetch-installer --apply');
    } finally {
        bsvcCleanup($scratch);
    }
});

it('converges brotli after the Nginx sites, carries the state it names into the report, and never in a target-scoped run', function () {
    $scratch = bsvcScratchDir();

    try {
        $env = bsvcFixture($scratch, ['profile' => 'compliant']);

        [$verifyExit, $verifyOutput] = bsvcRun(['--verify'], $env);
        expect($verifyExit)->toBe(0, $verifyOutput)
            ->and($verifyOutput)->toContain('PASS     nginx-brotli:install-nginx-brotli — child verify passed — brotli enabled — stub');

        @unlink($scratch.'/toggles/nginx-brotli-installer-compliant');

        [$checkExit, $checkOutput] = bsvcRun(['--check'], $env);
        expect($checkExit)->not->toBe(0)
            ->and($checkOutput)->toContain('MISSING  nginx-brotli:install-nginx-brotli — child verify does not pass yet — brotli not as this bundle leaves it — --apply makes it enabled');

        foreach (glob($scratch.'/log/*') ?: [] as $log) {
            file_put_contents($log, '');
        }

        [$targetExit, $targetOutput] = bsvcRun(['--apply', '--target', 'staging-main'], $env);
        expect($targetExit)->toBe(0, $targetOutput)
            ->and(bsvcLog($scratch, 'children.log'))->not->toContain('nginx-brotli-installer');

        [$applyExit, $applyOutput] = bsvcRun(['--apply'], $env);
        expect($applyExit)->toBe(0, $applyOutput);

        // Its --apply after nginx -t has passed with the sites, never before;
        // its --disable-unfit before.
        $children = bsvcLog($scratch, 'children.log');
        $sites = strpos($applyOutput, 'Nginx sites already byte-identical');
        expect($children)->toContain('nginx-brotli-installer --check')
            ->toContain('nginx-brotli-installer --apply')
            ->and($sites)->not->toBeFalse()
            ->and(strpos($applyOutput, 'child:install-nginx-brotli --disable-unfit'))->toBeLessThan($sites)
            ->and(strpos($applyOutput, 'child:install-nginx-brotli --apply'))->toBeGreaterThan($sites);
    } finally {
        bsvcCleanup($scratch);
    }
});

it('converges each active target’s file hosts after its site, takes a waiting one as it is, and stops at one that fails', function (string $host) {
    $scratch = bsvcScratchDir();

    try {
        $env = bsvcFixture($scratch, ['profile' => 'compliant']);

        [$verifyExit, $verifyOutput] = bsvcRun(['--verify'], $env);
        expect($verifyExit)->toBe(0, $verifyOutput)
            ->and($verifyOutput)->toContain("PASS     {$host}-host:staging-main — child verify passed — enabled — stub");

        touch($scratch."/toggles/file-host-installer-{$host}-waiting");
        [$verifyExit, $verifyOutput] = bsvcRun(['--verify'], $env);
        expect($verifyExit)->toBe(0, $verifyOutput)
            ->and($verifyOutput)->toContain("WARN     {$host}-host:staging-main — waiting — stub");
        unlink($scratch."/toggles/file-host-installer-{$host}-waiting");

        // Asked for in a target-scoped run too: it is the target's own.
        unlink($scratch."/toggles/file-host-installer-{$host}-compliant");
        [$targetExit, $targetOutput] = bsvcRun(['--apply', '--target', 'staging-main'], $env);
        $children = bsvcLog($scratch, 'children.log');
        expect($targetExit)->toBe(0, $targetOutput)
            ->and($children)->toContain("file-host-installer --apply --host {$host} --target staging-main")
            ->and(substr_count($children, 'file-host-installer --apply'))->toBe(1)
            ->and($children)->toContain("file-host-installer --disable-unfit --host {$host} --target staging-main");

        // One whose certificate is gone comes out before the sites are tested, not after they have failed it; the rest
        // converges once they have passed.
        $sites = strpos($targetOutput, 'Nginx sites already byte-identical');
        $unfit = strpos($targetOutput, "child:install-file-host --disable-unfit --host {$host}");
        $converged = strpos($targetOutput, "child:install-file-host --apply --host {$host}");
        expect($sites)->not->toBeFalse()
            ->and($unfit)->not->toBeFalse()->toBeLessThan($sites)
            ->and($converged)->not->toBeFalse()->toBeGreaterThan($sites);

        @unlink($scratch."/toggles/file-host-installer-{$host}-compliant");
        [$checkExit, $checkOutput] = bsvcRun(['--check'], $env);
        expect($checkExit)->not->toBe(0)
            ->and($checkOutput)->toContain("MISSING  {$host}-host:staging-main — child verify does not pass yet — not as --apply leaves it");

        touch($scratch."/toggles/file-host-installer-{$host}-apply-fail");
        [$applyExit, $applyOutput] = bsvcRun(['--apply'], $env);
        expect($applyExit)->toBe(1)
            ->and($applyOutput)->toContain("install-file-host --apply --host {$host} --target staging-main failed");
    } finally {
        bsvcCleanup($scratch);
    }
})->with(['media', 'static']);

it('takes out a brotli the installed nginx refuses before the sites\' nginx -t, so the host run can converge', function () {
    $scratch = bsvcScratchDir();

    try {
        $env = bsvcFixture($scratch, ['profile' => 'compliant']);

        // Modules built for another nginx than the one installed now: nginx -t
        // fails until brotli is taken out.
        touch($scratch.'/toggles/nginx-unfit-module');

        [$applyExit, $applyOutput] = bsvcRun(['--apply'], $env);

        expect($applyExit)->toBe(0, $applyOutput)
            ->and(file_exists($scratch.'/toggles/nginx-unfit-module'))->toBeFalse()
            ->and(bsvcLog($scratch, 'children.log'))->toContain('nginx-brotli-installer --disable-unfit')
            ->and(bsvcLog($scratch, 'nginx.log'))->toContain('nginx -t');

        // A target-scoped run never asks — and so it cannot get past an nginx
        // the host run has not converged.
        touch($scratch.'/toggles/nginx-unfit-module');
        foreach (glob($scratch.'/log/*') ?: [] as $log) {
            file_put_contents($log, '');
        }

        [$targetExit] = bsvcRun(['--apply', '--target', 'staging-main'], $env);

        expect($targetExit)->not->toBe(0)
            ->and(bsvcLog($scratch, 'children.log'))->not->toContain('nginx-brotli-installer')
            ->and(file_exists($scratch.'/toggles/nginx-unfit-module'))->toBeTrue();
    } finally {
        bsvcCleanup($scratch);
    }
});

it('stops before the Nginx sites are touched when brotli cannot be taken out', function () {
    $scratch = bsvcScratchDir();

    try {
        $env = bsvcFixture($scratch, ['profile' => 'compliant']);
        touch($scratch.'/toggles/nginx-brotli-installer-disable-unfit-fail');

        [$applyExit, $applyOutput] = bsvcRun(['--apply'], $env);

        expect($applyExit)->not->toBe(0)
            ->and($applyOutput)->toContain('install-nginx-brotli --disable-unfit failed — aborting before the Nginx sites are touched')
            ->and(bsvcLog($scratch, 'nginx.log'))->not->toContain('nginx -t');
    } finally {
        bsvcCleanup($scratch);
    }
});

it('stops before the first change when the brotli installer refuses its plan', function () {
    $scratch = bsvcScratchDir();

    try {
        $env = bsvcFixture($scratch, ['profile' => 'compliant']);
        @unlink($scratch.'/toggles/nginx-brotli-installer-compliant');
        touch($scratch.'/toggles/nginx-brotli-installer-check-fail');

        // --check says so as a conflict, not as something --apply would do.
        [$checkExit, $checkOutput] = bsvcRun(['--check'], $env);
        expect($checkExit)->not->toBe(0)
            ->and($checkOutput)->toContain('CONFLICT nginx-brotli:install-nginx-brotli — install-nginx-brotli --check refuses its plan')
            ->and($checkOutput)->not->toContain('MISSING  nginx-brotli:install-nginx-brotli');

        [$applyExit, $applyOutput] = bsvcRun(['--apply'], $env);
        expect($applyExit)->not->toBe(0)
            ->and($applyOutput)->toContain('install-nginx-brotli --check refuses (run it for the reason) — nothing was changed')
            ->and(bsvcLog($scratch, 'children.log'))->not->toContain('-installer --apply');
    } finally {
        bsvcCleanup($scratch);
    }
});

it('stops before the first change when yt-dlp\'s isolation could never be converged, and says so in --check', function () {
    $scratch = bsvcScratchDir();

    try {
        $env = bsvcFixture($scratch, ['profile' => 'compliant']);
        @unlink($scratch.'/toggles/media-fetch-installer-compliant');
        touch($scratch.'/toggles/media-fetch-installer-check-fail');

        [$checkExit, $checkOutput] = bsvcRun(['--check'], $env);
        expect($checkExit)->not->toBe(0)
            ->and($checkOutput)->toContain('media-fetch:plan')->toContain('install-media-fetch-isolation --check refuses');

        [$applyExit, $applyOutput] = bsvcRun(['--apply'], $env);
        expect($applyExit)->not->toBe(0)
            ->and($applyOutput)->toContain('install-media-fetch-isolation --check refuses (run it for the reason) — nothing was changed')
            ->and(bsvcLog($scratch, 'children.log'))->not->toContain('-installer --apply');
    } finally {
        bsvcCleanup($scratch);
    }
});

it('refuses a target-scoped apply when this target own layout is not converged', function () {
    $scratch = bsvcScratchDir();

    try {
        $env = bsvcFixture($scratch, ['profile' => 'compliant']);

        // The one prerequisite a target-scoped run really does depend on, and
        // it is asked at the same scope: demanding the WHOLE host layout would
        // make repairing one target fail because a different one had drifted.
        @unlink($scratch.'/toggles/hostlayout-installer-compliant');

        $before = bsvcTreeSnapshot($scratch.'/fs');

        [$applyExit, $applyOutput] = bsvcRun(['--apply', '--target', 'staging-main'], $env);

        expect($applyExit)->not->toBe(0, $applyOutput);
        expect($applyOutput)->toContain('install-bootstrap-host-layout --verify --target staging-main failed');
        expect($applyOutput)->toContain('no service/config mutation was performed');

        expect(bsvcSystemctlMutations($scratch))->toBe([]);
        expect(bsvcTreeSnapshot($scratch.'/fs'))->toBe($before);
    } finally {
        bsvcCleanup($scratch);
    }
});

it('never enables a base service, rewrites SSH or converges mail capture in target mode', function () {
    $scratch = bsvcScratchDir();

    try {
        $env = bsvcFixture($scratch, ['profile' => 'compliant']);

        [$exit, $output] = bsvcRun(['--apply', '--target', 'staging-main'], $env);

        expect($exit)->toBe(0, $output);

        $installed = bsvcLog($scratch, 'install.log');

        // The one file governing every deploy account on the machine.
        expect($installed)->not->toContain('70-rateguru-deploy.conf');

        // sshd is never even asked to validate, let alone reloaded.
        expect(bsvcLog($scratch, 'sshd.log'))->toBe('');

        foreach (bsvcSystemctlMutations($scratch) as $mutation) {
            foreach (['postgresql', 'redis', 'mailpit', 'mailtrap', 'ssh'] as $hostUnit) {
                expect($mutation)->not->toContain($hostUnit);
            }
        }
    } finally {
        bsvcCleanup($scratch);
    }
});

it('refuses an unknown target and a planned target before any work', function () {
    $scratch = bsvcScratchDir();

    try {
        $env = bsvcFixture($scratch, ['profile' => 'compliant']);

        [$unknownExit, $unknownOutput] = bsvcRun(['--check', '--target', 'not-a-target'], $env);

        expect($unknownExit)->not->toBe(0);
        expect($unknownOutput)->toContain('unknown target: not-a-target');

        [$plannedExit, $plannedOutput] = bsvcRun(['--check', '--target', 'tits-guru'], $env);

        expect($plannedExit)->not->toBe(0);
        expect($plannedOutput)->toContain('tits-guru is lifecycle=planned');

        expect(bsvcSystemctlMutations($scratch))->toBe([]);
        expect(bsvcLog($scratch, 'install.log'))->toBe('');
    } finally {
        bsvcCleanup($scratch);
    }
});

it('mutates only the named target on a real two-active-target host', function () {
    $scratch = bsvcScratchDir();

    try {
        [$script] = bsvcMultiTargetRepo($scratch);

        $env = bsvcFixture($scratch, ['profile' => 'compliant']);
        // The scratch checkout's own registry, not the fixture default.
        unset($env['RATEGURU_BOOTSTRAPSVC_SOURCE_REGISTRY']);
        bsvcAddSecondTargetHostState($scratch);

        // Drift scoped to the SELECTED target, so the run has something real
        // to converge. A --check alone would prove only that the report is
        // quiet about the other target; the property that matters is that a
        // mutation stays inside the one that was named.
        $enabled = $scratch.'/fs/etc/nginx/sites-enabled/rateguru-staging';
        @unlink($enabled);

        $secondBefore = bsvcTreeSnapshot($scratch.'/fs/etc/nginx');

        $run = static function (array $arguments) use ($script, $env): string {
            $process = proc_open(
                array_merge(['bash', $script], $arguments),
                [1 => ['pipe', 'w'], 2 => ['redirect', 1]],
                $pipes,
                null,
                $env,
            );

            $output = stream_get_contents($pipes[1]);
            fclose($pipes[1]);
            proc_close($process);

            return $output;
        };

        $output = $run(['--apply', '--target', 'staging-main']);

        // The narrowed run describes and touches one target, even though both
        // are lifecycle=active in this registry.
        expect($output)->toContain('Scope: target staging-main only');
        expect($output)->not->toContain('staging-second');
        expect($output)->not->toContain('rateguru-second');

        expect(is_link($enabled))->toBeTrue("the selected target's site was not re-enabled:\n{$output}");

        // Everything the other target owns is byte-identical, and no mutation
        // tool was ever handed one of its paths.
        $secondAfter = bsvcTreeSnapshot($scratch.'/fs/etc/nginx');

        foreach ($secondBefore as $path => $state) {
            if (str_contains($path, 'second')) {
                expect($secondAfter[$path] ?? null)->toBe($state, "the other target's {$path} changed");
            }
        }

        foreach (['install.log', 'chown.log', 'chmod.log', 'systemctl.log', 'children.log'] as $log) {
            expect(bsvcLog($scratch, $log))->not->toContain('rateguru-second');
            expect(bsvcLog($scratch, $log))->not->toContain('staging-second');
        }
    } finally {
        bsvcCleanup($scratch);
    }
});

it('does not let shared mail-capture material block a healthy target', function () {
    $scratch = bsvcScratchDir();

    try {
        // The shared mail-capture vhosts have no per-target component, and the
        // TLS material they reference belongs to the host bootstrap. A target
        // that is itself perfectly fine must not be unrepairable because of it.
        $env = bsvcFixture($scratch, [
            'profile' => 'compliant',
            'omitExternal' => [
                '/etc/letsencrypt/live/staging-mail-capture/fullchain.pem',
                '/etc/letsencrypt/live/staging-mail-capture/privkey.pem',
            ],
        ]);

        [$targetExit, $targetOutput] = bsvcRun(['--check', '--target', 'staging-main'], $env);

        expect($targetExit)->toBe(0, "a missing mail certificate must not fail a target-scoped check:\n{$targetOutput}");
        expect($targetOutput)->not->toContain('staging-mail-capture');

        [$applyExit, $applyOutput] = bsvcRun(['--apply', '--target', 'staging-main'], $env);

        expect($applyExit)->toBe(0, "a missing mail certificate must not refuse a target-scoped apply:\n{$applyOutput}");

        // Host mode still demands it, because there it really is this run's
        // prerequisite.
        [$hostExit, $hostOutput] = bsvcRun(['--check'], $env);

        expect($hostExit)->toBe(1);
        expect($hostOutput)->toContain('staging-mail-capture');
    } finally {
        bsvcCleanup($scratch);
    }
});

it('reads a parser failure as this target own drift when its configuration is damaged', function () {
    $scratch = bsvcScratchDir();

    try {
        $env = bsvcFixture($scratch, ['profile' => 'compliant']);

        // Somebody damaged this target's vhost, so nginx -t fails BECAUSE of
        // it. Replacing that file with the committed one is the repair —
        // refusing here would decline the case this whole mode exists for.
        file_put_contents(
            $scratch.'/fs/etc/nginx/sites-available/rateguru-staging',
            "this is not valid nginx configuration\n",
        );
        touch($scratch.'/toggles/nginx-t-fail');

        [$exit, $output] = bsvcRun(['--check', '--target', 'staging-main'], $env);

        expect($exit)->toBe(1, $output);
        expect($output)->toContain('DRIFT    config-test:nginx');
        expect($output)->toContain("this target's own configuration is drifted");
        expect($output)->not->toContain('CONFLICT config-test:nginx');
    } finally {
        bsvcCleanup($scratch);
    }
});

it('keeps a parser failure a conflict when this target configuration is already correct', function () {
    $scratch = bsvcScratchDir();

    try {
        $env = bsvcFixture($scratch, ['profile' => 'compliant']);

        // Every file this target owns is byte-identical to what is committed,
        // so the parser is failing somewhere else on the host. Converging this
        // target would change nothing and fix nothing.
        touch($scratch.'/toggles/nginx-t-fail');

        [$targetExit, $targetOutput] = bsvcRun(['--check', '--target', 'staging-main'], $env);

        expect($targetExit)->toBe(1, $targetOutput);
        expect($targetOutput)->toContain('CONFLICT config-test:nginx');
        expect($targetOutput)->not->toContain('DRIFT    config-test:nginx');

        // Host mode is unchanged.
        [$hostExit, $hostOutput] = bsvcRun(['--check'], $env);

        expect($hostExit)->toBe(1);
        expect($hostOutput)->toContain('CONFLICT config-test:nginx');
    } finally {
        bsvcCleanup($scratch);
    }
});

it('reports an unconverged target layout as repairable drift, not as a conflict', function () {
    $scratch = bsvcScratchDir();

    try {
        $env = bsvcFixture($scratch, ['profile' => 'compliant']);

        // This target's layout being unconverged is a repairable condition
        // with a named owner. Calling it a conflict makes an orchestrator
        // refuse the case it exists for.
        @unlink($scratch.'/toggles/hostlayout-installer-compliant');

        [$exit, $output] = bsvcRun(['--check', '--target', 'staging-main'], $env);

        expect($exit)->toBe(1, $output);
        expect($output)->toContain('DRIFT    prerequisite:install-bootstrap-host-layout');
        expect($output)->toContain('hostlayout-installer --apply --target staging-main');
        expect($output)->not->toContain('CONFLICT prerequisite:install-bootstrap-host-layout');

        // Host mode keeps the hard gate it always had.
        [$hostExit, $hostOutput] = bsvcRun(['--check'], $env);

        expect($hostExit)->toBe(1);
        expect($hostOutput)->toContain('CONFLICT slice-5.3:install-bootstrap-host-layout');
    } finally {
        bsvcCleanup($scratch);
    }
});

it('refuses a target apply when a base service is active but not enabled, and never enables it', function () {
    $scratch = bsvcScratchDir();

    try {
        $env = bsvcFixture($scratch, ['profile' => 'compliant']);

        // The gap that made the boundary declarative rather than real: the
        // prerequisite checked only is-active, so an active-but-disabled unit
        // reported PASS and the convergence below quietly enabled it.
        unlink($scratch.'/svc/php8.5-fpm.enabled');

        [$checkExit, $checkOutput] = bsvcRun(['--check', '--target', 'staging-main'], $env);

        expect($checkExit)->toBe(1, $checkOutput);
        expect($checkOutput)->toContain('HOST-REQ service:php8.5-fpm');
        expect($checkOutput)->toContain('active but not enabled');

        $before = bsvcTreeSnapshot($scratch.'/fs');

        foreach (glob($scratch.'/log/*') ?: [] as $log) {
            file_put_contents($log, '');
        }

        [$applyExit, $applyOutput] = bsvcRun(['--apply', '--target', 'staging-main'], $env);

        expect($applyExit)->not->toBe(0, $applyOutput);
        expect($applyOutput)->toContain('base host service(s) are not enabled and active');
        expect($applyOutput)->toContain('No mutation was performed');

        expect(bsvcSystemctlMutations($scratch))->toBe([], 'the refused target apply touched a service');
        expect(file_exists($scratch.'/svc/php8.5-fpm.enabled'))->toBeFalse('the target apply enabled a base host service');
        expect(bsvcTreeSnapshot($scratch.'/fs'))->toBe($before);

        // Host mode still owns it and enables it, unchanged.
        [$hostExit, $hostOutput] = bsvcRun(['--apply'], $env);

        expect($hostExit)->toBe(0, $hostOutput);
        expect(file_exists($scratch.'/svc/php8.5-fpm.enabled'))->toBeTrue();
    } finally {
        bsvcCleanup($scratch);
    }
});

it('refuses a target apply when a base service is stopped, and never starts it', function () {
    $scratch = bsvcScratchDir();

    try {
        $env = bsvcFixture($scratch, ['profile' => 'compliant']);

        unlink($scratch.'/svc/supervisor.active');

        $before = bsvcTreeSnapshot($scratch.'/fs');

        [$applyExit, $applyOutput] = bsvcRun(['--apply', '--target', 'staging-main'], $env);

        expect($applyExit)->not->toBe(0, $applyOutput);
        expect($applyOutput)->toContain('supervisor is not active');
        expect($applyOutput)->toContain('No mutation was performed');

        expect(bsvcSystemctlMutations($scratch))->toBe([]);
        expect(file_exists($scratch.'/svc/supervisor.active'))->toBeFalse('the target apply started a base host service');
        expect(bsvcTreeSnapshot($scratch.'/fs'))->toBe($before);
    } finally {
        bsvcCleanup($scratch);
    }
});

it('repairs a target while the host SSH restriction is damaged, and never touches it', function () {
    $scratch = bsvcScratchDir();

    try {
        $env = bsvcFixture($scratch, ['profile' => 'compliant']);

        $restriction = $scratch.'/fs/etc/ssh/sshd_config.d/70-rateguru-deploy.conf';
        $decoy = $scratch.'/fs/etc/ssh/elsewhere.conf';

        // A host-global SSH problem that has nothing to do with this target:
        // the deploy restriction is a symlink where a regular file belongs.
        file_put_contents($decoy, "Match User deploy-rateguru-staging\n");
        unlink($restriction);
        symlink($decoy, $restriction);

        // ...and drift that IS this target's, so the run has something to do.
        $enabled = $scratch.'/fs/etc/nginx/sites-enabled/rateguru-staging';
        @unlink($enabled);

        [$checkExit, $checkOutput] = bsvcRun(['--check', '--target', 'staging-main'], $env);

        expect($checkExit)->toBe(1, $checkOutput);
        expect($checkOutput)->not->toContain('70-rateguru-deploy.conf');
        expect($checkOutput)->not->toContain('sshd_config.d');

        [$applyExit, $applyOutput] = bsvcRun(['--apply', '--target', 'staging-main'], $env);

        // The point of the whole mode: a target repair does not depend on host
        // configuration it never reads, reports or converges.
        expect($applyExit)->toBe(0, "a damaged host SSH restriction must not block a target repair:\n{$applyOutput}");
        expect(is_link($enabled))->toBeTrue('the target site was not re-enabled');

        // And the damaged file is exactly as it was found.
        expect(is_link($restriction))->toBeTrue('the target apply replaced the host SSH restriction');
        expect(readlink($restriction))->toBe($decoy);
        expect(bsvcLog($scratch, 'install.log'))->not->toContain('70-rateguru-deploy.conf');
        expect(bsvcLog($scratch, 'sshd.log'))->toBe('');

        // Host mode still owns it, and still refuses the same damage.
        [$hostExit, $hostOutput] = bsvcRun(['--apply'], $env);

        expect($hostExit)->not->toBe(0);
        expect($hostOutput)->toContain('70-rateguru-deploy.conf');
    } finally {
        bsvcCleanup($scratch);
    }
});

it('repairs a target on a host with no sshd_config.d at all', function () {
    $scratch = bsvcScratchDir();

    try {
        $env = bsvcFixture($scratch, ['profile' => 'compliant']);

        // The directory the SSH restriction lives in is gone entirely. In host
        // mode that is a hard prerequisite; a target-scoped run installs
        // nothing there and must not care.
        exec('rm -rf '.escapeshellarg($scratch.'/fs/etc/ssh/sshd_config.d'));

        $enabled = $scratch.'/fs/etc/nginx/sites-enabled/rateguru-staging';
        @unlink($enabled);

        [$applyExit, $applyOutput] = bsvcRun(['--apply', '--target', 'staging-main'], $env);

        expect($applyExit)->toBe(0, "a missing sshd_config.d must not block a target repair:\n{$applyOutput}");
        expect(is_link($enabled))->toBeTrue();
        expect(is_dir($scratch.'/fs/etc/ssh/sshd_config.d'))->toBeFalse('the target apply created a host SSH directory');

        // Host mode still requires it.
        [$hostExit, $hostOutput] = bsvcRun(['--apply'], $env);

        expect($hostExit)->not->toBe(0);
        expect($hostOutput)->toContain('sshd_config.d');
    } finally {
        bsvcCleanup($scratch);
    }
});

// =============================================================================
// The deployment-marker authorization
//
// The first real clean-host recovery produced a correctly serving host whose
// deployment marker then failed with "sudo: a password is required": the grant
// that lets the target's deploy user run the marker wrapper only ever arrived
// with a Nightwatch agent installation nobody performs on a new machine. Host
// convergence installs it now — the marker's half, never the agent.
// =============================================================================

it('converges the deployment-marker authorization on a clean host, without installing the agent', function () {
    $scratch = bsvcScratchDir();

    try {
        $env = bsvcFixture($scratch);

        [$exit, $output] = bsvcRun(['--apply'], $env);

        expect($exit)->toBe(0, $output);

        $children = bsvcLog($scratch, 'children.log');

        // Its own verify first — the skip decision — then its apply, and only
        // ever the deployment-marker modes: nothing here installs, starts or
        // requires the Supervisor-managed agent.
        expect($children)
            ->toContain('nightwatch-installer --verify-deployment-marker --target staging-main')
            ->toContain('nightwatch-installer --apply-deployment-marker --target staging-main');

        foreach ([
            'nightwatch-installer --apply --target',
            'nightwatch-installer --verify --target',
            'nightwatch-installer --remove',
        ] as $agentMode) {
            expect(str_contains($children, $agentMode))
                ->toBeFalse("host convergence must never drive the agent itself: {$agentMode}");
        }

        expect($output)->toContain('child:install-nightwatch-agent --apply-deployment-marker --target staging-main');
    } finally {
        bsvcCleanup($scratch);
    }
});

it('leaves an already authorized host alone, and re-installs the grant when it is gone', function () {
    $scratch = bsvcScratchDir();

    try {
        $env = bsvcFixture($scratch);

        // Already compliant: its own --verify-deployment-marker passes, so the
        // apply is skipped and nothing is written twice.
        touch($scratch.'/toggles/nightwatch-installer-compliant');

        [$exit, $output] = bsvcRun(['--apply'], $env);

        expect($exit)->toBe(0, $output);
        expect($output)->toContain('child:install-nightwatch-agent --verify-deployment-marker --target staging-main already compliant — skipped');
        expect(str_contains(bsvcLog($scratch, 'children.log'), 'nightwatch-installer --apply-deployment-marker'))
            ->toBeFalse('a compliant host must not be written to again');

        // And when it is not compliant, the same convergence puts it back with
        // no operator intervention.
        unlink($scratch.'/toggles/nightwatch-installer-compliant');

        [$exit, $output] = bsvcRun(['--apply'], $env);

        expect($exit)->toBe(0, $output);
        expect(bsvcLog($scratch, 'children.log'))->toContain('nightwatch-installer --apply-deployment-marker --target staging-main');
    } finally {
        bsvcCleanup($scratch);
    }
});

it('reports the deployment-marker authorization in check and verify, and fails when it is missing', function (string $mode) {
    $scratch = bsvcScratchDir();

    try {
        // A fully converged host with ONE thing missing: the deployment-marker
        // authorization. Exactly the state the recovered machine was in, and
        // exactly what Prepare Host --verify must refuse to pass.
        $env = bsvcFixture($scratch, ['profile' => 'compliant']);

        unlink($scratch.'/toggles/nightwatch-installer-compliant');

        [$exit, $output] = bsvcRun([$mode], $env);

        expect($output)->toContain('deployment-marker:staging-main');
        expect($output)->toContain('the deployment-marker sudo wrapper and the sudoers grant its deploy user invokes it through');

        // A read-only mode: it asked the installer to verify, and never to
        // apply anything.
        expect(bsvcLog($scratch, 'children.log'))
            ->toContain('nightwatch-installer --verify-deployment-marker --target staging-main');
        expect(str_contains(bsvcLog($scratch, 'children.log'), '--apply'))
            ->toBeFalse("{$mode} must change nothing");

        if ($mode === '--verify') {
            expect($exit)->not->toBe(0, 'a host whose deploy channel cannot record a marker is not verified');
        }

        // With the authorization in place, the same mode is satisfied by it.
        touch($scratch.'/toggles/nightwatch-installer-compliant');

        [$exit, $output] = bsvcRun([$mode], $env);

        expect($exit)->toBe(0, $output);
        expect($output)->toContain('deployment-marker:staging-main');
    } finally {
        bsvcCleanup($scratch);
    }
})->with(['--check', '--verify']);

// =============================================================================
// --provisioning: the argv-only authorization for a PLANNED production target.
//
// The end-to-end proof that it configures one lives in ProvisionTargetTest,
// which drives this installer through the orchestrator that owns the
// operation. What is proved here is the boundary and the renderer.
// =============================================================================

it('documents the provisioning authorization in its usage', function () {
    $scratch = bsvcScratchDir();

    try {
        [$exit, $output] = bsvcRun(['--help'], bsvcFixture($scratch));

        expect($exit)->toBe(0);
        expect($output)
            ->toContain('install-bootstrap-services --apply  --target TARGET_ID --provisioning')
            ->toContain('The target stays planned, the registry is never')
            ->toContain('written, the queue worker is never started, and no public');
    } finally {
        bsvcCleanup($scratch);
    }
})->group('bsvc-provisioning');

it('refuses --provisioning without a target, before the registry is even read', function (string $mode) {
    $scratch = bsvcScratchDir();

    try {
        [$exit, $output] = bsvcRun([$mode, '--provisioning'], bsvcFixture($scratch));

        expect($exit)->toBe(1);
        expect($output)
            ->toContain('--provisioning requires --target')
            ->toContain('never for the host');

        expect(bsvcSystemctlMutations($scratch))->toBe([]);
        expect(bsvcLog($scratch, 'install.log'))->toBe('');
    } finally {
        bsvcCleanup($scratch);
    }
})->with(['--check', '--apply', '--verify'])->group('bsvc-provisioning');

it('refuses to configure a target that is not a planned production one', function (
    string $target,
    array $registryOverrides,
    string $expected,
) {
    $scratch = bsvcScratchDir();

    try {
        $options = [];

        if ($registryOverrides !== []) {
            $registry = preActivationRegistry();

            foreach ($registryOverrides as $key => $value) {
                $registry['targets'][$target][$key] = $value;
            }

            file_put_contents($scratch.'/fs/provisioning-registry.json', json_encode($registry, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES)."\n");
            $options['registryPath'] = $scratch.'/fs/provisioning-registry.json';
        }

        $env = bsvcFixture($scratch);

        if (isset($options['registryPath'])) {
            $env['RATEGURU_BOOTSTRAPSVC_SOURCE_REGISTRY'] = $options['registryPath'];
        }

        [$exit, $output] = bsvcRun(['--apply', '--target', $target, '--provisioning'], $env);

        expect($exit)->toBe(1, $output);
        expect($output)->toContain($expected);

        expect(bsvcSystemctlMutations($scratch))->toBe([], 'a refused authorization must touch no service');
        expect(bsvcLog($scratch, 'install.log'))->toBe('', 'a refused authorization must install nothing');
    } finally {
        bsvcCleanup($scratch);
    }
})->with([
    'an active target' => [
        'staging-main', [],
        '--provisioning refuses target staging-main: it is lifecycle=active',
    ],
    'a disabled target' => [
        'tits-guru', ['lifecycle' => 'disabled'],
        '--provisioning refuses target tits-guru: it is lifecycle=disabled',
    ],
    'a planned staging target' => [
        'tits-guru', ['environment_class' => 'staging'],
        '--provisioning refuses target tits-guru: it is environment_class=staging',
    ],
])->group('bsvc-provisioning');

it('keeps ordinary --target behaviour unchanged: a planned target is still refused without the flag', function () {
    $scratch = bsvcScratchDir();

    try {
        [$exit, $output] = bsvcRun(['--apply', '--target', 'tits-guru'], bsvcFixture($scratch));

        expect($exit)->toBe(1);
        expect($output)
            ->toContain('target tits-guru is lifecycle=planned')
            ->toContain('this installer never configures a planned target')
            ->toContain('--target tits-guru --provisioning');

        expect(bsvcSystemctlMutations($scratch))->toBe([]);
    } finally {
        bsvcCleanup($scratch);
    }
})->group('bsvc-provisioning');

it('names the lifecycle a refused target actually has, rather than assuming planned', function () {
    // A disabled target is not an active one, so it travels with the planned
    // ones through this installer — every one of them is equally out of scope.
    // Telling an operator their disabled target is "planned", and pointing
    // them at --provisioning, would send them to a flag that refuses it too.
    $scratch = bsvcScratchDir();

    try {
        $registry = json_decode(File::get(base_path('infrastructure/config/deployment-targets.json')), true, 512, JSON_THROW_ON_ERROR);
        $registry['targets']['tits-guru']['lifecycle'] = 'disabled';

        file_put_contents($scratch.'/fs/disabled-registry.json', json_encode($registry, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES)."\n");

        $env = bsvcFixture($scratch);
        $env['RATEGURU_BOOTSTRAPSVC_SOURCE_REGISTRY'] = $scratch.'/fs/disabled-registry.json';

        [$exit, $output] = bsvcRun(['--apply', '--target', 'tits-guru'], $env);

        expect($exit)->toBe(1);
        expect($output)
            ->toContain('target tits-guru is lifecycle=disabled')
            ->toContain('a reviewed registry change rather than a flag')
            ->not->toContain('tits-guru is lifecycle=planned');

        // And the host report says the same thing about it.
        [, $hostOutput] = bsvcRun(['--check'], $env);

        expect($hostOutput)
            ->toContain('target:tits-guru — lifecycle=disabled — zero service configuration')
            ->not->toContain('target:tits-guru — lifecycle=planned');

        expect(bsvcSystemctlMutations($scratch))->toBe([]);
    } finally {
        bsvcCleanup($scratch);
    }
})->group('bsvc-provisioning');

// =============================================================================
// The generic production renderer
// =============================================================================

/**
 * Runs the real rendering path by sourcing the shipped installer and driving
 * its own functions — no reimplementation, and no host required, because
 * rendering reads the registry and nothing else.
 *
 * @return array<string, string> logical family => rendered bytes
 */
function bsvcRenderTarget(string $scratch, string $registryPath, string $targetId, bool $provisioning = true): array
{
    $harness = $scratch.'/render-harness-'.uniqid('', true).'.sh';

    file_put_contents($harness, implode("\n", [
        'set -Eeuo pipefail',
        // No error suppression: sourcing the installer is silent and returns
        // 0, so anything else is a real failure that must stop the harness
        // here rather than surface as a missing function three lines down.
        'source '.escapeshellarg(bsvcScript()),
        // main() installs this trap; a sourced installer never runs main, so
        // the harness installs it itself and a failure mid-render still takes
        // the render root with it.
        'trap cleanup_render_root EXIT',
        'SOURCE_REGISTRY='.escapeshellarg($registryPath),
        // Provisioning renders the one planned target it is authorized for;
        // host mode renders every active target, the way Prepare Host runs it.
        'TARGET_SCOPE='.escapeshellarg($provisioning ? $targetId : ''),
        'PROVISIONING='.($provisioning ? 'true' : 'false'),
        'MODE=check',
        'load_source_contract',
        'for family in NGINX FPM SUPERVISOR CRON; do',
        '    declare -n rendered="TGT_RENDERED_${family}"',
        '    printf "===%s===\n" "${family}"',
        '    cat "${rendered['.escapeshellarg($targetId).']}"',
        '    unset -n rendered',
        'done',
        '',
    ]));

    $descriptors = [1 => ['pipe', 'w'], 2 => ['redirect', 1]];
    $process = proc_open(['bash', $harness], $descriptors, $pipes, null, [
        'PATH' => getenv('PATH') ?: '/usr/bin:/bin',
        'HOME' => getenv('HOME') ?: '/tmp',
        'RATEGURU_ALLOW_TEST_OVERRIDES' => 'true',
    ]);

    expect($process)->not->toBeFalse();

    $output = stream_get_contents($pipes[1]);
    fclose($pipes[1]);
    $exit = proc_close($process);

    expect($exit)->toBe(0, "rendering failed:\n{$output}");

    $rendered = [];
    $parts = preg_split('/^===([A-Z]+)===$/m', $output, -1, PREG_SPLIT_DELIM_CAPTURE | PREG_SPLIT_NO_EMPTY);

    for ($i = 0; $i + 1 < count($parts); $i += 2) {
        $rendered[$parts[$i]] = $parts[$i + 1];
    }

    expect(array_keys($rendered))->toBe(['NGINX', 'FPM', 'SUPERVISOR', 'CRON']);

    return $rendered;
}

it('renders the activated tits-guru byte for byte as its provisioning did, so its activation rewrites none of its service files', function () {
    // Provisioned while planned, under --provisioning; converged once active,
    // in host mode, the way Prepare tits.guru host runs it. The four files must
    // be identical, or the first Prepare after the activation would rewrite and
    // reload a configured target's services.
    $scratch = bsvcScratchDir();

    try {
        $provisioned = bsvcRenderTarget($scratch, preActivationRegistryPath(), 'tits-guru');
        $activated = bsvcRenderTarget($scratch, base_path('infrastructure/config/deployment-targets.json'), 'tits-guru', provisioning: false);

        expect($activated)->toBe($provisioned);
    } finally {
        bsvcCleanup($scratch);
    }
});

it('renders a production target deterministically, from the registry and nothing else', function () {
    $scratch = bsvcScratchDir();

    try {
        $registry = preActivationRegistryPath();

        $first = bsvcRenderTarget($scratch, $registry, 'tits-guru');
        $second = bsvcRenderTarget($scratch, $registry, 'tits-guru');

        expect($second)->toBe($first, 'the same registry must render the same bytes every time');

        // A run whose only difference is one registry value differs only where
        // that value belongs — which is what makes provisioning a target and
        // later verifying it as an active one produce no drift.
        $altered = json_decode(File::get($registry), true, 512, JSON_THROW_ON_ERROR);
        $altered['targets']['tits-guru']['nginx']['internal_hostname'] = 'other-brand.internal';
        $altered['targets']['tits-guru']['health']['host_header'] = 'other-brand.internal';
        $alteredPath = $scratch.'/fs/altered-registry.json';
        file_put_contents($alteredPath, json_encode($altered, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES)."\n");

        $third = bsvcRenderTarget($scratch, $alteredPath, 'tits-guru');

        expect($third['NGINX'])->toContain('server_name other-brand.internal;');
        expect($third['FPM'])->toBe($first['FPM']);
        expect($third['SUPERVISOR'])->toBe($first['SUPERVISOR']);
        expect($third['CRON'])->toBe($first['CRON']);
    } finally {
        bsvcCleanup($scratch);
    }
})->group('bsvc-provisioning');

it('renders a queue program that is safe for supervisord to load before the first release', function () {
    // The program file lands in supervisord's own configuration directory, so
    // a supervisord restart or a host reboot loads it whether or not anybody
    // activated it. A planned production target can sit in that state for
    // weeks, which is why the safety lives in the configuration rather than in
    // the order somebody ran commands in.
    $scratch = bsvcScratchDir();

    try {
        $rendered = bsvcRenderTarget($scratch, preActivationRegistryPath(), 'tits-guru');
        $supervisor = $rendered['SUPERVISOR'];
        $root = '/home/www/rateguru/production/tits-guru';

        expect($supervisor)
            // supervisord chdirs here BEFORE spawning, so it must be a
            // directory that exists on a target with no release at all.
            ->toContain("directory={$root}\n")
            ->not->toContain("directory={$root}/current\n")
            // current/ is entered by the command, and only once it is real.
            ->toContain("[ ! -d {$root}/current ]")
            ->toContain("cd {$root}/current")
            // exec, so stopwaitsecs and the stop signal reach the worker
            // rather than the guard shell that spawned it.
            ->toContain('&& exec /usr/bin/php8.5 artisan queue:work');

        // The policy that turns those exit codes into the right states: 99 is
        // the only expected exit, so the guard settles into EXITED while the
        // worker's own 0 — returned on every --max-time turnover — is
        // unexpected and brings it back.
        expect($supervisor)
            ->toContain("autostart=true\n")
            ->toContain("autorestart=unexpected\n")
            ->toContain("exitcodes=99\n")
            // Untouched, so a genuinely crash-looping deployed worker still
            // reaches FATAL instead of restarting forever.
            ->toContain("startsecs=3\n")
            ->toContain("startretries=5\n");

        // And the guard outlives startsecs: supervisord treats any exit before
        // it as a failed start and backs off regardless of the exit code, so
        // an immediate exit would be BACKOFF -> FATAL rather than a clean stop.
        preg_match('/sleep (\\d+); exit 99/', $supervisor, $settle);

        expect($settle)->not->toBeEmpty('the guard must settle before it exits');
        expect((int) $settle[1])->toBeGreaterThan(3);
    } finally {
        bsvcCleanup($scratch);
    }
})->group('bsvc-provisioning');

it('renders the target program as a group of the default worker and a media worker that outlasts a transcode', function () {
    $scratch = bsvcScratchDir();

    try {
        $rendered = bsvcRenderTarget($scratch, preActivationRegistryPath(), 'tits-guru');
        $supervisor = $rendered['SUPERVISOR'];
        $registry = json_decode(File::get(base_path('infrastructure/config/deployment-targets.json')), true, 512, JSON_THROW_ON_ERROR);
        $program = $registry['targets']['tits-guru']['supervisor']['program'];
        $queue = $registry['targets']['tits-guru']['supervisor']['queue'];
        $logs = '/home/www/rateguru/production/tits-guru/shared/storage/logs';

        // One group under the registry's program name, so every operation that
        // addresses the program as <program>:* covers both workers.
        expect($supervisor)
            ->toContain("[group:{$program}]\nprograms={$program}-default,{$program}-media\n")
            ->not->toContain("[program:{$program}]");

        $sections = preg_split('/^(?=\[)/m', $supervisor);
        $default = collect($sections)->first(fn (string $section): bool => str_starts_with($section, "[program:{$program}-default]"));
        $media = collect($sections)->first(fn (string $section): bool => str_starts_with($section, "[program:{$program}-media]"));

        expect($default)->toBeString()
            ->toContain("exec /usr/bin/php8.5 artisan queue:work redis --queue={$queue} --sleep=3 --tries=3 --timeout=120 ")
            ->toContain("stopasgroup=true\nkillasgroup=true\nstopwaitsecs=130\n")
            ->toContain("stdout_logfile={$logs}/queue-worker.log\n");

        // The media worker: the redis-media connection (retry_after 960) and
        // its own queue, a timeout inside that window, a lower CPU priority,
        // and the same PRE_DEPLOY guard and restart policy as the default one.
        $retryAfter = (int) config('queue.connections.redis-media.retry_after');
        preg_match('/--timeout=(\d+) /', (string) $media, $timeout);

        expect($media)->toBeString()
            ->toContain("exec /usr/bin/nice -n 10 /usr/bin/php8.5 artisan queue:work redis-media --queue={$queue}-media ")
            ->toContain('--max-time=3600 --max-jobs=50 --memory=512')
            ->toContain('[ ! -d /home/www/rateguru/production/tits-guru/current ]')
            // On a release without the connection it waits, RUNNING, for one.
            ->toContain('while ! grep -qs redis-media /home/www/rateguru/production/tits-guru/current/config/queue.php; do sleep 60; done; cd /home/www/rateguru/production/tits-guru/current && exec ')
            // A stop reaches PHP alone, so ffmpeg is never told to quit
            // halfway and the file never reads as refused; after a minute
            // both are killed and the job runs again.
            ->toContain("stopasgroup=false\nkillasgroup=true\nstopwaitsecs=60\n")
            ->toContain("autorestart=unexpected\nexitcodes=99\n")
            ->toContain("user={$registry['targets']['tits-guru']['runtime_user']}\n")
            ->toContain("stdout_logfile={$logs}/media-worker.log\n")
            ->and((int) $timeout[1])->toBeLessThanOrEqual($retryAfter - 10)
            ->and((int) $timeout[1])->toBeGreaterThanOrEqual((new ProcessVideoAssetJob(1))->timeout);
    } finally {
        bsvcCleanup($scratch);
    }
})->group('bsvc-provisioning');

it('renders a pool that takes the largest video upload, and keeps the internal vhost at its own limit', function () {
    $scratch = bsvcScratchDir();

    try {
        $rendered = bsvcRenderTarget($scratch, preActivationRegistryPath(), 'tits-guru');

        // Only the public vhost's upload endpoint takes the larger body; the
        // internal one serves health checks.
        expect($rendered['NGINX'])->toContain("    client_max_body_size 64m;\n");
        expect($rendered['FPM'])
            ->toContain("php_admin_value[upload_max_filesize] = 128M\n")
            ->toContain('php_admin_value[post_max_size] = 128M');
        expect(128 * 1024)->toBeGreaterThan((int) config('uploads.videos.max_upload_kilobytes'));
    } finally {
        bsvcCleanup($scratch);
    }
})->group('bsvc-provisioning');

it('renders a pool that keeps workers waiting for a visitor, so a page finds its connection to PostgreSQL open', function () {
    $scratch = bsvcScratchDir();

    try {
        $pool = bsvcRenderTarget($scratch, preActivationRegistryPath(), 'tits-guru')['FPM'];
        $setting = fn (string $name): int => preg_match('/^pm\.'.$name.' = (\d+)$/m', $pool, $match) === 1 ? (int) $match[1] : 0;

        expect($pool)->toContain("pm = dynamic\n")
            ->not->toContain('process_idle_timeout')
            ->and($setting('min_spare_servers'))->toBeGreaterThanOrEqual(1)
            // As PHP-FPM requires: it starts within what it keeps waiting, and keeps no more than it may run.
            ->and($setting('start_servers'))->toBeGreaterThanOrEqual($setting('min_spare_servers'))
            ->toBeLessThanOrEqual($setting('max_spare_servers'))
            ->and($setting('max_spare_servers'))->toBeLessThanOrEqual($setting('max_children'));
    } finally {
        bsvcCleanup($scratch);
    }
})->group('bsvc-provisioning');

it('refuses a committed Supervisor config that lacks the media worker, before any mutation', function () {
    $scratch = bsvcScratchDir();

    try {
        $env = bsvcFixture($scratch);
        $repo = $scratch.'/repo';
        @mkdir($repo, 0o755, true);
        exec('cp -R '.escapeshellarg(base_path('infrastructure')).' '.escapeshellarg($repo.'/infrastructure').' 2>&1', $out, $code);
        expect($code)->toBe(0, implode("\n", $out));

        // The single program it used to be: no group, no media worker.
        $conf = $repo.'/infrastructure/config/supervisor/rateguru-staging-queue.conf';
        $sections = preg_split('/^(?=\[)/m', File::get($conf));
        $default = collect($sections)->first(fn (string $section): bool => str_starts_with($section, '[program:rateguru-staging-queue-default]'));
        expect($default)->toBeString();
        File::put($conf, str_replace('[program:rateguru-staging-queue-default]', '[program:rateguru-staging-queue]', $default));

        $before = bsvcTreeSnapshot($scratch.'/fs');
        [$exit, $output] = bsvcRun(['--apply'], $env, $repo.'/infrastructure/scripts/install-bootstrap-services');

        expect($exit)->toBe(1, $output)
            ->and($output)->toContain('does not declare the group [group:rateguru-staging-queue] of rateguru-staging-queue-default and rateguru-staging-queue-media')
            ->and(bsvcTreeSnapshot($scratch.'/fs'))->toBe($before);
    } finally {
        bsvcCleanup($scratch);
    }
});

it('never renders a public hostname, a TLS listener or a certificate path', function () {
    $scratch = bsvcScratchDir();

    try {
        $rendered = bsvcRenderTarget($scratch, preActivationRegistryPath(), 'tits-guru');

        // The registry declares a public hostname for this target, and the
        // renderer has no notion of one: that is what keeps provisioning from
        // being able to put a target on the public internet.
        $public = json_decode(File::get(base_path('infrastructure/config/deployment-targets.json')), true, 512, JSON_THROW_ON_ERROR)['targets']['tits-guru']['public_hostnames'][0];

        foreach ($rendered as $family => $bytes) {
            expect(str_contains($bytes, $public))
                ->toBeFalse("{$family} must not carry a public hostname");
        }

        expect($rendered['NGINX'])
            ->toContain('server_name tits-guru.internal;')
            ->toContain('allow 127.0.0.1;')
            ->toContain('deny all;')
            ->not->toContain('listen 443')
            ->not->toContain('ssl_certificate')
            ->not->toContain('ssl_dhparam')
            ->not->toContain('letsencrypt')
            ->not->toContain('auth_basic')
            ->not->toContain('return 301');
    } finally {
        bsvcCleanup($scratch);
    }
})->group('bsvc-provisioning');

it('reads a staging target from its committed sources and never from a render', function () {
    $scratch = bsvcScratchDir();

    try {
        $env = bsvcFixture($scratch, ['profile' => 'clean']);

        [$exit, $output] = bsvcRun(['--check', '--target', 'staging-main'], $env);

        expect($exit)->toBe(1, 'a clean host has nothing installed yet');

        // The staging target's sources are the committed files, named as such.
        expect($output)
            ->toContain('install from infrastructure/config/nginx/rateguru-staging')
            ->toContain('install from infrastructure/config/php-fpm/rateguru-staging.conf')
            ->toContain('install from infrastructure/config/supervisor/rateguru-staging-queue.conf')
            ->toContain('install from infrastructure/config/cron/rateguru-staging-scheduler')
            // and no rendering happened for it at all.
            ->not->toContain('generic production rendering')
            ->not->toContain('rendering:staging-main');
    } finally {
        bsvcCleanup($scratch);
    }
})->group('bsvc-provisioning');

// =============================================================================
// cron is a host-global base service, not an accident of the base image
// =============================================================================
//
// RateGuru installs and verifies /etc/cron.d entries — every target's Laravel
// scheduler and the backup cycle — and until now nothing owned the daemon that
// executes them. On the current VPS cron is present because the base image
// shipped it, which is not a contract: a clean host could have had every
// scheduler file installed correctly and nothing running them.

it('refuses a host whose cron service is disabled', function () {
    $scratch = bsvcScratchDir();

    try {
        $env = bsvcFixture($scratch, ['profile' => 'compliant']);
        unlink($scratch.'/svc/cron.enabled');

        [$exit, $output] = bsvcRun(['--verify'], $env);

        expect($exit)->not->toBe(0, $output);
        expect($output)->toContain('service:cron');
    } finally {
        bsvcCleanup($scratch);
    }
});

it('refuses a host whose cron service is stopped', function () {
    // Enabled but not running is the state that leaves an operator certain the
    // schedule works, because `systemctl is-enabled` says yes.
    $scratch = bsvcScratchDir();

    try {
        $env = bsvcFixture($scratch, ['profile' => 'compliant']);
        unlink($scratch.'/svc/cron.active');

        [$exit, $output] = bsvcRun(['--verify'], $env);

        expect($exit)->not->toBe(0, $output);
        expect($output)->toContain('service:cron — enabled but not active');
    } finally {
        bsvcCleanup($scratch);
    }
});

it('enables and starts cron through the same mechanism as every other base service', function () {
    // Not a special path: the same ensure_base_service every other base service
    // goes through, so there is one definition of what claiming a host service
    // means.
    $scratch = bsvcScratchDir();

    try {
        $env = bsvcFixture($scratch, ['profile' => 'clean']);

        [$exit, $output] = bsvcRun(['--apply'], $env);

        expect($exit)->toBe(0, $output);

        $systemctl = bsvcLog($scratch, 'systemctl.log');

        expect($systemctl)
            ->toContain('systemctl enable cron')
            ->toContain('systemctl start cron');

        expect(file_exists($scratch.'/svc/cron.enabled'))->toBeTrue();
        expect(file_exists($scratch.'/svc/cron.active'))->toBeTrue();
    } finally {
        bsvcCleanup($scratch);
    }
});

it('never enables or starts cron from a target-scoped run', function () {
    // A host-global daemon is not one target's to start. A target-scoped run
    // checks it as a prerequisite and refuses, exactly as it does for every other
    // base service.
    $scratch = bsvcScratchDir();

    try {
        $env = bsvcFixture($scratch, ['profile' => 'compliant']);
        unlink($scratch.'/svc/cron.active');

        [$exit, $output] = bsvcRun(['--apply', '--target', 'staging-main'], $env);

        expect($exit)->not->toBe(0, $output);
        expect($output)->toContain('a target-scoped run never');

        // It refused rather than fixing the host behind the operator's back.
        expect(file_exists($scratch.'/svc/cron.active'))->toBeFalse('a target-scoped run started a host-global service');
        expect(bsvcLog($scratch, 'systemctl.log'))->not->toContain('systemctl start cron');
    } finally {
        bsvcCleanup($scratch);
    }
});

it('never enables cron from a target-scoped run when it is running but disabled', function () {
    // The other half of the same boundary, and the one a single `is-active`
    // check would miss entirely: cron is running, so the target run has a
    // working scheduler right now and would still be enabling a host-global
    // unit on the operator's behalf to make it survive a reboot. The target
    // scope refuses on enablement alone.
    $scratch = bsvcScratchDir();

    try {
        $env = bsvcFixture($scratch, ['profile' => 'compliant']);
        unlink($scratch.'/svc/cron.enabled');

        [$exit, $output] = bsvcRun(['--apply', '--target', 'staging-main'], $env);

        expect($exit)->not->toBe(0, $output);
        expect($output)->toContain('cron is not enabled');
        expect($output)->toContain('a target-scoped run never');

        expect(file_exists($scratch.'/svc/cron.enabled'))->toBeFalse('a target-scoped run enabled a host-global service');
        expect(bsvcLog($scratch, 'systemctl.log'))->not->toContain('systemctl enable cron');

        // Still running, because refusing is not the same as stopping it.
        expect(file_exists($scratch.'/svc/cron.active'))->toBeTrue();
    } finally {
        bsvcCleanup($scratch);
    }
});

it('keeps every scheduler in /etc/cron.d and never in a crontab', function () {
    // The daemon is now owned; where the schedule lives is unchanged and
    // deliberately so. /etc/cron.d is a managed file with an owner and a mode
    // that install/verify can prove; a root or user crontab is mutable state with
    // neither, which no installer can converge or diff.
    $source = File::get(base_path('infrastructure/scripts/install-bootstrap-services'));

    // The destination is a constant, not an inline path.
    expect($source)->toContain('DST_CRON_DIR="/etc/cron.d"');

    foreach (['crontab -', 'crontab -l', 'crontab -u', '/var/spool/cron'] as $forbidden) {
        expect(str_contains($source, $forbidden))
            ->toBeFalse("the scheduler must stay in /etc/cron.d, never a crontab: {$forbidden}");
    }

    // And no systemd timer was introduced as an alternative.
    expect($source)->not->toContain('.timer');
});

// =============================================================================
// PostgreSQL settings — one file in the cluster's conf.d, validated by
// PostgreSQL's own parser, reloaded, and restarted once when only a restart
// applies a setting
// =============================================================================

const BSVC_POSTGRES_SETTINGS = '/etc/postgresql/18/main/conf.d/70-rateguru.conf';

it('installs the PostgreSQL settings, parses them before PostgreSQL reloads, and with consent restarts it once for a restart-only setting', function () {
    $scratch = bsvcScratchDir();

    try {
        $env = bsvcFixture($scratch, ['profile' => 'compliant']);
        unlink($scratch.'/fs'.BSVC_POSTGRES_SETTINGS);

        // Once reloaded, PostgreSQL reports shared_buffers waiting for a
        // restart, as it does for every setting only a restart applies.
        touch($scratch.'/toggles/postgres-pending');

        [$exit, $output] = bsvcRun(['--apply', '--restart-postgresql'], $env);

        expect($exit)->toBe(0, $output);
        expect(file_get_contents($scratch.'/fs'.BSVC_POSTGRES_SETTINGS))
            ->toBe(file_get_contents(base_path('infrastructure/config/postgresql/70-rateguru.conf')));
        expect($output)->toContain('service:postgresql reloading (validated settings changed)');
        expect($output)->toContain('service:postgresql@18-main restarting — only a restart applies: shared_buffers');

        // The parse comes first, against the cluster's own postgresql.conf;
        // the reload after it; the restart once.
        $postgres = bsvcLog($scratch, 'postgres.log');
        $parse = strpos($postgres, 'postgres --config-file=/etc/postgresql/18/main/postgresql.conf -C shared_buffers');
        $reload = strpos($postgres, 'psql SELECT pg_reload_conf();');

        expect($parse)->not->toBeFalse();
        expect($reload)->toBeGreaterThan($parse);
        expect(substr_count(bsvcLog($scratch, 'systemctl.log'), "systemctl restart postgresql@18-main\n"))->toBe(1);

        [$exit, $output] = bsvcRun(['--verify'], $env);

        expect($exit)->toBe(0, $output);
        expect($output)->toContain('PASS     file:'.BSVC_POSTGRES_SETTINGS.' — byte-identical to its source');
        expect($output)->toContain('PASS     config-test:postgresql — postgres -C passed, and the running cluster applies every setting it read');

        // A second apply finds nothing to do: no reload, no restart.
        unlink($scratch.'/toggles/postgres-pending');
        file_put_contents($scratch.'/log/postgres.log', '');
        $restartsBefore = substr_count(bsvcLog($scratch, 'systemctl.log'), 'restart postgresql@18-main');

        [$exit, $output] = bsvcRun(['--apply'], $env);

        expect($exit)->toBe(0, $output);
        expect($output)->toContain('postgresql settings already byte-identical and loaded — no reload needed');
        expect(bsvcLog($scratch, 'postgres.log'))->not->toContain('pg_reload_conf');
        expect(substr_count(bsvcLog($scratch, 'systemctl.log'), 'restart postgresql@18-main'))->toBe($restartsBefore);
    } finally {
        bsvcCleanup($scratch);
    }
});

/**
 * The committed PostgreSQL settings as name => value, quotes removed.
 *
 * @return array<string, string>
 */
function bsvcPostgresSettings(): array
{
    $settings = [];

    foreach (file(base_path('infrastructure/config/postgresql/70-rateguru.conf'), FILE_IGNORE_NEW_LINES) as $line) {
        if (preg_match("/^([a-z_.]+) = '?([^']*)'?$/", $line, $match) === 1) {
            $settings[$match[1]] = $match[2];
        }
    }

    return $settings;
}

it('preloads pg_stat_statements, bounds what it keeps, and times block reads and writes', function () {
    $settings = bsvcPostgresSettings();

    expect($settings['shared_preload_libraries'] ?? null)->toBe('pg_stat_statements');
    expect($settings['pg_stat_statements.max'] ?? null)->toBe('5000');
    expect($settings['pg_stat_statements.track'] ?? null)->toBe('top');
    expect($settings['track_io_timing'] ?? null)->toBe('on');

    // Each says what it is for, directly above it.
    $source = File::get(base_path('infrastructure/config/postgresql/70-rateguru.conf'));

    foreach (['shared_preload_libraries', 'pg_stat_statements.max', 'pg_stat_statements.track', 'track_io_timing'] as $name) {
        expect($source)->toMatch('/#[^\n]*\n'.preg_quote($name, '/').' = /');
    }
});

it('restarts PostgreSQL once when the settings first preload a library, after loading it, and never again', function () {
    $scratch = bsvcScratchDir();

    try {
        // A cluster running the settings from before they preloaded anything.
        $env = bsvcFixture($scratch, ['profile' => 'compliant']);
        file_put_contents(
            $scratch.'/fs'.BSVC_POSTGRES_SETTINGS,
            "# the settings installed before\nshared_buffers = 1GB\nwork_mem = 32MB\n",
        );

        // Once reloaded, PostgreSQL holds shared_preload_libraries until a
        // restart, as it does every setting only a start reads.
        file_put_contents($scratch.'/toggles/postgres-pending', "shared_preload_libraries\n");

        [$exit, $output] = bsvcRun(['--apply', '--restart-postgresql'], $env);

        expect($exit)->toBe(0, $output);
        expect($output)->toContain('service:postgresql reloading (validated settings changed)');
        expect($output)->toContain('service:postgresql@18-main restarting — only a restart applies: shared_preload_libraries');
        expect(substr_count(bsvcLog($scratch, 'systemctl.log'), "systemctl restart postgresql@18-main\n"))->toBe(1);

        // The library is loaded once by the running server before the reload
        // that leads to the restart: postgres -C parses the list, it does not
        // open the library, and a start that cannot is a cluster that stays
        // down.
        $postgres = bsvcLog($scratch, 'postgres.log');
        $listed = strpos($postgres, 'postgres --config-file=/etc/postgresql/18/main/postgresql.conf -C shared_preload_libraries');
        $loaded = strpos($postgres, "psql LOAD 'pg_stat_statements';");
        $reload = strpos($postgres, 'psql SELECT pg_reload_conf();');

        expect($listed)->not->toBeFalse();
        expect($loaded)->toBeGreaterThan($listed);
        expect($reload)->toBeGreaterThan($loaded);

        [$exit, $output] = bsvcRun(['--verify'], $env);

        expect($exit)->toBe(0, $output);
        expect($output)->toContain('PASS     config-test:postgresql — postgres -C passed, and the running cluster applies every setting it read; it preloads pg_stat_statements');

        // The next run — the cluster restarted, so nothing waits for one —
        // neither reloads nor restarts it, consent or not.
        file_put_contents($scratch.'/log/postgres.log', '');

        [$exit, $output] = bsvcRun(['--apply', '--restart-postgresql'], $env);

        expect($exit)->toBe(0, $output);
        expect($output)->toContain('postgresql settings already byte-identical and loaded — no reload needed');
        expect($output)->not->toContain('restarting — only a restart applies');
        expect(bsvcLog($scratch, 'postgres.log'))->not->toContain('pg_reload_conf');
        expect(substr_count(bsvcLog($scratch, 'systemctl.log'), 'restart postgresql@18-main'))->toBe(1);
    } finally {
        bsvcCleanup($scratch);
    }
});

it('never reloads or restarts PostgreSQL onto a preloaded library it cannot load, and restores the previous file', function () {
    $scratch = bsvcScratchDir();

    try {
        $env = bsvcFixture($scratch, ['profile' => 'compliant']);
        $previous = "# the settings installed before\nwork_mem = 16MB\n";
        file_put_contents($scratch.'/fs'.BSVC_POSTGRES_SETTINGS, $previous);
        file_put_contents($scratch.'/toggles/postgres-pending', "shared_preload_libraries\n");
        touch($scratch.'/toggles/postgres-load-fail');

        [$exit, $output] = bsvcRun(['--apply'], $env);

        expect($exit)->toBe(1, $output);
        expect($output)->toContain('PostgreSQL cannot load pg_stat_statements, which the candidate settings preload, and a restart onto them would not bring the cluster up');
        expect($output)->toContain('rollback complete');
        expect(file_get_contents($scratch.'/fs'.BSVC_POSTGRES_SETTINGS))->toBe($previous);
        expect(bsvcLog($scratch, 'postgres.log'))->not->toContain('pg_reload_conf');
        expect(bsvcLog($scratch, 'systemctl.log'))->not->toContain('restart postgresql@18-main');
    } finally {
        bsvcCleanup($scratch);
    }
});

it('reports a preloaded library PostgreSQL cannot load as a conflict', function () {
    $scratch = bsvcScratchDir();

    try {
        $env = bsvcFixture($scratch, ['profile' => 'compliant']);
        touch($scratch.'/toggles/postgres-load-fail');

        [$exit, $output] = bsvcRun(['--verify'], $env);

        expect($exit)->toBe(1, $output);
        expect($output)->toContain('CONFLICT config-test:postgresql — PostgreSQL cannot load pg_stat_statements, which its settings preload — a restart would not bring the cluster up');
    } finally {
        bsvcCleanup($scratch);
    }
});

it('leaves a preloaded library\'s settings to the restart that loads them, and still reports any other setting not loaded', function () {
    $scratch = bsvcScratchDir();

    try {
        // Between the reload and the restart, pg_stat_statements.* are
        // placeholders pg_settings does not show — not loaded, and only the
        // restart loads them.
        $env = bsvcFixture($scratch, ['profile' => 'compliant']);
        file_put_contents($scratch.'/toggles/postgres-pending', "shared_preload_libraries\n");
        file_put_contents($scratch.'/toggles/postgres-unloaded', "pg_stat_statements.max pg_stat_statements.track\n");

        [$exit, $output] = bsvcRun(['--verify', '--restart-postgresql'], $env);

        expect($exit)->toBe(1, $output);
        expect($output)->toContain('DRIFT    config-test:postgresql — waiting for a restart: shared_preload_libraries');
        expect($output)->not->toContain('not loaded yet');

        // A setting of no preloaded library is a reload's, and still named.
        file_put_contents($scratch.'/toggles/postgres-unloaded', "pg_stat_statements.max work_mem\n");

        [$exit, $output] = bsvcRun(['--verify'], $env);

        expect($exit)->toBe(1, $output);
        expect($output)->toContain('DRIFT    config-test:postgresql — not loaded yet: work_mem');
    } finally {
        bsvcCleanup($scratch);
    }
});

it('fails on a value PostgreSQL read and refused, which postgres -C and LOAD both let through', function () {
    $scratch = bsvcScratchDir();

    try {
        // pg_stat_statements.track = bogus parses, and the library loads; the
        // server keeps its default with nothing but a WARNING in its log.
        $env = bsvcFixture($scratch, ['profile' => 'compliant']);
        file_put_contents($scratch.'/toggles/postgres-rejected', "pg_stat_statements.track\n");

        [$exit, $output] = bsvcRun(['--verify'], $env);

        expect($exit)->toBe(1, $output);
        expect($output)->toContain('CONFLICT config-test:postgresql — PostgreSQL refuses pg_stat_statements.track from '.BSVC_POSTGRES_SETTINGS.' and runs its default instead');

        $previous = "# the settings installed before\nwork_mem = 16MB\n";
        file_put_contents($scratch.'/fs'.BSVC_POSTGRES_SETTINGS, $previous);

        [$exit, $output] = bsvcRun(['--apply'], $env);

        expect($exit)->toBe(1, $output);
        expect($output)->toContain('PostgreSQL refuses pg_stat_statements.track from '.BSVC_POSTGRES_SETTINGS.' and runs its default instead');
        expect($output)->toContain('rollback complete');
        expect(file_get_contents($scratch.'/fs'.BSVC_POSTGRES_SETTINGS))->toBe($previous);
    } finally {
        bsvcCleanup($scratch);
    }
});

it('never takes what PostgreSQL would restart for before it is seen reading its settings, on the way in or on rollback', function (array $consent) {
    $scratch = bsvcScratchDir();

    try {
        // pg_reload_conf() only signals the postmaster: until pg_conf_load_time() moves, pending_restart still
        // describes the files as they were. Held still here, as a postmaster that has not got to the signal.
        $env = bsvcFixture($scratch, ['profile' => 'compliant']);
        $previous = "# the settings installed before\nwork_mem = 16MB\n";
        file_put_contents($scratch.'/fs'.BSVC_POSTGRES_SETTINGS, $previous);
        touch($scratch.'/toggles/postgres-reload-unseen');

        [$exit, $output] = bsvcRun(['--apply', ...$consent], $env);

        expect($exit)->toBe(1, $output);
        expect($output)
            ->toContain('PostgreSQL was asked to reload its settings but was not seen reading them within 5s')
            ->toContain('ROLLBACK WARN: PostgreSQL was asked to read the restored settings but was not seen reading them within 5s — check pending_restart')
            ->not->toContain('rollback: postgresql reloaded with the restored settings');
        expect(file_get_contents($scratch.'/fs'.BSVC_POSTGRES_SETTINGS))->toBe($previous);
        expect(bsvcLog($scratch, 'systemctl.log'))->not->toContain('restart postgresql@18-main');
    } finally {
        bsvcCleanup($scratch);
    }
})->with([
    'without consent to a restart' => [[]],
    // Consent changes nothing: a restart is decided only from settings seen read.
    'with consent to a restart' => [['--restart-postgresql']],
]);

it('puts the previous settings back without a restart when the run had no consent to one', function () {
    $scratch = bsvcScratchDir();

    try {
        // A failure after the reload, with a restart waiting: the rollback
        // reloads the restored file and leaves the restart to the operator.
        $env = bsvcFixture($scratch, ['profile' => 'compliant']);
        $previous = "# the settings installed before\nwork_mem = 16MB\n";
        file_put_contents($scratch.'/fs'.BSVC_POSTGRES_SETTINGS, $previous);
        file_put_contents($scratch.'/toggles/postgres-pending', "shared_preload_libraries\n");
        file_put_contents($scratch.'/toggles/postgres-rejected', "pg_stat_statements.track\n");

        [$exit, $output] = bsvcRun(['--apply'], $env);

        expect($exit)->toBe(1, $output);
        expect(file_get_contents($scratch.'/fs'.BSVC_POSTGRES_SETTINGS))->toBe($previous);
        expect($output)
            ->toContain('rollback: postgresql reloaded with the restored settings')
            ->toContain('ROLLBACK WARN: PostgreSQL waits for a restart to apply the restored settings: shared_preload_libraries — run Prepare with restart_postgresql');
        expect(bsvcLog($scratch, 'systemctl.log'))->not->toContain('restart postgresql@18-main');
    } finally {
        bsvcCleanup($scratch);
    }
});

it('never reloads or restarts PostgreSQL onto settings its parser rejects, and restores the previous file', function () {
    $scratch = bsvcScratchDir();

    try {
        $env = bsvcFixture($scratch, ['profile' => 'compliant']);
        $previous = "# the settings installed before\nwork_mem = 16MB\n";
        file_put_contents($scratch.'/fs'.BSVC_POSTGRES_SETTINGS, $previous);
        touch($scratch.'/toggles/postgres-config-fail');

        [$exit, $output] = bsvcRun(['--apply'], $env);

        expect($exit)->toBe(1, $output);
        expect($output)->toContain('postgres -C rejects the cluster\'s configuration with the candidate settings installed');
        expect($output)->toContain('rollback complete');
        expect(file_get_contents($scratch.'/fs'.BSVC_POSTGRES_SETTINGS))->toBe($previous);
        expect(bsvcLog($scratch, 'postgres.log'))->not->toContain('pg_reload_conf');
        expect(bsvcLog($scratch, 'systemctl.log'))->not->toContain('restart postgresql@18-main');
    } finally {
        bsvcCleanup($scratch);
    }
});

it('reports a setting waiting for a restart as a warning, as drift once a restart is consented to, and restarts only then', function () {
    $scratch = bsvcScratchDir();

    try {
        $env = bsvcFixture($scratch, ['profile' => 'compliant']);
        touch($scratch.'/toggles/postgres-pending');

        // Without consent the restart is the operator's to choose: a warning,
        // and the contract holds.
        [$exit, $output] = bsvcRun(['--verify'], $env);

        expect($exit)->toBe(0, $output);
        expect($output)->toContain('WARN     config-test:postgresql — PostgreSQL waits for a restart to apply: shared_buffers — run Prepare with restart_postgresql');

        [$exit, $output] = bsvcRun(['--apply'], $env);

        expect($exit)->toBe(0, $output);
        expect($output)->toContain('WARN     config-test:postgresql — PostgreSQL waits for a restart to apply: shared_buffers');
        expect(bsvcLog($scratch, 'systemctl.log'))->not->toContain('restart postgresql@18-main');

        // With it, the pending restart is drift — an orchestrator gating on
        // --verify converges it rather than skip it — and --apply performs it.
        [$exit, $output] = bsvcRun(['--verify', '--restart-postgresql'], $env);

        expect($exit)->toBe(1, $output);
        expect($output)->toContain('DRIFT    config-test:postgresql — waiting for a restart: shared_buffers');

        [$exit, $output] = bsvcRun(['--apply', '--restart-postgresql'], $env);

        expect($exit)->toBe(0, $output);
        expect(bsvcLog($scratch, 'postgres.log'))->not->toContain('pg_reload_conf');
        expect(substr_count(bsvcLog($scratch, 'systemctl.log'), "systemctl restart postgresql@18-main\n"))->toBe(1);

        [$exit, $output] = bsvcRun(['--verify', '--restart-postgresql'], $env);

        expect($exit)->toBe(0, $output);
    } finally {
        bsvcCleanup($scratch);
    }
});

it('never restarts PostgreSQL without consent: the first run that preloads a library installs and reloads, warns, and carries on', function () {
    $scratch = bsvcScratchDir();

    try {
        $env = bsvcFixture($scratch, ['profile' => 'compliant']);
        file_put_contents(
            $scratch.'/fs'.BSVC_POSTGRES_SETTINGS,
            "# the settings installed before\nshared_buffers = 1GB\nwork_mem = 32MB\n",
        );
        file_put_contents($scratch.'/toggles/postgres-pending', "shared_preload_libraries\n");
        // Until the restart, the library's own settings are placeholders the
        // server shows nowhere.
        file_put_contents($scratch.'/toggles/postgres-unloaded', "pg_stat_statements.max pg_stat_statements.track\n");

        [$exit, $output] = bsvcRun(['--apply'], $env);

        expect($exit)->toBe(0, $output);
        expect(file_get_contents($scratch.'/fs'.BSVC_POSTGRES_SETTINGS))
            ->toBe(file_get_contents(base_path('infrastructure/config/postgresql/70-rateguru.conf')));
        expect($output)
            ->toContain('service:postgresql reloading (validated settings changed)')
            ->toContain('WARN     config-test:postgresql — PostgreSQL waits for a restart to apply: shared_preload_libraries — run Prepare with restart_postgresql')
            ->toContain('HOST SERVICES CONTRACT: SATISFIED')
            ->not->toContain('restarting — only a restart applies');
        expect(bsvcLog($scratch, 'systemctl.log'))->not->toContain('restart postgresql@18-main');

        // A later run reloads nothing for the placeholders — a reload would
        // never load them — and still restarts nothing.
        file_put_contents($scratch.'/log/postgres.log', '');

        [$exit, $output] = bsvcRun(['--apply'], $env);

        expect($exit)->toBe(0, $output);
        expect($output)->toContain('postgresql settings already byte-identical and loaded — no reload needed');
        expect(bsvcLog($scratch, 'postgres.log'))->not->toContain('pg_reload_conf');
        expect(bsvcLog($scratch, 'systemctl.log'))->not->toContain('restart postgresql@18-main');

        [$exit, $output] = bsvcRun(['--verify'], $env);

        expect($exit)->toBe(0, $output);
        expect($output)
            ->toContain('WARN     config-test:postgresql — PostgreSQL waits for a restart to apply: shared_preload_libraries')
            ->not->toContain('not loaded yet');
    } finally {
        bsvcCleanup($scratch);
    }
});

it('takes --restart-postgresql for the host run\'s apply and verify alone', function (array $arguments, string $reported) {
    $scratch = bsvcScratchDir();

    try {
        $env = bsvcFixture($scratch, ['profile' => 'compliant']);

        [$exit, $output] = bsvcRun($arguments, $env);

        expect($exit)->toBe(1, $output);
        expect($output)->toContain($reported);
        expect(bsvcLog($scratch, 'systemctl.log'))->not->toContain('restart');
    } finally {
        bsvcCleanup($scratch);
    }
})->with([
    'with --check' => [['--check', '--restart-postgresql'], '--restart-postgresql goes with --apply or --verify'],
    'with --target' => [['--apply', '--target', 'staging-main', '--restart-postgresql'], '--restart-postgresql belongs to the host run'],
    'twice' => [['--apply', '--restart-postgresql', '--restart-postgresql'], '--restart-postgresql given more than once'],
]);

it('reloads PostgreSQL for settings the unchanged file holds but the running cluster has not loaded', function () {
    $scratch = bsvcScratchDir();

    try {
        // The file is installed and byte-identical, but the running value of
        // work_mem did not come from it — an ALTER SYSTEM RESET that no reload
        // followed, or a reload an earlier run never reached.
        $env = bsvcFixture($scratch, ['profile' => 'compliant']);
        touch($scratch.'/toggles/postgres-unloaded');

        [$exit, $output] = bsvcRun(['--verify'], $env);

        expect($exit)->toBe(1, $output);
        expect($output)->toContain('DRIFT    config-test:postgresql — not loaded yet: work_mem');

        [$exit, $output] = bsvcRun(['--apply'], $env);

        expect($exit)->toBe(0, $output);
        expect($output)->toContain('service:postgresql reloading (settings not loaded yet: work_mem)');
        expect(substr_count(bsvcLog($scratch, 'postgres.log'), 'psql SELECT pg_reload_conf();'))->toBe(1);
        expect(bsvcLog($scratch, 'systemctl.log'))->not->toContain('restart postgresql@18-main');
        expect($output)->toContain('PASS     config-test:postgresql');
    } finally {
        bsvcCleanup($scratch);
    }
});

it('starts the stopped cluster again on rollback, even while the postgresql umbrella unit stays active', function () {
    $scratch = bsvcScratchDir();

    try {
        $env = bsvcFixture($scratch, ['profile' => 'compliant']);
        $previous = "# the settings installed before\nwork_mem = 16MB\n";
        file_put_contents($scratch.'/fs'.BSVC_POSTGRES_SETTINGS, $previous);
        touch($scratch.'/toggles/postgres-pending');
        touch($scratch.'/toggles/postgresql@18-main-restart-fail');

        [$exit, $output] = bsvcRun(['--apply', '--restart-postgresql'], $env);

        expect($exit)->toBe(1, $output);
        expect($output)->toContain('systemctl restart postgresql@18-main failed');
        expect(file_get_contents($scratch.'/fs'.BSVC_POSTGRES_SETTINGS))->toBe($previous);

        // postgresql.service is an exited oneshot that stays "active" with the
        // cluster down; the rollback asks the cluster's own unit.
        expect(file_exists($scratch.'/svc/postgresql.active'))->toBeTrue();
        expect(bsvcLog($scratch, 'systemctl.log'))->toContain("systemctl start postgresql@18-main\n");
        expect($output)->toContain('rollback: postgresql@18-main started with the restored settings');
        expect(file_exists($scratch.'/svc/postgresql@18-main.active'))->toBeTrue();
    } finally {
        bsvcCleanup($scratch);
    }
});

it('refuses PostgreSQL settings a later file overrides, naming the way out', function () {
    $scratch = bsvcScratchDir();

    try {
        $env = bsvcFixture($scratch, ['profile' => 'compliant']);
        touch($scratch.'/toggles/postgres-overridden');

        [$exit, $output] = bsvcRun(['--verify'], $env);

        expect($exit)->toBe(1, $output);
        expect($output)->toContain('CONFLICT config-test:postgresql — a later file overrides work_mem (postgresql.auto.conf, written by ALTER SYSTEM)');

        // Refused before PostgreSQL reloads or restarts — pg_file_settings
        // reads the files on disk — so even a run that may restart, with a
        // changed file and a restart waiting, does neither, and its rollback
        // has nothing to put back onto the server.
        file_put_contents($scratch.'/fs'.BSVC_POSTGRES_SETTINGS, "# the settings installed before\nwork_mem = 16MB\n");
        touch($scratch.'/toggles/postgres-pending');

        [$exit, $output] = bsvcRun(['--apply', '--restart-postgresql'], $env);

        expect($exit)->toBe(1, $output);
        expect($output)->toContain('PostgreSQL would run work_mem from a later file, not from '.BSVC_POSTGRES_SETTINGS.' — ALTER SYSTEM RESET each of them as postgres');
        expect($output)->toContain('PostgreSQL was neither reloaded nor restarted');
        expect(bsvcLog($scratch, 'postgres.log'))->not->toContain('pg_reload_conf');
        expect(bsvcLog($scratch, 'systemctl.log'))->not->toContain('restart postgresql@18-main');
        expect(file_get_contents($scratch.'/fs'.BSVC_POSTGRES_SETTINGS))->toBe("# the settings installed before\nwork_mem = 16MB\n");
    } finally {
        bsvcCleanup($scratch);
    }
});

it('leaves PostgreSQL to the host run: a target repair neither reports, installs nor restarts it', function () {
    $scratch = bsvcScratchDir();

    try {
        $env = bsvcFixture($scratch, ['profile' => 'compliant']);
        exec('rm -rf '.escapeshellarg($scratch.'/fs/etc/postgresql'));
        touch($scratch.'/toggles/postgres-pending');

        [$exit, $output] = bsvcRun(['--apply', '--target', 'staging-main'], $env);

        expect($exit)->toBe(0, $output);
        expect($output)->not->toContain('config-test:postgresql');
        expect($output)->not->toContain('70-rateguru.conf');
        expect(bsvcLog($scratch, 'postgres.log'))->toBe('');
        expect(bsvcLog($scratch, 'systemctl.log'))->not->toContain('restart postgresql@18-main');
        expect(is_dir($scratch.'/fs/etc/postgresql'))->toBeFalse('a target repair created PostgreSQL configuration');

        // The host run still requires the cluster's conf.d.
        [$exit, $output] = bsvcRun(['--apply'], $env);

        expect($exit)->not->toBe(0);
        expect($output)->toContain('/etc/postgresql/18/main/conf.d');
    } finally {
        bsvcCleanup($scratch);
    }
});

it('keeps the PostgreSQL cluster it configures at the major install-bootstrap-runtime installs', function () {
    $services = File::get(base_path('infrastructure/scripts/install-bootstrap-services'));
    preg_match('/^POSTGRES_MAJOR="(\d+)"$/m', File::get(base_path('infrastructure/scripts/install-bootstrap-runtime')), $major);

    expect($major[1] ?? null)->not->toBeNull();
    expect($services)->toContain('POSTGRESQL_CLUSTER_CONF="/etc/postgresql/'.$major[1].'/main/postgresql.conf"');
    expect($services)->toContain('DST_POSTGRESQL_CONF_D="/etc/postgresql/'.$major[1].'/main/conf.d"');
    expect($services)->toContain('/usr/lib/postgresql/'.$major[1].'/bin/postgres)"');
});

it('converges the proxy\'s addresses after the Nginx sites and brotli, reports them, and never in a target-scoped run', function () {
    $scratch = bsvcScratchDir();

    try {
        $env = bsvcFixture($scratch, ['profile' => 'compliant']);

        [$verifyExit, $verifyOutput] = bsvcRun(['--verify'], $env);
        expect($verifyExit)->toBe(0, $verifyOutput)
            ->and($verifyOutput)->toContain('PASS     trusted-proxies:install-trusted-proxies — child verify passed (the proxy\'s addresses Nginx reads the visitor\'s address from, refreshed once a day)');

        @unlink($scratch.'/toggles/trusted-proxies-installer-compliant');

        [$checkExit, $checkOutput] = bsvcRun(['--check'], $env);
        expect($checkExit)->not->toBe(0)
            ->and($checkOutput)->toContain('MISSING  trusted-proxies:install-trusted-proxies — child verify does not pass yet');

        foreach (glob($scratch.'/log/*') ?: [] as $log) {
            file_put_contents($log, '');
        }

        // One file for every site: a target-scoped run never asks it.
        [$targetExit, $targetOutput] = bsvcRun(['--apply', '--target', 'staging-main'], $env);
        expect($targetExit)->toBe(0, $targetOutput)
            ->and(bsvcLog($scratch, 'children.log'))->not->toContain('trusted-proxies-installer');

        [$applyExit, $applyOutput] = bsvcRun(['--apply'], $env);
        expect($applyExit)->toBe(0, $applyOutput);

        // Its plan before the first change; its --apply once the sites have passed nginx -t, after brotli's.
        $sites = strpos($applyOutput, 'Nginx sites already byte-identical');
        expect(bsvcLog($scratch, 'children.log'))->toContain('trusted-proxies-installer --check')
            ->toContain('trusted-proxies-installer --apply')
            ->and($sites)->not->toBeFalse()
            ->and(strpos($applyOutput, 'child:install-trusted-proxies --apply'))->toBeGreaterThan($sites)
            ->and(strpos($applyOutput, 'child:install-trusted-proxies --apply'))->toBeGreaterThan(strrpos($applyOutput, 'child:install-nginx-brotli'));
    } finally {
        bsvcCleanup($scratch);
    }
});

it('stops before the first change when the proxy\'s addresses could never be installed', function () {
    $scratch = bsvcScratchDir();

    try {
        $env = bsvcFixture($scratch, ['profile' => 'compliant']);
        @unlink($scratch.'/toggles/trusted-proxies-installer-compliant');
        touch($scratch.'/toggles/trusted-proxies-installer-check-fail');

        [$applyExit, $applyOutput] = bsvcRun(['--apply'], $env);
        expect($applyExit)->not->toBe(0)
            ->and($applyOutput)->toContain('install-trusted-proxies --check refuses (run it for the reason) — nothing was changed')
            ->and(bsvcLog($scratch, 'children.log'))->not->toContain('-installer --apply');
    } finally {
        bsvcCleanup($scratch);
    }
});

it('converges the host\'s one QUIC listener beside the sites it writes, before their one reload, reports it, and in a target-scoped run writes no vhost that speaks HTTP/3 without it', function () {
    $scratch = bsvcScratchDir();

    try {
        $env = bsvcFixture($scratch, ['profile' => 'compliant']);

        [$verifyExit, $verifyOutput] = bsvcRun(['--verify'], $env);
        expect($verifyExit)->toBe(0, $verifyOutput)
            ->and($verifyOutput)->toContain('PASS     quic-listener:install-quic-listener — child verify passed (the host\'s one QUIC listener, which gives UDP port 443 reuseport for every site that speaks HTTP/3)');

        // Staging's vhost, on the render before HTTP/3, and no listener yet: what a host has before the change.
        @unlink($scratch.'/toggles/quic-listener-installer-compliant');
        $vhost = $scratch.'/fs/etc/nginx/sites-available/rateguru-staging';
        file_put_contents($vhost, nginxWithoutHttp3(stagingVhost()));
        expect(file_get_contents($vhost))->not->toContain('quic')->not->toContain('Alt-Svc');

        [$checkExit, $checkOutput] = bsvcRun(['--check'], $env);
        expect($checkExit)->not->toBe(0)
            ->and($checkOutput)->toContain('MISSING  quic-listener:install-quic-listener — child verify does not pass yet');

        foreach (glob($scratch.'/log/*') ?: [] as $log) {
            file_put_contents($log, '');
        }

        // One listener for every site: a target-scoped run never converges it, and so writes no vhost that
        // speaks HTTP/3 where it is not in place — it asks the listener's --verify alone, and changes nothing.
        $before = file_get_contents($vhost);
        [$targetExit, $targetOutput] = bsvcRun(['--apply', '--target', 'staging-main'], $env);
        expect($targetExit)->not->toBe(0, $targetOutput)
            ->and($targetOutput)->toContain('staging-main\'s Nginx site speaks HTTP/3, and the host\'s one QUIC listener is not in place (install-quic-listener --verify fails): a target-scoped run writes it only beside the listener — Prepare Host installs the listener first; nothing was changed')
            ->and(file_get_contents($vhost))->toBe($before)
            ->and(bsvcLog($scratch, 'children.log'))->toContain('quic-listener-installer --verify')
            ->not->toContain('quic-listener-installer --apply')
            ->not->toContain('quic-listener-installer --check')
            ->not->toContain('-installer --apply');

        // With the listener in place, the same repair writes it.
        touch($scratch.'/toggles/quic-listener-installer-compliant');
        [$targetExit, $targetOutput] = bsvcRun(['--apply', '--target', 'staging-main'], $env);
        expect($targetExit)->toBe(0, $targetOutput)
            ->and(file_get_contents($vhost))->toBe(stagingVhost());

        // A target whose vhost is already the committed one is repaired with the listener gone all the same.
        @unlink($scratch.'/toggles/quic-listener-installer-compliant');
        expect(bsvcRun(['--apply', '--target', 'staging-main'], $env)[0])->toBe(0);

        foreach (glob($scratch.'/log/*') ?: [] as $log) {
            file_put_contents($log, '');
        }
        file_put_contents($vhost, nginxWithoutHttp3(stagingVhost()));
        [$applyExit, $applyOutput] = bsvcRun(['--apply'], $env);
        expect($applyExit)->toBe(0, $applyOutput)
            ->and(file_get_contents($vhost))->toBe(stagingVhost());

        // Its plan before the first change; its --apply once staging's vhost is written, tested beside it and
        // reloading nothing, and the one reload after both; then the listener proved taken.
        $vhostWritten = strpos($applyOutput, 'file:/etc/nginx/sites-available/rateguru-staging installing');
        $listener = strpos($applyOutput, 'child:install-quic-listener --apply --no-reload');
        $reload = strpos($applyOutput, 'service:nginx reloading');
        expect(bsvcLog($scratch, 'children.log'))->toContain('quic-listener-installer --check')
            ->toContain('quic-listener-installer --apply --no-reload')
            ->and($vhostWritten)->not->toBeFalse()
            ->and($listener)->toBeGreaterThan($vhostWritten)
            ->and($reload)->toBeGreaterThan($listener)
            ->and(strpos($applyOutput, 'child:install-quic-listener --verify passes: the running Nginx took the listener'))->toBeGreaterThan($reload)
            ->and(substr_count(bsvcLog($scratch, 'systemctl.log'), 'reload nginx'))->toBe(1);
    } finally {
        bsvcCleanup($scratch);
    }
});

it('stops before the first change when the host\'s one QUIC listener could never be installed', function () {
    $scratch = bsvcScratchDir();

    try {
        $env = bsvcFixture($scratch, ['profile' => 'compliant']);
        @unlink($scratch.'/toggles/quic-listener-installer-compliant');
        touch($scratch.'/toggles/quic-listener-installer-check-fail');

        [$applyExit, $applyOutput] = bsvcRun(['--apply'], $env);
        expect($applyExit)->not->toBe(0)
            ->and($applyOutput)->toContain('install-quic-listener --check refuses (run it for the reason) — nothing was changed')
            ->and(bsvcLog($scratch, 'children.log'))->not->toContain('-installer --apply');
    } finally {
        bsvcCleanup($scratch);
    }
});

it('puts the sites back, and reloads nothing, when the host\'s one QUIC listener cannot be applied beside them', function () {
    $scratch = bsvcScratchDir();

    try {
        $env = bsvcFixture($scratch, ['profile' => 'compliant']);
        @unlink($scratch.'/toggles/quic-listener-installer-compliant');
        touch($scratch.'/toggles/quic-listener-installer-apply-fail');
        $vhost = $scratch.'/fs/etc/nginx/sites-available/rateguru-staging';
        file_put_contents($vhost, "# the vhost before this run\n");

        [$applyExit, $applyOutput] = bsvcRun(['--apply'], $env);
        expect($applyExit)->not->toBe(0)
            ->and($applyOutput)->toContain('install-quic-listener --apply failed beside the candidate sites — the sites are put back, and nothing was reloaded')
            ->and(file_get_contents($vhost))->toBe("# the vhost before this run\n")
            ->and(bsvcLog($scratch, 'systemctl.log'))->not->toContain('reload nginx');
    } finally {
        bsvcCleanup($scratch);
    }
});

it('repairs a damaged installed site and installs the absent listener beside it, in one reload', function () {
    // The installed vhost fails nginx -t until the committed one replaces it. The listener, absent, is tested
    // with the sites this run writes — never against the damaged one — and Nginx is reloaded once, with both.
    $scratch = bsvcScratchDir();

    try {
        $env = bsvcFixture($scratch, ['profile' => 'compliant']);
        @unlink($scratch.'/toggles/quic-listener-installer-compliant');
        $vhost = $scratch.'/fs/etc/nginx/sites-available/rateguru-staging';
        file_put_contents($vhost, "# DAMAGED by hand\nserver {\n");

        [$applyExit, $applyOutput] = bsvcRun(['--apply'], $env);
        expect($applyExit)->toBe(0, $applyOutput)
            ->and(file_get_contents($vhost))->toBe(stagingVhost())
            ->and(file_exists($scratch.'/toggles/quic-listener-installer-compliant'))->toBeTrue()
            ->and(substr_count(bsvcLog($scratch, 'systemctl.log'), 'reload nginx'))->toBe(1)
            ->and(strpos($applyOutput, 'child:install-quic-listener --apply --no-reload'))
            ->toBeGreaterThan(strpos($applyOutput, 'file:/etc/nginx/sites-available/rateguru-staging installing'))
            ->toBeLessThan(strpos($applyOutput, 'service:nginx reloading'));
    } finally {
        bsvcCleanup($scratch);
    }
});

it('reports the absent listener as a host prerequisite in a target-scoped check, before a repair changes anything', function () {
    $scratch = bsvcScratchDir();

    try {
        $env = bsvcFixture($scratch, ['profile' => 'compliant']);
        @unlink($scratch.'/toggles/quic-listener-installer-compliant');
        $vhost = $scratch.'/fs/etc/nginx/sites-available/rateguru-staging';

        // Staging's vhost on the render before HTTP/3: the repair would write it, and cannot.
        file_put_contents($vhost, nginxWithoutHttp3(stagingVhost()));
        [$checkExit, $checkOutput] = bsvcRun(['--check', '--target', 'staging-main'], $env);
        expect($checkExit)->not->toBe(0)
            ->and($checkOutput)->toContain('  HOST-REQ quic-listener:staging-main')
            ->toContain('staging-main\'s Nginx site speaks HTTP/3 and this run would write or enable it, and the host\'s one QUIC listener is not in place (install-quic-listener --verify fails)')
            ->and(bsvcLog($scratch, 'children.log'))->not->toContain('quic-listener-installer --apply');

        // Its enabled link gone, likewise: enabling it puts it into what Nginx runs.
        file_put_contents($vhost, stagingVhost());
        unlink($scratch.'/fs/etc/nginx/sites-enabled/rateguru-staging');
        [, $checkOutput] = bsvcRun(['--check', '--target', 'staging-main'], $env);
        expect($checkOutput)->toContain('  HOST-REQ quic-listener:staging-main');
        symlink('/etc/nginx/sites-available/rateguru-staging', $scratch.'/fs/etc/nginx/sites-enabled/rateguru-staging');

        // Already the committed file, and enabled: nothing to write, nothing to ask of the host.
        [$checkExit, $checkOutput] = bsvcRun(['--check', '--target', 'staging-main'], $env);
        expect($checkExit)->toBe(0, $checkOutput)
            ->and($checkOutput)->not->toContain('quic-listener:staging-main');

        // With the listener in place, the vhost to write says so.
        touch($scratch.'/toggles/quic-listener-installer-compliant');
        file_put_contents($vhost, nginxWithoutHttp3(stagingVhost()));
        [, $checkOutput] = bsvcRun(['--check', '--target', 'staging-main'], $env);
        expect($checkOutput)->toContain('PASS     quic-listener:staging-main')->not->toContain('  HOST-REQ ')->toContain('HOST-REQ: 0');
    } finally {
        bsvcCleanup($scratch);
    }
});
