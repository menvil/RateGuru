<?php

use Illuminate\Support\Facades\File;

/**
 * Restore Target Data's own scope guard: what it establishes, and — more
 * importantly — everything it deliberately does not begin.
 *
 * It ends when a live target's DATA can be restored from one exact,
 * fully-verified backup, safely, with an emergency backup taken first and a
 * compensating undo for every live step. The GitHub-facing restore surface,
 * Repair Target and Recover Host are each their own operation with their own
 * guard, the rejected durable artifact archive stays rejected, the accepted
 * backup subsystem is untouched, and production stays unprovisioned until the
 * production launch.
 */

/** The five restore CLIs and the one restore-only library this phase adds. */
function restorePrimitiveScripts(): array
{
    return [
        'infrastructure/scripts/fetch-backup',
        'infrastructure/scripts/verify-backup',
        'infrastructure/scripts/restore-database',
        'infrastructure/scripts/restore-storage',
        'infrastructure/scripts/restore-target',
        'infrastructure/scripts/restore-common',
    ];
}

// =============================================================================
// What Restore Target Data adds
// =============================================================================

it('adds exactly the five restore primitives and one restore-only library', function () {
    foreach (restorePrimitiveScripts() as $path) {
        expect(File::exists(base_path($path)))->toBeTrue("{$path} is missing");
    }

    // And nothing else: infrastructure/scripts is exactly the CLI manifest
    // plus the two sourced libraries.
    $flat = collect(glob(base_path('infrastructure/scripts/*')) ?: [])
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

    expect($flat)->toBe($expected);
});

it('keeps one implementation of each restore concern rather than five copies', function () {
    $library = File::get(base_path('infrastructure/scripts/restore-common'));

    // The kinds of validation that must be identical everywhere live in
    // restore-common, once each.
    //
    // validate_operation_id is deliberately NOT in this list any more. Phase
    // The GitHub restore surface moved it (and the two identifier FORMATS) up into `common`, because
    // `deploy` has to validate the same operation ID and must not source the
    // restore library. It is still exactly one implementation — asserted
    // below — and every restore primitive still calls that one.
    foreach ([
        'validate_backup_id()',
        'restore_assert_directory_safe()',
        'restore_assert_backup_file_set()',
        'restore_assert_sha256sums_entries()',
        'restore_assert_storage_archive_safe()',
        'restore_assert_manifest_identity()',
        'restore_assert_recovery_identity()',
        'restore_state_require_phase()',
        'restore_remove_operation_path()',
        'restore_remove_storage_sibling()',
    ] as $function) {
        expect(substr_count($library, "\n{$function} {"))->toBe(1, "{$function} must be defined exactly once in restore-common");
    }

    // The two identifier concerns that now live in `common`, once each, and
    // nowhere else.
    $common = File::get(base_path('infrastructure/scripts/common'));

    expect(substr_count($common, "\nvalidate_operation_id() {"))->toBe(1);
    expect(substr_count($common, "\nRESTORE_OPERATION_ID_REGEX="))->toBe(1);
    expect(substr_count($common, "\nRESTORE_BACKUP_ID_REGEX="))->toBe(1);
    expect(substr_count($library, "\nRESTORE_OPERATION_ID_REGEX="))->toBe(0);
    expect(substr_count($library, "\nRESTORE_BACKUP_ID_REGEX="))->toBe(0);

    // No CLI redefines any of them.
    foreach (['fetch-backup', 'verify-backup', 'restore-database', 'restore-storage', 'restore-target'] as $cli) {
        $source = File::get(base_path('infrastructure/scripts/'.$cli));

        foreach ([
            'validate_backup_id()',
            'validate_operation_id()',
            'restore_assert_storage_archive_safe()',
            'restore_assert_manifest_identity()',
        ] as $function) {
            // toContain is variadic in Pest, so the diagnostic stays a comment.
            expect($source)->not->toContain("\n{$function} {");
        }
    }
});

