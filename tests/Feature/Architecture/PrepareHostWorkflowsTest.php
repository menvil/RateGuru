<?php

use Illuminate\Support\Facades\File;
use Symfony\Component\Yaml\Yaml;

/**
 * Prepare Host, GitHub side: the `Prepare staging host` and `Prepare production
 * host` workflows and the shared .github/actions/prepare-rateguru-host action
 * they both call.
 *
 * The properties pinned here are the ones an operator cannot see and a reviewer
 * would have to reconstruct by hand: that neither workflow lets anyone choose a
 * target, an environment or an application ref; that preparation uses a
 * privileged bootstrap credential which is NOT the deployment credential; that
 * host verification is strict; that uploaded material never outlives its run;
 * and that production stays fail-closed while tits-guru is lifecycle=planned.
 */

/** @return array<string, mixed> */
function phwWorkflow(string $name): array
{
    return Yaml::parse(File::get(base_path('.github/workflows/'.$name)));
}

function phwActionSource(): string
{
    return File::get(base_path('.github/actions/prepare-rateguru-host/action.yml'));
}

/**
 * The same text with comment lines removed.
 *
 * These files explain their own security properties in prose — "never the
 * deployment key", "no StrictHostKeyChecking=no anywhere" — so a naive
 * substring search over the whole file would fail on the very sentence that
 * promises the property. Only executable lines are searched.
 */
function phwExecutable(string $source): string
{
    return executableSourceLines($source);
}

/** @return array<string, mixed> */
function phwAction(): array
{
    return Yaml::parse(phwActionSource());
}

/**
 * The job that prepares the host: the one holding the shared prepare action.
 *
 * Not simply the first job — the production workflow opens with the main-only
 * control-plane gate, a job that holds no Environment and touches no host,
 * which ProductionControlPlaneTest pins on its own.
 *
 * @return array<string, mixed>
 */
function phwPrepareJob(string $workflow): array
{
    $job = collect(phwWorkflow($workflow)['jobs'])
        ->first(static fn (array $job): bool => collect($job['steps'] ?? [])
            ->contains(static fn (array $step): bool => ($step['uses'] ?? null) === './.github/actions/prepare-rateguru-host'));

    expect($job)->not->toBeNull("{$workflow} must have a job that calls the shared prepare action");

    return $job;
}

/**
 * The single prepare step of a prepare workflow.
 *
 * @return array<string, mixed>
 */
function phwPrepareStep(string $workflow): array
{
    $step = collect(phwPrepareJob($workflow)['steps'])
        ->firstWhere('uses', './.github/actions/prepare-rateguru-host');

    expect($step)->not->toBeNull("{$workflow} must call the shared prepare action");

    return $step;
}

/**
 * The workflow with its control-plane gate removed.
 *
 * Both planes have one and they are marked differently — `main-only` for
 * production, `develop-only` for staging — so the pattern covers either. The gate
 * selects nothing and checks nothing out; it is stripped here so the
 * application-source search below is about the preparation itself, and not about
 * the gate's own job name and refusal message.
 */
function phwWithoutControlPlaneGate(string $source): string
{
    return preg_replace(
        '/^\s*# --- (main|develop)-only control-plane gate \(begin\) ---\n.*?^\s*# --- (main|develop)-only control-plane gate \(end\) ---\n/ms',
        '',
        $source,
    );
}

// =============================================================================
// Operator surface
// =============================================================================

it('offers both prepare workflows to an operator by environment name', function () {
    foreach ([
        'prepare-staging-host.yml' => 'Prepare staging host',
        'prepare-production-host.yml' => 'Prepare tits.guru host',
    ] as $file => $name) {
        expect(File::exists(base_path('.github/workflows/'.$file)))->toBeTrue();
        expect(phwWorkflow($file)['name'])->toBe($name);
    }
});

it('is dispatch-only, with no trigger that could prepare a host automatically', function () {
    foreach (['prepare-staging-host.yml', 'prepare-production-host.yml'] as $file) {
        // Symfony's YAML parser resolves the bare `on:` key to the boolean
        // true, exactly as the rest of this repository's workflow tests handle
        // it.
        $triggers = phwWorkflow($file)[true] ?? phwWorkflow($file)['on'];

        expect(array_keys($triggers))->toBe(['workflow_dispatch'],
            "{$file} must be workflow_dispatch only");
    }
});

it('gives the operator one input, whether PostgreSQL may restart — no target, no environment, no ref', function () {
    foreach (['prepare-staging-host.yml', 'prepare-production-host.yml'] as $file) {
        $workflow = phwWorkflow($file);
        $triggers = $workflow[true] ?? $workflow['on'];

        // Staging and production share the PostgreSQL cluster: a restart is
        // the operator's to allow, off unless they tick it.
        expect(array_keys($triggers['workflow_dispatch']['inputs'] ?? []))->toBe(['restart_postgresql'], $file);
        expect($triggers['workflow_dispatch']['inputs']['restart_postgresql'])
            ->toMatchArray(['type' => 'boolean', 'default' => false, 'required' => false]);

        // It reaches the action, and nothing else reads an input.
        $source = File::get(base_path('.github/workflows/'.$file));
        expect(substr_count($source, '${{ inputs.'))->toBe(1, $file);
        expect(data_get(phwPrepareStep($file), 'with.restart-postgresql'))->toBe('${{ inputs.restart_postgresql }}');
    }
});

