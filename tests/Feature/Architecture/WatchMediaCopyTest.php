<?php

use Illuminate\Support\Facades\File;
use Symfony\Component\Process\Process;
use Symfony\Component\Yaml\Yaml;

/**
 * watch-media-copy: whether somebody is emptying a site's copy of its media at
 * Backblaze B2, asked from GitHub, where whoever has taken the site's server
 * cannot switch it off.
 *
 * The REAL script runs against a stand-in curl, which answers as B2's native
 * API does: a key by its header, a bucket by its name, versions by name with
 * the newest first, a page at a time.
 */

/**
 * @param  list<array{0: string, 1: string, 2: float, 3?: string}>  $open  name, upload or hide, hours ago, contents
 * @param  list<array{0: string, 1: string, 2: float, 3?: string}>  $closed
 * @param  array{key?: string, page?: int, backups?: list<array{0: string, 1: string, 2: float, 3?: string}>, rules?: list<array<string, mixed>>, capabilities?: list<string>, buckets?: list<string>, arguments?: list<string>, hashes?: bool, registry?: string}  $options
 * @return array{exit: int, output: string, asked: string}
 */
function watchMediaCopy(array $open, array $closed = [], array $options = []): array
{
    $root = makeScratchDir('watch-media', ['', '/bin', '/b2']);
    $answer = fn (string $name, array $body) => file_put_contents("{$root}/b2/{$name}", json_encode($body));

    $answer('key', ['accountId' => 'account', 'authorizationToken' => 'the-token', 'apiInfo' => ['storageApi' => [
        'apiUrl' => 'https://api001.example',
        'allowed' => ['capabilities' => $options['capabilities'] ?? ['listBuckets', 'listFiles']],
    ]]]);

    foreach (['site-media' => $open, 'site-private' => $closed, 'site-backups' => $options['backups'] ?? []] as $bucket => $versions) {
        $answer("bucket-{$bucket}", ['buckets' => in_array($bucket, $options['buckets'] ?? ['site-media', 'site-private', 'site-backups'], true) ? [[
            'bucketId' => "id-{$bucket}",
            'bucketName' => $bucket,
            'lifecycleRules' => $options['rules'] ?? [['fileNamePrefix' => '', 'daysFromHidingToDeleting' => 7, 'daysFromUploadingToHiding' => null]],
        ]] : []]);

        $files = array_map(fn (array $version): array => [
            'fileName' => $version[0],
            'action' => $version[1],
            'uploadTimestamp' => (int) ((copyWatchedAt() - $version[2] * 3600) * 1000),
            'contentLength' => strlen($version[3] ?? $version[0]) * (int) ($version[1] === 'upload'),
            'contentSha1' => $version[1] === 'hide' ? null : (($options['hashes'] ?? true) ? sha1($version[3] ?? $version[0]) : 'none'),
            'contentMd5' => null,
        ], $versions);
        usort($files, fn (array $a, array $b): int => [$a['fileName'], $b['uploadTimestamp']] <=> [$b['fileName'], $a['uploadTimestamp']]);
        $pages = array_chunk($files, $options['page'] ?? 1000) ?: [[]];

        foreach ($pages as $number => $page) {
            $next = $pages[$number + 1][0]['fileName'] ?? null;
            $answer("id-{$bucket}-{$number}", ['files' => $page, 'nextFileName' => $next, 'nextFileId' => $next === null ? null : (string) ($number + 1)]);
        }
    }

    file_put_contents($root.'/bin/curl', <<<'SH'
        #!/bin/bash
        secret="$(cat)"; url="${@: -1}"; page=0
        printf '%s\n' "$*" >> "$B2/asked"
        while [[ $# -gt 0 ]]; do
            case "$1" in
                --output) out="$2" ;;
                bucketName=*) bucket="${1#*=}" ;;
                bucketId=*) id="${1#*=}" ;;
                startFileId=*) page="${1#*=}" ;;
                startFileName=*) from="${1#*=}" ;;
            esac
            shift
        done
        case "$url" in
            */b2_authorize_account) want='user = "key-id:the\\se\"cret"'; file=key ;;
            https://api001.example/b2api/v4/b2_list_buckets) want='header = "Authorization: the-token"'; file="bucket-$bucket" ;;
            https://api001.example/b2api/v4/b2_list_file_versions) want='header = "Authorization: the-token"'; file="$id-$page" ;;
            *) exit 6 ;;
        esac
        [[ "$secret" == "$want" ]] || { echo '{"code":"bad_auth_token","message":"Invalid key"}' > "$out"; echo -n 401; exit 0; }
        # The two go together: B2 takes no ID without the name it is of.
        if [[ "$page" != 0 && "$(jq -r '.files[0].fileName' "$B2/$file")" != "$from" ]]; then echo '{"code":"bad_request"}' > "$out"; echo -n 400; exit 0; fi
        cp "$B2/$file" "$out"; echo -n 200
        SH);
    chmod($root.'/bin/curl', 0o755);

    $process = new Process([base_path('infrastructure/scripts/watch-media-copy'), ...isset($options['backups']) ? ['--backups', 'site-backups'] : ['--open', 'site-media', '--closed', 'site-private'], ...$options['arguments'] ?? []], env: [
        'B2' => $root.'/b2',
        'MEDIA_WATCH_KEY_ID' => 'key-id',
        'MEDIA_WATCH_KEY' => $options['key'] ?? 'the\\se"cret',
        'RATEGURU_ALLOW_TEST_OVERRIDES' => 'true',
        'RATEGURU_MEDIAWATCH_CURL_BIN' => $root.'/bin/curl',
        ...isset($options['registry']) ? ['RATEGURU_MEDIAWATCH_REGISTRY_FILE' => $options['registry']] : [],
    ]);
    $process->run();
    $asked = (string) @file_get_contents($root.'/b2/asked');
    removeScratchDir($root);

    return ['exit' => (int) $process->getExitCode(), 'output' => $process->getOutput().$process->getErrorOutput(), 'asked' => $asked];
}

