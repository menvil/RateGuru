<?php

use Illuminate\Support\Facades\File;
use Symfony\Component\Yaml\Yaml;

// =============================================================================
// What the controlled code alignment adds
// =============================================================================

it('adds exactly one restore action, two operator workflows and one server wrapper', function () {
    $workflows = collect(glob(base_path('.github/workflows/*.yml')) ?: [])
        ->map(static fn (string $path): string => basename($path))
        ->sort()
        ->values()
        ->all();

    expect($workflows)->toBe([
        // tits-guru's inbound SMTP receiver: its guarded activation, its
        // read-only verification and its rollback, guarded by
        // MailInboundWorkflowTest.
        'activate-tits-guru-inbound-smtp.yml',
        // tits-guru's outbound mail activation, its initial-launch rollback
        // and the first real delivery, guarded by the MailOutboundActivation*Test
        // and MailCanary*Test files.
        'activate-tits-guru-mail.yml',
        // The inbound mail health check, and below its schedule, guarded by
        // MailInboundHealthWorkflowTest.
        'check-tits-guru-inbound-mail-health.yml',
        'ci.yml',
        // tits-guru's public site over HTTPS: closed to the public again after
        // GO LIVE, guarded by PublicHttpsWorkflowTest.
        'close-tits-guru-public-site.yml',
        'configure-tits-guru.yml',
        'coverage.yml',
        'deploy-staging.yml',
        // GO LIVE of tits.guru, guarded by PublicHttpsWorkflowTest.
        'go-live-tits-guru.yml',
        // The one-time installation of the health check's read-only monitor
        // access, guarded by MailInboundHealthWorkflowTest.
        'install-tits-guru-inbound-mail-monitor.yml',
        // The installation of the inbound listener's certificate and its
        // renewal hook, guarded by MailInboundTlsTest.
        'install-tits-guru-inbound-mail-tls.yml',
        'prepare-production-host.yml',
        'prepare-staging-host.yml',
        // tits-guru's public HTTP site: its preparation, read-only
        // verification and rollback, guarded by PublicHttpWorkflowTest.
        'prepare-tits-guru-https.yml',
        'prepare-tits-guru-public-http.yml',
        'provision-tits-guru.yml',
        // Host recovery's own two operator workflows, added after this work
        // and guarded by RecoverWorkflowsTest. Named for their environment,
        // like every other operator-facing operation here.
        'recover-production.yml',
        'recover-staging.yml',
        // tits-guru's live public site brought to the current render, guarded
        // by PublicHttpsWorkflowTest.
        'refresh-tits-guru-public-site.yml',
        // The release of a recovered machine's held outbound mail, guarded by
        // ReleaseRecoveredOutboundWorkflowTest.
        'release-tits-guru-recovered-outbound.yml',
        'release.yml',
        'repair-production.yml',
        'repair-staging.yml',
        'restore-production.yml',
        'restore-staging.yml',
        'rollback-production.yml',
        'rollback-staging.yml',
        'rollback-tits-guru-https.yml',
        'rollback-tits-guru-inbound-smtp.yml',
        'rollback-tits-guru-mail-activation.yml',
        'rollback-tits-guru-public-http.yml',
        'send-tits-guru-mail-canary.yml',
        // The permanent read-only infrastructure verification, one per
        // environment, guarded by VerifyInfrastructureTest — and the live
        // proof that a held production target's mail is signed, guarded by
        // MailSigningTest.
        'verify-production-infrastructure.yml',
        'verify-production-mail-signing.yml',
        'verify-staging-infrastructure.yml',
        'verify-tits-guru-https.yml',
        'verify-tits-guru-inbound-smtp.yml',
        'verify-tits-guru-public-http.yml',
        // The watch over the copy of the media that a restore of it is made
        // from. It reaches no host. Guarded by WatchMediaCopyTest.
        'watch-media-copy.yml',
    ]);

    $actions = collect(glob(base_path('.github/actions/*'), GLOB_ONLYDIR) ?: [])
        ->map(static fn (string $path): string => basename($path))
        ->sort()
        ->values()
        ->all();

    expect($actions)->toBe([
        // The inbound receiver's transport, guarded by MailInboundWorkflowTest.
        'activate-rateguru-mail-inbound',
        // The outbound mail activation's transport and the canary's.
        'activate-rateguru-mail-outbound',
        'build-rateguru',
        'configure-rateguru-target',
        'deploy-rateguru',
        'prepare-rateguru-host',
        // The public HTTP site's transport, guarded by PublicHttpWorkflowTest.
        'prepare-rateguru-public-http',
        // The public site's HTTPS states' transport, guarded by PublicHttpsWorkflowTest.
        'prepare-rateguru-public-https',
        // The generic target provisioner's transport, added later and guarded
        // by ProvisionRateGuruTargetActionTest. It ships with no operator
        // workflow at all, which is why the workflow list above is unchanged.
        'provision-rateguru-target',
        'record-rateguru-deployment',
        'recover-rateguru-host',
        'recovery-host-preflight',
        // The transport of the release of a recovered machine's held outbound
        // mail: runs release-recovered-outbound and nothing else.
        'release-rateguru-recovered-outbound',
        'repair-rateguru-target',
        'restore-rateguru',
        'rollback-rateguru',
        'send-rateguru-mail-canary',
        'sentry-release',
        // Their one transport: runs verify-infrastructure and changes nothing.
        'verify-rateguru-infrastructure',
        // The signing acceptance's transport: runs verify-mail-signing --e2e.
        'verify-rateguru-mail-signing',
    ]);

    $wrappers = collect(glob(base_path('infrastructure/config/wrappers/*')) ?: [])
        ->map(static fn (string $path): string => basename($path))
        ->sort()
        ->values()
        ->all();

    expect($wrappers)->toBe([
        'rateguru-cleanup',
        'rateguru-deploy',
        'rateguru-nightwatch-deployment',
        'rateguru-restore',
        'rateguru-rollback',
    ]);

    // No new sudoers file: the restore grant extends the one that already
    // exists for this deploy account.
    $sudoers = collect(glob(base_path('infrastructure/config/sudoers/*')) ?: [])
        ->map(static fn (string $path): string => basename($path))
        ->sort()
        ->values()
        ->all();

    expect($sudoers)->toBe(['rateguru-deploy', 'rateguru-nightwatch-deployment']);

    // And no new server-side CLI at all: this is a GitHub/operator layer over
    // primitives already accepted on real staging.
    $scripts = collect(glob(base_path('infrastructure/scripts/*')) ?: [])
        ->filter(static fn (string $path): bool => is_file($path))
        ->map(static fn (string $path): string => basename($path))
        ->sort()
        ->values()
        ->all();

    // Three categories, not two: repository-only tooling is never installed on a
    // host, and for the environment template renderer that absence is a safety
    // property rather than an omission.
    $expected = [...requiredCliManifestNames(), ...sourcedLibraryNames(), ...repositoryOnlyScriptNames()];
    sort($expected);

    expect($scripts)->toBe($expected);
});