it('hands the restart consent to prepare-host --apply alone, as exactly true or false', function () {
    $input = phwAction()['inputs']['restart-postgresql'] ?? null;

    expect($input)->not->toBeNull();
    expect($input['required'] ?? false)->toBeFalse();
    expect($input['default'] ?? null)->toBe('false');

    $executable = phwExecutable(phwActionSource());

    expect($executable)
        ->toContain('case "${RESTART_POSTGRESQL}" in')
        ->toContain('restart-postgresql must be true or false (got: ${RESTART_POSTGRESQL})');
    expect(substr_count($executable, 'remote_command+=(--restart-postgresql)'))->toBe(1);

    // The apply carries it; the independent verification never does.
    $verify = collect(phwAction()['runs']['steps'])->firstWhere('name', 'Verify the prepared host');
    expect(phwExecutable((string) data_get($verify, 'run')))->not->toContain('--restart-postgresql');

    $apply = collect(phwAction()['runs']['steps'])->firstWhere('name', 'Prepare the host');
    expect(phwExecutable((string) data_get($apply, 'run')))
        ->toContain('if [[ "${RESTART_POSTGRESQL}" == true ]]; then')
        ->toContain('remote_command+=(--restart-postgresql)');
    expect(data_get($apply, 'env.RESTART_POSTGRESQL'))->toBe('${{ inputs.restart-postgresql }}');
});

it('fixes the target, its GitHub Environment and its environment class in each workflow', function () {
    // Three values, and they are no longer the same word twice. The GitHub
    // Environment is a per-target box of credentials and reviewers; the
    // environment CLASS is what the application is told it is. Staging happens
    // to spell both `staging`, which is exactly why production is the case
    // that proves they are separate.
    foreach ([
        'prepare-staging-host.yml' => ['staging-main', 'staging', 'staging'],
        'prepare-production-host.yml' => ['tits-guru', 'production-tits-guru', 'production'],
    ] as $file => [$target, $githubEnvironment, $environmentClass]) {
        $job = phwPrepareJob($file);

        expect($job['environment'])->toBe($githubEnvironment, "{$file} must pin the GitHub Environment");

        $step = phwPrepareStep($file);
        expect($step['with']['deployment-target'])->toBe($target);
        expect($step['with']['environment'])->toBe($environmentClass, "{$file} must pass the environment CLASS, not the GitHub Environment name");
    }
});

it('has no application source input anywhere in the preparation path', function () {
    $sources = array_map('phwExecutable', [
        phwActionSource(),
        phwWithoutControlPlaneGate(File::get(base_path('.github/workflows/prepare-staging-host.yml'))),
        phwWithoutControlPlaneGate(File::get(base_path('.github/workflows/prepare-production-host.yml'))),
    ]);

    foreach ($sources as $source) {
        foreach (['ref:', 'source-sha', 'source_sha', 'run-migrations', 'artifact-path', 'release-id'] as $forbidden) {
            // The `ref:` on the checkout step is the trusted TOOLING ref — main
            // for production, develop for staging — and is the one legitimate
            // occurrence.
            $occurrences = substr_count($source, $forbidden);

            if ($forbidden === 'ref:') {
                expect($occurrences)->toBeLessThanOrEqual(1);

                continue;
            }

            expect($occurrences)->toBe(0, "preparation must not involve {$forbidden}");
        }
    }
});

// =============================================================================
// Trusted tooling
// =============================================================================

it('always prepares with tooling from its own control plane, never from an application ref', function () {
    foreach (['prepare-staging-host.yml', 'prepare-production-host.yml'] as $file) {
        $job = phwPrepareJob($file);

        $checkouts = collect($job['steps'])
            ->filter(static fn (array $step): bool => str_starts_with($step['uses'] ?? '', 'actions/checkout@'))
            ->values();

        expect($checkouts)->toHaveCount(1, "{$file} must check out exactly one tree");
        expect($checkouts[0]['with']['ref'])->toBe(trustedToolingRef($file));
        expect($checkouts[0]['with']['persist-credentials'])->toBeFalse();
    }
});

it('bundles only infrastructure/, never the application', function () {
    $source = phwActionSource();

    expect($source)->toContain('--directory "${GITHUB_WORKSPACE}"');
    expect($source)->toContain("\n          infrastructure\n");
    expect($source)->not->toContain('composer install');
    expect($source)->not->toContain('npm ');
    expect($source)->not->toContain('download-artifact');
});

it('builds the Nginx brotli modules into the bundle, and never lets a failed build stop the preparation', function () {
    $steps = phwAction()['runs']['steps'];
    $names = array_column($steps, 'name');

    $buildIndex = array_search('Build the Nginx brotli modules', $names, true);

    expect($buildIndex)->not->toBeFalse()
        ->and(array_search('Package trusted bootstrap bundle', $names, true))->toBeGreaterThan($buildIndex);

    // The recipe beside the action, the pins from the trusted checkout, no
    // secret of any kind — a failure that is reported, not fatal, and a bound
    // of its own: a composite step has no timeout, and the job's 45 minutes
    // belong to the preparation.
    $build = $steps[$buildIndex];
    expect($build['continue-on-error'] ?? false)->toBeTrue()
        ->and($build)->not->toHaveKey('env')
        ->and($build['run'])
        ->toContain('timeout --kill-after=60 900 "${GITHUB_ACTION_PATH}/build-nginx-brotli"')
        ->toContain('--config "${GITHUB_WORKSPACE}/infrastructure/config/nginx-brotli.json"')
        ->toContain('--nginx-release "${release}"')
        ->toContain('output="${GITHUB_WORKSPACE}/infrastructure/build/nginx-brotli"')
        ->not->toContain('secrets.');

    // Neither an unreachable nginx.org nor a failed build stops the preparation.
    $resolve = $steps[array_search("Resolve the host's Nginx release", $names, true)];
    expect($resolve['continue-on-error'] ?? false)->toBeTrue();
});

