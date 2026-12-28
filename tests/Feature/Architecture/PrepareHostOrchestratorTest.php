<?php

use Illuminate\Support\Facades\File;

/**
 * Prepare Host: infrastructure/scripts/prepare-host — the one authoritative
 * server-side preparation entry point, which turns a clean supported VPS into
 * infrastructure ready to host one RateGuru target.
 *
 * Every test executes the real, shipped script as a subprocess — never a
 * reimplementation — against fixture/shim children: one stub per slice that
 * logs every invocation, answers its read-only modes from a per-child
 * "compliant" toggle, converges that toggle on --apply, and records every
 * mutating invocation in a dedicated mutation log. All injected through
 * RATEGURU_PREPAREHOST_* overrides the script honors only alongside
 * RATEGURU_ALLOW_TEST_OVERRIDES=true. Nothing here touches the CI host.
 *
 * What matters architecturally: the exact slice order, the lifecycle gate
 * firing before any target-specific mutation, verify-skip-apply convergence
 * (so a second run is SKIPs rather than blind reinstallation), bootstrap-host
 * being reused rather than decomposed, and the complete absence of deploy,
 * migration, restore and secret-generation behaviour.
 */

// =============================================================================
// Harness
// =============================================================================

function prepScript(): string
{
    return base_path('infrastructure/scripts/prepare-host');
}

function prepSource(): string
{
    return File::get(prepScript());
}

function prepScratchDir(): string
{
    $dir = sys_get_temp_dir().'/prepare-host-'.uniqid('', true).'-'.getmypid();

    foreach (['', '/bin', '/log', '/toggles'] as $sub) {
        expect(@mkdir($dir.$sub, 0o755, true))->toBeTrue("could not create scratch directory: {$dir}{$sub}");
    }

    return $dir;
}

/**
 * A registry fixture for the lifecycle gate.
 *
 * The committed registry supplies the SHAPE — every field the real `targets`
 * validator demands, without this file having to restate a schema it does not
 * own — but the fixture then states the two facts these tests are about
 * outright: one active target and one planned one. Flipping a lifecycle in the
 * committed registry therefore cannot change what the tests below mean, which a
 * verbatim copy would not have achieved.
 *
 * The separate test at the end of this file is what asserts the real registry
 * still gives those two targets those two lifecycles.
 */
function prepRegistryFixture(string $scratch): string
{
    $registry = json_decode(File::get(base_path('infrastructure/config/deployment-targets.json')), true);

    foreach (['staging-main' => 'active', 'tits-guru' => 'planned'] as $target => $lifecycle) {
        // toHaveKey's second argument is an expected VALUE, not a message, so
        // the diagnostic lives here: the fixture borrows the committed
        // registry's shape and needs both entries to exist to borrow it from.
        expect($registry['targets'])->toHaveKey($target);

        $registry['targets'][$target]['lifecycle'] = $lifecycle;
    }

    $path = $scratch.'/deployment-targets.json';

    file_put_contents($path, json_encode($registry, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));

    return $path;
}

function prepCleanup(string $dir): void
{
    exec('rm -rf '.escapeshellarg($dir));
}

/**
 * @param  list<string>  $arguments
 * @param  array<string, string>  $env
 * @return array{0: int, 1: string}
 */
function prepRun(array $arguments, array $env): array
{
    $descriptors = [1 => ['pipe', 'w'], 2 => ['redirect', 1]];
    $process = proc_open(
        array_merge(['bash', prepScript()], $arguments),
        $descriptors,
        $pipes,
        null,
        $env,
    );

    expect($process)->not->toBeFalse('could not start prepare-host subprocess');

    $output = stream_get_contents($pipes[1]);
    fclose($pipes[1]);

    return [proc_close($process), $output];
}

function prepWriteStub(string $path, string $content): void
{
    file_put_contents($path, $content);
    chmod($path, 0o755);
}

/** @return list<string> */
function prepLog(string $scratch, string $name): array
{
    $path = $scratch.'/log/'.$name.'.log';

    if (! is_file($path)) {
        return [];
    }

    return array_values(array_filter(explode("\n", trim((string) file_get_contents($path)))));
}

/**
 * One stub per child. Read-only modes answer from the "<slice>-compliant"
 * toggle and print a child-shaped SUMMARY the orchestrator excerpts; --apply
 * logs a mutation and converges the toggle unless a failure toggle is set.
 *
 * The prerequisite installer is one binary serving two slices, exactly as it
 * is in production, so the stub keys its toggle off the --scope it was given —
 * which is also how these tests prove the two scopes really are ordered around
 * the bootstrap slice.
 */
function prepWriteChildStubs(string $scratch): void
{
    // The one child whose REAL implementation reaches install-target-operations,
    // which takes the two data-operation locks itself. Under
    // STUB_REACQUIRE_LOCKS it does the same thing on fresh descriptors, which is
    // the exact shape that deadlocks if the orchestrator above it is holding
    // them: flock treats independently opened descriptors independently, even
    // inside one process tree.
    prepWriteStub($scratch.'/bin/lock-taker', <<<'STUB'
        #!/bin/bash
        # Numbered descriptors, not {fd}>: these stubs run under /bin/bash,
        # which on the macOS development machines is 3.2 and has no
        # varname-redirection.
        for prefix in restore-target recover-host; do
            lock="${STUB_LOCK_ROOT}/${prefix}-${STUB_LOCK_NAMESPACE}.lock"
            [[ -e "${lock}" ]] || touch "${lock}"
            exec 7>>"${lock}"
            if flock -n 7; then
                echo "${prefix} acquired" >> "${STUB_LOG}/locks.log"
            else
                echo "${prefix} DENIED" >> "${STUB_LOG}/locks.log"
            fi
            exec 7>&-
        done
        STUB);

    prepWriteStub($scratch.'/bin/prerequisites', <<<'STUB'
        #!/bin/bash
        printf 'prerequisites %s\n' "$*" >> "${STUB_LOG}/children.log"
        scope=host
        case "$*" in *"--scope target"*) scope=target ;; esac
        key="prerequisites-${scope}"
        # What the material directory held when this child ran, and whether
        # the host-global offsite-write hold already existed: a recovery
        # preparation places it between the host and target slices.
        material=""
        args=("$@")
        for i in "${!args[@]}"; do
            if [[ "${args[$i]}" == --material-dir ]]; then
                material="${args[$((i + 1))]}"
            fi
        done
        if [[ -n "${material}" ]]; then
            printf '%s %s: %s\n' "${key}" "${material}" "$(ls "${material}" | tr '\n' ' ')" >> "${STUB_LOG}/material-seen.log"
        fi
        case "$*" in
            *--apply*)
                printf '%s %s\n' "${key}" "$*" >> "${STUB_LOG}/mutations.log"
                if [[ -e "${STUB_LOCK_ROOT}/offsite-write-hold" ]]; then
                    printf '%s hold-present\n' "${key}" >> "${STUB_LOG}/hold-seen.log"
                else
                    printf '%s hold-absent\n' "${key}" >> "${STUB_LOG}/hold-seen.log"
                fi
                # Simulates the hold vanishing between the slice that placed
                # it and the end of the run.
                if [[ "${key}" == prerequisites-target ]] && [[ -e "${STUB_TOGGLES}/remove-hold-after-target" ]]; then
                    rm -f "${STUB_LOCK_ROOT}/offsite-write-hold"
                fi
                if [[ -e "${STUB_TOGGLES}/${key}-apply-fail" ]]; then
                    echo "ERROR: external prerequisite tls-private-key: already present and DIFFERS from the supplied material"
                    exit 1
                fi
                touch "${STUB_TOGGLES}/${key}-compliant"
                echo "${key} apply done"
                exit 0
                ;;
            *--check*)
                # The material-aware mode: satisfied only when the destination
                # holds what the run supplied. A conflict toggle makes it
                # refuse even though the material-blind verify would pass.
                if [[ -e "${STUB_TOGGLES}/${key}-material-conflict" ]]; then
                    echo "SUMMARY"
                    echo "conflicts 1"
                    exit 1
                fi
                if [[ -e "${STUB_TOGGLES}/${key}-compliant" ]]; then
                    echo "SUMMARY"
                    echo "${key} CONTRACT: SATISFIED"
                    exit 0
                fi
                echo "SUMMARY"
                echo "${key} CONTRACT: NOT SATISFIED"
                exit 1
                ;;
            *)
                if [[ -e "${STUB_TOGGLES}/${key}-compliant" ]]; then
                    echo "SUMMARY"
                    echo "${key} CONTRACT: SATISFIED"
                    exit 0
                fi
                echo "SUMMARY"
                echo "${key} CONTRACT: NOT SATISFIED"
                exit 1
                ;;
        esac
        STUB);

    // The recovery-material helper: records its arguments, the output
    // directory it was given and that directory's mode, then fills it the way
    // the real helper does — or refuses, on a toggle, the way the real one
    // refuses a backup that is not recovery-capable.
    prepWriteStub($scratch.'/bin/fetch', <<<'STUB'
        #!/bin/bash
        printf 'fetch %s\n' "$*" >> "${STUB_LOG}/children.log"
        out=""
        seed=""
        while [[ $# -gt 0 ]]; do
            case "$1" in
                --output-dir) out="$2"; shift 2 ;;
                --seed-dir) seed="$2"; shift 2 ;;
                *) shift ;;
            esac
        done
        printf '%s\n' "${out}" > "${STUB_LOG}/fetch-output-dir"
        if [[ -n "$(ls -A "${STUB_OUTBOUND_HOLD_DIR}" 2>/dev/null)" ]]; then
            printf 'fetch outbound-held\n' >> "${STUB_LOG}/outbound-hold-seen.log"
        else
            printf 'fetch outbound-open\n' >> "${STUB_LOG}/outbound-hold-seen.log"
        fi
        printf '%s\n' "${seed}" > "${STUB_LOG}/fetch-seed-dir"
        # GNU stat on Linux, BSD stat where GNU syntax is unsupported.
        { stat -c '%a' "${out}" 2>/dev/null || stat -f '%Lp' "${out}"; } > "${STUB_LOG}/fetch-output-mode"
        if [[ -e "${STUB_TOGGLES}/fetch-fail" ]]; then
            echo "ERROR: backup 20260115-023000 is not clean-host-recovery-capable (stub)"
            exit 1
        fi
        for name in laravel-env basic-auth tls-certificate tls-private-key tls-dhparams nginx-tls-options mail-tls-certificate mail-tls-private-key deploy-authorized-keys rclone-config; do
            printf 'stub material\n' > "${out}/${name}"
        done
        echo "recovery material staged for staging-main from offsite backup (stub)"
        STUB);

    // The host's Nginx: converged unless a test says otherwise, so the
    // orders below are the other slices' alone; its own place is tested
    // where it is made to need an apply.
    prepWriteStub($scratch.'/bin/host-nginx', <<<'STUB'
        #!/bin/bash
        printf 'host-nginx %s\n' "$*" >> "${STUB_LOG}/children.log"
        case "$*" in
            *--apply*)
                printf 'host-nginx %s\n' "$*" >> "${STUB_LOG}/mutations.log"
                if [[ -e "${STUB_TOGGLES}/host-nginx-apply-fail" ]]; then
                    echo "ERROR: host-nginx simulated apply failure"
                    exit 1
                fi
                rm -f "${STUB_TOGGLES}/host-nginx-not-converged"
                echo "HOST_NGINX nginx.org 1.30.9-1~jammy"
                exit 0
                ;;
            *)
                if [[ -e "${STUB_TOGGLES}/host-nginx-not-converged" ]]; then
                    echo "SUMMARY: pass=19 fail=1 drift=0 warn=0"
                    echo "HOST_NGINX not converged"
                    exit 1
                fi
                echo "SUMMARY: pass=20 fail=0 drift=0 warn=0"
                echo "HOST_NGINX nginx.org 1.30.9-1~jammy"
                exit 0
                ;;
        esac
        STUB);

    foreach (['runtime', 'bootstrap', 'database', 'live-updates'] as $child) {
        prepWriteStub($scratch.'/bin/'.$child, <<<'STUB'
            #!/bin/bash
            me="$(basename "$0")"
            printf '%s %s\n' "${me}" "$*" >> "${STUB_LOG}/children.log"
            # bootstrap's real counterpart reaches install-target-operations,
            # which takes the two data-operation locks itself.
            if [[ "${me}" == bootstrap ]] && [[ -n "${STUB_REACQUIRE_LOCKS:-}" ]]; then
                "${STUB_LOCK_TAKER}"
            fi
            case "$*" in
                *--apply*)
                    printf '%s %s\n' "${me}" "$*" >> "${STUB_LOG}/mutations.log"
                    # Whether a recovery outbound hold already stood when this
                    # child ran: bootstrap installs the mail gateway.
                    if [[ -n "$(ls -A "${STUB_OUTBOUND_HOLD_DIR}" 2>/dev/null)" ]]; then
                        printf '%s outbound-held\n' "${me}" >> "${STUB_LOG}/outbound-hold-seen.log"
                    else
                        printf '%s outbound-open\n' "${me}" >> "${STUB_LOG}/outbound-hold-seen.log"
                    fi
                    if [[ -e "${STUB_TOGGLES}/${me}-apply-fail" ]]; then
                        echo "ERROR: ${me} simulated apply failure"
                        exit 1
                    fi
                    # A PostgreSQL restart waiting is gone after an apply that
                    # was given consent to it.
                    [[ "$*" != *--restart-postgresql* ]] || rm -f "${STUB_TOGGLES}/${me}-restart-pending"
                    if [[ ! -e "${STUB_TOGGLES}/${me}-apply-no-converge" ]]; then
                        touch "${STUB_TOGGLES}/${me}-compliant"
                    fi
                    # bootstrap-host lays out the operational run root; the
                    # offsite-write hold a recovery preparation places lives
                    # there, so the stub creates it exactly when bootstrap
                    # converges.
                    if [[ "${me}" == bootstrap ]]; then
                        mkdir -p "${STUB_LOCK_ROOT}"
                    fi
                    echo "${me} apply done"
                    exit 0
                    ;;
                *)
                    if [[ -e "${STUB_TOGGLES}/${me}-readonly-exit-130" ]]; then
                        exit 130
                    fi
                    # A PostgreSQL restart waiting: drift once consent is
                    # given, a warning in a passing report otherwise — the
                    # host bootstrap's report line, the database installer's
                    # log line.
                    if [[ -e "${STUB_TOGGLES}/${me}-restart-pending" && "$*" == *--restart-postgresql* ]]; then
                        echo "SUMMARY"
                        echo "${me} CONTRACT: NOT SATISFIED"
                        exit 1
                    fi
                    if [[ -e "${STUB_TOGGLES}/${me}-compliant" ]]; then
                        if [[ -e "${STUB_TOGGLES}/${me}-restart-pending" ]]; then
                            if [[ "${me}" == database ]]; then
                                echo "[2026-12-19T00:00:00Z] WARN: rateguru_staging_app cannot read the statement statistics (pg_stat_statements) in rateguru_staging yet: PostgreSQL waits for a restart to apply shared_preload_libraries — run Prepare with restart_postgresql"
                            else
                                echo "    WARN     config-test:postgresql — PostgreSQL waits for a restart to apply: shared_preload_libraries — run Prepare with restart_postgresql"
                            fi
                        fi
                        echo "SUMMARY"
                        echo "${me} CONTRACT: SATISFIED"
                        exit 0
                    fi
                    echo "SUMMARY"
                    echo "${me} CONTRACT: NOT SATISFIED"
                    exit 1
                    ;;
            esac
            STUB);
    }
}