// =============================================================================
// ONE BUILD, ONE DEPLOY, ONE RESTORE
// =============================================================================

it('adds no second build, deployment or restore implementation', function () {
    // Every RELEASE build in this repository is
    // .github/actions/build-rateguru. ci.yml and coverage.yml are deliberately
    // excluded: they install dependencies to run the test suite, which is not
    // building a release and never produces a deployable artifact.
    $buildCallers = [];

    foreach (glob(base_path('.github/workflows/*.yml')) ?: [] as $path) {
        $name = basename($path);

        if (in_array($name, ['ci.yml', 'coverage.yml'], true)) {
            continue;
        }

        $source = File::get($path);

        if (str_contains($source, './.github/actions/build-rateguru')) {
            $buildCallers[] = $name;
        }

        // No operator workflow reimplements the build pipeline itself.
        foreach (['composer install', 'npm ci', 'npm run build'] as $mechanism) {
            expect($source)->not->toContain($mechanism);
        }
    }

    expect($buildCallers)->toContain('restore-staging.yml')
        ->toContain('restore-production.yml');

    // The alignment deploy is the ordinary deploy action and the ordinary
    // server-side deploy — there is no restore-deploy, historical-deploy or
    // recovery-deploy anywhere.
    foreach ([
        '.github/actions/restore-deploy-rateguru/action.yml',
        '.github/actions/align-rateguru/action.yml',
        'infrastructure/scripts/restore-deploy',
        'infrastructure/scripts/historical-deploy',
        'infrastructure/scripts/recovery-deploy',
        'infrastructure/scripts/align-target',
    ] as $path) {
        expect(File::exists(base_path($path)))->toBeFalse("{$path} would be a second deployment implementation");
    }

    // And the alignment is a MODE of deploy, not a fork of it: exactly one
    // extraction, one current switch and one PHP-FPM reload exist in the file.
    $deploy = File::get(base_path('infrastructure/scripts/deploy'));

    expect(substr_count($deploy, 'tar \\'))->toBe(1);
    expect(substr_count($deploy, 'mv -Tf \\'))->toBe(2, 'exactly the current switch and the previous update');
    expect(substr_count($deploy, "\nperform_deploy() {"))->toBe(1);
});