it('packs what the brotli build wrote, and packs none of it when the build failed or no release was resolved', function (bool $builds, bool $resolved) {
    $scratch = restoreScratchDir();

    try {
        mkdir($scratch.'/action');
        mkdir($scratch.'/workspace/infrastructure/scripts', 0o755, true);
        if ($resolved) {
            mkdir($scratch.'/workspace/infrastructure/build/host-nginx', 0o755, true);
            file_put_contents($scratch.'/workspace/infrastructure/build/host-nginx/release.json', '{"package_version": "1.30.9-1~jammy"}');
        }
        file_put_contents($scratch.'/workspace/infrastructure/scripts/prepare-host', "#!/bin/bash\n");
        chmod($scratch.'/workspace/infrastructure/scripts/prepare-host', 0o755);

        // A build that writes its output, then succeeds or stops partway.
        file_put_contents($scratch.'/action/build-nginx-brotli', <<<'SH'
            #!/bin/bash
            out="${@: -1}"
            mkdir -p "${out}"
            echo '{"nginx_version": "1.18.0"}' > "${out}/manifest.json"
            touch "${out}/ngx_http_brotli_filter_module.so" "${out}/ngx_http_brotli_static_module.so"
            [[ -e "${BUILD_SUCCEEDS:-}" ]]
            SH."\n");
        chmod($scratch.'/action/build-nginx-brotli', 0o755);
        $builds && touch($scratch.'/builds');
        touch($scratch.'/github-env');

        $env = actionStepEnv($scratch, [
            'GITHUB_WORKSPACE' => $scratch.'/workspace',
            'GITHUB_ACTION_PATH' => $scratch.'/action',
            'GITHUB_ENV' => $scratch.'/github-env',
            'BUILD_SUCCEEDS' => $scratch.'/builds',
        ]);

        $build = runActionStep('.github/actions/prepare-rateguru-host/action.yml', 'Build the Nginx brotli modules', $env);
        $package = runActionStep('.github/actions/prepare-rateguru-host/action.yml', 'Package trusted bootstrap bundle', $env);

        exec('tar -tzf '.escapeshellarg($scratch.'/rateguru-bootstrap-bundle.tar.gz'), $bundled);
        $summary = (string) file_get_contents($scratch.'/github-step-summary');

        expect($package['exit'])->toBe(0, $package['output']);

        if ($builds && $resolved) {
            expect($build['exit'])->toBe(0, $build['output'])
                // Both modules and their manifest: the host installs neither
                // without all three.
                ->and($bundled)->toContain('infrastructure/build/nginx-brotli/ngx_http_brotli_filter_module.so')
                ->and($bundled)->toContain('infrastructure/build/nginx-brotli/ngx_http_brotli_static_module.so')
                ->and($bundled)->toContain('infrastructure/build/nginx-brotli/manifest.json')
                ->and($package['output'])->toContain('The bundle carries the Nginx brotli modules built for nginx 1.18.0.')
                ->and($summary)->toBe('');
        } else {
            expect($build['exit'])->not->toBe(0)
                ->and($build['output'])->toContain('::warning title=Nginx brotli modules not built::')
                ->and($build['output'])->toContain($resolved ? "The build step's log says why" : 'No nginx release was resolved')
                ->and(file_exists($scratch.'/workspace/infrastructure/build/nginx-brotli'))->toBeFalse()
                ->and(implode("\n", $bundled))->not->toContain('nginx-brotli')
                ->and($package['output'])->toContain('The bundle carries no Nginx brotli modules: this preparation installs none.')
                ->and($summary)->toContain('## Nginx brotli modules not built')->toContain('The host keeps serving gzip');
        }
    } finally {
        removeScratchDir($scratch);
    }
})->with([
    'a build that succeeds' => [true, true],
    'a build that fails partway' => [false, true],
    'no release resolved, so nothing to build for' => [true, false],
]);

it('packs the live-updates service when it was built, and prepares the host without it when it was not', function (bool $builds) {
    $names = array_column(phwAction()['runs']['steps'], 'name');
    $index = array_search('Build the live-updates service', $names, true);
    $step = phwAction()['runs']['steps'][$index];

    // Before the bundle is packed, on the runner, with no secret, bounded, never
    // the end of a preparation, and not for a recovery, which does not install it.
    expect($step['if'])->toBe("inputs.recovery-backup == ''");
    expect(array_search('Package trusted bootstrap bundle', $names, true))->toBeGreaterThan($index)
        ->and($step['continue-on-error'] ?? false)->toBeTrue()
        ->and($step)->not->toHaveKey('env')
        ->and($step['run'])->toContain('timeout --kill-after=30 300 "${GITHUB_ACTION_PATH}/build-live-updates"');

    $scratch = restoreScratchDir();

    try {
        mkdir($scratch.'/action');
        mkdir($scratch.'/workspace/infrastructure/scripts', 0o755, true);
        file_put_contents($scratch.'/workspace/infrastructure/scripts/prepare-host', "#!/bin/bash\n");
        chmod($scratch.'/workspace/infrastructure/scripts/prepare-host', 0o755);

        file_put_contents($scratch.'/action/build-live-updates', <<<'SH'
            #!/bin/bash
            mkdir -p "$2"
            echo '{"build": "0123456789ab"}' > "$2/manifest.json"
            touch "$2/live-updates.tar.gz"
            [[ -e "${BUILD_SUCCEEDS:-}" ]]
            SH."\n");
        chmod($scratch.'/action/build-live-updates', 0o755);
        $builds && touch($scratch.'/builds');
        touch($scratch.'/github-env');

        $env = actionStepEnv($scratch, [
            'GITHUB_WORKSPACE' => $scratch.'/workspace',
            'GITHUB_ACTION_PATH' => $scratch.'/action',
            'GITHUB_ENV' => $scratch.'/github-env',
            'BUILD_SUCCEEDS' => $scratch.'/builds',
        ]);

        $build = runActionStep('.github/actions/prepare-rateguru-host/action.yml', 'Build the live-updates service', $env);
        $package = runActionStep('.github/actions/prepare-rateguru-host/action.yml', 'Package trusted bootstrap bundle', $env);

        exec('tar -tzf '.escapeshellarg($scratch.'/rateguru-bootstrap-bundle.tar.gz'), $bundled);

        expect($package['exit'])->toBe(0, $package['output']);

        if ($builds) {
            expect($build['exit'])->toBe(0, $build['output'])
                ->and($bundled)->toContain('infrastructure/build/live-updates/live-updates.tar.gz')
                ->and($bundled)->toContain('infrastructure/build/live-updates/manifest.json')
                ->and($package['output'])->toContain('The bundle carries build 0123456789ab of the live-updates service.');
        } else {
            expect($build['exit'])->not->toBe(0)
                ->and($build['output'])->toContain('::warning title=Live-updates service not built::')
                ->and(implode("\n", $bundled))->not->toContain('live-updates')
                ->and($package['output'])->toContain('The bundle carries no build of the live-updates service: this preparation installs none.')
                ->and(file_get_contents($scratch.'/github-step-summary'))->toContain('## Live-updates service not built');
        }
    } finally {
        removeScratchDir($scratch);
    }
})->with(['a build that succeeds' => [true], 'a build that fails partway' => [false]]);