/** The moment the hours are counted back from: one for all, whatever the clock does meanwhile. */
function copyWatchedAt(): int
{
    static $now;

    return $now ??= time();
}

/** @return list<array{0: string, 1: string, 2: float}> so many pictures, stored a month ago */
function copiedPictures(int $count): array
{
    return array_map(fn (int $number): array => [sprintf('media/post-images/%05d.jpg', $number), 'upload', 720.0], range(1, $count));
}

/** @return list<array{0: string, 1: string, 2: float}> the first of them, hidden within one minute */
function hiddenPictures(int $count, float $hoursAgo): array
{
    return array_map(fn (int $number): array => [sprintf('media/post-images/%05d.jpg', $number), 'hide', $hoursAgo - $number / $count / 60], range(1, $count));
}

it('is content with a day of a living site', function () {
    $result = watchMediaCopy([
        ...copiedPictures(300),
        ...hiddenPictures(100, 5),
        // Hidden by a moderator and put back: the same file under its name again, twice by a request that was repeated.
        ['media/post-images/00200.jpg', 'hide', 9],
        ['media/post-images/00200.jpg', 'upload', 8],
        ['media/post-images/00200.jpg', 'upload', 7.9],
        // Hidden before, and nothing of today's.
        ['media/post-images/00201.jpg', 'hide', 30],
        ['media/post-images/today.jpg', 'upload', 1],
    ], copiedPictures(4));

    expect($result['exit'])->toBe(0, $result['output'])
        ->and($result['output'])->toBe("open: 300 files, 100 hidden and 0 written over in the last 24 hours\nclosed: 4 files, 0 hidden and 0 written over in the last 24 hours\n");
});

it('raises the alarm when more is hidden than a day of the site hides', function (int $files, int $hidden, bool $isTooMany) {
    $result = watchMediaCopy([...copiedPictures($files), ...hiddenPictures($hidden, 5)]);

    expect($result['exit'])->toBe($isTooMany ? 1 : 0, $result['output']);
    $isTooMany
        ? expect($result['output'])->toContain("ALARM: {$hidden} of the {$files} files of the open bucket were hidden in 24 hours")->toContain('infrastructure/runbooks/media-restore.md')
        : expect($result['output'])->not->toContain('ALARM');
})->with([
    'over three hundred' => [1000, 301, true],
    'three hundred' => [1000, 300, false],
    '2% of a large one' => [16_000, 320, false],
    'over 2% of a large one' => [16_000, 321, true],
    'over half of a small one' => [12, 7, true],
    'half of a small one' => [12, 6, false],
    'all of a handful' => [4, 4, false],
]);