it('never builds an application on the VPS and stores no durable artifact archive', function () {
    // The host-side build ban is about the SERVER: nothing installed on a VPS
    // may compile an application. GitHub Actions is where every build happens,
    // so the workflow files are not in scope here — .github/workflows/ci.yml
    // installs dependencies to run tests, which is exactly right.
    $serverFiles = array_values(array_filter(array_merge(
        glob(base_path('infrastructure/scripts/*')) ?: [],
        glob(base_path('infrastructure/config/wrappers/*')) ?: [],
        glob(base_path('infrastructure/config/cron/*')) ?: [],
        glob(base_path('infrastructure/config/sudoers/*')) ?: [],
    ), 'is_file'));

    expect($serverFiles)->not->toBeEmpty();

    foreach ($serverFiles as $path) {
        // Executable lines only. These scripts legitimately DESCRIBE what the
        // GitHub build does ("composer install --no-dev, ...") in comments,
        // and a whole-file scan would forbid explaining the very boundary it
        // is enforcing.
        $source = executableSourceLines(File::get($path));

        // The recovery contract is exact source_sha + repository lockfiles +
        // mutable backup state, assembled in GitHub Actions and nowhere else.
        foreach ([
            'composer install',
            'composer update',
            'npm ci',
            'npm install',
            'npm run build',
            'git clone',
            'git checkout',
            'git fetch',
        ] as $forbidden) {
            expect($source)->not->toContain($forbidden);
        }
    }

    // The rejected durable artifact archive stays rejected everywhere.
    foreach (operationalFiles() as $path) {
        $source = File::get($path);

        foreach ([
            'rateguru-release-artifacts',
            'B2_ARTIFACT_',
            'ARTIFACT_BUCKET',
            'artifact_retention',
        ] as $rejected) {
            expect($source)->not->toContain($rejected);
        }
    }
});

// =============================================================================
// The operator never chooses a target or a commit
// =============================================================================

it('offers no target selector and no commit input anywhere', function () {
    foreach (glob(base_path('.github/workflows/*.yml')) ?: [] as $path) {
        $source = File::get($path);

        // The exact rejected shape: a workflow_dispatch choice listing target
        // IDs. Named workflows are the interface instead.
        expect($source)->not->toMatch('/options:\s*\n\s*-\s*staging-main/');
        expect($source)->not->toMatch('/options:\s*\n\s*-\s*tits-guru/');
    }

    $restoreWorkflows = [
        base_path('.github/workflows/restore-staging.yml'),
        base_path('.github/workflows/restore-production.yml'),
    ];

    foreach ($restoreWorkflows as $path) {
        $source = File::get($path);
        $workflow = Yaml::parse($source);

        // The required commit is never typed by a person: it flows from the
        // backup's own verified release.json through the restore state and the
        // action's output into the checkout.
        expect($source)->toContain('${{ needs.restore.outputs.required_source_sha }}');

        // Asserted against the parsed INPUTS, not the raw text: the workflow
        // legitimately passes a required_source_sha between jobs, and it is
        // only ever an operator input that would be wrong.
        $inputs = array_keys((array) data_get($workflow, 'on.workflow_dispatch.inputs'));

        expect($inputs)->toBe(
            basename($path) === 'restore-production.yml'
                ? ['mode', 'source', 'backup', 'operation', 'confirmation']
                : ['mode', 'source', 'backup', 'operation'],
        );
    }
});