/**
 * @param  array<string, mixed>  $options
 * @return array<string, string>
 */
function prepFixture(string $scratch, array $options = []): array
{
    prepWriteChildStubs($scratch);

    if (! is_dir($scratch.'/root-home')) {
        expect(@mkdir($scratch.'/root-home', 0o700, true))->toBeTrue("could not create {$scratch}/root-home");
    }

    foreach ($options['compliant'] ?? [] as $slice) {
        touch($scratch.'/toggles/'.$slice.'-compliant');
    }

    return array_merge([
        'PATH' => getenv('PATH') ?: '/usr/bin:/bin',
        'HOME' => getenv('HOME') ?: '/tmp',
        'RATEGURU_ALLOW_TEST_OVERRIDES' => 'true',
        'RATEGURU_PREPAREHOST_EUID' => $options['euid'] ?? '0',
        // The real `targets` CLI — it is the authoritative reader and the thing
        // whose behaviour matters — pointed at a registry fixture inside the
        // scratch tree. Both are named explicitly, so a run can never pick up
        // an installed runtime registry, and an edit to the committed one
        // cannot silently change what these tests mean.
        'RATEGURU_PREPAREHOST_TARGETS_CLI_BIN' => $options['targets_cli']
            ?? base_path('infrastructure/scripts/targets'),
        'RATEGURU_PREPAREHOST_SOURCE_REGISTRY' => $options['registry']
            ?? prepRegistryFixture($scratch),
        'RATEGURU_PREPAREHOST_RUNTIME_INSTALLER_BIN' => $scratch.'/bin/runtime',
        'RATEGURU_PREPAREHOST_HOST_NGINX_INSTALLER_BIN' => $scratch.'/bin/host-nginx',
        'RATEGURU_PREPAREHOST_PREREQUISITES_INSTALLER_BIN' => $scratch.'/bin/prerequisites',
        'RATEGURU_PREPAREHOST_BOOTSTRAP_HOST_BIN' => $scratch.'/bin/bootstrap',
        'RATEGURU_PREPAREHOST_DATABASE_INSTALLER_BIN' => $scratch.'/bin/database',
        'RATEGURU_PREPAREHOST_LIVE_UPDATES_INSTALLER_BIN' => $scratch.'/bin/live-updates',
        'RATEGURU_PREPAREHOST_RECOVERY_MATERIAL_BIN' => $scratch.'/bin/fetch',
        // Where a recovery preparation stages the effective material: root's
        // home on a real host, a scratch directory here.
        'RATEGURU_PREPAREHOST_RECOVERY_MATERIAL_PARENT' => $scratch.'/root-home',
        // The run root the data-operation guards live under. Pointed inside
        // the scratch tree so a test can plant one without touching the host.
        'RATEGURU_PREPAREHOST_RUN_ROOT' => $scratch.'/run',
        // Where a recovery preparation places the recovery outbound hold, and
        // the owner it is judged against: the gateway's state directory and
        // root on a host, the scratch tree and this test's user here.
        'RATEGURU_PREPAREHOST_RECOVERY_OUTBOUND_HOLD_DIR' => recoveryOutboundHoldDir($scratch),
        'RATEGURU_PREPAREHOST_RECOVERY_OUTBOUND_HOLD_OWNER' => trim((string) shell_exec('id -un')),
        'STUB_OUTBOUND_HOLD_DIR' => recoveryOutboundHoldDir($scratch),
        'STUB_LOG' => $scratch.'/log',
        'STUB_TOGGLES' => $scratch.'/toggles',
        'STUB_LOCK_TAKER' => $scratch.'/bin/lock-taker',
        'STUB_LOCK_ROOT' => $scratch.'/run',
        'STUB_LOCK_NAMESPACE' => 'staging',
    ], $options['env'] ?? []);
}

/**
 * Plants one data-operation guard for staging-main under the scratch run root,
 * in the shape the operation that owns it actually writes.
 */
function prepPlantGuard(string $scratch, string $namespace, string $name, array $document = []): string
{
    $dir = $scratch.'/run/'.$namespace.'/staging-main';
    expect(@mkdir($dir, 0o700, true))->toBeTrue("could not create {$dir}");

    $path = $dir.'/'.$name;

    file_put_contents($path, json_encode(array_merge([
        'operation' => '20260115-041233-9be21c',
        'target' => 'staging-main',
        'status' => 'awaiting-code',
    ], $document), JSON_PRETTY_PRINT));

    return $path;
}

/** Every slice compliant — an already prepared host. */
function prepPreparedFixture(string $scratch): array
{
    return prepFixture($scratch, [
        'compliant' => [
            'runtime',
            'prerequisites-host',
            'bootstrap',
            'prerequisites-target',
            'database',
            'live-updates',
        ],
    ]);
}

// =============================================================================
// Shipping and CLI contract
// =============================================================================

it('ships prepare-host as an executable script in the infrastructure bundle', function () {
    expect(File::exists(prepScript()))->toBeTrue();
    expect(is_executable(prepScript()))->toBeTrue('prepare-host must be executable');
    expect(prepSource())->toStartWith("#!/usr/bin/env bash\n");
});

it('requires --target in every mode', function () {
    $scratch = prepScratchDir();

    try {
        foreach (['--check', '--apply', '--verify'] as $mode) {
            [$exit, $output] = prepRun([$mode], prepFixture($scratch));

            expect($exit)->toBe(1, "{$mode} without --target must fail");
            expect($output)->toContain('--target is required');
        }
    } finally {
        prepCleanup($scratch);
    }
});

it('requires exactly one mode and rejects unknown arguments', function () {
    $scratch = prepScratchDir();

    try {
        $env = prepFixture($scratch);

        [$exit, $output] = prepRun(['--target', 'staging-main'], $env);
        expect($exit)->toBe(1);
        expect($output)->toContain('one of --check, --apply or --verify is required');

        [$exit, $output] = prepRun(['--check', '--apply', '--target', 'staging-main'], $env);
        expect($exit)->toBe(1);
        expect($output)->toContain('mode given more than once');

        [$exit, $output] = prepRun(['--apply', '--target', 'staging-main', '--force'], $env);
        expect($exit)->toBe(1);
        expect($output)->toContain('unknown argument: --force');
    } finally {
        prepCleanup($scratch);
    }
});

it('has no --force, --skip or --continue-on-error escape hatch', function () {
    $source = prepSource();

    foreach (['--force', '--skip', '--continue-on-error'] as $flag) {
        expect($source)->not->toMatch('/^\s*'.preg_quote($flag, '/').'\)/m',
            "prepare-host must not accept {$flag}");
    }
});

it('requires root in every mode', function () {
    $scratch = prepScratchDir();

    try {
        foreach (['--check', '--apply', '--verify'] as $mode) {
            [$exit, $output] = prepRun(
                [$mode, '--target', 'staging-main'],
                prepFixture($scratch, ['euid' => '1000']),
            );

            expect($exit)->toBe(1);
            expect($output)->toContain('must run as root');
        }

        expect(prepLog($scratch, 'children'))->toBe([], 'no child may run for a non-root caller');
    } finally {
        prepCleanup($scratch);
    }
});

// =============================================================================
// Target lifecycle — the gate that keeps production unprovisioned
// =============================================================================

it('refuses a lifecycle=planned target before any child runs', function () {
    $scratch = prepScratchDir();

    try {
        [$exit, $output] = prepRun(
            ['--apply', '--target', 'tits-guru'],
            prepFixture($scratch),
        );

        expect($exit)->toBe(1);
        expect($output)->toContain('lifecycle=planned, not active');

        // The whole point: nothing ran at all, so no host-global bootstrap
        // could have provisioned a planned production target as a side effect.
        expect(prepLog($scratch, 'children'))->toBe([]);
        expect(prepLog($scratch, 'mutations'))->toBe([]);
    } finally {
        prepCleanup($scratch);
    }
});

it('refuses an unknown target before any child runs', function () {
    $scratch = prepScratchDir();

    try {
        [$exit, $output] = prepRun(
            ['--apply', '--target', 'not-a-real-target'],
            prepFixture($scratch),
        );

        expect($exit)->toBe(1);
        expect($output)->toContain('unknown or unusable target: not-a-real-target');
        expect(prepLog($scratch, 'mutations'))->toBe([]);
    } finally {
        prepCleanup($scratch);
    }
});

it('accepts the lifecycle=active staging target', function () {
    $scratch = prepScratchDir();

    try {
        [$exit, $output] = prepRun(
            ['--verify', '--target', 'staging-main'],
            prepPreparedFixture($scratch),
        );

        expect($exit)->toBe(0);
        expect($output)->toContain('Target staging-main: lifecycle=active');
        expect($output)->toContain('TARGET PREPARED: YES');
    } finally {
        prepCleanup($scratch);
    }
});

it('rejects a malformed target ID without consulting the registry', function () {
    $scratch = prepScratchDir();

    try {
        [$exit, $output] = prepRun(
            ['--apply', '--target', 'Staging Main; rm -rf /'],
            prepFixture($scratch),
        );

        expect($exit)->toBe(1);
        expect($output)->toContain('invalid target ID');
        expect(prepLog($scratch, 'mutations'))->toBe([]);
    } finally {
        prepCleanup($scratch);
    }
});

// =============================================================================
// Slice order and reuse of bootstrap-host
// =============================================================================

it('runs the slices in the only order that can succeed on a clean host', function () {
    $scratch = prepScratchDir();

    try {
        [$exit] = prepRun(['--apply', '--target', 'staging-main'], prepFixture($scratch));

        expect($exit)->toBe(0);

        $mutations = prepLog($scratch, 'mutations');
        $order = array_map(
            static fn (string $line): string => explode(' ', $line)[0],
            $mutations,
        );

        // Host-scope material before bootstrap, because install-bootstrap-services fails closed
        // without it; target-scope material after, because its parent
        // directories and owning accounts are created by install-bootstrap-host-layout; the
        // database after that, because it needs both PostgreSQL and the
        // credentials inside shared/.env; the live-updates service last, because
        // the keys it knows a site by are derived from that same file.
        expect($order)->toBe([
            'runtime',
            'prerequisites-host',
            'bootstrap',
            'prerequisites-target',
            'database',
            'live-updates',
        ]);
    } finally {
        prepCleanup($scratch);
    }
});