it('raises it for the closed bucket by itself, and looks further back when asked', function () {
    $result = watchMediaCopy(copiedPictures(500), [...copiedPictures(110), ...hiddenPictures(105, 40)]);
    expect($result['exit'])->toBe(0, $result['output']);

    $result = watchMediaCopy(copiedPictures(500), [...copiedPictures(110), ...hiddenPictures(105, 40)], ['arguments' => ['--hours', '48']]);
    expect($result['exit'])->toBe(1)
        ->and($result['output'])->toContain('ALARM: 105 of the 110 files of the closed bucket were hidden in 48 hours');
});

it('raises it for one file written over with another, whatever was between', function (array $versions, bool $isWrittenOver, bool $hashes) {
    $result = watchMediaCopy([...copiedPictures(20), ...$versions], options: ['hashes' => $hashes]);

    expect($result['exit'])->toBe($isWrittenOver ? 1 : 0, $result['output']);
    ! $isWrittenOver || expect($result['output'])->toContain('ALARM: 1 files of the open bucket were written over with other ones');
})->with([
    'a longer one' => [[['media/post-images/00001.jpg', 'upload', 2, 'something else altogether']], true, false],
    'one as long' => [[['media/post-images/00001.jpg', 'upload', 2, strrev('media/post-images/00001.jpg')]], true, true],
    'hidden first' => [[['media/post-images/00001.jpg', 'hide', 3], ['media/post-images/00001.jpg', 'upload', 2, 'another']], true, true],
    'and hidden after' => [[['media/post-images/00001.jpg', 'upload', 3, 'another'], ['media/post-images/00001.jpg', 'hide', 2]], true, true],
    'the same again' => [[['media/post-images/00001.jpg', 'upload', 2]], false, true],
    'as long, and nothing known of either' => [[['media/post-images/00001.jpg', 'upload', 2, strrev('media/post-images/00001.jpg')]], false, false],
]);

it('counts files stored again with nothing to compare them by with the hidden ones', function () {
    $again = fn (int $count): array => array_map(fn (array $picture): array => [$picture[0], 'upload', 5.0], copiedPictures($count));

    $few = watchMediaCopy([...copiedPictures(1000), ...$again(300)], options: ['hashes' => false]);
    expect($few['exit'])->toBe(0, $few['output'])->and($few['output'])->toContain('open: 300 more were stored again under their names');

    // Stored again and then hidden: one file, counted once.
    $both = watchMediaCopy([...copiedPictures(1000), ...$again(200), ...hiddenPictures(200, 3)], options: ['hashes' => false]);
    expect($both['exit'])->toBe(0, $both['output'])->and($both['output'])->toContain('open: 1000 files, 200 hidden')->not->toContain('stored again');

    $many = watchMediaCopy([...copiedPictures(1000), ...$again(301)], options: ['hashes' => false]);
    expect($many['exit'])->toBe(1, $many['output'])->and($many['output'])->toContain('ALARM: 301 of the 1000 files')->toContain('Just before it began: ');
});

it('says when it began, by the hour and as the moment to go back to', function () {
    $began = copyWatchedAt() - 5 * 3600;
    $result = watchMediaCopy([
        ...copiedPictures(400),
        // What moderators hid earlier in the day is no part of it.
        ['media/post-images/00399.jpg', 'hide', 20],
        ['media/post-images/00400.jpg', 'hide', 11],
        ...hiddenPictures(300, 5),
    ]);

    expect($result['exit'])->toBe(1)
        ->and(preg_match('/^Just before it began: (\S+)$/m', $result['output'], $said))->toBe(1);
    // The first of the three hundred was hidden a fifth of a second after it began.
    expect(strtotime($said[1]) - $began)->toBeGreaterThanOrEqual(-3)->toBeLessThanOrEqual(0)
        ->and($result['output'])->toMatch('/^  '.preg_quote(gmdate('Y-m-d H:00', $began), '/').' +\d+ +0$/m')
        ->and($result['output'])->toMatch('/^  '.preg_quote(gmdate('Y-m-d H:00', copyWatchedAt() - 20 * 3600), '/').' +1 +0$/m');
});