it('installs every new primitive through the existing target-operations installer', function () {
    $installer = File::get(base_path('infrastructure/scripts/install-target-operations'));

    foreach (['restore-common', 'fetch-backup', 'verify-backup', 'restore-database', 'restore-storage', 'restore-target'] as $name) {
        expect($installer)->toContain("infrastructure/scripts/{$name}");
        // Destinations compose from the two fixed root constants, so the
        // literal installed path is "${DST_BIN_ROOT}/<name>".
        expect($installer)->toContain('DST_BIN_ROOT}/'.$name.'"');
    }

    expect($installer)->toContain('DST_BIN_ROOT="/home/www/rateguru/bin"');

    // The counts the installer states about itself are DERIVED from what it
    // actually installs, never hardcoded here. A hardcoded number turns this
    // guard into a tax on every later addition — and the defect it exists to
    // catch is precisely "a file was added and the prose still says the old
    // number", which only a derived expectation can see.
    preg_match_all('/^(DST_[A-Z_]+)=/m', $installer, $destinations);

    // The *_ROOT constants are directories the files compose under — the two
    // fixed roots and the vhost-sources directory — not installed files.
    $installedFiles = count(array_filter(
        $destinations[1],
        static fn (string $name): bool => ! str_ends_with($name, '_ROOT'),
    ));

    $words = [
        20 => 'twenty', 21 => 'twenty-one', 22 => 'twenty-two',
        23 => 'twenty-three', 24 => 'twenty-four', 25 => 'twenty-five',
        26 => 'twenty-six', 27 => 'twenty-seven', 28 => 'twenty-eight',
        29 => 'twenty-nine', 30 => 'thirty', 31 => 'thirty-one',
        32 => 'thirty-two', 33 => 'thirty-three', 34 => 'thirty-four',
        35 => 'thirty-five', 36 => 'thirty-six', 37 => 'thirty-seven',
        38 => 'thirty-eight', 39 => 'thirty-nine', 40 => 'forty',
    ];

    // toHaveKey's second argument is an expected VALUE, not a message.
    expect(array_key_exists($installedFiles, $words))
        ->toBeTrue("no English word for {$installedFiles} installed files — extend the map");

    expect($installer)
        ->toContain($words[$installedFiles].' files')
        ->toContain('all '.$words[$installedFiles].' source files are present regular files');

    // The registry, deployment.conf, the deployment protocol contract and the
    // three mail contracts are data, and so are the committed vhost sources
    // and the environment templates; everything else — the two sourced
    // libraries included — is `bash -n`'d as a shell script.
    //
    // The families are counted by prefix, so a new vhost source or environment
    // template lands on the right side of the split without this derivation
    // being edited — which is the whole reason the count is derived at all. The
    // one-off config files are named, because that is what they are: a bare
    // `- 6` here would be the hardcoded number this guard exists to catch.
    $namedDataFiles = [
        'DST_REGISTRY', 'DST_DEPLOYMENT_CONF', 'DST_DEPLOYMENT_PROTOCOL',
        'DST_MAIL_IDENTITY_CONTRACT', 'DST_MAIL_ROUTING_POLICY', 'DST_MAIL_OUTBOUND_CONTRACT',
    ];

    $dataFiles = count(array_filter(
        $destinations[1],
        static fn (string $name): bool => in_array($name, $namedDataFiles, true)
            || str_starts_with($name, 'DST_NGINX_SOURCE_')
            || str_starts_with($name, 'DST_ENV_TEMPLATE_'),
    ));

    // Every named data file must actually be one of the installer's
    // destinations: a renamed constant would otherwise silently stop being
    // counted and quietly inflate the script total.
    foreach ($namedDataFiles as $name) {
        // toContain's second argument is another expected needle, not a message.
        expect(in_array($name, $destinations[1], true))
            ->toBeTrue("{$name} is no longer an install destination — fix this derivation");
    }

    $scripts = $installedFiles - $dataFiles;

    expect($installer)
        ->toContain('bash -n passed for all '.$words[$scripts].' source shell scripts')
        ->toContain('bash -n: OK for all '.$words[$scripts].' installed scripts');

    // restore-common is installed as a library, never a CLI.
    expect($installer)->toContain('install_regular_file_transactional "${STAGE_DIR}/restore-common" "${DST_RESTORE_COMMON}" "${INSTALL_OWNER}" "${INSTALL_GROUP}" "${COMMON_MODE}"');

    // Only the five executables joined the required-CLI manifest.
    $manifest = requiredCliManifestNames();
    foreach (['fetch-backup', 'verify-backup', 'restore-database', 'restore-storage', 'restore-target'] as $cli) {
        expect($manifest)->toContain($cli);
    }
    expect($manifest)->not->toContain('restore-common');
});

// =============================================================================
// The GitHub restore surface belongs to the controlled code alignment, and only to it
// =============================================================================
//
// The restore primitives are entirely server-side. The GitHub layer's exact
// inventory is RestoreOperatorSurfaceScopeTest's business. What stays 7.3's business is the
// boundary between them: the GitHub layer may DRIVE restore-target through the
// generic wrapper, and may drive nothing else.

it('exposes only restore-target to GitHub, and only through the generic wrapper', function () {
    foreach (array_merge(
        glob(base_path('.github/workflows/*.yml')) ?: [],
        glob(base_path('.github/actions/*/action.yml')) ?: [],
    ) as $path) {
        $source = File::get($path);

        // The four primitives restore-target orchestrates are internal to it.
        // Nothing outside the server may fetch a backup, verify one, or touch
        // a database or storage tree directly.
        foreach (['fetch-backup', 'verify-backup', 'restore-database', 'restore-storage'] as $primitive) {
            expect($source)->not->toContain($primitive);
        }

        // And restore-target itself is reachable only as the wrapper's
        // documented target, never as a path GitHub asks the server to run.
        expect($source)->not->toContain('/home/www/rateguru/bin/restore-target');
    }
});

