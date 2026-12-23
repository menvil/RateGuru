<?php

/**
 * restore-media-copy: a target's pictures and video back on its host from their
 * copy at Backblaze B2, as the copy was at a given moment.
 *
 * The REAL script runs with the REAL rclone against a real scratch target. Only
 * where the copy is differs: a directory for each bucket instead of Backblaze.
 * What B2 had at the moment is rclone's to work out, so what is proven here is
 * that it is asked for that moment; the rest — what is brought, what is left
 * alone, whose the files are, what is refused — happens for real.
 */

/** A target whose site has some of its media, and the copy that has all of it. */
function mediaCopyFixture(): string
{
    $scratch = restoreScratchDir();
    $app = targetTreeFixture($scratch).'/shared/storage/app';

    foreach ([
        "{$scratch}/b2/site-media/media/post-images/kept.jpg" => 'kept',
        "{$scratch}/b2/site-media/media/post-images/lost.jpg" => 'lost',
        "{$scratch}/b2/site-media/media/post-images/changed.jpg" => 'as it was',
        "{$scratch}/b2/site-private/media/withdrawn/media/hidden.jpg" => 'hidden',
        "{$app}/public/media/post-images/kept.jpg" => 'kept',
        "{$app}/public/media/post-images/changed.jpg" => 'by them!!',
        "{$app}/public/media/post-images/newer.jpg" => 'newer',
        "{$app}/private/livewire-tmp/upload.jpg" => 'not media',
    ] as $path => $contents) {
        @mkdir(dirname($path), 0o755, true);
        file_put_contents($path, $contents);
    }

    // The bucket's name is given to rclone as the script gives it, and led to a directory.
    writeExecutable($scratch.'/bin/rclone', <<<'BASH'
        #!/usr/bin/env bash
        printf '%s | %s:%s:%s | %s\n' "${AS_USER:-}" "${RCLONE_CONFIG_MEDIACOPY_TYPE:-}" "${RCLONE_CONFIG_MEDIACOPY_ACCOUNT:-}" "${RCLONE_CONFIG_MEDIACOPY_KEY:-}" "$*" >> "${RCLONE_LOG}"
        # Written byte by byte, as a download is: a Mac would clone the file, its mode with it.
        RCLONE_LOCAL_NO_CLONE=true exec "${REAL_RCLONE}" "${@//mediacopy:/${B2}/}"
        BASH);
    writeExecutable($scratch.'/bin/runuser', <<<'BASH'
        #!/usr/bin/env bash
        [[ "$1" == -u && "$3" == -- ]] || exit 64
        AS_USER="$2" exec "${@:4}"
        BASH);
    file_put_contents($scratch.'/media-copy', "# the copy\nkey_id=the-id\nkey=the=secret\nopen_bucket=site-media\nclosed_bucket=site-private\n");
    chmod($scratch.'/media-copy', 0o600);

    return $scratch;
}

/**
 * @param  array<string, string>  $env
 * @return array{exit: int, output: string}
 */
function restoreMediaCopy(string $scratch, string $mode, array $env = [], ?string $at = null, string $target = 'parity-target'): array
{
    [$registryPath, $targetsPath] = parityRegistryFixture($scratch);
    [$exit, $output] = runInfraScript(
        patchedInfraScript($scratch, 'restore-media-copy'),
        ['--target', $target, '--at', $at ?? mediaCopyMoment(), '--'.$mode],
        infraScriptEnv($scratch, $registryPath, $targetsPath, [
            'B2' => $scratch.'/b2',
            'REAL_RCLONE' => trim((string) shell_exec('command -v rclone')),
            'RCLONE_LOG' => $scratch.'/rclone.log',
            'RATEGURU_RCLONE_BIN' => $scratch.'/bin/rclone',
            'RATEGURU_MEDIA_COPY_FILE' => $scratch.'/media-copy',
            ...$env,
        ]),
    );

    return ['exit' => $exit, 'output' => $output];
}

function mediaCopyMoment(int $hoursAgo = 5): string
{
    // One for a test and what it expects, whatever hour begins meanwhile.
    static $hour;
    $hour ??= intdiv(time(), 3600) * 3600;

    return gmdate('Y-m-d\TH:i:s\Z', $hour - $hoursAgo * 3600);
}

function mediaCopyApp(string $scratch): string
{
    return $scratch.'/target/shared/storage/app';
}