// =============================================================================
// Credential separation and strict host verification
// =============================================================================

it('uses a bootstrap credential that is separate from the deployment credential', function () {
    foreach (['prepare-staging-host.yml', 'prepare-production-host.yml'] as $file) {
        $with = phwPrepareStep($file)['with'];

        expect($with['bootstrap-ssh-key'])->toContain('secrets.BOOTSTRAP_SSH_KEY');
        expect($with['bootstrap-known-hosts'])->toContain('secrets.BOOTSTRAP_KNOWN_HOSTS');
        expect($with['bootstrap-user'])->toContain('vars.BOOTSTRAP_USER');

        // Never the deployment key: that credential is restricted to the
        // deploy wrappers and must not become a host administration key.
        $source = phwExecutable(File::get(base_path('.github/workflows/'.$file)));
        expect($source)->not->toContain('DEPLOY_SSH_KEY');
        expect($source)->not->toContain('DEPLOY_KNOWN_HOSTS');
        expect($source)->not->toContain('DEPLOY_USER');

        // The physical host binding, however, is deliberately reused: a GitHub
        // Environment is where a logical target is bound to its current host.
        expect($with['bootstrap-host'])->toContain('vars.DEPLOY_HOST');
    }
});

it('refuses to fall back to the deployment credential when no bootstrap key exists', function () {
    $source = phwActionSource();

    expect($source)->toContain('has no bootstrap SSH credential');
    expect($source)->toContain('that key is restricted to the deploy wrappers and cannot bootstrap a host');
    expect(phwExecutable($source))->not->toContain('DEPLOY_SSH_KEY');
});

it('verifies the host key strictly and never falls back to a password or TOFU', function () {
    $source = phwExecutable(phwActionSource());

    expect(substr_count($source, 'StrictHostKeyChecking=yes'))->toBeGreaterThanOrEqual(4);
    expect($source)->not->toContain('StrictHostKeyChecking=no');
    expect($source)->not->toContain('StrictHostKeyChecking=accept-new');
    expect($source)->not->toContain('-o UserKnownHostsFile=/dev/null');
    expect($source)->not->toContain('sshpass');

    // Every SSH and SCP invocation is non-interactive and key-only.
    expect(substr_count($source, 'BatchMode=yes'))->toBeGreaterThanOrEqual(4);
    expect(substr_count($source, 'IdentitiesOnly=yes'))->toBeGreaterThanOrEqual(4);
    expect($source)->toContain('UserKnownHostsFile="${RATEGURU_BOOTSTRAP_KNOWN_HOSTS_PATH}"');
});

it('requires root or non-interactive sudo before it uploads anything', function () {
    $steps = phwAction()['runs']['steps'];
    $names = array_column($steps, 'name');

    $accessIndex = array_search('Verify privileged access on the host', $names, true);
    $uploadIndex = array_search('Upload bootstrap bundle and material', $names, true);

    expect($accessIndex)->not->toBeFalse();
    expect($uploadIndex)->toBeGreaterThan($accessIndex,
        'privileged access must be proven before any material reaches the host');

    $source = phwActionSource();
    expect($source)->toContain("ssh_bootstrap 'sudo -n true'");
    expect($source)->toContain('nothing was uploaded and nothing was changed');
});

// =============================================================================
// Secrets in, nothing out
// =============================================================================

it('transports material by logical name and never names a canonical destination', function () {
    $sources = [
        phwActionSource(),
        File::get(base_path('.github/workflows/prepare-staging-host.yml')),
        File::get(base_path('.github/workflows/prepare-production-host.yml')),
    ];

    // GitHub transports; the repository's server-side installers own where
    // each file belongs.
    foreach ($sources as $source) {
        foreach ([
            '/etc/nginx/',
            '/etc/letsencrypt/',
            '/home/www/rateguru',
            '/home/deploy-rateguru',
            '/root/.config/rclone',
        ] as $destination) {
            expect($source)->not->toContain($destination);
        }
    }

    // The logical names, however, are the shared vocabulary.
    $inputs = phwAction()['inputs'];

    foreach ([
        'laravel-env', 'deploy-authorized-keys', 'rclone-config', 'basic-auth',
        'tls-certificate', 'tls-private-key', 'tls-dhparams', 'nginx-tls-options',
        'mail-tls-certificate', 'mail-tls-private-key',
    ] as $name) {
        expect($inputs)->toHaveKey($name);
        expect($inputs[$name]['required'] ?? false)->toBeFalse("{$name} must be optional");
    }
});