it('looks over the nightly backups as well: none may go before its time, and each site has a fresh one', function (Closure $change, ?string $alarm) {
    // A set of files a night for each site, by the day it was made: staging's are kept for 14 days, tits.guru's for longer.
    $backups = [];
    $set = function (string $site, int $day, string $action, float $hoursAgo) use (&$backups): void {
        foreach (['database.dump', 'manifest.json'] as $file) {
            $backups[] = ["rateguru/{$site}/{$day}-nights-ago/{$file}", $action, $hoursAgo];
        }
    };

    foreach (['staging' => 15, 'tits-guru' => 40] as $site => $nights) {
        foreach (range(0, $nights) as $day) {
            $set($site, $day, 'upload', $day * 24 + 12);
        }
    }

    // The night's clean-up: the one whose time is over.
    $set('staging', 15, 'hide', 12);
    $change($set, $backups);
    $result = watchMediaCopy([], options: ['backups' => array_values($backups)]);

    expect($result['exit'])->toBe($alarm === null ? 0 : 1, $result['output'])->and($result['output'])->toContain('backups: ')->not->toContain('open: ');
    $alarm === null
        ? expect($result['output'])->not->toContain('ALARM')
        : expect($result['output'])->toContain("ALARM: {$alarm}")->toContain('What the server cannot destroy')->and(substr_count($result['output'], 'ALARM: '))->toBe(1);
})->with([
    'an ordinary night' => [fn () => null, null],
    'one of last week' => [fn (Closure $set) => $set('staging', 6, 'hide', 2), '2 files of the backups bucket were hidden before their time'],
    'one that staging would be done with, of the other site' => [fn (Closure $set) => $set('tits-guru', 20, 'hide', 2), '2 files of the backups bucket were hidden before their time'],
    'the newest, before today' => [function (Closure $set, array &$backups): void {
        $backups = array_filter($backups, fn (array $file): bool => ! str_starts_with($file[0], 'rateguru/tits-guru/') || $file[2] > 40);
    }, 'tits-guru has no backup of the last 36 hours'],
    'a site without any' => [function (Closure $set, array &$backups): void {
        $backups = array_filter($backups, fn (array $file): bool => ! str_starts_with($file[0], 'rateguru/staging/'));
    }, 'staging has no backup of the last 36 hours'],
]);

it('takes a backup stored again for an alarm, though nothing tells whether as another', function () {
    $night = array_map(fn (string $site): array => ["rateguru/{$site}/last-night/database.dump", 'upload', 12.0], ['staging', 'tits-guru']);

    $result = watchMediaCopy([], options: ['hashes' => false, 'backups' => [...$night, ['rateguru/staging/last-night/database.dump', 'upload', 2.0]]]);
    expect($result['exit'])->toBe(1)->and($result['output'])->toContain('ALARM: 1 files of the backups bucket were stored again under their names');
});

it('does not pass over the backups when it cannot tell how long they are kept', function (?string $registry) {
    $file = tempnam(sys_get_temp_dir(), 'watch-registry-');
    $registry === null ? unlink($file) : file_put_contents($file, $registry);

    $result = watchMediaCopy([], options: ['backups' => copiedPictures(1), 'registry' => $file]);
    @unlink($file);

    expect($result['exit'])->toBe(1)->and($result['output'])->toContain('ERROR: how long each site\'s backups are kept could not be read');
})->with(['no registry' => [null], 'no site in it' => ['{"targets":{}}'], 'a site without a term' => ['{"targets":{"a":{"lifecycle":"active","backup":{"namespace":"a"}}}}'], 'not JSON' => ['{']]);

it('holds each bucket to a rule for the files it has', function () {
    $rules = ['rules' => [['fileNamePrefix' => 'media/', 'daysFromHidingToDeleting' => 7, 'daysFromUploadingToHiding' => null]]];

    expect(watchMediaCopy([], options: ['backups' => [], ...$rules])['output'])->toContain('ALARM: the backups bucket keeps what is hidden for good')
        ->and(watchMediaCopy(copiedPictures(20), options: $rules)['exit'])->toBe(0);
});