// =============================================================================
// The guard is never bypassed
// =============================================================================

it('makes every ordinary target mutation refuse while a restore guard exists', function () {
    // One call each, and it is the COMBINED gate: an ordinary operation does
    // not care whether a restore or a host recovery owns the target, only that
    // one does. A per-guard call at each site is what would eventually leave
    // one script checking five guards and another checking four.
    foreach (['backup', 'deploy', 'rollback', 'cleanup'] as $script) {
        $source = File::get(base_path('infrastructure/scripts/'.$script));

        expect(substr_count($source, 'assert_no_operation_hold'))->toBe(
            1,
            "{$script} must consult the data-operation guards exactly once",
        );

        expect($source)->not->toContain('assert_no_restore_hold')
            ->not->toContain('assert_no_recovery_hold');
    }

    // And the combined gate really consults both, plus the impossible
    // both-at-once state — in that ORDER, which is the part that matters.
    // Both guards present is a state no single-guard refusal describes
    // correctly, so it has to be reported before either individual one gets
    // there first; asserting mere presence would let that ordering be lost
    // silently.
    $gate = shellFunctionBody(File::get(base_path('infrastructure/scripts/common')), 'assert_no_operation_hold');

    $positions = [];

    foreach ([
        'assert_no_conflicting_operation_holds',
        'assert_no_restore_hold',
        'assert_no_recovery_hold',
    ] as $call) {
        $position = mb_strpos($gate, $call);

        expect($position)->not->toBeFalse("assert_no_operation_hold does not call {$call}");

        $positions[$call] = $position;
    }

    expect(array_values($positions))
        ->toBe(collect($positions)->sort()->values()->all(), 'the combined gate consults its guards out of order');

    // And each one does it BEFORE its own first mutation, measured inside the
    // pipeline function that actually runs them.
    $deploy = shellFunctionBody(File::get(base_path('infrastructure/scripts/deploy')), 'perform_deploy');

    expect(mb_strpos($deploy, 'assert_no_operation_hold'))
        ->toBeLessThan(mb_strpos($deploy, 'append_history \\'));

    $rollback = shellFunctionBody(File::get(base_path('infrastructure/scripts/rollback')), 'perform_rollback');

    expect(mb_strpos($rollback, 'assert_no_operation_hold'))
        ->toBeLessThan(mb_strpos($rollback, 'validate_releases_root'));

    $cleanup = shellFunctionBody(File::get(base_path('infrastructure/scripts/cleanup')), 'perform_apply');

    expect(mb_strpos($cleanup, 'assert_no_operation_hold'))
        ->toBeLessThan(mb_strpos($cleanup, 'ensure_pinned_file_exists'));

    // Each refusal is also under the target's own deployment lock, so it
    // cannot race a restore that is about to take the same lock.
    foreach ([$deploy, $rollback, $cleanup] as $pipeline) {
        expect(mb_strpos($pipeline, 'acquire_deployment_lock'))
            ->toBeLessThan(mb_strpos($pipeline, 'assert_no_operation_hold'));
    }

    // Only restore-target may write or clear a guard. Nothing else in the
    // repository touches it.
    foreach (operationalFiles() as $path) {
        if (basename($path) === 'restore-target' || basename($path) === 'common') {
            continue;
        }

        foreach (['write_restore_guard', 'clear_restore_guard'] as $forbidden) {
            expect(File::get($path))->not->toContain($forbidden);
        }
    }
});