it('never puts a secret on a command line, in a log or in a summary', function () {
    $source = phwActionSource();

    // Values are referenced through the environment and redirected into files
    // that are created restrictive first.
    expect($source)->toContain('install -d -m 0700 "${material_dir}"');
    expect($source)->toContain('install -m 0600 /dev/null "${material_dir}/${name}"');
    expect($source)->toContain('printf \'%s\n\' "${value}" > "${material_dir}/${name}"');
    expect($source)->toContain('names only; no content is ever reported');

    // The run summary carries the verification SUMMARY block and nothing else.
    expect($source)->toContain('awk \'/^SUMMARY$/ { collecting = 1 } collecting { print }\'');
    expect($source)->not->toMatch('/echo\s+"\$\{MATERIAL_/');
    expect($source)->not->toMatch('/cat\s+"\$\{material_dir\}/');
});

it('removes uploaded material from the host and the runner on success and on failure', function () {
    $steps = phwAction()['runs']['steps'];

    $remote = collect($steps)->firstWhere('name', 'Remove remote bootstrap material');
    $local = collect($steps)->firstWhere('name', 'Remove temporary local material');

    expect($remote['if'])->toBe('${{ always() }}');
    expect($local['if'])->toBe('${{ always() }}');

    $source = phwActionSource();
    expect($source)->toContain('rm -rf "${RATEGURU_MATERIAL_DIR:-}"');
    expect($source)->toContain('"${RATEGURU_BOOTSTRAP_SSH_KEY_PATH:-}"');
    expect($source)->toContain('WARNING: could not remove');
});

it('stages material into a root-only directory on the host', function () {
    $source = phwActionSource();

    expect($source)->toContain('install -d -m 0700 -o root -g root');
    expect($source)->toContain('chown -R root:root');
    expect($source)->toContain('chmod -R go-rwx');
    expect($source)->toContain('umask 077');
});

// =============================================================================
// Invocation: the repository scripts stay authoritative
// =============================================================================

it('invokes prepare-host and implements no bootstrap logic in YAML', function () {
    $source = phwActionSource();

    expect($source)->toContain('/infrastructure/scripts/prepare-host');
    expect($source)->toContain('--apply');
    expect($source)->toContain('--verify');

    // Not one line of what preparation actually does lives here.
    foreach ([
        'apt-get', 'useradd', 'groupadd', 'systemctl', 'supervisorctl',
        'nginx -t', 'psql', 'createdb', 'setfacl', 'certbot', 'visudo',
    ] as $forbidden) {
        expect($source)->not->toContain($forbidden);
    }
});

it('verifies the prepared host in a separate, material-free invocation', function () {
    $source = phwActionSource();

    $verifyStep = collect(phwAction()['runs']['steps'])->firstWhere('id', 'verify');

    expect($verifyStep)->not->toBeNull();
    expect($verifyStep['run'])->toContain('--verify');
    expect(phwExecutable($verifyStep['run']))->not->toContain('--material-dir');
    expect($source)->toContain('judged by what is installed on it');
});

it('states plainly that a prepared host carries no application release', function () {
    expect(phwActionSource())->toContain(
        'No application release was deployed, no migration was run and no data was restored');
});

// =============================================================================
// Concurrency
// =============================================================================

it('serializes preparation against every other mutation of the same target', function () {
    expect(phwWorkflow('prepare-staging-host.yml')['concurrency']['group'])
        ->toBe('rateguru-staging-deployment');

    expect(phwWorkflow('prepare-production-host.yml')['concurrency']['group'])
        ->toBe('rateguru-production-release');

    // The same domains staging deploy/rollback and production release/rollback
    // already use, so a prepare run can never overlap one of them.
    expect(phwWorkflow('deploy-staging.yml')['concurrency']['group'])
        ->toBe('rateguru-staging-deployment');
    expect(phwWorkflow('rollback-staging.yml')['concurrency']['group'])
        ->toBe('rateguru-staging-deployment');
    expect(phwWorkflow('release.yml')['concurrency']['group'])
        ->toBe('rateguru-production-release');
    expect(phwWorkflow('rollback-production.yml')['concurrency']['group'])
        ->toBe('rateguru-production-release');

    foreach (['prepare-staging-host.yml', 'prepare-production-host.yml'] as $file) {
        expect(phwWorkflow($file)['concurrency']['cancel-in-progress'])->toBeFalse(
            'an in-flight preparation must never be cancelled mid-mutation');
    }
});

// =============================================================================
// Production stays unprovisioned
// =============================================================================

it('cannot bypass the lifecycle gate from the production workflow', function () {
    $step = phwPrepareStep('prepare-production-host.yml');

    // Pinned to the real production target ID: the server refuses it, and the
    // workflow does not quietly aim somewhere that would pass.
    expect($step['with']['deployment-target'])->toBe('tits-guru');
    expect($step['with']['deployment-target'])->not->toBe('staging-main');

    // No override of any kind is offered. (The workflow's own comments explain
    // the lifecycle gate at length, so only executable lines are searched.)
    $source = phwExecutable(File::get(base_path('.github/workflows/prepare-production-host.yml')));
    foreach (['lifecycle', '--force', 'allow-planned', 'activate'] as $forbidden) {
        expect($source)->not->toContain($forbidden);
    }

    // And the gate itself is in the server-side script, not in YAML.
    expect(File::get(base_path('infrastructure/scripts/prepare-host')))
        ->toContain('not active — preparation is refused before any target-specific mutation');
});

