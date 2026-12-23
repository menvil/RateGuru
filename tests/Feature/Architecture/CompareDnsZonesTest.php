<?php

use Symfony\Component\Process\Process;

/**
 * compare-dns-zones: whether two DNS providers answer the same for a domain,
 * asked before its name servers are changed.
 *
 * The REAL script runs against a stand-in dig, which answers from a file of
 * each server's records as dig prints them: a zone's own server says so with
 * the aa flag, and a server that has no such zone refuses. A wildcard answers as
 * RFC 4592 has it: right below the nearest name that is there, and no further.
 */

/**
 * @param  array<string, array<string, list<string>>>  $servers  server => "name TYPE" => values
 * @param  array{ds?: string, ds_status?: string}  $options
 * @return array{0: int, 1: string}
 */
function compareDnsZones(array $servers, array $arguments, array $options = []): array
{
    $root = makeScratchDir('dns-zones', ['', '/bin', '/zones']);

    foreach ($servers as $server => $records) {
        file_put_contents("{$root}/zones/{$server}", implode('', array_map(
            fn (string $question, array $values): string => implode('', array_map(fn (string $value): string => "{$question} {$value}\n", $values)),
            array_keys($records),
            $records,
        )));
    }

    file_put_contents($root.'/bin/dig', <<<'SH'
        #!/bin/bash
        server="${1#@}"; type="${@: -2:1}"; name="${@: -1}"
        [[ "$type" == DS ]] && { echo ";; ->>HEADER<<- opcode: QUERY, status: $DS_STATUS, id: 1"; [[ -z "$DS" ]] || printf '%s. 3600 IN DS %s\n' "$name" "$DS"; exit 0; }
        [[ -f "$ZONES/$server" ]] || { echo ";; ->>HEADER<<- opcode: QUERY, status: REFUSED, id: 1"; echo ";; flags: qr rd; QUERY: 1, ANSWER: 0"; exit 0; }
        aa=aa; [[ "$server" == resolver.* ]] && aa=ra
        status=NXDOMAIN; answers=""
        # is_there NAME: it has a record, or a name under it has.
        is_there() { awk -v name="$1" '$1 == name || substr($1, length($1) - length(name)) == "." name { found = 1 } END { exit !found }' "$ZONES/$server"; }
        owned="$name"
        if ! is_there "$name"; then
            nearest="$name"
            while [[ "$nearest" == *.* ]] && ! is_there "$nearest"; do nearest="${nearest#*.}"; done
            owned="*.$nearest"
        fi
        while read -r owner kind value; do
            [[ "$owner" == "$owned" ]] || continue
            status=NOERROR
            [[ "$kind" == "$type" ]] && answers+="$name. 3600 IN $kind $value"$'\n'
        done < "$ZONES/$server"
        echo ";; ->>HEADER<<- opcode: QUERY, status: $status, id: 1"
        echo ";; flags: qr $aa; QUERY: 1, ANSWER: 1"
        printf '\n;; ANSWER SECTION:\n%s' "$answers"
        SH);
    chmod($root.'/bin/dig', 0o755);

    $process = new Process([base_path('infrastructure/scripts/compare-dns-zones'), ...$arguments], env: [
        'ZONES' => $root.'/zones',
        'DS' => $options['ds'] ?? '',
        'DS_STATUS' => $options['ds_status'] ?? 'NOERROR',
        'RATEGURU_ALLOW_TEST_OVERRIDES' => 'true',
        'RATEGURU_DNSZONES_DIG_BIN' => $root.'/bin/dig',
    ]);
    $process->run();

    return [$process->getExitCode(), $process->getOutput().$process->getErrorOutput()];
}

/** @return array<string, list<string>> what tits.guru needs, as the repository knows it */
function titsGuruZone(array $changes = []): array
{
    return array_filter([
        'tits.guru A' => ['192.0.2.7'],
        'tits.guru MX' => ['10 mx1.tits.guru.'],
        'tits.guru TXT' => ['"v=spf1 ip4:192.0.2.7 -all"', '"google-site-verification=abc"'],
        'mx1.tits.guru A' => ['192.0.2.7'],
        'mta1.tits.guru A' => ['192.0.2.7'],
        'reply.tits.guru MX' => ['10 mx1.tits.guru.'],
        'bounce.tx.tits.guru MX' => ['10 mx1.tits.guru.'],
        'rg1._domainkey.tits.guru TXT' => ['"v=DKIM1; k=rsa; p=AAAA"'],
        '_dmarc.tits.guru TXT' => ['"v=DMARC1; p=none"'],
        ...$changes,
    ], fn (?array $values): bool => $values !== null);
}