it('says what it would bring, and changes nothing', function () {
    $scratch = mediaCopyFixture();

    try {
        $result = restoreMediaCopy($scratch, 'check');

        expect($result['exit'])->toBe(0, $result['output'])
            ->and($result['output'])
            ->toContain('open: 3 files at '.mediaCopyMoment().', 2 of them to bring here')
            ->toContain('closed: 1 files at '.mediaCopyMoment().', 1 of them to bring here')
            ->toContain('nothing was changed')
            ->and(file_exists(mediaCopyApp($scratch).'/public/media/post-images/lost.jpg'))->toBeFalse()
            ->and(file_get_contents(mediaCopyApp($scratch).'/public/media/post-images/changed.jpg'))->toBe('by them!!')
            ->and(file_exists(mediaCopyApp($scratch).'/private/media'))->toBeFalse();
    } finally {
        removeScratchDir($scratch);
    }
});

it('brings what is missing and what was changed, leaves the rest alone, and is done the second time', function () {
    $scratch = mediaCopyFixture();
    $app = mediaCopyApp($scratch);
    touch($app.'/public/media/post-images/kept.jpg', 1_700_000_000);

    try {
        $result = restoreMediaCopy($scratch, 'apply');
        clearstatcache();

        expect($result['exit'])->toBe(0, $result['output'])
            ->and($result['output'])->toContain('open: all 3 files are here')->toContain('closed: all 1 files are here')->toContain('media-restore.md')
            ->and(file_get_contents($app.'/public/media/post-images/lost.jpg'))->toBe('lost')
            ->and(file_get_contents($app.'/public/media/post-images/changed.jpg'))->toBe('as it was')
            ->and(file_get_contents($app.'/private/media/withdrawn/media/hidden.jpg'))->toBe('hidden')
            // Stored since, and there already: neither is touched.
            ->and(file_get_contents($app.'/public/media/post-images/newer.jpg'))->toBe('newer')
            ->and(filemtime($app.'/public/media/post-images/kept.jpg'))->toBe(1_700_000_000)
            ->and(file_get_contents($app.'/private/livewire-tmp/upload.jpg'))->toBe('not media')
            // Closed to everybody but the site and the web server's group.
            ->and(fileperms($app.'/public/media/post-images/lost.jpg') & 0o777)->toBe(0o640);

        unlink($scratch.'/rclone.log');
        $again = restoreMediaCopy($scratch, 'apply');
        expect($again['exit'])->toBe(0, $again['output'])
            ->and($again['output'])->toContain('everything is here already')
            ->and(file_get_contents($scratch.'/rclone.log'))->not->toContain(' copy ');
    } finally {
        removeScratchDir($scratch);
    }
});

it('closes the open files to the web server before the first one comes, and leaves them so', function () {
    $scratch = mediaCopyFixture();
    $open = mediaCopyApp($scratch).'/public/media';
    chmod($open, 0o2750);

    try {
        restoreMediaCopy($scratch, 'check');
        clearstatcache();
        expect(fileperms($open) & 0o7777)->toBe(0o2750);

        // Cut short: nobody has asked the site what of it may be open.
        writeExecutable($scratch.'/bin/broken-off', <<<'BASH'
            #!/usr/bin/env bash
            [[ "$*" != *" copy "* ]] || { stat -c '%a' "${OPEN}" > "${RCLONE_LOG}.mode"; exit 1; }
            exec "${0%/*}/rclone" "$@"
            BASH);
        $result = restoreMediaCopy($scratch, 'apply', ['RATEGURU_RCLONE_BIN' => $scratch.'/bin/broken-off', 'OPEN' => $open]);
        clearstatcache();
        expect($result['exit'])->toBe(1)->and($result['output'])->toContain('not every file of the open copy came')
            ->and(trim((string) file_get_contents($scratch.'/rclone.log.mode')))->toBe('2700')
            ->and(fileperms($open) & 0o7777)->toBe(0o2700);

        foreach (['all 3 files are here', 'everything is here already'] as $said) {
            $result = restoreMediaCopy($scratch, 'apply');
            clearstatcache();
            expect($result['exit'])->toBe(0, $result['output'])
                ->and($result['output'])->toContain($said)->toContain("The web server cannot read {$open} now.")->toContain("chmod =2750 {$open}")
                ->and(fileperms($open) & 0o7777)->toBe(0o2700);
        }

        // Opened, and nothing left to bring: nothing to close it for.
        chmod($open, 0o2750);
        $result = restoreMediaCopy($scratch, 'apply');
        clearstatcache();
        expect($result['output'])->not->toContain('The web server cannot read')->and(fileperms($open) & 0o7777)->toBe(0o2750);
    } finally {
        removeScratchDir($scratch);
    }
});