it('refuses a planned target on the runner, before any material is staged', function () {
    $steps = phwAction()['runs']['steps'];
    $names = array_column($steps, 'name');

    $gateIndex = array_search('Validate the target lifecycle before any material is staged', $names, true);
    $stageIndex = array_search('Stage external material', $names, true);
    $uploadIndex = array_search('Upload bootstrap bundle and material', $names, true);

    expect($gateIndex)->not->toBeFalse();
    expect($stageIndex)->toBeGreaterThan($gateIndex,
        'no secret may be written to the runner for a target that must not be provisioned');
    expect($uploadIndex)->toBeGreaterThan($gateIndex);

    // The lifecycle rule itself is not reimplemented here: the repository's own
    // CLI answers, against the committed registry in the trusted checkout.
    $gate = $steps[$gateIndex]['run'];
    expect($gate)->toContain('infrastructure/scripts/targets');
    expect($gate)->toContain('infrastructure/config/deployment-targets.json');
    expect($gate)->toContain('lifecycle}" != "active"');

    // And the server-side gate stays authoritative regardless.
    expect(File::get(base_path('infrastructure/scripts/prepare-host')))
        ->toContain('not active — preparation is refused before any target-specific mutation');
});

it('keeps the runner-side and server-side lifecycle gates deciding the same thing', function () {
    // Two copies of one rule can drift, and a test that only pinned each copy's
    // own string would let them. Both are therefore reduced to the set of
    // lifecycle values they accept, and the sets are compared.
    $gate = collect(phwAction()['runs']['steps'])
        ->firstWhere('name', 'Validate the target lifecycle before any material is staged')['run'];

    $server = File::get(base_path('infrastructure/scripts/prepare-host'));

    $accepted = static function (string $source): array {
        // Every lifecycle value either gate compares against, however it is
        // spelled: `!= "active"`, `!= active`, `== active`.
        preg_match_all('/lifecycle[^\n]*?[!=]=\s*"?([a-z]+)"?/', $source, $matches);

        return array_values(array_unique($matches[1]));
    };

    expect($accepted($gate))->toBe(['active']);
    expect($accepted($server))->toBe(['active']);

    // Both also refuse, rather than warn, and say so in the same terms.
    expect($gate)->toContain('exit 1');
    expect($server)->toContain('fail "target ${TARGET_ID} has lifecycle=');
});

it('changes no registry entry: tits-guru\'s activation is the registry\'s own reviewed change', function () {
    $registry = json_decode(File::get(base_path('infrastructure/config/deployment-targets.json')), true);

    expect($registry['targets']['tits-guru']['lifecycle'])->toBe('active');
    expect($registry['targets']['staging-main']['lifecycle'])->toBe('active');

    // Nothing added in Prepare Host writes to the registry.
    foreach ([
        'infrastructure/scripts/prepare-host',
        'infrastructure/scripts/install-target-prerequisites',
        'infrastructure/scripts/install-target-database',
        'infrastructure/scripts/record-nightwatch-deployment',
    ] as $script) {
        $source = File::get(base_path($script));

        // The registry is read, never written: no redirection into it, no
        // in-place edit of it, and no temporary rewrite moved over it.
        expect($source)->not->toMatch('/(>|>>)\s*"?\$?\{?[A-Za-z_]*REGISTRY/');
        expect($source)->not->toMatch('/\b(sed\s+-i|mv|cp|install|tee)\b[^\n]*deployment-targets\.json/');
    }
});

// =============================================================================
// Recovery preparation: one optional input, never set by the ordinary workflows
// =============================================================================

it('offers recovery preparation as one optional input that the ordinary workflows never set', function () {
    $inputs = phwAction()['inputs'];

    // The action prepares a replacement host FROM a backup when told which
    // one; the ordinary workflows never say, so they keep supplying material
    // by hand exactly as before.
    expect($inputs)->toHaveKey('recovery-backup');
    expect($inputs['recovery-backup']['required'] ?? false)->toBeFalse();
    expect($inputs['recovery-backup']['default'] ?? '')->toBe('');

    foreach (['prepare-staging-host.yml', 'prepare-production-host.yml'] as $workflow) {
        $with = (array) data_get(phwPrepareStep($workflow), 'with');

        expect($with)->not->toHaveKey('recovery-backup');
        expect($with['laravel-env'] ?? null)->toBe('${{ secrets.PREPARE_LARAVEL_ENV }}');
        expect($with['rclone-config'] ?? null)->toBe('${{ secrets.PREPARE_RCLONE_CONFIG }}');
    }

    // A recovery preparation seeds exactly the offsite credential and the
    // deploy public key, and the action refuses hand-supplied material beside
    // a recovery backup before it uploads anything.
    $executable = phwExecutable(phwActionSource());

    expect($executable)
        ->toContain('Validate the recovery preparation contract')
        ->toContain('--recovery-backup "${RECOVERY_BACKUP}"');

    foreach ([
        'LARAVEL_ENV_PRESENT', 'BASIC_AUTH_PRESENT', 'TLS_CERTIFICATE_PRESENT', 'TLS_PRIVATE_KEY_PRESENT',
        'TLS_DHPARAMS_PRESENT', 'NGINX_TLS_OPTIONS_PRESENT', 'MAIL_TLS_CERTIFICATE_PRESENT', 'MAIL_TLS_PRIVATE_KEY_PRESENT',
    ] as $refused) {
        expect($executable)->toContain($refused);
    }

    // The validation runs before the material is staged on the host.
    expect(mb_strpos($executable, 'Validate the recovery preparation contract'))
        ->toBeLessThan(mb_strpos($executable, 'Prepare the host'));

    // And a recovery preparation is VERIFIED as one: the independent --verify
    // invocation carries the backup too, so the server requires the
    // offsite-write hold before this action may report the host prepared.
    // Both the apply and the verify pass it, from the same input.
    expect(substr_count($executable, 'remote_command+=(--recovery-backup "${RECOVERY_BACKUP}")'))->toBe(2);

    $verify = collect(phwAction()['runs']['steps'])->firstWhere('name', 'Verify the prepared host');

    expect($verify)->not->toBeNull();
    expect(phwExecutable((string) data_get($verify, 'run')))
        ->toContain('--verify')
        ->toContain('remote_command+=(--recovery-backup "${RECOVERY_BACKUP}")')
        ->not->toContain('--material-dir');
    expect(data_get($verify, 'env.RECOVERY_BACKUP'))->toBe('${{ inputs.recovery-backup }}');
});