it('reuses bootstrap-host rather than duplicating its slices', function () {
    $source = prepSource();

    // The bootstrap pipeline is invoked, not reimplemented. The children
    // prepare-host resolves are exactly the ones it declares — bootstrap-host
    // among them — and never 5.3's, 5.4's or the preflight's own installers,
    // which stay bootstrap-host's to sequence. (The header prose names them to
    // explain the ordering; only the resolved binaries are asserted here.)
    preg_match_all('/^([A-Z_]+_BIN)="\$\(gated_default \S+ "\$\{SCRIPT_DIR\}\/([a-z-]+)"\)"/m', $source, $matches);

    expect($matches[2])->toBe([
        'install-bootstrap-runtime',
        'install-host-nginx',
        'install-target-prerequisites',
        'bootstrap-host',
        'install-target-database',
        'install-live-updates',
        'targets',
        'fetch-recovery-material',
    ]);

    $scratch = prepScratchDir();

    try {
        prepRun(['--apply', '--target', 'staging-main'], prepFixture($scratch));

        $bootstrapCalls = array_values(array_filter(
            prepLog($scratch, 'children'),
            static fn (string $line): bool => str_starts_with($line, 'bootstrap '),
        ));

        // Exactly the child's own modes, never a per-slice flag of its own.
        foreach ($bootstrapCalls as $call) {
            expect($call)->toMatch('/^bootstrap --(verify|apply)$/');
        }

        expect($bootstrapCalls)->not->toBeEmpty();
    } finally {
        prepCleanup($scratch);
    }
});

it('converges host-global infrastructure for staging without touching a planned production target', function () {
    // Why this matters now: the shared production namespace
    // /home/www/rateguru/production is host-global, so converging it happens
    // inside bootstrap-host — which on this shared VPS is reached by preparing
    // the STAGING host, because staging-main is what binds the bootstrap
    // credential here. An operator therefore fixes a directory named
    // "production" by running "Prepare staging host", and the thing that makes
    // that safe is that every target-specific slice stays staging's.
    $scratch = prepScratchDir();

    try {
        prepRun(['--apply', '--target', 'staging-main'], prepFixture($scratch));

        $children = prepLog($scratch, 'children');
        $mutations = prepLog($scratch, 'mutations');

        // The host-global bootstrap ran, and ran host-global: no target.
        expect(collect($children)->filter(fn (string $c): bool => str_starts_with($c, 'bootstrap ')))
            ->not->toBeEmpty('the host-global bootstrap must run');
        expect(collect($children)->filter(fn (string $c): bool => str_starts_with($c, 'bootstrap ') && str_contains($c, '--target')))
            ->toBeEmpty('bootstrap-host is host-global and takes no target');

        // And nothing anywhere in this run mentions the planned production
        // target. No identity, no environment file, no database, no deploy
        // authorization, no activation — preparing a host is not provisioning
        // the targets that will one day live on it.
        foreach ([$children, $mutations] as $log) {
            foreach ($log as $line) {
                expect($line)->not->toContain('tits-guru');
            }
        }

        // Every target-scoped child that did run, ran for staging.
        foreach ($children as $line) {
            if (str_contains($line, '--target')) {
                expect($line)->toContain('--target staging-main');
            }
        }
    } finally {
        prepCleanup($scratch);
    }
});

it('passes --target only to the target-aware children, never to the host-global ones', function () {
    $scratch = prepScratchDir();

    try {
        prepRun(['--apply', '--target', 'staging-main'], prepFixture($scratch));

        foreach (prepLog($scratch, 'children') as $call) {
            if (preg_match('/^(bootstrap|runtime|host-nginx|live-updates) /', $call) === 1) {
                // Host-global children take no target: a host is
                // bootstrapped once, runs one Nginx and one live-updates
                // service, and can carry several targets.
                expect($call)->not->toContain('--target');

                continue;
            }

            expect($call)->toContain('--target staging-main');
        }
    } finally {
        prepCleanup($scratch);
    }
});

it('hands --restart-postgresql to the host bootstrap alone, for its verify and its apply, and takes it with --apply only', function () {
    $scratch = prepScratchDir();

    try {
        $env = prepFixture($scratch, ['compliant' => ['runtime', 'prerequisites-host', 'bootstrap', 'prerequisites-target', 'database', 'live-updates']]);
        touch($scratch.'/toggles/bootstrap-restart-pending');
        touch($scratch.'/toggles/database-restart-pending');

        // Without consent every slice is satisfied and skipped, and both
        // warnings are shown, not left inside the skipped slices' reports.
        [$exit, $output] = prepRun(['--apply', '--target', 'staging-main'], $env);

        expect($exit)->toBe(0, $output);
        expect(prepLog($scratch, 'mutations'))->toBe([]);
        expect($output)
            ->toContain('    WARN     config-test:postgresql — PostgreSQL waits for a restart to apply: shared_preload_libraries — run Prepare with restart_postgresql')
            ->toContain('    [2026-12-19T00:00:00Z] WARN: rateguru_staging_app cannot read the statement statistics (pg_stat_statements) in rateguru_staging yet');

        // With it, the host bootstrap's verify sees the consent, finds the
        // restart to converge, and its apply carries the consent too.
        file_put_contents($scratch.'/log/children.log', '');

        [$exit, $output] = prepRun(['--apply', '--target', 'staging-main', '--restart-postgresql'], $env);

        expect($exit)->toBe(0, $output);
        expect(prepLog($scratch, 'mutations'))->toBe(['bootstrap --apply --restart-postgresql']);

        foreach (prepLog($scratch, 'children') as $call) {
            if (str_starts_with($call, 'bootstrap ')) {
                expect($call)->toEndWith('--restart-postgresql');
            } else {
                expect($call)->not->toContain('--restart-postgresql');
            }
        }

        // And as the workflow runs it, with supplied material: the material
        // turns the prerequisite slices' gate into the material-aware --check,
        // while the host bootstrap keeps gating on --verify — given the
        // consent, so a restart and nothing else still to do is applied, not
        // skipped.
        touch($scratch.'/toggles/bootstrap-restart-pending');
        file_put_contents($scratch.'/log/children.log', '');
        file_put_contents($scratch.'/log/mutations.log', '');

        [$exit, $output] = prepRun(['--apply', '--target', 'staging-main', '--material-dir', '/root/material', '--restart-postgresql'], $env);

        expect($exit)->toBe(0, $output);
        expect(prepLog($scratch, 'mutations'))->toBe(['bootstrap --apply --restart-postgresql']);
        expect(prepLog($scratch, 'children'))
            ->toContain('bootstrap --verify --restart-postgresql')
            ->toContain('prerequisites --check --target staging-main --scope host --material-dir /root/material');

        foreach (['--check', '--verify'] as $mode) {
            [$exit, $output] = prepRun([$mode, '--target', 'staging-main', '--restart-postgresql'], $env);
            expect($exit)->toBe(1, $output);
            expect($output)->toContain('--restart-postgresql goes with --apply alone');
        }
    } finally {
        prepCleanup($scratch);
    }
});

// =============================================================================
// Convergence — verify, skip, apply
// =============================================================================

it('skips a slice whose own verify already passes instead of reapplying it', function () {
    $scratch = prepScratchDir();

    try {
        [$exit, $output] = prepRun(
            ['--apply', '--target', 'staging-main'],
            prepFixture($scratch, ['compliant' => ['runtime', 'prerequisites-host', 'bootstrap']]),
        );

        expect($exit)->toBe(0);
        expect($output)->toContain('SKIP — already satisfied');

        // Only the two genuinely unsatisfied slices mutated anything.
        $order = array_map(
            static fn (string $line): string => explode(' ', $line)[0],
            prepLog($scratch, 'mutations'),
        );

        expect($order)->toBe(['prerequisites-target', 'database', 'live-updates']);
    } finally {
        prepCleanup($scratch);
    }
});

it('surfaces conflicting material on a prepared host instead of skipping past it', function () {
    $scratch = prepScratchDir();

    try {
        $env = prepPreparedFixture($scratch);

        // The host is fully prepared and its material-blind verify passes, but
        // the operator supplied a rotated secret. Preparation must report the
        // conflict, not quietly succeed.
        touch($scratch.'/toggles/prerequisites-host-material-conflict');
        touch($scratch.'/toggles/prerequisites-host-apply-fail');

        [$exit, $output] = prepRun(
            ['--apply', '--target', 'staging-main', '--material-dir', '/root/material'],
            $env,
        );

        expect($exit)->toBe(1);
        expect($output)->toContain('DIFFERS from the supplied material');
        expect($output)->toContain('resume at slice host-prerequisites');
    } finally {
        prepCleanup($scratch);
    }
});

it('converges the host\'s Nginx after the base runtime and before any slice that writes a site', function () {
    $scratch = prepScratchDir();

    try {
        $env = prepFixture($scratch);
        touch($scratch.'/toggles/host-nginx-not-converged');

        [$exit, $output] = prepRun(['--apply', '--target', 'staging-main'], $env);

        $order = array_map(static fn (string $line): string => strtok($line, ' '), prepLog($scratch, 'mutations'));

        expect($exit)->toBe(0, $output)
            ->and(array_slice($order, 0, 3))->toBe(['runtime', 'host-nginx', 'prerequisites-host'])
            ->and(prepLog($scratch, 'mutations'))->toContain('host-nginx --apply');

        // Its failure stops the preparation before any site is written.
        prepCleanup($scratch);
        $scratch = prepScratchDir();
        $env = prepFixture($scratch);
        touch($scratch.'/toggles/host-nginx-not-converged');
        touch($scratch.'/toggles/host-nginx-apply-fail');

        [$exit] = prepRun(['--apply', '--target', 'staging-main'], $env);

        expect($exit)->not->toBe(0)
            ->and(array_map(static fn (string $line): string => strtok($line, ' '), prepLog($scratch, 'mutations')))->toBe(['runtime', 'host-nginx']);
    } finally {
        prepCleanup($scratch);
    }
});

it('is idempotent: a second run on a prepared host mutates nothing at all', function () {
    $scratch = prepScratchDir();

    try {
        $env = prepFixture($scratch);

        [$firstExit] = prepRun(['--apply', '--target', 'staging-main'], $env);
        expect($firstExit)->toBe(0);
        expect(prepLog($scratch, 'mutations'))->toHaveCount(6);

        // The convergence the whole safe-to-press-twice contract rests on.
        @unlink($scratch.'/log/mutations.log');

        [$secondExit, $secondOutput] = prepRun(['--apply', '--target', 'staging-main'], $env);

        expect($secondExit)->toBe(0);
        expect(prepLog($scratch, 'mutations'))->toBe([],
            'a second prepare run must reinstall nothing');
        // Every slice, the host's Nginx among them, which the first run found
        // converged already.
        expect(substr_count($secondOutput, 'SKIP — already satisfied'))->toBe(7);
        expect($secondOutput)->toContain('TARGET PREPARED: YES');
    } finally {
        prepCleanup($scratch);
    }
});

it('stops at the first failing slice and never reaches later ones', function () {
    $scratch = prepScratchDir();

    try {
        $env = prepFixture($scratch);
        touch($scratch.'/toggles/prerequisites-host-apply-fail');

        [$exit, $output] = prepRun(['--apply', '--target', 'staging-main'], $env);

        expect($exit)->toBe(1);
        expect($output)->toContain('re-run prepare-host --apply to resume at slice host-prerequisites');

        $order = array_map(
            static fn (string $line): string => explode(' ', $line)[0],
            prepLog($scratch, 'mutations'),
        );

        // The runtime slice converged and stays converged; bootstrap, the
        // target material and the database were never touched.
        expect($order)->toBe(['runtime', 'prerequisites-host']);
    } finally {
        prepCleanup($scratch);
    }
});

it('fails when a child apply reports success but its own verify still does not pass', function () {
    $scratch = prepScratchDir();

    try {
        $env = prepFixture($scratch);
        touch($scratch.'/toggles/database-apply-no-converge');

        [$exit, $output] = prepRun(['--apply', '--target', 'staging-main'], $env);

        expect($exit)->toBe(1);
        expect($output)->toContain('slice database post-apply verification failed');
    } finally {
        prepCleanup($scratch);
    }
});

it('propagates an abnormal child status verbatim and never escalates it into an apply', function () {
    $scratch = prepScratchDir();

    try {
        $env = prepFixture($scratch, ['compliant' => ['runtime', 'prerequisites-host']]);
        touch($scratch.'/toggles/bootstrap-readonly-exit-130');

        [$exit, $output] = prepRun(['--apply', '--target', 'staging-main'], $env);

        expect($exit)->toBe(130, 'a signal-derived child status must survive');
        expect($output)->toContain('slice bootstrap pre-apply verification failed');
        expect(prepLog($scratch, 'mutations'))->toBe([],
            'an interrupted verification must never trigger a child apply');
    } finally {
        prepCleanup($scratch);
    }
});

// =============================================================================
// Read-only modes really are read-only
// =============================================================================