it('does not take files it could not list for missing ones', function (string $where) {
    if (testProcessIsRoot()) {
        test()->markTestSkipped('nothing is closed to root');
    }

    $scratch = mediaCopyFixture();
    // Beside another that can be listed, and has a file to bring.
    mkdir($scratch.'/b2/site-media/media/avatars');
    copy($scratch.'/b2/site-media/media/post-images/lost.jpg', $scratch.'/b2/site-media/media/avatars/lost.jpg');
    $directory = ['here' => mediaCopyApp($scratch).'/public/media', 'the copy' => $scratch.'/b2/site-media/media'][$where].'/post-images';
    // To rclone alone: root, who looks for links first, can read all of it.
    writeExecutable($scratch.'/bin/kept-out', <<<'BASH'
        #!/usr/bin/env bash
        chmod 000 "${KEPT_FROM}"; "${0%/*}/rclone" "$@"; status=$?; chmod 755 "${KEPT_FROM}"; exit "${status}"
        BASH);

    try {
        $result = restoreMediaCopy($scratch, 'check', ['RATEGURU_RCLONE_BIN' => $scratch.'/bin/kept-out', 'KEPT_FROM' => $directory]);
        expect($result['exit'])->toBe(1, $result['output'])->and($result['output'])->toContain('the open copy could not be compared with what is here');
    } finally {
        removeScratchDir($scratch);
    }
})->with(['here', 'the copy']);

it('asks for the copy as it was at the moment, as the site’s own user, and shows nobody the key', function () {
    $scratch = mediaCopyFixture();

    try {
        $result = restoreMediaCopy($scratch, 'apply');
        $calls = file($scratch.'/rclone.log', FILE_IGNORE_NEW_LINES);
        $account = trim((string) shell_exec('id -un'));

        expect($calls)->not->toBe([])->each->toStartWith("{$account} | b2:the-id:the=secret | --config= --b2-version-at ".mediaCopyMoment().' ')
            ->and(implode("\n", array_map(fn (string $call): string => explode(' | ', $call)[2], $calls)))->not->toContain('secret')->not->toContain('the-id')
            ->and($result['output'])->not->toContain('secret')->not->toContain('the-id');
    } finally {
        removeScratchDir($scratch);
    }
});

it('makes the places again when they went with the files, the closed one in the site’s own group', function () {
    $scratch = mediaCopyFixture();
    $app = mediaCopyApp($scratch);

    try {
        exec('rm -rf '.escapeshellarg($app.'/public').' '.escapeshellarg($app.'/private'));
        $result = restoreMediaCopy($scratch, 'apply');
        clearstatcache();

        expect($result['exit'])->toBe(0, $result['output'])
            ->and(file_get_contents($app.'/public/media/post-images/kept.jpg'))->toBe('kept')
            ->and(file_get_contents($app.'/private/media/withdrawn/media/hidden.jpg'))->toBe('hidden')
            ->and(fileperms($app.'/private') & 0o777)->toBe(0o750)
            ->and(filegroup($app.'/private'))->toBe(posix_getegid());
    } finally {
        removeScratchDir($scratch);
    }
});

it('takes the key and the buckets from the environment instead, when they are there', function () {
    $scratch = mediaCopyFixture();
    unlink($scratch.'/media-copy');

    try {
        $env = ['MEDIA_COPY_KEY_ID' => 'another', 'MEDIA_COPY_KEY' => 'key', 'MEDIA_COPY_OPEN_BUCKET' => 'site-media', 'MEDIA_COPY_CLOSED_BUCKET' => 'site-private'];
        $result = restoreMediaCopy($scratch, 'check', $env);
        expect($result['exit'])->toBe(0, $result['output'])->and(file_get_contents($scratch.'/rclone.log'))->toContain('b2:another:key');

        $result = restoreMediaCopy($scratch, 'check', [...$env, 'MEDIA_COPY_KEY' => '']);
        expect($result['exit'])->toBe(1)->and($result['output'])->toContain('the key for the copy is incomplete');
    } finally {
        removeScratchDir($scratch);
    }
});