// =============================================================================
// What a failed remote preparation says
// =============================================================================

/** The runner-side environment the preparation steps run in. */
function phwStepEnv(string $scratch, array $overrides = []): array
{
    return actionStepEnv($scratch, array_merge([
        'BOOTSTRAP_HOST' => '203.0.113.24',
        'BOOTSTRAP_PORT' => '22',
        'BOOTSTRAP_USER' => 'recovery',
        'DEPLOYMENT_TARGET' => 'staging-main',
        'ENVIRONMENT' => 'staging',
        'RECOVERY_BACKUP' => '20260909-113248',
        'RESTART_POSTGRESQL' => 'false',
        'RATEGURU_PRIVILEGED_PREFIX' => 'sudo -n',
        'RATEGURU_REMOTE_ROOT' => '/root/.rateguru-bootstrap-1-1',
        'RATEGURU_BOOTSTRAP_SSH_KEY_PATH' => $scratch.'/key',
        'RATEGURU_BOOTSTRAP_KNOWN_HOSTS_PATH' => $scratch.'/known_hosts',
    ], $overrides));
}

it('asks prepare-host for the PostgreSQL restart only when the operator ticked it', function (string $restart, bool $asked) {
    $scratch = restoreScratchDir();

    try {
        $result = runActionStep('.github/actions/prepare-rateguru-host/action.yml', 'Prepare the host', phwStepEnv($scratch, [
            'RECOVERY_BACKUP' => '',
            'RESTART_POSTGRESQL' => $restart,
        ]));

        expect($result['exit'])->toBe(0, $result['output']);

        $remote = File::get($scratch.'/ssh.log');
        expect($remote)->toContain('prepare-host')->toContain('--apply')->toContain('staging-main');
        expect(str_contains($remote, '--restart-postgresql'))->toBe($asked);
    } finally {
        removeScratchDir($scratch);
    }
})->with([
    'ticked' => ['true', true],
    'left off' => ['false', false],
]);

it('always prints what a failed remote preparation said and exits with its status', function () {
    $scratch = restoreScratchDir();

    try {
        $result = runActionStep('.github/actions/prepare-rateguru-host/action.yml', 'Prepare the host', phwStepEnv($scratch, [
            'RGTEST_SSH_STDOUT' => "SLICE bootstrap-services — FAIL\n  DRIFT queue:rateguru-staging-queue — the installed program does not match its source",
            'RGTEST_SSH_STDERR' => 'ERROR: install-bootstrap-services refused: 1 slice failed; nothing was rolled back',
            'RGTEST_SSH_EXIT' => '1',
        ]));

        expect($result['exit'])->toBe(1);
        expect($result['output'])
            ->toContain('SLICE bootstrap-services — FAIL')
            ->toContain('the installed program does not match its source')
            ->toContain('install-bootstrap-services refused');

        expect(File::get($scratch.'/github-output'))->toContain('failure-cause=preparation-failed');
        expect(File::get($scratch.'/github-step-summary'))
            ->toContain('Host preparation failed — preparation-failed')
            ->toContain('Preparation is convergent')
            ->toContain('infrastructure/runbooks/clean-host-recovery.md');
    } finally {
        removeScratchDir($scratch);
    }
});

it('names the GitHub value behind each refusal a recovery preparation can meet', function (string $remote, string $cause) {
    $scratch = restoreScratchDir();

    try {
        $result = runActionStep('.github/actions/prepare-rateguru-host/action.yml', 'Prepare the host', phwStepEnv($scratch, [
            'RGTEST_SSH_STDERR' => $remote,
            'RGTEST_SSH_EXIT' => '2',
        ]));

        expect($result['exit'])->toBe(2);
        expect($result['output'])->toContain($remote);
        expect(File::get($scratch.'/github-output'))->toContain("failure-cause={$cause}");
    } finally {
        removeScratchDir($scratch);
    }
})->with([
    ['ERROR: backup 20260909-113248 is not clean-host-recovery-capable: its manifest schema is 2', 'backup-not-recovery-capable'],
    ['ERROR: could not download the manifest of backup 20260909-113248 from the offsite remote', 'backup-not-found'],
    ['ERROR: the recovery material archive of backup 20260909-113248 is not acceptable for staging-main', 'recovery-material-invalid'],
    ['ERROR: seed material is missing: rclone-config — the recovery workflow supplies it', 'rclone-config-unavailable'],
    ['ERROR: the offsite-write hold /home/www/rateguru/run/offsite-write-hold is missing', 'offsite-hold-missing'],
]);