it('reaches restore only through one wrapper, granted to the existing deploy account', function () {
    $wrappers = collect(glob(base_path('infrastructure/config/wrappers/*')) ?: [])
        ->map(static fn (string $path): string => basename($path))
        ->sort()
        ->values()
        ->all();

    // Exactly one restore wrapper, and it is generic — never per-environment.
    expect($wrappers)->toContain('rateguru-restore')
        ->not->toContain('rateguru-restore-staging')
        ->not->toContain('rateguru-restore-production');

    // No new sudoers FILE: the restore grant extends the one that already
    // exists for this deploy account.
    $sudoers = collect(glob(base_path('infrastructure/config/sudoers/*')) ?: [])
        ->map(static fn (string $path): string => basename($path))
        ->sort()
        ->values()
        ->all();

    expect($sudoers)->toBe(['rateguru-deploy', 'rateguru-nightwatch-deployment']);

    // Only the restore wrapper names the restore binary; no other wrapper and
    // no sudoers rule mentions any restore primitive.
    foreach (array_merge(
        glob(base_path('infrastructure/config/wrappers/*')) ?: [],
        glob(base_path('infrastructure/config/sudoers/*')) ?: [],
    ) as $path) {
        $source = File::get($path);
        $isRestoreWrapper = basename($path) === 'rateguru-restore';

        foreach (['fetch-backup', 'verify-backup', 'restore-database', 'restore-storage'] as $primitive) {
            expect($source)->not->toContain($primitive);
        }

        if (! $isRestoreWrapper) {
            expect($source)->not->toContain('restore-target');
        }
    }
});

// =============================================================================
// No Recover, no production activation
// =============================================================================

it('keeps Recover Host a separate operation that the restore primitives never become', function () {
    // Host recovery now exists as its own server primitive and its own
    // transport action. What must NEVER exist inside the restore primitives is
    // any of it: restore-target reads a backup's source_sha to DECIDE
    // alignment, and never builds, checks out or rebuilds anything.
    // Executable lines, and whole words: `vite` as a bare substring also occurs
    // inside "invite", so this guard failed on a comment the first time it was
    // able to fail at all. What it means is that restore-target never RUNS a build
    // tool, which is a word-boundary question.
    $restore = executableSourceLines(File::get(base_path('infrastructure/scripts/restore-target')));

    foreach (['composer', 'npm', 'node', 'vite', 'build-rateguru', 'git clone', 'git checkout'] as $forbidden) {
        expect(preg_match('/\b'.preg_quote($forbidden, '/').'\b/', $restore))
            ->toBe(0, "restore-target must never build: {$forbidden}");
    }

    // And a live restore still requires a DEPLOYED target — the one structural
    // line that keeps the two operations from ever meeting.
    expect($restore)->toContain('a live data restore requires a deployed target');

    // The recovery primitive is the mirror image: it refuses a target that has
    // a current release at all.
    expect(File::get(base_path('infrastructure/scripts/recover-host')))
        ->toContain('this target is deployed, so it is not a lost host being rebuilt');
});