it('never migrates, health-checks or resumes a target during a controlled alignment', function () {
    $deploy = File::get(base_path('infrastructure/scripts/deploy'));

    // The alignment path returns from perform_deploy before the ordinary
    // post-switch sequence — that ordering is the guarantee.
    $fork = mb_strpos($deploy, 'if restore_alignment_mode; then'.PHP_EOL.'        finalize_restore_alignment');

    expect($fork)->not->toBeFalse('the post-switch fork is missing');
    expect($fork)->toBeLessThan(mb_strpos($deploy, '"${HEALTH_CHECK_BIN}"'));
    expect($fork)->toBeLessThan(mb_strpos($deploy, 'perform_queue_transition'.PHP_EOL.PHP_EOL));

    // And the mutually-exclusive rule is enforced in parsing, before anything
    // is resolved or locked.
    expect($deploy)->toContain('--migrate and --restore-operation are mutually exclusive');
    expect(mb_strpos($deploy, '--migrate and --restore-operation are mutually exclusive'))
        ->toBeLessThan(mb_strpos($deploy, "\nperform_deploy() {"));

    // finalize_restore_alignment does none of the resuming actions.
    //
    // Through shellFunctionBody, which asserts both markers were actually found.
    // Raw mb_strpos here would turn a renamed function into `false`, which
    // mb_substr reads as offset 0 — and the scan below would then "pass" while
    // describing the whole file instead of that one function.
    $section = shellFunctionBody($deploy, 'finalize_restore_alignment');

    foreach ([
        'HEALTH_CHECK_BIN',
        'perform_queue_transition',
        'artisan up',
        'supervisorctl start',
        'clear_restore_guard',
        'cron.d',
        'artisan migrate',
    ] as $forbidden) {
        expect($section)->not->toContain($forbidden);
    }
});

// =============================================================================
// No Recover, no production activation
// =============================================================================

it('keeps the restore operator surface free of Recover Host', function () {
    // Host recovery has its own transport action and its own operator
    // workflows still to come. The RESTORE surface must not grow either: the
    // restore workflows drive restore-target and nothing else.
    foreach (glob(base_path('.github/workflows/restore-*.yml')) ?: [] as $path) {
        expect(File::get($path))->not->toContain('recover-host')
            ->not->toContain('recover-rateguru-host');
    }

    // --inspect refuses the two guard states that need manual recovery rather
    // than a deployment, and says so — including that Repair Target is not a
    // way out of either, because it refuses any target under a restore guard.
    expect(File::get(base_path('infrastructure/scripts/restore-target')))
        ->toContain('Repair Target is not a way out either');
});

it('activates no production target, provisions nothing and changes no DNS', function () {
    $registry = json_decode(File::get(base_path('infrastructure/config/deployment-targets.json')), true);

    // tits-guru's activation was a reviewed registry change of its own, not
    // anything this surface does.
    expect($registry['targets']['tits-guru']['lifecycle'])->toBe('active');

    foreach (operationalFiles() as $path) {
        $source = File::get($path);

        foreach (['cloudflare', 'route53', 'dns_record', 'certbot --force-renewal'] as $forbidden) {
            expect($source)->not->toContain($forbidden);
        }
    }
});

// =============================================================================
// The blast radius of this phase
// =============================================================================

