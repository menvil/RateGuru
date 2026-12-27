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
 * @param  array{key?: string, page?: int, backups?: list<array{0: string, 1: string, 2: float, 3?: string}>, rules?: list<array<string, mixed>>, capabilities?: list<string>, buckets?: list<string>, arguments?: list<string>, hashes?: bool, registry?: string, site?: string}  $options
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
        // Of the files, those whose name begins as it is asked for: only the backups are asked for by a site.
        $files = array_values(array_filter($files, fn (array $file): bool => $bucket !== 'site-backups' || str_starts_with($file['fileName'], 'rateguru/'.(isset($options['site']) ? $options['site'].'/' : ''))));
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
                prefix=) echo '{"code":"bad_request","message":"bad query string"}' > "$out"; echo -n 400; exit 0 ;;
                prefix=*) prefix="${1#*=}" ;;
            esac
            shift
        done
        case "$url" in
            */b2_authorize_account) want='user = "key-id:the\\se\"cret"'; file=key ;;
            https://api001.example/b2api/v4/b2_list_buckets) want='header = "Authorization: the-token"'; file="bucket-$bucket" ;;
            https://api001.example/b2api/v4/b2_list_file_versions) want='header = "Authorization: the-token"'; file="$id-$page" ;;
            *) exit 6 ;;
        esac
        [[ -z "$id" || "$prefix" == "$([[ "$id" == id-site-backups ]] && echo "$BACKUPS_OF")" ]] || { echo '{"code":"bad_request","message":"another prefix"}' > "$out"; echo -n 400; exit 0; }
        [[ "$secret" == "$want" ]] || { echo '{"code":"bad_auth_token","message":"Invalid key"}' > "$out"; echo -n 401; exit 0; }
        # The two go together: B2 takes no ID without the name it is of.
        if [[ "$page" != 0 && "$(jq -r '.files[0].fileName' "$B2/$file")" != "$from" ]]; then echo '{"code":"bad_request"}' > "$out"; echo -n 400; exit 0; fi
        cp "$B2/$file" "$out"; echo -n 200
        SH);
    chmod($root.'/bin/curl', 0o755);

    $process = new Process([base_path('infrastructure/scripts/watch-media-copy'), ...isset($options['backups']) ? ['--backups', 'site-backups', ...isset($options['site']) ? ['--site', $options['site']] : []] : ['--open', 'site-media', '--closed', 'site-private'], ...$options['arguments'] ?? []], env: [
        'B2' => $root.'/b2',
        'BACKUPS_OF' => 'rateguru/'.(isset($options['site']) ? $options['site'].'/' : ''),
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

/** @return list<string> what a night's backup is made of */
function backupFiles(): array
{
    return ['database.dump', 'storage-app.tar.gz', 'environment.env', 'release.json', 'server-configuration.tar.gz', 'recovery-material.tar.gz', 'manifest.json', 'SHA256SUMS'];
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
        foreach (backupFiles() as $file) {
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
    'one of last week' => [fn (Closure $set) => $set('staging', 6, 'hide', 2), '8 files of the backups bucket were hidden before their time'],
    'one that staging would be done with, of the other site' => [fn (Closure $set) => $set('tits-guru', 20, 'hide', 2), '8 files of the backups bucket were hidden before their time'],
    'the newest, before today' => [function (Closure $set, array &$backups): void {
        $backups = array_filter($backups, fn (array $file): bool => ! str_starts_with($file[0], 'rateguru/tits-guru/') || $file[2] > 40);
    }, 'tits-guru has no whole backup of the last 36 hours'],
    'the newest broken off on its way' => [function (Closure $set, array &$backups): void {
        $backups = array_filter($backups, fn (array $file): bool => ! str_starts_with($file[0], 'rateguru/tits-guru/') || $file[2] > 40 || str_ends_with($file[0], '0-nights-ago/database.dump'));
    }, 'tits-guru has no whole backup of the last 36 hours'],
    'one stored again, the same' => [fn (Closure $set) => $set('staging', 3, 'upload', 2), '8 files of the backups bucket were stored again under their names'],
    'one file of one' => [function (Closure $set, array &$backups): void {
        $backups[] = ['rateguru/staging/3-nights-ago/database.dump', 'upload', 2];
    }, '1 files of the backups bucket were stored again under their names'],
    'one stored again after it was hidden' => [function (Closure $set): void {
        $set('staging', 3, 'hide', 40);
        $set('staging', 3, 'upload', 2);
    }, '8 files of the backups bucket were stored again under their names'],
    'a site without any' => [function (Closure $set, array &$backups): void {
        $backups = array_filter($backups, fn (array $file): bool => ! str_starts_with($file[0], 'rateguru/staging/'));
    }, 'staging has no whole backup of the last 36 hours'],
]);

it('looks at the backups of one site alone, when it is told which', function () {
    $files = fn (string $site, string $action, float $hoursAgo): array => array_map(fn (string $file): array => ["rateguru/{$site}/night/{$file}", $action, $hoursAgo], backupFiles());
    // staging's is hidden long before its time; tits.guru's is as it should be.
    $backups = [...$files('staging', 'upload', 12), ...$files('staging', 'hide', 2), ...$files('tits-guru', 'upload', 12)];

    $fine = watchMediaCopy([], options: ['backups' => $backups, 'site' => 'tits-guru']);
    expect($fine['exit'])->toBe(0, $fine['output'])->and($fine['output'])->toContain('backups: 8 files, 0 hidden');

    $staging = watchMediaCopy([], options: ['backups' => $backups, 'site' => 'staging']);
    expect($staging['exit'])->toBe(1)->and($staging['output'])->toContain('were hidden before their time')->toContain('staging has no whole backup of the last 36 hours')->not->toContain('tits-guru');

    // One nobody keeps backups of is a mistake in the question, not a site that is fine.
    $nobody = watchMediaCopy([], options: ['backups' => $backups, 'site' => 'nobody']);
    expect($nobody['exit'])->toBe(1)->and($nobody['output'])->toContain('ERROR: how long the backups of nobody are kept could not be read');
});

it('takes for a backup what the backup format says one is made of', function () {
    preg_match('/^BACKUP_FILES="([^"]+)"$/m', File::get(base_path('infrastructure/scripts/watch-media-copy')), $here);
    $scratch = restoreScratchDir();
    [$exit, $output] = commonFunctionHarness($scratch, 'backup_required_files_for_schema schema4');
    removeScratchDir($scratch);

    expect($exit)->toBe(0, $output)
        ->and(explode(' ', $here[1]))->toEqualCanonicalizing(array_values(array_filter(explode("\n", $output))))->toEqualCanonicalizing(backupFiles());
});

it('does not pass over the backups when it cannot tell how long they are kept', function (?string $registry) {
    $file = tempnam(sys_get_temp_dir(), 'watch-registry-');
    $registry === null ? unlink($file) : file_put_contents($file, $registry);

    $result = watchMediaCopy([], options: ['backups' => copiedPictures(1), 'registry' => $file]);
    @unlink($file);

    expect($result['exit'])->toBe(1)->and($result['output'])->toContain('ERROR: how long the backups of each site are kept could not be read');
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
    'a site of the pictures' => [['arguments' => ['--site', 'staging']], copiedPictures(3), 'ERROR: --site is for --backups'],
    'both at once' => [['arguments' => ['--backups', 'site-backups']], copiedPictures(3), 'ERROR: --backups goes without --open and --closed'],
    'no hours' => [['arguments' => ['--hours', '0']], copiedPictures(3), 'ERROR: --hours is a whole number'],
]);

/** The bash of one step of the watch's workflow. */
function watchStep(string $job, string $name): string
{
    return collect(Yaml::parseFile(base_path('.github/workflows/watch-media-copy.yml'))['jobs'][$job]['steps'])->firstWhere('name', $name)['run'];
}

/**
 * Runs it as GitHub does, in a checkout, and gives back what it handed on.
 *
 * @param  array<string, string>  $env
 * @return array{exit: int, output: string, handed: string, summary: string}
 */
function runWatchStep(string $script, array $env = [], ?string $checkout = null): array
{
    [$handed, $summary] = [tempnam(sys_get_temp_dir(), 'watch-output-'), tempnam(sys_get_temp_dir(), 'watch-summary-')];
    $process = new Process(['bash', '-c', $script], $checkout ?? base_path(), [...$env, 'GITHUB_OUTPUT' => $handed, 'GITHUB_STEP_SUMMARY' => $summary]);
    $process->run();
    $result = ['exit' => (int) $process->getExitCode(), 'output' => $process->getOutput().$process->getErrorOutput(), 'handed' => (string) file_get_contents($handed), 'summary' => (string) file_get_contents($summary)];
    array_map(unlink(...), [$handed, $summary]);

    return $result;
}

it('runs every three hours from develop, with a key that can only list and nothing else of the site', function () {
    $source = File::get(base_path('.github/workflows/watch-media-copy.yml'));
    $workflow = Yaml::parse($source);
    ['sites' => $sites, 'watch' => $watch] = $workflow['jobs'];

    // The words the owner's mail tells an alarm of a watch from any other failed run by.
    expect($workflow['name'])->toStartWith('RateGuru watch: ')
        ->and($workflow['on'])->toBe(['schedule' => [['cron' => '23 */3 * * *']], 'workflow_dispatch' => null])
        ->and($workflow['permissions'])->toBe(['contents' => 'read'])
        ->and(array_keys($workflow['jobs']))->toBe(['validate-ref', 'sites', 'watch'])
        ->and($sites['needs'])->toBe(['validate-ref'])->and($sites)->not->toHaveKey('environment')
        ->and($watch['needs'])->toBe(['sites'])
        ->and($watch['name'])->toBe('${{ matrix.label }}: ${{ matrix.what }}')
        ->and($watch['environment'])->toBe('${{ matrix.environment }}')
        // One site's alarm does not end the looking at another.
        ->and($watch['strategy'])->toBe(['fail-fast' => false, 'matrix' => ['include' => '${{ fromJSON(needs.sites.outputs.watches) }}']]);

    foreach ([$sites, $watch] as $job) {
        expect(withoutPinnedSha($job['steps'][0]['uses']))->toBe('actions/checkout@<sha>')
            ->and($job['steps'][0]['with'])->toBe(['ref' => 'develop', 'fetch-depth' => 1, 'persist-credentials' => false]);
    }

    // The key is given to the step that asks with it, and to nothing before.
    expect($watch)->not->toHaveKey('env')
        ->and(json_encode([$sites, $watch['steps'][0]]))->not->toContain('secrets.')
        ->and(array_filter($watch['steps'][1]['env'], fn (string $value): bool => str_contains($value, 'secrets.')))->toHaveCount(4)->each->toEndWith("!= '' }}")
        ->and($watch['steps'][2]['if'])->toBe("steps.setup.outputs.watched == 'yes'")
        ->and($watch['steps'][2]['env'])->toHaveKeys(['MEDIA_WATCH_KEY_ID', 'MEDIA_WATCH_KEY']);

    // Secrets all of them: the log of a public repository prints a step's variables.
    preg_match_all('/(?:secrets|vars)\.([A-Z0-9_]+)/', $source, $values);
    expect(array_values(array_unique($values[0])))->toEqualCanonicalizing(['secrets.B2_KEY_ID', 'secrets.B2_KEY', 'secrets.MEDIA_OPEN_BUCKET', 'secrets.MEDIA_CLOSED_BUCKET', 'secrets.BACKUP_BUCKET']);
});

it('watches the active sites of the registry, a new one from its first day, each by an Environment of its own', function () {
    $watches = function (?string $checkout = null): array {
        $result = runWatchStep(watchStep('sites', 'Read them from the registry'), checkout: $checkout);
        expect($result['exit'])->toBe(0, $result['output']);

        return array_map(fn (array $watch): string => "{$watch['label']}: {$watch['what']} of {$watch['site']} by {$watch['environment']}", json_decode(substr($result['handed'], strlen('watches=')), true));
    };

    $today = [
        'staging: backups of staging by staging-watcher',
        'staging: pictures of staging by staging-watcher',
        'tits.guru: backups of tits-guru by production-tits-guru-watcher',
        'tits.guru: pictures of tits-guru by production-tits-guru-watcher',
    ];
    expect($watches())->toBe($today);

    $root = makeScratchDir('watch-sites', ['', '/infrastructure', '/infrastructure/config']);
    $registry = json_decode(File::get(base_path('infrastructure/config/deployment-targets.json')), true);
    $new = ['environment_class' => 'production', 'public_hostnames' => ['food.guru'], 'backup' => ['namespace' => 'food-guru', 'offsite_retention_days' => 30]];
    $write = fn (array $targets) => file_put_contents($root.'/infrastructure/config/deployment-targets.json', json_encode(['targets' => $targets]));

    try {
        $write([...$registry['targets'], 'food-guru' => [...$new, 'lifecycle' => 'planned']]);
        expect($watches($root))->toBe($today);

        $write([...$registry['targets'], 'food-guru' => [...$new, 'lifecycle' => 'active']]);
        expect($watches($root))->toBe([...$today, 'food.guru: backups of food-guru by production-food-guru-watcher', 'food.guru: pictures of food-guru by production-food-guru-watcher']);

        // Nobody to watch is a registry that was misread, not a quiet day.
        $write([]);
        expect(runWatchStep(watchStep('sites', 'Read them from the registry'), checkout: $root)['exit'])->not->toBe(0);
    } finally {
        removeScratchDir($root);
    }
});

it('asks for the keys a site’s watcher lacks, and fails until it has them', function (string $what, array $has, ?string $lacks, bool $watched) {
    $result = runWatchStep(watchStep('watch', 'See whether its keys are there'), [
        'WHAT' => $what, 'WATCHER' => 'production-food-guru-watcher',
        ...array_fill_keys(['HAS_KEY', 'HAS_BACKUP_BUCKET', 'HAS_OPEN_BUCKET', 'HAS_CLOSED_BUCKET'], 'false'), ...array_fill_keys($has, 'true'),
    ]);

    expect($result['exit'])->toBe($lacks === null ? 0 : 1, $result['output'])
        ->and($result['handed'])->toBe($watched ? "watched=yes\n" : '');
    $lacks === null || expect($result['output'])->toContain("::error title=Keys needed::Add these secrets to the Environment production-food-guru-watcher (Settings, Environments): {$lacks}. Until then nobody watches this site's {$what}.");
})->with([
    'a new site' => ['backups', [], 'B2_KEY_ID B2_KEY BACKUP_BUCKET', false],
    'the bucket alone' => ['backups', ['HAS_BACKUP_BUCKET'], 'B2_KEY_ID B2_KEY', false],
    'the key alone' => ['backups', ['HAS_KEY'], 'BACKUP_BUCKET', false],
    'the backups' => ['backups', ['HAS_KEY', 'HAS_BACKUP_BUCKET'], null, true],
    'one bucket of the pictures' => ['pictures', ['HAS_KEY', 'HAS_OPEN_BUCKET'], 'MEDIA_CLOSED_BUCKET', false],
    'the pictures without a key' => ['pictures', ['HAS_OPEN_BUCKET', 'HAS_CLOSED_BUCKET'], 'B2_KEY_ID B2_KEY', false],
    'the pictures' => ['pictures', ['HAS_KEY', 'HAS_OPEN_BUCKET', 'HAS_CLOSED_BUCKET'], null, true],
    // On the site's own server alone, as a site's are until they move: said, and no fault.
    'pictures nobody has moved' => ['pictures', ['HAS_KEY', 'HAS_BACKUP_BUCKET'], null, false],
]);

it('shows what the watch said, and fails with it', function (string $what, string $asked) {
    $root = makeScratchDir('watch-step', ['', '/infrastructure', '/infrastructure/scripts']);
    writeExecutable($root.'/infrastructure/scripts/watch-media-copy', "#!/bin/bash\necho \"asked: \$*\"\necho 'ALARM: told' >&2\nexit 1\n");

    $result = runWatchStep(watchStep('watch', 'Ask what was hidden'), ['WHAT' => $what, 'SITE' => 'tits-guru', 'LABEL' => 'tits.guru', 'OPEN_BUCKET' => 'site-media', 'CLOSED_BUCKET' => 'site-private', 'BACKUP_BUCKET' => 'site-backups'], $root);
    removeScratchDir($root);

    expect($result['exit'])->toBe(1)->and($result['output'])->toContain("asked: {$asked}\n")->toContain('ALARM: told')
        ->and($result['summary'])->toContain("## tits.guru: {$what} at Backblaze")->toContain('ALARM: told');
})->with([['pictures', '--open site-media --closed site-private'], ['backups', '--backups site-backups --site tits-guru']]);