const TWO_PROVIDERS = ['--from', 'old.example', '--to', 'new.example'];

it('passes a zone copied whole, whatever order its records come in', function () {
    [$exit, $output] = compareDnsZones([
        'old.example' => titsGuruZone(),
        'new.example' => titsGuruZone(['tits.guru TXT' => ['"google-site-verification=abc"', '"v=spf1 ip4:192.0.2.7 -all"']]),
    ], [...TWO_PROVIDERS, '--target', 'tits-guru']);

    expect($exit)->toBe(0, $output)
        ->and($output)->toContain('9 the same, 0 different.')
        ->and($output)->toContain('SAME     mx1.tits.guru A')->toContain('SAME     rg1._domainkey.tits.guru TXT');
});

it('names every record that is missing, changed or new, and both answers', function (array $changes, string $said) {
    [$exit, $output] = compareDnsZones(['old.example' => titsGuruZone(), 'new.example' => titsGuruZone($changes)], [...TWO_PROVIDERS, '--target', 'tits-guru']);

    expect($exit)->toBe(1)->and($output)->toContain('1 different.')->toContain($said);
})->with([
    'the host mail comes to is missing' => [['mx1.tits.guru A' => null], "DIFFERS  mx1.tits.guru A\n             now:   192.0.2.7\n             then:  (nothing)"],
    'the DKIM key is another' => [['rg1._domainkey.tits.guru TXT' => ['"v=DKIM1; k=rsa; p=BBBB"']], 'DIFFERS  rg1._domainkey.tits.guru TXT'],
    'one of two texts is lost' => [['tits.guru TXT' => ['"v=spf1 ip4:192.0.2.7 -all"']], 'DIFFERS  tits.guru TXT'],
    'www is there only at the new one' => [['www.tits.guru CNAME' => ['tits.guru.']], "DIFFERS  www.tits.guru CNAME\n             now:   (nothing)\n             then:  tits.guru."],
]);

it('takes for the same what two providers only write in ways of their own', function () {
    [$exit, $output] = compareDnsZones([
        'old.example' => titsGuruZone(['rg1._domainkey.tits.guru TXT' => ['"v=DKIM1; k=rsa; " "p=AAAA"']]),
        'new.example' => titsGuruZone(['tits.guru MX' => ['10 MX1.Tits.Guru.']]),
    ], [...TWO_PROVIDERS, '--target', 'tits-guru']);

    expect($exit)->toBe(0, $output)->and($output)->toContain('9 the same, 0 different.');
});

it('tells two texts apart by a space or a letter’s case', function (string $then) {
    [$exit, $output] = compareDnsZones([
        'old.example' => titsGuruZone(['_dmarc.tits.guru TXT' => ['"token=a  b"']]),
        'new.example' => titsGuruZone(['_dmarc.tits.guru TXT' => [$then]]),
    ], [...TWO_PROVIDERS, '--target', 'tits-guru']);

    expect($exit)->toBe(1)->and($output)->toContain('DIFFERS  _dmarc.tits.guru TXT');
})->with(['"token=a b"', '"token=A  b"']);

it('asks for the name that is meant, however it is written', function () {
    $zone = ['site.example A' => ['192.0.2.7'], 'www.site.example A' => ['192.0.2.7']];
    [$exit, $output] = compareDnsZones(
        ['old.example' => $zone, 'new.example' => [...$zone, 'www.site.example A' => ['192.0.2.8']]],
        [...TWO_PROVIDERS, '--domain', 'Site.Example', '--name', 'www.SITE.example'],
    );

    expect($exit)->toBe(1)->and($output)->toContain('DIFFERS  www.site.example A');
});

it('does not take a refusal to say whether DNSSEC is on for a no', function () {
    [$exit, $output] = compareDnsZones(['old.example' => titsGuruZone(), 'new.example' => titsGuruZone()], [...TWO_PROVIDERS, '--target', 'tits-guru'], ['ds_status' => 'SERVFAIL']);

    expect($exit)->toBe(1)->and($output)->toContain('whether DNSSEC is on is not known');
});