it('uses the material-aware check as the pre-apply gate for the prerequisite slices', function () {
    $scratch = prepScratchDir();

    try {
        // A prerequisite slice's --verify is deliberately material-blind, so
        // skipping on it would let a re-run whose supplied material CONFLICTS
        // with the host sail past the one diagnostic that exists to catch it.
        prepRun(
            ['--apply', '--target', 'staging-main', '--material-dir', '/root/material'],
            prepPreparedFixture($scratch),
        );

        $prerequisiteChecks = array_values(array_filter(
            prepLog($scratch, 'children'),
            static fn (string $line): bool => str_starts_with($line, 'prerequisites '),
        ));

        expect($prerequisiteChecks)->not->toBeEmpty();

        foreach ($prerequisiteChecks as $call) {
            expect($call)->toContain('--check');
            expect($call)->toContain('--material-dir /root/material');
        }
    } finally {
        prepCleanup($scratch);
    }
});

it('falls back to the material-blind verify when no material was supplied', function () {
    $scratch = prepScratchDir();

    try {
        prepRun(['--apply', '--target', 'staging-main'], prepPreparedFixture($scratch));

        foreach (prepLog($scratch, 'children') as $call) {
            if (str_starts_with($call, 'prerequisites ')) {
                expect($call)->toContain('--verify');
                expect($call)->not->toContain('--material-dir');
            }
        }
    } finally {
        prepCleanup($scratch);
    }
});

it('never invokes a child apply from --check or --verify', function () {
    $scratch = prepScratchDir();

    try {
        foreach (['--check', '--verify'] as $mode) {
            prepRun([$mode, '--target', 'staging-main'], prepFixture($scratch));
        }

        expect(prepLog($scratch, 'mutations'))->toBe([]);
    } finally {
        prepCleanup($scratch);
    }
});

it('reports downstream slices as BLOCKED rather than misjudging them', function () {
    $scratch = prepScratchDir();

    try {
        [$exit, $output] = prepRun(
            ['--check', '--target', 'staging-main'],
            prepFixture($scratch, ['compliant' => ['runtime']]),
        );

        expect($exit)->toBe(1);
        expect($output)->toContain('NEEDS_APPLY');
        expect($output)->toContain('BLOCKED until slice host-prerequisites is satisfied');
        expect($output)->toContain('TARGET PREPARED: NO');

        // A database installer cannot meaningfully judge a host that has no
        // PostgreSQL on it yet, so it is never asked.
        $children = prepLog($scratch, 'children');
        $databaseCalls = array_filter($children, static fn (string $l): bool => str_starts_with($l, 'database '));
        expect($databaseCalls)->toBe([]);
    } finally {
        prepCleanup($scratch);
    }
});

it('never passes the material directory to a verification', function () {
    $scratch = prepScratchDir();

    try {
        prepRun(
            ['--apply', '--target', 'staging-main', '--material-dir', '/root/material'],
            prepFixture($scratch),
        );

        foreach (prepLog($scratch, 'children') as $call) {
            if (str_contains($call, '--verify')) {
                // A prepared host is judged by what is installed on it,
                // never by what was uploaded beside the run.
                expect($call)->not->toContain('--material-dir');
            }
        }
    } finally {
        prepCleanup($scratch);
    }
});

it('refuses --material-dir on --verify', function () {
    $scratch = prepScratchDir();

    try {
        [$exit, $output] = prepRun(
            ['--verify', '--target', 'staging-main', '--material-dir', '/root/material'],
            prepFixture($scratch),
        );

        expect($exit)->toBe(1);
        expect($output)->toContain('--verify never consults supplied material');
    } finally {
        prepCleanup($scratch);
    }
});

// =============================================================================
// What preparation deliberately is not
// =============================================================================

it('never deploys, migrates, restores or fabricates release state', function () {
    $source = prepSource();

    // Not a single one of these verbs may appear as an operation this script
    // performs. They are named only in the header that explains why they are
    // absent, so the assertions target executable shapes.
    foreach ([
        '/artisan\s+migrate/',
        '/\bpg_restore\b/',
        '/\brateguru-deploy\b/',
        '/\bcurrent\b\s*->/',
        '/ln\s+-s/',
        '/tar\s+-x/',
    ] as $pattern) {
        expect($source)->not->toMatch($pattern,
            "prepare-host must not contain {$pattern}");
    }

    // And it takes no application-source input of any kind.
    foreach (['--ref', '--release', '--source-sha', '--branch', '--tag', '--migrate'] as $flag) {
        expect($source)->not->toMatch('/^\s*'.preg_quote($flag, '/').'\)/m',
            "prepare-host must not accept {$flag}");
    }
});

it('generates no secret material of any kind', function () {
    $source = prepSource();

    foreach ([
        '/openssl\s+(genrsa|req|rand|dhparam)/',
        '/ssh-keygen\s+-t/',
        '/htpasswd\s/',
        '/artisan\s+key:generate/',
        '/certbot\s/',
    ] as $pattern) {
        expect($source)->not->toMatch($pattern,
            "prepare-host must never generate secret material ({$pattern})");
    }
});

it('reports plainly that a prepared target has no application release', function () {
    $scratch = prepScratchDir();

    try {
        [$exit, $output] = prepRun(
            ['--verify', '--target', 'staging-main'],
            prepPreparedFixture($scratch),
        );

        expect($exit)->toBe(0);
        expect($output)->toContain('APPLICATION DEPLOYED: NOT REQUIRED');
    } finally {
        prepCleanup($scratch);
    }
});

it('gates on the same lifecycle values the committed registry actually declares', function () {
    // The tests above run against a fixture that states its own lifecycles, so
    // this is what ties them back to reality: the two target IDs they exercise,
    // with the lifecycles the committed registry really gives them.
    $registry = json_decode(File::get(base_path('infrastructure/config/deployment-targets.json')), true);

    expect($registry['targets']['staging-main']['lifecycle'])->toBe('active');
    expect($registry['targets']['tits-guru']['lifecycle'])->toBe('active');

    // And `active` is the only value prepare-host accepts, however it is
    // spelled.
    preg_match_all('/lifecycle[^\n]*?[!=]=\s*"?([a-z]+)"?/', prepSource(), $matches);

    expect(array_values(array_unique($matches[1])))->toBe(['active']);
});

it('is not installed into the operational bundle or reachable through a deploy sudo wrapper', function () {
    // Preparation is a root/operator operation run from the trusted bootstrap
    // bundle, exactly like bootstrap-host. Handing the restricted deploy user
    // a sudo path to it would turn a deployment credential into a host
    // administration credential.
    expect(File::get(base_path('infrastructure/scripts/install-target-operations')))
        ->not->toContain('prepare-host');

    expect(File::get(base_path('infrastructure/config/sudoers/rateguru-deploy')))
        ->not->toContain('prepare-host');

    foreach (glob(base_path('infrastructure/config/wrappers/*')) ?: [] as $wrapper) {
        expect(File::get($wrapper))->not->toContain('prepare-host');
    }
});

// =============================================================================
// The data-operation interlock
// =============================================================================
//
// A live restore or a host recovery owns a target's DATA while its guard
// exists, and preparation is not a data decision. The hazard is concrete: this
// orchestrator's children reconverge the target's Supervisor program and its
// scheduler cron entry, and both operations hold exactly those two aside on
// purpose. GitHub concurrency does not cover it — a hold outlives the workflow
// that created it.

it('refuses to apply while a data operation owns the target, and runs no child', function (string $namespace, string $name) {
    $scratch = prepScratchDir();

    try {
        $env = prepFixture($scratch);
        $marker = prepPlantGuard($scratch, $namespace, $name);

        [$exit, $output] = prepRun(['--apply', '--target', 'staging-main'], $env);

        expect($exit)->not->toBe(0);
        expect($output)
            ->toContain('DATA OPERATION HOLD')
            ->toContain($marker)
            ->toContain('preparation is refused while a data operation owns staging-main')
            ->toContain('nothing was changed');

        // Refused before ANY child ran — not one installer, not even the
        // target-agnostic runtime slice.
        expect(prepLog($scratch, 'children'))->toBe([]);
    } finally {
        prepCleanup($scratch);
    }
})->with([
    'a restore guard' => ['restores', 'restore-guard'],
    'a recovery guard' => ['recoveries', 'recovery-guard'],
]);

it('names both guards as a conflict when a target somehow carries both', function () {
    $scratch = prepScratchDir();

    try {
        $env = prepFixture($scratch);
        prepPlantGuard($scratch, 'restores', 'restore-guard', ['status' => 'held']);
        prepPlantGuard($scratch, 'recoveries', 'recovery-guard');

        [$exit, $output] = prepRun(['--apply', '--target', 'staging-main'], $env);

        expect($exit)->not->toBe(0);
        expect($output)
            ->toContain('carries BOTH a restore guard and a recovery guard')
            ->toContain('can never legitimately hold the same target at once');
    } finally {
        prepCleanup($scratch);
    }
});

it('reports a hold in read-only modes and keeps going, because an operator needs the diagnosis', function (string $mode) {
    $scratch = prepScratchDir();

    try {
        $env = prepPreparedFixture($scratch);
        prepPlantGuard($scratch, 'recoveries', 'recovery-guard');

        [$exit, $output] = prepRun(['--'.$mode, '--target', 'staging-main'], $env);

        // A prepared host still verifies: the hold is reported, not fatal.
        expect($exit)->toBe(0, $output);
        expect($output)
            ->toContain('DATA OPERATION HOLD')
            ->toContain('This is a read-only run, so it continues')
            ->toContain('nothing may be APPLIED');
    } finally {
        prepCleanup($scratch);
    }
})->with(['check', 'verify']);

it('prepares normally when no data operation owns the target', function () {
    $scratch = prepScratchDir();

    try {
        $env = prepPreparedFixture($scratch);

        // The run root exists and is empty — the ordinary state of a host that
        // has never had a restore or a recovery held.
        expect(@mkdir($scratch.'/run', 0o700, true))->toBeTrue();

        [$exit, $output] = prepRun(['--verify', '--target', 'staging-main'], $env);

        expect($exit)->toBe(0, $output);
        expect($output)
            ->not->toContain('DATA OPERATION HOLD')
            ->toContain('TARGET PREPARED: YES');
    } finally {
        prepCleanup($scratch);
    }
});