it('refuses a recovery preparation without the offsite credential by naming the secret it comes from', function () {
    $scratch = restoreScratchDir();

    try {
        $result = runActionStep('.github/actions/prepare-rateguru-host/action.yml', 'Validate the recovery preparation contract', actionStepEnv($scratch, [
            'RECOVERY_BACKUP' => '20260909-113248',
            'SEED_RCLONE_CONFIG_PRESENT' => 'false',
            'SEED_DEPLOY_AUTHORIZED_KEYS_PRESENT' => 'true',
            'LARAVEL_ENV_PRESENT' => 'false',
            'BASIC_AUTH_PRESENT' => 'false',
            'TLS_CERTIFICATE_PRESENT' => 'false',
            'TLS_PRIVATE_KEY_PRESENT' => 'false',
            'TLS_DHPARAMS_PRESENT' => 'false',
            'NGINX_TLS_OPTIONS_PRESENT' => 'false',
            'MAIL_TLS_CERTIFICATE_PRESENT' => 'false',
            'MAIL_TLS_PRIVATE_KEY_PRESENT' => 'false',
        ]));

        // The refusal an operator actually met, now saying which GitHub value
        // is missing and what kind it has to be.
        expect($result['exit'])->not->toBe(0);
        expect($result['output'])
            ->toContain('requires the rclone-config seed')
            ->toContain('RECOVERY_RCLONE_CONFIG Environment SECRET')
            ->toContain('Environment secrets')
            ->toContain('never as an Environment variable')
            ->toContain('Nothing was uploaded and nothing was changed');

        expect(File::get($scratch.'/github-output'))->toContain('failure-cause=rclone-config-unavailable');

        // Presence only: no value of any kind is read, so none can be printed.
        expect(File::get($scratch.'/ssh.log'))->toBe('');
    } finally {
        removeScratchDir($scratch);
    }
});

it('names a cause for every refusal the recovery contract makes, never an empty one', function (array $env, string $expected, string $cause) {
    $scratch = restoreScratchDir();

    try {
        $result = runActionStep('.github/actions/prepare-rateguru-host/action.yml', 'Validate the recovery preparation contract', actionStepEnv($scratch, array_merge([
            'RECOVERY_BACKUP' => '20260909-113248',
            'SEED_RCLONE_CONFIG_PRESENT' => 'true',
            'SEED_DEPLOY_AUTHORIZED_KEYS_PRESENT' => 'true',
            'LARAVEL_ENV_PRESENT' => 'false',
            'BASIC_AUTH_PRESENT' => 'false',
            'TLS_CERTIFICATE_PRESENT' => 'false',
            'TLS_PRIVATE_KEY_PRESENT' => 'false',
            'TLS_DHPARAMS_PRESENT' => 'false',
            'NGINX_TLS_OPTIONS_PRESENT' => 'false',
            'MAIL_TLS_CERTIFICATE_PRESENT' => 'false',
            'MAIL_TLS_PRIVATE_KEY_PRESENT' => 'false',
        ], $env)));

        expect($result['exit'])->not->toBe(0);
        expect($result['output'])->toContain($expected);

        // A closed word, always: the calling workflow renders its guidance
        // from this, and an empty cause would render none.
        expect(File::get($scratch.'/github-output'))->toContain("failure-cause={$cause}");
    } finally {
        removeScratchDir($scratch);
    }
})->with([
    'a backup that is not an exact timestamp' => [
        ['RECOVERY_BACKUP' => 'latest'],
        'recovery-backup must be an exact offsite backup timestamp YYYYMMDD-HHMMSS (got: latest)',
        'preparation-failed',
    ],
    'a hand-supplied environment file' => [
        ['LARAVEL_ENV_PRESENT' => 'true'],
        'laravel-env must not be supplied',
        'preparation-failed',
    ],
    'hand-supplied TLS material' => [
        ['TLS_CERTIFICATE_PRESENT' => 'true'],
        'tls-certificate must not be supplied',
        'preparation-failed',
    ],
    'no offsite credential' => [
        ['SEED_RCLONE_CONFIG_PRESENT' => 'false'],
        'RECOVERY_RCLONE_CONFIG Environment SECRET',
        'rclone-config-unavailable',
    ],
]);

it('reports no cause at all when the contract is satisfied', function () {
    $scratch = restoreScratchDir();

    try {
        $result = runActionStep('.github/actions/prepare-rateguru-host/action.yml', 'Validate the recovery preparation contract', actionStepEnv($scratch, [
            'RECOVERY_BACKUP' => '',
            'SEED_RCLONE_CONFIG_PRESENT' => 'false',
            'SEED_DEPLOY_AUTHORIZED_KEYS_PRESENT' => 'false',
            'LARAVEL_ENV_PRESENT' => 'true',
            'BASIC_AUTH_PRESENT' => 'false',
            'TLS_CERTIFICATE_PRESENT' => 'false',
            'TLS_PRIVATE_KEY_PRESENT' => 'false',
            'TLS_DHPARAMS_PRESENT' => 'false',
            'NGINX_TLS_OPTIONS_PRESENT' => 'false',
            'MAIL_TLS_CERTIFICATE_PRESENT' => 'false',
            'MAIL_TLS_PRIVATE_KEY_PRESENT' => 'false',
        ]));

        // An ordinary preparation: material comes from the inputs, and none of
        // the recovery contract applies.
        expect($result['exit'])->toBe(0, $result['output']);
        expect($result['output'])->toContain('Ordinary preparation');
        expect(File::get($scratch.'/github-output'))->toBe('');
    } finally {
        removeScratchDir($scratch);
    }
});