it('compares a domain that is no target’s by the names it is given, wildcards too', function () {
    $zone = ['site.example A' => ['192.0.2.7'], 'www.site.example A' => ['192.0.2.7'], '*.staging.site.example A' => ['192.0.2.7']];
    $names = ['--domain', 'site.example', '--name', 'www', '--name', '*.staging.site.example'];

    [$exit, $output] = compareDnsZones(['old.example' => $zone, 'new.example' => $zone], [...TWO_PROVIDERS, ...$names]);
    expect($exit)->toBe(0, $output)->and($output)->toContain('SAME     *.staging.site.example A')->toContain('3 the same');

    unset($zone['*.staging.site.example A']);
    [$exit, $output] = compareDnsZones(['old.example' => [...$zone, '*.staging.site.example A' => ['192.0.2.7']], 'new.example' => $zone], [...TWO_PROVIDERS, ...$names]);
    expect($exit)->toBe(1)->and($output)->toContain('DIFFERS  *.staging.site.example A');
});

it('tells of a name it was given that neither has, which a record above it took from the wildcard', function () {
    $zone = ['site.example A' => ['192.0.2.7'], '*.staging.site.example A' => ['192.0.2.7'], 'app.staging.site.example A' => ['192.0.2.7']];
    $names = ['--domain', 'site.example', '--name', '*.staging', '--name', 'app.staging', '--name', 'media.app.staging', '--name', 'other.staging'];

    [$exit, $output] = compareDnsZones(['old.example' => $zone, 'new.example' => $zone], [...TWO_PROVIDERS, ...$names]);
    expect($exit)->toBe(1)->and($output)->toContain('NOWHERE  media.app.staging.site.example has no record at either (A AAAA')
        ->toContain('4 the same, 0 different')->and(substr_count($output, 'NOWHERE'))->toBe(1);

    // With no record of the site's own, the wildcard has them all.
    unset($zone['app.staging.site.example A']);
    [$exit, $output] = compareDnsZones(['old.example' => $zone, 'new.example' => $zone], [...TWO_PROVIDERS, ...$names]);
    expect($exit)->toBe(0, $output)->and($output)->toContain('5 the same, 0 different');

    // Not one the repository gives: a target may have no use for it.
    [$exit, $output] = compareDnsZones(['old.example' => titsGuruZone(['_dmarc.tits.guru TXT' => []]), 'new.example' => titsGuruZone(['_dmarc.tits.guru TXT' => []])], [...TWO_PROVIDERS, '--target', 'tits-guru']);
    expect($exit)->toBe(0, $output)->and($output)->not->toContain('NOWHERE');
});

it('does not pass a domain whose DNSSEC the registry still holds, though every record is the same', function () {
    [$exit, $output] = compareDnsZones(['old.example' => titsGuruZone(), 'new.example' => titsGuruZone()], [...TWO_PROVIDERS, '--target', 'tits-guru'], ['ds' => "51547 13 2 63873C0E\n"]);

    expect($exit)->toBe(1)->and($output)->toContain('0 different.')->toContain('turn DNSSEC off at the registrar');
});

it('takes no answer from a server that is not the zone’s own, nor silence for the same', function (array $servers, array $arguments, string $said) {
    [$exit, $output] = compareDnsZones($servers, $arguments);

    expect($exit)->toBe(1)->and($output)->toContain($said)->not->toContain('0 different.');
})->with([
    'the zone is not there' => [['old.example' => ['site.example A' => ['192.0.2.7']]], [...TWO_PROVIDERS, '--domain', 'site.example'], 'new.example answered REFUSED'],
    'a public resolver' => [['old.example' => ['site.example A' => ['192.0.2.7']], 'resolver.example' => ['site.example A' => ['192.0.2.7']]], ['--from', 'old.example', '--to', 'resolver.example', '--domain', 'site.example'], 'is no authority for'],
    'nothing at either' => [['old.example' => [], 'new.example' => []], [...TWO_PROVIDERS, '--domain', 'site.example'], 'nothing was compared'],
]);

it('refuses a run it could not make sense of', function (array $arguments, string $said) {
    [$exit, $output] = compareDnsZones(['old.example' => titsGuruZone(), 'new.example' => titsGuruZone()], $arguments);

    expect($exit)->toBe(1)->and($output)->toContain($said);
})->with([
    'one server' => [['--from', 'old.example', '--domain', 'site.example'], '--from and --to are required'],
    'the same server twice' => [['--from', 'old.example', '--to', 'old.example.', '--domain', 'site.example'], 'are the same server'],
    'no domain' => [TWO_PROVIDERS, '--target or --domain is required'],
    'both' => [[...TWO_PROVIDERS, '--domain', 'site.example', '--target', 'tits-guru'], 'not both'],
    'an unknown target' => [[...TWO_PROVIDERS, '--target', 'nobody'], 'does not describe nobody'],
    'no name' => [[...TWO_PROVIDERS, '--domain', 'site.example; rm -rf /'], 'not a DNS name'],
]);