it('keeps the operator surface out of the primitives that swap the data', function () {
    // The restore mechanics were accepted on a real destructive staging run.
    // The operator surface adds --inspect and one machine-readable result line
    // to restore-target, and NOTHING to the primitives underneath it.
    //
    // Asserted as an end state rather than as a diff. Expressed as "these files
    // did not change", this guard fired on every later branch that touched a
    // primitive for a reason of its own — which is how a guard stops describing
    // its own subject and starts blocking work it has no opinion about.
    foreach ([
        'backup',
        'backup-cycle',
        'offsite-backup',
        'offsite-retention',
        'offsite-restore-test',
        'restore-test',
        'fetch-backup',
        'verify-backup',
        'restore-database',
        'restore-storage',
    ] as $primitive) {
        $source = executableSourceLines(File::get(base_path('infrastructure/scripts/'.$primitive)));

        foreach ([
            'RATEGURU_RESTORE_RESULT',
            'continue-held',
            '--inspect',
            'assert_restore_alignment_operation',
            'assert_runtime_still_held',
            'workflow_dispatch',
        ] as $operatorSurface) {
            expect(str_contains($source, $operatorSurface))->toBeFalse(
                "{$primitive} must carry no operator surface: {$operatorSurface}",
            );
        }
    }

    // The configuration stays diff-bounded, because nothing on the restore side
    // ever has a legitimate reason to change a cron entry or the queue program.
    // The registry and the backup cron rendered from it are not on the list:
    // a target's activation changes both, and that no restore path writes the
    // registry is asserted by RestoreWorkflowsTest.
    $changed = branchChangedCodeFiles();

    foreach ([
        // The staging Supervisor program is not here: it became a group of the
        // default and media workers, which every restore and recovery path
        // already addresses as <program>:*. DeploymentTargetRegistryTest
        // asserts what it declares.
        'infrastructure/config/cron/rateguru-staging-scheduler',
    ] as $untouched) {
        expect($changed)->not->toContain($untouched);
    }
})->skip(fn (): bool => branchBaseRevision() === null,
    'requires the PR base SHA or an origin/develop reference');

it('does not weaken the ordinary deploy, rollback or cleanup contract', function () {
    // Every one of these must still be exactly what it was, apart from the
    // one fail-closed refusal and (for deploy) the explicit alignment mode.
    $deploy = File::get(base_path('infrastructure/scripts/deploy'));

    // The normal path still health checks, still transitions the queue, and
    // still records an ordinary successful deployment.
    expect($deploy)
        ->toContain('deployment health check failed')
        ->toContain('perform_queue_transition')
        ->toContain('DEPLOY_HISTORY_FINISH_EVENT="deployment-finished"')
        ->toContain('DEPLOY_HISTORY_START_EVENT="deployment-started"');

    // Alignment is opt-in and empty by default, so a normal deployment takes
    // the identical code path it always did.
    expect($deploy)
        ->toContain('RESTORE_OPERATION_ID=""')
        ->toContain('restore_alignment_mode() {');

    $rollback = File::get(base_path('infrastructure/scripts/rollback'));
    expect($rollback)
        ->toContain('rollback health check failed')
        ->toContain('--previous');

    $cleanup = File::get(base_path('infrastructure/scripts/cleanup'));
    expect($cleanup)->toContain('run_dry_run');
});

it('ships the runbooks and points the README and roadmap at them', function () {
    expect(File::exists(base_path('infrastructure/runbooks/restore-target.md')))->toBeTrue();
    expect(File::exists(base_path('infrastructure/runbooks/github-restore.md')))->toBeTrue();

    $runbook = File::get(base_path('infrastructure/runbooks/github-restore.md'));

    // The three operations documentation must never blur together.
    expect($runbook)
        ->toContain('RESTORE TARGET DATA')
        ->toContain('CONTROLLED CODE ALIGNMENT')
        ->toContain('RECOVER HOST')
        ->toContain('continue-held')
        ->toContain('RESTORE tits-guru')
        ->toContain('RESTORE_WRAPPER');

    expect(File::get(base_path('infrastructure/README.md')))
        ->toContain('runbooks/github-restore.md');

    $roadmap = File::get(base_path('infrastructure/ROADMAP.md'));

    expect($roadmap)
        ->toContain('7.3 Restore Target Data — ACCEPTED')
        ->toContain('7.4 GitHub Restore actions')
        ->toContain('runbooks/github-restore.md');

    // Implemented, not accepted: CI proves the structure, only a real GitHub
    // staging run proves the pipeline.
    expect(preg_replace('/\s+/', ' ', $roadmap))
        ->toContain('implemented, awaiting real GitHub staging acceptance');
});