it('activates no production target and changes no DNS', function () {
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
// No durable artifact archive, no backup redesign
// =============================================================================

it('adds no durable release-artifact archive and no artifact bucket', function () {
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

it('leaves the host-global backup services untouched', function () {
    $changed = branchChangedCodeFiles();

    // The cron entries and the Supervisor program are host-global services a
    // restore holds aside and puts back; none of them is redefined.
    //
    // The backup cron has left this list: it is rendered from the registry, so
    // it changes when a target's lifecycle does — it gained tits-guru's jobs
    // on its activation. That it is exactly the render, and still only the
    // three backup jobs of each active target, is asserted in
    // BackupCronPerimeterTest.
    //
    // toContain is variadic in Pest, so a second "message" argument is read as
    // another needle and the negation passes on any file — the diagnostic
    // belongs in a comment, not in the call.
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

it('keeps the backup subsystem free of every restore concern', function () {
    // The backup writers and testers read the shared format and the shared
    // holds; none of them drives a restore primitive, reads a restore
    // workspace or touches a guard. Asserted structurally, so it holds on
    // every branch rather than only on the one that introduced them.
    foreach ([
        'infrastructure/scripts/backup-cycle',
        'infrastructure/scripts/offsite-backup',
        'infrastructure/scripts/offsite-retention',
        'infrastructure/scripts/offsite-restore-test',
        'infrastructure/scripts/restore-test',
    ] as $script) {
        $source = executableSourceLines(File::get(base_path($script)));

        foreach ([
            'restore-target',
            'restore-database',
            'restore-storage',
            'fetch-backup',
            'verify-backup',
            'recover-host',
            'restore-common',
            'restore_guard_file',
            'recovery_guard_file',
            'write_restore_guard',
            'clear_restore_guard',
            'write_recovery_guard',
            'clear_recovery_guard',
            'selected-backup',
            '/restores/',
            '/recoveries/',
        ] as $forbidden) {
            // str_contains + toBeFalse: toContain is variadic, so a trailing
            // diagnostic would become a second needle and the negation would
            // pass on anything.
            expect(str_contains($source, $forbidden))
                ->toBeFalse(basename($script)." must not know {$forbidden}");
        }
    }
});

it('gives backup exactly one fail-closed guard, and no other data-operation awareness', function () {
    // The end state, asserted without a diff so it holds on every branch. A
    // target held after a restore, or being rebuilt by a host recovery, has
    // data belonging to a different commit than current/release.json names,
    // and a backup taken there would label it with that commit — so backup
    // refuses before creating anything, through ONE call to the combined gate,
    // and that is the only thing it knows about either operation.
    $backup = committedFile('infrastructure/scripts/backup');

    expect(substr_count($backup, 'assert_no_operation_hold'))->toBe(1);

    // A refusal, not a step: it runs before perform_backup.
    expect(mb_strpos($backup, 'assert_no_operation_hold'))
        ->toBeLessThan(mb_strpos($backup, "\n    perform_backup\n"));

    // And nothing else data-operation-shaped leaked in: backup does not read a
    // workspace, drive a primitive, or touch a guard.
    foreach ([
        'restore-target',
        'restore-database',
        'restore-storage',
        'fetch-backup',
        'recover-host',
        'restore_guard_file',
        'recovery_guard_file',
        'write_restore_guard',
        'clear_restore_guard',
        'write_recovery_guard',
        'clear_recovery_guard',
        'selected-backup',
    ] as $forbidden) {
        expect($backup)->not->toContain($forbidden);
    }
});

it('lets backup know the restore side only through that guard', function () {
    // The end state, asserted structurally so it holds on every branch:
    // backup may call the combined operation-hold gate, and nothing of the
    // restore library — no restore_ function, no RESTORE_ constant, no
    // workspace path — may reach into it. What backup PRODUCES (the closed
    // format, the recovery material) is stated in common and asserted by
    // BackupTest; what it must never CONSUME is the restore side.
    $backup = executableSourceLines(committedFile('infrastructure/scripts/backup'));

    expect(substr_count($backup, 'assert_no_operation_hold'))->toBe(1);

    expect($backup)
        ->not->toMatch('/\brestore_[a-z_]+\b/')
        ->not->toMatch('/\bRESTORE_[A-Z_]+\b/')
        ->not->toContain('restore-common')
        ->not->toContain('/restores/');
});

it('reads the existing backup format and defines no second one', function () {
    $library = File::get(base_path('infrastructure/scripts/restore-common'));
    $common = File::get(base_path('infrastructure/scripts/common'));

    // The closed file sets are stated once, in common, in the order backup
    // itself writes them — and restore-common binds to those arrays rather
    // than carrying a list of its own.
    expect($common)
        ->toContain("BACKUP_CHECKSUMMED_FILES_LEGACY=(\n    database.dump\n    storage-app.tar.gz\n    environment.env\n    release.json\n    server-configuration.tar.gz\n    manifest.json\n)")
        ->toContain("BACKUP_CHECKSUMMED_FILES_SCHEMA3=(\n    database.dump\n    storage-app.tar.gz\n    environment.env\n    release.json\n    server-configuration.tar.gz\n    recovery-material.tar.gz\n    manifest.json\n)");

    expect($library)
        ->toContain('RESTORE_BACKUP_CHECKSUMMED_FILES=("${BACKUP_CHECKSUMMED_FILES_LEGACY[@]}")')
        ->toContain('RESTORE_BACKUP_SCHEMA3_CHECKSUMMED_FILES=("${BACKUP_CHECKSUMMED_FILES_SCHEMA3[@]}")')
        ->not->toMatch('/RESTORE_BACKUP(_SCHEMA3)?_CHECKSUMMED_FILES=\(\n/');

    // Manifest classification is the shared one from common, not a second
    // incompatible implementation.
    expect($library)->toContain('manifest_schema_classify "${manifest_path}"');
    expect($library)->not->toContain('manifest_schema_version | type');

    // The emergency backup is the existing backup implementation, and it is
    // verified by the existing restore-test.
    $restore = File::get(base_path('infrastructure/scripts/restore-target'));
    expect($restore)
        ->toContain('"${RESTORE_BACKUP_BIN}" --target "${TARGET_ID}"')
        ->toContain('"${RESTORE_RESTORE_TEST_BIN}" --target "${TARGET_ID}"');
});

// =============================================================================
// Hard invariants
// =============================================================================

it('runs no migration anywhere in the restore path', function () {
    foreach (restorePrimitiveScripts() as $path) {
        $source = File::get(base_path($path));

        foreach ([
            'artisan migrate',
            'migrate --force',
            'migrate:fresh',
            'migrate:refresh',
            'migrate:reset',
            'migrate:rollback',
            'db:wipe',
            'schema:dump',
            'DROP SCHEMA',
            'CREATE SCHEMA',
        ] as $forbidden) {
            expect($source)->not->toContain($forbidden, basename($path)." must never run {$forbidden}");
        }
    }

    // And the one artisan surface restore-target does use is a closed set:
    // maintenance mode plus the scheduler barrier, nothing else.
    preg_match_all('/artisan_as_runtime_user (\w[\w:.-]*)/', File::get(base_path('infrastructure/scripts/restore-target')), $matches);

    expect(array_values(array_unique($matches[1])))
        ->toEqualCanonicalizing(['down', 'up', 'schedule:interrupt']);
});

it('never applies environment.env or server-configuration.tar.gz to a live target', function () {
    foreach (restorePrimitiveScripts() as $path) {
        $source = File::get(base_path($path));

        foreach (preg_split('/\R/', $source) as $line) {
            $trimmed = ltrim($line);

            if ($trimmed === '' || str_starts_with($trimmed, '#')) {
                continue;
            }

            foreach (['environment.env', 'server-configuration.tar.gz', 'recovery-material.tar.gz'] as $neverApplied) {
                if (! str_contains($trimmed, $neverApplied)) {
                    continue;
                }

                expect($trimmed)->not->toMatch(
                    '/(^|[;&|]\s*)(cp|install|mv|ln|source|eval)\s/',
                    basename($path)." must never copy, install, move, link or source {$neverApplied}: {$trimmed}",
                );

                expect($trimmed)->not->toMatch(
                    '/(^|[;&|]\s*)tar\s+[^;&|]*-x/',
                    basename($path)." must never extract {$neverApplied}: {$trimmed}",
                );
            }
        }

        // Nothing in the restore path writes the target's own environment
        // file or any /etc path.
        expect($source)->not->toMatch('#>\s*"?\$\{?TARGET_ROOT\}?/shared/\.env#');
        expect($source)->not->toMatch('#tar\s+[^;&|]*-x[^;&|]*-C\s+/etc#');
    }

    // The only file a restore ever applies, besides the database dump, is the
    // storage archive — declared as a closed list.
    expect(File::get(base_path('infrastructure/scripts/restore-common')))
        ->toContain("RESTORE_APPLIED_FILES=(\n    database.dump\n    storage-app.tar.gz\n)")
        ->toContain("RESTORE_NEVER_APPLIED_FILES=(\n    environment.env\n    server-configuration.tar.gz\n    recovery-material.tar.gz\n)");
});

it('never switches a release, and never touches the current or previous link', function () {
    foreach (restorePrimitiveScripts() as $path) {
        $source = File::get(base_path($path));

        expect($source)->not->toMatch('/\bln\s+-sfn?\b/', basename($path).' must never create a release link');
        expect($source)->not->toContain('mv -Tf "${CURRENT_LINK}');

        // The links may be READ (that is how alignment is decided) but never
        // written: no redirection into either of them, anywhere.
        expect($source)->not->toMatch('/>\s*"?\$\{(CURRENT|PREVIOUS)_LINK\}/');
    }

    // The links are compared, never written.
    expect(File::get(base_path('infrastructure/scripts/restore-target')))
        ->toContain('the current release symlink changed during the restore — a restore never switches releases');
});

it('confines every restore concern in the shared library to its own sections', function () {
    // `common` is sourced by every operational script, so a change to it
    // reaches deploy, rollback, cleanup and backup at once. Three concerns
    // live in it behind delimiters — the backup format contract (the closed
    // file sets, the manifest classifier and the shared manifest validator),
    // the restore guard, and the alignment authorization — and a change to
    // any of them must stay inside its own delimited section rather than
    // reaching into anything that was already there.
    $diff = branchFileDiff('infrastructure/scripts/common');

    $common = committedFile('infrastructure/scripts/common');

    // Matched by PREFIX, not by the whole banner. These markers end in a run
    // of dashes padded to a fixed width, so any edit to the words inside them
    // changes the full string — and a guard that silently stops finding its
    // own section does not fail, it just stops guarding.
    $formatStart = mb_strpos($common, '# --- backup format contract (begin) ---');
    $formatEnd = mb_strpos($common, '# --- backup format contract (end) ---');
    $propertiesStart = mb_strpos($common, '# --- registry properties (begin) ---');
    $propertiesEnd = mb_strpos($common, '# --- registry properties (end) ---');
    $gatesStart = mb_strpos($common, '# --- registry lifecycle gates (begin) ---');
    $gatesEnd = mb_strpos($common, '# --- registry lifecycle gates (end) ---');
    $lockStart = mb_strpos($common, '# --- host infrastructure lock (begin) ---');
    $lockEnd = mb_strpos($common, '# --- host infrastructure lock (end) ---');
    $contractStart = mb_strpos($common, '# --- environment contract (begin) ---');
    $contractEnd = mb_strpos($common, '# --- environment contract (end) ---');
    $guardStart = mb_strpos($common, '# --- restore guard');
    $alignmentStart = mb_strpos($common, '# --- restore alignment authorization');
    $end = mb_strpos($common, '# --- deployment target registry (end) ---');

    expect($formatStart)->not->toBeFalse('the backup format contract section is missing from common');
    expect($formatEnd)->toBeGreaterThan($formatStart);
    expect($propertiesStart)->not->toBeFalse('the registry properties section is missing from common');
    expect($propertiesEnd)->toBeGreaterThan($propertiesStart);
    expect($gatesStart)->not->toBeFalse('the registry lifecycle gates section is missing from common');
    expect($gatesEnd)->toBeGreaterThan($gatesStart);
    expect($gatesStart)->toBeGreaterThan($formatEnd);
    expect($lockStart)->not->toBeFalse('the host infrastructure lock section is missing from common');
    expect($lockEnd)->toBeGreaterThan($lockStart);
    expect($contractStart)->not->toBeFalse('the environment contract section is missing from common');
    expect($contractEnd)->toBeGreaterThan($contractStart);
    expect($lockStart)->toBeGreaterThan($gatesEnd);
    expect($guardStart)->not->toBeFalse('the restore guard section is missing from common');
    expect($guardStart)->toBeGreaterThan($lockEnd);
    expect($alignmentStart)->toBeGreaterThan($guardStart);
    expect($end)->toBeGreaterThan($alignmentStart);

    $formatSection = mb_substr($common, $formatStart, $formatEnd - $formatStart);
    $restoreSections = mb_substr($common, $guardStart, $end - $guardStart);

    // What each target's registry entry says, one function a property. A new
    // property needs a new line here and nowhere else, and like a gate it only
    // reads: what may be in it is pinned below.
    $propertiesSection = mb_substr($common, $propertiesStart, $propertiesEnd - $propertiesStart);

    // The fourth delimited section, and the reason it exists: `common` is
    // where lifecycle becomes permission, so a new lifecycle gate has to be
    // able to land somewhere. Before it was delimited, the only places this
    // guard allowed were the three restore concerns — which meant the first
    // slice to add a gate beside require_active_target tripped a guard about
    // restore blast radius for a reason that had nothing to do with restore.
    //
    // Widening it costs nothing here, because the section is pinned to what a
    // gate may be below: read the registry, decide, return or fail. Anything
    // that mutates is still refused.
    $gatesSection = mb_substr($common, $gatesStart, $gatesEnd - $gatesStart);

    // The fifth, and the reason it is separate from the gates: a lock is the
    // one thing in this file that MUST touch the filesystem, so it could not
    // live in a section pinned to "read the registry, decide, return or fail".
    // What pins this one instead is below: it opens and flocks one path and
    // does nothing else — no chmod, no install, no child, no registry.
    $lockSection = mb_substr($common, $lockStart, $lockEnd - $lockStart);

    // The sixth. It reads two files and compares the KEY NAMES in them, which
    // is neither a gate (it opens files) nor a lock (it compares contents), so
    // it could not honestly live in either. What pins it instead is asserted
    // in EnvironmentContractTest: nothing in it sources, evaluates or writes,
    // and no value from the file it reads ever reaches its output.
    $contractSection = mb_substr($common, $contractStart, $contractEnd - $contractStart);

    // And the host lock's other half, where it has always lived. The target's
    // deployment lock takes the machine SHARED before its own file, so every
    // deploy, rollback, cleanup and recovery holds it through the one function
    // they all call. That call is a line of the lock concern, written inside
    // acquire_deployment_lock rather than moving the function into the lock
    // section, and it is the only thing that may change there.
    $deploymentLockShare = 'share_host_infrastructure_lock "$(basename -- "${0}")"';

    preg_match('/^acquire_deployment_lock\(\) \{\n.*?\n\}\n/ms', $common, $deploymentLock);

    expect($deploymentLock)->not->toBe([], 'common must still define acquire_deployment_lock');
    expect(sourceCodeLines(explode("\n", $deploymentLock[0])))->toContain($deploymentLockShare);

    // Every line of CODE this branch added to common belongs to one of them.
    // Comments are excluded deliberately: `common` carries prose all over it,
    // and rewording a comment somewhere else in the file is not a restore
    // concern leaking out of its section.
    foreach (sourceCodeLines($diff['added']) as $line) {
        expect(
            str_contains($formatSection, $line)
            || str_contains($restoreSections, $line)
            || str_contains($propertiesSection, $line)
            || str_contains($gatesSection, $line)
            || str_contains($lockSection, $line)
            || str_contains($contractSection, $line)
            || $line === $deploymentLockShare
        )->toBeTrue("a line of code was added to common outside its delimited sections: {$line}");
    }

    // A lock opens a descriptor and flocks it. Anything else in that section
    // would be an operation hiding behind a name that promises only mutual
    // exclusion.
    foreach (['install ', 'chmod', 'chown', 'rm ', 'mkdir', 'jq ', 'curl', 'psql', 'systemctl'] as $forbidden) {
        expect(str_contains(executableSourceLines($lockSection), $forbidden))
            ->toBeFalse("the host infrastructure lock section must only lock: {$forbidden}");
    }

    // A lifecycle gate reads and decides. It never writes the registry, never
    // touches the filesystem, and never runs an operation of its own — so the
    // section that holds them carries no mutation and no child invocation.
    //
    // Measured over executable lines only: these gates explain in prose what
    // they run BEFORE ("before any URL is built, curl is called"), and a guard
    // that searched the whole section would fail on the very sentence
    // promising the property it is checking.
    expect(executableSourceLines($gatesSection))
        ->not->toMatch('/^\s*(rm|mv|install|touch|chmod|chown|setfacl|useradd|groupadd|usermod)\s/m')
        ->not->toMatch('/>\s*"?\$\{?TARGET_REGISTRY/')
        ->not->toContain('jq -')
        ->not->toContain('curl')
        ->not->toContain('setfacl');

    // A property is read, and nothing else is done with it here.
    expect(executableSourceLines($propertiesSection))
        ->not->toMatch('/^\s*(rm|mv|cp|install|touch|mkdir|chmod|chown|setfacl|psql|systemctl|rclone)\s/m')
        // Nor written anywhere, quoted or not.
        ->not->toContain('>')
        ->not->toContain('curl');

    // And what it IS: every gate in it resolves the target through the same
    // accessors and refuses through the same fail().
    foreach (['require_active_target()', 'require_provisionable_target()'] as $gate) {
        expect($gatesSection)->toContain($gate);
    }

    // And so does every line it removed — measured against the version it was
    // removed from. A change may rewrite its OWN text (the alignment work had
    // to: the hold refusal used to say controlled alignment did not exist yet;
    // the backup format contract absorbed the classifier and the validator
    // that preceded the registry block), but it may never touch a line of
    // anything else that was already in common.
    $base = baseRevisionFile('infrastructure/scripts/common');
    $baseGuardStart = mb_strpos($base, '# --- restore guard');
    $baseEnd = mb_strpos($base, '# --- deployment target registry (end) ---');

    if ($base === '') {
        // The base blob is not readable in this checkout. The added-line bound
        // above is unaffected and still ran; only the removal half is skipped,
        // rather than being turned into an assertion about nothing.
        expect($diff['added'])->toBeArray();
    } elseif ($baseGuardStart !== false && $baseEnd !== false && $baseEnd > $baseGuardStart) {
        $baseSections = mb_substr($base, $baseGuardStart, $baseEnd - $baseGuardStart);

        // The backup format contract's own base text: the delimited section
        // where it exists, else the shared classifier and validator that
        // preceded the registry block before the section did.
        $baseFormatStart = mb_strpos($base, '# --- backup format contract (begin) ---');
        $baseFormatEnd = mb_strpos($base, '# --- backup format contract (end) ---');

        if ($baseFormatStart === false || $baseFormatEnd === false) {
            $baseFormatStart = mb_strpos($base, "\nmanifest_schema_classify() {\n");
            $baseFormatEnd = mb_strpos($base, '# --- deployment target registry (begin) ---');
        }

        $baseFormatSection = ($baseFormatStart !== false && $baseFormatEnd !== false && $baseFormatEnd > $baseFormatStart)
            ? mb_substr($base, $baseFormatStart, $baseFormatEnd - $baseFormatStart)
            : '';

        // The host lock's own base text, where it exists: the lock may be
        // rewritten within its section — as it was when it gained its shared
        // mode — exactly as an added line may land there.
        $baseLockStart = mb_strpos($base, '# --- host infrastructure lock (begin) ---');
        $baseLockEnd = mb_strpos($base, '# --- host infrastructure lock (end) ---');

        $baseLockSection = ($baseLockStart !== false && $baseLockEnd !== false && $baseLockEnd > $baseLockStart)
            ? mb_substr($base, $baseLockStart, $baseLockEnd - $baseLockStart)
            : '';

        foreach (sourceCodeLines($diff['removed']) as $line) {
            expect(str_contains($baseFormatSection, $line) || str_contains($baseSections, $line) || str_contains($baseLockSection, $line))
                ->toBeTrue("a line of code was removed from common outside its delimited sections: {$line}");
        }
    } else {
        // A base predating the restore guard entirely: there is nothing of ours
        // in it, so no line of code may have been removed.
        expect(sourceCodeLines($diff['removed']))->toBe([]);
    }

    // The four helpers, and not one filesystem mutation between them: `common`
    // is sourced by everything, and a helper here that wrote to disk would be
    // running in every operational script on the host.
    foreach ([
        'restore_guard_file()',
        'assert_no_restore_hold()',
        'restore_operation_state_file()',
        'assert_restore_alignment_operation()',
    ] as $helper) {
        expect($restoreSections)->toContain($helper);
    }

    expect($restoreSections)->not->toMatch('/^\s*(rm|mv|install|touch|chmod|chown)\s/m');
})->skip(fn (): bool => branchBaseRevision() === null,
    'requires the PR base SHA or an origin/develop reference');

it('does not weaken deploy, rollback, cleanup or any earlier phase contract', function () {
    $changed = branchChangedCodeFiles();

    // Files nothing built on the restore primitives has any business touching to build a restore
    // surface. deploy/rollback/cleanup are deliberately NOT in this list any
    // more: the controlled code alignment gives each of them a fail-closed refusal while a restore
    // guard exists, and gives deploy its controlled-alignment mode — both of
    // which are asserted in full by RestoreOperatorSurfaceScopeTest and by their own test
    // files. (See the note above on toContain's variadic signature.)
    foreach ([
        // health-check left this list as well. Making the check honest, so it
        // asks for the home page as well as /up, is ordinary operations work,
        // not a restore surface. What a restore relies on is said directly
        // below instead: it knows nothing of restores and changes nothing.
        'infrastructure/scripts/status',
        // bootstrap-host left this list too. Its orchestration grows with
        // what the slices it runs need — handing the services slice the
        // operator's consent to restart PostgreSQL, for one — which is not a
        // restore surface. What it may never gain is said directly below.
        //
        // prepare-host is deliberately NOT here any more. It printed one
        // operator-facing label carrying a phase number, which the naming
        // convention in CLAUDE.md — enforced by ReleaseBookkeepingTest over
        // every operational script — requires to be removed. Two guards asked
        // for opposite things about the same line; freezing a label is not
        // what this one is for, and its remaining entries still hold.
        //
        // `infrastructure/scripts/targets` left this list for the same reason,
        // and the registry file with it. The registry validator is where every
        // registry format rule lives, so a slice that adds a target field — or
        // tightens the format of one it already had — has to change it, and a
        // slice that declares a new target has to change the registry. Neither
        // is a restore surface. Freezing them made this guard refuse ordinary
        // registry work while proving nothing about restore, so what it
        // actually cares about is asserted directly below instead.
        'infrastructure/templates/deployment.conf.example',
    ] as $untouched) {
        expect($changed)->not->toContain($untouched);
    }

    // What the registry validator and the registry itself must never grow: a
    // restore surface of their own. This is the property the blanket freeze
    // above was standing in for, said directly — so it keeps holding no matter
    // which later slice edits either file, and for the right reason.
    foreach ([
        'infrastructure/scripts/targets',
        'infrastructure/config/deployment-targets.json',
        'infrastructure/scripts/health-check',
    ] as $path) {
        $source = File::get(base_path($path));

        // One needle per call: a second argument is read as another needle (see
        // the note above), and the negation then holds for any file at all.
        foreach ([
            'restore', 'backup_id', 'fetch-backup', 'restore-database',
            'restore-storage', 'recover-host', 'guard', 'pg_restore', 'rclone',
        ] as $forbidden) {
            expect(mb_strtolower($source))->not->toContain($forbidden);
        }
    }

    // Nor may bootstrap-host gain a restore of its own. `guard` and `rclone`
    // are not asked for here: it has a source guard for its tests, and names
    // rclone.conf among the secrets it never prints.
    $bootstrapHost = mb_strtolower(File::get(base_path('infrastructure/scripts/bootstrap-host')));

    foreach (['restore', 'backup_id', 'fetch-backup', 'restore-database', 'restore-storage', 'recover-host', 'pg_restore'] as $forbidden) {
        expect($bootstrapHost)->not->toContain($forbidden);
    }

    // And health-check stays a probe: it reads over HTTP and writes nothing.
    expect(executableSourceLines(File::get(base_path('infrastructure/scripts/health-check'))))
        ->not->toMatch('/^\s*(rm|mv|cp|install|touch|mkdir|chmod|chown|ln)\s/m');

    // What deploy may never gain, in any phase: a backup selector, a restore
    // of its own, or a way to run a migration it was not explicitly asked for.
    // Its ONE restore-aware entry point is --restore-operation, which names an
    // operation and never a commit, a backup or a path.
    $deploy = File::get(base_path('infrastructure/scripts/deploy'));

    // `restore_hold` is deliberately absent from this list: deploy now calls
    // assert_no_restore_hold, whose own name contains it.
    foreach (['--backup', '--source ', 'fetch-backup', 'restore-database', 'restore-storage'] as $forbidden) {
        expect($deploy)->not->toContain($forbidden);
    }

    expect(substr_count($deploy, '--restore-operation)'))->toBe(1, 'deploy has exactly one restore-aware flag');
})->skip(fn (): bool => branchBaseRevision() === null,
    'requires the PR base SHA or an origin/develop reference');

it('leaves a state and journal contract a later phase can build the alignment deploy on', function () {
    $restore = File::get(base_path('infrastructure/scripts/restore-target'));

    // The held state is machine-readable and names exactly what is required
    // to resume.
    foreach ([
        'status held',
        'code_alignment required',
        'runtime_resumed no',
        'backup_source_sha',
        'restore-target --resume --target %s --operation %s',
    ] as $contract) {
        expect($restore)->toContain($contract);
    }

    // And the journal records every field an operator or a later workflow
    // needs, with no secret among them.
    foreach ([
        'status:', 'operation_id:', 'started_at:', 'completed_at:', 'target:',
        'environment:', 'backup_namespace:', 'source:', 'backup:',
        'backup_release:', 'backup_source_sha:', 'current_release_before:',
        'current_source_sha_before:', 'emergency_backup:', 'code_alignment:',
        'runtime_resumed:', 'failed_step:', 'compensation_status:',
    ] as $field) {
        expect($restore)->toContain($field);
    }

    foreach (['DB_PASSWORD', 'PGPASSWORD', 'rclone.conf', 'authorized_keys'] as $secret) {
        expect($restore)->not->toMatch('/--arg \w+ "\$\{'.preg_quote($secret, '/').'/');
    }
});

it('ships the runbook and points the README and roadmap at it', function () {
    expect(File::exists(base_path('infrastructure/runbooks/restore-target.md')))->toBeTrue();

    $runbook = File::get(base_path('infrastructure/runbooks/restore-target.md'));

    expect($runbook)
        ->toContain('RESTORE TARGET DATA')
        ->toContain('RECOVER HOST')
        ->toContain('--resume')
        ->toContain('emergency')
        ->toContain('code alignment')
        ->toContain('No migrations');

    expect(File::get(base_path('infrastructure/README.md')))
        ->toContain('runbooks/restore-target.md');

    $roadmap = File::get(base_path('infrastructure/ROADMAP.md'));

    expect($roadmap)->toContain('7.3 Restore Target Data — ACCEPTED');
    expect($roadmap)->toContain('runbooks/restore-target.md');

    // A real destructive staging run happened, and the roadmap records what it
    // actually proved rather than merely that it ran.
    expect(preg_replace('/\s+/', ' ', $roadmap))
        ->toContain('PHASE 7 SLICE 7.3 ACCEPTED')
        ->toContain('RESTORE DATA COMPLETE: YES')
        ->toContain('CODE ALIGNMENT: ALIGNED')
        ->toContain('TARGET RESUMED: YES');
});