it('refuses what it cannot do safely, before anything is brought', function (Closure $given, array $with, string $said) {
    $scratch = mediaCopyFixture();
    $given($scratch, mediaCopyApp($scratch));

    try {
        $result = restoreMediaCopy($scratch, 'apply', ...$with);

        expect($result['exit'])->toBe(1, $result['output'])
            ->and($result['output'])->toContain($said)
            ->and(file_exists(mediaCopyApp($scratch).'/public/media/post-images/lost.jpg'))->toBeFalse()
            ->and((string) @file_get_contents($scratch.'/rclone.log'))->not->toContain(' copy ');
    } finally {
        removeScratchDir($scratch);
    }
})->with([
    'a link among the media' => [fn (string $scratch, string $app) => symlink('/etc', $app.'/public/media/post-images/2026'), [], 'there is one: '],
    'the media is a link' => [function (string $scratch, string $app): void {
        rename($app.'/public/media', $scratch.'/elsewhere');
        symlink($scratch.'/elsewhere', $app.'/public/media');
    }, [], 'is a link: nothing is restored through it'],
    'an open place that is not the site’s own' => [function (string $scratch, string $app): void {
        chmod($app.'/public/media', 0o755);
        writeExecutable($scratch.'/bin/id', <<<'BASH'
            #!/usr/bin/env bash
            [[ "$1" != -u || $# != 2 ]] || { echo 4242; exit; }
            exec /usr/bin/id "$@"
            BASH);
    }, [], 'is not the site\'s own'],
    'no key' => [fn (string $scratch) => unlink($scratch.'/media-copy'), [], 'no key for the copy'],
    'a key others can read' => [fn (string $scratch) => chmod($scratch.'/media-copy', 0o640), [], 'chmod 600 it'],
    'something else in its file' => [fn (string $scratch) => file_put_contents($scratch.'/media-copy', "rm -rf /\n"), [], 'has a line it should not have'],
    'one bucket for both' => [fn (string $scratch) => file_put_contents($scratch.'/media-copy', "key_id=a\nkey=b\nopen_bucket=site-media\nclosed_bucket=site-media\n"), [], 'are the same bucket'],
    'a copy that was empty then' => [fn (string $scratch) => exec('rm -rf '.escapeshellarg($scratch.'/b2/site-media/media').' && mkdir '.escapeshellarg($scratch.'/b2/site-media/media')), [], 'the open copy had no files at'],
    'a bucket that is not there' => [fn (string $scratch) => exec('rm -rf '.escapeshellarg($scratch.'/b2/site-private')), [], 'the closed copy could not be compared'],
    'a moment to come' => [fn () => null, ['at' => gmdate('Y-m-d\TH:i:s\Z', time() + 3600)], '--at has not come yet'],
    'no moment' => [fn () => null, ['at' => 'yesterday'], '--at is a moment in UTC'],
    'a day that never was' => [fn () => null, ['at' => '2026-13-45T00:00:00Z'], '--at is a moment in UTC'],
    'an unknown target' => [fn () => null, ['target' => 'nobody'], 'unknown target: nobody'],
    'a target held by a restore' => [function (string $scratch): void {
        mkdir($scratch.'/run/restores/parity-target', 0o755, true);
        file_put_contents($scratch.'/run/restores/parity-target/restore-guard', json_encode(['target' => 'parity-target', 'operation' => '20260115-120000-abc123', 'status' => 'held', 'required_source_sha' => FIXTURE_SOURCE_SHA]));
    }, [], 'a restore of the media is refused'],
]);

it('warns that a week is all Backblaze keeps', function () {
    $scratch = mediaCopyFixture();

    try {
        expect(restoreMediaCopy($scratch, 'check', at: mediaCopyMoment(8 * 24))['output'])->toContain('WARNING:')->toContain('is destroyed at Backblaze already')
            ->and(restoreMediaCopy($scratch, 'check')['output'])->not->toContain('WARNING:');
    } finally {
        removeScratchDir($scratch);
    }
});

it('is root’s to run', function () {
    if (testProcessIsRoot()) {
        test()->markTestSkipped('needs a process that is not root');
    }

    $scratch = mediaCopyFixture();

    try {
        $result = restoreMediaCopy($scratch, 'check', ['RGTEST_BYPASS_ROOT' => 'false']);
        expect($result['exit'])->toBe(1)->and($result['output'])->toContain('this command must be executed as root');
    } finally {
        removeScratchDir($scratch);
    }
});