it('refuses to apply while a data operation holds its lock, before its guard exists', function (string $prefix, string $expected) {
    $scratch = prepScratchDir();

    try {
        $env = prepFixture($scratch);

        // The window the guard cannot cover: an operation takes its lock the
        // moment it starts, and its guard appears a beat later. A marker check
        // alone lets a prepare-host --apply through in between — and this
        // orchestrator's children would then reconverge the very Supervisor
        // program and cron entry that operation is about to hold aside.
        expect(@mkdir($scratch.'/run', 0o700, true))->toBeTrue();

        $lockFile = $scratch.'/run/'.$prefix.'-staging.lock';
        touch($lockFile);

        $holder = proc_open(
            ['flock', '-x', $lockFile, 'sleep', '30'],
            [1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
            $pipes,
        );

        usleep(300000);

        try {
            [$exit, $output] = prepRun(['--apply', '--target', 'staging-main'], $env);

            expect($exit)->not->toBe(0);
            expect($output)
                ->toContain($expected.' is running for backup namespace staging')
                ->toContain('preparation is refused while it holds '.$lockFile)
                ->toContain('nothing was changed');

            // No guard exists at all — the lock is the whole of what stopped it.
            expect(file_exists($scratch.'/run/recoveries/staging-main/recovery-guard'))->toBeFalse();

            // And not one child ran.
            expect(prepLog($scratch, 'children'))->toBe([]);
        } finally {
            proc_terminate($holder);
            proc_close($holder);
        }
    } finally {
        prepCleanup($scratch);
    }
})->with([
    'a live restore' => ['restore-target', 'A restore'],
    'a host recovery' => ['recover-host', 'A host recovery'],
]);

it('does not deadlock against its own grandchild taking the same locks', function () {
    $scratch = prepScratchDir();

    try {
        // The repeatable case Prepare exists for: an already prepared host and
        // a newer infrastructure revision, so the operational bundle genuinely
        // needs updating — which means install-target-operations runs and takes
        // the two data-operation locks itself. If this orchestrator held them,
        // flock would deny its own grandchild, because independently opened
        // descriptors conflict even inside one process tree.
        $env = prepFixture($scratch, ['env' => ['STUB_REACQUIRE_LOCKS' => '1']]);

        expect(@mkdir($scratch.'/run', 0o700, true))->toBeTrue();

        // Both lock files must EXIST and be free, or preparation skips them
        // entirely and the nesting this test exists for never happens.
        touch($scratch.'/run/restore-target-staging.lock');
        touch($scratch.'/run/recover-host-staging.lock');

        [$exit, $output] = prepRun(['--apply', '--target', 'staging-main'], $env);

        expect($exit)->toBe(0, $output);

        $locks = File::exists($scratch.'/log/locks.log')
            ? trim(File::get($scratch.'/log/locks.log'))
            : '';

        expect($locks)
            ->toContain('restore-target acquired')
            ->toContain('recover-host acquired')
            ->not->toContain('DENIED');

        // Preparation still claimed its OWN lock for the whole run — that is
        // what a data operation starting mid-Prepare collides with.
        expect(file_exists($scratch.'/run/prepare-host-staging.lock'))->toBeTrue();
    } finally {
        prepCleanup($scratch);
    }
});

it('claims the preparation lock so a data operation starting later refuses', function () {
    $scratch = prepScratchDir();

    try {
        $env = prepFixture($scratch);
        expect(@mkdir($scratch.'/run', 0o700, true))->toBeTrue();

        [$exit] = prepRun(['--apply', '--target', 'staging-main'], $env);
        expect($exit)->toBe(0);

        $preparationLock = $scratch.'/run/prepare-host-staging.lock';
        expect(file_exists($preparationLock))->toBeTrue();

        // The other side of the pair: restore-target and recover-host read this
        // exact path after taking their own lock.
        foreach (['restore-target', 'recover-host'] as $operation) {
            expect(File::get(base_path('infrastructure/scripts/'.$operation)))
                ->toContain('assert_no_host_preparation_running "${BACKUP_NAMESPACE}"');
        }

        expect(File::get(base_path('infrastructure/scripts/restore-common')))
            ->toContain('PREPARE_HOST_LOCK_PREFIX=prepare-host');
    } finally {
        prepCleanup($scratch);
    }
});

it('refuses a second preparation of the same namespace', function () {
    $scratch = prepScratchDir();

    try {
        $env = prepFixture($scratch);
        expect(@mkdir($scratch.'/run', 0o700, true))->toBeTrue();

        $preparationLock = $scratch.'/run/prepare-host-staging.lock';
        touch($preparationLock);

        $holder = proc_open(
            ['flock', '-x', $preparationLock, 'sleep', '30'],
            [1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
            $pipes,
        );

        usleep(300000);

        try {
            [$exit, $output] = prepRun(['--apply', '--target', 'staging-main'], $env);

            expect($exit)->not->toBe(0);
            expect($output)->toContain('another host preparation is already running for backup namespace staging');

            expect(prepLog($scratch, 'children'))->toBe([]);
        } finally {
            proc_terminate($holder);
            proc_close($holder);
        }
    } finally {
        prepCleanup($scratch);
    }
});

it('prepares normally when the locks exist but nobody holds them', function () {
    $scratch = prepScratchDir();

    try {
        $env = prepPreparedFixture($scratch);

        expect(@mkdir($scratch.'/run', 0o700, true))->toBeTrue();
        touch($scratch.'/run/recover-host-staging.lock');
        touch($scratch.'/run/restore-target-staging.lock');

        [$exit, $output] = prepRun(['--apply', '--target', 'staging-main'], $env);

        expect($exit)->toBe(0, $output);
        expect($output)->not->toContain('is running for backup namespace');
    } finally {
        prepCleanup($scratch);
    }
});

// =============================================================================
// Recovery preparation: the material comes out of the backup
// =============================================================================

/** The seed directory a recovery workflow stages: exactly the two seed files. */
function prepSeedDir(string $scratch): string
{
    $seed = $scratch.'/seed';
    mkdir($seed, 0o700, true);
    chmod($seed, 0o700);
    file_put_contents($seed.'/rclone-config', "[rateguru-b2]\ntype = b2\n");
    file_put_contents($seed.'/deploy-authorized-keys', "ssh-ed25519 AAAAC3NzaC1lZDI1NTE5AAAAIExampleExampleExampleExampleExampleExampleExam deploy\n");
    chmod($seed.'/rclone-config', 0o600);
    chmod($seed.'/deploy-authorized-keys', 0o600);

    return $seed;
}

/** @return list<string> */
function prepRecoveryArguments(string $scratch): array
{
    return ['--apply', '--target', 'staging-main', '--material-dir', prepSeedDir($scratch), '--recovery-backup', '20260115-023000'];
}

it('converges the host\'s Nginx on a replacement host too, after the backup\'s material and before anything writes a site', function () {
    $scratch = prepScratchDir();

    try {
        $env = prepFixture($scratch);
        touch($scratch.'/toggles/host-nginx-not-converged');

        [$exit, $output] = prepRun(prepRecoveryArguments($scratch), $env);

        $order = array_map(static fn (string $line): string => explode(' ', $line)[0], prepLog($scratch, 'mutations'));
        $children = prepLog($scratch, 'children');
        $fetch = array_key_first(array_filter($children, static fn (string $line): bool => str_starts_with($line, 'fetch ')));
        $nginx = array_key_first(array_filter($children, static fn (string $line): bool => $line === 'host-nginx --apply'));

        // A recovered host meets the same minimum as any other.
        expect($exit)->toBe(0, $output)
            ->and($order)->toBe(['runtime', 'host-nginx', 'prerequisites-host', 'bootstrap', 'prerequisites-target', 'database'])
            ->and($nginx)->toBeGreaterThan($fetch);
    } finally {
        prepCleanup($scratch);
    }
});

it('prepares a replacement host in the only order that can succeed: runtime, material from the backup, host material, bootstrap, the hold, target material, database', function () {
    $scratch = prepScratchDir();

    try {
        [$exit, $output] = prepRun(prepRecoveryArguments($scratch), prepFixture($scratch));

        expect($exit)->toBe(0, $output);

        // The mutating children, in order, are the ordinary five: recovery
        // changes where the material comes from, not what is converged.
        $order = array_map(
            static fn (string $line): string => explode(' ', $line)[0],
            prepLog($scratch, 'mutations'),
        );

        // The live-updates service is the one slice a recovery leaves out: a
        // site works without it, so it may not keep one from coming back.
        expect($order)->toBe(['runtime', 'prerequisites-host', 'bootstrap', 'prerequisites-target', 'database']);
        expect(prepLog($scratch, 'children'))->each->not->toStartWith('live-updates');

        // The fetch runs after the runtime slice (rclone and jq exist only
        // then) and before the first prerequisite slice consumes its result.
        $children = prepLog($scratch, 'children');
        $firstIndexOf = static function (string $prefix) use ($children): int {
            foreach ($children as $index => $line) {
                if (str_starts_with($line, $prefix)) {
                    return $index;
                }
            }

            return -1;
        };

        expect($firstIndexOf('fetch '))->toBeGreaterThan($firstIndexOf('runtime --apply'))
            ->toBeLessThan($firstIndexOf('prerequisites --'));

        expect($children)->toContain('fetch --target staging-main --backup 20260115-023000 --seed-dir '.$scratch.'/seed --output-dir '.trim(File::get($scratch.'/log/fetch-output-dir')));

        // The hold is placed after host bootstrap created the run root and
        // before the target slice installs the offsite credential: the host
        // slice ran without it, the target slice ran with it.
        expect(prepLog($scratch, 'hold-seen'))->toBe(['prerequisites-host hold-absent', 'prerequisites-target hold-present']);

        $hold = json_decode(File::get($scratch.'/run/offsite-write-hold'), true);

        expect($hold)->toMatchArray([
            'hold' => 'offsite-writes',
            'reason' => 'host-recovery',
            'target' => 'staging-main',
            'backup' => '20260115-023000',
            'created_by' => 'prepare-host --recovery-backup',
        ]);
        expect($hold)->toHaveKey('created_at');

        expect($output)
            ->toContain('RECOVERY MATERIAL — offsite backup 20260115-023000')
            ->toContain('OFFSITE WRITES: HELD — '.$scratch.'/run/offsite-write-hold')
            ->toContain('TARGET PREPARED');
    } finally {
        prepCleanup($scratch);
    }
});

it('feeds the prerequisite slices the effective material, never the seed, and removes it however the run ends', function () {
    $scratch = prepScratchDir();

    try {
        [$exit, $output] = prepRun(prepRecoveryArguments($scratch), prepFixture($scratch));
        expect($exit)->toBe(0, $output);

        $effective = trim(File::get($scratch.'/log/fetch-output-dir'));

        // Root-only, under the recovery material parent, created for this run.
        expect($effective)->toStartWith($scratch.'/root-home/rateguru-recovery-material.');
        expect(trim(File::get($scratch.'/log/fetch-output-mode')))->toBe('700');
        expect(trim(File::get($scratch.'/log/fetch-seed-dir')))->toBe($scratch.'/seed');

        // Every prerequisite invocation that carried material carried the
        // effective directory — the seed never reaches a slice.
        $materialCalls = array_values(array_filter(
            prepLog($scratch, 'children'),
            static fn (string $line): bool => str_starts_with($line, 'prerequisites ') && str_contains($line, '--material-dir'),
        ));

        expect($materialCalls)->not->toBeEmpty();

        foreach ($materialCalls as $call) {
            expect($call)->toContain('--material-dir '.$effective)
                ->not->toContain($scratch.'/seed');
        }

        // And what the slices saw in it was the composed material: the
        // environment file, every host-scope name and both seeds.
        foreach (prepLog($scratch, 'material-seen') as $seen) {
            foreach ([
                'laravel-env', 'basic-auth', 'tls-certificate', 'tls-private-key', 'tls-dhparams',
                'nginx-tls-options', 'mail-tls-certificate', 'mail-tls-private-key', 'deploy-authorized-keys', 'rclone-config',
            ] as $name) {
                expect($seen)->toContain($name);
            }
        }

        // Gone when the run ended.
        expect(glob($scratch.'/root-home/rateguru-recovery-material.*'))->toBe([]);
        expect($output)->toContain('removed when this run ends');
    } finally {
        prepCleanup($scratch);
    }

    $scratch = prepScratchDir();

    try {
        // A refused fetch stops the preparation before any target-specific
        // slice, leaves no effective material behind and places no hold.
        $env = prepFixture($scratch);
        touch($scratch.'/toggles/fetch-fail');

        [$exit, $output] = prepRun(prepRecoveryArguments($scratch), $env);

        expect($exit)->not->toBe(0);
        expect($output)->toContain('not clean-host-recovery-capable');

        $order = array_map(
            static fn (string $line): string => explode(' ', $line)[0],
            prepLog($scratch, 'mutations'),
        );

        expect($order)->toBe(['runtime']);
        expect(glob($scratch.'/root-home/rateguru-recovery-material.*'))->toBe([]);
        expect(File::exists($scratch.'/run/offsite-write-hold'))->toBeFalse();
    } finally {
        prepCleanup($scratch);
    }
});

it('installs the recovery scope in a recovery preparation\'s host slice, and the host scope in an ordinary one', function () {
    $scratch = prepScratchDir();

    try {
        [$exit, $output] = prepRun(prepRecoveryArguments($scratch), prepFixture($scratch));
        expect($exit)->toBe(0, $output);

        $prerequisiteCalls = array_values(array_filter(
            prepLog($scratch, 'children'),
            static fn (string $line): bool => str_starts_with($line, 'prerequisites '),
        ));

        // Before host bootstrap: the host scope plus the DKIM key of a target
        // whose mail is signed, so the signer bootstrap installs finds it.
        // After: the target scope, unchanged.
        foreach ($prerequisiteCalls as $call) {
            expect($call)->not->toContain('--scope host');
        }

        expect(implode("\n", $prerequisiteCalls))
            ->toContain('--apply --target staging-main --scope recovery --material-dir')
            ->toContain('--verify --target staging-main --scope recovery')
            ->toContain('--apply --target staging-main --scope target --material-dir');
        expect($output)->toContain('Nginx-referenced external material and the DKIM signing key, from the backup (required before 5.4)');
    } finally {
        prepCleanup($scratch);
    }

    $scratch = prepScratchDir();

    try {
        [$exit, $output] = prepRun(['--apply', '--target', 'staging-main'], prepFixture($scratch));
        expect($exit)->toBe(0, $output);

        $calls = implode("\n", prepLog($scratch, 'children'));
        expect($calls)->toContain('--apply --target staging-main --scope host')->not->toContain('--scope recovery');
    } finally {
        prepCleanup($scratch);
    }
});

/**
 * A recovery preparation of an empty, simulated replacement host for an
 * active production parity-target whose mail is signed, through the REAL
 * fetch-recovery-material and the REAL install-target-prerequisites: the
 * backup comes from the fake offsite remote, the material lands on a scratch
 * filesystem root that holds nothing, and only the runtime, host bootstrap
 * and database children are stubs. What host bootstrap would lay out for the
 * target scope — the target's shared directory, the deploy user's .ssh, root's
 * rclone directory — is laid out here.
 *
 * @return array{0: array<string, string>, 1: string}
 */
function prepCleanHostRecovery(string $scratch): array
{
    [$registryPath, $targetsPath] = parityRegistryFixture($scratch, ['environment_class' => 'production']);

    offsiteRcloneStub($scratch);
    touch($scratch.'/rclone.log');

    $host = $scratch.'/clean-host';
    foreach (['/target/shared', '/home/parity-deploy/.ssh', '/root/.config/rclone'] as $dir) {
        $path = $host.(str_starts_with($dir, '/target') ? $scratch.$dir : $dir);
        expect(@mkdir($path, 0o755, true))->toBeTrue("could not lay out {$path}");
    }

    // The installer reads the material directory at its logical path under
    // the filesystem root, which is / on a real host. The scratch host reaches
    // the directory prepare-host stages under root's scratch home through a
    // link at that same logical path; the material directory itself is never
    // a link.
    @mkdir(dirname($host.$scratch.'/root-home'), 0o755, true);
    @mkdir($scratch.'/root-home', 0o700, true);
    symlink($scratch.'/root-home', $host.$scratch.'/root-home');

    $env = prepFixture($scratch, [
        'registry' => $registryPath,
        'targets_cli' => $targetsPath,
        'env' => [
            'RATEGURU_PREPAREHOST_PREREQUISITES_INSTALLER_BIN' => base_path('infrastructure/scripts/install-target-prerequisites'),
            'RATEGURU_PREPAREHOST_RECOVERY_MATERIAL_BIN' => base_path('infrastructure/scripts/fetch-recovery-material'),
            'RATEGURU_RECOVERYMATERIAL_EUID' => '0',
            'RATEGURU_RECOVERYMATERIAL_TARGETS_CLI_BIN' => $targetsPath,
            'RATEGURU_RECOVERYMATERIAL_PREREQUISITES_BIN' => base_path('infrastructure/scripts/install-target-prerequisites'),
            'RATEGURU_RECOVERYMATERIAL_SOURCE_REGISTRY' => $registryPath,
            'RATEGURU_RECOVERYMATERIAL_SCRATCH_PARENT' => $scratch.'/root-home',
            // Whether the target's mail goes out directly is judged by the
            // mail world's own routing judge and policy, beside the patched
            // targets that accept this scratch registry.
            'RATEGURU_PREPAREHOST_MAIL_ROUTING_CLI' => $scratch.'/prereq-bundle-bin/mail-routing',
            'RATEGURU_PREPAREHOST_MAIL_ROUTING_POLICY' => $scratch.'/prereq-checkout/infrastructure/config/mail-routing.json',
            'RATEGURU_RECOVERYMATERIAL_ENFORCE_OWNERSHIP' => 'false',
            'RATEGURU_RCLONE_BIN' => $scratch.'/bin/rclone',
            'RGTEST_RCLONE_LOG' => $scratch.'/rclone.log',
            'RGTEST_REMOTE_ROOT' => $scratch.'/remote',
        ] + array_merge(recoveryMaterialPrerequisitesEnv($scratch, $registryPath, $targetsPath), [
            // An empty machine: nothing of the target exists on it yet.
            'RATEGURU_TARGETPREREQ_FS_ROOT' => $host,
        ]),
    ]);

    return [$env, $host];
}

it('prepares a simulated clean replacement host from a schema 4 backup and puts back the exact DKIM key the backup recorded, signing-ready', function () {
    $scratch = prepScratchDir();

    try {
        [$env, $host] = prepCleanHostRecovery($scratch);
        $original = mailIdentityKey('rsa2048');
        recoveryOffsiteSignedBackupFixture($scratch, $original);

        [$exit, $output] = prepRun(['--apply', '--target', 'parity-target', '--material-dir', prepSeedDir($scratch), '--recovery-backup', '20260115-023000'], $env);

        expect($exit)->toBe(0, $output);

        // The very key: the same bytes, the same public half the published
        // record names, at the place the identity derives, readable by root
        // and the signer only.
        $restored = $host.'/etc/opendkim/keys/parity-target/rg1.private';
        expect(File::get($restored))->toBe(File::get($original));
        expect(dkimPublicKeySha256($restored))->toBe(dkimPublicKeySha256($original));
        expect(substr(sprintf('%o', fileperms($restored)), -4))->toBe('0640');
        expect(substr(sprintf('%o', fileperms($host.'/etc/opendkim/keys/parity-target')), -4))->toBe('0750');
        expect(substr(sprintf('%o', fileperms($host.'/etc/opendkim/keys')), -4))->toBe('0750');

        // The rest of the recovery scope came back from the same backup, the
        // environment file from its own member, the seeds from the seed.
        expect(File::get($host.'/etc/nginx/rateguru-staging.htpasswd'))->toBe("material-mail-basic-auth-never-logged\n");
        expect(File::get($host.$scratch.'/target/shared/.env'))->toBe(preparedEnvironmentContents());
        expect(File::get($host.'/home/parity-deploy/.ssh/authorized_keys'))->toBe(File::get($scratch.'/seed/deploy-authorized-keys'));

        // The key went in BEFORE host bootstrap — where the signer bootstrap
        // installs requires it — and the target slice found it converged.
        expect($output)
            ->toContain("DKIM key: OK (usable under parity-target's reviewed policy; the sha256 of its public half is the recorded ".dkimPublicKeySha256($original).')')
            ->toContain('INSTALLED mail-dkim-private-key -> /etc/opendkim/keys/parity-target/rg1.private (root:opendkim 0640; content never read or logged)')
            ->toContain('RECOVERY PREPARATION: HELD')
            ->toContain('TARGET PREPARED');
        expect(strpos($output, 'INSTALLED mail-dkim-private-key'))->toBeLessThan(strpos($output, 'SLICE bootstrap'));

        // Never a byte of the key in the log, and the staged material is gone.
        expectNoKeyMaterial($output, $original);
        expect(glob($scratch.'/root-home/rateguru-recovery-material.*'))->toBe([]);
        expect(glob($scratch.'/root-home/rateguru-recovery-fetch.*'))->toBe([]);
    } finally {
        prepCleanup($scratch);
    }
});

it('stops a clean-host recovery before anything is installed when the backup cannot put back the key the published record names', function (string $case, string $expected) {
    $scratch = prepScratchDir();

    try {
        [$env, $host] = prepCleanHostRecovery($scratch);
        $key = mailIdentityKey('rsa2048');

        match ($case) {
            'a schema 3 backup' => recoveryOffsiteBackupFixture($scratch, options: [
                'manifest' => backupManifestFixture(['manifest_schema_version' => 3, 'environment' => 'production']),
                'recovery_material' => array_combine(
                    recoveryMaterialProductionNames(),
                    array_map(static fn (string $name): string => "material-{$name}-never-logged\n", recoveryMaterialProductionNames()),
                ),
            ]),
            'another key than the one recorded' => recoveryOffsiteSignedBackupFixture($scratch, $key, ['dkim_public_key_sha256' => dkimPublicKeySha256(mailIdentityKey('rsa3072'))]),
            'a key below the reviewed size' => recoveryOffsiteSignedBackupFixture($scratch, mailIdentityKey('rsa1024')),
        };

        [$exit, $output] = prepRun(['--apply', '--target', 'parity-target', '--material-dir', prepSeedDir($scratch), '--recovery-backup', '20260115-023000'], $env);

        expect($exit)->not->toBe(0, $output);
        expect($output)->toContain($expected);

        // Only the target-agnostic runtime slice ran; the empty machine is
        // still empty — no key generated, no host material, no hold.
        $order = array_map(static fn (string $line): string => explode(' ', $line)[0], prepLog($scratch, 'mutations'));
        expect($order)->toBe(['runtime']);
        expect(file_exists($host.'/etc'))->toBeFalse('nothing may be installed from a backup that cannot put back the key');
        expect(File::exists($scratch.'/run/offsite-write-hold'))->toBeFalse();
        expect(glob($scratch.'/root-home/rateguru-recovery-material.*'))->toBe([]);
        expectNoKeyMaterial($output, $key);
    } finally {
        prepCleanup($scratch);
    }
})->with([
    'a schema 3 backup' => ['a schema 3 backup', "it is a schema 3 backup, and parity-target's recovery material also needs mail-dkim-private-key, which only a schema 4 backup carries"],
    'another key than the one recorded' => ['another key than the one recorded', "the extracted recovery material's mail-dkim-private-key is not the key backup 20260115-023000 recorded"],
    'a key below the reviewed size' => ['a key below the reviewed size', 'it is a 1024-bit RSA key, below the reviewed minimum of 2048 bits'],
]);

it('accepts --recovery-backup only as an exact timestamp, only with --apply, and only beside a seed directory', function (array $arguments, string $expected) {
    $scratch = prepScratchDir();

    try {
        [$exit, $output] = prepRun($arguments, prepFixture($scratch));

        expect($exit)->toBe(1);
        expect($output)->toContain($expected);
        expect(File::exists($scratch.'/log/children.log'))->toBeFalse('no child may run on a refused invocation');
    } finally {
        prepCleanup($scratch);
    }
})->with([
    'the check mode' => [
        ['--check', '--target', 'staging-main', '--material-dir', '/root/seed', '--recovery-backup', '20260115-023000'],
        'never with --check',
    ],
    'a verification given material' => [
        ['--verify', '--target', 'staging-main', '--material-dir', '/root/seed', '--recovery-backup', '20260115-023000'],
        '--verify never consults supplied material',
    ],
    'no seed directory' => [
        ['--apply', '--target', 'staging-main', '--recovery-backup', '20260115-023000'],
        '--recovery-backup requires --material-dir naming the seed directory',
    ],
    'no latest' => [
        ['--apply', '--target', 'staging-main', '--material-dir', '/root/seed', '--recovery-backup', 'latest'],
        "there is no 'latest'",
    ],
    'a date without a time' => [
        ['--apply', '--target', 'staging-main', '--material-dir', '/root/seed', '--recovery-backup', '20260115'],
        'exact offsite backup timestamp YYYYMMDD-HHMMSS',
    ],
]);

it('gates a recovery preparation on lifecycle before fetching anything', function () {
    $scratch = prepScratchDir();

    try {
        $arguments = prepRecoveryArguments($scratch);
        $arguments[2] = 'tits-guru';

        [$exit, $output] = prepRun($arguments, prepFixture($scratch));

        expect($exit)->toBe(1);
        expect($output)->toContain('lifecycle=planned');
        expect(File::exists($scratch.'/log/children.log'))->toBeFalse();
        expect(File::exists($scratch.'/log/fetch-output-dir'))->toBeFalse();
    } finally {
        prepCleanup($scratch);
    }
});

it('leaves an ordinary preparation exactly as it was: no fetch, no hold', function () {
    $scratch = prepScratchDir();

    try {
        $seed = prepSeedDir($scratch);

        [$exit, $output] = prepRun(['--apply', '--target', 'staging-main', '--material-dir', $seed], prepFixture($scratch));

        expect($exit)->toBe(0, $output);

        foreach (prepLog($scratch, 'children') as $line) {
            expect($line)->not->toStartWith('fetch ');
        }

        expect(File::exists($scratch.'/run/offsite-write-hold'))->toBeFalse();
        expect($output)->not->toContain('OFFSITE WRITES')
            ->not->toContain('RECOVERY MATERIAL');
        expect(glob($scratch.'/root-home/*'))->toBe([]);
    } finally {
        prepCleanup($scratch);
    }
});

/** A recovery preparation of tits-guru — active, its reviewed mail outbound — from backup 20260115-023000. */
function prepOutboundRecoveryRun(string $scratch, array $env = []): array
{
    $seed = is_dir($scratch.'/seed') ? $scratch.'/seed' : prepSeedDir($scratch);

    return prepRun(
        ['--apply', '--target', 'tits-guru', '--material-dir', $seed, '--recovery-backup', '20260115-023000'],
        prepFixture($scratch, ['registry' => prepActiveRegistryFixture($scratch), 'env' => $env]),
    );
}

it('holds a recovered target\'s outbound mail after the runtime slice and before anything else: no child that installs mail ever runs without it', function () {
    $scratch = prepScratchDir();

    try {
        [$exit, $output] = prepOutboundRecoveryRun($scratch);

        expect($exit)->toBe(0, $output);

        // The runtime slice ran first and without it — it installs no mail
        // transport — and every later child, host bootstrap and its mail
        // gateway included, ran with it standing.
        expect(prepLog($scratch, 'outbound-hold-seen'))->toBe([
            'runtime outbound-open',
            'fetch outbound-held',
            'bootstrap outbound-held',
            'database outbound-held',
        ]);

        expect(recoveryOutboundHoldRead($scratch))->toMatchArray([
            'hold' => 'recovery-outbound',
            'target' => 'tits-guru',
            'backup' => '20260115-023000',
            'operation' => null,
            'state' => 'held',
        ]);
        expect(substr(sprintf('%o', fileperms(recoveryOutboundHoldDir($scratch).'/tits-guru.json')), -4))->toBe('0600');
        expect(substr(sprintf('%o', fileperms(recoveryOutboundHoldDir($scratch))), -4))->toBe('0700');

        expect($output)
            ->toContain('RECOVERY OUTBOUND HOLD')
            ->toContain('OUTBOUND MAIL: HELD (placed) — '.recoveryOutboundHoldDir($scratch).'/tits-guru.json')
            ->toContain("RECOVERY PREPARATION: OUTBOUND MAIL HELD — tits-guru's direct delivery stays off on this machine")
            ->toContain('OUTBOUND MAIL: HELD — '.recoveryOutboundHoldDir($scratch).'/tits-guru.json')
            ->toContain('TARGET PREPARED: YES');
        expect(strpos($output, 'RECOVERY OUTBOUND HOLD'))->toBeLessThan(strpos($output, 'RECOVERY MATERIAL'));

        // The same start again converges, and keeps the hold as it is.
        $held = File::get(recoveryOutboundHoldDir($scratch).'/tits-guru.json');
        [$exit, $output] = prepOutboundRecoveryRun($scratch);
        expect($exit)->toBe(0, $output);
        expect($output)->toContain('OUTBOUND MAIL: HELD (kept)');
        expect(File::get(recoveryOutboundHoldDir($scratch).'/tits-guru.json'))->toBe($held);

        // And a recovery preparation is verified AS one.
        [$exit, $output] = prepRun(['--verify', '--target', 'tits-guru', '--recovery-backup', '20260115-023000'], prepFixture($scratch, ['registry' => prepActiveRegistryFixture($scratch)]));
        expect($exit)->toBe(0, $output);
        expect($output)->toContain('RECOVERY PREPARATION: OUTBOUND MAIL HELD');
    } finally {
        prepCleanup($scratch);
    }
});

it('places no outbound hold for a target whose mail never leaves the host directly', function () {
    $scratch = prepScratchDir();

    try {
        [$exit, $output] = prepRun(prepRecoveryArguments($scratch), prepFixture($scratch));

        expect($exit)->toBe(0, $output);
        expect($output)->toContain("NOT NEEDED — staging-main's reviewed mail is capture: nothing it accepts leaves this machine directly");
        expect(is_dir(recoveryOutboundHoldDir($scratch)))->toBeFalse();
        expect(array_unique(array_map(static fn (string $line): string => explode(' ', $line)[1], prepLog($scratch, 'outbound-hold-seen'))))->toBe(['outbound-open']);
    } finally {
        prepCleanup($scratch);
    }
});

it('never places an outbound hold in an ordinary preparation, and keeps and reports one that stands', function () {
    $scratch = prepScratchDir();

    try {
        $env = prepFixture($scratch, ['registry' => prepActiveRegistryFixture($scratch)]);

        [$exit, $output] = prepRun(['--apply', '--target', 'tits-guru', '--material-dir', prepSeedDir($scratch)], $env);
        expect($exit)->toBe(0, $output);
        expect(is_dir(recoveryOutboundHoldDir($scratch)))->toBeFalse();
        expect($output)->not->toContain('OUTBOUND MAIL');

        $path = recoveryOutboundHoldWrite($scratch, 'tits-guru', ['operation' => '20260115-041233-9be21c']);
        $held = File::get($path);

        foreach ([['--apply', '--target', 'tits-guru'], ['--check', '--target', 'tits-guru'], ['--verify', '--target', 'tits-guru']] as $arguments) {
            [$exit, $output] = prepRun($arguments, $env);
            expect($exit)->toBe(0, $output);
            expect($output)->toContain('OUTBOUND MAIL: HELD — '.$path);
            expect(File::get($path))->toBe($held);
        }
    } finally {
        prepCleanup($scratch);
    }
});

it('refuses a recovery preparation over a hold it cannot keep, before the material is fetched or anything mail-shaped is installed', function (array $hold, string $expected) {
    $scratch = prepScratchDir();

    try {
        $path = recoveryOutboundHoldWrite($scratch, 'tits-guru', $hold);
        $before = File::get($path);

        [$exit, $output] = prepOutboundRecoveryRun($scratch);

        expect($exit)->toBe(1, $output);
        expect($output)->toContain($expected);
        expect(prepLog($scratch, 'mutations'))->toBe(['runtime --apply']);
        expect(File::exists($scratch.'/log/fetch-output-dir'))->toBeFalse();
        expect(File::get($path))->toBe($before);
    } finally {
        prepCleanup($scratch);
    }
})->with([
    'a hold for another backup' => [['backup' => '20260114-023000'], "this machine already holds tits-guru's outbound mail for the recovery from backup 20260114-023000, not 20260115-023000"],
    'a hold already released' => [['state' => 'released', 'operation' => '20260115-041233-9be21c', 'released_at' => '2026-01-16T10:00:00Z', 'released_address' => '203.0.113.10'], "tits-guru's outbound mail was already released on this machine"],
    'a hold it cannot read' => [['state' => 'open'], 'is not a hold this machine can trust'],
]);

it('refuses to verify a recovery preparation whose outbound hold is missing, released or another recovery\'s', function (?array $hold, string $expected) {
    $scratch = prepScratchDir();

    try {
        $env = prepFixture($scratch, ['registry' => prepActiveRegistryFixture($scratch), 'compliant' => ['runtime', 'prerequisites-host', 'bootstrap', 'prerequisites-target', 'database']]);
        prepPlantHold($scratch, ['target' => 'tits-guru']);

        if ($hold !== null) {
            recoveryOutboundHoldWrite($scratch, 'tits-guru', $hold);
        }

        [$exit, $output] = prepRun(['--verify', '--target', 'tits-guru', '--recovery-backup', '20260115-023000'], $env);

        expect($exit)->toBe(1, $output);
        expect($output)->toContain($expected);
    } finally {
        prepCleanup($scratch);
    }
})->with([
    'missing' => [null, "tits-guru's mail goes out directly, and the recovery outbound hold"],
    'released' => [['state' => 'released', 'operation' => '20260115-041233-9be21c', 'released_at' => '2026-01-16T10:00:00Z', 'released_address' => '203.0.113.10'], "tits-guru's outbound mail was already released on this machine"],
    'another backup' => [['backup' => '20260114-023000'], 'was placed for backup 20260114-023000'],
]);

it('keeps a hold that is already in place, and never rewrites it', function () {
    $scratch = prepScratchDir();

    try {
        mkdir($scratch.'/run', 0o700, true);
        $planted = json_encode(['hold' => 'offsite-writes', 'created_by' => 'somebody-earlier']);
        file_put_contents($scratch.'/run/offsite-write-hold', $planted);

        [$exit, $output] = prepRun(prepRecoveryArguments($scratch), prepFixture($scratch));

        expect($exit)->toBe(0, $output);
        expect(File::get($scratch.'/run/offsite-write-hold'))->toBe($planted);
        expect($output)->toContain('OFFSITE WRITES: HELD (already)');
    } finally {
        prepCleanup($scratch);
    }
});

it('never releases the offsite-write hold, in any mode', function () {
    $source = executableSourceLines(prepSource());

    // The hold is placed, reported and kept. Releasing it is part of
    // deliberately adopting the machine, which is not a preparation concern.
    foreach (preg_split('/\R/', $source) as $line) {
        if (! str_contains($line, 'offsite-write-hold') && ! str_contains($line, 'offsite_write_hold')) {
            continue;
        }

        expect($line)->not->toMatch('/\brm\b/')
            ->not->toMatch('/\bmv\b/')
            ->not->toMatch('/\bunlink\b/');
    }

    // A read-only mode reports the hold and changes nothing.
    $scratch = prepScratchDir();

    try {
        mkdir($scratch.'/run', 0o700, true);
        file_put_contents($scratch.'/run/offsite-write-hold', json_encode(['hold' => 'offsite-writes']));

        [$exit, $output] = prepRun(['--verify', '--target', 'staging-main'], prepPreparedFixture($scratch));

        expect($exit)->toBe(0, $output);
        expect($output)->toContain('OFFSITE WRITES: HELD');
        expect(File::exists($scratch.'/run/offsite-write-hold'))->toBeTrue();
    } finally {
        prepCleanup($scratch);
    }
});

// =============================================================================
// A recovery preparation is verified as one: the hold is part of "prepared"
// =============================================================================

/** The hold document prepare-host writes, for staging-main from one backup. */
function prepPlantHold(string $scratch, array $overrides = []): string
{
    @mkdir($scratch.'/run', 0o700, true);

    $path = $scratch.'/run/offsite-write-hold';
    file_put_contents($path, json_encode(array_merge([
        'hold' => 'offsite-writes',
        'reason' => 'host-recovery',
        'target' => 'staging-main',
        'backup' => '20260115-023000',
        'created_by' => 'prepare-host --recovery-backup',
        'created_at' => '2026-01-15T03:00:00Z',
    ], $overrides)));

    return $path;
}

it('verifies a recovery preparation only when the offsite-write hold is in place', function () {
    $scratch = prepScratchDir();

    try {
        prepPlantHold($scratch);

        [$exit, $output] = prepRun(['--verify', '--target', 'staging-main', '--recovery-backup', '20260115-023000'], prepPreparedFixture($scratch));

        expect($exit)->toBe(0, $output);
        expect($output)
            ->toContain('Recovery preparation from offsite backup 20260115-023000: the offsite-write hold is required')
            ->toContain('RECOVERY PREPARATION: HELD — offsite writes held on this host for staging-main from backup 20260115-023000')
            ->toContain('placed by prepare-host --recovery-backup for staging-main from backup 20260115-023000')
            ->toContain('OFFSITE WRITES: HELD')
            ->toContain('TARGET PREPARED: YES');

        // Read-only: no child apply, and the hold is untouched.
        expect(File::exists($scratch.'/log/mutations.log'))->toBeFalse();
        expect(File::exists($scratch.'/run/offsite-write-hold'))->toBeTrue();
    } finally {
        prepCleanup($scratch);
    }
});

it('refuses to call a recovery preparation prepared when its hold is missing or unreadable', function (callable $arrange, string $expected) {
    $scratch = prepScratchDir();

    try {
        $arrange($scratch);

        [$exit, $output] = prepRun(['--verify', '--target', 'staging-main', '--recovery-backup', '20260115-023000'], prepPreparedFixture($scratch));

        expect($exit)->toBe(1, $output);
        expect($output)->toContain('recovery preparation of staging-main from backup 20260115-023000 is NOT complete')
            ->toContain($expected)
            ->not->toContain('TARGET PREPARED: YES');
    } finally {
        prepCleanup($scratch);
    }
})->with([
    'no hold at all' => [
        function (string $scratch): void {},
        '/run/offsite-write-hold is missing',
    ],
    'not a hold document' => [
        function (string $scratch): void {
            prepPlantHold($scratch, ['hold' => 'something-else']);
        },
        'is not an offsite-write hold document',
    ],
    'a hold that is a symlink' => [
        function (string $scratch): void {
            @mkdir($scratch.'/run', 0o700, true);
            file_put_contents($scratch.'/elsewhere.json', json_encode(['hold' => 'offsite-writes']));
            symlink($scratch.'/elsewhere.json', $scratch.'/run/offsite-write-hold');
        },
        'is not a regular file',
    ],
]);

it('accepts the hold an earlier preparation or recovery of this machine placed, and reports whose it is', function () {
    // The hold is host-global: whoever placed it, and for whichever backup,
    // the machine's offsite writers are fenced. It is kept, never rewritten,
    // so the verification reports its identity rather than enforcing it.
    $scratch = prepScratchDir();

    try {
        prepPlantHold($scratch, ['backup' => '20260101-000000', 'created_by' => 'recover-host --apply']);

        [$exit, $output] = prepRun(['--verify', '--target', 'staging-main', '--recovery-backup', '20260115-023000'], prepPreparedFixture($scratch));

        expect($exit)->toBe(0, $output);
        expect($output)
            ->toContain('RECOVERY PREPARATION: HELD')
            ->toContain('placed by recover-host --apply for staging-main from backup 20260101-000000')
            ->toContain('TARGET PREPARED: YES');
    } finally {
        prepCleanup($scratch);
    }
});

it('refuses to report a recovery preparation applied when the hold vanished before the end of the run', function () {
    $scratch = prepScratchDir();

    try {
        $env = prepFixture($scratch);
        touch($scratch.'/toggles/remove-hold-after-target');

        [$exit, $output] = prepRun(prepRecoveryArguments($scratch), $env);

        expect($exit)->toBe(1, $output);
        expect($output)
            ->toContain('recovery preparation of staging-main from backup 20260115-023000 is NOT complete')
            ->toContain('the offsite-write hold')
            ->toContain('is missing')
            ->not->toContain('TARGET PREPARED: YES');

        // Every slice ran; the refusal is about the fence, not the slices.
        $order = array_map(
            static fn (string $line): string => explode(' ', $line)[0],
            prepLog($scratch, 'mutations'),
        );
        expect($order)->toBe(['runtime', 'prerequisites-host', 'bootstrap', 'prerequisites-target', 'database']);
    } finally {
        prepCleanup($scratch);
    }
});

it('verifies an ordinary preparation without demanding a hold, and reports one when it happens to exist', function () {
    $scratch = prepScratchDir();

    try {
        [$exit, $output] = prepRun(['--verify', '--target', 'staging-main'], prepPreparedFixture($scratch));

        expect($exit)->toBe(0, $output);
        expect($output)->not->toContain('RECOVERY PREPARATION')
            ->not->toContain('OFFSITE WRITES');
    } finally {
        prepCleanup($scratch);
    }
});

// =============================================================================
// The machine's lock against target operations, proved concurrently
// =============================================================================
//
// Prepare converges what every target on the machine depends on, so it holds
// host-infrastructure.lock EXCLUSIVELY; every deployment, rollback, cleanup,
// restore, recovery and backup holds the same file SHARED for its whole run.
// Each test below runs two real operations at once: one stopped inside its
// locked region (a held run, tests/Pest.php), the other started against it.
// Both point at one scratch "machine" directory, the stand-in for
// /home/www/rateguru/run — nothing here touches the host.

/** A scratch copy of the committed registry: both targets are active in it. */
function prepActiveRegistryFixture(string $scratch): string
{
    $path = $scratch.'/deployment-targets.active.json';

    copy(base_path('infrastructure/config/deployment-targets.json'), $path);

    return $path;
}

/**
 * Prepare Host for $target against the scratch machine, optionally held at its
 * first child (the runtime installer), which runs after the lock is taken.
 *
 * @return array<string, string>
 */
function prepMachineFixture(string $scratch, string $machine, ?string $gate = null): array
{
    $env = prepFixture($scratch, [
        'registry' => prepActiveRegistryFixture($scratch),
        'env' => ['RATEGURU_PREPAREHOST_RUN_ROOT' => $machine],
    ]);

    if ($gate !== null) {
        $env['RATEGURU_PREPAREHOST_RUNTIME_INSTALLER_BIN'] = heldRunGateStub($scratch.'/bin/runtime-gate', $gate, $scratch.'/bin/runtime');
    }

    return $env;
}

/** Makes the scratch machine directory both operations lock in. */
function prepMachineDir(string $scratch): string
{
    $machine = $scratch.'/machine';

    expect(@mkdir($machine, 0o755, true))->toBeTrue("could not create {$machine}");

    return $machine;
}

it('refuses Prepare while another target is being deployed, before any slice runs', function () {
    $scratch = prepScratchDir();
    $deployScratch = deployOpsScratchDir();
    $machine = prepMachineDir($scratch);

    try {
        $gate = $scratch.'/deploy-gate';
        $deployment = deployOpsFullDeployment($deployScratch, envOverrides: [
            'RATEGURU_HOST_LOCK_ROOT' => $machine,
            'RATEGURU_HEALTH_CHECK_BIN' => heldRunGateStub($deployScratch.'/bin/health-check-gate', $gate),
        ]);
        $deploy = heldRunStart(['bash', $deployment['harness']], $deployment['env'], $gate);
        heldRunAwait($deploy);

        // The deployment is past its switch and holding the machine shared.
        expect(hostInfrastructureLockState($machine))->toBe('shared');

        [$exit, $output] = prepRun(['--apply', '--target', 'tits-guru'], prepMachineFixture($scratch, $machine));

        expect($exit)->toBe(1, $output);
        expect($output)
            ->toContain('a target operation is running on this host')
            ->toContain('nothing was changed');

        // Refused at the lock: no slice ran, so nothing shared was converged
        // underneath the deployment.
        expect(prepLog($scratch, 'children'))->toBe([]);
        expect(prepLog($scratch, 'mutations'))->toBe([]);

        // The deployment never noticed, and finishes exactly as it would alone.
        [$deployExit, $deployOutput] = heldRunRelease($deploy);

        expect($deployExit)->toBe(0, $deployOutput);
        expect($deployOutput)->toContain('parity-target deployed successfully');
        expect(readlink($deployment['fixture']['root'].'/current'))
            ->toBe($deployment['fixture']['root'].'/releases/'.$deployment['releaseId']);

        // Released on completion, and the refused Prepare left nothing held.
        expect(hostInfrastructureLockState($machine))->toBe('free');

        [$exit, $output] = prepRun(['--apply', '--target', 'tits-guru'], prepMachineFixture($scratch, $machine));

        expect($exit)->toBe(0, $output);
    } finally {
        deployOpsCleanup($deployScratch);
        prepCleanup($scratch);
    }
});

it('refuses a deployment while Prepare is running, before it extracts or records anything', function () {
    $scratch = prepScratchDir();
    $deployScratch = deployOpsScratchDir();
    $machine = prepMachineDir($scratch);

    try {
        $gate = $scratch.'/prepare-gate';
        $prepare = heldRunStart(['bash', prepScript(), '--apply', '--target', 'tits-guru'], prepMachineFixture($scratch, $machine, $gate), $gate);
        heldRunAwait($prepare);

        expect(hostInfrastructureLockState($machine))->toBe('exclusive');

        $deployment = deployOpsFullDeployment($deployScratch, envOverrides: ['RATEGURU_HOST_LOCK_ROOT' => $machine]);
        $root = $deployment['fixture']['root'];

        [$exit, $output] = deployOpsExec($deployment['harness'], $deployment['env']);

        expect($exit)->toBe(1, $output);
        expect($output)
            ->toContain('a host-level operation is changing this host')
            ->toContain('changed nothing');

        // Nothing partial: no release, no staging directory, no history, no link.
        expect(glob($root.'/releases/*') ?: [])->toBe([]);
        expect(glob($root.'/releases/.*.tmp-*') ?: [])->toBe([]);
        expect(deployOpsHistory($root))->toBe([]);
        expect(is_link($root.'/current'))->toBeFalse();
        expect(File::exists($deployScratch.'/systemctl.log'))->toBeFalse();

        [$prepareExit, $prepareOutput] = heldRunRelease($prepare);

        expect($prepareExit)->toBe(0, $prepareOutput);
        expect(hostInfrastructureLockState($machine))->toBe('free');

        // The same deployment, once the machine is free, deploys.
        [$exit, $output] = deployOpsExec($deployment['harness'], $deployment['env']);

        expect($exit)->toBe(0, $output);
        expect(readlink($root.'/current'))->toBe($root.'/releases/'.$deployment['releaseId']);
    } finally {
        deployOpsCleanup($deployScratch);
        prepCleanup($scratch);
    }
});

it('refuses Prepare for one target while another target is being restored', function () {
    $scratch = prepScratchDir();
    $restoreScratch = restoreScratchDir();
    $machine = prepMachineDir($scratch);

    try {
        restoreTargetFixture($restoreScratch);

        // Held at its emergency backup: past the machine lock, the restore and
        // deployment locks, and the quiesce — a restore genuinely in flight.
        $gate = $scratch.'/restore-gate';
        [$command, $env] = restoreTargetCommand($restoreScratch, [
            '--apply', '--target', 'parity-target', '--source', 'local', '--backup', '20260115-120000',
        ], [
            'RATEGURU_HOST_LOCK_ROOT' => $machine,
            'RATEGURU_RESTORE_BACKUP_BIN' => heldRunGateStub($restoreScratch.'/bin/backup-gate', $gate, $restoreScratch.'/bin/backup-stub'),
        ]);
        $restore = heldRunStart($command, $env, $gate);
        heldRunAwait($restore);

        expect(hostInfrastructureLockState($machine))->toBe('shared');

        [$exit, $output] = prepRun(['--apply', '--target', 'staging-main'], prepMachineFixture($scratch, $machine));

        expect($exit)->toBe(1, $output);
        expect($output)->toContain('a target operation is running on this host');
        expect(prepLog($scratch, 'children'))->toBe([]);
        expect(prepLog($scratch, 'mutations'))->toBe([]);

        [$restoreExit, $restoreOutput] = heldRunRelease($restore);

        expect($restoreExit)->toBe(0, $restoreOutput);
        expect(restoreTargetHistory($restoreScratch))->not->toBe([]);
        expect(hostInfrastructureLockState($machine))->toBe('free');
    } finally {
        removeScratchDir($restoreScratch);
        prepCleanup($scratch);
    }
});

it('refuses a restore while Prepare is running, before it creates a workspace', function () {
    $scratch = prepScratchDir();
    $restoreScratch = restoreScratchDir();
    $machine = prepMachineDir($scratch);

    try {
        restoreTargetFixture($restoreScratch);

        $gate = $scratch.'/prepare-gate';
        $prepare = heldRunStart(['bash', prepScript(), '--apply', '--target', 'tits-guru'], prepMachineFixture($scratch, $machine, $gate), $gate);
        heldRunAwait($prepare);

        $result = restoreTargetApply($restoreScratch, ['RATEGURU_HOST_LOCK_ROOT' => $machine]);

        expect($result['exit'])->toBe(1, $result['output']);
        expect($result['output'])->toContain('a host-level operation is changing this host');

        // Nothing partial: no operation workspace, no guard, no history, and
        // the runtime it would have quiesced is still up.
        expect(glob($restoreScratch.'/run/restores/*/*') ?: [])->toBe([]);
        expect(File::exists(restoreGuardFile($restoreScratch)))->toBeFalse();
        expect(restoreTargetHistory($restoreScratch))->toBe([]);
        expect(restoreTargetMaintenanceActive($restoreScratch))->toBeFalse();

        [$prepareExit, $prepareOutput] = heldRunRelease($prepare);

        expect($prepareExit)->toBe(0, $prepareOutput);
    } finally {
        removeScratchDir($restoreScratch);
        prepCleanup($scratch);
    }
});

it('runs host-level operations one at a time: a second Prepare is refused while the first runs', function () {
    $scratch = prepScratchDir();
    $second = prepScratchDir();
    $machine = prepMachineDir($scratch);

    try {
        $gate = $scratch.'/prepare-gate';
        $prepare = heldRunStart(['bash', prepScript(), '--apply', '--target', 'tits-guru'], prepMachineFixture($scratch, $machine, $gate), $gate);
        heldRunAwait($prepare);

        [$exit, $output] = prepRun(['--apply', '--target', 'staging-main'], prepMachineFixture($second, $machine));

        expect($exit)->toBe(1, $output);
        expect($output)->toContain("another operation is already mutating this host's shared infrastructure");
        expect(prepLog($second, 'children'))->toBe([]);
        expect(prepLog($second, 'mutations'))->toBe([]);

        [$prepareExit, $prepareOutput] = heldRunRelease($prepare);

        expect($prepareExit)->toBe(0, $prepareOutput);

        [$exit, $output] = prepRun(['--apply', '--target', 'staging-main'], prepMachineFixture($second, $machine));

        expect($exit)->toBe(0, $output);
    } finally {
        prepCleanup($second);
        prepCleanup($scratch);
    }
});

it('releases the machine when a deployment is killed, once the last process holding it is gone', function () {
    $scratch = prepScratchDir();
    $deployScratch = deployOpsScratchDir();
    $machine = prepMachineDir($scratch);

    try {
        $gate = $scratch.'/deploy-gate';
        $deployment = deployOpsFullDeployment($deployScratch, envOverrides: [
            'RATEGURU_HOST_LOCK_ROOT' => $machine,
            'RATEGURU_HEALTH_CHECK_BIN' => heldRunGateStub($deployScratch.'/bin/health-check-gate', $gate),
        ]);
        $deploy = heldRunStart(['bash', $deployment['harness']], $deployment['env'], $gate);
        heldRunAwait($deploy);

        // SIGKILL: no trap, no handler, nothing of the script runs again.
        proc_terminate($deploy['process'], 9);
        heldRunFinish($deploy);

        // Its child inherited the descriptor and is still running the
        // deployment's work, so the machine is still — correctly — held.
        expect(hostInfrastructureLockState($machine))->toBe('shared');

        [$exit] = prepRun(['--apply', '--target', 'tits-guru'], prepMachineFixture($scratch, $machine));

        expect($exit)->toBe(1);
        expect(prepLog($scratch, 'mutations'))->toBe([]);

        // The kernel releases it with the last descriptor: no stale lock, no
        // cleanup step, nothing for an operator to delete.
        posix_kill(heldRunGatePid($deploy), 9);

        $deadline = microtime(true) + 10;
        while (hostInfrastructureLockState($machine) !== 'free' && microtime(true) < $deadline) {
            usleep(20_000);
        }

        expect(hostInfrastructureLockState($machine))->toBe('free');

        [$exit, $output] = prepRun(['--apply', '--target', 'tits-guru'], prepMachineFixture($scratch, $machine));

        expect($exit)->toBe(0, $output);
    } finally {
        deployOpsCleanup($deployScratch);
        prepCleanup($scratch);
    }
});

it('takes the machine exclusively, and tells a target operation apart from another host-level one', function () {
    $source = executableSourceLines(prepSource());

    expect($source)
        ->toContain('flock -n -x "${HOST_INFRASTRUCTURE_LOCK_FD}"')
        ->toContain('flock -n -s "${HOST_INFRASTRUCTURE_LOCK_FD}"');
});