it('takes a file hidden twice for gone since the first time', function () {
    $twice = fn (float $first): array => watchMediaCopy([...copiedPictures(20), ...hiddenPictures(20, $first), ...hiddenPictures(20, 2)]);

    $result = $twice(6);
    expect($result['exit'])->toBe(1)->and($result['output'])->toContain('open: 20 files, 20 hidden')
        ->and(preg_match('/^Just before it began: (\S+)$/m', $result['output'], $said))->toBe(1)
        ->and(strtotime($said[1]))->toBeLessThanOrEqual(copyWatchedAt() - 6 * 3600 + 3);

    // Gone before today, whatever was asked of it since.
    expect($twice(30)['output'])->toContain('open: 0 files, 0 hidden');
});

it('reads every page, and tells nobody the key', function () {
    $result = watchMediaCopy([...copiedPictures(45), ...hiddenPictures(30, 2)], options: ['page' => 10]);

    expect($result['output'])->toContain('open: 45 files, 30 hidden')->not->toContain('se"cret')->not->toContain('the-token')
        ->and(substr_count($result['asked'], 'b2_list_file_versions'))->toBe(8 + 1)
        ->and($result['asked'])->not->toContain('cret')->not->toContain('key-id')->not->toContain('the-token');
});

it('fails, and says why, when it cannot tell', function (array $options, array $open, string $said) {
    $result = watchMediaCopy($open, options: $options);

    expect($result['exit'])->toBe(1)->and($result['output'])->toContain($said)->not->toContain('wrong-key');
})->with([
    'the key is refused' => [['key' => 'wrong-key'], copiedPictures(3), 'ERROR: Backblaze refused the key: HTTP 401, bad_auth_token'],
    'the key may not list' => [['capabilities' => ['listBuckets']], copiedPictures(3), 'ERROR: the key may not listFiles'],
    'a bucket is gone' => [['buckets' => ['site-media']], copiedPictures(3), 'ERROR: the closed bucket is not there'],
    'the open bucket is empty' => [[], [], 'ALARM: the open bucket has no files'],
    'what is hidden goes sooner' => [['rules' => [['daysFromHidingToDeleting' => 1, 'daysFromUploadingToHiding' => null]]], copiedPictures(3), 'destroys what is hidden after 1 days, not 7'],
    'what is hidden never goes' => [['rules' => []], copiedPictures(3), 'ALARM: the open bucket keeps what is hidden for good'],
    'it goes elsewhere in the bucket alone' => [['rules' => [['fileNamePrefix' => 'other/', 'daysFromHidingToDeleting' => 7, 'daysFromUploadingToHiding' => null]]], copiedPictures(3), 'keeps what is hidden for good'],
    'the bucket hides by itself' => [['rules' => [['daysFromHidingToDeleting' => 7, 'daysFromUploadingToHiding' => 90]]], copiedPictures(3), 'hides every file 90 days after it was stored'],
    'both at once' => [['arguments' => ['--backups', 'site-backups']], copiedPictures(3), 'ERROR: --backups goes without --open and --closed'],
    'no hours' => [['arguments' => ['--hours', '0']], copiedPictures(3), 'ERROR: --hours is a whole number'],
]);

it('runs every three hours from develop, with a key that can only list and nothing else of the site', function () {
    $source = File::get(base_path('.github/workflows/watch-media-copy.yml'));
    $workflow = Yaml::parse($source);

    // The words the owner's mail tells an alarm of a watch from any other failed run by.
    expect($workflow['name'])->toStartWith('RateGuru watch: ');
    expect($workflow['on'])->toBe(['schedule' => [['cron' => '23 */3 * * *']], 'workflow_dispatch' => null])
        ->and($workflow['permissions'])->toBe(['contents' => 'read'])
        // Told apart by these names, in GitHub's mail and by whoever reads its list of jobs.
        ->and(array_map(fn (array $job): string => $job['name'], array_slice($workflow['jobs'], 1)))->toBe(['media' => 'Watch staging\'s media copy', 'backups' => 'Watch the nightly backups']);

    foreach (['media', 'backups'] as $name) {
        $job = $workflow['jobs'][$name];

        expect($job['needs'])->toBe(['validate-ref'])
            ->and($job['environment'])->toBe('staging-media-watch')
            ->and(array_map(fn (array $step): string => withoutPinnedSha($step['uses'] ?? 'run'), $job['steps']))->toBe(['actions/checkout@<sha>', 'run', 'run'])
            ->and($job['steps'][0]['with'])->toBe(['ref' => 'develop', 'fetch-depth' => 1, 'persist-credentials' => false])
            ->and($job['steps'][2]['if'])->toBe("steps.setup.outputs.watched == 'yes'")
            // The key is given to the step that asks with it, and to nothing before.
            ->and(json_encode([$job['env'] ?? null, $job['steps'][0], array_map(fn (string $value): bool => str_ends_with($value, "!= '' }}"), $job['steps'][1]['env'])]))->not->toContain('secrets.')->not->toContain('false,')
            ->and($job['steps'][2]['env'])->toHaveKeys(['MEDIA_WATCH_KEY_ID', 'MEDIA_WATCH_KEY']);
    }

    // Secrets all of them: the log of a public repository prints a step's variables.
    preg_match_all('/(?:secrets|vars)\.([A-Z_]+)/', $source, $values);
    expect(array_values(array_unique($values[0])))->toEqualCanonicalizing(['secrets.MEDIA_WATCH_KEY_ID', 'secrets.MEDIA_WATCH_KEY', 'secrets.MEDIA_WATCH_OPEN_BUCKET', 'secrets.MEDIA_WATCH_CLOSED_BUCKET', 'secrets.MEDIA_WATCH_BACKUP_BUCKET']);
});

it('says so where a watch is not set up, and fails where it is half set up', function (string $job, array $has, int $exit, string $said, bool $watched = false) {
    $step = Yaml::parseFile(base_path('.github/workflows/watch-media-copy.yml'))['jobs'][$job]['steps'][1];
    $output = tempnam(sys_get_temp_dir(), 'watch-output-');
    $process = new Process(['bash', '-c', $step['run']], base_path(), [...array_fill_keys(array_keys($step['env']), 'false'), ...array_fill_keys($has, 'true'), 'GITHUB_OUTPUT' => $output]);
    $process->run();
    $outputs = file_get_contents($output);
    unlink($output);

    expect($process->getExitCode())->toBe($exit)->and($process->getOutput().$process->getErrorOutput())->toContain($said)
        ->and($outputs)->toBe($watched ? "watched=yes\n" : '');
})->with([
    'nothing' => ['media', [], 0, '::notice title=Not watched::'],
    'the key alone, before the pictures have moved' => ['media', ['HAS_KEY'], 0, '::notice title=Not watched::'],
    'no key' => ['media', ['HAS_OPEN_BUCKET', 'HAS_CLOSED_BUCKET'], 1, 'is half set up'],
    'no closed bucket' => ['media', ['HAS_KEY', 'HAS_OPEN_BUCKET'], 1, 'is half set up'],
    'all of it' => ['media', ['HAS_KEY', 'HAS_OPEN_BUCKET', 'HAS_CLOSED_BUCKET'], 0, '', true],
    'nothing of the backups' => ['backups', ['HAS_KEY'], 0, '::notice title=Not watched::'],
    'the backups without a key' => ['backups', ['HAS_BACKUP_BUCKET'], 1, 'is half set up'],
    'the backups' => ['backups', ['HAS_KEY', 'HAS_BACKUP_BUCKET'], 0, '', true],
]);

it('shows what the watch said, and fails with it', function (string $job, string $asked) {
    $step = Yaml::parseFile(base_path('.github/workflows/watch-media-copy.yml'))['jobs'][$job]['steps'][2];
    $root = makeScratchDir('watch-step', ['', '/infrastructure', '/infrastructure/scripts']);
    writeExecutable($root.'/infrastructure/scripts/watch-media-copy', "#!/bin/bash\necho \"asked: \$*\"\necho 'ALARM: told' >&2\nexit 1\n");

    $process = new Process(['bash', '-c', $step['run']], $root, ['OPEN_BUCKET' => 'site-media', 'CLOSED_BUCKET' => 'site-private', 'BACKUP_BUCKET' => 'site-backups', 'GITHUB_STEP_SUMMARY' => $root.'/summary']);
    $process->run();
    $summary = (string) @file_get_contents($root.'/summary');
    removeScratchDir($root);

    expect($process->getExitCode())->toBe(1)->and($process->getOutput())->toContain("asked: {$asked}")->toContain('ALARM: told')->and($summary)->toContain('ALARM: told');
})->with([['media', '--open site-media --closed site-private'], ['backups', '--backups site-backups']]);
